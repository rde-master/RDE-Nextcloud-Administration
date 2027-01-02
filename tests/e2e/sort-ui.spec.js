import { expect, test } from '@playwright/test'
import { APP, dav, pdf, session } from './helpers.js'

test.use({ storageState: session('sortierer') })

test('Der ganze Ablauf in der Oberfläche', async ({ page }) => {
	const errors = []
	page.on('pageerror', (error) => errors.push(error.message))
	page.on('request', (request) => {
		const { protocol, host } = new URL(request.url())
		if (protocol.startsWith('http') && !host.startsWith('localhost')) {
			errors.push('Fremder Server: ' + host)
		}
	})
	const files = dav('sortierer')
	// Lange Einträge teilt Nextcloud optisch in zwei Hälften, deshalb zählt der reine Text.
	const option = (text) => page.getByRole('option').filter({ hasText: text })
	const inbox = '/Test/Oberfläche'
	await files.put(`${inbox}/Eins.pdf`, pdf('Eins', { pages: 3 }), 1_700_000_001)
	await files.put(`${inbox}/Zwei.PDF`, pdf('Zwei'), 1_700_000_002)
	await files.put(`${inbox}/Defekt.pdf`, 'kein echtes PDF', 1_700_000_003)
	await files.put(`${inbox}/Geschützt.pdf`, pdf('Geheim', { encrypted: true }), 1_700_000_004)
	await files.mkdir('/Test/Ablage/Rechnungen UI')

	await page.goto(APP + '/#/sortieren')
	await page.getByLabel('Eingang', { exact: true }).click()
	await option(/Oberfläche/).click()
	const count = page.locator('[data-test=count]')
	const name = page.getByLabel('Name', { exact: true })
	const sort = page.getByRole('button', { name: 'Sortieren', exact: true })
	await expect(count).toHaveText('1/4')
	await expect(name).toHaveValue('Eins')
	await expect(sort).toBeDisabled()

	// Vorschau: gezeichnet, blättern, zoomen, drehen
	const canvas = page.locator('.preview canvas')
	const ink = () => canvas.evaluate((element) => {
		const { data } = element.getContext('2d').getImageData(0, 0, element.width, element.height)
		let dark = 0
		for (let i = 0; i < data.length; i += 4) {
			dark += data[i + 3] > 0 && data[i] < 100 ? 1 : 0
		}
		return dark
	})
	await expect(canvas).toHaveAttribute('data-rendered', '1')
	expect(await ink()).toBeGreaterThan(200)
	await page.getByRole('button', { name: 'Nächste Seite' }).click()
	await expect(page.getByText('Seite 2 von 3')).toBeVisible()
	await expect(canvas).toHaveAttribute('data-rendered', '2')
	const before = await canvas.boundingBox()
	await page.getByRole('button', { name: 'Vergrößern' }).click()
	await expect.poll(async () => (await canvas.boundingBox()).width).toBeGreaterThan(before.width)
	await page.getByRole('button', { name: 'Drehen' }).click()
	await expect.poll(async () => { const box = await canvas.boundingBox(); return box.width > box.height }).toBe(true)

	// Name, neuer Tag, Ordnersuche
	await name.fill('a/b')
	await expect(page.getByText('Das Zeichen „/“ ist nicht erlaubt.')).toBeVisible()
	await name.fill('Rechnung UI')
	await page.getByLabel('Tags', { exact: true }).fill('Oberflächentest')
	await option(/Oberflächentest/).click()
	// Kacheln: Ebene für Ebene öffnen, eine Ebene zurück, dann über die Suche wählen
	const tile = (path) => page.getByRole('button', { name: path, exact: true })
	await page.getByRole('button', { name: 'Unterordner von /Test öffnen' }).click()
	await page.getByRole('button', { name: 'Unterordner von /Test/Ablage öffnen' }).click()
	await expect(page.locator('[data-test=folder-level]')).toHaveText('/Test/Ablage')
	await expect(tile('/Test/Ablage/Rechnungen UI')).toBeVisible()
	await page.getByRole('button', { name: 'Eine Ebene höher' }).click()
	await tile('/Test/Ablage').click()
	await expect(page.locator('[data-test=folder-chosen]')).toHaveText('Gewählt: /Test/Ablage')
	const folderSearch = page.getByLabel('Ordner suchen')
	await folderSearch.fill('ablage rechnungen ui')
	await folderSearch.press('Enter')
	await expect(count).toHaveText('1/4')
	await tile('/Test/Ablage/Rechnungen UI').click()
	await expect(tile('/Test/Ablage/Rechnungen UI')).toHaveAttribute('aria-pressed', 'true')
	await expect(sort).toBeEnabled()
	await page.screenshot({ path: 'test-results/sortieren.png' })
	await name.press('Control+Enter')

	// Nächste Datei, Übernommenes gekennzeichnet
	await expect(name).toHaveValue('Zwei')
	await expect(count).toHaveText('1/3')
	await expect(page.locator('.sort__extension')).toHaveText('.PDF')
	await expect(page.locator('[data-test=last]')).toContainText('/Test/Ablage/Rechnungen UI/Rechnung UI.pdf')
	await expect(page.locator('[data-test=tags-carried]')).toBeVisible()
	await expect(page.locator('[data-test=folder-carried]')).toBeVisible()

	// Konflikt: Endung ist .PDF, deshalb zuerst eine belegte Datei mit dieser Endung anlegen
	await files.put('/Test/Ablage/Rechnungen UI/Belegt.PDF', pdf('Vorhanden'))
	await name.fill('Belegt')
	await sort.click()
	await expect(page.getByRole('dialog')).toContainText('Belegt (2).PDF')
	await page.getByRole('button', { name: 'Nummer anhängen' }).click()
	await expect(name).toHaveValue('Defekt')
	expect((await files.read('/Test/Ablage/Rechnungen UI/Belegt.PDF')).equals(pdf('Vorhanden'))).toBe(true)
	expect((await files.read('/Test/Ablage/Rechnungen UI/Belegt (2).PDF')).equals(pdf('Zwei'))).toBe(true)

	// Defekte und geschützte PDFs
	await expect(page.getByText('Dieses PDF ist beschädigt.')).toBeVisible()
	await expect(sort).toBeEnabled()
	await page.getByRole('button', { name: 'Überspringen' }).click()
	await expect(name).toHaveValue('Geschützt')
	await expect(page.getByText('Dieses PDF ist mit einem Passwort geschützt.')).toBeVisible()

	// Übernommenes leeren, Rückgängig
	await page.getByRole('button', { name: 'Tags und Ordner leeren' }).click()
	await expect(sort).toBeDisabled()
	await page.locator('[data-test=last]').getByRole('button', { name: 'Rückgängig' }).click()
	await expect(name).toHaveValue('Zwei')
	await expect(count).toHaveText('1/3')

	// Rückgängig aus dem Verlauf
	await page.getByRole('link', { name: 'Verlauf' }).click()
	const row = page.locator('tr', { hasText: 'Rechnung UI.pdf' }).first()
	await expect(row).toContainText('Oberflächentest')
	await row.getByRole('button', { name: 'Rückgängig' }).click()
	await expect(row).toContainText('Zurückgenommen')
	expect((await files.read(`${inbox}/Eins.pdf`)).equals(pdf('Eins', { pages: 3 }))).toBe(true)
	expect(errors).toEqual([])
})

