<script setup lang="ts">
const props = defineProps<{
  label: string
  field: string
  sort: string
  order: string
}>()

const emit = defineEmits<{ sort: [field: string, order: 'asc' | 'desc'] }>()

const active = computed(() => props.sort === props.field)
const icon = computed(() => {
  if (!active.value) return 'i-lucide-arrow-up-down'
  return props.order === 'asc' ? 'i-lucide-arrow-up-narrow-wide' : 'i-lucide-arrow-down-wide-narrow'
})

// First click on a new column sorts descending (newest or Z first), the next one flips it.
function toggle() {
  emit('sort', props.field, active.value && props.order === 'desc' ? 'asc' : 'desc')
}
</script>

<template>
  <UButton
    variant="ghost"
    color="neutral"
    size="xs"
    class="-mx-2 font-semibold"
    :trailing-icon="icon"
    @click="toggle"
  >
    {{ label }}
  </UButton>
</template>
