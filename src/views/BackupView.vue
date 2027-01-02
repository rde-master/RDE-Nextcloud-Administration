<template>
	<div class="backup">
		<h2>Datenbank-Backup</h2>
		<NcLoadingIcon v-if="data === null && !loadError" name="Backup lädt" />
		<NcNoteCard v-if="loadError" type="error">
			{{ loadError }}
		</NcNoteCard>

		<template v-if="data">
			<NcNoteCard v-if="data.warning" type="error" data-test="warning">
				{{ data.warning }}
			</NcNoteCard>
			<NcNoteCard v-if="data.targetError" type="error">
				{{ data.targetError }}
			</NcNoteCard>
			<NcNoteCard type="warning">
				<strong>Ohne das Passwort ist eine Sicherung nicht wiederherstellbar.</strong>
			</NcNoteCard>

			<RestorePanel v-model:backup="restoreBackup" />

			<section>
				<h3>Sicherungen</h3>
				<div class="backup__buttons">
					<NcButton variant="primary" :disabled="busy || !data.ready" @click="run">
						Jetzt sichern
					</NcButton>
					<NcLoadingIcon v-if="running" name="Sicherung läuft" />
				</div>
				<p v-if="!data.ready">
					Zuerst Ziel und Passwort festlegen.
				</p>
				<p v-else-if="data.backups.length === 0">
					Noch keine Sicherung.
				</p>
				<table v-if="data.backups.length">
					<thead>
						<tr><th>Zeitpunkt</th><th>Status</th><th>Größe</th><th>Nextcloud</th><th>Passwort</th><th>Behalten</th><th><span class="hidden-visually">Aktionen</span></th></tr>
					</thead>
					<tbody>
						<tr v-for="backup in data.backups" :key="backup.id" :data-status="backup.status">
							<td>{{ formatTime(backup.createdAt) }}<small v-if="backup.name">{{ backup.name }}</small></td>
							<td>
								<span :class="'backup__status--' + backup.status">{{ STATUS[backup.status] }}</span>
								<small v-if="backup.error">{{ backup.error }}</small>
								<small v-if="backup.missing">Die Datei fehlt am Ziel.</small>
								<NcButton v-if="backup.status === 'written'" :disabled="busy" @click="act(() => verifyBackup(backup.id))">
									Jetzt prüfen
								</NcButton>
							</td>
							<td>{{ backup.size === null ? '–' : formatFileSize(backup.size) }}</td>
							<td>{{ backup.ncVersion }}</td>
							<td>{{ backup.passwordId }}{{ backup.passwordId === data.passwordId ? ' (aktuell)' : '' }}</td>
							<td>
								<NcCheckboxRadioSwitch v-if="backup.status === 'ok'"
									:model-value="backup.keep"
									:disabled="busy"
									:aria-label="`Sicherung vom ${formatTime(backup.createdAt)} behalten`"
									@update:model-value="act(() => keepBackup(backup.id, $event))" />
							</td>
							<td>
								<NcButton v-if="backup.status === 'ok' && !backup.missing" :disabled="busy" @click="restoreBackup = backup">
									Wiederherstellen
								</NcButton>
							</td>
						</tr>
					</tbody>
				</table>
				<p>Behalten wird die jeweils neueste Sicherung von 7 Tagen, 4 Wochen und 12 Monaten, dazu alle markierten.</p>
			</section>

			<section>
				<h3>Ziel, Zeitplan und Meldungen</h3>
				<AccountSelect v-model="form.account" class="backup__field" label="Backup-Konto" />
				<NcTextField v-model="form.path" class="backup__field" label="Ordner im Backup-Konto" helper-text="Wird angelegt, falls er fehlt." />
				<div class="backup__times">
					<NcTextField v-model="form.start" type="time" label="Start" />
					<NcTextField v-model="form.retryUntil" type="time" label="Neue Versuche bis" />
					<NcTextField v-model="form.alarm" type="time" label="Meldung, falls keine da" />
				</div>
				<p>Zeitzone: {{ data.timeZone }}</p>
				<AccountSelect v-model="form.recipients" class="backup__field" label="Empfänger der Meldungen" multiple />
				<div class="backup__buttons">
					<NcButton variant="primary" :disabled="busy || !form.account" @click="save">
						Speichern
					</NcButton>
					<NcButton :disabled="busy || data.recipients.length === 0" @click="testAlert">
						Testmeldung senden
					</NcButton>
				</div>
				<NcNoteCard v-if="issues !== null" :type="issues.length ? 'warning' : 'success'" data-test="alert-result">
					<p v-if="issues.length === 0">
						Die Testmeldung ist verschickt.
					</p>
					<p v-for="issue in issues" :key="issue">
						{{ issue }}
					</p>
				</NcNoteCard>
			</section>

			<section>
				<h3>Passwort</h3>
				<p>{{ data.passwordId ? `Aktuelles Passwort: ${data.passwordId}` : 'Es ist noch kein Passwort festgelegt.' }}</p>
				<template v-if="newPassword === null">
					<p v-if="data.passwordId">
						Für ältere Sicherungen gilt weiter das Passwort, mit dem sie erstellt wurden.
					</p>
					<div class="backup__buttons">
						<NcButton :disabled="busy" @click="createPassword(null)">
							Neues Passwort erzeugen
						</NcButton>
					</div>
					<form class="backup__own" @submit.prevent="createPassword(ownPassword)">
						<NcPasswordField v-model="ownPassword" label="Oder eigenes Passwort (mindestens 16 Zeichen)" autocomplete="new-password" />
						<NcButton type="submit" :disabled="busy || ownPassword.length < 16">
							Übernehmen
						</NcButton>
					</form>
				</template>
				<NcNoteCard v-else type="warning">
					<p>Dieses Passwort wird nur jetzt angezeigt. Bitte außerhalb der Nextcloud speichern, zum Beispiel im Passwortmanager:</p>
					<p><code class="backup__password" data-test="password">{{ newPassword }}</code></p>
					<NcCheckboxRadioSwitch v-model="stored">
						Ich habe das Passwort außerhalb der Nextcloud gespeichert.
					</NcCheckboxRadioSwitch>
					<div class="backup__buttons">
						<NcButton variant="primary" :disabled="busy || !stored" @click="confirmPassword">
							Passwort verwenden
						</NcButton>
						<NcButton :disabled="busy" @click="newPassword = null">
							Abbrechen
						</NcButton>
					</div>
				</NcNoteCard>
			</section>

			<section>
				<h3>Cronjob</h3>
				<p>Diese Adresse zwischen Start und Meldung alle 5 Minuten aufrufen lassen. Sie ist geheim.</p>
				<NcTextField class="backup__url" :model-value="data.cronUrl" label="Cron-Adresse" readonly @focus="$event.target.select()" />
				<p>Verlangt der Anbieter eine Adresse mit Dateiendung, hilft die Datei <code>tools/cron-start.php</code> aus dem App-Paket.</p>
				<NcButton :disabled="busy" @click="renewKey">
					Neue Adresse erzeugen
				</NcButton>
			</section>
		</template>
	</div>
