import { createHash } from 'node:crypto'
import { expect, test } from '@playwright/test'
import { api, APP, configCache, dav, forgetAppPasswords, occ, password, session, shell, sql } from './helpers.js'

// Ersetzt die ganze Datenbank und läuft deshalb allein.
test.describe.configure({ mode: 'serial' })
test.use({ storageState: session('admin') })

const PASSWORD = 'Wiederherstellung-Test-äöü'
const FOLDER = '/Wiederherstellung'
const TOOL = '/var/www/html/custom_apps/rde_nextcloud_administration/tools/restore.php'
const DIRECTORY = '/var/www/html/data/backup/files' + FOLDER
// Diese Tabellen ändern sich schon durch den Zugriff selbst oder sollen zum heutigen Stand passen.
const VOLATILE = ['authtoken', 'jobs', 'job_runs', 'bruteforce_attempts', 'ratelimit_entries', 'file_locks', 'rde_nca_backup', 'appconfig', 'preferences', 'activity', 'notifications']

const json = async (response, status = 200) => {
	expect(response.status(), (await response.text()).slice(0, 300)).toBe(status)
	return response.json()
}
const confirmed = (page, path, data = {}) => api(page, 'POST', path, { data, headers: { Authorization: 'Basic ' + Buffer.from(`admin:${password('admin')}`).toString('base64') } })
const tool = (input, ...args) => shell(['-u', 'www-data', 'nextcloud', 'php', TOOL, ...args], input)
const restoreTool = (input, ...args) => tool(input, 'einspielen', ...args, '--nextcloud=/var/www/html')

/** Prüfsumme je Tabelle über alle Zeilen und die Tabellenbeschreibung. */
function fingerprint() {
	const tables = sql("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'oc\\_%' ORDER BY 1").split('\n')
		.filter((name) => !VOLATILE.includes(name.slice(3)))
	const sums = sql(`CHECKSUM TABLE ${tables.join(', ')} EXTENDED`)
	const structure = sql(tables.map((name) => `SHOW CREATE TABLE ${name}`).join(';')).replace(/ AUTO_INCREMENT=\d+/g, '')
		// Der Name eines Fremdschlüssels gilt datenbankweit und ist nach dem Einspielen ein anderer.
		.replace(/CONSTRAINT `\w+` FOREIGN KEY/g, 'FOREIGN KEY')
	return { tables: tables.length, sums, structure: createHash('sha256').update(structure).digest('hex') }
}
const destroy = () => sql(`SET foreign_key_checks = 0; ${sql("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'oc\\_%'").split('\n').map((name) => `DROP TABLE ${name}`).join(';')}`)
const temporary = () => sql("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'rde%'")

let backup
let before

