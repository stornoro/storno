<script setup lang="ts">
import { storeToRefs } from 'pinia'
import type { RecentActivityItem, MonthlyTotal } from '~/stores/dashboard'

const { t: $t } = useI18n()

const props = defineProps<{
  id: string
  editMode?: boolean
  dateFrom?: string
  dateTo?: string
  /** Position among the widgets on the page, for the move buttons. */
  index?: number
  total?: number
}>()

const emit = defineEmits<{
  hide: [id: string]
  move: [id: string, delta: number]
}>()

const dashboardStore = useDashboardStore()
const {
  loading,
  recentActivity,
  outgoingInvoices,
  outgoingAmount,
  incomingAmount,
  incomingInvoices,
  monthlyTotals,
  invoicesByStatus,
  clientCount,
  outstandingCount,
  outstandingAmount,
  overdueCount,
  overdueAmount,
  currency,
  isSyncEnabled,
  lastSyncedAt,
  outgoingAmountDelta,
  incomingAmountDelta,
  outgoingInvoicesDelta,
  incomingInvoicesDelta,
} = storeToRefs(dashboardStore)

const companyStore = useCompanyStore()
const { isModuleEnabled } = useModules()
const configStore = useDashboardConfigStore()

const widgetName = computed(() => {
  const key = configStore.getCatalogEntry(props.id)?.name_key
  return key ? $t(key) : props.id
})
const isFirst = computed(() => (props.index ?? 0) <= 0)
const isLast = computed(() => props.total === undefined || (props.index ?? 0) >= props.total - 1)
</script>

