<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('admin.revenue')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
    <UPageHeader :title="$t('admin.revenue')" :description="$t('admin.revenueDescription')" />

    <div class="flex items-center gap-3 mb-6">
      <UButton icon="i-lucide-arrow-left" variant="ghost" to="/admin" />
      <h1 class="text-2xl font-bold">{{ $t('admin.revenue') }}</h1>
    </div>

    <div v-if="loading" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl" />
    </div>

    <div v-else class="space-y-6">
      <!-- Stat Cards -->
      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.mrr') }}</div>
          <div class="text-3xl font-bold mt-1">{{ D.money(data.mrr) }}</div>
          <div class="text-xs text-muted mt-1">{{ data.currency }} · {{ $t('admin.revenueDetail.mrrRule') }}</div>
          <div v-if="data.mrrEstimatedCount > 0" class="text-xs text-warning mt-1">
            {{ $t('admin.revenueDetail.mrrEstimated', data.mrrEstimatedCount) }}
          </div>
        </UCard>
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.arr') }}</div>
          <div class="text-3xl font-bold mt-1">{{ D.money(data.arr) }}</div>
          <div class="text-xs text-muted mt-1">{{ data.currency }}</div>
        </UCard>
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.activeSubscriptions') }}</div>
          <div class="text-3xl font-bold mt-1">{{ data.activeSubscriptions }}</div>
          <div v-if="intervals" class="text-xs text-muted mt-1">
            {{ $t('admin.revenueDetail.intervalSplit', { month: intervals.month, year: intervals.year, unknown: intervals.estimated }) }}
          </div>
          <div v-if="data.discountedCount > 0" class="text-xs text-muted mt-1">
            {{ $t('admin.revenueDetail.discounted', { n: data.discountedCount, percent: data.earlyAdopterDiscountPercent }) }}
          </div>
        </UCard>
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.trialCount') }}</div>
          <div class="text-3xl font-bold mt-1">{{ data.trialCount }}</div>
          <div v-if="metrics" class="text-xs text-muted mt-1">
            {{ $t('admin.revenueDetail.trialsExpiringThisWeek', { n: metrics.trialsExpiringThisWeek }) }}
          </div>
        </UCard>
      </div>

      <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.revenueDetail.trialing') }}</div>
          <div class="text-3xl font-bold mt-1">{{ data.trialing ?? 0 }}</div>
          <div class="text-xs text-muted mt-1">
            {{ $t('admin.revenueDetail.trialPipeline', { amount: D.money(data.trialPipelineMrr), currency: data.currency }) }}
          </div>
        </UCard>
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.revenueDetail.pastDue') }}</div>
          <div class="text-3xl font-bold mt-1" :class="data.pastDue > 0 ? 'text-error' : ''">{{ data.pastDue ?? 0 }}</div>
        </UCard>
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.revenueDetail.canceling') }}</div>
          <div class="text-3xl font-bold mt-1" :class="data.canceling > 0 ? 'text-warning' : ''">{{ data.canceling ?? 0 }}</div>
          <div class="text-xs text-muted mt-1">{{ $t('admin.revenueDetail.cancelingHint') }}</div>
        </UCard>
        <UCard>
          <div class="text-sm text-muted">{{ $t('admin.revenueDetail.churn') }}</div>
          <div class="text-3xl font-bold mt-1">{{ metrics ? `${formatPercent(metrics.churnRate)}%` : '-' }}</div>
          <div class="text-xs text-muted mt-1">{{ $t('admin.revenueDetail.churnHint') }}</div>
        </UCard>
      </div>

      <!-- Revenue by plan -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.revenueDetail.byPlan') }}</h3>
        </template>
        <div v-if="revenueByPlan.length" class="flex flex-wrap gap-3">
          <div v-for="r in revenueByPlan" :key="r.plan" class="flex items-center gap-2 px-3 py-2 rounded-lg bg-elevated">
            <UBadge :color="adminPlanColor(r.plan)" variant="subtle">{{ r.plan }}</UBadge>
            <span class="text-lg font-semibold tabular-nums">{{ D.money(r.amount) }}</span>
            <span class="text-xs text-muted">{{ data.currency }}</span>
          </div>
        </div>
        <div v-else class="text-muted text-center py-4">{{ $t('common.noData') }}</div>
      </UCard>

      <!-- At risk -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.revenueDetail.atRisk') }}</h3>
          <p class="text-xs text-muted mt-0.5">{{ $t('admin.revenueDetail.atRiskHint') }}</p>
        </template>
        <UTable v-if="atRisk.length" :data="atRisk" :columns="atRiskColumns">
          <template #name-cell="{ row }">
            <NuxtLink :to="`/admin/organizations/${row.original.id}`" class="text-primary hover:underline font-medium">
              {{ row.original.name }}
            </NuxtLink>
          </template>
          <template #plan-cell="{ row }">
            <UBadge :color="adminPlanColor(row.original.plan)" variant="subtle" size="sm">{{ row.original.plan }}</UBadge>
          </template>
          <template #subscriptionStatus-cell="{ row }">
            <UBadge :color="adminSubscriptionColor(row.original.subscriptionStatus)" variant="subtle" size="sm">
              {{ row.original.subscriptionStatus ?? '-' }}
            </UBadge>
          </template>
          <template #dunningFailedAt-cell="{ row }">
            <span class="text-sm" :class="row.original.dunningFailedAt ? 'text-error' : 'text-muted'">{{ D.dateTime(row.original.dunningFailedAt) }}</span>
          </template>
          <template #currentPeriodEnd-cell="{ row }">
            <span class="text-sm text-muted">{{ D.date(row.original.currentPeriodEnd) }}</span>
          </template>
        </UTable>
        <div v-else class="text-muted text-center py-4">{{ $t('admin.revenueDetail.atRiskEmpty') }}</div>
      </UCard>

      <!-- Plan Distribution -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.planDistribution') }}</h3>
        </template>
        <div class="flex flex-wrap gap-3">
          <div
            v-for="(count, plan) in data.planDistribution"
            :key="plan"
            class="flex items-center gap-2 px-3 py-2 rounded-lg bg-elevated"
          >
            <UBadge :color="adminPlanColor(String(plan))" variant="subtle">{{ plan }}</UBadge>
            <span class="text-lg font-semibold">{{ count }}</span>
          </div>
        </div>
        <div v-if="!Object.keys(data.planDistribution).length" class="text-muted text-center py-4">
          {{ $t('common.noData') }}
        </div>
      </UCard>

      <!-- Recent Subscriptions -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.recentSubscriptions') }}</h3>
        </template>
        <UTable :data="recentSubscriptions" :columns="columns">
          <template #name-cell="{ row }">
            <NuxtLink :to="`/admin/organizations/${row.original.id}`" class="text-primary hover:underline font-medium">
              {{ row.original.name }}
            </NuxtLink>
          </template>

          <template #plan-cell="{ row }">
            <UBadge :color="adminPlanColor(row.original.plan)" variant="subtle" size="sm">
              {{ row.original.plan }}
            </UBadge>
          </template>

          <template #subscriptionStatus-cell="{ row }">
            <UBadge :color="adminSubscriptionColor(row.original.subscriptionStatus)" variant="subtle" size="sm">
              {{ row.original.subscriptionStatus ?? '-' }}
            </UBadge>
          </template>

          <template #createdAt-cell="{ row }">
            <span class="text-sm text-muted">{{ D.date(row.original.createdAt) }}</span>
          </template>
        </UTable>
        <div v-if="!data.recentSubscriptions.length" class="text-muted text-center py-4">
          {{ $t('common.noData') }}
        </div>
      </UCard>
    </div>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const D = useAdminDates()

