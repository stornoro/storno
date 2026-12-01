<script setup lang="ts">
import { storeToRefs } from 'pinia'
import type { RecentActivityItem, MonthlyTotal } from '~/stores/dashboard'

const { t: $t } = useI18n()

const props = defineProps<{
  id: string
  editMode?: boolean
  dateFrom?: string
  dateTo?: string
}>()

const emit = defineEmits<{
  hide: [id: string]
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
</script>

<template>
  <div class="relative group/widget h-full">
    <!-- Edit mode overlay handles -->
    <template v-if="editMode">
      <!-- Drag handle top-left -->
      <div
        class="dashboard-drag-handle absolute top-2 left-2 z-10 opacity-70 hover:opacity-100 group-hover/widget:opacity-100 transition-opacity cursor-grab active:cursor-grabbing touch-none bg-(--ui-bg)/90 backdrop-blur-sm rounded-md p-1.5 shadow-sm ring-1 ring-(--ui-border)"
        :title="$t('dashboard.edit.dragToReorder')"
      >
        <UIcon name="i-lucide-grip-vertical" class="size-4 text-(--ui-text-muted)" />
      </div>

      <!-- Hide button top-right -->
      <button
        class="absolute top-2 right-2 z-10 opacity-70 hover:opacity-100 group-hover/widget:opacity-100 transition-opacity bg-(--ui-bg)/90 backdrop-blur-sm rounded-md p-1.5 shadow-sm ring-1 ring-(--ui-border) hover:text-error"
        :title="$t('dashboard.edit.hideWidget')"
        @click="emit('hide', id)"
      >
        <UIcon name="i-lucide-eye-off" class="size-4 text-(--ui-text-muted)" />
      </button>

      <!-- Edit mode border highlight -->
      <div class="absolute inset-0 rounded-lg ring-2 ring-primary/30 ring-dashed pointer-events-none z-[5]" />
    </template>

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
</template>
