import { expect, test } from '@playwright/test'
import { api, dav, fetchAs, pdf, session } from './helpers.js'

test.use({ storageState: session('sortierer') })

const json = async (response, status = 200) => {
	expect(response.status(), (await response.text()).slice(0, 200)).toBe(status)
	return response.json()
}
const folderId = async (page, path) => (await json(await api(page, 'GET', '/api/sort/folders'))).find((entry) => entry.path === path).id
const inboxFiles = async (page, name) => {
	const inbox = (await json(await api(page, 'GET', '/api/sort/inboxes'))).find((entry) => entry.path === `/Test/${name}`)
	return json(await api(page, 'GET', `/api/sort/files?inbox=${inbox.id}`))
}
const find = async (page, name) => (await inboxFiles(page, 'Regeln')).find((entry) => entry.name === name)
const sort = (page, file, data) => api(page, 'POST', `/api/sort/files/${file.id}`, { data: { version: file.version, name: file.name, ...data } })
const undo = (page, entry, data = {}) => api(page, 'POST', `/api/sort/history/${entry.id}/undo`, { data })

test('20 PDFs sortieren und alles zurücknehmen, ohne Verlust', async ({ page }) => {
	const files = dav('sortierer')
	const contents = new Map(Array.from({ length: 20 }, (_, i) => [`Scan ${i + 1} äöü 😀.pdf`, pdf(`Nummer ${i + 1}`)]))
	let mtime = 1_700_000_000
	const uploads = [...contents].map(([name, content]) => [`/Test/Viele/${name}`, content, mtime++])
	while (uploads.length > 0) {
		await Promise.all(uploads.splice(0, 4).map((upload) => files.put(...upload)))
	}
	await files.mkdir('/Test/Viele/Unterordner')
	await files.put('/Test/Viele/Unterordner/Tief.pdf', pdf('Tief'))
	await files.put('/Test/Viele/Notiz.txt', 'kein PDF')
	await files.put('/Test/Viele/._Scan 1.pdf', 'Beiwerk von macOS')

	const queue = await inboxFiles(page, 'Viele')
	expect(queue.map((file) => `${file.name}.${file.extension}`)).toEqual([...contents.keys()])

	const folder = await folderId(page, '/Test/Ablage')
	const entries = []
	for (const [i, file] of queue.entries()) {
		entries.push(await json(await sort(page, file, { name: `Sortiert ${i + 1}`, folder, newTags: ['Massentest'] })))
	}
	expect(await inboxFiles(page, 'Viele')).toEqual([])
	for (const [i, content] of [...contents.values()].entries()) {
		expect((await files.read(`/Test/Ablage/Sortiert ${i + 1}.pdf`)).equals(content)).toBe(true)
	}

	for (const entry of entries.reverse()) {
		await json(await undo(page, entry))
	}
	expect((await inboxFiles(page, 'Viele')).map((file) => `${file.name}.${file.extension}`)).toEqual([...contents.keys()])
	for (const [name, content] of contents) {
		expect((await files.read(`/Test/Viele/${name}`)).equals(content), name).toBe(true)
	}
	expect((await files.list('/Test/Ablage')).filter((name) => name.startsWith('Sortiert'))).toEqual([])
})

test('Ein belegter Name wird nie überschrieben', async ({ page }) => {
	const files = dav('sortierer')
	await files.put('/Test/Ablage/Belegt.pdf', pdf('Original'))
	await files.put('/Test/Regeln/Konflikt.pdf', pdf('Neu'))
	const file = await find(page, 'Konflikt')
	const folder = await folderId(page, '/Test/Ablage')

	const refused = await json(await sort(page, file, { name: 'Belegt', folder }), 409)
	expect(refused).toMatchObject({ reason: 'exists', suggestion: 'Belegt (2).pdf' })
	expect(await files.exists('/Test/Regeln/Konflikt.pdf')).toBe(true)

	const entry = await json(await sort(page, file, { name: 'Belegt', folder, number: true }))
	expect(entry.newPath).toBe('/Test/Ablage/Belegt (2).pdf')
	expect((await files.read('/Test/Ablage/Belegt.pdf')).equals(pdf('Original'))).toBe(true)

	// Der alte Name ist inzwischen wieder belegt.
	await files.put('/Test/Regeln/Konflikt.pdf', pdf('Dritte'))
	expect(await json(await undo(page, entry), 409)).toMatchObject({ reason: 'exists' })
	const undone = await json(await undo(page, entry, { number: true }))
	expect(undone.path).toBe('/Test/Regeln/Konflikt (2).pdf')
	expect((await files.read('/Test/Regeln/Konflikt.pdf')).equals(pdf('Dritte'))).toBe(true)
	expect((await files.read('/Test/Regeln/Konflikt (2).pdf')).equals(pdf('Neu'))).toBe(true)
	// Zweimal zurücknehmen geht nicht.
	await json(await undo(page, entry), 422)
})

