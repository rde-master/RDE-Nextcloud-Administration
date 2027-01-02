<template>
	<div class="tagging">
		<form class="tagging__form" @submit.prevent="submit">
			<h2>PDFs ohne Tags</h2>
			<template v-if="choosing">
				<FolderTiles :model-value="folder" :folders="folders" label="Ordner" @update:model-value="chooseFolder" />
			</template>
			<div v-else class="tagging__folder">
				<span data-test="tagging-folder">Ordner: {{ folder.path }}</span>
				<NcButton :disabled="busy" @click="choosing = true">
					Anderer Ordner
				</NcButton>
			</div>
			<NcCheckboxRadioSwitch v-model="recursive" :disabled="busy">
				Unterordner einbeziehen
			</NcCheckboxRadioSwitch>

			<NcNoteCard v-if="last" :type="last.problems ? 'warning' : 'success'" data-test="tagging-last">
				<p>{{ last.text }}</p>
				<NcButton v-if="last.files.length" :disabled="busy" @click="undo">
					Rückgängig
				</NcButton>
			</NcNoteCard>

			<template v-if="folder">
				<NcLoadingIcon v-if="files === null" name="Dokumente laden" />
				<NcEmptyContent v-else-if="files.length === 0" name="Alles getaggt" description="Hier gibt es keine PDFs ohne Tags." />
				<template v-else>
					<label class="tagging__all">
						<input type="checkbox" :checked="allChosen" :indeterminate.prop="chosen.size > 0 && !allChosen" :disabled="busy" @change="toggleAll">
						<span data-test="tagging-count">Alle auswählen ({{ chosen.size }} von {{ files.length }})</span>
					</label>
					<p v-if="total > files.length">
						Insgesamt sind es {{ total }}. Die nächsten erscheinen, sobald diese getaggt sind.
					</p>
					<ul class="tagging__files">
						<li v-for="file in files" :key="file.id" :class="{ 'tagging__file--open': file.id === open }">
							<input type="checkbox" :checked="chosen.has(file.id)" :disabled="busy" :aria-label="`${file.path} auswählen`" @change="toggle(file.id)">
							<button type="button" :title="file.path" :aria-pressed="file.id === open" @click="open = file.id">
								<span>{{ file.name }}</span>
								<small>{{ file.path.slice(0, file.path.lastIndexOf('/')) || '/' }}</small>
							</button>
						</li>
					</ul>
					<div class="tagging__main">
						<TagSelect v-model="chosenTags" :tags="tags" :may-create="mayCreate" />
						<NcButton type="submit" variant="primary" :disabled="busy || chosen.size === 0 || chosenTags.length === 0">
							{{ busy ? `${done} von ${chosen.size} …` : `${chosen.size} ${chosen.size === 1 ? 'Dokument' : 'Dokumente'} taggen` }}
						</NcButton>
					</div>
				</template>
			</template>
		</form>
		<PdfPreview v-if="open !== null" class="tagging__preview" :file-id="open" :source="untaggedContentUrl" />
		<NcEmptyContent v-else class="tagging__preview" name="Vorschau" description="Ein Klick auf einen Namen zeigt das Dokument." />
	</div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from 'vue'
import { showError } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcCheckboxRadioSwitch from '@nextcloud/vue/components/NcCheckboxRadioSwitch'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import FolderTiles from '../components/FolderTiles.vue'
import PdfPreview from '../components/PdfPreview.vue'
import TagSelect from '../components/TagSelect.vue'
import { errorMessage, getFolders, getTags, getUntagged, tagFiles, untagFiles, untaggedContentUrl } from '../services/api.js'

/** So viele Dateien nimmt der Server je Aufruf an. */
const BATCH = 50

const folders = ref(null)
const folder = ref(null)
const choosing = ref(true)
const recursive = ref(true)
const files = ref(null)
const total = ref(0)
const open = ref(null)
const chosen = ref(new Set())
const tags = ref([])
const mayCreate = ref(false)
const chosenTags = ref([])
const busy = ref(false)
const done = ref(0)
const last = ref(null)

const allChosen = computed(() => files.value?.length > 0 && chosen.value.size === files.value.length)

function chooseFolder(chosenFolder) {
	folder.value = chosenFolder
	choosing.value = false
	last.value = null
	loadFiles()
}

let request = 0
async function loadFiles() {
	if (!folder.value) {
		return
	}
	const current = ++request
	files.value = null
	chosen.value = new Set()
	open.value = null
	try {
		const result = await getUntagged(folder.value.id, recursive.value)
		// Inzwischen kann ein anderer Ordner gewählt sein.
		if (current === request) {
			files.value = result.files
			total.value = result.total
		}
	} catch (error) {
		if (current === request) {
			folder.value = null
			choosing.value = true
			showError(errorMessage(error, 'Die Dokumente konnten nicht geladen werden.'))
		}
	}
}

async function loadTags() {
	const found = await getTags()
	tags.value = found.tags
	mayCreate.value = found.mayCreate
}

