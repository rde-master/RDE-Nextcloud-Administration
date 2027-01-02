import { mdiCogOutline, mdiDatabaseLockOutline, mdiFileMoveOutline, mdiHistory, mdiTagOffOutline } from '@mdi/js'

const AREAS = [
	{ id: 'sortieren', name: 'Sortieren', icon: mdiFileMoveOutline, right: 'sort' },
	{ id: 'ohne-tags', name: 'Ohne Tags', icon: mdiTagOffOutline, right: 'sort' },
	{ id: 'verlauf', name: 'Verlauf', icon: mdiHistory, right: 'sort' },
	{ id: 'backup', name: 'Datenbank-Backup', icon: mdiDatabaseLockOutline, right: 'admin' },
	{ id: 'einstellungen', name: 'Einstellungen und Systemprüfung', icon: mdiCogOutline, right: 'admin' },
]

/** Nur für die Anzeige. Die Rechte prüft immer der Server. */
export function visibleAreas(access) {
	return AREAS.filter((area) => access[area.right] === true)
}

/** Bereich aus der Adresse, sonst der erste erlaubte. */
export function areaFromHash(hash, areas) {
	const id = hash.replace(/^#\/?/, '')
	return (areas.find((area) => area.id === id) ?? areas[0])?.id ?? null
}
