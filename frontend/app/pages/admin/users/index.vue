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
    <UPageHeader :title="$t('admin.users')" :description="$t('admin.usersDescription')" />

    <div class="flex items-center gap-3 mb-6">
      <UButton icon="i-lucide-arrow-left" variant="ghost" to="/admin" />
      <h1 class="text-2xl font-bold">{{ $t('admin.users') }}</h1>
    </div>

    <UDashboardToolbar class="mb-4">
      <template #left>
        <USelect v-model="q.active" :items="activeOptions" class="w-40" :aria-label="$t('admin.userList.filterActive')" />
        <USelect v-model="q.verified" :items="verifiedOptions" class="w-44" :aria-label="$t('admin.userList.filterVerified')" />
        <USelect v-model="q.role" :items="roleOptions" class="w-44" :aria-label="$t('admin.userList.filterRole')" />
      </template>
      <template #right>
        <UInput v-model="q.search" :placeholder="$t('common.search')" icon="i-lucide-search" class="w-64" />
        <UButton icon="i-lucide-download" variant="outline" :loading="exporting" @click="exportCsv">
          {{ $t('admin.userList.exportCsv') }}
        </UButton>
      </template>
    </UDashboardToolbar>

    <UTable :data="users" :columns="columns" :loading="loading" :ui="{ td: 'align-top' }">
      <template #email-header>
        <AdminSortHeader :label="$t('common.email')" field="email" :sort="q.sort" :order="q.order" @sort="setSort" />
      </template>
      <template #lastConnectedAt-header>
        <AdminSortHeader :label="$t('admin.lastLogin')" field="lastConnectedAt" :sort="q.sort" :order="q.order" @sort="setSort" />
      </template>
      <template #createdAt-header>
        <AdminSortHeader :label="$t('common.createdAt')" field="createdAt" :sort="q.sort" :order="q.order" @sort="setSort" />
      </template>

      <template #email-cell="{ row }">
        <NuxtLink :to="`/admin/users/${row.original.id}`" class="text-primary hover:underline font-medium">
          {{ row.original.email }}
        </NuxtLink>
      </template>

      <template #organizations-cell="{ row }">
        <div v-if="row.original.organizations?.length" class="flex flex-col gap-1">
          <div v-for="o in row.original.organizations" :key="o.id" class="flex items-center gap-1.5">
            <NuxtLink :to="`/admin/organizations/${o.id}`" class="text-sm hover:underline truncate max-w-48">{{ o.name }}</NuxtLink>
            <UBadge :color="adminPlanColor(o.plan)" variant="subtle" size="xs">{{ o.plan }}</UBadge>
          </div>
        </div>
        <span v-else class="text-sm text-muted">-</span>
      </template>

      <template #active-cell="{ row }">
        <UBadge :color="row.original.active ? 'success' : 'error'" variant="subtle" size="sm">
          {{ row.original.active ? $t('common.active') : $t('common.inactive') }}
        </UBadge>
      </template>

      <template #emailVerified-cell="{ row }">
        <UBadge :color="row.original.emailVerified ? 'success' : 'warning'" variant="subtle" size="sm">
          {{ row.original.emailVerified ? $t('common.valid') : $t('admin.unverified') }}
        </UBadge>
      </template>

      <template #roles-cell="{ row }">
        <span class="text-xs">{{ formatRoles(row.original.roles) }}</span>
      </template>

      <template #createdAt-cell="{ row }">
        <span class="text-sm text-muted">{{ formatDate(row.original.createdAt) }}</span>
      </template>

      <template #lastConnectedAt-cell="{ row }">
        <span
          class="text-sm"
          :class="row.original.lastConnectedAt ? 'text-muted' : 'text-(--ui-text-dimmed) italic'"
          :title="row.original.lastConnectedAt ?? ''"
        >
          {{ formatLastLogin(row.original.lastConnectedAt) }}
        </span>
      </template>

      <template #actions-cell="{ row }">
        <UDropdownMenu :items="getActions(row.original)">
          <UButton icon="i-lucide-ellipsis-vertical" variant="ghost" size="sm" />
        </UDropdownMenu>
      </template>
    </UTable>

    <div v-if="!loading && !users.length" class="text-center py-8 text-muted">
      {{ loadError || $t('common.noData') }}
    </div>

    <div class="flex items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
      <span class="text-sm text-muted">
        {{ $t('common.showing') }} {{ users.length }} {{ $t('common.of') }} {{ total }}
      </span>
      <UPagination v-model:page="q.page" :total="total" :items-per-page="limit" />
    </div>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const toast = useToast()
