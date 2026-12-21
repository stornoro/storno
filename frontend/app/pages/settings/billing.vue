<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'permissions'] })

const intlLocale = useIntlLocale()
const authStore = useAuthStore()
if (authStore.isSelfHosted) {
  navigateTo('/settings')
}

const { t: $t } = useI18n()
useHead({ title: $t('settings.billingPage.title') })

const billingStore = useBillingStore()
const toast = useToast()

// A template cannot reach `document`, so the inline handler this replaces threw on click.
function scrollToPlans() {
  document.getElementById('plans-section')?.scrollIntoView({ behavior: 'smooth' })
}

const cancellationModalOpen = ref(false)
const resumeModalOpen = ref(false)
const changePlanModalOpen = ref(false)
const pendingPriceId = ref<string | null>(null)
const pendingPlanName = ref('')
const pendingIsUpgrade = ref(true)
const resuming = ref(false)
const changingPlan = ref(false)
const checkoutLoading = ref<string | null>(null)

// Fetch data on mount
onMounted(async () => {
  await Promise.all([
    billingStore.fetchPlans(),
    billingStore.fetchSubscription(),
    billingStore.fetchInvoices(),
  ])
  // Refresh user data to sync plan status
  authStore.fetchUser()
})

const downloadingInvoiceId = ref<string | null>(null)

