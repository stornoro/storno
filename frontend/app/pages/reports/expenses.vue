<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('reports.expensesTitle')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <UPageHeader :title="$t('reports.expensesTitle')" :description="$t('insights.expenses.description')" />

      <UDashboardToolbar class="mb-4">
        <div class="flex items-center gap-2">
          <UButton
            icon="i-lucide-chevron-left"
            variant="outline"
            color="neutral"
            size="sm"
            :aria-label="$t('insights.expenses.previousMonth')"
            @click="shift(-1)"
          />
          <span class="min-w-36 text-center text-sm font-medium capitalize">{{ monthLong(month) }}</span>
          <UButton
            icon="i-lucide-chevron-right"
            variant="outline"
            color="neutral"
            size="sm"
            :disabled="month >= currentMonth"
            :aria-label="$t('insights.expenses.nextMonth')"
            @click="shift(1)"
          />
          <UButton
            v-if="month !== currentMonth"
            variant="ghost"
            size="sm"
            @click="setMonth(currentMonth)"
          >
            {{ $t('insights.expenses.currentMonth') }}
          </UButton>
        </div>
      </UDashboardToolbar>

      <!-- Loading -->
      <div v-if="loading" class="space-y-6">
        <USkeleton class="h-28 w-full rounded-lg" />
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
          <USkeleton v-for="i in 3" :key="i" class="h-20 rounded-lg" />
        </div>
        <USkeleton class="h-64 w-full rounded-lg" />
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
          <USkeleton v-for="i in 2" :key="i" class="h-56 rounded-lg" />
        </div>
      </div>

      <!-- Plan without reports -->
      <div v-else-if="planLimited" class="flex flex-col items-center justify-center py-24 gap-4">
        <div class="size-16 rounded-2xl bg-(--ui-bg-elevated) flex items-center justify-center">
          <UIcon name="i-lucide-lock" class="size-8 text-(--ui-text-muted)" />
        </div>
        <div class="text-center">
          <p class="text-sm font-semibold text-(--ui-text-highlighted) mb-1">{{ $t('plan.planLimitReached') }}</p>
          <p class="text-xs text-(--ui-text-muted) max-w-xs">{{ $t('insights.expenses.planLimit') }}</p>
        </div>
        <UButton size="sm" icon="i-lucide-sparkles" to="/settings/billing">{{ $t('upgrade.seePlans') }}</UButton>
      </div>

      <Transition name="report-fade">
        <div v-if="!loading && report" class="space-y-6">
          <p v-if="isEmpty" class="text-sm text-muted">{{ $t('insights.expenses.empty', { month: monthLong(month) }) }}</p>

          <template v-else>
            <!-- Main increase -->
            <div class="rounded-lg border border-primary/30 bg-primary/5 p-4">
              <InsightsTakeaway
                :eyebrow="$t('insights.expenses.eyebrow')"
                :title="headline"
                :detail="headlineDetail"
                large
              />
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
              <InsightsMetric
                :label="$t('insights.expenses.purchasesOf', { month: monthLong(month) })"
                :value="money(report.total.net, report.currency)"
                :detail="$t('insights.expenses.invoicesReceived', report.total.invoiceCount)"
              />
              <InsightsMetric
                :label="$t('insights.expenses.vsMonth', { month: monthLong(previousMonth) })"
                :value="report.total.changePercent === null ? '-' : signedPercent(report.total.changePercent)"
                :detail="comparisonDetail(report.total.changePercent, report.total.previousMonthNet, previousMonth)"
              />
              <InsightsMetric
                :label="$t('insights.expenses.vsMonth', { month: monthLong(lastYearMonth) })"
                :value="report.total.yoyPercent === null ? '-' : signedPercent(report.total.yoyPercent)"
                :detail="report.total.lastYearNet === null
                  ? $t('insights.expenses.noData', { month: monthLong(lastYearMonth) })
                  : comparisonDetail(report.total.yoyPercent, report.total.lastYearNet, lastYearMonth)"
              />
            </div>

            <UCard>
              <InsightsMonthlyCard
                :monthly="report.monthly"
                :currency="report.currency"
                :title="$t('insights.expenses.monthlyTitle')"
                kind="purchases"
                :takeaway="monthlyTakeaway"
                :reference="report.total.lastYearNet === null ? undefined : { value: Number(report.total.lastYearNet), label: monthLong(lastYearMonth) }"
                :caption="$t('insights.expenses.monthlyCaption', { total: money(twelveMonthTotal, report.currency) })"
              />
            </UCard>

            <InsightsVsNormal type="supplier" :month="month" />

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
              <UCard v-if="report.topSuppliers.length">
                <InsightsBlock
                  :title="$t('insights.expenses.suppliersTitle')"
                  :takeaway="suppliersTakeaway"
                  :caption="$t('insights.expenses.suppliersCaption', { month: monthLong(previousMonth) })"
                >
                  <InsightsRankedBars :items="supplierItems" />
                </InsightsBlock>
              </UCard>

              <UCard v-if="report.topItems.length">
                <InsightsBlock
                  :title="$t('insights.expenses.itemsTitle')"
                  :takeaway="itemsTakeaway"
                  :caption="$t('insights.expenses.itemsCaption')"
                >
                  <InsightsRankedBars :items="itemRows" />
                </InsightsBlock>
              </UCard>
            </div>

            <UCard>
              <InsightsBlock
                :title="$t('insights.expenses.signalsTitle')"
                :takeaway="report.signals.length ? $t('insights.expenses.signalsCount', report.signals.length) : $t('insights.expenses.noSignals')"
                :caption="report.signals.length ? $t('insights.expenses.signalsCaption') : undefined"
              >
                <ul v-if="report.signals.length" class="divide-y divide-default rounded-lg border border-default">
                  <li v-for="(s, i) in report.signals" :key="i" class="flex items-start justify-between gap-3 px-3 py-2">
                    <div class="flex items-start gap-2 min-w-0">
                      <UIcon name="i-lucide-triangle-alert" class="size-4 mt-0.5 shrink-0 text-warning" />
                      <div class="min-w-0">
                        <p class="text-sm text-highlighted">
                          <NuxtLink v-if="s.supplierId" :to="`/suppliers/${s.supplierId}`" class="hover:underline">{{ s.supplierName || '-' }}</NuxtLink>
                          <template v-else>{{ s.supplierName || '-' }}</template>
                          &middot;
                          {{ s.kind === 'price'
                            ? $t('insights.expenses.signalPrice', { item: s.item || '-', percent: pct(s.changePercent) })
                            : $t('insights.expenses.signalTotal', { percent: pct(s.changePercent) }) }}
                        </p>
                        <p class="text-xs text-muted">{{ s.kind === 'price' ? $t('insights.expenses.checkPrice') : $t('insights.expenses.checkVolume') }}</p>
                      </div>
                    </div>
                    <span class="text-sm font-medium tabular-nums shrink-0 text-warning">{{ signedMoney(s.amount, report.currency) }}</span>
                  </li>
                </ul>
              </InsightsBlock>
            </UCard>

            <p class="text-xs text-muted">{{ $t('insights.expenses.scopeNote') }}</p>
          </template>
        </div>
      </Transition>

      <!-- Other failures -->
      <div v-if="!loading && !report && !planLimited" class="flex flex-col items-center justify-center py-24 gap-4">
        <div class="size-16 rounded-2xl bg-(--ui-bg-elevated) flex items-center justify-center">
          <UIcon name="i-lucide-bar-chart-2" class="size-8 text-(--ui-text-muted)" />
        </div>
        <p class="text-sm font-semibold text-(--ui-text-highlighted)">{{ $t('reports.noData') }}</p>
        <UButton variant="outline" size="sm" icon="i-lucide-refresh-cw" @click="fetchReport">
          {{ $t('common.refresh') }}
        </UButton>
      </div>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
