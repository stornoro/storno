<script setup lang="ts">
import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  PointElement,
  LineElement,
  Filler,
  type Chart,
  type ChartEvent,
  type Plugin,
  type ScriptableContext,
  type ScriptableLineSegmentContext,
} from 'chart.js'
import { Line } from 'vue-chartjs'
import type { ChartTone } from '~/composables/useChartColors'
import type { ChartTooltipRow } from './Tooltip.vue'

ChartJS.register(CategoryScale, LinearScale, PointElement, LineElement, Filler)

export interface TrendSeries {
  label: string
  values: number[]
  tone: ChartTone
  /** Soft gradient under the line. One series per chart reads best. */
  fill?: boolean
  dashed?: boolean
  /** Show the change against the bucket before in the tooltip. */
  change?: boolean
}

const props = withDefaults(defineProps<{
  labels: string[]
  /** Longer labels for the tooltip title. Falls back to labels. */
  titles?: string[]
  series: TrendSeries[]
  format: (value: number) => string
  compact?: (value: number) => string
  /** Buckets before this index belong to the comparison period and are drawn grey. */
  splitAt?: number
  /** The last bucket is still running, so the line into it is dashed. */
  lastPartial?: boolean
  ariaLabel?: string
}>(), {
  splitAt: 0,
  lastPartial: false,
})

const { rgba, paletteKey } = useChartColors()
const intlLocale = useIntlLocale()

const box = ref<HTMLElement | null>(null)
const chartRef = ref<{ chart?: Chart<'line'> } | null>(null)
const hover = ref<{ index: number, x: number, width: number } | null>(null)

function setHover(index: number | null, x = 0) {
  if (index === (hover.value?.index ?? null)) return
  hover.value = index === null
    ? null
    : { index, x, width: box.value?.clientWidth ?? 0 }
  chartRef.value?.chart?.update('none')
}

const chartData = computed(() => ({
  labels: props.labels,
  datasets: props.series.map(s => ({
    label: s.label,
    data: s.values,
    borderColor: rgba(s.tone),
    borderWidth: 2,
    borderDash: s.dashed ? [5, 4] : undefined,
    borderJoinStyle: 'round' as const,
    borderCapStyle: 'round' as const,
    cubicInterpolationMode: 'monotone' as const,
    pointRadius: 0,
    pointHoverRadius: 0,
    fill: s.fill ? 'origin' : false,
    backgroundColor: (ctx: ScriptableContext<'line'>) => {
      const area = ctx.chart.chartArea
      if (!area) return 'transparent'
      const gradient = ctx.chart.ctx.createLinearGradient(0, area.top, 0, area.bottom)
      gradient.addColorStop(0, rgba(s.tone, 0.18))
      gradient.addColorStop(0.75, rgba(s.tone, 0))
      return gradient
    },
    // The line keeps its colour up to the pointer and turns grey after it, so
    // the eye reads "so far". The comparison period is always grey.
    segment: {
      borderColor: (ctx: ScriptableLineSegmentContext) => {
        if (ctx.p1DataIndex < props.splitAt) return rgba('neutral', 0.7)
        if (hover.value && ctx.p1DataIndex > hover.value.index) return rgba('neutral', 0.55)
        return undefined
      },
      borderDash: (ctx: ScriptableLineSegmentContext) =>
        props.lastPartial && ctx.p1DataIndex === props.labels.length - 1 ? [4, 4] : undefined,
    },
  })),
}))

const overlay: Plugin<'line'> = {
  id: 'trendOverlay',
  afterDatasetsDraw(chart) {
    const { ctx, chartArea: area, scales } = chart
    const x = scales.x
    if (!area || !x) return
    ctx.save()

    if (props.splitAt > 0 && props.splitAt < props.labels.length) {
      const at = (x.getPixelForValue(props.splitAt - 1) + x.getPixelForValue(props.splitAt)) / 2
      ctx.strokeStyle = rgba('border', 0.9)
      ctx.lineWidth = 1
      ctx.setLineDash([2, 4])
      ctx.beginPath()
      ctx.moveTo(at, area.top)
      ctx.lineTo(at, area.bottom)
      ctx.stroke()
    }

    if (hover.value) {
      const index = hover.value.index
      const px = x.getPixelForValue(index)
      ctx.strokeStyle = rgba('muted', 0.6)
      ctx.lineWidth = 1
      ctx.setLineDash([4, 4])
      ctx.beginPath()
      ctx.moveTo(px, area.top)
      ctx.lineTo(px, area.bottom)
      ctx.stroke()
      ctx.setLineDash([])

      props.series.forEach((s, i) => {
        const point = chart.getDatasetMeta(i).data[index]
        if (!point) return
        const tone = index < props.splitAt ? 'neutral' : s.tone
        ctx.fillStyle = rgba(tone, 0.14)
        ctx.beginPath()
        ctx.arc(point.x, point.y, 10, 0, Math.PI * 2)
        ctx.fill()
        ctx.fillStyle = rgba(tone)
        ctx.strokeStyle = rgba('bg')
        ctx.lineWidth = 2
        ctx.beginPath()
        ctx.arc(point.x, point.y, 4.5, 0, Math.PI * 2)
        ctx.fill()
        ctx.stroke()
      })
    }
    ctx.restore()
  },
}

const options = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  animation: false as const,
  layout: { padding: { top: 12, right: 6 } },
  interaction: { mode: 'index' as const, intersect: false },
  onHover: (event: ChartEvent, _active: unknown, chart: Chart) => {
    if (!event.native) return
    const hit = chart.getElementsAtEventForMode(event.native, 'index', { intersect: false }, false)[0]
    if (!hit) return setHover(null)
    setHover(hit.index, hit.element.x)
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
        autoSkipPadding: 24,
        maxTicksLimit: 8,
      },
    },
    y: {
      beginAtZero: true,
      border: { display: false, dash: [3, 4] },
      grid: { color: rgba('border', 0.6), drawTicks: false },
      ticks: {
        color: rgba('muted'),
        font: { size: 11 },
        padding: 8,
        maxTicksLimit: 4,
        callback: (value: string | number) =>
          (props.compact ?? defaultCompact)(Number(value)),
      },
    },
  },
}))

function defaultCompact(value: number) {
  return new Intl.NumberFormat(intlLocale, { notation: 'compact', maximumFractionDigits: 1 }).format(value)
}

const tooltipRows = computed<ChartTooltipRow[]>(() => {
  const at = hover.value?.index
  if (at === undefined) return []
  return props.series.map((s) => {
    const value = s.values[at] ?? 0
    const row: ChartTooltipRow = {
      label: s.label,
      value: props.format(value),
      color: rgba(at < props.splitAt ? 'neutral' : s.tone),
    }
    const before = at > 0 ? s.values[at - 1] : undefined
    if (s.change && before !== undefined && before > 0) {
      const pct = ((value - before) / before) * 100
      row.note = `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1, signDisplay: 'exceptZero' }).format(pct)}%`
      row.noteTone = pct > 0 ? 'success' : pct < 0 ? 'error' : 'muted'
    }
    return row
  })
})

const tooltipTitle = computed(() => {
  const at = hover.value?.index
  if (at === undefined) return undefined
  return props.titles?.[at] ?? props.labels[at]
})
</script>

<template>
  <div ref="box" class="relative h-full w-full" @mouseleave="setHover(null)">
    <Line
      ref="chartRef"
      :key="paletteKey"
      :data="chartData"
      :options="options"
      :plugins="[overlay]"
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
