<template>
	<section class="preview" aria-label="PDF-Vorschau">
		<div class="preview__bar">
			<NcButton variant="tertiary" aria-label="Vorige Seite" :disabled="page <= 1" @click="page--">
				<template #icon><NcIconSvgWrapper :path="mdiChevronLeft" /></template>
			</NcButton>
			<span class="preview__page" aria-live="polite">Seite {{ pages ? page : '–' }} von {{ pages || '–' }}</span>
			<NcButton variant="tertiary" aria-label="Nächste Seite" :disabled="page >= pages" @click="page++">
				<template #icon><NcIconSvgWrapper :path="mdiChevronRight" /></template>
			</NcButton>
			<NcButton variant="tertiary" aria-label="Verkleinern" :disabled="!pages || zoom <= 0.5" @click="zoom /= 1.25">
				<template #icon><NcIconSvgWrapper :path="mdiMagnifyMinusOutline" /></template>
			</NcButton>
			<NcButton variant="tertiary" aria-label="Vergrößern" :disabled="!pages || zoom >= 5" @click="zoom *= 1.25">
				<template #icon><NcIconSvgWrapper :path="mdiMagnifyPlusOutline" /></template>
			</NcButton>
			<NcButton variant="tertiary" aria-label="Drehen" :disabled="!pages" @click="rotation = (rotation + 90) % 360">
				<template #icon><NcIconSvgWrapper :path="mdiRotateRight" /></template>
			</NcButton>
		</div>
		<div ref="area" class="preview__area" tabindex="0" aria-label="Seite">
			<NcLoadingIcon v-if="loading" :size="48" name="Vorschau lädt" />
			<NcEmptyContent v-else-if="error" :name="error" description="Sortieren ist trotzdem möglich." />
			<canvas v-show="!loading && !error" ref="canvas" role="img" :aria-label="`Seite ${page}`" />
		</div>
	</section>
</template>

<script setup>
import { nextTick, onBeforeUnmount, onMounted, ref, shallowRef, watch } from 'vue'
import { getRequestToken } from '@nextcloud/auth'
import { generateFilePath, generateUrl } from '@nextcloud/router'
import { mdiChevronLeft, mdiChevronRight, mdiMagnifyMinusOutline, mdiMagnifyPlusOutline, mdiRotateRight } from '@mdi/js'
import { getDocument, GlobalWorkerOptions } from 'pdfjs-dist'
import NcButton from '@nextcloud/vue/components/NcButton'
import NcEmptyContent from '@nextcloud/vue/components/NcEmptyContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import NcLoadingIcon from '@nextcloud/vue/components/NcLoadingIcon'
import { contentUrl } from '../services/api.js'

const APP = 'rde_nextcloud_administration'
const absolute = (path) => new URL(path, window.location.origin).href
const assets = (folder) => absolute(generateUrl(`/apps/${APP}/pdfjs/${folder}/`))
GlobalWorkerOptions.workerSrc = absolute(generateFilePath(APP, 'js', 'pdfjs/pdf.worker.min.mjs'))

const props = defineProps({
	fileId: { type: Number, required: true },
	/** Woher der Inhalt kommt, im Normalfall aus dem Eingang */
	source: { type: Function, default: contentUrl },
})

const area = ref(null)
const canvas = ref(null)
const pdf = shallowRef(null)
const page = ref(1)
const pages = ref(0)
const zoom = ref(1)
const rotation = ref(0)
const loading = ref(true)
const error = ref('')

let loadingTask = null
let renderTask = null
let renderId = 0

async function load() {
	close()
	loading.value = true
	error.value = ''
	pages.value = 0
	page.value = 1
	zoom.value = 1
	rotation.value = 0
	const task = loadingTask = getDocument({
		url: absolute(props.source(props.fileId)),
		httpHeaders: { requesttoken: getRequestToken() ?? '' },
		cMapUrl: assets('cmaps'),
		standardFontDataUrl: assets('standard_fonts'),
		iccUrl: assets('iccs'),
		wasmUrl: absolute(generateFilePath(APP, 'js', 'pdfjs/wasm/')),
		// Die App stückelt nicht, eine PDF kommt immer am Stück.
		disableRange: true,
	})
	try {
		const document = await task.promise
		if (task !== loadingTask) {
			return
		}
		pdf.value = document
		pages.value = document.numPages
		loading.value = false
		await nextTick()
		await render()
	} catch (e) {
		if (task !== loadingTask) {
			return
		}
		loading.value = false
		error.value = {
			PasswordException: 'Dieses PDF ist mit einem Passwort geschützt.',
			InvalidPDFException: 'Dieses PDF ist beschädigt.',
		}[e?.name] ?? 'Die Vorschau konnte nicht geladen werden.'
	}
}

async function render() {
	if (!pdf.value || !canvas.value) {
		return
	}
	const id = ++renderId
	renderTask?.cancel()
	try {
		const current = await pdf.value.getPage(page.value)
		if (id !== renderId) {
			return
		}
		const turn = (current.rotate + rotation.value) % 360
		const natural = current.getViewport({ scale: 1, rotation: turn })
		const fit = Math.max(area.value.clientWidth - 32, 200) / natural.width
		const viewport = current.getViewport({ scale: fit * zoom.value, rotation: turn })
		// Große Pläne begrenzen, damit der Browser die Fläche noch zeichnen kann.
		const density = Math.min(window.devicePixelRatio || 1, Math.sqrt(16e6 / (viewport.width * viewport.height)))
		canvas.value.width = Math.floor(viewport.width * density)
		canvas.value.height = Math.floor(viewport.height * density)
		canvas.value.style.width = `${Math.floor(viewport.width)}px`
		canvas.value.dataset.rendered = ''
		renderTask = current.render({ canvas: canvas.value, viewport, transform: [density, 0, 0, density, 0, 0] })
		await renderTask.promise
		canvas.value.dataset.rendered = `${page.value}`
	} catch (e) {
		if (id === renderId && e?.name !== 'RenderingCancelledException') {
			error.value = 'Diese Seite kann nicht angezeigt werden.'
		}
	}
}

function close() {
	renderId++
	renderTask?.cancel()
	renderTask = null
	loadingTask?.destroy()
	loadingTask = null
	pdf.value = null
	if (canvas.value) {
		// Sonst wäre beim Wechsel kurz noch die vorige Datei zu sehen.
		canvas.value.width = 0
		canvas.value.dataset.rendered = ''
	}
}

watch(() => props.fileId, load)
watch([page, zoom, rotation], () => {
	error.value = ''
	render()
})

let observer
let width = 0
onMounted(() => {
	load()
	observer = new ResizeObserver(([entry]) => {
		if (Math.abs(entry.contentRect.width - width) > 20) {
			width = entry.contentRect.width
			render()
		}
	})
	observer.observe(area.value)
})
onBeforeUnmount(() => {
	observer?.disconnect()
	close()
})
</script>

<style scoped>
.preview { display: flex; flex-direction: column; min-height: 0; height: 100%; }
.preview__bar { display: flex; align-items: center; justify-content: center; gap: 4px; padding: 4px; border-bottom: 1px solid var(--color-border); }
.preview__page { min-width: 110px; text-align: center; }
.preview__area { flex: 1; min-height: 0; overflow: auto; padding: 16px; background: var(--color-background-dark); text-align: center; }
.preview__area canvas { background: #fff; box-shadow: 0 0 6px var(--color-box-shadow); max-width: none; }
</style>
