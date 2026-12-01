<script setup lang="ts">
export interface AllocationSegment {
  key: string
  label: string
  /** Any positive number. Widths are shares of the sum. */
  value: number
  /** CSS colour. Falls back to a step of the primary colour by position. */
  color?: string
}

const props = withDefaults(defineProps<{
  segments: AllocationSegment[]
  legend?: boolean
}>(), { legend: false })

const intlLocale = useIntlLocale()
const total = computed(() => props.segments.reduce((sum, s) => sum + Math.max(0, s.value), 0))

const parts = computed(() => props.segments
  .filter(s => s.value > 0)
  .map((s, i) => ({
    ...s,
    color: s.color ?? allocationColor(i),
    share: total.value > 0 ? (s.value / total.value) * 100 : 0,
  })))

const percent = (share: number) =>
  `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: share < 10 ? 1 : 0 }).format(share)}%`
</script>

<script lang="ts">
const STEPS = [100, 72, 50, 34, 22]

/** Steps of the primary colour, strongest first. Past the last step it stays at the faintest. */
export function allocationColor(index: number): string {
  const step = STEPS[Math.min(index, STEPS.length - 1)]
  return `color-mix(in oklab, var(--ui-primary) ${step}%, var(--ui-bg))`
}

export const ALLOCATION_REST = 'var(--ui-border-accented)'
</script>

<template>
  <div v-if="parts.length">
    <div class="flex h-1.5 w-full gap-0.5" role="img" :aria-label="parts.map(p => `${p.label} ${percent(p.share)}`).join(', ')">
      <span
        v-for="part in parts"
        :key="part.key"
        class="h-full min-w-1 rounded-full"
        :style="{ width: `${part.share}%`, backgroundColor: part.color }"
        :title="`${part.label} · ${percent(part.share)}`"
      />
    </div>
    <ul v-if="legend" class="mt-2 flex flex-wrap gap-x-4 gap-y-1 text-xs text-(--ui-text-muted)">
      <li v-for="part in parts" :key="part.key" class="inline-flex min-w-0 items-center gap-1.5">
        <span class="size-2 shrink-0 rounded-full" :style="{ backgroundColor: part.color }" />
        <span class="truncate">{{ part.label }}</span>
        <span class="tabular-nums text-(--ui-text-dimmed)">{{ percent(part.share) }}</span>
      </li>
    </ul>
  </div>
</template>
