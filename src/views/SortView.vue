<template>
	<div class="sort" @keydown.ctrl.enter.prevent="submit(false)" @keydown.meta.enter.prevent="submit(false)">
		<form class="sort__form" @submit.prevent="submit(false)">
			<div class="sort__inbox">
				<NcSelect v-model="inbox"
					input-label="Eingang"
					label="name"
					:options="inboxOptions"
					:clearable="false"
					:searchable="false" />
				<span class="sort__count" data-test="count">{{ files.length ? index + 1 : 0 }}/{{ files.length }}</span>
			</div>
			<NcNoteCard v-for="missing in missingInboxes" :key="missing.id" type="warning">
				Ein Eingangsordner fehlt. Bitte in den Einstellungen neu auswählen.
			</NcNoteCard>

			<NcNoteCard v-if="last" :type="last.failedTags.length ? 'warning' : 'success'" data-test="last">
				<p>„{{ baseName(last.oldPath) }}“ liegt jetzt hier: {{ last.newPath }}</p>
				<p v-if="last.failedTags.length">
					Diese Tags fehlen noch: {{ last.failedTags.join(', ') }}
				</p>
				<div class="sort__buttons">
					<NcButton :disabled="busy" @click="undoLast">
						Rückgängig
					</NcButton>
					<NcButton v-if="last.failedTags.length" :disabled="busy" @click="retryLast">
						Tags noch einmal setzen
					</NcButton>
				</div>
			</NcNoteCard>

			<template v-if="file">
				<div class="sort__name">
					<NcTextField ref="nameField"
						v-model="name"
						label="Name"
						:error="nameProblem !== ''"
						:helper-text="nameProblem"
						autocomplete="off" />
					<span class="sort__extension">.{{ file.extension }}</span>
				</div>

				<div>
					<NcSelect v-model="chosenTags"
						input-label="Tags"
						label="name"
						multiple
						:options="tagOptions"
						:filterable="false"
						:close-on-select="false"
						:selectable="() => true"
						@search="tagSearch = $event">
						<template #option="option">
							{{ option.isNew ? `Neuen Tag anlegen: ${option.name}` : option.name }}
						</template>
						<template #no-options>
							{{ mayCreateTags ? 'Kein passender Tag' : 'Kein passender Tag. Neue Tags dürfen hier nur Admins anlegen.' }}
						</template>
					</NcSelect>
					<small v-if="tagsCarried" class="sort__carried" data-test="tags-carried">Von der letzten Datei übernommen</small>
				</div>

				<div>
					<NcSelect v-model="folder"
						input-label="Zielordner"
						placeholder="Suchen …"
						label="path"
						:options="folderOptions"
						:filterable="false"
						:loading="folders === null"
						@search="folderSearch = $event">
						<template #no-options>
							Kein passender Ordner
						</template>
					</NcSelect>
					<small v-if="folderCarried" class="sort__carried" data-test="folder-carried">Von der letzten Datei übernommen</small>
				</div>

				<div v-if="newFolder !== null" class="sort__name">
					<NcTextField v-model="newFolder"
						:label="folder ? `Neuer Ordner in ${folder.path}` : 'Neuer Ordner'"
						:error="newFolder !== '' && newFolderProblem !== ''"
						:helper-text="newFolder === '' ? 'Wird erst beim Sortieren angelegt.' : newFolderProblem"
						autocomplete="off" />
					<NcButton variant="tertiary" @click="newFolder = null">
						Verwerfen
					</NcButton>
				</div>
				<div class="sort__buttons">
					<NcButton v-if="newFolder === null" variant="tertiary" @click="newFolder = ''">
						Neuer Ordner
					</NcButton>
					<NcButton v-if="chosenTags.length || folder" variant="tertiary" @click="clearCarried">
						Tags und Ordner leeren
					</NcButton>
				</div>

				<div class="sort__buttons sort__main">
					<NcButton :disabled="busy || files.length < 2" @click="skip">
						Überspringen
					</NcButton>
					<NcButton type="submit" variant="primary" :disabled="!ready" title="Strg/Cmd + Enter">
						Sortieren
					</NcButton>
				</div>
			</template>
			<NcLoadingIcon v-else-if="loading" name="Eingang lädt" />
			<NcEmptyContent v-else
				:name="inboxes.length ? 'Alles sortiert' : 'Kein Eingangsordner'"
				:description="inboxes.length ? 'Im Eingang liegen keine PDFs.' : 'Ein Admin legt die Eingangsordner in den Einstellungen fest.'">
				<template #action>
					<NcButton @click="reload">
						Neu laden
					</NcButton>
				</template>
			</NcEmptyContent>
		</form>
		<PdfPreview v-if="file" class="sort__preview" :file-id="file.id" />
	</div>
