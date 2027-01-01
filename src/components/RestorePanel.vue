<template>
	<section v-if="backup || state" ref="panel" class="restore" data-test="restore">
		<h3>Wiederherstellung</h3>

		<form v-if="!state" @submit.prevent="begin">
			<p>Wiederhergestellt wird die Sicherung vom {{ formatTime(backup.createdAt * 1000) }} (Nextcloud {{ backup.ncVersion }}, Passwort {{ backup.passwordId }}).</p>
			<NcNoteCard type="warning">
				Alles, was seit dieser Sicherung passiert ist, geht in der Datenbank verloren: zum Beispiel Freigaben, Tags, Termine, Kontakte und neue Konten. Die Dateien selbst bleiben erhalten, neuere müssen danach aber neu eingelesen werden.
			</NcNoteCard>
			<p>Die aktuelle Datenbank wird vorher gesichert. Bis zum Tausch der Tabellen läuft die Nextcloud normal weiter. Die Datenbank braucht so lange etwa doppelt so viel Platz.</p>
			<NcPasswordField v-model="password" class="restore__password" label="Backup-Passwort" autocomplete="off" />
			<NcCheckboxRadioSwitch v-model="understood">
				Ich habe verstanden, dass neuere Daten verloren gehen.
			</NcCheckboxRadioSwitch>
			<div class="restore__buttons">
				<NcButton type="submit" variant="error" :disabled="busy || !understood || password === ''">
					Sicherung prüfen und einspielen
				</NcButton>
				<NcButton :disabled="busy" @click="emit('update:backup', null)">
					Abbrechen
				</NcButton>
			</div>
		</form>

		<template v-else-if="state.phase === 'import'">
			<p>{{ state.safety ? `Zeilen eingespielt: ${state.imported} von ${state.rows}` : 'Die aktuelle Datenbank wird gesichert.' }}</p>
			<NcProgressBar :value="state.rows ? 100 * state.imported / state.rows : 0" size="medium" />
			<form v-if="!busy" class="restore__resume" @submit.prevent="continueImport">
				<p>{{ state.resumable ? 'Die Wiederherstellung ist unterbrochen. An der Nextcloud wurde noch nichts geändert.' : 'Diese Wiederherstellung wurde mit restore.php begonnen und lässt sich nur dort fortsetzen.' }}</p>
				<NcPasswordField v-if="state.resumable" v-model="password" class="restore__password" label="Backup-Passwort" autocomplete="off" />
				<div class="restore__buttons">
					<NcButton v-if="state.resumable" type="submit" variant="primary" :disabled="password === ''">
						Fortsetzen
					</NcButton>
					<NcButton @click="act(cancelRestore)">
						Abbrechen
					</NcButton>
				</div>
			</form>
		</template>

		<template v-else-if="state.phase === 'ready'">
			<NcNoteCard type="info">
				Die Sicherung vom {{ formatTime(state.created) }} ist vollständig eingespielt und geprüft. Erst der nächste Schritt ändert die laufende Nextcloud. Sie ist dabei kurz im Wartungsmodus.
			</NcNoteCard>
			<div class="restore__buttons">
				<NcButton variant="error" :disabled="busy" @click="act(swapRestore, true)">
					Jetzt auf die Sicherung umstellen
				</NcButton>
				<NcButton :disabled="busy" @click="act(cancelRestore)">
					Abbrechen
				</NcButton>
			</div>
		</template>

		<template v-else>
			<NcNoteCard type="success">
				Die Nextcloud läuft mit der Sicherung vom {{ formatTime(state.created) }}. Bitte jetzt kontrollieren.
			</NcNoteCard>
			<p>Seit der Sicherung hinzugekommene oder verschobene Dateien zeigt Nextcloud erst wieder nach diesem Befehl per SSH im Nextcloud-Ordner:</p>
			<pre>php occ files:scan --all</pre>
			<p>Bis zum Aufräumen lässt sich der Tausch zurücknehmen. Die alten Tabellen belegen so lange Platz.</p>
			<div class="restore__buttons">
				<NcButton variant="primary" :disabled="busy" @click="act(finishRestore)">
					Alles in Ordnung, alte Tabellen löschen
				</NcButton>
				<NcButton :disabled="busy" @click="act(undoRestore, true)">
					Zurücknehmen
				</NcButton>
			</div>
		</template>
		<NcLoadingIcon v-if="busy" name="Bitte warten" />
	</section>
</template>

<script setup>
import { nextTick, onMounted, ref, watch } from 'vue'
import { showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcProgressBar from '@nextcloud/vue/components/NcProgressBar'
import { beginRestore, cancelRestore, errorMessage, finishRestore, getRestore, stepRestore, swapRestore, undoRestore } from '../services/api.js'

const props = defineProps({ backup: { type: Object, default: null } })
const emit = defineEmits(['update:backup'])

const panel = ref(null)
const state = ref(null)
const busy = ref(false)
const password = ref('')
const understood = ref(false)
const formatTime = (time) => new Date(time).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })

/** @param reload nach einem Tausch gelten andere Daten, auch für die Anmeldung */
async function act(action, reload = false) {
	busy.value = true
	try {
		state.value = await action()
		if (reload) {
			window.location.reload()
		} else if (state.value === null) {
			emit('update:backup', null)
		}
		return true
	} catch (error) {
		// Auch eine abgebrochene Passwortabfrage landet hier, dann ohne Antwort des Servers.
		if (error?.response) {
			showError(errorMessage(error, 'Das hat nicht geklappt.'))
		}
		return false
	} finally {
		busy.value = false
	}
}

async function begin() {
	if (await act(() => beginRestore(props.backup.id, password.value))) {
		understood.value = false
		await continueImport()
	}
}

const continueImport = () => act(async () => {
	let current = state.value
	while (current?.phase === 'import') {
		current = state.value = await stepRestore(password.value)
	}
	password.value = ''
	return current
})

watch(() => props.backup, async (backup) => {
	if (backup) {
		await nextTick()
		panel.value?.scrollIntoView({ block: 'start' })
	}
})
onMounted(() => act(getRestore))
</script>

<style scoped>
.restore { padding: 12px 20px; border: 2px solid var(--color-border-maxcontrast); border-radius: var(--border-radius-large); }
.restore__password { max-width: 420px; margin-block: 12px; }
.restore__buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-block: 12px; }
.restore__resume { margin-block: 12px; }
</style>