const authStore = useAuthStore()

const q = useAdminQueryState(
  { search: '', active: 'all', verified: 'all', role: 'all', sort: 'createdAt', order: 'desc', page: 1 },
  {
    active: ['all', '0', '1'],
    verified: ['all', '0', '1'],
    role: ['all', 'super_admin'],
    sort: ['createdAt', 'lastConnectedAt', 'email'],
    order: ['asc', 'desc'],
  },
)

const users = ref<any[]>([])
const loading = ref(true)
const loadError = ref('')
const total = ref(0)
const limit = PAGINATION.DEFAULT_LIMIT
const exporting = ref(false)
let requestId = 0

const columns = [
  { accessorKey: 'email', header: $t('common.email') },
  { accessorKey: 'fullName', header: $t('common.name') },
  { accessorKey: 'organizations', header: $t('admin.userList.organizations') },
  { accessorKey: 'roles', header: $t('admin.roles') },
  { accessorKey: 'emailVerified', header: 'Email' },
  { accessorKey: 'active', header: $t('common.status') },
  { accessorKey: 'lastConnectedAt', header: $t('admin.lastLogin') },
  { accessorKey: 'createdAt', header: $t('common.createdAt') },
  { accessorKey: 'actions', header: $t('common.actions') },
]

const activeOptions = computed(() => [
  { label: $t('admin.userList.activeAll'), value: 'all' },
  { label: $t('common.active'), value: '1' },
  { label: $t('common.inactive'), value: '0' },
])

const verifiedOptions = computed(() => [
  { label: $t('admin.userList.verifiedAll'), value: 'all' },
  { label: $t('admin.userList.verified'), value: '1' },
  { label: $t('admin.unverified'), value: '0' },
])

const roleOptions = computed(() => [
  { label: $t('admin.userList.roleAll'), value: 'all' },
  { label: $t('admin.userList.superAdmins'), value: 'super_admin' },
])

// Filters and sort shared by the list and the CSV export.
function filterParams(): Record<string, string> {
  const params: Record<string, string> = { sort: q.sort, order: q.order }
  if (q.search.trim()) params.search = q.search.trim()
  if (q.active !== 'all') params.active = q.active
  if (q.verified !== 'all') params.verified = q.verified
  if (q.role !== 'all') params.role = q.role
  return params
}

async function fetchUsers() {
  const id = ++requestId
  loading.value = true
  loadError.value = ''
  try {
    const { get } = useApi()
    const data = await get<any>('/v1/admin/users', { ...filterParams(), page: q.page, limit })
    if (id !== requestId) return
    users.value = data.data || []
    total.value = data.total || 0
  } catch (e) {
    if (id !== requestId) return
    users.value = []
    total.value = 0
    loadError.value = adminApiError(e, $t('error.generic'))
  } finally {
    if (id === requestId) loading.value = false
  }
}

function resetAndFetch() {
  if (q.page !== 1) q.page = 1
  else fetchUsers()
}

const onSearchInput = useDebounceFn(resetAndFetch, 300)
watch(() => q.search, () => onSearchInput())
watch(() => [q.active, q.verified, q.role, q.sort, q.order], resetAndFetch)
watch(() => q.page, fetchUsers)

function setSort(field: string, order: 'asc' | 'desc') {
  q.sort = field
  q.order = order
}

async function exportCsv() {
  exporting.value = true
  try {
    const { apiFetch } = useApi()
    const blob = await apiFetch<Blob>('/v1/admin/users/export', {
      method: 'GET',
      params: filterParams(),
      responseType: 'blob',
    })
    adminDownloadBlob(blob, `users-${new Date().toISOString().slice(0, 10)}.csv`)
  } catch {
    toast.add({ title: $t('admin.userList.exportFailed'), color: 'error' })
  } finally {
    exporting.value = false
  }
}

