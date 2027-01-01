const normalize = (text) => text.toLocaleLowerCase('de').normalize('NFC')

/** Alle Wörter müssen im Pfad vorkommen. Treffer im Ordnernamen selbst stehen oben. */
export function filterFolders(folders, text, limit = 100) {
	const words = normalize(text).split(/\s+/).filter(Boolean)
	const inName = []
	const inPath = []
	for (const folder of folders) {
		const path = normalize(folder.path)
		if (!words.every((word) => path.includes(word))) {
			continue
		}
		const name = path.slice(path.lastIndexOf('/') + 1)
		;(words.length > 0 && words.every((word) => name.includes(word)) ? inName : inPath).push(folder)
	}
	return [...inName, ...inPath].slice(0, limit)
}

/** Vorschläge ohne die schon gewählten, dazu „neu anlegen“, wenn es den Namen noch nicht gibt. */
export function suggestTags(tags, chosen, text, mayCreate, limit = 50) {
	const search = normalize(text.trim())
	const taken = new Set(chosen.map((tag) => normalize(tag.name)))
	const found = tags.filter((tag) => !taken.has(normalize(tag.name)) && normalize(tag.name).includes(search)).slice(0, limit)
	const known = taken.has(search) || tags.some((tag) => normalize(tag.name) === search)
	if (search !== '' && !known && mayCreate) {
		found.push({ id: '', name: text.trim(), isNew: true })
	}
	return found
}