</template>

<script setup>
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { showError, showWarning } from '@nextcloud/dialogs'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcNoteCard from '@nextcloud/vue/components/NcNoteCard'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import PdfPreview from '../components/PdfPreview.vue'
import { errorMessage, getFiles, getFileTags, getFolders, getInboxes, getTags, retryTags, sortFile } from '../services/api.js'
import { nameError } from '../services/filename.js'
import { filterFolders, suggestTags } from '../services/search.js'
import { ask, undoWithQuestions } from '../services/undo.js'

const ALL = { id: null, name: 'Alle Eingänge' }

const inboxes = ref([])
const inbox = ref(ALL)
const files = ref([])
const index = ref(0)
const loading = ref(true)
const busy = ref(false)
const last = ref(null)

const nameField = ref(null)
const name = ref('')
const tags = ref([])
const mayCreateTags = ref(false)
const chosenTags = ref([])
const tagSearch = ref('')
const folders = ref(null)
const folder = ref(null)
const folderSearch = ref('')
const newFolder = ref(null)

// Was von der letzten Datei stammt. Sobald es geändert wird, gilt es nicht mehr als übernommen.
const carriedTags = ref(null)
const carriedFolder = ref(null)
const fileTagsReady = ref(false)

const file = computed(() => files.value[index.value] ?? null)
const baseName = (path) => path.slice(path.lastIndexOf('/') + 1)
const inboxOptions = computed(() => [ALL, ...inboxes.value.filter((entry) => entry.path !== null)
	.map((entry) => ({ id: entry.id, name: `${entry.path} (${entry.count})` }))])
const missingInboxes = computed(() => inboxes.value.filter((entry) => entry.path === null))
const nameProblem = computed(() => file.value ? nameError(name.value, '.' + file.value.extension) : '')
const newFolderProblem = computed(() => newFolder.value === null ? '' : nameError(newFolder.value))
const ready = computed(() => !busy.value && file.value !== null && fileTagsReady.value
	&& nameProblem.value === '' && folder.value !== null && newFolderProblem.value === '')
const tagOptions = computed(() => suggestTags(tags.value, chosenTags.value, tagSearch.value, mayCreateTags.value))
const folderOptions = computed(() => filterFolders(folders.value ?? [], folderSearch.value))
const tagsCarried = computed(() => carriedTags.value?.length > 0 && carriedTags.value.every((tag) => chosenTags.value.some((chosen) => chosen.name === tag.name)))
const folderCarried = computed(() => carriedFolder.value !== null && folder.value?.id === carriedFolder.value)

watch(inbox, () => loadFiles())
watch(() => file.value?.id, openFile)

async function openFile() {
	const current = file.value
	fileTagsReady.value = false
	newFolder.value = null
	if (!current) {
		return
	}
	name.value = current.name
	nextTick(() => nameField.value?.focus())
	const remembered = carriedTags.value ?? []
	chosenTags.value = [...remembered]
	try {
		const own = await getFileTags(current.id)
		if (file.value?.id === current.id) {
			chosenTags.value = [...own, ...chosenTags.value.filter((tag) => !own.some((entry) => entry.name === tag.name))]
			fileTagsReady.value = true
		}
	} catch (error) {
		// Ohne die vorhandenen Tags zu kennen, würde das Sortieren sie entfernen.
		if (file.value?.id === current.id) {
			showError(errorMessage(error, 'Die Tags der Datei konnten nicht geladen werden.'))
			if (error?.response?.status === 404) {
				loadFiles()
			}
		}
	}
}

async function loadFiles(openId = null) {
	loading.value = true
	try {
		const [foundInboxes, foundFiles] = await Promise.all([getInboxes(), getFiles(inbox.value.id)])
		inboxes.value = foundInboxes
		files.value = foundFiles
		index.value = Math.max(0, foundFiles.findIndex((entry) => entry.id === openId))
	} catch (error) {
		showError(errorMessage(error, 'Der Eingang konnte nicht geladen werden.'))
	} finally {
		loading.value = false
	}
}

async function loadChoices() {
	try {
		const [foundTags, foundFolders] = await Promise.all([getTags(), getFolders()])
		tags.value = foundTags.tags
		mayCreateTags.value = foundTags.mayCreate
		folders.value = foundFolders
	} catch (error) {
		showError(errorMessage(error, 'Tags und Ordner konnten nicht geladen werden.'))
	}
}

function reload() {
	loadFiles()
	loadChoices()
}

function clearCarried() {
	chosenTags.value = []
	folder.value = null
	carriedTags.value = null
	carriedFolder.value = null
}