</template>

<script setup>
import { onMounted, reactive, ref } from 'vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import { formatFileSize } from '@nextcloud/files'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcPasswordField from '@nextcloud/vue/components/NcPasswordField'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import AccountSelect from '../components/AccountSelect.vue'
import RestorePanel from '../components/RestorePanel.vue'
import { confirmBackupPassword, errorMessage, getBackup, keepBackup, prepareBackupPassword, renewCronKey, runBackup, saveBackupSettings, sendTestAlert, verifyBackup } from '../services/api.js'
import { ask } from '../services/undo.js'

const STATUS = { running: 'Läuft', written: 'Noch nicht geprüft', ok: 'Geprüft', failed: 'Fehlgeschlagen' }

const data = ref(null)
const loadError = ref('')
const busy = ref(false)
const running = ref(false)
const issues = ref(null)
const restoreBackup = ref(null)
const newPassword = ref(null)
const ownPassword = ref('')
const stored = ref(false)
const form = reactive({ account: null, path: '', start: '', retryUntil: '', alarm: '', recipients: [] })
const formatTime = (seconds) => new Date(seconds * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })

function fillForm() {
	const { account, path, times, recipients } = data.value
	Object.assign(form, { account, path, ...times, recipients })
}

/** Führt eine Aktion aus und übernimmt den neuen Stand. Liefert, ob es geklappt hat. */
async function act(action, success = '') {
	busy.value = true
	try {
		const result = await action()
		if (result !== undefined) {
			data.value = result
		}
		if (success) {
			showSuccess(success)
		}
		return true
	} catch (error) {
		showError(errorMessage(error, 'Das hat nicht geklappt.'))
		return false
	} finally {
		busy.value = false
	}
}

