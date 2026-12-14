<script setup lang="ts">
import type { RecentActivityItem } from '~/stores/dashboard'

const props = defineProps<{
  outstandingCount: number
  outstandingAmount: string | number
  overdueCount: number
  overdueAmount: string | number
  recentActivity: RecentActivityItem[]
  currency?: string
  loading?: boolean
  /** The selected period, so a retry reloads the same range. */
  dateFrom?: string
  dateTo?: string
}>()

const { t: $t } = useI18n()
const { formatNumber } = useMoney()
const dashboardStore = useDashboardStore()

const currencyCode = computed(() => props.currency ?? 'RON')

// Overdue is a subset of the outstanding amount, never added to it.
const note = computed(() => {
  if (Number(props.overdueAmount || 0) > 0) {
    return $t('dashboard.cards.overdueOf', { amount: `${formatNumber(props.overdueAmount)} ${currencyCode.value}` })
  }
  if (props.outstandingCount > 0) {
    return $t('dashboard.cards.unpaidCount', { count: props.outstandingCount }, props.outstandingCount)
  }
  return $t('dashboard.cards.nothingToCollect')
})

const retry = computed(() => props.dateFrom && props.dateTo
  ? () => dashboardStore.fetchStats({ dateFrom: props.dateFrom!, dateTo: props.dateTo! })
  : undefined)
</script>

<template>
  <DashboardStatCard
    :label="$t('dashboard.cards.titles.unpaid')"
    :value="outstandingAmount"
    :currency="currencyCode"
    :loading="loading"
    :error="dashboardStore.error ? $t('dashboard.cards.loadAmountError') : null"
    no-comparison
    :note="note"
    :on-retry="retry"
  />
</template>