function skip() {
	index.value = (index.value + 1) % files.value.length
}

async function submit(number) {
	if (!ready.value) {
		return
	}
	busy.value = true
	const current = file.value
	const withNewFolder = newFolder.value !== null
	try {
		const entry = await sortFile(current.id, {
			version: current.version,
			name: name.value,
			folder: folder.value.id,
			newFolder: newFolder.value ?? '',
			tags: chosenTags.value.filter((tag) => tag.id !== '').map((tag) => tag.id),
			newTags: chosenTags.value.filter((tag) => tag.id === '').map((tag) => tag.name),
			number,
		})
		last.value = entry
		if (withNewFolder || chosenTags.value.some((tag) => tag.id === '')) {
			await loadChoices()
		}
		// Nach dem Anlegen haben neue Tags und Ordner eine ID.
		const known = new Map(tags.value.map((tag) => [tag.name.toLocaleLowerCase('de'), tag]))
		carriedTags.value = chosenTags.value.map((tag) => known.get(tag.name.toLocaleLowerCase('de')) ?? tag)
		if (withNewFolder) {
			const path = entry.newPath.slice(0, entry.newPath.lastIndexOf('/'))
			folder.value = folders.value.find((option) => option.path === path) ?? folder.value
		}
		carriedFolder.value = folder.value.id
		removeCurrent(current.id)
	} catch (error) {
		busy.value = false
		const { reason, message, suggestion } = error?.response?.data ?? {}
		if (reason === 'exists' && !number) {
			const answer = await ask('Name ist schon vorhanden', `${message} Mit Nummer hieße die Datei „${suggestion}“.`, [
				{ label: 'Name ändern', value: 'rename' },
				{ label: 'Nummer anhängen', value: 'number', primary: true },
			])
			if (answer === 'number') {
				await submit(true)
			} else if (answer === 'rename') {
				nameField.value?.focus()
			}
			return
		}
		showError(errorMessage(error, 'Sortieren ist fehlgeschlagen.'))
		if (reason === 'gone' || reason === 'changed') {
			loadFiles(current.id)
			loadChoices()
		}
	} finally {
		busy.value = false
	}
}

function removeCurrent(id) {
	const done = files.value.find((entry) => entry.id === id)
	const count = inboxes.value.find((entry) => entry.id === done?.inboxId)
	if (count) {
		count.count--
	}
	files.value = files.value.filter((entry) => entry.id !== id)
	if (index.value >= files.value.length) {
		index.value = 0
	}
}

async function undoLast() {
	busy.value = true
	try {
		const result = await undoWithQuestions(last.value.id)
		if (result !== null) {
			result.warnings.forEach((warning) => showWarning(warning))
			last.value = null
			await Promise.all([loadFiles(result.fileId), loadChoices()])
			if (folder.value && !folders.value.some((option) => option.id === folder.value.id)) {
				folder.value = null
				carriedFolder.value = null
			}
		}
	} catch (error) {
		showError(errorMessage(error, 'Rückgängig ist fehlgeschlagen.'))
	} finally {
		busy.value = false
	}
}

async function retryLast() {
	busy.value = true
	try {
		last.value = await retryTags(last.value.id)
	} catch (error) {
		showError(errorMessage(error, 'Die Tags konnten nicht gesetzt werden.'))
	} finally {
		busy.value = false
	}
}

onMounted(reload)
</script>

<style scoped>
.sort { display: grid; grid-template-columns: minmax(320px, 420px) 1fr; height: 100%; }
.sort__form { display: flex; flex-direction: column; gap: 16px; padding: 12px 16px 24px; padding-block-start: 52px; overflow: auto; border-inline-end: 1px solid var(--color-border); }
.sort__form :deep(.v-select) { width: 100%; margin: 0; }
.sort__inbox, .sort__name { display: flex; align-items: flex-end; gap: 8px; }
.sort__inbox > :first-child, .sort__name > :first-child { flex: 1; min-width: 0; }
.sort__name { align-items: flex-start; }
.sort__extension { padding-block-start: 12px; }
.sort__count { padding-block-end: 8px; font-weight: bold; white-space: nowrap; }
.sort__carried { color: var(--color-text-maxcontrast); }
.sort__buttons { display: flex; flex-wrap: wrap; gap: 8px; }
.sort__main { justify-content: flex-end; }
.sort__preview { min-width: 0; }
@media (max-width: 1000px) {
	.sort { grid-template-columns: 1fr; height: auto; }
	.sort__preview { order: -1; height: 55vh; padding-block-start: 44px; }
	.sort__form { border: 0; padding-block-start: 16px; overflow: visible; }
}
</style>