async function run() {
	running.value = true
	if (await act(runBackup)) {
		const [latest] = data.value.backups
		latest?.status === 'ok' ? showSuccess('Gesichert und geprüft') : showError(latest?.error ?? 'Die Sicherung ist noch nicht geprüft.')
	} else {
		// Auch nach einem Abbruch durch den Server den wahren Stand zeigen.
		await act(getBackup)
	}
	running.value = false
}

async function save() {
	const { account, recipients, ...rest } = form
	if (await act(() => saveBackupSettings({ ...rest, account: account.id, recipients: recipients.map(({ id }) => id) }), 'Gespeichert')) {
		fillForm()
	}
}

const testAlert = () => act(async () => {
	issues.value = await sendTestAlert()
})

const createPassword = (password) => act(async () => {
	newPassword.value = await prepareBackupPassword(password)
	ownPassword.value = ''
	stored.value = false
})

async function confirmPassword() {
	if (await act(() => confirmBackupPassword(newPassword.value), 'Das neue Passwort gilt ab der nächsten Sicherung')) {
		newPassword.value = null
	}
}

async function renewKey() {
	const answer = await ask('Neue Cron-Adresse', 'Die bisherige Adresse gilt dann nicht mehr. Der Cronjob beim Anbieter muss angepasst werden.',
		[{ label: 'Neue Adresse erzeugen', value: 'ok', primary: true }])
	if (answer === 'ok') {
		await act(renewCronKey, 'Neue Adresse erzeugt')
	}
}

onMounted(async () => {
	try {
		data.value = await getBackup()
		fillForm()
	} catch (error) {
		loadError.value = errorMessage(error, 'Der Stand konnte nicht geladen werden.')
	}
})
</script>

<style scoped>
.backup { max-width: 1000px; padding: 12px 24px 48px; padding-inline-start: 56px; }
.backup section { margin-block-end: 32px; }
.backup p { margin-block: 8px; }
.backup table { width: 100%; margin-block: 12px; }
.backup th, .backup td { padding: 8px 12px 8px 0; text-align: start; vertical-align: top; border-bottom: 1px solid var(--color-border); white-space: normal; }
.backup th { color: var(--color-text-maxcontrast); }
.backup small { display: block; color: var(--color-text-maxcontrast); }
.backup__buttons { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; margin-block: 12px; }
.backup__field { width: min(100%, 420px); margin-block: 12px; }
.backup__times { display: flex; flex-wrap: wrap; gap: 12px; }
.backup__times > * { width: 190px; }
.backup__own { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; max-width: 560px; }
.backup__own > :first-child { flex: 1; min-width: 260px; }
.backup__password { font-size: 1.3em; user-select: all; overflow-wrap: anywhere; }
.backup__status--ok { color: var(--color-element-success); font-weight: bold; }
.backup__status--failed { color: var(--color-element-error); font-weight: bold; }
.backup__status--written, .backup__status--running { color: var(--color-element-warning); font-weight: bold; }
</style>
