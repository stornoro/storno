<template>
  <UCard class="h-full" :ui="{ root: 'h-full overflow-visible', body: 'h-full p-4 sm:p-4 md:p-[18px] md:pb-3.5 flex flex-col' }">
    <div class="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-2">
      <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.monthlyCharts') }}</h2>
      <UTabs
        v-if="hasData"
        v-model="activeTab"
        :items="tabItems"
        :content="false"
        size="xs"
        color="neutral"
        :ui="{ trigger: 'max-md:min-h-11' }"
      />
    </div>

    <template v-if="loading && !hasData">
      <USkeleton class="h-4 w-48 rounded" />
      <USkeleton class="mt-4 h-52 w-full rounded" />
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </template>

    <div v-else-if="dashboardStore.error && !hasData" class="flex flex-col items-start gap-3">
      <p class="text-sm text-error">{{ $t('dashboard.cards.loadError') }}</p>
      <UButton
        v-if="dateFrom && dateTo"
        color="neutral"
        variant="outline"
        size="sm"
        trailing-icon="i-lucide-refresh-cw"
        class="max-md:min-h-11"
        @click="dashboardStore.fetchStats({ dateFrom: dateFrom!, dateTo: dateTo! })"
      >
        {{ $t('dashboard.cards.retry') }}
      </UButton>
    </div>

    <div v-else-if="!hasData" class="flex flex-col items-start gap-3 text-sm text-muted">
      <p>{{ $t('dashboard.cards.chartEmpty') }}</p>
      <UButton
        v-if="canCreateInvoice"
        to="/invoices?create=true"
        color="neutral"
        variant="outline"
        size="sm"
        trailing-icon="i-lucide-arrow-right"
        class="max-md:min-h-11"
      >
        {{ $t('dashboard.cards.issueFirst') }}
      </UButton>
    </div>

    <template v-else>
      <div class="mb-3 flex flex-wrap items-center justify-between gap-x-3 gap-y-1.5 text-xs text-muted">
        <span class="tabular-nums">{{ rangeLabel }}</span>
        <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[11px]">
          <span class="inline-flex items-center gap-1.5">
            <span class="size-[7px] rounded-[2px] bg-(--ui-primary)" />{{ $t('dashboard.cards.titles.sales') }}
          </span>
          <span class="inline-flex items-center gap-1.5">
            <span class="size-[7px] rounded-[2px] bg-(--ui-text-dimmed)" />{{ $t('dashboard.cards.titles.expenses') }}
          </span>
        </div>
      </div>

      <ClientOnly>
        <template #fallback>
          <USkeleton class="h-52 w-full rounded" />
        </template>
        <div class="h-52">
          <ChartsBars
            v-if="activeTab === 'comparison'"
            :labels="labels"
            :titles="titles"
            :series="barSeries"
            :format="formatAmount"
            :split-at="splitAt"
            :last-partial="lastPartial"
            :compact="compact"
            :aria-label="$t('dashboard.cards.titles.monthlyCharts')"
          />
          <ChartsTrend
            v-else
            :labels="labels"
            :titles="titles"
            :series="trendSeries"
            :format="formatAmount"
            :split-at="splitAt"
            :last-partial="lastPartial"
            :compact="compact"
            :aria-label="$t('dashboard.charts.evolution')"
          />
        </div>
      </ClientOnly>

      <div
        v-if="previousNote || partialNote"
        class="mt-3 flex flex-wrap justify-between gap-x-3 gap-y-1 text-[11px] text-muted"
      >
        <span>{{ previousNote }}</span>
        <span>{{ partialNote }}</span>
      </div>
    </template>
  </UCard>
</template>

<script lang="ts">
import type { MonthlyTotal } from '~/stores/dashboard'

export type BucketUnit = 'month' | 'week'

export interface TotalsBucket {
  unit: BucketUnit
  /** First and last day that have data in the bucket. */
  start: Date
  end: Date
  outgoing: number
  incoming: number
  /** The bucket belongs to the comparison period before the selected one. */
  previous: boolean
  /** The bucket is still running: the series ends today inside it. */
  partial: boolean
}

/** Past this many weekly buckets the chart switches to months. */
const MAX_WEEKLY_BUCKETS = 16

