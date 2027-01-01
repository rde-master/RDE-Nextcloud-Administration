<template>
	<NcSelect :model-value="modelValue"
		:input-label="label"
		placeholder="Konto suchen …"
		label="displayName"
		:multiple="multiple"
		:options="options"
		:filterable="false"
		:loading="searching"
		:disabled="disabled"
		@update:model-value="emit('update:modelValue', $event)"
		@search="search">
		<template #option="option">
			{{ option.displayName }} ({{ option.id }})
		</template>
		<template #no-options>
			Kein Konto gefunden
		</template>
	</NcSelect>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { showError } from '@nextcloud/dialogs'
import NcSelect from '@nextcloud/vue/components/NcSelect'
import { errorMessage, searchAccounts } from '../services/api.js'

const props = defineProps({
	modelValue: { type: [Object, Array], default: null },
	label: { type: String, required: true },
	multiple: { type: Boolean, default: false },
	disabled: { type: Boolean, default: false },
})
const emit = defineEmits(['update:modelValue'])

const accounts = ref([])
const searching = ref(false)
const options = computed(() => props.multiple
	? accounts.value.filter((account) => !props.modelValue.some((chosen) => chosen.id === account.id))
	: accounts.value)

let latest = 0
async function search(text) {
	const id = ++latest
	searching.value = true
	try {
		const found = await searchAccounts(text)
		// Ältere Antworten verwerfen, wenn inzwischen weitergetippt wurde.
		if (id === latest) {
			accounts.value = found
		}
	} catch (error) {
		showError(errorMessage(error, 'Die Konten konnten nicht geladen werden.'))
	} finally {
		if (id === latest) {
			searching.value = false
		}
	}
}
onMounted(() => search(''))
</script>
