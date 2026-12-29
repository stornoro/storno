<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="org?.name ?? $t('admin.organizationDetail')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
    <div class="flex items-center gap-3 mb-6">
      <UButton icon="i-lucide-arrow-left" variant="ghost" to="/admin/organizations" />
      <h1 class="text-2xl font-bold">{{ $t('admin.organizationDetail') }}</h1>
    </div>

    <div v-if="loading && !org" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl" />
    </div>

    <div v-else-if="org" class="space-y-6">
      <!-- Organization Info -->
      <UCard>
        <template #header>
          <div class="flex items-center justify-between">
            <h3 class="font-semibold">{{ org.name }}</h3>
            <div class="flex items-center gap-2">
              <UBadge :color="org.isActive ? 'success' : 'error'" variant="subtle">
                {{ org.isActive ? $t('common.active') : $t('admin.suspended') }}
              </UBadge>
              <UButton
                :color="org.isActive ? 'error' : 'success'"
                variant="soft"
                size="sm"
                :loading="toggling"
                @click="toggleActive"
              >
                {{ org.isActive ? $t('admin.suspendOrg') : $t('admin.reactivateOrg') }}
              </UButton>
            </div>
          </div>
        </template>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 text-sm">
          <div>
            <span class="text-muted">Slug</span>
            <p class="font-medium">{{ org.slug }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgList.owner') }}</span>
            <p class="font-medium select-text">{{ org.ownerEmail ?? '-' }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('common.createdAt') }}</span>
            <p class="font-medium">{{ D.date(org.createdAt) }}</p>
          </div>
        </div>
      </UCard>

      <!-- Usage -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.orgDetail.usage') }}</h3>
        </template>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6 text-sm">
          <div v-for="u in usageRows" :key="u.key">
            <div class="flex items-center justify-between mb-1.5">
              <span class="text-muted">{{ u.label }}</span>
              <span class="tabular-nums font-medium">
                {{ u.used }} / {{ u.unlimited ? $t('plan.unlimited') : u.limit }}
              </span>
            </div>
            <UProgress v-if="u.percentage !== null" :model-value="u.percentage" :color="u.percentage >= 100 ? 'error' : u.percentage >= 80 ? 'warning' : 'primary'" size="sm" />
          </div>
        </div>
      </UCard>

      <!-- Subscription Info -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.subscription') }}</h3>
        </template>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 text-sm">
          <div>
            <span class="text-muted">Plan</span>
            <p class="flex flex-wrap items-center gap-1.5">
              <UBadge :color="adminPlanColor(org.plan)" variant="subtle">{{ org.plan }}</UBadge>
              <template v-if="org.effectivePlan && org.effectivePlan !== org.plan">
                <span class="text-muted">→</span>
                <UBadge :color="adminPlanColor(org.effectivePlan)" variant="outline">{{ org.effectivePlan }}</UBadge>
              </template>
            </p>
            <p v-if="org.effectivePlan && org.effectivePlan !== org.plan" class="text-xs text-warning mt-1">
              {{ $t('admin.orgDetail.effectivePlanDiffers', { plan: org.effectivePlan }) }}
            </p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.subscriptionStatus') }}</span>
            <p class="flex flex-wrap items-center gap-1.5">
              <UBadge v-if="org.subscriptionStatus" :color="adminSubscriptionColor(org.subscriptionStatus)" variant="subtle">{{ org.subscriptionStatus }}</UBadge>
              <span v-else class="font-medium">-</span>
              <UBadge v-if="org.earlyAdopterDiscount" color="info" variant="subtle" size="sm">{{ $t('admin.orgDetail.earlyAdopter') }}</UBadge>
            </p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgDetail.billingInterval') }}</span>
            <p class="font-medium">{{ intervalLabel(org.billingInterval) }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.currentPeriodEnd') }}</span>
            <p class="font-medium">{{ org.currentPeriodEnd ? D.date(org.currentPeriodEnd) : '-' }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.cancelAtPeriodEnd') }}</span>
            <p class="font-medium" :class="org.cancelAtPeriodEnd ? 'text-warning' : ''">{{ org.cancelAtPeriodEnd ? $t('common.yes') : $t('common.no') }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgDetail.dunning') }}</span>
            <p v-if="org.dunning?.failedAt" class="font-medium text-error">
              {{ $t('admin.orgDetail.dunningFailed', { date: D.dateTime(org.dunning.failedAt), n: org.dunning.attemptsSent }) }}
            </p>
            <p v-else class="font-medium">{{ $t('admin.orgDetail.noDunning') }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.stripeCustomerId') }}</span>
            <p class="font-mono text-xs break-all select-text">{{ org.stripeCustomerId ?? '-' }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.stripeSubscriptionId') }}</span>
            <p class="font-mono text-xs break-all select-text">{{ org.stripeSubscriptionId ?? '-' }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.stripePriceId') }}</span>
            <p class="font-mono text-xs break-all select-text">{{ org.stripePriceId ?? '-' }}</p>
          </div>
        </div>
      </UCard>

      <!-- Plan Override -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.planOverride') }}</h3>
        </template>
        <UAlert
          v-if="org.stripeSubscriptionId"
          color="warning"
          variant="subtle"
          icon="i-lucide-triangle-alert"
          :title="$t('admin.orgDetail.warnings.stripe_managed')"
          class="mb-4"
        />
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
          <div>
            <label class="text-sm text-muted mb-1 block">{{ $t('admin.selectPlan') }}</label>
            <USelect v-model="form.plan" :items="planOptions" class="w-full" />
          </div>
          <div>
            <label class="text-sm text-muted mb-1 block">{{ $t('admin.maxUsers') }}</label>
            <p class="font-medium pt-2">{{ formatLimit(org.maxUsers) }}</p>
          </div>
          <div>
            <label class="text-sm text-muted mb-1 block">{{ $t('admin.maxCompanies') }}</label>
            <p class="font-medium pt-2">{{ formatLimit(org.maxCompanies) }}</p>
          </div>
        </div>
        <div class="mt-4 flex justify-end">
          <UButton :loading="saving" :disabled="!form.plan || form.plan === org.plan" @click="savePlan">
            {{ $t('admin.updatePlan') }}
          </UButton>
        </div>
      </UCard>

      <!-- Trial -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.orgDetail.trial') }}</h3>
        </template>
        <p class="text-sm mb-3">
          <template v-if="org.trialEndsAt">
            {{ $t(D.isPast(org.trialEndsAt) ? 'admin.userFile.trialEnded' : 'admin.userFile.trialUntil', { date: D.dateTime(org.trialEndsAt) }) }}
          </template>
          <span v-else class="text-muted">{{ $t('admin.orgDetail.noTrial') }}</span>
        </p>
        <div class="flex flex-wrap items-end gap-3">
          <div>
            <label class="text-sm text-muted mb-1 block" for="trial-ends-at">{{ $t('admin.orgDetail.trialEndsAt') }}</label>
            <UInput id="trial-ends-at" v-model="form.trialEndsAt" type="date" :max="maxTrialDate" />
          </div>
          <UButton :loading="savingTrial" :disabled="!form.trialEndsAt" @click="saveTrial(form.trialEndsAt)">
            {{ $t('admin.orgDetail.extendTrial') }}
          </UButton>
          <UButton v-if="org.trialEndsAt" variant="outline" color="error" :loading="savingTrial" @click="saveTrial(null)">
            {{ $t('admin.orgDetail.clearTrial') }}
          </UButton>
        </div>
        <p class="text-xs text-muted mt-2">{{ $t('admin.orgDetail.trialHint') }}</p>
      </UCard>

      <!-- Document emails -->
      <UCard v-if="org.email" class="shrink-0">
        <template #header>
          <div class="flex items-center justify-between gap-3">
            <h3 class="font-semibold">{{ $t('admin.orgEmail.title') }}</h3>
            <div class="flex items-center gap-2">
              <UBadge :color="org.email.paused ? 'error' : 'success'" variant="subtle">
                {{ org.email.paused ? $t('admin.orgEmail.paused') : $t('admin.orgEmail.sending') }}
              </UBadge>
              <UButton
                :color="org.email.paused ? 'success' : 'error'"
                variant="soft"
                size="sm"
                :loading="savingEmailPause"
                @click="setEmailPaused(!org.email.paused)"
              >
                {{ org.email.paused ? $t('admin.orgEmail.resume') : $t('admin.orgEmail.pause') }}
              </UButton>
            </div>
          </div>
        </template>
        <UAlert
          v-if="org.email.paused"
          color="error"
          variant="subtle"
          icon="i-lucide-mail-x"
          :title="$t('admin.orgEmail.pausedSince', { date: D.dateTime(org.email.pausedAt) })"
          :description="org.email.pausedReason || undefined"
          class="mb-4"
        />
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 text-sm">
          <div>
            <span class="text-muted">{{ $t('admin.orgEmail.sentLast24h') }}</span>
            <p class="font-medium tabular-nums">{{ org.email.sentLast24h }} / {{ org.email.dailyLimit }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgEmail.planDefault') }}</span>
            <p class="font-medium tabular-nums">{{ org.email.planDailyLimit }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgEmail.ownSender') }}</span>
            <p class="font-medium">{{ org.email.ownSender ? $t('common.yes') : $t('common.no') }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgEmail.sentWindow', { days: org.email.reputation.windowDays }) }}</span>
            <p class="font-medium tabular-nums">{{ org.email.reputation.sent }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgEmail.bouncedWindow', { days: org.email.reputation.windowDays }) }}</span>
            <p class="font-medium tabular-nums">{{ org.email.reputation.bounced }}</p>
          </div>
          <div>
            <span class="text-muted">{{ $t('admin.orgEmail.complaintsWindow', { days: org.email.reputation.windowDays }) }}</span>
            <p class="font-medium tabular-nums">{{ org.email.reputation.complaints }}</p>
          </div>
        </div>
        <div class="mt-4 flex flex-wrap items-end gap-3">
          <div>
            <label class="text-sm text-muted mb-1 block" for="email-daily-limit">{{ $t('admin.orgEmail.override') }}</label>
            <UInput id="email-daily-limit" v-model="form.emailDailyLimit" type="number" min="1" :max="org.email.dailyLimitCeiling" />
          </div>
          <UButton :loading="savingEmailLimit" :disabled="!(Number(form.emailDailyLimit) >= 1)" @click="saveEmailLimit(Number(form.emailDailyLimit))">
            {{ $t('common.save') }}
          </UButton>
          <UButton v-if="org.email.dailyLimitOverride !== null" variant="outline" color="neutral" :loading="savingEmailLimit" @click="saveEmailLimit(null)">
            {{ $t('admin.orgEmail.clearOverride') }}
          </UButton>
        </div>
        <p class="text-xs text-muted mt-2">{{ $t('admin.orgEmail.overrideHint', { ceiling: org.email.dailyLimitCeiling }) }}</p>
        <p class="text-xs text-muted mt-1">{{ $t('admin.orgEmail.pauseHint') }}</p>
      </UCard>

      <!-- Members Table -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.membersList') }} ({{ org.members.length }})</h3>
        </template>
        <UTable :data="members" :columns="memberColumns">
          <template #email-cell="{ row }">
            <NuxtLink v-if="row.original.userId" :to="`/admin/users/${row.original.userId}`" class="text-primary hover:underline">
              {{ row.original.email }}
            </NuxtLink>
            <span v-else>{{ row.original.email }}</span>
          </template>
          <template #isActive-cell="{ row }">
            <UBadge :color="row.original.isActive ? 'success' : 'error'" variant="subtle" size="sm">
              {{ row.original.isActive ? $t('common.active') : $t('common.inactive') }}
            </UBadge>
          </template>
          <template #joinedAt-cell="{ row }">
            <span class="text-sm text-muted">{{ D.date(row.original.joinedAt) }}</span>
          </template>
        </UTable>
      </UCard>

      <!-- Companies Table -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.companiesList') }} ({{ org.companies.length }})</h3>
        </template>
        <UTable :data="companies" :columns="companyColumns">
          <template #createdAt-cell="{ row }">
            <span class="text-sm text-muted">{{ D.date(row.original.createdAt) }}</span>
          </template>
        </UTable>
      </UCard>

      <!-- Licence keys -->
      <UCard>
        <template #header>
          <h3 class="font-semibold">{{ $t('admin.orgDetail.licenseKeys') }} ({{ org.licenseKeys?.length ?? 0 }})</h3>
        </template>
        <p v-if="!org.licenseKeys?.length" class="text-sm text-muted">{{ $t('admin.orgDetail.noLicenseKeys') }}</p>
        <UTable v-else :data="licenseKeys" :columns="licenseColumns" :ui="{ td: 'align-top' }">
          <template #instance-cell="{ row }">
            <div class="font-medium">{{ row.original.instanceName || '-' }}</div>
            <div class="text-xs text-muted break-all select-text">{{ row.original.instanceUrl || '' }}</div>
          </template>
          <template #active-cell="{ row }">
            <UBadge :color="row.original.active ? 'success' : 'neutral'" variant="subtle" size="sm">
              {{ row.original.active ? $t('common.active') : $t('common.inactive') }}
            </UBadge>
          </template>
          <template #plan-cell="{ row }">
            <UBadge :color="adminPlanColor(row.original.plan)" variant="subtle" size="sm">{{ row.original.plan }}</UBadge>
          </template>
          <template #lastValidatedAt-cell="{ row }">
            <span class="text-sm text-muted">{{ row.original.lastValidatedAt ? D.dateTime(row.original.lastValidatedAt) : $t('admin.userFile.never') }}</span>
          </template>
          <template #activatedAt-cell="{ row }">
            <span class="text-sm text-muted">{{ D.date(row.original.activatedAt) }}</span>
          </template>
          <template #createdAt-cell="{ row }">
            <span class="text-sm text-muted">{{ D.date(row.original.createdAt) }}</span>
          </template>
        </UTable>
      </UCard>
    </div>

    <div v-else class="text-center py-12 text-muted">
      {{ loadError || $t('common.noData') }}
    </div>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const D = useAdminDates()
const route = useRoute()
const toast = useToast()

const org = ref<any>(null)
const loading = ref(true)
const loadError = ref('')
const saving = ref(false)
const savingTrial = ref(false)
const toggling = ref(false)
const savingEmailLimit = ref(false)
const savingEmailPause = ref(false)

const form = reactive({
  plan: undefined as string | undefined,
  trialEndsAt: '',
  emailDailyLimit: '' as string | number,
})

const planOptions = [
  { label: 'Freemium', value: 'freemium' },
  { label: 'Starter', value: 'starter' },
  { label: 'Professional', value: 'professional' },
  { label: 'Business', value: 'business' },
]

// The backend refuses trial dates more than a year ahead.
const maxTrialDate = computed(() => {
  const d = new Date()
  d.setFullYear(d.getFullYear() + 1)
  return toDateInput(d)
})

const memberColumns = [
  { accessorKey: 'email', header: $t('admin.memberEmail') },
  { accessorKey: 'fullName', header: $t('common.name') },
  { accessorKey: 'role', header: $t('admin.memberRole') },
  { accessorKey: 'isActive', header: $t('common.status') },
  { accessorKey: 'joinedAt', header: $t('admin.memberJoinedAt') },
]

const companyColumns = [
  { accessorKey: 'name', header: $t('admin.companyName') },
  { accessorKey: 'cif', header: $t('admin.companyCif') },
  { accessorKey: 'city', header: $t('common.city') },
  { accessorKey: 'createdAt', header: $t('common.createdAt') },
]

const licenseColumns = [
  { id: 'instance', header: $t('admin.orgDetail.instance') },
  { id: 'active', header: $t('common.status') },
  { id: 'plan', header: 'Plan' },
  { id: 'lastValidatedAt', header: $t('admin.orgDetail.lastValidated') },
  { id: 'activatedAt', header: $t('admin.orgDetail.activatedAt') },
  { id: 'createdAt', header: $t('common.createdAt') },
]

// Typed as any[] so the table cells see `any` rows instead of `unknown`.
const members = computed<any[]>(() => org.value?.members ?? [])
const companies = computed<any[]>(() => org.value?.companies ?? [])
const licenseKeys = computed<any[]>(() => org.value?.licenseKeys ?? [])

const usageRows = computed(() => {
  const u = org.value?.usage
  if (!u) return []
  return [
    { key: 'invoices', label: $t('admin.orgDetail.usageInvoices'), ...u.invoices },
    { key: 'companies', label: $t('admin.orgDetail.usageCompanies'), ...u.companies },
    { key: 'users', label: $t('admin.orgDetail.usageUsers'), ...u.users },
  ].map(r => ({
    key: r.key,
    label: r.label,
    used: r.used as number,
    limit: r.limit as number,
    unlimited: adminIsUnlimited(r.limit),
    percentage: (r.percentage ?? null) as number | null,
  }))
})

function toDateInput(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0')
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

function intervalLabel(interval: string | null): string {
  if (interval === 'month') return $t('admin.orgDetail.intervalMonth')
  if (interval === 'year') return $t('admin.orgDetail.intervalYear')
  return $t('admin.orgDetail.intervalUnknown')
}

function formatLimit(value: number | null | undefined): string {
  if (value == null) return '-'
  return adminIsUnlimited(value) ? $t('plan.unlimited') : String(value)
}

function showWarnings(warnings: string[] | undefined) {
  for (const w of warnings ?? []) {
    if (w === 'stripe_managed' || w === 'plan_not_effective') {
      toast.add({ title: $t(`admin.orgDetail.warnings.${w}`), color: 'warning', duration: 10000 })
    }
  }
}

async function load() {
  loadError.value = ''
  try {
    const { get } = useApi()
    org.value = await get<any>(`/v1/admin/organizations/${route.params.id}`)
    form.plan = org.value.plan
    form.trialEndsAt = org.value.trialEndsAt ? toDateInput(new Date(org.value.trialEndsAt)) : ''
    form.emailDailyLimit = org.value.email?.dailyLimitOverride ?? ''
  } catch (e) {
    org.value = null
    loadError.value = adminApiError(e, $t('common.noData'))
  } finally {
    loading.value = false
  }
}

async function savePlan() {
  saving.value = true
  const { patch } = useApi()
  try {
    const result = await patch<any>(`/v1/admin/organizations/${route.params.id}`, { plan: form.plan })
    toast.add({ title: $t('admin.planUpdated'), color: 'success' })
    showWarnings(result.warnings)
    await load()
  } catch (e) {
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  } finally {
    saving.value = false
  }
}

async function saveTrial(value: string | null) {
  savingTrial.value = true
  const { patch } = useApi()
  try {
    const result = await patch<any>(`/v1/admin/organizations/${route.params.id}`, { trialEndsAt: value })
    toast.add({ title: value ? $t('admin.orgDetail.trialSaved') : $t('admin.orgDetail.trialCleared'), color: 'success' })
    showWarnings((result.warnings ?? []).filter((w: string) => w !== 'stripe_managed'))
    await load()
  } catch (e) {
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  } finally {
    savingTrial.value = false
  }
}

async function saveEmailLimit(value: number | null) {
  savingEmailLimit.value = true
  const { patch } = useApi()
  try {
    await patch<any>(`/v1/admin/organizations/${route.params.id}`, { emailDailyLimit: value })
    toast.add({ title: $t('admin.orgEmail.limitSaved'), color: 'success' })
    await load()
  } catch (e) {
    // Above the ceiling the server answers 400 EMAIL_OWN_SENDER_REQUIRED and explains why.
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  } finally {
    savingEmailLimit.value = false
  }
}

async function setEmailPaused(paused: boolean) {
  savingEmailPause.value = true
  const { patch } = useApi()
  try {
    await patch<any>(`/v1/admin/organizations/${route.params.id}`, { emailSendingPaused: paused })
    toast.add({ title: paused ? $t('admin.orgEmail.pausedToast') : $t('admin.orgEmail.resumedToast'), color: 'success' })
    await load()
  } catch (e) {
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  } finally {
    savingEmailPause.value = false
  }
}

async function toggleActive() {
  toggling.value = true
  const { post } = useApi()
  try {
    const result = await post<any>(`/v1/admin/organizations/${route.params.id}/toggle-active`)
    org.value.isActive = result.isActive
    toast.add({
      title: result.isActive ? $t('admin.orgReactivated') : $t('admin.orgSuspended'),
      color: 'success',
    })
  } catch {
    toast.add({ title: $t('error.generic'), color: 'error' })
  } finally {
    toggling.value = false
  }
}

onMounted(load)
</script>