test('Geänderte, fremde und ungültige Angaben werden abgelehnt', async ({ page }) => {
	const files = dav('sortierer')
	await files.put('/Test/Regeln/Prüfung.pdf', pdf('Alt'))
	await files.put('/Test/Ablage/Außerhalb.pdf', pdf('Außerhalb'))
	const file = await find(page, 'Prüfung')
	const folder = await folderId(page, '/Test/Ablage')

	for (const name of ['', ' ', 'a/b', '../x', ' Rand', 'x'.repeat(300)]) {
		expect((await sort(page, file, { name, folder })).status(), name).toBe(422)
	}
	expect((await sort(page, file, { name: 'ok', folder, newFolder: 'a/b' })).status()).toBe(422)
	expect((await sort(page, file, { name: 'ok', folder: 999999999 })).status()).toBe(404)

	await files.put('/Test/Regeln/Prüfung.pdf', pdf('Geändert'))
	expect(await json(await sort(page, file, { folder }), 409)).toMatchObject({ reason: 'changed' })

	// Dateien außerhalb der Eingänge sind über die App nicht erreichbar.
	const id = await files.fileId('/Test/Ablage/Außerhalb.pdf')
	expect((await api(page, 'GET', `/api/sort/files/${id}/content`)).status()).toBe(404)
	expect((await sort(page, { id, version: 'x', name: 'x' }, { folder })).status()).toBe(404)
})

test('Ein neuer Ordner entsteht erst beim Sortieren und verschwindet nur leer', async ({ page }) => {
	const files = dav('sortierer')
	const folder = await folderId(page, '/Test/Ablage')
	for (const name of ['Ordner A', 'Ordner B']) {
		await files.put(`/Test/Regeln/${name}.pdf`, pdf(name))
		const entry = await json(await sort(page, await find(page, name), { folder, newFolder: name }))
		expect(entry.newPath).toBe(`/Test/Ablage/${name}/${name}.pdf`)
		if (name === 'Ordner B') {
			await files.put('/Test/Ablage/Ordner B/Andere.pdf', pdf('Andere'))
		}
		await json(await undo(page, entry))
	}
	expect(await files.exists('/Test/Ablage/Ordner A')).toBe(false)
	expect(await files.list('/Test/Ablage/Ordner B')).toEqual(['Andere.pdf'])
})

test('Tags: vorhandene bleiben erkennbar, Rückgängig stellt sie genau wieder her', async ({ page }) => {
	const files = dav('sortierer')
	const folder = await folderId(page, '/Test/Ablage')
	await files.put('/Test/Regeln/Tags.pdf', pdf('Tags'))
	const first = await json(await sort(page, await find(page, 'Tags'), { folder: await folderId(page, '/Test/Regeln'), name: 'Tags 2', newTags: ['Bleibt', 'Geht'] }))
	expect(first.tags.sort()).toEqual(['Bleibt', 'Geht'])

	const file = await find(page, 'Tags 2')
	const own = await json(await api(page, 'GET', `/api/sort/files/${file.id}/tags`))
	expect(own.map((tag) => tag.name).sort()).toEqual(['Bleibt', 'Geht'])
	const keep = own.find((tag) => tag.name === 'Bleibt').id

	// „BLEIBT“ darf keinen zweiten Tag erzeugen, ein unbekannter Tag nichts aufhalten.
	const second = await json(await sort(page, file, { folder, tags: [keep, '999999'], newTags: ['BLEIBT', 'Dazu'] }))
	expect(second).toMatchObject({ tags: ['Dazu'], removedTags: ['Geht'], failedTags: ['Tag 999999'] })
	const retried = await json(await api(page, 'POST', `/api/sort/history/${second.id}/tags`))
	expect(retried.failedTags).toEqual(['Tag 999999'])

	const undone = await json(await undo(page, second))
	expect(undone.warnings).toEqual([])
	const restored = await json(await api(page, 'GET', `/api/sort/files/${undone.fileId}/tags`))
	expect(restored.map((tag) => tag.name).sort()).toEqual(['Bleibt', 'Geht'])
})

test('Rückgängig fragt nach, wenn die Datei inzwischen verschoben wurde', async ({ page }) => {
	const files = dav('sortierer')
	await files.put('/Test/Regeln/Gewandert.pdf', pdf('Gewandert'))
	const entry = await json(await sort(page, await find(page, 'Gewandert'), { folder: await folderId(page, '/Test/Ablage') }))
	await files.move('/Test/Ablage/Gewandert.pdf', '/Test/Anderswo.pdf')
	expect(await json(await undo(page, entry), 409)).toMatchObject({ reason: 'moved', path: '/Test/Anderswo.pdf' })
	expect(await files.exists('/Test/Anderswo.pdf')).toBe(true)
	expect((await json(await undo(page, entry, { acceptMoved: true }))).path).toBe('/Test/Regeln/Gewandert.pdf')
	expect(await files.exists('/Test/Anderswo.pdf')).toBe(false)
})

test('Nur lesbare Freigaben sind kein Zielordner', async ({ page }) => {
	const owner = dav('backup')
	await owner.mkdir('/Nur lesen')
	await fetchAs('backup', 'POST', '/ocs/v2.php/apps/files_sharing/api/v1/shares', {
		body: new URLSearchParams({ path: '/Nur lesen', shareType: '0', shareWith: 'sortierer', permissions: '1' }),
	})
	const files = dav('sortierer')
	await expect.poll(() => files.exists('/Nur lesen')).toBe(true)
	const paths = (await json(await api(page, 'GET', '/api/sort/folders'))).map((entry) => entry.path)
	expect(paths).toContain('/')
	expect(paths).toContain('/Test/Ablage')
	expect(paths).not.toContain('/Nur lesen')
})