function formatRoles(roles: string[]): string {
  return roles
    .filter(r => r !== 'ROLE_USER' && r !== 'ROLE_API')
    .map(r => r.replace('ROLE_', ''))
    .join(', ') || 'User'
}

function formatDate(iso: string | null): string {
  if (!iso) return '-'
  return new Date(iso).toLocaleDateString(intlLocale)
}

/**
 * Last login is more useful as a relative hint ("3 days ago") for recent
 * activity and as an absolute date for older logins. Below ~24h we render
 * "today" / "yesterday" so admins can spot suspicious churn at a glance.
 */
function formatLastLogin(iso: string | null): string {
  if (!iso) return $t('admin.neverLoggedIn')
  const then = new Date(iso).getTime()
  const now = Date.now()
  const minutes = Math.round((now - then) / 60000)

  if (minutes < 1) return $t('admin.justNow')
  if (minutes < 60) return $t('admin.minutesAgo', { n: minutes })
  const hours = Math.round(minutes / 60)
  if (hours < 24) return $t('admin.hoursAgo', { n: hours })
  const days = Math.round(hours / 24)
  if (days < 7) return $t('admin.daysAgo', { n: days })
  return new Date(iso).toLocaleDateString(intlLocale)
}

function getActions(user: any) {
  const items: any[] = []

  items.push({
    label: $t('admin.userFile.open'),
    icon: 'i-lucide-id-card',
    onSelect: () => navigateTo(`/admin/users/${user.id}`),
  })

  items.push({
    label: user.active ? $t('admin.deactivateUser') : $t('admin.activateUser'),
    icon: user.active ? 'i-lucide-user-x' : 'i-lucide-user-check',
    onSelect: () => toggleActive(user),
  })

  if (!user.emailVerified) {
    items.push({
      label: $t('admin.verifyEmailManually'),
      icon: 'i-lucide-mail-check',
      onSelect: () => verifyEmail(user),
    })
    items.push({
      label: $t('admin.resendConfirmationEmail'),
      icon: 'i-lucide-send',
      onSelect: () => resendConfirmation(user),
    })
  }

  // Impersonate — only if not self and not another super admin
  const isSelf = user.id === authStore.user?.id
  const isTargetSuperAdmin = user.roles?.includes('ROLE_SUPER_ADMIN')
  if (!isSelf && !isTargetSuperAdmin) {
    items.push({
      label: $t('admin.impersonateUser'),
      icon: 'i-lucide-eye',
      onSelect: () => impersonateUser(user),
    })
  }

  return [items]
}

async function toggleActive(user: any) {
  const { post } = useApi()
  try {
    const result = await post<any>(`/v1/admin/users/${user.id}/toggle-active`)
    user.active = result.active
    toast.add({ title: result.message, color: 'success' })
  } catch {
    toast.add({ title: $t('error.generic'), color: 'error' })
  }
}

async function verifyEmail(user: any) {
  const { post } = useApi()
  try {
    await post(`/v1/admin/users/${user.id}/verify-email`)
    user.emailVerified = true
    toast.add({ title: $t('admin.emailVerifiedSuccess'), color: 'success' })
  } catch {
    toast.add({ title: $t('error.generic'), color: 'error' })
  }
}

async function resendConfirmation(user: any) {
  const { post } = useApi()
  try {
    await post(`/v1/admin/users/${user.id}/resend-confirmation`)
    toast.add({ title: $t('admin.confirmationSentSuccess'), color: 'success' })
  } catch {
    toast.add({ title: $t('error.generic'), color: 'error' })
  }
}

async function impersonateUser(user: any) {
  const success = await authStore.startImpersonation(user.id)
  if (success) {
    toast.add({ title: $t('admin.impersonationStarted', { name: user.fullName || user.email }), color: 'success' })
    navigateTo('/dashboard')
  }
  else {
    toast.add({ title: $t('error.generic'), color: 'error' })
  }
}

onMounted(() => fetchUsers())
</script>