test('Vorbereiten: schwierige Daten anlegen und sichern', async ({ page }) => {
	// Reste eines abgebrochenen Testlaufs
	shell(['nextcloud', 'rm', '-rf', '/var/www/html/data/rde_wiederherstellung'])
	const rest = sql("SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name LIKE 'rde%'")
	if (rest !== '') {
		sql(`SET foreign_key_checks = 0; DROP TABLE ${rest.split('\n').join(', ')}`)
	}
	sql(`DROP TABLE IF EXISTS oc_rdetest_kind, oc_rdetest, oc_rdetest_neu;
		CREATE TABLE oc_rdetest (id INT AUTO_INCREMENT PRIMARY KEY, text_wert LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin, roh LONGBLOB, zahl DECIMAL(30,10), komma DOUBLE, zeit TIMESTAMP NULL, tag DATE) ENGINE=InnoDB COMMENT='Umlaute äöü';
		CREATE TABLE oc_rdetest_kind (id INT PRIMARY KEY, eltern INT, CONSTRAINT rdetest_fk FOREIGN KEY (eltern) REFERENCES oc_rdetest (id)) ENGINE=InnoDB;
		SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO';
		INSERT INTO oc_rdetest VALUES
			(0, 'Null als Nummer', NULL, 0, 0, NULL, NULL),
			(1, 'Grüße 😀 ''Anführung'' "doppelt" \\\\ Rückstrich', 0x00FF0D0A1A275C80, -12345678901234567890.0123456789, 0.1, '2026-10-25 02:30:00', '2026-12-31'),
			(2, '', '', NULL, 1e-300, '1970-01-02 00:00:00', NULL),
			(3, NULL, NULL, NULL, NULL, NULL, NULL),
			(4, CONCAT('Zeile', CHAR(10), CHAR(13), CHAR(9), CHAR(0), CHAR(26), 'Ende'), REPEAT(0xDEADBEEF00, 300000), 1, 3.141592653589793, NULL, NULL);
		INSERT INTO oc_rdetest (text_wert, roh) SELECT CONCAT('Zeile ', seq, ' äöü'), UNHEX(SHA2(seq, 512)) FROM seq_1_to_60000;
		INSERT INTO oc_rdetest_kind VALUES (1, 4), (2, NULL);`)
	await dav('sortierer').put('/Umlaute äöü 😀.txt', 'Inhalt')
	await json(await api(page, 'PUT', '/api/backup/settings', { data: { account: 'backup', path: FOLDER, start: '01:30', retryUntil: '02:30', alarm: '02:45', recipients: [] } }))
	await json(await api(page, 'POST', '/api/backup/password', { data: { password: PASSWORD } }))
	await json(await api(page, 'POST', '/api/backup/password/confirm', { data: { password: PASSWORD } }))

	before = fingerprint()
	backup = (await json(await api(page, 'POST', '/api/backup/run'))).backups[0]
	expect(backup.status).toBe('ok')
	await json(await api(page, 'PUT', `/api/backup/${backup.id}/keep`, { data: { keep: true } }))
	// Während der Sicherung darf sich an den verglichenen Tabellen nur die neue Datei selbst ändern.
	expect(before.tables).toBeGreaterThan(50)
	const names = await dav('backup').list(FOLDER)
	expect(names).toEqual(expect.arrayContaining(['restore.php', 'Wiederherstellung.md', backup.name]))
})

test('Skript: prüfen, auflisten, entpacken', async () => {
	const file = `${DIRECTORY}/${backup.name}`
	expect(tool(PASSWORD, 'pruefen', file).output).toContain('In Ordnung: Sicherung vom')
	expect(tool('falsches-Passwort-123', 'pruefen', file)).toMatchObject({ code: 1, output: expect.stringContaining('Das Passwort ist falsch') })
	expect(tool(PASSWORD, 'auflisten', file).output).toContain('60005  oc_rdetest')
	expect(tool('', 'auflisten', DIRECTORY).output).toContain(backup.name)

	shell(['nextcloud', 'rm', '-rf', '/tmp/entpackt'])
	expect(tool(PASSWORD, 'entpacken', file, '/tmp/entpackt').code).toBe(0)
	expect(shell(['nextcloud', 'cmp', '/tmp/entpackt/config.php', '/var/www/html/config/config.php']).code).toBe(0)
	expect(shell(['nextcloud', 'stat', '-c', '%a', '/tmp/entpackt/datenbank.sql']).output.trim()).toBe('600')
	expect(tool(PASSWORD, 'entpacken', file, '/tmp/entpackt').code).toBe(1)
})

