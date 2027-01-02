import { expect, test } from '@playwright/test'
import { api, dav, password, session } from './helpers.js'

// Nacheinander und admin zuletzt: Er greift auf die Dateien von sortierer zu. Dessen erste Anmeldung
// muss dann fertig sein, sonst sperren sich beide beim Anlegen der Startdateien.
test.describe.configure({ mode: 'serial' })

for (const user of ['normal', 'sortierer', 'admin']) {
	test(`${user} anmelden`, async ({ page }) => {
		// Die erste Anmeldung eines Kontos legt dessen Dateien an und dauert auf langsamen Rechnern länger.
		test.setTimeout(90_000)
		await page.goto('/index.php/login')
		await page.locator('#user').fill(user)
		await page.locator('#password').fill(password(user))
		await page.locator('button[type=submit]').first().click()
		await page.waitForURL((url) => !url.pathname.includes('/login'), { waitUntil: 'commit' })
		await page.context().storageState({ path: session(user) })

		if (user === 'admin') {
			expect((await api(page, 'PUT', '/api/settings', { data: { sortAccount: 'sortierer' } })).status()).toBe(200)
			// Jede Testdatei bekommt eigene Eingänge, damit sie gleichzeitig laufen können.
			const files = dav('sortierer')
			await files.remove('/Test')
			for (const path of ['/Test', '/Test/Viele', '/Test/Regeln', '/Test/Oberfläche', '/Test/Ablage']) {
				await files.mkdir(path)
			}
			const folders = await (await api(page, 'GET', '/api/settings/folders')).json()
			const inboxes = folders.filter(({ path }) => /^\/Test\/(Viele|Regeln|Oberfläche)$/.test(path)).map(({ id }) => id)
			expect(inboxes).toHaveLength(3)
			expect((await api(page, 'PUT', '/api/settings/inboxes', { data: { inboxes } })).status()).toBe(200)
		}
	})
}
