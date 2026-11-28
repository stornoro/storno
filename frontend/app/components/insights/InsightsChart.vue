<template>
  <div :class="height">
    <Bar v-if="type === 'bar'" :key="colorMode.value" :data="(chartData as any)" :options="(chartOptions as any)" />
    <Line v-else :key="colorMode.value" :data="(chartData as any)" :options="(chartOptions as any)" />
  </div>
</template>

<script setup lang="ts">
import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  PointElement,
  LineElement,
  BarElement,
  BarController,
  LineController,
  Tooltip,
  Legend,
} from 'chart.js'
import { Bar, Line } from 'vue-chartjs'

ChartJS.register(CategoryScale, LinearScale, PointElement, LineElement, BarElement, BarController, LineController, Tooltip, Legend)

interface Reference {
  value: number
  label: string
  tone?: 'primary' | 'muted' | 'warning'
}

const props = withDefaults(defineProps<{
  labels: string[]
  values: number[]
  type?: 'bar' | 'line'
  /** Index drawn in the primary color; the rest stay neutral. */
  highlight?: number | null
  /** Flat dashed lines across the chart, listed in the legend. */
  references?: Reference[]
  /** Thin bars that read as stems, for values that sit around a zero line. */
  thin?: boolean
  format?: (value: number) => string
  height?: string
}>(), {
  type: 'bar',
  highlight: null,
  references: () => [],
  thin: false,
  height: 'h-48',
})

const { colorMode, chartColors, textColor, mutedColor, gridColor, bgColor, borderColor } = useChartColors()
const { compact, number } = useInsightsFormat()

const fmt = (v: number) => props.format ? props.format(v) : number(v)

const toneColor = (tone: Reference['tone']) =>
  tone === 'warning' ? chartColors.warning : tone === 'muted' ? mutedColor.value : chartColors.primary

const chartData = computed(() => {
  const neutral = colorMode.value === 'dark' ? '#4B5563' : '#CBD5E1'
  const colors = props.values.map((_, i) => i === props.highlight ? chartColors.primary : neutral)

  const main = props.type === 'bar'
    ? {
        type: 'bar' as const,
        label: '',
        data: props.values,
        backgroundColor: colors,
        borderRadius: props.thin ? 2 : 4,
        ...(props.thin ? { maxBarThickness: 4 } : { maxBarThickness: 36 }),
      }
    : {
        type: 'line' as const,
        label: '',
        data: props.values,
        borderColor: chartColors.primary,
        backgroundColor: chartColors.primary,
        tension: 0.25,
        borderWidth: 2,
        pointRadius: props.values.map((_, i) => i === props.highlight ? 6 : 3),
        pointBackgroundColor: colors.map((c, i) => i === props.highlight ? c : chartColors.primary),
      }

  return {
    labels: props.labels,
    datasets: [
      main,
      ...props.references.map(ref => ({
        type: 'line' as const,
        label: ref.label,
        data: props.labels.map(() => ref.value),
        borderColor: toneColor(ref.tone),
        borderDash: [4, 4],
        borderWidth: 1.5,
        pointRadius: 0,
        pointHoverRadius: 0,
        fill: false,
      })),
    ],
  }
})

const chartOptions = computed(() => ({
  responsive: true,
  maintainAspectRatio: false,
  // Drawn at once. On a long page the entry animation ran for seconds with the bars bunched at the left.
  animation: false,
  interaction: { intersect: false, mode: 'index' as const },
  plugins: {
    legend: {
      display: props.references.length > 0,
      labels: {
        color: textColor.value,
        usePointStyle: true,
        pointStyle: 'line' as const,
        font: { size: 11 },
        // The data series has no label of its own; only the reference lines are named.
        filter: (item: { text: string }) => item.text !== '',
      },
    },
    tooltip: {
      backgroundColor: bgColor.value,
      titleColor: textColor.value,
      bodyColor: textColor.value,
      borderColor: borderColor.value,
      borderWidth: 1,
      callbacks: {
        label: (ctx: { dataset: { label?: string }, parsed: { y: number | null } }) => {
          const value = fmt(ctx.parsed.y ?? 0)
          return ctx.dataset.label ? `${ctx.dataset.label}: ${value}` : value
        },
      },
    },
  },
  scales: {
    x: {
      ticks: { color: mutedColor.value, font: { size: 11 }, maxRotation: 0, autoSkip: true },
      grid: { display: false },
    },
    y: {
      ticks: { color: mutedColor.value, font: { size: 11 }, maxTicksLimit: 5, callback: (v: string | number) => compact(Number(v)) },
      // The zero line is the one that carries meaning (the due date), so it is drawn stronger.
      grid: { color: (ctx: { tick: { value: number } }) => ctx.tick.value === 0 ? mutedColor.value : gridColor.value },
    },
  },
}))
</script>
