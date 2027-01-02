import { expect, test } from '@playwright/test'
import { api, APP, clearMails, configCache, dav, fetchAs, mails, occ, session, shell, sql } from './helpers.js'

// Ein Backup nach dem anderen: Die Tests teilen sich Ziel, Zeitplan und Meldungen.
test.describe.configure({ mode: 'serial' })
test.use({ storageState: session('admin') })

const FOLDER = '/Sicherungen/Datenbank-Backup'
const json = async (response, status = 200) => {
	expect(response.status(), (await response.text()).slice(0, 300)).toBe(status)
	return response.json()
}
const settings = (data = {}) => ({ account: 'backup', path: FOLDER, start: '01:30', retryUntil: '02:30', alarm: '02:45', recipients: ['admin'], ...data })
const save = (page, data) => api(page, 'PUT', '/api/backup/settings', { data: settings(data) })
const run = async (page) => (await json(await api(page, 'POST', '/api/backup/run'))).backups[0]
const clock = (time) => `${String(time.getHours()).padStart(2, '0')}:${String(time.getMinutes()).padStart(2, '0')}`

test.beforeAll(async () => {
	sql('DELETE FROM oc_rde_nca_backup')
	sql("DELETE FROM oc_appconfig WHERE appid='rde_nextcloud_administration' AND (configkey LIKE 'backup%' OR configkey IN ('problems', 'last_tick'))")
	occ('user:setting', 'backup', 'files', 'quota', 'none')
	await dav('backup').remove('/Sicherungen')
	await clearMails()
	await configCache()
})

test('Einrichten und sichern in der Oberfläche', async ({ page }) => {
	const errors = []
	page.on('pageerror', (error) => errors.push(error.message))
	await page.goto(APP + '/#/backup')
	await expect(page.getByText('Ohne das Passwort ist eine Sicherung nicht wiederherstellbar.')).toBeVisible()
	const runButton = page.getByRole('button', { name: 'Jetzt sichern' })
	await expect(runButton).toBeDisabled()

	await page.getByLabel('Backup-Konto', { exact: true }).fill('backup')
	await page.getByRole('option').filter({ hasText: 'backup' }).click()
	await page.getByLabel('Ordner im Backup-Konto').fill(FOLDER)
	await page.getByLabel('Empfänger der Meldungen').fill('admin')
	await page.getByRole('option').filter({ hasText: 'admin' }).click()
	await page.getByRole('button', { name: 'Speichern', exact: true }).click()
	await expect(page.getByText('Gespeichert', { exact: true })).toBeVisible()

	await page.getByRole('button', { name: 'Neues Passwort erzeugen' }).click()
	await expect(page.locator('[data-test=password]')).toHaveText(/^([a-z2-9]{4}-){6}[a-z2-9]{4}$/)
	const use = page.getByRole('button', { name: 'Passwort verwenden' })
	await expect(use).toBeDisabled()
	await expect(runButton).toBeDisabled()
	await page.getByText('Ich habe das Passwort außerhalb der Nextcloud gespeichert.').click()
	await use.click()
	await expect(page.locator('[data-test=password]')).toHaveCount(0)

	await runButton.click()
	await expect(page.locator('tr[data-status=ok]')).toHaveCount(1, { timeout: 20_000 })
	await page.getByRole('button', { name: 'Testmeldung senden' }).click()
	await expect(page.locator('[data-test=alert-result]')).toContainText('Die Testmeldung ist verschickt.')
	await page.screenshot({ path: 'test-results/backup.png' })
	expect((await mails()).map((mail) => mail.Subject)).toEqual(['Nextcloud: Testmeldung'])
	expect(errors).toEqual([])
})

test('Die Sicherung ist sofort per WebDAV ladbar und verschlüsselt', async ({ page }) => {
	const files = dav('backup')
	const [backup] = (await json(await api(page, 'GET', '/api/backup'))).backups
	expect(backup).toMatchObject({ status: 'ok', missing: false })
	expect(backup.name).toMatch(/^nextcloud-db_\d{4}-\d\d-\d\d_\d{4}\.rdebak$/)
	expect(await files.list(FOLDER)).toContain(backup.name)
	const content = await files.read(`${FOLDER}/${backup.name}`)
	expect(content.length).toBe(backup.size)
	expect(content.subarray(0, 8).toString()).toBe('RDEBAK1\n')
	for (const secret of ['dbpassword', 'CREATE TABLE', 'oc_users']) {
		expect(content.includes(secret), secret).toBe(false)
	}
})

