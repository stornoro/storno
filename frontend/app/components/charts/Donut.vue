<script setup lang="ts">
import { Chart as ChartJS, ArcElement, type Chart, type ChartEvent, type ActiveElement } from 'chart.js'
import { Doughnut } from 'vue-chartjs'
import type { ChartTone } from '~/composables/useChartColors'

ChartJS.register(ArcElement)

export interface DonutSegment {
  key: string
  label: string
  value: number
  tone: ChartTone
  /** Strength of the tone, to tell apart segments that share one. */
  alpha?: number
}

const props = defineProps<{
  segments: DonutSegment[]
  totalLabel: string
  format: (value: number) => string
  ariaLabel?: string
}>()

const { rgba, paletteKey } = useChartColors()
const intlLocale = useIntlLocale()

const chartRef = ref<{ chart?: Chart<'doughnut'> } | null>(null)
const active = ref<number | null>(null)

const sorted = computed(() => [...props.segments].filter(s => s.value > 0).sort((a, b) => b.value - a.value))
const total = computed(() => sorted.value.reduce((sum, s) => sum + s.value, 0))

function share(value: number) {
  if (total.value <= 0) return '0%'
  return `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1 }).format((value / total.value) * 100)}%`
}

function colour(segment: DonutSegment, index: number) {
  if (active.value !== null && active.value !== index) return rgba('border', 0.55)
  return rgba(segment.tone, segment.alpha ?? 1)
}

function setActive(index: number | null) {
  if (active.value === index) return
  active.value = index
}

// A sliver under about 3% of the ring would vanish between the rounded ends,
// so it is drawn at a minimum size. The list and the centre keep the real value.
const drawn = computed(() => {
  const floor = total.value * 0.03
  return sorted.value.map(s => Math.max(s.value, floor))
})

const chartData = computed(() => ({
  labels: sorted.value.map(s => s.label),
  datasets: [{
    data: drawn.value,
    backgroundColor: sorted.value.map((s, i) => colour(s, i)),
    borderWidth: 0,
    borderRadius: 20,
    spacing: sorted.value.length > 1 ? 4 : 0,
    hoverOffset: 0,
  }],
}))

const options = computed(() => ({
  responsive: true,
  maintainAspectRatio: true,
  aspectRatio: 1,
  animation: false as const,
  cutout: '84%',
  onHover: (_event: ChartEvent, elements: ActiveElement[]) => {
    setActive(elements[0]?.index ?? null)
  },
  plugins: {
    legend: { display: false },
    tooltip: { enabled: false },
  },
}))

const centre = computed(() => {
  const segment = active.value !== null ? sorted.value[active.value] : undefined
  if (!segment) return { label: props.totalLabel, value: props.format(total.value), note: '' }
  return { label: segment.label, value: props.format(segment.value), note: share(segment.value) }
})
</script>

<template>
  <div class="flex flex-col items-center gap-5 sm:flex-row sm:items-center">
    <div class="relative size-44 shrink-0" @mouseleave="setActive(null)">
      <Doughnut
        ref="chartRef"
        :key="paletteKey"
        :data="chartData"
        :options="options"
        role="img"
        :aria-label="ariaLabel"
      />
      <div class="pointer-events-none absolute inset-0 flex flex-col items-center justify-center px-6 text-center">
        <span class="max-w-full truncate text-xs text-(--ui-text-muted)">{{ centre.label }}</span>
        <span class="text-2xl font-semibold tabular-nums text-(--ui-text-highlighted)">{{ centre.value }}</span>
        <span class="h-4 text-xs tabular-nums text-(--ui-text-muted)">{{ centre.note }}</span>
      </div>
    </div>

    <ul class="w-full min-w-0 flex-1 space-y-0.5" @mouseleave="setActive(null)">
      <li
        v-for="(segment, index) in sorted"
        :key="segment.key"
        class="flex items-center gap-2 rounded-md px-2 py-1 text-sm transition-colors"
        :class="active === index ? 'bg-(--ui-bg-elevated)' : ''"
        @mouseenter="setActive(index)"
      >
        <span
          class="size-2 shrink-0 rounded-full"
          :style="{ backgroundColor: rgba(segment.tone, segment.alpha ?? 1) }"
        />
        <span class="truncate text-(--ui-text)">{{ segment.label }}</span>
        <span class="ml-auto pl-2 font-medium tabular-nums text-(--ui-text-highlighted)">{{ format(segment.value) }}</span>
        <span class="w-11 text-right text-xs tabular-nums text-(--ui-text-muted)">{{ share(segment.value) }}</span>
      </li>
    </ul>
  </div>
</template>
