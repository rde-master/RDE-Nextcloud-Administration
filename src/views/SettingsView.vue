<template>
	<div class="settings">
		<h2>Einstellungen und Systemprüfung</h2>

		<section>
			<h3>Datei-Sortierer</h3>
			<p>Nur dieses Konto sieht die Bereiche „Sortieren“ und „Verlauf“.</p>
			<NcNoteCard v-if="account?.exists === false" type="error">
				Das Konto „{{ account.id }}“ gibt es nicht mehr. Bitte ein anderes wählen.
			</NcNoteCard>
			<AccountSelect v-model="account" class="settings__select" label="Sortierkonto" :disabled="!loaded" />
			<NcButton variant="primary" :disabled="!loaded || saving" @click="save">
				Speichern
			</NcButton>

			<template v-if="savedAccount">
				<NcNoteCard v-if="missingInboxes > 0" type="warning">
					{{ missingInboxes === 1 ? 'Ein Eingangsordner fehlt' : `${missingInboxes} Eingangsordner fehlen` }}. Beim nächsten Speichern werden fehlende Ordner entfernt.
				</NcNoteCard>
				<NcSelect v-model="inboxes"
					class="settings__select"
					input-label="Eingangsordner"
					placeholder="Ordner suchen …"
					label="path"
					multiple
					:options="folderOptions"
					:filterable="false"
					@search="folderSearch = $event">
					<template #no-options>
						Kein passender Ordner
					</template>
				</NcSelect>
				<p>Unterordner werden nicht durchsucht.</p>
				<NcButton variant="primary" :disabled="saving || folders === null" @click="saveFolders">
					Eingangsordner speichern
				</NcButton>
			</template>
		</section>

		<section>
			<h3>Systemprüfung</h3>
			<NcNoteCard v-if="checkError" type="error">
				{{ checkError }}
			</NcNoteCard>
			<NcLoadingIcon v-else-if="checks === null" name="Systemprüfung läuft" />
			<table v-else class="checks">
				<thead>
					<tr><th>Ergebnis</th><th>Prüfung</th><th>Wert</th></tr>
				</thead>
				<tbody>
					<tr v-for="check in checks" :key="check.id" :data-check="check.id">
						<td><span class="checks__status" :class="'checks__status--' + check.status">{{ STATUS[check.status] }}</span></td>
						<td>{{ check.label }}</td>
						<td>{{ check.value }}<small v-if="check.hint">{{ check.hint }}</small></td>
					</tr>
				</tbody>
			</table>
			<NcButton :disabled="checks === null && !checkError" @click="runCheck">
				Erneut prüfen
			</NcButton>
		</section>
	</div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import AccountSelect from '../components/AccountSelect.vue'
import { errorMessage, getAccountFolders, getSettings, getSystemCheck, saveInboxes, saveSettings } from '../services/api.js'
import { filterFolders } from '../services/search.js'

const STATUS = { ok: 'In Ordnung', warning: 'Warnung', error: 'Fehler', info: 'Hinweis' }

const account = ref(null)
const loaded = ref(false)
const saving = ref(false)
const checks = ref(null)
const checkError = ref('')

const savedAccount = ref(null)
const folders = ref(null)
const inboxes = ref([])
const missingInboxes = ref(0)
const folderSearch = ref('')
const folderOptions = computed(() => filterFolders(folders.value ?? [], folderSearch.value)
	.filter((folder) => !inboxes.value.some((chosen) => chosen.id === folder.id)))

async function apply(settings) {
	account.value = settings.sortAccount
	savedAccount.value = settings.sortAccount
	folders.value = null
	folders.value = settings.sortAccount ? await getAccountFolders() : []
	inboxes.value = folders.value.filter((folder) => settings.inboxes.includes(folder.id))
	missingInboxes.value = settings.inboxes.length - inboxes.value.length
}

async function save() {
	saving.value = true
	try {
		await apply(await saveSettings({ sortAccount: account.value?.id ?? null }))
		showSuccess('Gespeichert')
	} catch (error) {
		showError(errorMessage(error, 'Speichern ist fehlgeschlagen.'))
	} finally {
		saving.value = false
	}
}

async function saveFolders() {
	saving.value = true
	try {
		await apply(await saveInboxes(inboxes.value.map((folder) => folder.id)))
		showSuccess('Eingangsordner gespeichert')
	} catch (error) {
		showError(errorMessage(error, 'Speichern ist fehlgeschlagen.'))
	} finally {
		saving.value = false
	}
}

async function runCheck() {
	checks.value = null
	checkError.value = ''
	try {
		checks.value = await getSystemCheck()
	} catch (error) {
		checkError.value = errorMessage(error, 'Die Systemprüfung ist fehlgeschlagen.')
	}
}

onMounted(async () => {
	runCheck()
	try {
		await apply(await getSettings())
		loaded.value = true
	} catch (error) {
		showError(errorMessage(error, 'Die Einstellungen konnten nicht geladen werden.'))
	}
})
</script>

<style scoped>
.settings { max-width: 900px; padding: 12px 24px 48px; padding-inline-start: 56px; }
.settings section { margin-block-end: 32px; }
.settings__select { width: min(100%, 400px); margin-block: 12px; display: block; }
.settings section > button { margin-block: 12px 20px; }
.checks { width: 100%; margin-block: 12px; }
.checks th, .checks td { padding: 8px 12px 8px 0; text-align: start; vertical-align: top; border-bottom: 1px solid var(--color-border); white-space: normal; }
.checks th { color: var(--color-text-maxcontrast); }
.checks small { display: block; color: var(--color-text-maxcontrast); }
.checks__status { font-weight: bold; white-space: nowrap; }
.checks__status--ok { color: var(--color-element-success); }
.checks__status--warning { color: var(--color-element-warning); }
.checks__status--error { color: var(--color-element-error); }
</style>
