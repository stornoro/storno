<script setup lang="ts">
import {
  Chart as ChartJS,
  CategoryScale,
  LinearScale,
  BarElement,
  Tooltip,
  Legend,
} from 'chart.js'
import { Bar } from 'vue-chartjs'
import type { ApiUsageSeriesPoint } from '~/composables/useAdminApiUsage'

ChartJS.register(CategoryScale, LinearScale, BarElement, Tooltip, Legend)

const props = defineProps<{
  series: ApiUsageSeriesPoint[]
  // Taller by default; the slideover passes a smaller height.
  heightClass?: string
}>()

const { t: $t } = useI18n()
const L = useAdminApiUsageLabels()
const { colorMode, chartColors, defaultChartOptions } = useChartColors()

// The backend sends hourly buckets up to 72 h and daily buckets above, so two points less than
// 23 h apart mean hourly.
const daily = computed(() => {
  const [a, b] = props.series
  if (!a || !b) return false
  return new Date(b.bucket).getTime() - new Date(a.bucket).getTime() >= 23 * 3600 * 1000
})

const chartData = computed(() => ({
  labels: props.series.map(p => L.bucketLabel(p.bucket, daily.value)),
  datasets: [
    {
      label: $t('admin.apiUsage.chart.hits'),
      data: props.series.map(p => p.hits),
      backgroundColor: `color-mix(in srgb, ${chartColors.primary} 70%, transparent)`,
      borderColor: chartColors.primary,
      borderWidth: 1,
      borderRadius: 3,
    },
    {
      label: $t('admin.apiUsage.chart.errors'),
      data: props.series.map(p => p.errors),
      backgroundColor: `color-mix(in srgb, ${chartColors.error} 75%, transparent)`,
      borderColor: chartColors.error,
      borderWidth: 1,
      borderRadius: 3,
    },
  ],
}))

const chartOptions = computed(() => ({
  ...defaultChartOptions.value,
  scales: {
    ...defaultChartOptions.value.scales,
    x: {
      ...defaultChartOptions.value.scales.x,
      ticks: { ...defaultChartOptions.value.scales.x.ticks, maxTicksLimit: 12, maxRotation: 0 },
    },
    y: { ...defaultChartOptions.value.scales.y, beginAtZero: true },
  },
}))

const hasData = computed(() => props.series.some(p => p.hits > 0 || p.errors > 0))
</script>

<template>
  <ClientOnly>
    <template #fallback>
      <USkeleton class="w-full" :class="heightClass ?? 'h-72'" />
    </template>
    <div :class="heightClass ?? 'h-72'">
      <Bar
        v-if="hasData"
        :key="colorMode.value"
        :data="chartData"
        :options="chartOptions"
      />
      <div v-else class="flex items-center justify-center h-full text-sm text-muted">
        {{ $t('common.noData') }}
      </div>
    </div>
  </ClientOnly>
</template>
