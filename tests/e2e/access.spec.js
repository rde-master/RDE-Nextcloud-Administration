import { expect, test } from '@playwright/test'
import { ADMIN_APIS, api, APP, menuApps, session } from './helpers.js'

const SORT_APIS = ['/api/sort/inboxes', '/api/tagging/files?folder=1', '/api/tagging/files/1/content']

test.describe('Admin', () => {
	test.use({ storageState: session('admin') })

	test('sieht nur die Verwaltungsbereiche', async ({ page }) => {
		await page.goto(APP + '/')
		await expect(page.getByRole('navigation', { name: 'Bereiche' }).getByRole('link'))
			.toHaveText(['Datenbank-Backup', 'Einstellungen und Systemprüfung'])
		expect(await menuApps(page)).toContain('rde_nextcloud_administration')
		for (const path of SORT_APIS) {
			expect((await api(page, 'GET', path)).status(), path).toBe(403)
		}
		expect((await api(page, 'POST', '/api/tagging', { data: { files: [1], newTags: ['x'] } })).status()).toBe(403)
		for (const path of ADMIN_APIS) {
			expect((await api(page, 'GET', path)).status(), path).toBe(200)
		}
	})

	test('kann ohne CSRF-Schlüssel nichts ändern', async ({ page }) => {
		const response = await api(page, 'PUT', '/api/settings', { data: { sortAccount: 'normal' }, csrf: false })
		expect(response.status()).toBe(412)
		expect((await (await api(page, 'GET', '/api/settings')).json()).sortAccount.id).toBe('sortierer')
	})

	test('kann kein unbekanntes Konto festlegen', async ({ page }) => {
		expect((await api(page, 'PUT', '/api/settings', { data: { sortAccount: 'gibtsnicht' } })).status()).toBe(422)
	})
})

test.describe('Sortierkonto', () => {
	test.use({ storageState: session('sortierer') })

	test('sieht nur die Sortierbereiche', async ({ page }) => {
		await page.goto(APP + '/')
		await expect(page.getByRole('navigation', { name: 'Bereiche' }).getByRole('link')).toHaveText(['Sortieren', 'Ohne Tags', 'Verlauf'])
		expect((await api(page, 'GET', '/api/sort/inboxes')).status()).toBe(200)
		for (const path of ADMIN_APIS) {
			expect((await api(page, 'GET', path)).status(), path).toBe(403)
		}
		expect((await api(page, 'PUT', '/api/settings', { data: { sortAccount: 'normal' } })).status()).toBe(403)
		for (const path of ['run', 'password', 'password/confirm', 'cronkey', 'test', '1/verify']) {
			expect((await api(page, 'POST', `/api/backup/${path}`)).status(), path).toBe(403)
		}
	})

	test('erreicht die App über das Menü', async ({ page }) => {
		await page.goto('/index.php/apps/files/')
		await page.getByRole('button', { name: 'App-Menü öffnen' }).click()
		await page.getByRole('menuitem', { name: 'RDE-Administration' }).click()
		await page.waitForURL('**/apps/rde_nextcloud_administration/**')
	})
})

test.describe('Normales Konto', () => {
	test.use({ storageState: session('normal') })

	test('kommt nirgends hinein', async ({ page }) => {
		const apps = await menuApps(page)
		expect(apps).toContain('files')
		expect(apps).not.toContain('rde_nextcloud_administration')
		expect((await page.goto(APP + '/')).status()).toBe(403)
		for (const path of [...ADMIN_APIS, ...SORT_APIS]) {
			expect((await api(page, 'GET', path)).status(), path).toBe(403)
		}
	})
})

test('Ohne Anmeldung gibt es keinen Zugriff', async ({ request }) => {
	for (const path of [...ADMIN_APIS, ...SORT_APIS]) {
		const response = await request.get(APP + path, { headers: { Accept: 'application/json' }, maxRedirects: 0 })
		expect(response.status(), path).toBe(401)
	}
})
