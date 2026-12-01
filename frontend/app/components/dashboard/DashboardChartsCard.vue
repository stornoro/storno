<template>
  <UCard :ui="{ root: 'overflow-visible', body: '!pt-0 !pb-3' }">
    <template #header>
      <div class="flex flex-wrap items-start justify-between gap-3">
        <div class="min-w-0">
          <p class="text-xs text-muted uppercase mb-1.5">{{ $t('dashboard.charts.evolution') }}</p>
          <p class="text-3xl text-highlighted font-semibold tabular-nums">
            {{ formattedTotal }}
            <span class="text-sm text-(--ui-text-muted) font-normal">{{ currencyCode }}</span>
          </p>
          <div v-if="delta" class="mt-1">
            <DashboardStatDelta :delta="delta" />
          </div>
        </div>
        <UTabs v-model="activeTab" :items="tabItems" :content="false" size="xs" />
      </div>
    </template>

    <USkeleton v-if="loading && !hasData" class="w-full h-80" />
    <UEmpty v-else-if="!hasData" icon="i-lucide-bar-chart-3" :title="$t('dashboard.noChartData')" class="h-80" />
    <ClientOnly v-else>
      <template #fallback>
        <USkeleton class="w-full h-80" />
      </template>
      <div class="flex flex-wrap items-center gap-x-4 gap-y-1 pb-2 text-xs text-(--ui-text-muted)">
        <span class="inline-flex items-center gap-1.5">
          <span class="size-2 rounded-full bg-(--ui-primary)" />{{ $t('common.outgoing') }}
        </span>
        <span class="inline-flex items-center gap-1.5">
          <span class="size-2 rounded-full bg-(--ui-text-dimmed)" />{{ $t('common.incoming') }}
        </span>
        <span v-if="splitAt > 0" class="inline-flex items-center gap-1.5">
          <span class="h-0.5 w-3 rounded-full bg-(--ui-text-dimmed) opacity-70" />
          {{ $t('dashboard.charts.previousPeriod') }}
        </span>
      </div>
      <div class="h-72">
        <ChartsTrend
          v-if="activeTab === 'trends'"
          :labels="labels"
          :titles="titles"
          :series="trendSeries"
          :format="formatAmount"
          :split-at="splitAt"
          :last-partial="lastPartial"
          :aria-label="$t('dashboard.charts.evolution')"
        />
        <ChartsBars
          v-else
          :labels="labels"
          :titles="titles"
          :series="barSeries"
          :format="formatAmount"
          :split-at="splitAt"
          :last-partial="lastPartial"
          :aria-label="$t('dashboard.charts.incomingVsOutgoing')"
        />
      </div>
    </ClientOnly>
  </UCard>
</template>

<script setup lang="ts">
import type { MonthlyTotal, DeltaResult } from '~/stores/dashboard'
import type { TrendSeries } from '~/components/charts/Trend.vue'
import type { BarSeries } from '~/components/charts/Bars.vue'

const props = defineProps<{
  data: MonthlyTotal[]
  currency?: string
  delta?: DeltaResult
  amount?: string | number
  /** Start of the selected period. Buckets before it are the comparison period. */
  dateFrom?: string
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()

const activeTab = ref('trends')

const tabItems = computed(() => [
  { label: $t('dashboard.charts.evolution'), value: 'trends' },
  { label: $t('dashboard.charts.incomingVsOutgoing'), value: 'comparison' },
])

const hasData = computed(() => props.data.length > 0)
const currencyCode = computed(() => props.currency ?? 'RON')

// Outgoing total for the selected period. It matches the delta chip, which
// compares the selected period against the previous one.
const headlineAmount = computed(() => {
  if (props.amount !== undefined) return Number(props.amount)
  const last = props.data[props.data.length - 1]
  return Number(last?.outgoing ?? 0)
})

const wholeNumber = new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 0 })
const formattedTotal = computed(() => wholeNumber.format(headlineAmount.value))
const formatAmount = (value: number) => `${wholeNumber.format(value)} ${currencyCode.value}`

// Buckets come as YYYY-MM (monthly) or YYYY-MM-DD (daily, for short periods).
function bucketDate(bucket: string): { date: Date, daily: boolean } {
  const [year, month, day] = bucket.split('-').map(Number)
  return { date: new Date(year ?? 1970, (month ?? 1) - 1, day ?? 1), daily: day !== undefined }
}

function formatBucket(bucket: string, long = false): string {
  const { date, daily } = bucketDate(bucket)
  if (daily) {
    return new Intl.DateTimeFormat(intlLocale, long
      ? { weekday: 'short', day: 'numeric', month: 'long', year: 'numeric' }
      : { day: 'numeric', month: 'short' }).format(date)
  }
  return new Intl.DateTimeFormat(intlLocale, long
    ? { month: 'long', year: 'numeric' }
    : { month: 'short', year: '2-digit' }).format(date)
}

const labels = computed(() => props.data.map(d => formatBucket(d.month)))
const titles = computed(() => props.data.map(d => formatBucket(d.month, true)))

// The API sends the previous period and the selected one in a single series.
const splitAt = computed(() => {
  if (!props.dateFrom) return 0
  const index = props.data.findIndex(d => d.month >= props.dateFrom!.slice(0, d.month.length))
  return index > 0 ? index : 0
})

const lastPartial = computed(() => {
  const last = props.data[props.data.length - 1]?.month
  if (!last) return false
  const now = new Date()
  const today = `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
  return last === today.slice(0, last.length)
})

const outgoing = computed(() => props.data.map(d => Number(d.outgoing) || 0))
const incoming = computed(() => props.data.map(d => Number(d.incoming) || 0))

const trendSeries = computed<TrendSeries[]>(() => [
  { label: $t('common.incoming'), values: incoming.value, tone: 'neutral' },
  { label: $t('common.outgoing'), values: outgoing.value, tone: 'primary', fill: true, change: true },
])

const barSeries = computed<BarSeries[]>(() => [
  { label: $t('common.outgoing'), values: outgoing.value, tone: 'primary' },
  { label: $t('common.incoming'), values: incoming.value, tone: 'neutral' },
])
</script>
