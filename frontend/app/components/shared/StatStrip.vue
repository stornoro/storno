<script setup lang="ts">
// One bordered strip of figures, hairlines between cells. Used at the top of list and document pages.
type Tone = 'default' | 'primary' | 'success' | 'warning' | 'error'

const props = defineProps<{
  /** `progress` (0 to 100) draws a thin bar under the value, in the tone of the cell. */
  items: { label: string, value: string | number, tone?: Tone, hint?: string, progress?: number }[]
}>()

const toneClass: Record<Tone, string> = {
  default: 'text-highlighted',
  primary: 'text-primary',
  success: 'text-success',
  warning: 'text-warning',
  error: 'text-error',
}

const barClass: Record<Tone, string> = {
  default: 'bg-(--ui-text-muted)',
  primary: 'bg-primary',
  success: 'bg-success',
  warning: 'bg-warning',
  error: 'bg-error',
}

const colsClass = computed(() => {
  if (props.items.length === 5) return 'grid-cols-2 sm:grid-cols-3 xl:grid-cols-5'
  if (props.items.length === 4) return 'grid-cols-2 lg:grid-cols-4'
  if (props.items.length === 2) return 'grid-cols-2'
  return 'grid-cols-3'
})
</script>

<template>
  <div class="grid gap-px rounded-lg border border-default bg-(--ui-border) overflow-hidden" :class="colsClass">
    <div v-for="item in items" :key="item.label" class="bg-default p-4 min-w-0">
      <div class="text-xs text-muted">{{ item.label }}</div>
      <div class="mt-1.5 text-xl font-semibold tabular-nums truncate" :class="toneClass[item.tone ?? 'default']">
        {{ item.value }}
      </div>
      <div v-if="item.progress != null" class="mt-1.5 h-1 rounded-full bg-elevated overflow-hidden" aria-hidden="true">
        <div class="h-1 rounded-full" :class="barClass[item.tone ?? 'default']" :style="{ width: `${Math.max(0, Math.min(100, item.progress))}%` }" />
      </div>
      <div v-if="item.hint" class="mt-1 text-xs text-muted truncate" :title="item.hint">{{ item.hint }}</div>
    </div>
  </div>
</template>
