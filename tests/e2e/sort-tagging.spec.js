import { expect, test } from '@playwright/test'
import { api, APP, dav, fetchAs, pdf, session } from './helpers.js'

test.use({ storageState: session('sortierer') })

const json = async (response, status = 200) => {
	expect(response.status(), (await response.text()).slice(0, 200)).toBe(status)
	return response.json()
}
const folderId = async (page, path) => (await json(await api(page, 'GET', '/api/sort/folders'))).find((entry) => entry.path === path).id
const untagged = async (page, folder, recursive = 1) => json(await api(page, 'GET', `/api/tagging/files?folder=${folder}&recursive=${recursive}`))
const names = ({ files }) => files.map((file) => file.name)
const tag = (page, data) => api(page, 'POST', '/api/tagging', { data })

test('Nur ungetaggte PDFs werden gefunden, getaggt und wieder zurückgenommen', async ({ page }) => {
	const files = dav('sortierer')
	for (const path of ['/Test/Taggen API', '/Test/Taggen API/Unten']) {
		await files.mkdir(path)
	}
	await files.put('/Test/Taggen API/A.pdf', pdf('A'))
	await files.put('/Test/Taggen API/B.PDF', pdf('B'))
	await files.put('/Test/Taggen API/Notiz.txt', 'kein PDF')
	await files.put('/Test/Taggen API/._A.pdf', 'Beiwerk von macOS')
	await files.put('/Test/Taggen API/Unten/C.pdf', pdf('C'))
	const folder = await folderId(page, '/Test/Taggen API')

	expect(names(await untagged(page, folder))).toEqual(['A.pdf', 'B.PDF', 'C.pdf'])
	const { files: [a, b], total } = await untagged(page, folder, 0)
	expect(total).toBe(2)
	expect(a.path).toBe('/Test/Taggen API/A.pdf')
	expect(Buffer.from(await (await api(page, 'GET', `/api/tagging/files/${a.id}/content`)).body()).equals(pdf('A'))).toBe(true)

	const result = await json(await tag(page, { files: [a.id], newTags: ['Taggen API'] }))
	expect(result).toMatchObject({ done: [a.id], skipped: [], failed: [] })
	const ids = result.tags.map((entry) => entry.id)
	expect(names(await untagged(page, folder))).toEqual(['B.PDF', 'C.pdf'])

	// Inzwischen Getaggtes bleibt unberührt, Unbekanntes wird gemeldet.
	expect(await json(await tag(page, { files: [a.id, b.id, 999999999], tags: ids }))).toMatchObject({ done: [b.id], skipped: [a.id], failed: [999999999] })
	expect(await json(await api(page, 'POST', '/api/tagging/undo', { data: { files: [a.id, b.id], tags: ids } }))).toEqual({ failed: [] })
	expect(names(await untagged(page, folder))).toEqual(['A.pdf', 'B.PDF', 'C.pdf'])
	expect((await files.read('/Test/Taggen API/A.pdf')).equals(pdf('A'))).toBe(true)
})

