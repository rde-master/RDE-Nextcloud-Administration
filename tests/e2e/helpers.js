import { expect } from '@playwright/test'

export const APP = '/index.php/apps/rde_nextcloud_administration'
export const ADMIN_APIS = ['/api/settings', '/api/accounts', '/api/systemcheck']
export const session = (user) => `test-results/.sessions/${user}.json`

/** Ruft die Schnittstelle aus der Anmeldung heraus auf, mit oder ohne CSRF-Schlüssel. */
export async function api(page, method, path, { data, csrf = true } = {}) {
	const token = csrf ? (await (await page.request.get('/index.php/csrftoken')).json()).token : null
	return page.request.fetch(APP + path, { method, data, headers: token ? { requesttoken: token } : {} })
}

/** IDs der Apps, die Nextcloud diesem Konto im Menü anbietet. */
export async function menuApps(page) {
	const response = await page.request.get('/ocs/v2.php/core/navigation/apps?format=json', { headers: { 'OCS-APIRequest': 'true' } })
	expect(response.status()).toBe(200)
	return (await response.json()).ocs.data.map((entry) => entry.id)
}
