<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar>
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
    <UPageHeader :title="$t('admin.organizations')" :description="$t('admin.organizationsDescription')" />

    <div class="flex items-center gap-3 mb-6">
      <UButton icon="i-lucide-arrow-left" variant="ghost" to="/admin" />
      <h1 class="text-2xl font-bold">{{ $t('admin.organizations') }}</h1>
    </div>

    <UDashboardToolbar class="mb-4">
      <template #left>
        <USelect v-model="q.plan" :items="planOptions" class="w-40" :aria-label="$t('admin.orgList.filterPlan')" />
        <USelect v-model="q.status" :items="statusOptions" class="w-48" :aria-label="$t('admin.orgList.filterStatus')" />
        <USelect v-model="q.active" :items="activeOptions" class="w-40" :aria-label="$t('admin.orgList.filterActive')" />
        <USelect v-model="q.trial" :items="trialOptions" class="w-40" :aria-label="$t('admin.orgList.filterTrial')" />
      </template>
      <template #right>
        <UInput v-model="q.search" :placeholder="$t('common.search')" icon="i-lucide-search" class="w-64" />
      </template>
    </UDashboardToolbar>

    <UTable :data="organizations" :columns="columns" :loading="loading" :ui="{ td: 'align-top' }">
      <template #name-header>
        <AdminSortHeader :label="$t('common.name')" field="name" :sort="q.sort" :order="q.order" @sort="setSort" />
      </template>
      <template #createdAt-header>
        <AdminSortHeader :label="$t('common.createdAt')" field="createdAt" :sort="q.sort" :order="q.order" @sort="setSort" />
      </template>

      <template #name-cell="{ row }">
        <NuxtLink :to="`/admin/organizations/${row.original.id}`" class="text-primary hover:underline font-medium">
          {{ row.original.name }}
        </NuxtLink>
        <div v-if="row.original.trialEndsAt && !D.isPast(row.original.trialEndsAt)" class="text-xs text-info">
          {{ $t('admin.userFile.trialUntil', { date: D.date(row.original.trialEndsAt) }) }}
        </div>
      </template>

      <template #ownerEmail-cell="{ row }">
        <span class="text-sm text-muted select-text">{{ row.original.ownerEmail || '-' }}</span>
      </template>

      <template #plan-cell="{ row }">
        <UBadge :color="adminPlanColor(row.original.plan)" variant="subtle" size="sm">
          {{ row.original.plan }}
        </UBadge>
        <div
          v-if="row.original.effectivePlan && row.original.effectivePlan !== row.original.plan"
          class="text-xs text-warning mt-0.5"
          :title="$t('admin.orgDetail.effectivePlanHint')"
        >
          {{ $t('admin.orgList.effective', { plan: row.original.effectivePlan }) }}
        </div>
      </template>

      <template #invoiceUsage-cell="{ row }">
        <span class="text-sm tabular-nums" :class="usageClass(row.original.invoiceUsage)">
          {{ row.original.invoiceUsage.used }}
          <span class="text-muted">/ {{ adminIsUnlimited(row.original.invoiceUsage.limit) ? '∞' : row.original.invoiceUsage.limit }}</span>
        </span>
      </template>

      <template #subscriptionStatus-cell="{ row }">
        <div class="flex flex-wrap items-center gap-1">
          <UBadge v-if="row.original.subscriptionStatus" :color="adminSubscriptionColor(row.original.subscriptionStatus)" variant="subtle" size="sm">
            {{ row.original.subscriptionStatus }}
          </UBadge>
          <span v-else class="text-sm text-muted">-</span>
          <UTooltip v-if="row.original.dunningFailedAt" :text="$t('admin.orgList.paymentFailedAt', { date: D.dateTime(row.original.dunningFailedAt) })">
            <UBadge color="error" variant="subtle" size="xs" icon="i-lucide-credit-card">{{ $t('admin.orgList.paymentFailed') }}</UBadge>
          </UTooltip>
          <UBadge v-if="row.original.cancelAtPeriodEnd" color="warning" variant="subtle" size="xs">{{ $t('admin.orgList.canceling') }}</UBadge>
        </div>
      </template>

      <template #isActive-cell="{ row }">
        <UBadge :color="row.original.isActive ? 'success' : 'error'" variant="subtle" size="sm">
          {{ row.original.isActive ? $t('common.active') : $t('admin.suspended') }}
        </UBadge>
      </template>

      <template #createdAt-cell="{ row }">
        <span class="text-sm text-muted">{{ D.date(row.original.createdAt) }}</span>
      </template>

      <template #actions-cell="{ row }">
        <UDropdownMenu :items="getActions(row.original)">
          <UButton icon="i-lucide-ellipsis-vertical" variant="ghost" size="sm" />
        </UDropdownMenu>
      </template>
    </UTable>

    <div v-if="!loading && !organizations.length" class="text-center py-8 text-muted">
      {{ loadError || $t('common.noData') }}
    </div>

    <div class="flex items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
      <span class="text-sm text-muted">
        {{ $t('common.showing') }} {{ organizations.length }} {{ $t('common.of') }} {{ total }}
      </span>
      <UPagination v-model:page="q.page" :total="total" :items-per-page="limit" />
    </div>

    <!-- Suspend / Reactivate confirmation modal -->
    <UModal v-model:open="confirmModalOpen">
      <template #header>
        <h3 class="font-semibold">
          {{ selectedOrg?.isActive ? $t('admin.suspendOrg') : $t('admin.reactivateOrg') }}
        </h3>
      </template>
      <template #body>
        <p class="text-muted">
          {{ selectedOrg?.isActive ? $t('admin.confirmSuspend') : $t('admin.confirmReactivate') }}
        </p>
        <p class="mt-2 font-medium">{{ selectedOrg?.name }}</p>
      </template>
      <template #footer>
        <div class="flex justify-end gap-2">
          <UButton variant="outline" @click="confirmModalOpen = false">{{ $t('common.cancel') }}</UButton>
          <UButton
            :color="selectedOrg?.isActive ? 'error' : 'success'"
            :loading="toggling"
            @click="confirmToggleActive"
          >
            {{ selectedOrg?.isActive ? $t('admin.suspendOrg') : $t('admin.reactivateOrg') }}
          </UButton>
        </div>
      </template>
    </UModal>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const D = useAdminDates()
