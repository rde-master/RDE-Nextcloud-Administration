import { spawnDialog } from '@nextcloud/vue/functions/dialog'
import ChoiceDialog from '../components/ChoiceDialog.vue'
import { undoEntry } from './api.js'

/** Zeigt eine Frage und liefert den Wert des gewählten Knopfs, sonst null. */
export const ask = (name, message, choices) => spawnDialog(ChoiceDialog, { name, message, choices }).then((value) => value ?? null)

/** Nimmt einen Vorgang zurück und fragt nach, statt etwas zu überschreiben. Liefert null beim Abbrechen. */
export async function undoWithQuestions(id) {
	const options = { acceptMoved: false, number: false }
	for (;;) {
		try {
			return await undoEntry(id, options)
		} catch (error) {
			const { reason, message, path, suggestion } = error?.response?.data ?? {}
			if (reason === 'moved' && !options.acceptMoved) {
				const answer = await ask('Datei wurde verschoben', `${message} Sie liegt jetzt hier: ${path}. Trotzdem an den alten Ort zurücklegen?`,
					[{ label: 'Zurücklegen', value: 'ok', primary: true }])
				if (answer === null) {
					return null
				}
				options.acceptMoved = true
			} else if (reason === 'exists' && !options.number) {
				const answer = await ask('Name ist belegt', `${message} Die Datei kann als „${suggestion}“ zurückgelegt werden.`,
					[{ label: 'Nummer anhängen', value: 'ok', primary: true }])
				if (answer === null) {
					return null
				}
				options.number = true
			} else {
				throw error
			}
		}
	}
}
