import { execFileSync, spawnSync } from 'node:child_process'
import { expect } from '@playwright/test'

export const APP = '/index.php/apps/rde_nextcloud_administration'
export const ADMIN_APIS = ['/api/settings', '/api/accounts', '/api/systemcheck', '/api/settings/folders', '/api/backup', '/api/restore']
export const session = (user) => `test-results/.sessions/${user}.json`

const tokens = new WeakMap()
async function csrfToken(page) {
	if (!tokens.has(page)) {
		tokens.set(page, (await (await page.request.get('/index.php/csrftoken')).json()).token)
	}
	return tokens.get(page)
}

/** Ruft die Schnittstelle aus der Anmeldung heraus auf, mit oder ohne CSRF-Schlüssel. */
export async function api(page, method, path, { data, csrf = true, headers = {} } = {}) {
	const token = csrf ? await csrfToken(page) : null
	return page.request.fetch(APP + path, { method, data, headers: token ? { requesttoken: token, ...headers } : headers })
}

/** IDs der Apps, die Nextcloud diesem Konto im Menü anbietet. */
export async function menuApps(page) {
	const response = await page.request.get('/ocs/v2.php/core/navigation/apps?format=json', { headers: { 'OCS-APIRequest': 'true' } })
	expect(response.status()).toBe(200)
	return (await response.json()).ocs.data.map((entry) => entry.id)
}

export const PASSWORDS = { admin: 'admin-Test-2027' }
export const password = (user) => PASSWORDS[user] ?? 'konto-Test-2027'

/** Kleines gültiges PDF mit eigenem Text auf jeder Seite. */
export function pdf(text, { pages = 1, encrypted = false } = {}) {
	const objects = ['<< /Type /Catalog /Pages 2 0 R >>',
		`<< /Type /Pages /Count ${pages} /Kids [${Array.from({ length: pages }, (_, i) => `${4 + i * 2} 0 R`).join(' ')}] >>`,
		'<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>']
	for (let i = 0; i < pages; i++) {
		const stream = `BT /F1 36 Tf 60 700 Td (${text} - ${i + 1}) Tj ET`
		objects.push(`<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents ${5 + i * 2} 0 R /Resources << /Font << /F1 3 0 R >> >> >>`,
			`<< /Length ${stream.length} >>\nstream\n${stream}\nendstream`)
	}
	if (encrypted) {
		objects.push(`<< /Filter /Standard /V 1 /R 2 /P -4 /O <${'ab'.repeat(32)}> /U <${'cd'.repeat(32)}> >>`)
	}
	let out = '%PDF-1.4\n'
	const offsets = objects.map((object, i) => {
		const offset = out.length
		out += `${i + 1} 0 obj\n${object}\nendobj\n`
		return offset
	})
	const start = out.length
	out += `xref\n0 ${objects.length + 1}\n0000000000 65535 f \n${offsets.map((o) => `${String(o).padStart(10, '0')} 00000 n \n`).join('')}`
	out += `trailer\n<< /Size ${objects.length + 1} /Root 1 0 R /ID [<00112233445566778899aabbccddeeff> <00112233445566778899aabbccddeeff>]`
	out += `${encrypted ? ` /Encrypt ${objects.length} 0 R` : ''} >>\nstartxref\n${start}\n%%EOF\n`
	return Buffer.from(out, 'latin1')
}

const BASE = `http://localhost:${process.env.TEST_PORT ?? 8045}`
const basicAuth = (user, secret) => 'Basic ' + Buffer.from(`${user}:${secret}`).toString('base64')

// Ein App-Passwort prüft Nextcloud viel schneller als das Kontopasswort.
const appPasswords = new Map()
function appPassword(user) {
	if (!appPasswords.has(user)) {
		appPasswords.set(user, fetch(BASE + '/ocs/v2.php/core/getapppassword?format=json', {
			headers: { Authorization: basicAuth(user, password(user)), 'OCS-APIRequest': 'true' },
		}).then(async (response) => (await response.json()).ocs.data.apppassword))
	}
	return appPasswords.get(user)
}

/** Nach einer Wiederherstellung sind neuere App-Passwörter nicht mehr in der Datenbank. */
export const forgetAppPasswords = () => appPasswords.clear()

/** Aufruf mit Konto und Passwort, ohne die Cookies aus dem Browser. */
export const fetchAs = async (user, method, path, { headers, body } = {}) => fetch(BASE + path, {
	method, body, headers: { Authorization: basicAuth(user, await appPassword(user)), 'OCS-APIRequest': 'true', ...headers },
})

/** Zugriff auf die Dateien eines Kontos, unabhängig von der App. */
export function dav(user) {
	const url = (path) => `/remote.php/dav/files/${user}` + path.split('/').map(encodeURIComponent).join('/')
	const call = async (method, path, options = {}, allowed = []) => {
		const response = await fetchAs(user, method, url(path), options)
		if (!response.ok && !allowed.includes(response.status)) {
			throw new Error(`${method} ${path}: ${response.status} ${await response.text()}`)
		}
		return response
	}
	return {
		mkdir: (path) => call('MKCOL', path, {}, [405]),
		put: (path, body, mtime) => call('PUT', path, { body, headers: mtime ? { 'X-OC-MTime': String(mtime) } : {} }),
		read: async (path) => Buffer.from(await (await call('GET', path)).arrayBuffer()),
		exists: async (path) => (await call('PROPFIND', path, { headers: { Depth: '0' } }, [404])).status !== 404,
		remove: (path) => call('DELETE', path, {}, [404]),
		move: (from, to) => call('MOVE', from, { headers: { Destination: BASE + url(to) } }),
		list: async (path) => [...(await (await call('PROPFIND', path, { headers: { Depth: '1' } })).text())
			.matchAll(/<d:href>([^<]+)<\/d:href>/g)].slice(1).map(([, href]) => decodeURIComponent(href).replace(/\/$/, '').split('/').pop()),
		fileId: async (path) => Number((await (await call('PROPFIND', path, {
			headers: { Depth: '0' },
			body: '<d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns"><d:prop><oc:fileid/></d:prop></d:propfind>',
		})).text()).match(/<oc:fileid>(\d+)/)[1]),
	}
}

const compose = (...command) => execFileSync('docker', ['compose', '-f', 'tests/compose.yml', 'exec', '-T', ...command], { encoding: 'utf8', stdio: ['ignore', 'pipe', 'pipe'] })
export const occ = (...command) => compose('-u', 'www-data', 'nextcloud', 'php', 'occ', ...command)
export const sql = (query) => compose('db', 'mariadb', '-unextcloud', '-ptest', 'nextcloud', '-Ne', query).trim()

const MAIL = `http://localhost:${process.env.TEST_MAIL_PORT ?? 8046}/api/v1`
export const mails = async () => (await (await fetch(MAIL + '/messages?limit=200')).json()).messages
export const clearMails = () => fetch(MAIL + '/messages', { method: 'DELETE' })

/** Nextcloud merkt sich App-Einstellungen für wenige Sekunden. Nach einem Eingriff per SQL darauf warten. */
export const configCache = () => new Promise((resolve) => setTimeout(resolve, 4000))

/** Befehl in einem Container mit Eingabe, ohne bei Fehlern abzubrechen. */
export function shell(command, input = '', encoding = 'utf8') {
	const result = spawnSync('docker', ['compose', '-f', 'tests/compose.yml', 'exec', '-T', ...command], { input, encoding, maxBuffer: 1 << 28 })
	return { code: result.status, output: encoding === 'buffer' ? result.stdout : result.stdout + result.stderr }
}