const toast = useToast()

const SUBSCRIPTION_STATUSES = ['active', 'trialing', 'past_due', 'unpaid', 'canceled', 'incomplete', 'incomplete_expired', 'paused'] as const

const q = useAdminQueryState(
  { search: '', plan: 'all', status: 'all', active: 'all', trial: 'all', sort: 'createdAt', order: 'desc', page: 1 },
  {
    plan: ['all', ...ADMIN_SETTABLE_PLANS],
    status: ['all', 'none', ...SUBSCRIPTION_STATUSES],
    active: ['all', '0', '1'],
    trial: ['all', 'active', 'expired'],
    sort: ['createdAt', 'name'],
    order: ['asc', 'desc'],
  },
)

const organizations = ref<any[]>([])
const loading = ref(true)
const loadError = ref('')
const total = ref(0)
const limit = PAGINATION.DEFAULT_LIMIT
const confirmModalOpen = ref(false)
const selectedOrg = ref<any>(null)
const toggling = ref(false)
let requestId = 0

const columns = [
  { accessorKey: 'name', header: $t('common.name') },
  { accessorKey: 'ownerEmail', header: $t('admin.orgList.owner') },
  { accessorKey: 'plan', header: 'Plan' },
  { accessorKey: 'invoiceUsage', header: $t('admin.orgList.invoicesThisMonth') },
  { accessorKey: 'subscriptionStatus', header: $t('admin.subscriptionStatus') },
  { accessorKey: 'companyCount', header: $t('admin.companies') },
  { accessorKey: 'memberCount', header: $t('admin.members') },
  { accessorKey: 'isActive', header: $t('common.status') },
  { accessorKey: 'createdAt', header: $t('common.createdAt') },
  { accessorKey: 'actions', header: $t('common.actions') },
]

