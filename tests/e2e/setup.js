import { expect, test } from '@playwright/test'
import { api, session } from './helpers.js'

const PASSWORDS = { admin: 'admin-Test-2027' }

for (const user of ['admin', 'sortierer', 'normal']) {
	test(`${user} anmelden`, async ({ page }) => {
		await page.goto('/index.php/login')
		await page.locator('#user').fill(user)
		await page.locator('#password').fill(PASSWORDS[user] ?? 'konto-Test-2027')
		await page.locator('button[type=submit]').first().click()
		await page.waitForURL((url) => !url.pathname.includes('/login'))
		if (user === 'admin') {
			expect((await api(page, 'PUT', '/api/settings', { data: { sortAccount: 'sortierer' } })).status()).toBe(200)
		}
		await page.context().storageState({ path: session(user) })
	})
}
