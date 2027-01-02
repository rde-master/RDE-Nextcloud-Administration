<template>
	<NcContent app-name="rde_nextcloud_administration">
		<NcAppNavigation aria-label="Bereiche">
			<template #list>
				<NcAppNavigationItem v-for="area in areas"
					:key="area.id"
					:name="area.name"
					:href="'#/' + area.id"
					:active="area.id === current">
					<template #icon>
						<NcIconSvgWrapper :path="area.icon" />
					</template>
				</NcAppNavigationItem>
			</template>
		</NcAppNavigation>
		<NcAppContent>
			<SortView v-if="current === 'sortieren'" />
			<TaggingView v-else-if="current === 'ohne-tags'" />
			<HistoryView v-else-if="current === 'verlauf'" />
			<SettingsView v-else-if="current === 'einstellungen'" />
			<BackupView v-else-if="current === 'backup'" />
		</NcAppContent>
	</NcContent>
</template>

<script setup>
import { defineAsyncComponent, onBeforeUnmount, onMounted, ref } from 'vue'
import { loadState } from '@nextcloud/initial-state'
import NcAppContent from '@nextcloud/vue/components/NcAppContent'
import NcAppNavigation from '@nextcloud/vue/components/NcAppNavigation'
import NcAppNavigationItem from '@nextcloud/vue/components/NcAppNavigationItem'
import NcContent from '@nextcloud/vue/components/NcContent'
import NcIconSvgWrapper from '@nextcloud/vue/components/NcIconSvgWrapper'
import BackupView from './views/BackupView.vue'
import HistoryView from './views/HistoryView.vue'
import SettingsView from './views/SettingsView.vue'
import { areaFromHash, visibleAreas } from './services/areas.js'

// pdf.js ist groß und wird nur für die Bereiche mit Vorschau geladen.
const SortView = defineAsyncComponent(() => import('./views/SortView.vue'))
const TaggingView = defineAsyncComponent(() => import('./views/TaggingView.vue'))

const areas = visibleAreas(loadState('rde_nextcloud_administration', 'access', {}))
const current = ref(areaFromHash(window.location.hash, areas))
const onHashChange = () => {
	current.value = areaFromHash(window.location.hash, areas)
}
onMounted(() => window.addEventListener('hashchange', onHashChange))
onBeforeUnmount(() => window.removeEventListener('hashchange', onHashChange))
</script>