test('Der Zielordner entsteht auch bei einem Konto ohne erste Anmeldung', async ({ page }) => {
	const user = `neu${Date.now()}`
	shell(['-u', 'www-data', '-e', 'OC_PASS=konto-Test-2027', 'nextcloud', 'php', 'occ', 'user:add', '--password-from-env', user])
	await json(await save(page, { account: user, path: '/Eigener/Ordner' }))
	expect(await json(await api(page, 'GET', '/api/backup'))).toMatchObject({ path: 'Eigener/Ordner', targetError: null })
	await json(await save(page))
	occ('user:delete', user)
})

test('Eigene Passwörter: zu kurze abgelehnt, alte Sicherungen behalten ihre Kennung', async ({ page }) => {
	const before = await json(await api(page, 'GET', '/api/backup'))
	await json(await api(page, 'POST', '/api/backup/password', { data: { password: 'zu-kurz' } }), 422)
	await json(await api(page, 'POST', '/api/backup/password', { data: { password: 'ein-langes-Testpasswort' } }))
	// Ohne Bestätigung gilt weiter das alte.
	expect((await json(await api(page, 'GET', '/api/backup'))).passwordId).toBe(before.passwordId)
	await json(await api(page, 'POST', '/api/backup/password/confirm', { data: { password: 'zu-kurz' } }), 422)
	const after = await json(await api(page, 'POST', '/api/backup/password/confirm', { data: { password: 'ein-langes-Testpasswort' } }))
	expect(after.passwordId).not.toBe(before.passwordId)
	expect(after.backups[0].passwordId).toBe(before.passwordId)
	expect(JSON.stringify(after)).not.toContain('ein-langes-Testpasswort')
	expect(sql("SELECT configvalue FROM oc_appconfig WHERE appid='rde_nextcloud_administration'")).not.toContain('ein-langes-Testpasswort')
	expect((await run(page)).status).toBe('ok')
})

test('Voller Speicher wird gemeldet, danach kommt eine Entwarnung', async ({ page }) => {
	await clearMails()
	occ('user:setting', 'backup', 'files', 'quota', '1 KB')
	expect(await run(page)).toMatchObject({ status: 'failed', error: expect.stringContaining('Speicherplatz') })
	// Dasselbe Problem am selben Tag nur einmal.
	await run(page)
	expect((await mails()).map((mail) => mail.Subject)).toEqual(['Nextcloud: Zu wenig Speicherplatz für das Datenbank-Backup'])
	occ('user:setting', 'backup', 'files', 'quota', 'none')
	expect((await run(page)).status).toBe('ok')
	expect((await mails()).map((mail) => mail.Subject)).toContain('Nextcloud: Datenbank-Backup läuft wieder')
	const { ocs } = await (await fetchAs('admin', 'GET', '/ocs/v2.php/apps/notifications/api/v2/notifications?format=json')).json()
	expect(ocs.data.map((entry) => entry.subject)).toContain('Zu wenig Speicherplatz für das Datenbank-Backup')
})

test('Fehlendes Ziel und abgebrochener Lauf werden gemeldet', async ({ page }) => {
	await clearMails()
	await dav('backup').remove(FOLDER)
	expect(await run(page)).toMatchObject({ status: 'failed', error: expect.stringContaining('Ordner für die Sicherungen fehlt') })
	expect((await mails()).map((mail) => mail.Subject)).toEqual(['Nextcloud: Datenbank-Backup fehlgeschlagen'])
	await json(await save(page))

	// Eine Freigabe in einem anderen Konto ist kein gültiges Ziel, auch wenn sie beschreibbar ist.
	await dav('normal').mkdir('/Geteilt')
	await fetchAs('normal', 'POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares', {
		body: new URLSearchParams({ path: '/Geteilt', shareType: '0', shareWith: 'backup', permissions: '15' }),
	})
	await expect.poll(() => dav('backup').exists('/Geteilt')).toBe(true)
	expect((await json(await save(page, { path: '/Geteilt' }), 422)).message).toContain('nicht in einer Freigabe')
	expect((await json(await save(page, { path: '/' }), 422)).message).toContain('Ordner angeben')
	expect((await json(await save(page, { start: '03:00' }), 422)).message).toContain('aufeinander folgen')

	// So sieht es aus, wenn der Server den Lauf mittendrin beendet hat.
	sql(`INSERT INTO oc_rde_nca_backup (status, created_at) VALUES ('running', ${Math.floor(Date.now() / 1000) - 60})`)
	expect((await run(page)).status).toBe('ok')
	const { backups } = await json(await api(page, 'GET', '/api/backup'))
	expect(backups.some((entry) => entry.error?.includes('abgebrochen'))).toBe(true)
	expect(backups.every((entry) => entry.status !== 'running')).toBe(true)
})

