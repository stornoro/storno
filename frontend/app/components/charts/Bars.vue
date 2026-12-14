<script setup lang="ts">
import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  BarElement,
  type Chart,
  type ChartEvent,
  type Plugin,
} from 'chart.js'
import { Bar } from 'vue-chartjs'
import type { ChartTone } from '~/composables/useChartColors'
import type { ChartTooltipRow } from './Tooltip.vue'

ChartJS.register(CategoryScale, LinearScale, BarElement)

export interface BarSeries {
  label: string
  values: number[]
  tone: ChartTone
}

const props = withDefaults(defineProps<{
  labels: string[]
  titles?: string[]
  series: BarSeries[]
  format: (value: number) => string
  /** Buckets before this index belong to the comparison period and are drawn fainter. */
  splitAt?: number
  /** The last bucket is still running, so it is drawn at half strength. */
  lastPartial?: boolean
  ariaLabel?: string
  /** Value axis with faint horizontal gridlines on the left. */
  axis?: boolean
  /** Short form of a value for the axis labels, for example "5 mii". */
  compact?: (value: number) => string
}>(), {
  splitAt: 0,
  lastPartial: false,
  axis: true,
  compact: undefined,
})

const { rgba, paletteKey } = useChartColors()
const intlLocale = useIntlLocale()

function defaultCompact(value: number) {
  return new Intl.NumberFormat(intlLocale, { notation: 'compact', maximumFractionDigits: 1 }).format(value)
}

const box = ref<HTMLElement | null>(null)
const chartRef = ref<{ chart?: Chart<'bar'> } | null>(null)
const hover = ref<{ index: number, x: number, width: number } | null>(null)

function setHover(index: number | null, x = 0) {
  if (index === (hover.value?.index ?? null)) return
  hover.value = index === null
    ? null
    : { index, x, width: box.value?.clientWidth ?? 0 }
  chartRef.value?.chart?.draw()
}

function strength(index: number) {
  if (index < props.splitAt) return 0.35
  if (props.lastPartial && index === props.labels.length - 1) return 0.5
  return 1
}

const chartData = computed(() => ({
  labels: props.labels,
  datasets: props.series.map(s => ({
    label: s.label,
    data: s.values,
    backgroundColor: s.values.map((_, i) => rgba(s.tone, strength(i))),
    // Rounded tops only; the base stays square on the axis.
    borderRadius: 3,
    borderSkipped: 'start' as const,
    minBarLength: 2,
    categoryPercentage: 0.72,
    barPercentage: 0.86,
    maxBarThickness: 22,
  })),
}))

// A soft band behind the hovered group, in place of chart.js bar highlighting.
const band: Plugin<'bar'> = {
  id: 'barsBand',
  beforeDatasetsDraw(chart) {
    if (!hover.value) return
    const { ctx, chartArea: area, scales } = chart
    const x = scales.x
    if (!area || !x) return
    const step = props.labels.length > 1
      ? Math.abs(x.getPixelForValue(1) - x.getPixelForValue(0))
      : area.width
    const centre = x.getPixelForValue(hover.value.index)
    ctx.save()
    ctx.fillStyle = rgba('muted', 0.08)
    ctx.beginPath()
    ctx.roundRect(centre - step / 2 + 2, area.top, step - 4, area.height, 4)
    ctx.fill()
    ctx.restore()
  },
}

const options = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: false as const,
  layout: { padding: { top: 12 } },
  interaction: { mode: 'index' as const, intersect: false },
  onHover: (event: ChartEvent, _active: unknown, chart: Chart) => {
    if (!event.native) return
    const hit = chart.getElementsAtEventForMode(event.native, 'index', { intersect: false }, false)[0]
    if (!hit) return setHover(null)
    setHover(hit.index, chart.scales.x?.getPixelForValue(hit.index) ?? hit.element.x)
  },
  plugins: {
    legend: { display: false },
    tooltip: { enabled: false },
  },
  scales: {
    x: {
      grid: { display: false },
      border: { display: false },
      ticks: {
        color: rgba('muted'),
        font: { size: 11 },
        maxRotation: 0,
        autoSkip: true,
        autoSkipPadding: 16,
      },
    },
    y: props.axis
      ? {
          beginAtZero: true,
          grace: '8%',
          border: { display: false },
          grid: { color: rgba('border', 0.55), drawTicks: false },
          ticks: {
            color: rgba('muted'),
            font: { size: 11 },
            padding: 8,
            maxTicksLimit: 5,
            callback: (value: string | number) => (props.compact ?? defaultCompact)(Number(value)),
          },
        }
      : { display: false, beginAtZero: true, grace: '8%' },
  },
}))

const tooltipRows = computed<ChartTooltipRow[]>(() => {
  const at = hover.value?.index
  if (at === undefined) return []
  return props.series.map(s => ({
    label: s.label,
    value: props.format(s.values[at] ?? 0),
    color: rgba(s.tone),
  }))
})

const tooltipTitle = computed(() => {
  const at = hover.value?.index
  if (at === undefined) return undefined
  return props.titles?.[at] ?? props.labels[at]
})
</script>

<template>
  <div ref="box" class="relative h-full w-full" @mouseleave="setHover(null)">
    <Bar
      ref="chartRef"
      :key="paletteKey"
      :data="chartData"
      :options="options"
      :plugins="[band]"
      role="img"
      :aria-label="ariaLabel"
    />
    <ChartsTooltip
      v-if="hover"
      :x="hover.x"
      :box-width="hover.width"
      :title="tooltipTitle"
      :rows="tooltipRows"
    />
  </div>
</template>
