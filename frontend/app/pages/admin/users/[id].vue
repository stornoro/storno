<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const D = useAdminDates()
const route = useRoute()
const toast = useToast()
const authStore = useAuthStore()

const userId = computed(() => String(route.params.id))
const user = ref<any>(null)
const loading = ref(true)
const loadError = ref('')
const busy = ref(false)

useHead({ title: () => user.value?.email || $t('admin.userFile.title') })

async function load() {
  loadError.value = ''
  try {
    const { get } = useApi()
    user.value = await get<any>(`/v1/admin/users/${userId.value}`)
  } catch (e) {
    user.value = null
    loadError.value = adminApiError(e, $t('admin.userFile.notFound'))
  } finally {
    loading.value = false
  }
}

onMounted(load)

const isSelf = computed(() => user.value?.id === authStore.user?.id)
const isSuperAdmin = computed(() => (user.value?.roles ?? []).includes('ROLE_SUPER_ADMIN'))
// The backend refuses security actions and impersonation on another super admin (403).
const canAct = computed(() => isSelf.value || !isSuperAdmin.value)
const canImpersonate = computed(() => !isSelf.value && !isSuperAdmin.value && !user.value?.deletedAt)
const jwtMinutes = computed(() => Math.max(1, Math.round((user.value?.jwtTtlSeconds ?? 0) / 60)))

// Typed as any[] so the table cells see `any` rows instead of `unknown`.
const apiTokens = computed<any[]>(() => user.value?.apiTokens ?? [])
const oauthClients = computed<any[]>(() => user.value?.oauthClients ?? [])
const anafTokens = computed<any[]>(() => user.value?.anafTokens ?? [])
const recentLogins = computed<any[]>(() => user.value?.recentLogins ?? [])
const recentAuditLogs = computed<any[]>(() => user.value?.recentAuditLogs ?? [])

const orgNames = computed<Record<string, string>>(() => Object.fromEntries(
  (user.value?.organizations ?? []).map((o: any) => [o.id, o.name]),
))

function roleLabels(roles: string[]): string {
  return roles.filter(r => r !== 'ROLE_USER').map(r => r.replace('ROLE_', '')).join(', ') || 'USER'
}

function signInMethodLabel(m: string): string {
  return $t(`admin.userFile.methods.${m}`)
}

function apiTokenState(tk: any): { label: string, color: 'success' | 'error' | 'neutral' } {
  if (tk.revokedAt) return { label: $t('admin.userFile.revoked'), color: 'neutral' }
  if (D.isPast(tk.expiresAt)) return { label: $t('admin.userFile.expired'), color: 'error' }
  return { label: $t('common.active'), color: 'success' }
}

function isImpersonatedAudit(row: any): boolean {
  return !!row.changes && typeof row.changes === 'object' && !!row.changes._impersonatedBy
}

function shortEntity(type: string | null): string {
  if (!type) return '-'
  const idx = type.lastIndexOf('\\')
  return idx >= 0 ? type.substring(idx + 1) : type
}

// ── Account actions (no confirmation, same as the user list) ────────────

async function runSimple(path: string, success: string) {
  busy.value = true
  try {
    const { post } = useApi()
    const res = await post<any>(`/v1/admin/users/${userId.value}/${path}`)
    toast.add({ title: res?.message || success, color: 'success' })
  } catch (e) {
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  } finally {
    busy.value = false
    await load()
  }
}

async function impersonate() {
  const ok = await authStore.startImpersonation(userId.value)
  if (ok) {
    toast.add({ title: $t('admin.impersonationStarted', { name: user.value?.fullName || user.value?.email }), color: 'success' })
    navigateTo('/dashboard')
  } else {
    toast.add({ title: $t('error.generic'), color: 'error' })
  }
}

// ── Security actions, each behind a confirmation ───────────────────────

type SecurityAction = 'reset2fa' | 'revokeSessions' | 'revokeApiToken' | 'sendPasswordReset'
const pending = ref<{ kind: SecurityAction, token?: any } | null>(null)
const alsoPasskeys = ref(false)

const confirmOpen = computed({
  get: () => !!pending.value,
  set: (v: boolean) => { if (!v && !busy.value) pending.value = null },
})

function ask(kind: SecurityAction, token?: any) {
  alsoPasskeys.value = false
  pending.value = { kind, token }
}