test('Ordnerkacheln bleiben auch bei vielen Ordnern lesbar', async ({ page }) => {
	const files = dav('sortierer')
	await files.mkdir('/Test/Kacheln')
	const paths = Array.from({ length: 70 }, (_, i) => `/Test/Kacheln/Außenstelle ${String(i + 1).padStart(2, '0')}`)
	while (paths.length > 0) {
		await Promise.all(paths.splice(0, 4).map((path) => files.mkdir(path)))
	}
	await page.goto(APP + '/#/ohne-tags')
	const tiles = page.locator('.folders__tile')
	const readable = async (count) => {
		await expect(tiles).toHaveCount(count)
		// Jede Kachel zeigt ihren Namen vollständig, keine ist zusammengedrückt.
		expect(await tiles.evaluateAll((elements) => elements.filter((element) => {
			const name = element.querySelector('.folders__name').getBoundingClientRect()
			const tile = element.getBoundingClientRect()
			return tile.height < 70 || name.height < 10 || name.bottom > tile.bottom
		}).length)).toBe(0)
	}
	await page.getByLabel('Ordner suchen').fill('außen')
	await readable(60)
	await page.screenshot({ path: 'test-results/kacheln.png' })
	await page.getByRole('button', { name: 'Suche leeren' }).click()
	await page.getByRole('button', { name: 'Unterordner von /Test öffnen' }).click()
	await page.getByRole('button', { name: 'Unterordner von /Test/Kacheln öffnen' }).click()
	await readable(70)
})
