<script setup lang="ts">
import type { MonthlyTotal, DeltaResult } from '~/stores/dashboard'
import { bucketTotals } from '~/components/dashboard/DashboardChartsCard.vue'

const props = defineProps<{
  amount: string | number
  invoiceCount: number
  monthlyData: MonthlyTotal[]
  currency?: string
  loading?: boolean
  delta?: DeltaResult
  countDelta?: DeltaResult
  dateFrom?: string
  dateTo?: string
}>()

const { t: $t } = useI18n()
const dashboardStore = useDashboardStore()

const note = computed(() => props.invoiceCount > 0
  ? $t('dashboard.cards.issuedCount', { count: props.invoiceCount }, props.invoiceCount)
  : $t('dashboard.cards.noPeriodData'))

// Same buckets as the chart (weeks for a daily series), so the line reads as a
// trend. Fewer than three buckets with a value say nothing, so it is hidden then.
const spark = computed(() => {
  const values = bucketTotals(props.monthlyData, props.dateFrom).map(b => b.outgoing)
  return values.filter(v => v !== 0).length >= 3 ? values : undefined
})

// Without the period a reload would fetch a different range, so no retry then.
const retry = computed(() => props.dateFrom && props.dateTo
  ? () => dashboardStore.fetchStats({ dateFrom: props.dateFrom!, dateTo: props.dateTo! })
  : undefined)
</script>

<template>
  <DashboardStatCard
    :label="$t('dashboard.cards.titles.sales')"
    :value="amount"
    :currency="currency ?? 'RON'"
    :loading="loading"
    :error="dashboardStore.error ? $t('dashboard.cards.loadAmountError') : null"
    :delta="delta ?? null"
    :note="note"
    :spark="spark"
    spark-tone="primary"
    :on-retry="retry"
  />
</template>