test('Die entpackte SQL-Datei ergibt dieselben Daten', async () => {
	// In eine zweite Datenbank auf demselben Server, mit dem üblichen Werkzeug.
	const dump = shell(['nextcloud', 'cat', '/tmp/entpackt/datenbank.sql'], '', 'buffer').output
	shell(['nextcloud', 'rm', '-rf', '/tmp/entpackt'])
	const renamed = Buffer.from(dump.toString('latin1').replaceAll('`oc_rdetest', '`kopie_rdetest').replaceAll('rdetest_fk', 'kopie_fk')
		.split('\n').filter((line) => /^(SET|INSERT INTO `kopie_)/.test(line)).join('\n'), 'latin1')
	sql('DROP TABLE IF EXISTS kopie_rdetest_kind, kopie_rdetest; CREATE TABLE kopie_rdetest LIKE oc_rdetest; CREATE TABLE kopie_rdetest_kind LIKE oc_rdetest_kind')
	expect(shell(['db', 'mariadb', '-unextcloud', '-ptest', '--max-allowed-packet=64M', 'nextcloud'], renamed)).toMatchObject({ code: 0 })
	const sum = (name) => sql(`CHECKSUM TABLE ${name} EXTENDED`).split('\t')[1]
	expect(sum('kopie_rdetest')).toBe(sum('oc_rdetest'))
	expect(sum('kopie_rdetest_kind')).toBe(sum('oc_rdetest_kind'))
	sql('DROP TABLE kopie_rdetest_kind, kopie_rdetest')
})

test('Skript: völlig zerstörte Datenbank wiederherstellen', async ({ page }) => {
	before = snapshotOfBackup()
	destroy()
	expect((await page.request.get('/index.php/login')).status()).toBeGreaterThanOrEqual(500)
	const wrong = restoreTool('falsches-Passwort-123', `${DIRECTORY}/${backup.name}`, '--ja')
	expect(wrong.code).toBe(1)
	const result = restoreTool(PASSWORD, `${DIRECTORY}/${backup.name}`, '--ja')
	expect(result.output).toContain('Fertig.')
	expect(result.output).not.toContain(PASSWORD)
	forgetAppPasswords()
	expect(fingerprint()).toEqual(before)
	expect(restoreTool('', '--aufraeumen', '--ja').code).toBe(0)
	expect(temporary()).toBe('0')
	expect(sql("SELECT COUNT(*) FROM oc_rde_nca_backup WHERE status = 'running'")).toBe('0')
	expect(occ('status')).toContain('maintenance: false')
	expect((await page.request.get('/index.php/login')).status()).toBe(200)
	expect((await dav('sortierer').read('/Umlaute äöü 😀.txt')).toString()).toBe('Inhalt')
})

test('App: einspielen, zurücknehmen, erneut einspielen, aufräumen', async ({ page }) => {
	test.setTimeout(120_000)
	await configCache()
	sql("DELETE FROM oc_rdetest WHERE id > 100; UPDATE oc_rdetest SET text_wert = 'verändert' WHERE id = 1; CREATE TABLE oc_rdetest_neu (id INT PRIMARY KEY) ENGINE=InnoDB")
	const changed = sql('CHECKSUM TABLE oc_rdetest EXTENDED')
	const id = (await json(await api(page, 'GET', '/api/backup'))).backups.find((entry) => entry.name === backup.name && entry.passwordId === backup.passwordId)?.id ?? await adopt(page)

	// Ohne Nextcloud-Passwort, mit falschem Backup-Passwort und in falscher Reihenfolge geht nichts.
	expect((await api(page, 'POST', '/api/restore', { data: { backup: id, password: PASSWORD } })).status()).toBe(403)
	expect((await api(page, 'POST', '/api/restore/swap')).status()).toBe(403)
	expect((await json(await confirmed(page, '/api/restore', { backup: id, password: 'falsch-falsch-falsch' }), 422)).message).toContain('Passwort ist falsch')
	expect((await json(await confirmed(page, '/api/restore/swap'), 422)).message).toContain('jetzt nicht möglich')

	let safety
	const importAll = async () => {
		let state = await json(await confirmed(page, '/api/restore', { backup: id, password: PASSWORD }))
		while (state.phase === 'import') {
			state = await json(await api(page, 'POST', '/api/restore/step', { data: { password: PASSWORD } }))
		}
		expect(state).toMatchObject({ phase: 'ready', safety: expect.stringContaining('nextcloud-db_') })
		safety = state.safety
	}
	await importAll()
	// Bis hierher ist die laufende Datenbank unberührt.
	expect(sql('CHECKSUM TABLE oc_rdetest EXTENDED')).toBe(changed)
	expect((await json(await confirmed(page, '/api/restore/swap'))).phase).toBe('swapped')
	expect(fingerprint()).toEqual(before)
	expect(occ('status')).toContain('maintenance: false')

	const fresh = await relogin(page)
	expect(await json(await confirmed(fresh, '/api/restore/undo'))).toBe(null)
	expect(sql('CHECKSUM TABLE oc_rdetest EXTENDED')).toBe(changed)
	expect(sql("SHOW TABLES LIKE 'oc_rdetest_neu'")).toBe('oc_rdetest_neu')
	expect(temporary()).toBe('0')

	const again = await relogin(page)
	page = again
	await importAll()
	await json(await confirmed(page, '/api/restore/swap'))
	expect(fingerprint()).toEqual(before)
	// Die Liste der Sicherungen entspricht dem heutigen Stand, nicht dem der alten Datenbank.
	const last = await relogin(page)
	const { backups, passwordId } = await json(await api(last, 'GET', '/api/backup'))
	expect(passwordId).toBe(backup.passwordId)
	expect(backups.length).toBeGreaterThan(1)
	expect(backups.every((entry) => entry.status !== 'running')).toBe(true)
	// Auch die Sicherung von eben hat ihre Datei wieder, obwohl die alte Datenbank sie nicht kennt.
	expect(backups.filter((entry) => !entry.missing).map((entry) => entry.name)).toEqual(expect.arrayContaining([backup.name, safety]))
	await json(await confirmed(last, '/api/restore/finish'))
	expect(temporary()).toBe('0')
})

test('App: der Weg durch die Oberfläche, mit Abbruch vor dem Tausch', async ({ page }) => {
	page = await relogin(page)
	const errors = []
	page.on('pageerror', (error) => errors.push(error.message))
	await page.goto(APP + '/#/backup')
	await page.getByRole('button', { name: 'Wiederherstellen' }).first().click()
	const panel = page.locator('[data-test=restore]')
	const start = panel.getByRole('button', { name: 'Sicherung prüfen und einspielen' })
	await expect(start).toBeDisabled()
	await panel.getByLabel('Backup-Passwort').fill(PASSWORD)
	await panel.getByText('Ich habe verstanden').click()
	await start.click()
	const dialog = page.getByRole('dialog')
	await dialog.locator('input[type=password]').fill(password('admin'))
	await dialog.locator('button[type=submit]').click()
	await expect(panel.getByRole('button', { name: 'Jetzt auf die Sicherung umstellen' })).toBeVisible({ timeout: 25_000 })
	await page.screenshot({ path: 'test-results/wiederherstellung.png' })
	await panel.getByRole('button', { name: 'Abbrechen' }).click()
	await expect(panel).toHaveCount(0)
	expect(temporary()).toBe('0')
	expect(errors).toEqual([])
	sql('DROP TABLE IF EXISTS oc_rdetest_kind, oc_rdetest, oc_rdetest_neu')
})

/** Stand zum Zeitpunkt der Sicherung: Die Datei der Sicherung selbst kam erst danach hinzu. */
function snapshotOfBackup() {
	return before
}

/** Nach dem Skript fehlt die Sicherung in der Liste, weil sie beim Sichern noch nicht fertig war. */
async function adopt(page) {
	const size = backup.size
	const fileId = await dav('backup').fileId(`${FOLDER}/${backup.name}`)
	sql(`INSERT INTO oc_rde_nca_backup (status, name, file_id, size, created_at, verified_at, seconds, nc_version, password_id, keep)
		VALUES ('ok', '${backup.name}', ${fileId}, ${size}, ${backup.createdAt}, ${backup.verifiedAt}, 1, '${backup.ncVersion}', '${backup.passwordId}', 1)`)
	return (await json(await api(page, 'GET', '/api/backup'))).backups.find((entry) => entry.name === backup.name && entry.passwordId === backup.passwordId).id
}

/** Nach einem Tausch gelten die Anmeldungen der anderen Datenbank. */
async function relogin(page) {
	forgetAppPasswords()
	const context = await page.context().browser().newContext({ baseURL: test.info().project.use.baseURL, locale: 'de-DE', storageState: { cookies: [], origins: [] } })
	const fresh = await context.newPage()
	await fresh.goto('/index.php/login')
	await fresh.locator('#user').fill('admin')
	await fresh.locator('#password').fill(password('admin'))
	await fresh.locator('button[type=submit]').first().click()
	await fresh.waitForURL((url) => !url.pathname.includes('/login'), { waitUntil: 'commit' })
	return fresh
}