async function downloadInvoicePdf(inv: { id: string, number: string }) {
  const { apiFetch } = useApi()
  downloadingInvoiceId.value = inv.id
  try {
    const blob = await apiFetch<Blob>(`/v1/billing/invoices/${inv.id}/pdf`, {
      responseType: 'blob',
    })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `factura-${inv.number || 'download'}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  }
  catch {
    toast.add({ title: $t('settings.billingPage.error'), color: 'error' })
  }
  finally {
    downloadingInvoiceId.value = null
  }
}

// Handle Stripe redirect status
const route = useRoute()
const router = useRouter()
watch(() => route.query.status, (status) => {
  if (status === 'success') {
    toast.add({ title: $t('settings.billingPage.subscriptionSuccess'), color: 'success' })
    billingStore.fetchSubscription()
    authStore.fetchUser()
    // Clean up query param
    router.replace({ query: { ...route.query, status: undefined } })
  }
  else if (status === 'canceled') {
    // User canceled checkout — no action needed
    router.replace({ query: { ...route.query, status: undefined } })
  }
}, { immediate: true })

const statusColor = computed(() => {
  switch (billingStore.subscription?.status) {
    case 'active': return 'success' as const
    case 'trialing': return 'info' as const
    case 'past_due': return 'warning' as const
    case 'canceled': return 'error' as const
    default: return 'neutral' as const
  }
})

const statusLabel = computed(() => {
  const status = billingStore.subscription?.status
  if (!status) return $t('settings.billingPage.noSubscription')
  const key = `settings.billingPage.${status === 'past_due' ? 'pastDue' : status}`
  return $t(key)
})

const planBadgeColor = computed(() => {
  switch (billingStore.currentPlan) {
    case 'business': return 'success' as const
    case 'professional': return 'info' as const
    case 'starter': return 'primary' as const
    case 'trial': return 'warning' as const
    default: return 'neutral' as const
  }
})

const planLabel = computed(() => {
  const plan = billingStore.currentPlan
  const key = `settings.billingPage.${plan}`
  return $t(key)
})

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '-'
  return new Date(dateStr).toLocaleDateString(intlLocale, {
    day: '2-digit',
    month: 'long',
    year: 'numeric',
  })
}

function formatPrice(amount: number, currency: string): string {
  return new Intl.NumberFormat(intlLocale, {
    style: 'currency',
    currency: currency.toUpperCase(),
    minimumFractionDigits: 0,
  }).format(amount / 100)
}

/** Monthly equivalent when billed yearly */
// Plan prices are gross. The net figure assumes the Romanian standard rate.
const PLAN_VAT_RATE = 21
function formatNet(amount: number, currency: string): string {
  return formatPrice(Math.round(amount / (1 + PLAN_VAT_RATE / 100)), currency)
}

function formatMonthlyEquivalent(yearlyAmount: number, currency: string): string {
  return formatPrice(Math.round(yearlyAmount / 12), currency)
}

/** Yearly savings percentage */
function savingsPercent(plan: { prices: Array<{ amount: number, interval: string }> }): number {
  const monthly = plan.prices.find(p => p.interval === 'month')
  const yearly = plan.prices.find(p => p.interval === 'year')
  if (!monthly || !yearly) return 0
  const monthlyTotal = monthly.amount * 12
  return Math.round(((monthlyTotal - yearly.amount) / monthlyTotal) * 100)
}

function onPlanAction(priceId: string, planName: string, upgrade: boolean) {
  if (billingStore.hasActiveSubscription) {
    // Active subscription → confirm plan change
    pendingPriceId.value = priceId
    pendingPlanName.value = planName
    pendingIsUpgrade.value = upgrade
    changePlanModalOpen.value = true
  }
  else {
    // No subscription → create new checkout
    onCheckout(priceId)
  }
}

async function onCheckout(priceId: string) {
  checkoutLoading.value = priceId
  try {
    const result = await billingStore.createCheckout(priceId)
    if (result === 'plan_changed') {
      toast.add({ title: $t('settings.billingPage.planChanged'), color: 'success' })
      authStore.fetchUser()
    }
  }
  catch {
    toast.add({ title: billingStore.error ?? $t('settings.billingPage.error'), color: 'error' })
  }
  finally {
    checkoutLoading.value = null
  }
}

async function onConfirmChangePlan() {
  if (!pendingPriceId.value) return
  changingPlan.value = true
  try {
    await billingStore.changePlan(pendingPriceId.value)
    changePlanModalOpen.value = false
    toast.add({ title: $t('settings.billingPage.planChanged'), color: 'success' })
    authStore.fetchUser()
  }
  catch {
    toast.add({ title: billingStore.error ?? $t('settings.billingPage.error'), color: 'error' })
  }
  finally {
    changingPlan.value = false
  }
}

async function onManage() {
  try {
    await billingStore.openPortal()
  }
  catch {
    toast.add({ title: billingStore.error ?? $t('settings.billingPage.error'), color: 'error' })
  }
}

async function onResume() {
  resuming.value = true
  try {
    await billingStore.resume()
    resumeModalOpen.value = false
    toast.add({ title: $t('settings.billingPage.resumeSuccess'), color: 'success' })
    authStore.fetchUser()
  }
  catch {
    toast.add({ title: billingStore.error ?? $t('settings.billingPage.error'), color: 'error' })
  }
  finally {
    resuming.value = false
  }
}

function isCurrentPlan(plan: string): boolean {
  return billingStore.currentPlan === plan
}

/** Determine if a plan is an upgrade from the current one */
function isUpgrade(plan: string): boolean {
  const order = ['free', 'freemium', 'starter', 'professional', 'business']
  return order.indexOf(plan) > order.indexOf(billingStore.currentPlan)
}

const invoiceColumns = computed(() => [
  { accessorKey: 'number', header: $t('settings.billingPage.invoiceNumber') },
  { accessorKey: 'issueDate', header: $t('settings.billingPage.invoiceDate') },
  { accessorKey: 'total', header: $t('settings.billingPage.invoiceTotal') },
  { accessorKey: 'status', header: $t('settings.billingPage.invoiceStatus') },
  { id: 'actions', header: '' },
])

const intervalItems = computed(() => [
  { label: $t('settings.billingPage.monthly'), value: 'month' },
  { label: $t('settings.billingPage.yearly'), value: 'year' },
])
</script>

<template>
  <div>
    <SettingsPageHeader />

    <!-- Loading state -->
    <div v-if="billingStore.loading" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="size-8 animate-spin text-primary" />
    </div>

    <div v-else class="space-y-6">
      <!-- Fully canceled: prominent banner -->
      <div v-if="billingStore.isFullyCanceled" class="rounded-lg border border-warning/30 bg-warning/10 p-5">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-warning/10 text-warning">
            <UIcon name="i-lucide-circle-alert" class="size-5" />
          </span>
          <div class="flex-1 space-y-2">
            <h3 class="font-semibold text-highlighted">
              {{ $t('settings.billingPage.canceledTitle') }}
            </h3>
            <p class="text-sm text-muted">
              {{ $t('settings.billingPage.canceledDescription') }}
            </p>
            <div class="flex items-center gap-3 pt-1">
              <UBadge color="neutral" variant="subtle" size="sm">
                {{ $t('settings.billingPage.currentPlan') }}: {{ planLabel }}
              </UBadge>
              <UBadge color="error" variant="subtle" size="sm">
                {{ $t('settings.billingPage.canceled') }}
              </UBadge>
            </div>
          </div>
          <UButton
            icon="i-lucide-sparkles"
            class="shrink-0"
            @click="scrollToPlans"
          >
            {{ $t('settings.billingPage.choosePlan') }}
          </UButton>
        </div>
      </div>

      <!-- Current subscription status (when not fully canceled) -->
      <div v-else class="overflow-hidden rounded-lg border border-default bg-default">
        <div class="flex flex-col justify-between gap-4 p-4 sm:flex-row sm:items-center">
          <div class="flex min-w-0 items-center gap-3">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
              <UIcon name="i-lucide-credit-card" class="size-5" />
            </span>
            <div class="min-w-0 space-y-0.5">
              <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-[15px] font-semibold text-highlighted">{{ $t('settings.billingPage.currentPlan') }}</h3>
                <UBadge :color="planBadgeColor" variant="subtle" size="md">
                  {{ planLabel }}
                </UBadge>
                <UBadge v-if="billingStore.subscription?.status" :color="statusColor" variant="subtle" size="sm">
                  {{ statusLabel }}
                </UBadge>
              </div>

              <p v-if="billingStore.subscription?.currentPeriodEnd && !billingStore.isCanceled" class="text-[13px] text-muted">
                {{ $t('settings.billingPage.nextBilling') }}: {{ formatDate(billingStore.subscription.currentPeriodEnd) }}
              </p>
              <p v-if="billingStore.isCanceled && billingStore.subscription?.currentPeriodEnd" class="text-[13px] text-warning">
                {{ $t('settings.billingPage.cancelDate') }}: {{ formatDate(billingStore.subscription.currentPeriodEnd) }}
              </p>
            </div>
          </div>

          <div class="flex flex-wrap gap-2">
            <UButton
              v-if="billingStore.hasActiveSubscription"
              color="neutral"
              variant="outline"
              icon="i-lucide-external-link"
              @click="onManage"
            >
              {{ $t('settings.billingPage.manageSubscription') }}
            </UButton>

            <UButton
              v-if="billingStore.hasActiveSubscription"
              color="error"
              variant="soft"
              @click="cancellationModalOpen = true"
            >
              {{ $t('settings.billingPage.cancel') }}
            </UButton>

            <UButton
              v-if="billingStore.isCanceled && !billingStore.isFullyCanceled"
              @click="resumeModalOpen = true"
            >
              {{ $t('settings.billingPage.resume') }}
            </UButton>
          </div>
        </div>

        <!-- Trial -->
        <div v-if="billingStore.isTrial" class="flex items-center gap-2 border-t border-warning/20 bg-warning/10 px-4 py-2.5 text-sm text-warning">
          <UIcon name="i-lucide-clock" class="shrink-0" />
          {{ $t('plan.trialDaysLeft', { count: billingStore.billing?.trialDaysLeft ?? 0 }, billingStore.billing?.trialDaysLeft ?? 0) }}
        </div>

        <!-- Past due -->
        <div v-if="billingStore.isPastDue" class="flex items-center gap-2 border-t border-error/20 bg-error/10 px-4 py-2.5 text-sm text-error">
          <UIcon name="i-lucide-alert-triangle" class="shrink-0" />
          {{ $t('settings.billingPage.pastDue') }}
        </div>

        <!-- Cancel at period end -->
        <div v-if="billingStore.isCanceled && !billingStore.isFullyCanceled" class="flex items-center gap-2 border-t border-warning/20 bg-warning/10 px-4 py-2.5 text-sm text-warning">
          <UIcon name="i-lucide-clock" class="shrink-0" />
          {{ $t('settings.billingPage.cancelPendingInfo') }}
        </div>
      </div>

      <!-- Extra user seats (Starter and Professional only) -->
      <SettingsBillingSeatsCard v-if="billingStore.seats" :seats="billingStore.seats" />

      <!-- Plans comparison -->
      <div>
        <div id="plans-section" class="mb-4 flex flex-wrap items-center justify-between gap-3">
          <h3 class="text-[15px] font-semibold text-highlighted">{{ $t('settings.billingPage.comparePlans') }}</h3>

          <!-- Monthly / Yearly toggle -->
          <div v-if="billingStore.hasYearlyPricing" class="inline-flex items-center rounded-lg bg-elevated p-1">
            <button
              v-for="item in intervalItems"
              :key="item.value"
              type="button"
              class="relative rounded-md px-3 py-1.5 text-sm font-medium transition-colors"
              :class="[
                billingStore.billingInterval === item.value
                  ? 'bg-default text-highlighted shadow-xs'
                  : 'text-muted hover:text-default',
              ]"
              @click="billingStore.billingInterval = item.value as 'month' | 'year'"
            >
              {{ item.label }}
              <UBadge
                v-if="item.value === 'year' && billingStore.plans.some(p => savingsPercent(p) > 0)"
                color="success"
                variant="subtle"
                size="xs"
                class="ml-1.5"
              >
                {{ $t('settings.billingPage.saveUpTo', { percent: Math.max(0, ...billingStore.plans.map(p => savingsPercent(p))) }) }}
              </UBadge>
            </button>
          </div>
        </div>

        <div v-if="billingStore.plansLoading" class="flex justify-center py-8">
          <UIcon name="i-lucide-loader-2" class="size-6 animate-spin text-primary" />
        </div>

        <div v-else class="grid grid-cols-1 gap-4 md:grid-cols-2 lg:grid-cols-4">
          <div
            v-for="plan in billingStore.plans"
            :key="plan.plan"
            class="relative flex h-full flex-col rounded-lg border bg-default p-4"
            :class="isCurrentPlan(plan.plan) ? 'border-primary ring-1 ring-primary' : 'border-default'"
          >
            <!-- Current plan or recommended badge -->
            <UBadge
              v-if="isCurrentPlan(plan.plan)"
              color="primary"
              variant="subtle"
              size="sm"
              class="absolute right-3 top-3"
            >
              {{ $t('settings.billingPage.currentPlanBadge') }}
            </UBadge>
            <UBadge
              v-else-if="plan.plan === 'professional'"
              color="neutral"
              variant="subtle"
              size="sm"
              class="absolute right-3 top-3"
            >
              {{ $t('settings.billingPage.popular') }}
            </UBadge>

            <div class="flex flex-1 flex-col gap-4">
              <div>
                <h4 class="text-[15px] font-semibold text-highlighted">{{ plan.name }}</h4>
                <p v-if="plan.description" class="text-sm text-muted">{{ plan.description }}</p>
              </div>

              <!-- Price display -->
              <div v-if="billingStore.getPriceForInterval(plan)">
                <div class="flex flex-wrap items-baseline gap-2">
                  <span class="text-3xl font-bold text-highlighted">
                    {{ billingStore.billingInterval === 'year'
                      ? formatMonthlyEquivalent(billingStore.getPriceForInterval(plan)!.amount, plan.currency)
                      : formatPrice(billingStore.getPriceForInterval(plan)!.amount, plan.currency)
                    }}
                  </span>
                  <span class="text-muted">/ {{ $t('settings.billingPage.mo') }}</span>
                  <UBadge
                    v-if="billingStore.billingInterval === 'year' && savingsPercent(plan) > 0"
                    color="success"
                    variant="subtle"
                    size="sm"
                  >
                    {{ $t('settings.billingPage.economisesti', { percent: savingsPercent(plan) }) }}
                  </UBadge>
                </div>

                <div v-if="billingStore.getPriceForInterval(plan)!.amount > 0" class="mt-1 text-sm text-muted">
                  {{ $t('settings.billingPage.vatLine', { amount: formatNet(billingStore.billingInterval === 'year' ? Math.round(billingStore.getPriceForInterval(plan)!.amount / 12) : billingStore.getPriceForInterval(plan)!.amount, plan.currency) }) }}
                </div>

                <!-- Yearly billing note -->
                <div v-if="billingStore.billingInterval === 'year'" class="mt-1 text-sm text-muted">
                  {{ formatPrice(billingStore.getPriceForInterval(plan)!.amount, plan.currency) }} {{ $t('settings.billingPage.billedYearly') }}
                </div>
              </div>

              <!-- Includes lower plan badge -->
              <div v-if="plan.includesPlan" class="flex items-center gap-2 text-sm font-medium text-primary">
                <UIcon name="i-lucide-layers" class="size-4 shrink-0" />
                {{ $t('settings.billingPage.includesEverythingFrom', { plan: $t(`settings.billingPage.${plan.includesPlan}`) }) }}
              </div>

              <USeparator v-if="plan.includesPlan" />

              <!-- Features list -->
              <ul v-if="plan.features?.length" class="space-y-2">
                <li v-for="feature in plan.features" :key="feature" class="flex items-center gap-2 text-sm text-default">
                  <UIcon name="i-lucide-check" class="size-4 shrink-0 text-success" />
                  {{ $t(feature) }}
                </li>
              </ul>

              <!-- Action button -->
              <div class="mt-auto">
                <UButton
                  v-if="(billingStore.isFullyCanceled || !isCurrentPlan(plan.plan)) && billingStore.getPriceForInterval(plan)"
                  :color="plan.plan === 'professional' ? 'primary' : 'neutral'"
                  :variant="plan.plan === 'professional' ? 'solid' : 'outline'"
                  block
                  :loading="checkoutLoading === billingStore.getPriceForInterval(plan)?.priceId"
                  :disabled="!!checkoutLoading || changingPlan"
                  @click="onPlanAction(billingStore.getPriceForInterval(plan)!.priceId, plan.name, isUpgrade(plan.plan))"
                >
                  {{ billingStore.isFullyCanceled ? $t('settings.billingPage.subscribe') : (isUpgrade(plan.plan) ? $t('settings.billingPage.upgrade') : $t('settings.billingPage.downgrade')) }}
                </UButton>

                <div v-if="isCurrentPlan(plan.plan) && !billingStore.isFullyCanceled" class="py-2 text-center text-sm text-muted">
                  {{ $t('settings.billingPage.currentPlanBadge') }}
                </div>
              </div>
            </div>
          </div>
        </div>

        <!-- No plans available from Stripe (not configured or no products) -->
        <SettingsCard v-if="!billingStore.plansLoading && billingStore.plans.length === 0">
          <div class="flex flex-col items-center gap-3 py-6">
            <UIcon name="i-lucide-credit-card" class="size-10 text-muted" />
            <template v-if="billingStore.plansLoadFailed">
              <p class="text-center text-sm text-muted">
                {{ $t('settings.billingPage.plansLoadFailed') }}
              </p>
              <UButton color="neutral" variant="outline" size="sm" icon="i-lucide-refresh-cw" @click="billingStore.fetchPlans()">
                {{ $t('settings.billingPage.plansRetry') }}
              </UButton>
            </template>
            <p v-else class="text-center text-sm text-muted">
              {{ $t('settings.billingPage.noPlansConfigured') }}
            </p>
          </div>
        </SettingsCard>
      </div>

      <!-- Billing history -->
      <div>
        <h3 class="mb-1 text-[15px] font-semibold text-highlighted">{{ $t('settings.billingPage.billingHistory') }}</h3>
        <p class="mb-3 text-sm text-muted">{{ $t('settings.billingPage.billingHistoryDescription') }}</p>

        <div v-if="billingStore.invoicesLoading" class="flex justify-center py-8">
          <UIcon name="i-lucide-loader-2" class="size-6 animate-spin text-primary" />
        </div>

        <SettingsTableCard v-else>
          <UEmpty
            v-if="billingStore.invoices.length === 0"
            icon="i-lucide-receipt"
            :title="$t('settings.billingPage.noInvoices')"
            :ui="{ root: 'ring-0 rounded-none' }"
            class="py-10"
          />

          <UTable
            v-else
            :data="billingStore.invoices"
            :columns="invoiceColumns"
            :ui="settingsTableUi"
          >
            <template #number-cell="{ row }">
              <span class="font-mono text-sm text-highlighted">{{ row.original.number }}</span>
            </template>

            <template #issueDate-cell="{ row }">
              <span class="text-sm text-default">{{ formatDate(row.original.issueDate) }}</span>
            </template>

            <template #total-cell="{ row }">
              <span class="text-sm font-medium tabular-nums text-highlighted">{{ Number(row.original.total).toLocaleString(intlLocale, { minimumFractionDigits: 2 }) }} {{ row.original.currency }}</span>
            </template>

            <template #status-cell="{ row }">
              <UBadge :color="row.original.paidAt ? 'success' : 'warning'" variant="subtle" size="sm">
                {{ row.original.paidAt ? $t('settings.billingPage.invoicePaid') : row.original.status }}
              </UBadge>
            </template>

            <template #actions-cell="{ row }">
              <div class="flex justify-end">
                <UButton
                  size="xs"
                  color="neutral"
                  variant="ghost"
                  icon="i-lucide-download"
                  :loading="downloadingInvoiceId === row.original.id"
                  @click="downloadInvoicePdf(row.original)"
                >
                  PDF
                </UButton>
              </div>
            </template>
          </UTable>
        </SettingsTableCard>
      </div>
    </div>

    <!-- Plan change confirmation -->
    <SharedConfirmModal
      v-model:open="changePlanModalOpen"
      :title="pendingIsUpgrade ? $t('settings.billingPage.confirmUpgradeTitle') : $t('settings.billingPage.confirmDowngradeTitle')"
      :description="pendingIsUpgrade
        ? $t('settings.billingPage.confirmUpgradeDescription', { plan: pendingPlanName })
        : $t('settings.billingPage.confirmDowngradeDescription', { plan: pendingPlanName })"
      :icon="pendingIsUpgrade ? 'i-lucide-arrow-up-circle' : 'i-lucide-arrow-down-circle'"
      :color="pendingIsUpgrade ? 'primary' : 'neutral'"
      :confirm-label="pendingIsUpgrade ? $t('settings.billingPage.confirmUpgrade') : $t('settings.billingPage.confirmDowngrade')"
      :loading="changingPlan"
      @confirm="onConfirmChangePlan"
    >
      <div class="space-y-2 rounded-lg border border-default bg-elevated p-4">
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.currentPlan') }}</span>
          <UBadge :color="planBadgeColor" variant="subtle" size="sm">{{ planLabel }}</UBadge>
        </div>
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.newPlan') }}</span>
          <UBadge color="primary" variant="subtle" size="sm">{{ pendingPlanName }}</UBadge>
        </div>
      </div>
      <p class="text-xs text-muted">
        {{ $t('settings.billingPage.prorateNote') }}
      </p>
    </SharedConfirmModal>

    <!-- Cancellation flow modal -->
    <SharedCancellationModal v-model:open="cancellationModalOpen" />

    <!-- Resume confirmation -->
    <SharedConfirmModal
      v-model:open="resumeModalOpen"
      :title="$t('settings.billingPage.resumeTitle')"
      :description="$t('settings.billingPage.resumeDescription')"
      icon="i-lucide-play-circle"
      color="primary"
      :confirm-label="$t('settings.billingPage.resumeConfirm')"
      :loading="resuming"
      @confirm="onResume"
    >
      <div class="space-y-2 rounded-lg border border-default bg-elevated p-4">
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.currentPlan') }}</span>
          <UBadge :color="planBadgeColor" variant="subtle" size="sm">{{ planLabel }}</UBadge>
        </div>
        <div v-if="billingStore.subscription?.currentPeriodEnd" class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.nextBilling') }}</span>
          <span class="text-default">{{ formatDate(billingStore.subscription.currentPeriodEnd) }}</span>
        </div>
      </div>
    </SharedConfirmModal>
  </div>
</template>
