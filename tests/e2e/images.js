import { test } from '@playwright/test'
import { api, APP, configCache, dav, pdf, session, shell, sql } from './helpers.js'

// Bilder für die Anleitung, nur mit Beispieldaten: BILDER=1 npx playwright test
test.describe.configure({ mode: 'serial' })
test.use({ viewport: { width: 1280, height: 800 } })
const shot = async (page, name, options) => {
	await page.waitForTimeout(800)
	await page.screenshot({ path: `docs/bilder/${name}.png`, ...options })
}

test.describe('Admin', () => {
	test.use({ storageState: session('admin') })
	test('Einstellungen und Backup', async ({ page }) => {
		sql('DELETE FROM oc_rde_nca_backup; DELETE FROM oc_rde_nca_sort')
		const files = dav('sortierer')
		await files.remove('/Test')
		for (const path of ['/Scans', '/E-Mail-Anhänge', '/Ablage', '/Ablage/Rechnungen', '/Ablage/Versicherungen']) {
			await files.mkdir(path)
		}
		await files.put('/Scans/Rechnung Beispielwerke.pdf', pdf('Rechnung Beispiel', { pages: 2 }), 1_798_000_000)
		await files.put('/Scans/Scan_0002.pdf', pdf('Beispiel 2'), 1_798_000_100)
		const folders = await (await api(page, 'GET', '/api/settings/folders')).json()
		await api(page, 'PUT', '/api/settings/inboxes', { data: { inboxes: folders.filter(({ path }) => ['/Scans', '/E-Mail-Anhänge'].includes(path)).map(({ id }) => id) } })
		await api(page, 'PUT', '/api/backup/settings', { data: { account: 'backup', path: 'Datenbank-Backup', start: '01:30', retryUntil: '02:30', alarm: '02:45', recipients: ['admin'] } })
		const { password } = await (await api(page, 'POST', '/api/backup/password', { data: {} })).json()
		await api(page, 'POST', '/api/backup/password/confirm', { data: { password } })
		await configCache()
		shell(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'rde:backup'])
		shell(['-u', 'www-data', 'nextcloud', 'php', 'occ', 'rde:systemcheck'])

		await page.goto(APP + '/#/einstellungen')
		await page.locator('tr[data-check]').first().waitFor()
		await shot(page, 'einstellungen')
		await page.goto(APP + '/#/backup')
		await page.locator('tr[data-status=ok]').waitFor()
		// Adresse und Schlüssel der Cron-Adresse gehören nicht ins Bild.
		await shot(page, 'backup')
	})
})

test.describe('Sortierkonto', () => {
	test.use({ storageState: session('sortierer') })
	test('Sortieren', async ({ page }) => {
		await page.goto(APP + '/#/sortieren')
		await page.locator('.preview canvas[data-rendered="1"]').waitFor()
		await shot(page, 'sortieren')
	})
})
