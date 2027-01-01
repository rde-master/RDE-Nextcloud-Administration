<template>
	<div class="settings">
		<h2>Einstellungen und Systemprüfung</h2>

		<section>
			<h3>Datei-Sortierer</h3>
			<p>Nur dieses Konto sieht die Bereiche „Sortieren“ und „Verlauf“.</p>
			<NcNoteCard v-if="account && !account.exists" type="error">
				Das Konto „{{ account.id }}“ gibt es nicht mehr. Bitte ein anderes wählen.
			</NcNoteCard>
			<NcSelect v-model="account"
				class="settings__select"
				input-label="Sortierkonto"
				placeholder="Konto suchen …"
				label="displayName"
				:options="accounts"
				:filterable="false"
				:loading="searching"
				:disabled="!loaded"
				@search="search">
				<template #option="option">
					{{ option.displayName }} ({{ option.id }})
				</template>
				<template #no-options>
					Kein Konto gefunden
				</template>
			</NcSelect>
			<NcButton variant="primary" :disabled="!loaded || saving" @click="save">
				Speichern
			</NcButton>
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
import { onMounted, ref } from 'vue'
import { showError, showSuccess } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { errorMessage, getSettings, getSystemCheck, saveSettings, searchAccounts } from '../services/api.js'

const STATUS = { ok: 'In Ordnung', warning: 'Warnung', error: 'Fehler', info: 'Hinweis' }

const account = ref(null)
const accounts = ref([])
const loaded = ref(false)
const saving = ref(false)
const searching = ref(false)
const checks = ref(null)
const checkError = ref('')

let latestSearch = 0
async function search(text) {
	const id = ++latestSearch
	searching.value = true
	try {
		const found = await searchAccounts(text)
		// Ältere Antworten verwerfen, wenn inzwischen weitergetippt wurde.
		if (id === latestSearch) {
			accounts.value = found.map((entry) => ({ ...entry, exists: true }))
		}
	} catch (error) {
		showError(errorMessage(error, 'Die Konten konnten nicht geladen werden.'))
	} finally {
		if (id === latestSearch) {
			searching.value = false
		}
	}
}

async function save() {
	saving.value = true
	try {
		account.value = (await saveSettings({ sortAccount: account.value?.id ?? null })).sortAccount
		showSuccess('Gespeichert')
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
	search('')
	try {
		account.value = (await getSettings()).sortAccount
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
.checks { width: 100%; margin-block: 12px; }
.checks th, .checks td { padding: 8px 12px 8px 0; text-align: start; vertical-align: top; border-bottom: 1px solid var(--color-border); white-space: normal; }
.checks th { color: var(--color-text-maxcontrast); }
.checks small { display: block; color: var(--color-text-maxcontrast); }
.checks__status { font-weight: bold; white-space: nowrap; }
.checks__status--ok { color: var(--color-element-success); }
.checks__status--warning { color: var(--color-element-warning); }
.checks__status--error { color: var(--color-element-error); }
</style>
