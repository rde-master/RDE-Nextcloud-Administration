<template>
	<NcSelect :model-value="modelValue"
		input-label="Tags"
		label="name"
		multiple
		:options="options"
		:filterable="false"
		:close-on-select="false"
		:selectable="() => true"
		@update:model-value="emit('update:modelValue', $event)"
		@search="search = $event">
		<template #option="option">
			{{ option.isNew ? `Neuen Tag anlegen: ${option.name}` : option.name }}
		</template>
		<template #no-options>
			{{ mayCreate ? 'Kein passender Tag' : 'Kein passender Tag. Neue Tags dürfen hier nur Admins anlegen.' }}
		</template>
	</NcSelect>
</template>

<script setup>
import { computed, ref } from 'vue'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { suggestTags } from '../services/search.js'

const props = defineProps({
	modelValue: { type: Array, required: true },
	tags: { type: Array, required: true },
	mayCreate: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const search = ref('')
const options = computed(() => suggestTags(props.tags, props.modelValue, search.value, props.mayCreate))
</script>
