import { expect, test } from 'vitest'
import { filterFolders, folderTree, suggestTags } from '../../src/services/search.js'

const folders = ['/', '/Büro', '/Büro/Rechnungen', '/Büro/Rechnungen/2026', '/Privat/Rechnungen'].map((path, id) => ({ id, path }))
const paths = (text) => filterFolders(folders, text).map((folder) => folder.path)

test('Ordnersuche findet alle Wörter im Pfad, Namenstreffer zuerst', () => {
	expect(paths('')).toHaveLength(5)
	expect(paths('rechnungen')).toEqual(['/Büro/Rechnungen', '/Privat/Rechnungen', '/Büro/Rechnungen/2026'])
	expect(paths('2026 BÜRO')).toEqual(['/Büro/Rechnungen/2026'])
	// Zerlegtes ü, wie es macOS liefert.
	expect(paths('bu\u0308ro 2026')).toEqual(['/Büro/Rechnungen/2026'])
	expect(paths('fehlt')).toEqual([])
})

test('Ordnerbaum hängt Ordner unter den nächsten beschreibbaren', () => {
	const tree = Object.fromEntries([...folderTree(folders)].map(([path, children]) => [path, children.map((child) => child.path)]))
	// „/Privat“ selbst fehlt in der Liste.
	expect(tree).toEqual({ '/': ['/Büro', '/Privat/Rechnungen'], '/Büro': ['/Büro/Rechnungen'], '/Büro/Rechnungen': ['/Büro/Rechnungen/2026'] })
})

test('neuer Tag wird nur angeboten, wenn es ihn nicht gibt und er erlaubt ist', () => {
	const tags = [{ id: '1', name: 'Rechnung' }, { id: '2', name: 'Steuer' }]
	expect(suggestTags(tags, [], 'rech', true)).toEqual([tags[0], { id: '', name: 'rech', isNew: true }])
	expect(suggestTags(tags, [], 'RECHNUNG', true)).toEqual([tags[0]])
	expect(suggestTags(tags, [tags[0]], 'rechnung', true)).toEqual([])
	expect(suggestTags(tags, [], 'neu', false)).toEqual([])
	expect(suggestTags(tags, [], ' ', true)).toEqual(tags)
})
