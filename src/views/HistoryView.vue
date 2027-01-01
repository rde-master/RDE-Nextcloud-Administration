<template>
	<div class="history">
		<h2>Verlauf</h2>
		<NcLoadingIcon v-if="entries === null" name="Verlauf lädt" />
		<NcEmptyContent v-else-if="entries.length === 0" name="Noch nichts sortiert" />
		<table v-else>
			<thead>
				<tr><th>Zeitpunkt</th><th>Alter und neuer Pfad</th><th>Tags</th><th>Status</th></tr>
			</thead>
			<tbody>
				<tr v-for="entry in entries" :key="entry.id" :data-entry="entry.id">
					<td>{{ formatTime(entry.createdAt) }}</td>
					<td class="history__path">
						{{ entry.oldPath }}<br>→ {{ entry.newPath }}
					</td>
					<td>{{ entry.tags.join(', ') || '–' }}</td>
					<td>
						<template v-if="entry.undoneAt">
							Zurückgenommen
						</template>
						<template v-else>
							{{ entry.failedTags.length ? `Sortiert, Tags fehlen: ${entry.failedTags.join(', ')}` : 'Sortiert' }}
							<div class="history__buttons">
								<NcButton :disabled="busy" @click="undo(entry)">
									Rückgängig
								</NcButton>
								<NcButton v-if="entry.failedTags.length" :disabled="busy" @click="retry(entry)">
									Tags noch einmal setzen
								</NcButton>
							</div>
						</template>
					</td>
				</tr>
			</tbody>
		</table>
		<NcButton v-if="more" :disabled="busy" @click="load(entries.at(-1).id)">
			Ältere anzeigen
		</NcButton>
	</div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { showError, showSuccess, showWarning } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { errorMessage, getHistory, retryTags } from '../services/api.js'
import { undoWithQuestions } from '../services/undo.js'

const entries = ref(null)
const more = ref(false)
const busy = ref(false)
const formatTime = (seconds) => new Date(seconds * 1000).toLocaleString('de-DE', { dateStyle: 'medium', timeStyle: 'short' })
const replace = (entry) => {
	entries.value = entries.value.map((old) => old.id === entry.id ? entry : old)
}

async function run(action, fallback) {
	busy.value = true
	try {
		await action()
	} catch (error) {
		showError(errorMessage(error, fallback))
	} finally {
		busy.value = false
	}
}

const load = (before) => run(async () => {
	const page = await getHistory(before)
	entries.value = [...(before ? entries.value : []), ...page.entries]
	more.value = page.more
}, 'Der Verlauf konnte nicht geladen werden.')

const undo = (entry) => run(async () => {
	const result = await undoWithQuestions(entry.id)
	if (result !== null) {
		replace(result.entry)
		result.warnings.forEach((warning) => showWarning(warning))
		showSuccess(`Liegt wieder hier: ${result.path}`)
	}
}, 'Rückgängig ist fehlgeschlagen.')

const retry = (entry) => run(async () => replace(await retryTags(entry.id)), 'Die Tags konnten nicht gesetzt werden.')

onMounted(() => load())
</script>

<style scoped>
.history { padding: 12px 24px 48px; padding-inline-start: 56px; }
.history table { width: 100%; margin-block: 12px; }
.history th, .history td { padding: 8px 12px 8px 0; text-align: start; vertical-align: top; border-bottom: 1px solid var(--color-border); white-space: normal; }
.history th { color: var(--color-text-maxcontrast); }
.history__path { overflow-wrap: anywhere; }
.history__buttons { display: flex; flex-wrap: wrap; gap: 8px; margin-block-start: 4px; }
</style>
