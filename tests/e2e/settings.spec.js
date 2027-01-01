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

	// Eingangsordner ändern und wieder herstellen
	const before = (await (await api(page, 'GET', '/api/settings')).json()).inboxes
	const inboxes = page.getByLabel('Eingangsordner', { exact: true })
	await inboxes.fill('test ablage')
	await page.getByRole('option').filter({ hasText: /^\s*\/Test\/Ablage\s*$/ }).click()
	await page.getByRole('button', { name: 'Eingangsordner speichern' }).click()
	await expect(page.getByText('Eingangsordner gespeichert', { exact: true })).toBeVisible()
	expect((await (await api(page, 'GET', '/api/settings')).json()).inboxes).toHaveLength(before.length + 1)
	expect((await api(page, 'PUT', '/api/settings/inboxes', { data: { inboxes: [999999999] } })).status()).toBe(422)

	// Ein anderes Konto beginnt ohne Eingangsordner
	await page.getByLabel('Sortierkonto').fill('normal')
	await page.getByRole('option', { name: /normal/ }).click()
	await page.getByRole('button', { name: 'Speichern', exact: true }).click()
	await expect(page.getByText('Gespeichert', { exact: true })).toBeVisible()
	expect(await (await api(page, 'GET', '/api/settings')).json()).toMatchObject({ sortAccount: { id: 'normal' }, inboxes: [] })
	expect(errors).toEqual([])
})
