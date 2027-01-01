import { expect, test } from '@playwright/test'
import { api, APP, session } from './helpers.js'

test.use({ storageState: session('admin') })

test('Einstellungen und Systemprüfung funktionieren in der Oberfläche', async ({ page }) => {
	const errors = []
	page.on('pageerror', (error) => errors.push(error.message))
	await page.goto(APP + '/#/einstellungen')
	await expect(page.locator('[data-check=database]')).toContainText('In Ordnung')
	await expect(page.locator('[data-check=extensions_web]')).toContainText('Vollständig')
	await page.screenshot({ path: 'test-results/einstellungen.png' })

	await page.getByLabel('Sortierkonto').fill('normal')
	await page.getByRole('option', { name: /normal/ }).click()
	await page.getByRole('button', { name: 'Speichern' }).click()
	await expect(page.getByText('Gespeichert', { exact: true })).toBeVisible()
	expect((await (await api(page, 'GET', '/api/settings')).json()).sortAccount.id).toBe('normal')
	expect(errors).toEqual([])
})
