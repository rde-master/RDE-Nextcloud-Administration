<template>
	<section class="folders" :aria-label="label">
		<strong>{{ label }}</strong>
		<p class="folders__chosen" data-test="folder-chosen">{{ modelValue ? `Gewählt: ${modelValue.path}` : 'Noch keiner gewählt' }}</p>
		<!-- Enter in der Suche soll nicht sortieren. -->
		<NcTextField v-model="search"
			label="Ordner suchen"
			autocomplete="off"
			:show-trailing-button="search !== ''"
			trailing-button-label="Suche leeren"
			@trailing-button-click="search = ''"
			@keydown.enter.exact.prevent />
		<div v-if="!searching && parent !== '/'" class="folders__path">
			<NcButton variant="tertiary" aria-label="Eine Ebene höher" @click="parent = parentOf(parent)">
				<template #icon><NcIconSvgWrapper :path="mdiArrowLeft" /></template>
			</NcButton>
			<span data-test="folder-level">{{ parent }}</span>
		</div>
		<NcLoadingIcon v-if="folders === null" name="Ordner laden" />
		<p v-else-if="tiles.length === 0">
			{{ searching ? 'Kein passender Ordner' : 'Keine Unterordner' }}
		</p>
		<ul v-else ref="list" class="folders__tiles">
			<li v-for="tile in tiles" :key="tile.id" class="folders__tile" :class="{ 'folders__tile--chosen': tile.id === modelValue?.id }">
				<button type="button"
					class="folders__choose"
					:aria-pressed="tile.id === modelValue?.id"
					:aria-label="tile.path"
					:title="tile.path"
					@click="emit('update:modelValue', tile)">
					<NcIconSvgWrapper :path="tile.id === modelValue?.id ? mdiFolderCheck : mdiFolder" :size="28" />
					<span class="folders__name">{{ nameOf(tile.path) }}</span>
					<small v-if="searching && tile.path !== '/'">{{ parentOf(tile.path) }}</small>
				</button>
				<button v-if="tile.path !== '/' && tree.has(tile.path)"
					type="button"
					class="folders__open"
					:aria-label="`Unterordner von ${tile.path} öffnen`"
					title="Unterordner öffnen"
					@click="open(tile.path)">
					<NcIconSvgWrapper :path="mdiChevronRight" />
				</button>
			</li>
		</ul>
		<small v-if="searching && tiles.length === LIMIT">Es gibt noch mehr Treffer. Bitte genauer suchen.</small>
	</section>
</template>

<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { mdiArrowLeft, mdiChevronRight, mdiFolder, mdiFolderCheck } from '@mdi/js'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import NcTextField from '@nextcloud/vue/components/NcTextField'
import { filterFolders, folderTree } from '../services/search.js'

const LIMIT = 60

const props = defineProps({
	modelValue: { type: Object, default: null },
	folders: { type: Array, default: null },
	label: { type: String, default: 'Zielordner' },
})
const emit = defineEmits(['update:modelValue'])

const list = ref(null)
const search = ref('')
const parent = ref('/')
const searching = computed(() => search.value.trim() !== '')
const tree = computed(() => folderTree(props.folders ?? []))
const tiles = computed(() => {
	if (searching.value) {
		return filterFolders(props.folders ?? [], search.value, LIMIT)
	}
	const children = tree.value.get(parent.value) ?? []
	// Auch die oberste Ebene selbst ist ein mögliches Ziel.
	return parent.value === '/' ? [...(props.folders ?? []).filter(({ path }) => path === '/'), ...children] : children
})

/** Ab der geöffneten Ebene, damit auch ein nicht beschreibbarer Ordner dazwischen sichtbar ist: „Privat/Rechnungen“. */
function nameOf(path) {
	if (path === '/') {
		return 'Oberste Ebene'
	}
	const level = parentOf(path)
	return path.slice(level === '/' ? 1 : level.length + 1)
}

/** Nächsthöherer Ordner, den es in der Liste gibt: Nicht beschreibbare fehlen darin. */
function parentOf(path) {
	for (const [candidate, children] of tree.value) {
		if (children.some((child) => child.path === path)) {
			return candidate
		}
	}
	return '/'
}

function open(path) {
	search.value = ''
	parent.value = path
	nextTick(() => list.value?.querySelector('button')?.focus())
}

// Von außen gewählt, etwa ein eben angelegter Ordner: dessen Ebene zeigen.
watch(() => props.modelValue?.id, () => {
	if (props.modelValue && !tiles.value.some(({ id }) => id === props.modelValue.id)) {
		search.value = ''
		parent.value = parentOf(props.modelValue.path)
	}
})
// Die geöffnete Ebene kann inzwischen verschwunden sein.
watch(tree, () => {
	if (!tree.value.has(parent.value)) {
		parent.value = '/'
	}
})
</script>

<style scoped>
.folders { display: flex; flex-direction: column; gap: 8px; }
.folders__chosen { color: var(--color-text-maxcontrast); overflow-wrap: anywhere; }
.folders__path { display: flex; align-items: center; gap: 4px; overflow-wrap: anywhere; }
/* Feste Zeilenhöhe nach Inhalt: Sonst drückt die begrenzte Höhe viele Kacheln zusammen. */
.folders__tiles { flex: none; display: grid; grid-auto-rows: max-content; grid-template-columns: repeat(auto-fill, minmax(150px, 1fr)); gap: 8px; max-height: 320px; overflow: auto; padding: 2px; }
.folders__tile { display: flex; min-width: 0; border: 2px solid var(--color-border); border-radius: var(--border-radius-large); background: var(--color-main-background); overflow: hidden; }
.folders__tile:hover { border-color: var(--color-primary-element); }
.folders__tile--chosen { border-color: var(--color-primary-element); background: var(--color-primary-element-light); color: var(--color-primary-element-light-text); }
.folders__tile button { margin: 0; border: 0; border-radius: 0; background: transparent; color: inherit; font-weight: normal; cursor: pointer; }
.folders__tile button:hover { background: var(--color-background-hover); }
.folders__tile button:focus-visible { outline: 2px solid var(--color-main-text); outline-offset: -2px; }
.folders__tile .folders__choose { flex: 1; min-width: 0; min-height: 76px; padding: 8px; display: flex; flex-direction: column; align-items: flex-start; gap: 2px; text-align: start; white-space: normal; }
.folders__choose > :first-child { min-width: 0; min-height: 0; }
.folders__name, .folders__choose small { max-width: 100%; overflow-wrap: anywhere; }
.folders__choose small { color: var(--color-text-maxcontrast); }
.folders__tile .folders__open { flex: none; width: 36px; padding: 0; display: flex; align-items: center; justify-content: center; border-inline-start: 1px solid var(--color-border); }
</style>