function toggle(id) {
	const next = new Set(chosen.value)
	if (!next.delete(id)) {
		next.add(id)
	}
	chosen.value = next
}

function toggleAll() {
	chosen.value = new Set(allChosen.value ? [] : files.value.map((file) => file.id))
}

const amount = (count) => `${count} ${count === 1 ? 'Dokument' : 'Dokumente'}`

async function submit() {
	if (busy.value || chosen.value.size === 0 || chosenTags.value.length === 0) {
		return
	}
	busy.value = true
	done.value = 0
	const ids = [...chosen.value]
	const tagged = []
	let skipped = 0
	let failed = 0
	let used = []
	let known = chosenTags.value.filter((tag) => tag.id !== '').map((tag) => tag.id)
	let fresh = chosenTags.value.filter((tag) => tag.id === '').map((tag) => tag.name)
	try {
		for (let i = 0; i < ids.length; i += BATCH) {
			const result = await tagFiles(ids.slice(i, i + BATCH), known, fresh)
			// Ab jetzt gibt es auch die neuen Tags.
			used = result.tags
			known = used.map((tag) => tag.id)
			fresh = []
			tagged.push(...result.done)
			skipped += result.skipped.length
			failed += result.failed.length
			done.value = Math.min(i + BATCH, ids.length)
		}
	} catch (error) {
		showError(errorMessage(error, 'Das Taggen ist fehlgeschlagen.'))
	}
	if (used.length > 0) {
		last.value = {
			files: tagged,
			tags: known,
			problems: tagged.length < ids.length,
			text: `${amount(tagged.length)} getaggt mit: ${used.map((tag) => tag.name).join(', ')}.`
				+ (skipped ? ` Inzwischen schon getaggt: ${skipped}.` : '')
				+ (failed ? ` Nicht gelungen: ${failed}.` : ''),
		}
		// Neu angelegte Tags haben jetzt eine ID. Die Auswahl bleibt für die nächsten Dokumente.
		chosenTags.value = used
	}
	await refresh()
}

async function undo() {
	busy.value = true
	let failed = 0
	try {
		for (let i = 0; i < last.value.files.length; i += BATCH) {
			failed += (await untagFiles(last.value.files.slice(i, i + BATCH), last.value.tags)).failed.length
		}
		last.value = { files: [], problems: failed > 0, text: failed ? `Bei ${amount(failed)} ließen sich die Tags nicht entfernen.` : 'Zurückgenommen.' }
	} catch (error) {
		showError(errorMessage(error, 'Rückgängig ist fehlgeschlagen.'))
	}
	await refresh()
}

async function refresh() {
	await Promise.all([loadFiles(), loadTags().catch(() => {})])
	busy.value = false
}

watch(recursive, loadFiles)
onMounted(async () => {
	try {
		[folders.value] = await Promise.all([getFolders(), loadTags()])
	} catch (error) {
		showError(errorMessage(error, 'Tags und Ordner konnten nicht geladen werden.'))
	}
})
</script>

<style scoped>
.tagging { display: grid; grid-template-columns: minmax(320px, 480px) 1fr; height: 100%; }
.tagging__form { display: flex; flex-direction: column; gap: 12px; padding: 12px 16px 24px; overflow: auto; border-inline-end: 1px solid var(--color-border); }
.tagging__form h2 { margin: 0; padding-inline-start: 40px; }
.tagging__folder { display: flex; align-items: center; justify-content: space-between; gap: 8px; overflow-wrap: anywhere; }
.tagging__all { display: flex; align-items: center; gap: 8px; font-weight: bold; cursor: pointer; }
.tagging__form input[type=checkbox] { flex: none; width: 18px; height: 18px; min-height: 0; margin: 0 4px; cursor: pointer; }
.tagging__files li { display: flex; align-items: center; gap: 4px; border-bottom: 1px solid var(--color-border); }
.tagging__files button { flex: 1; min-width: 0; margin: 0; padding: 6px 8px; border: 0; border-radius: var(--border-radius); background: transparent; color: inherit; font-weight: normal; text-align: start; white-space: normal; cursor: pointer; }
.tagging__files button:hover { background: var(--color-background-hover); }
.tagging__files span, .tagging__files small { display: block; overflow-wrap: anywhere; }
.tagging__files small { color: var(--color-text-maxcontrast); }
.tagging__files .tagging__file--open { background: var(--color-primary-element-light); }
/* Bleibt auch bei langen Listen sichtbar. */
.tagging__main { position: sticky; z-index: 1; inset-block-end: -24px; margin-block-end: -24px; padding-block: 12px 24px; display: flex; flex-direction: column; align-items: flex-end; gap: 8px; background: var(--color-main-background); }
.tagging__main :deep(.v-select) { width: 100%; margin: 0; }
.tagging__preview { min-width: 0; }
@media (max-width: 1000px) {
	.tagging { grid-template-columns: 1fr; height: auto; }
	.tagging__preview { order: -1; height: 55vh; padding-block-start: 44px; }
	.tagging__form { border: 0; overflow: visible; }
}
</style>
