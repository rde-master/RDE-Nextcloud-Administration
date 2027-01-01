<template>
	<NcDialog :name="name" :message="message" :buttons="buttons" @update:open="emit('close', null)" />
</template>

<script setup>
import NcDialog from '@nextcloud/vue/components/NcDialog'

const props = defineProps({
	name: { type: String, required: true },
	message: { type: String, required: true },
	choices: { type: Array, required: true },
})
const emit = defineEmits(['close'])

const buttons = [
	{ label: 'Abbrechen', callback: () => emit('close', null) },
	...props.choices.map(({ label, value, primary }) => ({
		label,
		variant: primary ? 'primary' : 'secondary',
		callback: () => emit('close', value),
	})),
]
</script>