const planOptions = computed(() => [
  { label: $t('admin.orgList.planAll'), value: 'all' },
  ...ADMIN_SETTABLE_PLANS.map(p => ({ label: p, value: p })),
])

const statusOptions = computed(() => [
  { label: $t('admin.orgList.statusAll'), value: 'all' },
  { label: $t('admin.orgList.statusNone'), value: 'none' },
  ...SUBSCRIPTION_STATUSES.map(s => ({ label: s, value: s })),
])

const activeOptions = computed(() => [
  { label: $t('admin.orgList.activeAll'), value: 'all' },
  { label: $t('common.active'), value: '1' },
  { label: $t('admin.suspended'), value: '0' },
])

const trialOptions = computed(() => [
  { label: $t('admin.orgList.trialAll'), value: 'all' },
  { label: $t('admin.orgList.trialActive'), value: 'active' },
  { label: $t('admin.orgList.trialExpired'), value: 'expired' },
])

function usageClass(usage: { used: number, limit: number | null }): string {
  if (adminIsUnlimited(usage.limit)) return ''
  const ratio = usage.used / (usage.limit as number)
  if (ratio >= 1) return 'text-error font-medium'
  if (ratio >= 0.8) return 'text-warning'
  return ''
}

async function fetchOrgs() {
  const id = ++requestId
  loading.value = true
  loadError.value = ''
  try {
    const { get } = useApi()
    const params: Record<string, string | number> = { page: q.page, limit, sort: q.sort, order: q.order }
    if (q.search.trim()) params.search = q.search.trim()
    if (q.plan !== 'all') params.plan = q.plan
    if (q.status !== 'all') params.status = q.status
    if (q.active !== 'all') params.active = q.active
    if (q.trial !== 'all') params.trial = q.trial
    const data = await get<any>('/v1/admin/organizations', params)
    if (id !== requestId) return
    organizations.value = data.data || []
    total.value = data.total || 0
  } catch (e) {
    if (id !== requestId) return
    organizations.value = []
    total.value = 0
    loadError.value = adminApiError(e, $t('error.generic'))
  } finally {
    if (id === requestId) loading.value = false
  }
}

function resetAndFetch() {
  if (q.page !== 1) q.page = 1
  else fetchOrgs()
}

const onSearchInput = useDebounceFn(resetAndFetch, 300)
watch(() => q.search, () => onSearchInput())
watch(() => [q.plan, q.status, q.active, q.trial, q.sort, q.order], resetAndFetch)
watch(() => q.page, fetchOrgs)

function setSort(field: string, order: 'asc' | 'desc') {
  q.sort = field
  q.order = order
}

function getActions(org: any) {
  return [[
    {
      label: $t('admin.viewDetails'),
      icon: 'i-lucide-eye',
      onSelect: () => navigateTo(`/admin/organizations/${org.id}`),
    },
    {
      label: org.isActive ? $t('admin.suspendOrg') : $t('admin.reactivateOrg'),
      icon: org.isActive ? 'i-lucide-ban' : 'i-lucide-check-circle',
      onSelect: () => openToggleModal(org),
    },
  ]]
}

function openToggleModal(org: any) {
  selectedOrg.value = org
  confirmModalOpen.value = true
}

async function confirmToggleActive() {
  if (!selectedOrg.value) return
  toggling.value = true
  const { post } = useApi()
  try {
    const result = await post<any>(`/v1/admin/organizations/${selectedOrg.value.id}/toggle-active`)
    selectedOrg.value.isActive = result.isActive
    toast.add({
      title: result.isActive ? $t('admin.orgReactivated') : $t('admin.orgSuspended'),
      color: 'success',
    })
    confirmModalOpen.value = false
  } catch {
    toast.add({ title: $t('error.generic'), color: 'error' })
  } finally {
    toggling.value = false
  }
}

onMounted(() => fetchOrgs())
</script>