const confirmText = computed(() => {
  const p = pending.value
  const u = user.value
  if (!p || !u) return { title: '', body: [] as string[], button: '' }
  switch (p.kind) {
    case 'reset2fa':
      return {
        title: $t('admin.userFile.reset2fa.title'),
        body: [
          $t('admin.userFile.reset2fa.body', { codes: u.security.backupCodesRemaining }),
          alsoPasskeys.value
            ? $t('admin.userFile.reset2fa.passkeysRemoved', { n: u.security.passkeyCount })
            : $t('admin.userFile.reset2fa.passkeysKept', { n: u.security.passkeyCount }),
        ],
        button: $t('admin.userFile.reset2fa.confirm'),
      }
    case 'revokeSessions':
      return {
        title: $t('admin.userFile.revokeSessions.title'),
        body: [
          $t('admin.userFile.revokeSessions.body', { n: u.activeRefreshTokens }),
          $t('admin.userFile.revokeSessions.jwtNote', { minutes: jwtMinutes.value }),
        ],
        button: $t('admin.userFile.revokeSessions.confirm'),
      }
    case 'revokeApiToken':
      return {
        title: $t('admin.userFile.revokeApiToken.title'),
        body: [$t('admin.userFile.revokeApiToken.body', { name: p.token?.name || '-', prefix: p.token?.tokenPrefix || '' })],
        button: $t('admin.userFile.revokeApiToken.confirm'),
      }
    case 'sendPasswordReset':
      return {
        title: $t('admin.userFile.sendPasswordReset.title'),
        body: [$t('admin.userFile.sendPasswordReset.body', { email: u.email })],
        button: $t('admin.userFile.sendPasswordReset.confirm'),
      }
    default:
      return { title: '', body: [] as string[], button: '' }
  }
})

async function confirmAction() {
  const p = pending.value
  if (!p) return
  busy.value = true
  const { post } = useApi()
  try {
    if (p.kind === 'reset2fa') {
      const r = await post<any>(`/v1/admin/users/${userId.value}/reset-2fa`, alsoPasskeys.value ? { passkeys: true } : {})
      toast.add({
        title: $t('admin.userFile.reset2fa.done'),
        description: $t('admin.userFile.reset2fa.doneDetail', {
          codes: r.backupCodesRemoved,
          removed: r.passkeysRemoved,
          remaining: r.passkeysRemaining,
        }),
        color: 'success',
      })
    } else if (p.kind === 'revokeSessions') {
      const r = await post<any>(`/v1/admin/users/${userId.value}/revoke-sessions`)
      toast.add({
        title: $t('admin.userFile.revokeSessions.done', { n: r.refreshTokensRevoked }),
        description: $t('admin.userFile.revokeSessions.doneDetail', {
          time: D.dateTime(r.issuedJwtsValidUntil),
          minutes: Math.max(1, Math.round(r.jwtTtlSeconds / 60)),
        }),
        color: 'success',
        duration: 10000,
      })
    } else if (p.kind === 'revokeApiToken') {
      const r = await post<any>(`/v1/admin/users/${userId.value}/api-tokens/${p.token.id}/revoke`)
      toast.add({
        title: r.alreadyRevoked ? $t('admin.userFile.revokeApiToken.already') : $t('admin.userFile.revokeApiToken.done'),
        color: 'success',
      })
    } else if (p.kind === 'sendPasswordReset') {
      await post<any>(`/v1/admin/users/${userId.value}/send-password-reset`)
      toast.add({ title: $t('admin.userFile.sendPasswordReset.done', { email: user.value?.email }), color: 'success' })
    }
    pending.value = null
  } catch (e) {
    const fallback = adminApiStatus(e) === 403 ? $t('admin.userFile.forbidden') : $t('error.generic')
    toast.add({ title: adminApiError(e, fallback), color: 'error' })
    pending.value = null
  } finally {
    busy.value = false
    await load()
  }
}