test('Aufräumen löscht nur eigene, abgelaufene Sicherungen und umgeht den Papierkorb', async ({ page }) => {
	const files = dav('backup')
	await files.put(`${FOLDER}/nextcloud-db_2020-01-01_0130.rdebak`, 'fremde Datei')
	const ids = []
	for (let i = 0; i < 3; i++) {
		const entry = await run(page)
		expect(entry.status).toBe('ok')
		// Sonst räumt schon die nächste Sicherung desselben Tages diese hier weg.
		await json(await api(page, 'PUT', `/api/backup/${entry.id}/keep`, { data: { keep: true } }))
		ids.push(entry)
	}
	// Alle drei auf denselben Tag vor fünf Jahren legen: Behalten würde höchstens einer davon, hier keiner.
	sql(`UPDATE oc_rde_nca_backup SET created_at = 1640000000 + id WHERE id IN (${ids.map(({ id }) => id).join()})`)
	for (let i = 1; i <= 12; i++) {
		sql(`INSERT INTO oc_rde_nca_backup (status, name, created_at, keep) VALUES ('ok', 'x', ${1700000000 + i * 31 * 86400}, 1)`)
	}
	const [first, renamed, kept] = ids
	await files.move(`${FOLDER}/${renamed.name}`, `${FOLDER}/Umbenannt.rdebak`)
	for (const { id } of [first, renamed]) {
		await json(await api(page, 'PUT', `/api/backup/${id}/keep`, { data: { keep: false } }))
	}
	expect((await run(page)).status).toBe('ok')

	const names = await files.list(FOLDER)
	expect(names).not.toContain(first.name)
	expect(names).toContain('Umbenannt.rdebak')
	expect(names).toContain(kept.name)
	expect(names).toContain('nextcloud-db_2020-01-01_0130.rdebak')
	const trash = await (await fetchAs('backup', 'PROPFIND', '/remote.php/dav/trashbin/backup/trash', { headers: { Depth: '1' } })).text()
	expect(trash).not.toContain(first.name)
})

test('Die Cron-Adresse stößt nur Fälliges an', async ({ page, request }) => {
	const { cronUrl } = await json(await api(page, 'GET', '/api/backup'))
	const wrong = cronUrl.replace(/[0-9a-f]{48}$/, '0'.repeat(48))
	expect((await request.get(wrong)).status()).toBe(404)
	const call = async () => {
		const response = await request.get(cronUrl)
		expect(response.status()).toBe(204)
		expect(await response.text()).toBe('')
	}
	const count = async () => (await json(await api(page, 'GET', '/api/backup'))).backups.length

	// Heute ist schon gesichert, also passiert nichts.
	const before = await count()
	await call()
	expect(await count()).toBe(before)

	// Noch keine Sicherung heute und mitten im Zeitfenster: erst sichern, im nächsten Aufruf prüfen.
	sql("UPDATE oc_rde_nca_backup SET created_at = created_at - 172800 WHERE created_at > UNIX_TIMESTAMP() - 86400")
	const { timeZone } = await json(await api(page, 'GET', '/api/backup'))
	process.env.TZ = timeZone
	const at = (minutes) => clock(new Date(Date.now() + minutes * 60_000))
	test.skip(at(-5) > at(20), 'Rund um Mitternacht gibt es kein passendes Zeitfenster')
	await json(await save(page, { start: at(-5), retryUntil: at(10), alarm: at(20) }))
	await call()
	expect((await json(await api(page, 'GET', '/api/backup'))).backups[0].status).toBe('written')
	await call()
	expect((await json(await api(page, 'GET', '/api/backup'))).backups[0].status).toBe('ok')

	// Nach der Frist ohne Sicherung: Meldung.
	await clearMails()
	sql("UPDATE oc_rde_nca_backup SET created_at = created_at - 172800 WHERE created_at > UNIX_TIMESTAMP() - 86400")
	sql("UPDATE oc_appconfig SET configvalue = '1700000000' WHERE appid='rde_nextcloud_administration' AND configkey='backup_password_since'")
	await configCache()
	test.skip(at(-15) > at(-5), 'Rund um Mitternacht gibt es kein passendes Zeitfenster')
	await json(await save(page, { start: at(-15), retryUntil: at(-10), alarm: at(-5) }))
	await call()
	await call()
	expect((await mails()).map((mail) => mail.Subject)).toEqual(['Nextcloud: Datenbank-Backup fehlt'])
	expect((await json(await api(page, 'GET', '/api/backup'))).warning).toContain('Die letzte geprüfte Sicherung ist vom')

	// Ein neuer Schlüssel macht die alte Adresse ungültig.
	const renewed = await json(await api(page, 'POST', '/api/backup/cronkey'))
	expect(renewed.cronUrl).not.toBe(cronUrl)
	expect((await request.get(cronUrl)).status()).toBe(404)
	expect((await request.get(renewed.cronUrl)).status()).toBe(204)
})

test('occ sichert ebenfalls', async () => {
	expect(occ('rde:backup')).toContain('Gesichert und geprüft: nextcloud-db_')
})