function parseBucket(bucket: string): { date: Date, daily: boolean } {
  const [year, month, day] = bucket.split('-').map(Number)
  return { date: new Date(year ?? 1970, (month ?? 1) - 1, day ?? 1), daily: day !== undefined }
}

function isoDay(date: Date): string {
  return `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
}

function weekKey(date: Date): string {
  const monday = new Date(date)
  monday.setDate(date.getDate() - ((date.getDay() + 6) % 7))
  return isoDay(monday)
}

/** Index of the first bucket of the selected period; 0 when there is no comparison part. */
export function periodSplit(data: MonthlyTotal[], dateFrom?: string): number {
  if (!dateFrom) return 0
  const index = data.findIndex(d => d.month >= dateFrom.slice(0, d.month.length))
  return index > 0 ? index : 0
}

/**
 * Groups the dashboard series into buckets that draw well: months stay months,
 * days become Monday-based weeks, and weeks become months when there would be
 * too many. The comparison period and the selected one are grouped apart, so a
 * week that straddles the boundary splits into two buckets.
 */
export function bucketTotals(data: MonthlyTotal[], dateFrom?: string): TotalsBucket[] {
  if (!data.length) return []
  const points = data.map(d => ({ ...parseBucket(d.month), raw: d.month, outgoing: Number(d.outgoing) || 0, incoming: Number(d.incoming) || 0 }))
  const split = periodSplit(data, dateFrom)
  const today = isoDay(new Date())
  const lastRaw = points[points.length - 1]!.raw
  const endsToday = lastRaw === today.slice(0, lastRaw.length)

  function group(unit: BucketUnit, keyOf: (date: Date) => string): TotalsBucket[] {
    const out: TotalsBucket[] = []
    let lastKey = ''
    for (const [i, p] of points.entries()) {
      const previous = i < split
      const key = `${previous ? 'p' : 'c'}:${keyOf(p.date)}`
      let bucket = out[out.length - 1]
      if (!bucket || key !== lastKey) {
        bucket = { unit, start: p.date, end: p.date, outgoing: 0, incoming: 0, previous, partial: false }
        out.push(bucket)
        lastKey = key
      }
      bucket.end = p.date
      bucket.outgoing += p.outgoing
      bucket.incoming += p.incoming
    }
    const last = out[out.length - 1]
    if (last && endsToday) last.partial = true
    return out
  }

  const monthKey = (date: Date) => `${date.getFullYear()}-${date.getMonth()}`
  if (!points[0]!.daily) return group('month', monthKey)
  const weeks = group('week', weekKey)
  return weeks.length > MAX_WEEKLY_BUCKETS ? group('month', monthKey) : weeks
}
</script>

<script setup lang="ts">
import type { DeltaResult } from '~/stores/dashboard'
import type { TrendSeries } from '~/components/charts/Trend.vue'
import type { BarSeries } from '~/components/charts/Bars.vue'

const props = defineProps<{
  data: MonthlyTotal[]
  currency?: string
  /** Accepted for compatibility; the sales card shows the change. */
  delta?: DeltaResult
  amount?: string | number
  /** Start of the selected period. Buckets before it are the comparison period. */
  dateFrom?: string
  /** End of the selected period, used to reload on a failed request. */
  dateTo?: string
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const { formatNumber } = useMoney()
const dashboardStore = useDashboardStore()

const activeTab = ref('comparison')

const tabItems = computed(() => [
  { label: $t('dashboard.cards.chartBars'), value: 'comparison' },
  { label: $t('dashboard.charts.evolution'), value: 'trends' },
])


const currencyCode = computed(() => props.currency ?? 'RON')

const formatAmount = (value: number) => `${formatNumber(value)} ${currencyCode.value}`

// Axis labels: "40 mii", "1,2 mil." in Romanian, "40K", "1.2M" in English.
const oneDecimal = new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1 })
function compact(value: number): string {
  const abs = Math.abs(value)
  if (abs >= 1e9) return $t('dashboard.cards.compactBillions', { n: oneDecimal.format(value / 1e9) })
  if (abs >= 1e6) return $t('dashboard.cards.compactMillions', { n: oneDecimal.format(value / 1e6) })
  if (abs >= 1e3) {
    const thousands = value / 1e3
    return $t('dashboard.cards.compactThousands', { n: oneDecimal.format(thousands) }, Math.abs(thousands) === 1 ? 1 : 2)
  }
  return oneDecimal.format(value)
}

const buckets = computed(() => bucketTotals(props.data, props.dateFrom))

// A series of zeros draws empty axes, so it counts as no data.
const hasData = computed(() => buckets.value.some(b => b.outgoing !== 0 || b.incoming !== 0))
const { can } = usePermissions()
const canCreateInvoice = computed(() => can(P.INVOICE_CREATE))

// Short month, no weekday, the year once when both ends share it.
function formatSpan(start: Date, end: Date, withYear: boolean): string {
  const format = new Intl.DateTimeFormat(intlLocale, withYear
    ? { day: 'numeric', month: 'short', year: 'numeric' }
    : { day: 'numeric', month: 'short' })
  if (start.getTime() === end.getTime()) return format.format(start)
  return format.formatRange ? format.formatRange(start, end) : `${format.format(start)} – ${format.format(end)}`
}

function formatMonths(start: Date, end: Date, long: boolean): string {
  const format = new Intl.DateTimeFormat(intlLocale, long ? { month: 'long', year: 'numeric' } : { month: 'short', year: 'numeric' })
  if (start.getFullYear() === end.getFullYear() && start.getMonth() === end.getMonth()) return format.format(start)
  return format.formatRange ? format.formatRange(start, end) : `${format.format(start)} – ${format.format(end)}`
}

function bucketLabel(bucket: TotalsBucket): string {
  if (bucket.unit === 'week') return formatSpan(bucket.start, bucket.end, false)
  return new Intl.DateTimeFormat(intlLocale, { month: 'short' }).format(bucket.start)
}

function bucketTitle(bucket: TotalsBucket): string {
  if (bucket.unit === 'week') return formatSpan(bucket.start, bucket.end, true)
  return new Intl.DateTimeFormat(intlLocale, { month: 'long', year: 'numeric' }).format(bucket.start)
}

function spanOf(list: TotalsBucket[]): string {
  const first = list[0]
  const last = list[list.length - 1]
  if (!first || !last) return ''
  return first.unit === 'week' || isDaily.value
    ? formatSpan(first.start, last.end, true)
    : formatMonths(first.start, last.end, false)
}

const isDaily = computed(() => props.data[0]?.month.length === 10)
const splitAt = computed(() => {
  const index = buckets.value.findIndex(b => !b.previous)
  return index > 0 ? index : 0
})
const lastPartial = computed(() => buckets.value[buckets.value.length - 1]?.partial ?? false)

const labels = computed(() => buckets.value.map((b, i) => {
  const label = bucketLabel(b)
  return lastPartial.value && i === buckets.value.length - 1 ? `${label}*` : label
}))
const titles = computed(() => buckets.value.map(bucketTitle))

const rangeLabel = computed(() => {
  const range = spanOf(buckets.value)
  return range ? $t('dashboard.cards.chartRange', { range, currency: currencyCode.value }) : currencyCode.value
})

const previousNote = computed(() => {
  if (splitAt.value <= 0) return ''
  return $t('dashboard.cards.chartPrevious', { range: spanOf(buckets.value.slice(0, splitAt.value)) })
})

const partialNote = computed(() => {
  const last = buckets.value[buckets.value.length - 1]
  if (!last?.partial) return ''
  const today = new Date().toLocaleDateString(intlLocale, { day: 'numeric', month: 'short', year: 'numeric' })
  const label = last.unit === 'week' ? $t('dashboard.cards.chartCurrentWeek') : $t('dashboard.cards.chartCurrentMonth')
  return $t('dashboard.cards.chartPartial', { label, date: today })
})

const outgoing = computed(() => buckets.value.map(b => b.outgoing))
const incoming = computed(() => buckets.value.map(b => b.incoming))

const barSeries = computed<BarSeries[]>(() => [
  { label: $t('dashboard.cards.titles.sales'), values: outgoing.value, tone: 'primary' },
  { label: $t('dashboard.cards.titles.expenses'), values: incoming.value, tone: 'neutral' },
])

const trendSeries = computed<TrendSeries[]>(() => [
  { label: $t('dashboard.cards.titles.expenses'), values: incoming.value, tone: 'neutral' },
  { label: $t('dashboard.cards.titles.sales'), values: outgoing.value, tone: 'primary', change: true },
])
</script>
