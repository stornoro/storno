<script setup lang="ts">
export interface ChartTooltipRow {
  label: string
  value: string
  color?: string
  /** Small text after the value, for example a change against the bucket before. */
  note?: string
  noteTone?: 'success' | 'error' | 'muted'
}

const props = defineProps<{
  /** Pointer position inside the chart box, in pixels. */
  x: number
  boxWidth: number
  title?: string
  rows: ChartTooltipRow[]
}>()

// The card sits beside the guideline and moves to its other side past the middle.
const flipped = computed(() => props.x > props.boxWidth * 0.55)
</script>

<template>
  <div
    class="pointer-events-none absolute top-1 z-20 w-max min-w-40 max-w-[min(20rem,calc(100vw-4rem))] rounded-md bg-(--ui-bg) px-2.5 py-2 text-xs shadow-md ring-1 ring-(--ui-border) transition-[left] duration-75 ease-out"
    :style="{
      left: `${x}px`,
      transform: flipped ? 'translateX(calc(-100% - 14px))' : 'translateX(14px)',
    }"
    role="status"
  >
    <p v-if="title" class="mb-1 font-semibold text-(--ui-text-highlighted)">{{ title }}</p>
    <div v-for="row in rows" :key="row.label" class="flex items-center gap-2 py-0.5">
      <span
        v-if="row.color"
        class="size-2 shrink-0 rounded-[2px]"
        :style="{ backgroundColor: row.color }"
      />
      <span class="whitespace-nowrap text-(--ui-text-muted)">{{ row.label }}</span>
      <span class="ml-auto whitespace-nowrap pl-3 font-medium tabular-nums text-(--ui-text-highlighted)">{{ row.value }}</span>
      <span
        v-if="row.note"
        class="whitespace-nowrap text-[11px] tabular-nums"
        :class="{
          'text-(--ui-success)': row.noteTone === 'success',
          'text-(--ui-error)': row.noteTone === 'error',
          'text-(--ui-text-muted)': !row.noteTone || row.noteTone === 'muted',
        }"
      >{{ row.note }}</span>
    </div>
  </div>
</template>