const apiTokenColumns = [
  { id: 'name', header: $t('common.name') },
  { id: 'scopes', header: $t('admin.userFile.scopes') },
  { id: 'lastUsedAt', header: $t('admin.userFile.lastUsed') },
  { id: 'expiresAt', header: $t('admin.userFile.expires') },
  { id: 'state', header: $t('common.status') },
  { id: 'actions', header: '' },
]
const oauthColumns = [
  { id: 'name', header: $t('common.name') },
  { id: 'clientId', header: 'Client ID' },
  { id: 'scopes', header: $t('admin.userFile.scopes') },
  { id: 'state', header: $t('common.status') },
  { id: 'createdAt', header: $t('common.createdAt') },
]
const anafColumns = [
  { id: 'label', header: $t('admin.userFile.label') },
  { id: 'expireAt', header: $t('admin.userFile.expires') },
  { id: 'lastUsedAt', header: $t('admin.userFile.lastUsed') },
  { id: 'cifs', header: $t('admin.userFile.validatedCifs') },
]
const loginColumns = [
  { id: 'at', header: $t('admin.userFile.when') },
  { id: 'ip', header: 'IP' },
  { id: 'device', header: $t('admin.userFile.device') },
]
const auditColumns = [
  { id: 'createdAt', header: $t('admin.userFile.when') },
  { id: 'action', header: $t('admin.auditAction') },
  { id: 'entity', header: $t('admin.auditEntityType') },
  { id: 'source', header: $t('admin.auditSource.label') },
  { id: 'ip', header: 'IP' },
]
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="user?.email ?? $t('admin.userFile.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <UButton icon="i-lucide-refresh-cw" variant="ghost" size="sm" :loading="loading" @click="load">
            {{ $t('common.refresh') }}
          </UButton>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div class="flex items-center gap-3 mb-6 shrink-0">
        <UButton icon="i-lucide-arrow-left" variant="ghost" to="/admin/users" :aria-label="$t('admin.users')" />
        <h1 class="text-2xl font-bold">{{ $t('admin.userFile.title') }}</h1>
      </div>

      <div v-if="loading && !user" class="flex justify-center py-12">
        <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl" />
      </div>

      <div v-else-if="!user" class="text-center py-12 text-muted">{{ loadError }}</div>

      <div v-else class="space-y-6">
        <UAlert
          v-if="isSuperAdmin && !isSelf"
          color="neutral"
          variant="subtle"
          icon="i-lucide-shield"
          :title="$t('admin.userFile.superAdminNote')"
        />
        <UAlert
          v-if="user.deletedAt"
          color="error"
          variant="subtle"
          icon="i-lucide-trash-2"
          :title="$t('admin.userFile.deletedNote', { date: D.dateTime(user.deletedAt) })"
        />

        <!-- Identity and state -->
        <UCard>
          <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
              <div class="flex items-center gap-2 min-w-0">
                <h3 class="font-semibold truncate select-text">{{ user.email }}</h3>
                <UBadge :color="user.active ? 'success' : 'error'" variant="subtle" size="sm">
                  {{ user.active ? $t('common.active') : $t('common.inactive') }}
                </UBadge>
                <UBadge :color="user.emailVerified ? 'success' : 'warning'" variant="subtle" size="sm">
                  {{ user.emailVerified ? $t('admin.userList.verified') : $t('admin.unverified') }}
                </UBadge>
              </div>
              <div class="flex flex-wrap items-center gap-2">
                <UButton
                  size="sm"
                  variant="soft"
                  :color="user.active ? 'error' : 'success'"
                  :icon="user.active ? 'i-lucide-user-x' : 'i-lucide-user-check'"
                  :disabled="busy"
                  @click="runSimple('toggle-active', '')"
                >
                  {{ user.active ? $t('admin.deactivateUser') : $t('admin.activateUser') }}
                </UButton>
                <template v-if="!user.emailVerified">
                  <UButton size="sm" variant="soft" icon="i-lucide-mail-check" :disabled="busy" @click="runSimple('verify-email', $t('admin.emailVerifiedSuccess'))">
                    {{ $t('admin.verifyEmailManually') }}
                  </UButton>
                  <UButton size="sm" variant="soft" icon="i-lucide-send" :disabled="busy" @click="runSimple('resend-confirmation', $t('admin.confirmationSentSuccess'))">
                    {{ $t('admin.resendConfirmationEmail') }}
                  </UButton>
                </template>
                <UButton v-if="canImpersonate" size="sm" variant="soft" color="warning" icon="i-lucide-eye" @click="impersonate">
                  {{ $t('admin.impersonateUser') }}
                </UButton>
              </div>
            </div>
          </template>
          <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4 text-sm">
            <div><dt class="text-muted">{{ $t('common.name') }}</dt><dd class="font-medium">{{ user.fullName || '-' }}</dd></div>
            <div><dt class="text-muted">{{ $t('admin.userFile.phone') }}</dt><dd class="font-medium select-text">{{ user.phone || '-' }}</dd></div>
            <div><dt class="text-muted">{{ $t('admin.roles') }}</dt><dd class="font-medium">{{ roleLabels(user.roles) }}</dd></div>
            <div><dt class="text-muted">{{ $t('common.createdAt') }}</dt><dd class="font-medium">{{ D.dateTime(user.createdAt) }}</dd></div>
            <div><dt class="text-muted">{{ $t('admin.lastLogin') }}</dt><dd class="font-medium">{{ user.lastConnectedAt ? D.dateTime(user.lastConnectedAt) : $t('admin.neverLoggedIn') }}</dd></div>
            <div><dt class="text-muted">{{ $t('admin.userFile.locale') }}</dt><dd class="font-medium">{{ user.locale || '-' }} · {{ user.timezone || '-' }}</dd></div>
            <div><dt class="text-muted">ID</dt><dd class="font-mono text-xs break-all select-text">{{ user.id }}</dd></div>
          </dl>
        </UCard>

        <!-- Organizations and companies -->
        <UCard>
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.userFile.organizations') }} ({{ user.organizations.length }})</h3>
          </template>
          <p v-if="!user.organizations.length" class="text-sm text-muted">{{ $t('admin.userFile.noOrganizations') }}</p>
          <ul v-else class="divide-y divide-default text-sm">
            <li v-for="o in user.organizations" :key="o.id" class="py-2.5 flex flex-wrap items-center gap-x-3 gap-y-1">
              <NuxtLink :to="`/admin/organizations/${o.id}`" class="font-medium text-primary hover:underline">{{ o.name }}</NuxtLink>
              <UBadge :color="adminPlanColor(o.plan)" variant="subtle" size="xs">{{ o.plan }}</UBadge>
              <span class="text-muted">{{ o.role }}</span>
              <UBadge v-if="o.subscriptionStatus" :color="adminSubscriptionColor(o.subscriptionStatus)" variant="subtle" size="xs">{{ o.subscriptionStatus }}</UBadge>
              <span v-if="o.trialEndsAt" class="text-xs" :class="D.isPast(o.trialEndsAt) ? 'text-muted' : 'text-info'">
                {{ $t(D.isPast(o.trialEndsAt) ? 'admin.userFile.trialEnded' : 'admin.userFile.trialUntil', { date: D.date(o.trialEndsAt) }) }}
              </span>
              <UBadge v-if="!o.membershipActive" color="warning" variant="subtle" size="xs">{{ $t('admin.userFile.membershipInactive') }}</UBadge>
              <UBadge v-if="!o.organizationActive" color="error" variant="subtle" size="xs">{{ $t('admin.suspended') }}</UBadge>
              <span class="ml-auto text-xs text-muted">{{ $t('admin.userFile.joined', { date: D.date(o.joinedAt) }) }}</span>
            </li>
          </ul>

          <template v-if="user.companies.length">
            <h4 class="font-semibold text-sm mt-5 mb-2">{{ $t('admin.userFile.companies') }} ({{ user.companies.length }})</h4>
            <ul class="divide-y divide-default text-sm">
              <li v-for="c in user.companies" :key="c.id" class="py-2 flex flex-wrap items-center gap-3">
                <span class="font-medium">{{ c.name }}</span>
                <span class="font-mono text-xs text-muted select-text">{{ c.cif }}</span>
                <span class="ml-auto text-xs text-muted">{{ orgNames[c.organizationId] || '' }}</span>
              </li>
            </ul>
          </template>
        </UCard>

        <!-- Security -->
        <UCard>
          <template #header>
            <div class="flex flex-wrap items-center justify-between gap-2">
              <h3 class="font-semibold">{{ $t('admin.userFile.security') }}</h3>
              <div v-if="canAct" class="flex flex-wrap items-center gap-2">
                <UButton size="sm" variant="soft" icon="i-lucide-key-round" :disabled="busy" @click="ask('sendPasswordReset')">
                  {{ $t('admin.userFile.sendPasswordReset.title') }}
                </UButton>
                <UButton size="sm" variant="soft" color="warning" icon="i-lucide-shield-off" :disabled="busy" @click="ask('reset2fa')">
                  {{ $t('admin.userFile.reset2fa.title') }}
                </UButton>
                <UButton size="sm" variant="soft" color="error" icon="i-lucide-log-out" :disabled="busy" @click="ask('revokeSessions')">
                  {{ $t('admin.userFile.revokeSessions.title') }}
                </UButton>
              </div>
            </div>
          </template>
          <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 text-sm">
            <div>
              <dt class="text-muted">2FA</dt>
              <dd>
                <UBadge :color="user.security.twoFactorEnabled ? 'success' : 'neutral'" variant="subtle" size="sm">
                  {{ user.security.twoFactorEnabled ? $t('admin.userFile.on') : $t('admin.userFile.off') }}
                </UBadge>
                <span v-if="user.security.totpLastUsedAt" class="block text-xs text-muted mt-1">
                  {{ $t('admin.userFile.totpLastUsed', { date: D.dateTime(user.security.totpLastUsedAt) }) }}
                </span>
              </dd>
            </div>
            <div>
              <dt class="text-muted">{{ $t('admin.userFile.backupCodes') }}</dt>
              <dd class="font-medium" :class="user.security.twoFactorEnabled && user.security.backupCodesRemaining === 0 ? 'text-warning' : ''">
                {{ user.security.backupCodesRemaining }}
              </dd>
            </div>
            <div>
              <dt class="text-muted">{{ $t('admin.userFile.signInMethods') }}</dt>
              <dd class="flex flex-wrap gap-1 mt-0.5">
                <UBadge v-for="m in user.security.signInMethods" :key="m" color="neutral" variant="outline" size="xs">{{ signInMethodLabel(m) }}</UBadge>
                <span v-if="!user.security.signInMethods.length" class="text-muted">-</span>
              </dd>
            </div>
            <div>
              <dt class="text-muted">{{ $t('admin.userFile.activeSessions') }}</dt>
              <dd class="font-medium">{{ user.activeRefreshTokens }}</dd>
            </div>
          </dl>

          <h4 class="font-semibold text-sm mt-5 mb-2">{{ $t('admin.userFile.passkeys') }} ({{ user.security.passkeyCount }})</h4>
          <p v-if="!user.security.passkeys.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <ul v-else class="divide-y divide-default text-sm">
            <li v-for="p in user.security.passkeys" :key="p.id" class="py-2 flex flex-wrap items-center gap-3">
              <span class="font-medium">{{ p.name || $t('admin.userFile.unnamed') }}</span>
              <span class="text-xs text-muted">{{ $t('admin.userFile.createdOn', { date: D.date(p.createdAt) }) }}</span>
              <span class="ml-auto text-xs text-muted">{{ $t('admin.userFile.lastUsed') }}: {{ D.dateTime(p.lastUsedAt) }}</span>
            </li>
          </ul>

          <h4 class="font-semibold text-sm mt-5 mb-2">{{ $t('admin.userFile.devices') }} ({{ user.devices.length }})</h4>
          <p v-if="!user.devices.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <ul v-else class="divide-y divide-default text-sm">
            <li v-for="d in user.devices" :key="d.id" class="py-2 flex flex-wrap items-center gap-3">
              <UBadge color="neutral" variant="subtle" size="xs">{{ d.platform }}</UBadge>
              <span class="text-xs text-muted">{{ $t('admin.userFile.createdOn', { date: D.date(d.createdAt) }) }}</span>
              <UBadge v-if="!d.hasPushToken" color="warning" variant="subtle" size="xs">{{ $t('admin.userFile.noPushToken') }}</UBadge>
              <span class="ml-auto text-xs text-muted">{{ $t('admin.userFile.lastSeen') }}: {{ D.dateTime(d.lastSeenAt) }}</span>
            </li>
          </ul>
        </UCard>

        <!-- API keys -->
        <UCard>
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.userFile.apiTokens') }} ({{ user.apiTokens.length }})</h3>
          </template>
          <p v-if="!user.apiTokens.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <UTable v-else :data="apiTokens" :columns="apiTokenColumns" :ui="{ td: 'align-top' }">
            <template #name-cell="{ row }">
              <div class="font-medium">{{ row.original.name || '-' }}</div>
              <div class="font-mono text-xs text-muted select-text">{{ row.original.tokenPrefix }}…</div>
              <div v-if="row.original.organizationId" class="text-xs text-dimmed">{{ orgNames[row.original.organizationId] || '' }}</div>
            </template>
            <template #scopes-cell="{ row }">
              <div class="flex flex-wrap gap-1 max-w-72">
                <UBadge v-for="s in row.original.scopes" :key="s" color="neutral" variant="outline" size="xs">{{ s }}</UBadge>
              </div>
            </template>
            <template #lastUsedAt-cell="{ row }">
              <span class="text-sm text-muted" :title="D.dateTime(row.original.lastUsedAt)">{{ row.original.lastUsedAt ? D.relative(row.original.lastUsedAt) : $t('admin.userFile.never') }}</span>
            </template>
            <template #expiresAt-cell="{ row }">
              <span class="text-sm" :class="D.isPast(row.original.expiresAt) ? 'text-error' : 'text-muted'">{{ row.original.expiresAt ? D.date(row.original.expiresAt) : $t('admin.userFile.noExpiry') }}</span>
            </template>
            <template #state-cell="{ row }">
              <UBadge :color="apiTokenState(row.original).color" variant="subtle" size="sm">{{ apiTokenState(row.original).label }}</UBadge>
              <div v-if="row.original.revokedAt" class="text-xs text-muted">{{ D.date(row.original.revokedAt) }}</div>
            </template>
            <template #actions-cell="{ row }">
              <UButton
                v-if="canAct && !row.original.revokedAt"
                size="xs"
                variant="soft"
                color="error"
                :disabled="busy"
                @click="ask('revokeApiToken', row.original)"
              >
                {{ $t('admin.userFile.revokeApiToken.short') }}
              </UButton>
            </template>
          </UTable>
        </UCard>

        <!-- OAuth clients -->
        <UCard>
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.userFile.oauthClients') }} ({{ user.oauthClients.length }})</h3>
          </template>
          <p v-if="!user.oauthClients.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <UTable v-else :data="oauthClients" :columns="oauthColumns" :ui="{ td: 'align-top' }">
            <template #name-cell="{ row }">
              <div class="font-medium">{{ row.original.name }}</div>
              <div class="text-xs text-muted">
                {{ row.original.clientType }}
                <template v-if="row.original.organizationId"> · {{ orgNames[row.original.organizationId] || '' }}</template>
              </div>
              <UBadge v-if="row.original.createdByThisUser" color="neutral" variant="outline" size="xs" class="mt-1">{{ $t('admin.userFile.createdByUser') }}</UBadge>
            </template>
            <template #clientId-cell="{ row }">
              <span class="font-mono text-xs select-text break-all">{{ row.original.clientId }}</span>
            </template>
            <template #scopes-cell="{ row }">
              <div class="flex flex-wrap gap-1 max-w-72">
                <UBadge v-for="s in row.original.scopes" :key="s" color="neutral" variant="outline" size="xs">{{ s }}</UBadge>
              </div>
            </template>
            <template #state-cell="{ row }">
              <UBadge v-if="row.original.revokedAt" color="neutral" variant="subtle" size="sm">{{ $t('admin.userFile.revoked') }}</UBadge>
              <UBadge v-else :color="row.original.isActive ? 'success' : 'neutral'" variant="subtle" size="sm">
                {{ row.original.isActive ? $t('common.active') : $t('common.inactive') }}
              </UBadge>
            </template>
            <template #createdAt-cell="{ row }">
              <span class="text-sm text-muted">{{ D.date(row.original.createdAt) }}</span>
            </template>
          </UTable>
        </UCard>

        <!-- ANAF tokens -->
        <UCard>
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.userFile.anafTokens') }} ({{ user.anafTokens.length }})</h3>
          </template>
          <p v-if="!user.anafTokens.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <UTable v-else :data="anafTokens" :columns="anafColumns" :ui="{ td: 'align-top' }">
            <template #label-cell="{ row }">
              <span class="font-medium">{{ row.original.label || $t('admin.userFile.unnamed') }}</span>
              <UBadge v-if="row.original.exclusive" color="neutral" variant="outline" size="xs" class="ml-1">{{ $t('admin.health.anaf.exclusive') }}</UBadge>
            </template>
            <template #expireAt-cell="{ row }">
              <span class="text-sm">{{ D.date(row.original.expireAt) }}</span>
              <UBadge v-if="row.original.expired" color="error" variant="subtle" size="xs" class="ml-1">{{ $t('admin.userFile.expired') }}</UBadge>
            </template>
            <template #lastUsedAt-cell="{ row }">
              <span class="text-sm text-muted">{{ row.original.lastUsedAt ? D.dateTime(row.original.lastUsedAt) : $t('admin.userFile.never') }}</span>
            </template>
            <template #cifs-cell="{ row }">
              <span class="font-mono text-xs select-text whitespace-normal">{{ row.original.validatedCifs.length ? row.original.validatedCifs.join(', ') : '-' }}</span>
            </template>
          </UTable>
        </UCard>

        <!-- Recent logins -->
        <UCard>
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.userFile.recentLogins') }}</h3>
          </template>
          <p v-if="!user.recentLogins.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <UTable v-else :data="recentLogins" :columns="loginColumns">
            <template #at-cell="{ row }">
              <span class="text-sm">{{ D.dateTime(row.original.at) }}</span>
            </template>
            <template #ip-cell="{ row }">
              <span class="font-mono text-xs select-text">{{ row.original.ipAddress || '-' }}</span>
            </template>
            <template #device-cell="{ row }">
              <span class="text-xs text-muted whitespace-normal wrap-anywhere">{{ row.original.device || '-' }}</span>
            </template>
          </UTable>
        </UCard>

        <!-- Recent audit rows -->
        <UCard>
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.userFile.recentAudit') }}</h3>
          </template>
          <p v-if="!user.recentAuditLogs.length" class="text-sm text-muted">{{ $t('admin.userFile.none') }}</p>
          <UTable v-else :data="recentAuditLogs" :columns="auditColumns" :ui="{ td: 'align-top' }">
            <template #createdAt-cell="{ row }">
              <span class="text-sm whitespace-nowrap">{{ D.dateTime(row.original.createdAt) }}</span>
            </template>
            <template #action-cell="{ row }">
              <div class="flex flex-col items-start gap-1">
                <UBadge color="neutral" variant="subtle" size="sm">{{ row.original.action }}</UBadge>
                <UBadge v-if="isImpersonatedAudit(row.original)" color="warning" variant="subtle" size="xs" icon="i-lucide-eye">
                  {{ $t('admin.userFile.impersonatedAudit') }}
                </UBadge>
              </div>
            </template>
            <template #entity-cell="{ row }">
              <div class="text-sm">{{ shortEntity(row.original.entityType) }}</div>
              <div class="font-mono text-xs text-muted truncate max-w-48 select-text">{{ row.original.entityId }}</div>
              <details v-if="row.original.changes && Object.keys(row.original.changes).length" class="mt-1">
                <summary class="text-xs text-primary cursor-pointer">{{ $t('admin.auditChanges') }}</summary>
                <pre class="text-xs bg-elevated p-2 rounded mt-1 max-w-xl max-h-64 overflow-auto whitespace-pre-wrap wrap-anywhere">{{ JSON.stringify(row.original.changes, null, 2) }}</pre>
              </details>
            </template>
            <template #source-cell="{ row }">
              <AdminAuditSourceBadge :source="row.original.source" />
            </template>
            <template #ip-cell="{ row }">
              <span class="font-mono text-xs select-text">{{ row.original.ipAddress || '-' }}</span>
            </template>
          </UTable>
        </UCard>
      </div>

      <UModal v-model:open="confirmOpen" :title="confirmText.title">
        <template #body>
          <div class="space-y-3 text-sm">
            <p v-for="(line, i) in confirmText.body" :key="i">{{ line }}</p>
            <UCheckbox
              v-if="pending?.kind === 'reset2fa' && user?.security.passkeyCount > 0"
              v-model="alsoPasskeys"
              :label="$t('admin.userFile.reset2fa.alsoPasskeys', { n: user.security.passkeyCount })"
            />
          </div>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2 w-full">
            <UButton variant="outline" :disabled="busy" @click="pending = null">{{ $t('common.cancel') }}</UButton>
            <UButton
              :color="pending?.kind === 'sendPasswordReset' ? 'primary' : 'error'"
              :loading="busy"
              @click="confirmAction"
            >
              {{ confirmText.button }}
            </UButton>
          </div>
        </template>
      </UModal>
    </template>
  </UDashboardPanel>
</template>
