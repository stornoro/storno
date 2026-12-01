<template>
  <UCard :ui="{ root: 'overflow-visible', body: '!pt-0 !pb-4' }">
    <template #header>
      <div class="flex items-start justify-between gap-4">
        <div>
          <p class="text-[11px] font-medium text-(--ui-text-muted) uppercase tracking-wide mb-1">
            {{ $t('reports.salesAnalysis.monthlyRevenue') }}
          </p>
          <p class="text-2xl font-bold tabular-nums text-(--ui-text-highlighted)">
            {{ formattedTotal }}
          </p>
        </div>
        <!-- Pill-style toggle -->
        <div class="flex items-center gap-1 p-0.5 rounded-lg bg-(--ui-bg-elevated) border border-(--ui-border) shrink-0">
          <button
            v-for="tab in tabItems"
            :key="tab.value"
            class="flex items-center gap-1.5 px-2.5 py-1 rounded-md text-xs font-medium transition-all duration-150"
            :class="activeTab === tab.value
              ? 'bg-(--ui-bg) text-(--ui-text-highlighted) shadow-sm border border-(--ui-border)'
              : 'text-(--ui-text-muted) hover:text-(--ui-text)'"
            @click="activeTab = tab.value"
          >
            <UIcon :name="tab.icon" class="size-3.5" />
            {{ tab.label }}
          </button>
        </div>
      </div>
    </template>

    <ClientOnly>
      <template #fallback>
        <USkeleton class="w-full h-72" />
      </template>
      <UEmpty v-if="!hasData" icon="i-lucide-bar-chart-3" :title="$t('reports.noData')" class="h-72" />
      <div v-else>
        <div class="h-72">
          <ChartsTrend
            v-if="activeTab === 'chart'"
            :labels="labels"
            :titles="titles"
            :series="series"
            :format="wholeMoney"
            :compact="compactMoney"
            :aria-label="$t('reports.salesAnalysis.monthlyRevenue')"
          />
          <div v-else class="overflow-auto h-full">
            <UTable :data="tableData" :columns="tableColumns" />
          </div>
        </div>

        <!-- Summary row below chart -->
        <div v-if="activeTab === 'chart'" class="flex items-center justify-center gap-6 mt-4 pt-3 border-t border-(--ui-border)">
          <div class="flex items-center gap-2">
            <span class="size-2.5 rounded-full shrink-0 bg-(--ui-primary)" />
            <span class="text-xs text-(--ui-text-muted)">{{ $t('reports.salesAnalysis.invoiced') }}</span>
            <span class="text-xs font-semibold tabular-nums text-(--ui-text-highlighted)">{{ totalInvoiced }}</span>
          </div>
          <div class="w-px h-4 bg-(--ui-border)" />
          <div class="flex items-center gap-2">
            <span class="size-2.5 rounded-full shrink-0 bg-(--ui-success)" />
            <span class="text-xs text-(--ui-text-muted)">{{ $t('reports.salesAnalysis.collected') }}</span>
            <span class="text-xs font-semibold tabular-nums text-(--ui-success)">{{ totalCollected }}</span>
          </div>
        </div>
      </div>
    </ClientOnly>
  </UCard>
</template>

<script setup lang="ts">
import type { MonthlyRevenueItem } from '~/types'
import type { TrendSeries } from '~/components/charts/Trend.vue'

const props = defineProps<{
  data: MonthlyRevenueItem[]
  currency?: string
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const { formatMoney } = useMoney()

const activeTab = ref('chart')

const tabItems = computed(() => [
  { label: $t('reports.salesAnalysis.chart'), value: 'chart', icon: 'i-lucide-chart-line' },
  { label: $t('reports.salesAnalysis.table'), value: 'table', icon: 'i-lucide-table-2' },
])

const hasData = computed(() => props.data.length > 0)
const currencyCode = computed(() => props.currency ?? 'RON')

const wholeMoney = (value: number) =>
  new Intl.NumberFormat(intlLocale, { style: 'currency', currency: currencyCode.value, maximumFractionDigits: 0 }).format(value)

const compactMoney = (value: number) =>
  new Intl.NumberFormat(intlLocale, {
    style: 'currency',
    currency: currencyCode.value,
    notation: 'compact',
    maximumFractionDigits: 1,
  }).format(value)

const sumOf = (key: 'invoiced' | 'collected') =>
  props.data.reduce((sum, d) => sum + (parseFloat(d[key]) || 0), 0)

const formattedTotal = computed(() => wholeMoney(sumOf('invoiced')))
const totalInvoiced = formattedTotal
const totalCollected = computed(() => wholeMoney(sumOf('collected')))

function monthDate(ym: string): Date {
  const [year, month] = ym.split('-').map(Number)
  return new Date(year ?? 1970, (month ?? 1) - 1)
}

const formatMonth = (ym: string) =>
  new Intl.DateTimeFormat(intlLocale, { month: 'short', year: '2-digit' }).format(monthDate(ym))

const labels = computed(() => props.data.map(d => formatMonth(d.month)))
const titles = computed(() => props.data.map(d =>
  new Intl.DateTimeFormat(intlLocale, { month: 'long', year: 'numeric' }).format(monthDate(d.month)),
))

const series = computed<TrendSeries[]>(() => [
  {
    label: $t('reports.salesAnalysis.collected'),
    values: props.data.map(d => Number(d.collected) || 0),
    tone: 'success',
  },
  {
    label: $t('reports.salesAnalysis.invoiced'),
    values: props.data.map(d => Number(d.invoiced) || 0),
    tone: 'primary',
    fill: true,
    change: true,
  },
])

const tableColumns = computed(() => [
  { accessorKey: 'month', header: $t('reports.month') },
  { accessorKey: 'invoiced', header: $t('reports.salesAnalysis.invoiced') },
  { accessorKey: 'collected', header: $t('reports.salesAnalysis.collected') },
])

const tableData = computed(() =>
  props.data.map(d => ({
    month: formatMonth(d.month),
    invoiced: formatMoney(d.invoiced, currencyCode.value as 'RON'),
    collected: formatMoney(d.collected, currencyCode.value as 'RON'),
  })),
)
</script>