const loading = ref(true)
// Amounts are in bani (1/100 RON).
const data = ref<any>({
  mrr: 0,
  arr: 0,
  activeSubscriptions: 0,
  mrrEstimatedCount: 0,
  billingIntervals: null,
  discountedCount: 0,
  earlyAdopterDiscountPercent: 50,
  revenueByPlan: {},
  trialing: 0,
  trialPipelineMrr: 0,
  pastDue: 0,
  canceling: 0,
  atRisk: [],
  trialCount: 0,
  totalOrgs: 0,
  planDistribution: {},
  recentSubscriptions: [],
  currency: 'RON',
})
// Only churnRate and trialsExpiringThisWeek are read from /metrics; its trialConversionRate is
// known to be wrong and stays off the page.
const metrics = ref<{ churnRate: number, trialsExpiringThisWeek: number } | null>(null)

const columns = [
  { accessorKey: 'name', header: $t('common.name') },
  { accessorKey: 'plan', header: 'Plan' },
  { accessorKey: 'subscriptionStatus', header: $t('admin.subscriptionStatus') },
  { accessorKey: 'createdAt', header: $t('admin.subscribedAt') },
]

const atRiskColumns = [
  { accessorKey: 'name', header: $t('common.name') },
  { accessorKey: 'plan', header: 'Plan' },
  { accessorKey: 'subscriptionStatus', header: $t('admin.subscriptionStatus') },
  { accessorKey: 'dunningFailedAt', header: $t('admin.revenueDetail.paymentFailedAt') },
  { accessorKey: 'currentPeriodEnd', header: $t('admin.currentPeriodEnd') },
]

// Typed as any[] so the table cells see `any` rows instead of `unknown`.
const atRisk = computed<any[]>(() => data.value.atRisk ?? [])
const recentSubscriptions = computed<any[]>(() => data.value.recentSubscriptions ?? [])

const intervals = computed(() => data.value.billingIntervals as { month: number, year: number, estimated: number } | null)

const revenueByPlan = computed(() => Object.entries((data.value.revenueByPlan ?? {}) as Record<string, number>)
  .map(([plan, amount]) => ({ plan, amount }))
  .sort((a, b) => b.amount - a.amount))

function formatPercent(n: number): string {
  return n.toLocaleString(intlLocale, { maximumFractionDigits: 2 })
}

onMounted(async () => {
  const { get } = useApi()
  await Promise.all([
    get<any>('/v1/admin/revenue').then((d) => { data.value = { ...data.value, ...d } }).catch(() => {}),
    get<any>('/v1/admin/metrics')
      .then((m) => { metrics.value = { churnRate: m.churnRate, trialsExpiringThisWeek: m.trialsExpiringThisWeek } })
      .catch(() => {}),
  ])
  loading.value = false
})
</script>
