<script setup lang="ts">
const props = withDefaults(defineProps<{
  value: number | null | undefined
  label: string
  hint?: string
  // Colour used when the value is above zero.
  tone?: 'error' | 'warning' | 'neutral'
  // Text shown instead of the number when the value is null (for example an unreadable queue).
  nullText?: string
}>(), { tone: 'error', hint: undefined, nullText: '-' })

const emit = defineEmits<{ select: [] }>()

const active = computed(() => typeof props.value === 'number' && props.value > 0)
const clickable = computed(() => active.value)

const valueClass = computed(() => {
  if (!active.value) return 'text-muted'
  if (props.tone === 'error') return 'text-error'
  if (props.tone === 'warning') return 'text-warning'
  return 'text-highlighted'
})

const boxClass = computed(() => {
  if (!active.value || props.tone === 'neutral') return 'border-default'
  return props.tone === 'error' ? 'border-error/40 bg-error/5' : 'border-warning/40 bg-warning/5'
})
</script>

<template>
  <component
    :is="clickable ? 'button' : 'div'"
    :type="clickable ? 'button' : undefined"
    class="text-left rounded-md border px-3 py-2 min-w-0"
    :class="[boxClass, clickable ? 'cursor-pointer hover:bg-elevated/60 focus-visible:outline-2 focus-visible:outline-primary' : '']"
    @click="clickable && emit('select')"
  >
    <div class="text-2xl font-semibold tabular-nums" :class="valueClass">
      <template v-if="value === null || value === undefined">
        <span class="text-base font-medium text-muted">{{ nullText }}</span>
      </template>
      <template v-else>{{ value }}</template>
    </div>
    <div class="text-xs text-muted leading-snug mt-0.5">{{ label }}</div>
    <div v-if="hint" class="text-xs text-dimmed leading-snug">{{ hint }}</div>
  </component>
</template>