<template>
  <div
    class="relative h-full min-w-0"
    :class="editMode ? 'flex flex-col rounded-lg border border-dashed border-accented bg-default' : ''"
  >
    <!-- Edit mode: drag handle, keyboard moves and hide -->
    <div
      v-if="editMode"
      class="flex items-center gap-1 border-b border-dashed border-default px-2.5 py-1.5 text-[11px] text-muted"
    >
      <span
        class="dashboard-drag-handle flex size-7 shrink-0 cursor-grab touch-none items-center justify-center rounded-md hover:bg-elevated active:cursor-grabbing max-[759px]:size-11"
        :title="$t('dashboard.edit.dragToReorder')"
        aria-hidden="true"
      >
        <UIcon name="i-lucide-grip-vertical" class="size-4" />
      </span>
      <span class="min-w-0 truncate">{{ widgetName }}</span>
      <UButton
        icon="i-lucide-arrow-left"
        color="neutral"
        variant="ghost"
        size="xs"
        square
        class="max-[759px]:min-h-11 max-[759px]:min-w-11"
        data-move="-1"
        :disabled="isFirst"
        :aria-label="`${$t('dashboard.edit.moveBefore')}: ${widgetName}`"
        :title="$t('dashboard.edit.moveBefore')"
        @click="emit('move', id, -1)"
      />
      <UButton
        icon="i-lucide-arrow-right"
        color="neutral"
        variant="ghost"
        size="xs"
        square
        class="max-[759px]:min-h-11 max-[759px]:min-w-11"
        data-move="1"
        :disabled="isLast"
        :aria-label="`${$t('dashboard.edit.moveAfter')}: ${widgetName}`"
        :title="$t('dashboard.edit.moveAfter')"
        @click="emit('move', id, 1)"
      />
      <UButton
        icon="i-lucide-eye-off"
        color="neutral"
        variant="ghost"
        size="xs"
        square
        class="ms-auto max-[759px]:min-h-11 max-[759px]:min-w-11"
        data-hide-widget
        :aria-label="`${$t('dashboard.edit.hideWidget')}: ${widgetName}`"
        :title="$t('dashboard.edit.hideWidget')"
        @click="emit('hide', id)"
      />
    </div>

    <div :class="editMode ? 'dashboard-edit-body min-h-0 flex-1' : 'h-full'">
      <!-- Sales Card -->
      <DashboardSalesCard
        v-if="id === 'sales-card'"
        :amount="outgoingAmount"
        :invoice-count="outgoingInvoices"
        :monthly-data="monthlyTotals as MonthlyTotal[]"
        :currency="currency"
        :loading="loading"
        :delta="outgoingAmountDelta"
        :count-delta="outgoingInvoicesDelta"
        :date-from="dateFrom"
        :date-to="dateTo"
      />

      <!-- Expenses Card -->
      <DashboardExpensesCard
        v-else-if="id === 'expenses-card'"
        :incoming-amount="incomingAmount"
        :incoming-invoices="incomingInvoices"
        :monthly-data="monthlyTotals as MonthlyTotal[]"
        :invoices-by-status="invoicesByStatus"
        :currency="currency"
        :loading="loading"
        :delta="incomingAmountDelta"
        :count-delta="incomingInvoicesDelta"
        :date-from="dateFrom"
        :date-to="dateTo"
      />

      <!-- Client Balance Card -->
      <DashboardClientBalanceCard
        v-else-if="id === 'client-balance-card'"
        :loading="loading"
      />

      <!-- Unpaid Card -->
      <DashboardUnpaidCard
        v-else-if="id === 'unpaid-card'"
        :outstanding-count="outstandingCount"
        :outstanding-amount="outstandingAmount"
        :overdue-count="overdueCount"
        :overdue-amount="overdueAmount"
        :recent-activity="recentActivity as RecentActivityItem[]"
        :currency="currency"
        :loading="loading"
        :date-from="dateFrom"
        :date-to="dateTo"
      />

      <!-- Amounts to Pay Card -->
      <DashboardAmountsToPayCard
        v-else-if="id === 'amounts-to-pay-card'"
        :outstanding-amount="outstandingAmount"
        :outstanding-count="outstandingCount"
        :overdue-amount="overdueAmount"
        :overdue-count="overdueCount"
        :currency="companyStore.currentCompany?.defaultCurrency"
        :loading="loading"
      />

      <!-- Activity Card -->
      <DashboardActivityCard
        v-else-if="id === 'activity-card'"
        :data="recentActivity as RecentActivityItem[]"
        :loading="loading"
      />

      <!-- Dosare: what to do with ANAF -->
      <DashboardDosareActionsCard v-else-if="id === 'dosare-actions'" />

      <!-- Fiscal calendar: the next declaration deadlines -->
      <DashboardFiscalCalendarCard v-else-if="id === 'fiscal-calendar-card'" />

      <!-- Fleet: vehicle documents and company items about to expire -->
      <DashboardExpiriesCard v-else-if="id === 'expiries-card'" />

      <!-- Due Today Card -->
      <DashboardDueTodayCard
        v-else-if="id === 'due-today-card'"
        :overdue-amount="overdueAmount"
        :outstanding-amount="outstandingAmount"
        :currency="currency"
        :loading="loading"
      />

      <!-- Cash Balance Card (gated by cash_register module) -->
      <DashboardCashBalanceCard
        v-else-if="id === 'cash-balance-card' && isModuleEnabled('cash_register')"
      />

      <!-- Recent Invoices Table -->
      <DashboardRecentInvoicesTable
        v-else-if="id === 'recent-invoices-table'"
        :data="recentActivity as RecentActivityItem[]"
        :loading="loading"
      />

      <!-- Status Breakdown Chart -->
      <DashboardStatusDoughnutChart
        v-else-if="id === 'status-breakdown-chart'"
        :data="invoicesByStatus"
        :loading="loading"
      />

      <!-- Monthly Charts -->
      <DashboardChartsCard
        v-else-if="id === 'monthly-charts'"
        :data="monthlyTotals as MonthlyTotal[]"
        :currency="currency"
        :delta="outgoingAmountDelta"
        :amount="outgoingAmount"
        :date-from="dateFrom"
        :date-to="dateTo"
        :loading="loading"
      />

      <!-- Sync Status -->
      <DashboardSyncStatus
        v-else-if="id === 'sync-status'"
        :sync-enabled="isSyncEnabled"
        :last-synced-at="lastSyncedAt"
      />

      <!-- Top Clients Revenue -->
      <DashboardTopClientsCard
        v-else-if="id === 'top-clients-revenue'"
        :date-from="dateFrom"
        :date-to="dateTo"
        :loading="loading"
      />

      <!-- Top Products Revenue -->
      <DashboardTopProductsCard
        v-else-if="id === 'top-products-revenue'"
        :date-from="dateFrom"
        :date-to="dateTo"
        :loading="loading"
      />

      <!-- Top Outstanding Clients -->
      <DashboardTopOutstandingClientsCard
        v-else-if="id === 'top-outstanding-clients'"
        :loading="loading"
      />

      <!-- Unknown widget fallback -->
      <div
        v-else
        class="rounded-lg border border-(--ui-border) bg-(--ui-bg) flex items-center justify-center p-8 h-full"
      >
        <span class="text-sm text-(--ui-text-muted)">{{ id }}</span>
      </div>
    </div>
  </div>
</template>

<style>
/* In edit mode the dashed frame is the card edge, so the card inside drops its own */
.dashboard-edit-body > * {
  border-color: transparent !important;
  box-shadow: none !important;
}
</style>