import type { ExpensesReport, RankedItem } from '~/composables/useInsights'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('reports.expensesTitle') })

const route = useRoute()
const router = useRouter()
const companyStore = useCompanyStore()
const api = useInsights()
const { money, signedMoney, percent, signedPercent, monthLong } = useInsightsFormat()

const pad = (n: number) => String(n).padStart(2, '0')
const today = new Date()
const currentMonth = `${today.getFullYear()}-${pad(today.getMonth() + 1)}`

const month = computed(() => {
  const q = route.query.month
  return typeof q === 'string' && /^\d{4}-(0[1-9]|1[0-2])$/.test(q) ? q : currentMonth
})

function offsetMonth(ym: string, delta: number): string {
  const [y, m] = ym.split('-').map(Number) as [number, number]
  const d = new Date(Date.UTC(y, m - 1 + delta, 1))
  return `${d.getUTCFullYear()}-${pad(d.getUTCMonth() + 1)}`
}

const previousMonth = computed(() => offsetMonth(month.value, -1))
const lastYearMonth = computed(() => offsetMonth(month.value, -12))

function setMonth(value: string) {
  router.replace({ query: { ...route.query, month: value } })
}
const shift = (delta: number) => setMonth(offsetMonth(month.value, delta))

const loading = ref(false)
const planLimited = ref(false)
const report = ref<ExpensesReport | null>(null)
let ticket = 0

async function fetchReport() {
  const mine = ++ticket
  loading.value = true
  planLimited.value = false
  try {
    const result = await api.expenses(month.value)
    if (mine === ticket) report.value = result
  }
  catch (error: any) {
    if (mine !== ticket) return
    report.value = null
    planLimited.value = error?.response?.status === 402
  }
  finally {
    if (mine === ticket) loading.value = false
  }
}