test('Falsche Angaben und fremde Dateien werden abgelehnt', async ({ page }) => {
	const files = dav('sortierer')
	await files.mkdir('/Test/Taggen Regeln')
	await files.put('/Test/Taggen Regeln/A.pdf', pdf('A'))
	const folder = await folderId(page, '/Test/Taggen Regeln')
	const [{ id }] = (await untagged(page, folder)).files

	await json(await tag(page, { files: [id] }), 422)
	await json(await tag(page, { files: [], newTags: ['x'] }), 422)
	await json(await tag(page, { files: Array.from({ length: 51 }, (_, i) => i + 1), newTags: ['x'] }), 422)
	await json(await tag(page, { files: [id], tags: ['999999'] }), 422)
	await json(await tag(page, { files: [id], newTags: [' '] }), 422)
	expect((await api(page, 'POST', '/api/tagging', { data: { files: [id], newTags: ['x'] }, csrf: false })).status()).toBe(412)
	await json(await api(page, 'GET', '/api/tagging/files?folder=999999999'), 404)

	// Datei eines anderen Kontos
	await dav('normal').put('/Fremd.pdf', pdf('Fremd'))
	const foreign = await dav('normal').fileId('/Fremd.pdf')
	await json(await api(page, 'GET', `/api/tagging/files/${foreign}/content`), 404)
	expect((await json(await tag(page, { files: [foreign], newTags: ['Taggen Regeln'] }))).failed).toEqual([foreign])

	// Nur lesbar freigegeben: taucht nicht auf
	await dav('normal').mkdir('/Taggen nur lesen')
	await dav('normal').put('/Taggen nur lesen/Lesen.pdf', pdf('Lesen'))
	const share = await fetchAs('normal', 'POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json', {
		headers: { 'Content-Type': 'application/json' },
		body: JSON.stringify({ path: '/Taggen nur lesen', shareType: 0, shareWith: 'sortierer', permissions: 1 }),
	})
	expect(share.status).toBe(200)
	const all = await untagged(page, await folderId(page, '/'))
	expect(names(all)).toContain('A.pdf')
	expect(names(all)).not.toContain('Lesen.pdf')
	await dav('normal').remove('/Taggen nur lesen')
})

test('Übersicht in der Oberfläche: wählen, ansehen, taggen, zurücknehmen', async ({ page }) => {
	const errors = []
	page.on('pageerror', (error) => errors.push(error.message))
	const files = dav('sortierer')
	for (const path of ['/Test/Taggen UI', '/Test/Taggen UI/Unten']) {
		await files.mkdir(path)
	}
	// Mehr als ein Aufruf des Servers auf einmal annimmt
	const uploads = Array.from({ length: 53 }, (_, i) => `/Test/Taggen UI/Brief ${String(i + 1).padStart(2, '0')}.pdf`)
	while (uploads.length > 0) {
		await Promise.all(uploads.splice(0, 4).map((path) => files.put(path, pdf('Brief'))))
	}
	await files.put('/Test/Taggen UI/Unten/Tief.pdf', pdf('Tief'))

	await page.goto(APP + '/#/ohne-tags')
	await page.getByLabel('Ordner suchen').fill('taggen ui')
	await page.getByRole('button', { name: '/Test/Taggen UI', exact: true }).click()
	const count = page.locator('[data-test=tagging-count]')
	await expect(count).toHaveText('Alle auswählen (0 von 54)')
	await page.getByText('Unterordner einbeziehen').click()
	await expect(count).toHaveText('Alle auswählen (0 von 53)')

	await page.getByRole('button', { name: /Brief 02\.pdf/ }).click()
	await expect(page.locator('.preview canvas')).toHaveAttribute('data-rendered', '1')

	const submit = page.getByRole('button', { name: /taggen$/ })
	await expect(submit).toBeDisabled()
	await page.getByLabel('/Test/Taggen UI/Brief 01.pdf auswählen').check()
	await page.getByLabel('Tags', { exact: true }).fill('Übersicht')
	await page.getByRole('option').filter({ hasText: /Übersicht/ }).click()
	await expect(submit).toHaveText('1 Dokument taggen')
	await page.screenshot({ path: 'test-results/ohne-tags.png' })
	await submit.click()
	const last = page.locator('[data-test=tagging-last]')
	await expect(last).toContainText('1 Dokument getaggt mit: Übersicht.')
	await expect(count).toHaveText('Alle auswählen (0 von 52)')

	// Die Tags bleiben für die nächsten gewählt.
	await count.click()
	await expect(submit).toHaveText('52 Dokumente taggen')
	await submit.click()
	await expect(last).toContainText('52 Dokumente getaggt mit: Übersicht.', { timeout: 20_000 })
	await expect(page.getByText('Alles getaggt')).toBeVisible()

	await last.getByRole('button', { name: 'Rückgängig' }).click()
	await expect(last).toContainText('Zurückgenommen.', { timeout: 20_000 })
	await expect(count).toHaveText('Alle auswählen (0 von 52)')
	expect(errors).toEqual([])
})
