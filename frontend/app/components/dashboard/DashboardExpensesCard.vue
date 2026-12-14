<script setup lang="ts">
import type { MonthlyTotal, DeltaResult } from '~/stores/dashboard'
import { bucketTotals } from '~/components/dashboard/DashboardChartsCard.vue'

const props = defineProps<{
  incomingAmount: string | number
  incomingInvoices: number
  monthlyData: MonthlyTotal[]
  invoicesByStatus: Record<string, number>
  currency?: string
  loading?: boolean
  delta?: DeltaResult
  countDelta?: DeltaResult
  /** The selected period, so a retry reloads the same range. */
  dateFrom?: string
  dateTo?: string
}>()

const { t: $t } = useI18n()
const dashboardStore = useDashboardStore()

const note = computed(() => props.incomingInvoices > 0
  ? $t('dashboard.cards.receivedCount', { count: props.incomingInvoices }, props.incomingInvoices)
  : $t('dashboard.cards.noPeriodData'))

// Same buckets as the chart (weeks for a daily series), so the line reads as a
// trend. Fewer than three buckets with a value say nothing, so it is hidden then.
const spark = computed(() => {
  const values = bucketTotals(props.monthlyData, props.dateFrom).map(b => b.incoming)
  return values.filter(v => v !== 0).length >= 3 ? values : undefined
})

// Without the period a reload would fetch a different range, so no retry then.
const retry = computed(() => props.dateFrom && props.dateTo
  ? () => dashboardStore.fetchStats({ dateFrom: props.dateFrom!, dateTo: props.dateTo! })
  : undefined)
</script>

<template>
  <DashboardStatCard
    :label="$t('dashboard.cards.titles.expenses')"
    :value="incomingAmount"
    :currency="currency ?? 'RON'"
    :loading="loading"
    :error="dashboardStore.error ? $t('dashboard.cards.loadAmountError') : null"
    :delta="delta ?? null"
    invert-semantic
    :note="note"
    :spark="spark"
    spark-tone="neutral"
    :on-retry="retry"
  />
</template>