watch(month, () => fetchReport())
watch(() => companyStore.currentCompanyId, () => {
  report.value = null
  fetchReport()
})
onMounted(() => fetchReport())

const pct = (value: number | null) => value === null ? $t('insights.noBaseShort') : signedPercent(value)

const isEmpty = computed(() => !!report.value && report.value.total.invoiceCount === 0 && report.value.monthly.every(m => Number(m.net) === 0))

const growth = computed(() => report.value ? Number(report.value.total.net) - Number(report.value.total.previousMonthNet) : 0)

// The supplier that explains the largest share of the month's growth.
const leader = computed(() => {
  const list = (report.value?.topSuppliers ?? []).filter(s => s.growthContribution !== null && s.previousNet !== null)
  return list.sort((a, b) => (b.growthContribution ?? 0) - (a.growthContribution ?? 0))[0] ?? null
})

const headline = computed(() => {
  const r = report.value!
  if (leader.value) {
    return $t('insights.expenses.leaderTitle', { name: leader.value.name || '-', percent: percent(leader.value.growthContribution!) })
  }
  const c = r.total.changePercent
  if (c === null) return $t('insights.expenses.noBaseTitle', { month: monthLong(previousMonth.value) })
  if (c === 0) return $t('insights.expenses.sameTitle', { month: monthLong(previousMonth.value) })
  return $t(c > 0 ? 'insights.expenses.upTitle' : 'insights.expenses.downTitle', { percent: percent(Math.abs(c)), month: monthLong(previousMonth.value) })
})

const headlineDetail = computed(() => {
  const r = report.value!
  const l = leader.value
  if (!l) return undefined
  const delta = Number(l.net) - Number(l.previousNet)
  return $t('insights.expenses.leaderDetail', {
    net: money(l.net, r.currency),
    previous: money(l.previousNet, r.currency),
    month: monthLong(previousMonth.value),
    delta: signedMoney(delta, r.currency),
    growth: money(growth.value, r.currency),
  })
})

function comparisonDetail(change: number | null, base: string, baseMonth: string) {
  const r = report.value!
  if (change === null) return $t('insights.noBaseDetail', { month: monthLong(baseMonth) })
  return $t('insights.expenses.comparison', { delta: signedMoney(Number(r.total.net) - Number(base), r.currency), base: money(base, r.currency) })
}

const twelveMonthTotal = computed(() => (report.value?.monthly ?? []).reduce((sum, m) => sum + Number(m.net), 0))

// Set only when the selected month is the highest of the twelve; otherwise the card writes its own.
const monthlyTakeaway = computed(() => {
  const r = report.value!
  const values = r.monthly.map(m => Number(m.net))
  const last = values[values.length - 1] ?? 0
  if (last > 0 && values.every(v => v <= last)) {
    return $t('insights.expenses.monthlyMax', { month: monthLong(month.value), amount: money(r.total.net, r.currency) })
  }
  return undefined
})

const supplierItems = computed<RankedItem[]>(() => (report.value?.topSuppliers ?? []).map((s, i) => ({
  key: `${s.id ?? 'none'}-${i}`,
  name: s.name || '-',
  amount: money(s.net, report.value!.currency),
  share: s.share,
  to: s.id ? `/suppliers/${s.id}` : undefined,
  note: $t('insights.expenses.invoicesCount', s.invoiceCount),
  aside: pct(s.changePercent),
  asideClass: s.changePercent !== null && s.changePercent >= 25 ? 'text-warning' : 'text-muted',
})))

const suppliersTakeaway = computed(() => {
  const [a, b] = report.value?.topSuppliers ?? []
  if (!a || !b || a.share === null || b.share === null) return undefined
  return $t('insights.expenses.topTwo', { percent: percent(a.share + b.share) })
})

const itemRows = computed<RankedItem[]>(() => (report.value?.topItems ?? []).map((item, i) => ({
  key: `${item.name}-${i}`,
  name: item.name || '-',
  amount: money(item.net, report.value!.currency),
  share: item.share,
  note: `${$t('insights.expenses.suppliersCount', item.suppliers)} · ${$t('insights.expenses.invoicesCount', item.invoiceCount)}`,
})))

const itemsTakeaway = computed(() => {
  const top = report.value?.topItems[0]
  if (!top || top.share === null) return undefined
  return $t('insights.expenses.itemsTop', { name: top.name || '-', percent: percent(top.share) })
})
</script>

<style scoped>
.report-fade-enter-active {
  transition: opacity 0.35s ease, transform 0.35s ease;
}

.report-fade-leave-active {
  transition: opacity 0.2s ease;
}

.report-fade-enter-from {
  opacity: 0;
  transform: translateY(8px);
}

.report-fade-leave-to {
  opacity: 0;
}
</style>
