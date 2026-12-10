<script setup lang="ts">
import type { AnafHealthDetail } from '~/composables/useAdminHealth'

const props = defineProps<{ days: number }>()
const companyId = defineModel<string | null>('companyId', { required: true })

const { t: $t } = useI18n()
const L = useAdminHealthLabels()
const authStore = useAuthStore()
const toast = useToast()

const detail = ref<AnafHealthDetail | null>(null)
const loading = ref(false)
const notFound = ref(false)
const impersonating = ref(false)
let requestId = 0

const ownerId = computed(() => detail.value?.organization.ownerId ?? null)
const canImpersonate = computed(() => !!ownerId.value && ownerId.value !== authStore.user?.id)

// The backend refuses another super admin (403); the toast says so.
async function impersonateOwner() {
  if (!ownerId.value) return
  impersonating.value = true
  const name = detail.value?.organization.ownerEmail ?? ''
  const ok = await authStore.startImpersonation(ownerId.value)
  impersonating.value = false
  if (ok) {
    toast.add({ title: $t('admin.impersonationStarted', { name }), color: 'success' })
    navigateTo('/dashboard')
  } else {
    toast.add({ title: $t('admin.health.detail.impersonateFailed'), color: 'error' })
  }
}

const open = computed({
  get: () => !!companyId.value,
  set: (v: boolean) => { if (!v) companyId.value = null },
})

async function load() {
  const id = companyId.value
  if (!id) return
  const req = ++requestId
  loading.value = true
  notFound.value = false
  try {
    const { get } = useApi()
    const data = await get<AnafHealthDetail>(`/v1/admin/health/anaf/${id}`, { days: props.days })
    if (req === requestId) detail.value = data
  } catch {
    if (req === requestId) {
      detail.value = null
      notFound.value = true
    }
  } finally {
    if (req === requestId) loading.value = false
  }
}

watch([companyId, () => props.days], () => {
  if (companyId.value) load()
  else detail.value = null
})

// A shared link can open with ?company= already set.
onMounted(load)

// One block per failing document kind, with the total from the row counters so a capped list
// says how many it leaves out.
const documentGroups = computed(() => {
  const d = detail.value
  if (!d) return []
  return [
    {
      key: 'invoices',
      title: $t('admin.health.detail.invoices'),
      total: d.invoices.rejected,
      items: d.documents.invoices.map(x => ({
        id: x.id,
        title: x.number || x.id,
        date: x.date,
        status: x.status,
        extra: x.anafStatus ? $t('admin.health.detail.anafStatus', { status: x.anafStatus }) : null,
        error: x.errorMessage,
        updatedAt: x.updatedAt,
      })),
    },
    {
      key: 'submissions',
      title: $t('admin.health.detail.submissions'),
      total: d.einvoiceSubmissions.failed,
      items: d.documents.einvoiceSubmissions.map(x => ({
        id: x.id,
        title: x.number || x.invoiceId,
        date: x.date,
        status: x.status,
        extra: x.provider ? $t('admin.health.detail.provider', { provider: x.provider }) : null,
        error: x.errorMessage,
        updatedAt: x.updatedAt,
      })),
    },
    {
      key: 'etransport',
      title: $t('admin.health.detail.etransport'),
      total: d.etransport.failed,
      items: d.documents.etransport.map(x => ({
        id: x.id,
        title: x.number || x.id,
        date: x.date,
        status: x.status,
        extra: x.uploadId ? $t('admin.health.detail.uploadId', { id: x.uploadId }) : null,
        error: x.errorMessage,
        updatedAt: x.updatedAt,
      })),
    },
    {
      key: 'declarations',
      title: $t('admin.health.detail.declarations'),
      total: d.declarations.failed,
      items: d.documents.declarations.map(x => ({
        id: x.id,
        title: x.number || x.type,
        date: x.date,
        status: x.status,
        extra: x.periodType,
        error: x.errorMessage,
        updatedAt: x.updatedAt,
      })),
    },
  ]
})
</script>

<template>
  <USlideover v-model:open="open" :ui="{ content: 'sm:max-w-2xl' }">
    <template #header>
      <div class="flex items-start justify-between gap-3 w-full">
        <div class="min-w-0">
          <h3 class="text-lg font-semibold truncate">{{ detail?.company.name || $t('admin.health.detail.title') }}</h3>
          <p v-if="detail" class="text-sm text-muted">
            <span class="font-mono select-text">{{ detail.company.cif }}</span>
            ·
            <NuxtLink :to="`/admin/organizations/${detail.organization.id}`" class="text-primary hover:underline">
              {{ detail.organization.name }}
            </NuxtLink>
            <template v-if="detail.organization.ownerEmail">
              ·
              <NuxtLink v-if="ownerId" :to="`/admin/users/${ownerId}`" class="text-primary hover:underline">{{ detail.organization.ownerEmail }}</NuxtLink>
              <span v-else class="select-text">{{ detail.organization.ownerEmail }}</span>
            </template>
          </p>
          <UButton
            v-if="canImpersonate"
            size="xs"
            variant="soft"
            color="warning"
            icon="i-lucide-eye"
            class="mt-2"
            :loading="impersonating"
            @click="impersonateOwner"
          >
            {{ $t('admin.health.detail.impersonateOwner') }}
          </UButton>
        </div>
        <div class="flex items-center gap-1 shrink-0">
          <UButton icon="i-lucide-refresh-cw" variant="ghost" size="sm" :loading="loading" :aria-label="$t('common.refresh')" @click="load" />
          <UButton icon="i-lucide-x" variant="ghost" size="sm" :aria-label="$t('common.close')" @click="open = false" />
        </div>
      </div>
    </template>

    <template #body>
      <div v-if="loading && !detail" class="flex justify-center py-12">
        <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl" />
      </div>

      <div v-else-if="notFound" class="text-center py-12 text-sm text-muted">
        {{ $t('admin.health.detail.notFound') }}
      </div>

      <div v-else-if="detail" class="space-y-6 text-sm">
        <div v-if="detail.problems.length" class="flex flex-wrap gap-1">
          <UBadge v-for="p in detail.problems" :key="p" :color="p === 'sync' ? 'warning' : 'error'" variant="subtle">
            {{ L.problemLabel(p) }}
          </UBadge>
        </div>

        <section>
          <h4 class="font-semibold mb-2">{{ $t('admin.health.detail.token') }}</h4>
          <p class="text-muted mb-2">
            {{ detail.token.exclusive ? $t('admin.health.detail.tokenModeExclusive') : $t('admin.health.detail.tokenModeShared') }}
          </p>
          <div v-if="!detail.token.candidates.length" class="text-muted">{{ $t('admin.health.detail.noTokens') }}</div>
          <ul v-else class="divide-y divide-default border border-default rounded-md">
            <li v-for="c in detail.token.candidates" :key="c.id" class="px-3 py-2 space-y-1">
              <div class="flex flex-wrap items-center gap-2">
                <UBadge :color="tokenStateColor(c.state)" variant="subtle" size="sm">{{ L.tokenStateLabel(c.state) }}</UBadge>
                <span class="font-medium">{{ c.label || $t('admin.health.detail.unnamedToken') }}</span>
                <span class="text-muted select-text">{{ c.userEmail }}</span>
              </div>
              <div class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
                <span>{{ $t('admin.health.detail.expires') }}: {{ L.dateTime(c.expireAt) }}</span>
                <span>{{ $t('admin.health.detail.lastUsed') }}: {{ L.dateTime(c.lastUsedAt) }}</span>
              </div>
              <div class="flex flex-wrap gap-1">
                <UBadge v-if="c.exclusive" color="neutral" variant="outline" size="xs">{{ $t('admin.health.anaf.exclusive') }}</UBadge>
                <UBadge v-if="!c.hasRefreshToken" color="warning" variant="subtle" size="xs">{{ $t('admin.health.detail.noRefreshToken') }}</UBadge>
                <UBadge v-if="!c.validatedForCif" color="warning" variant="subtle" size="xs">{{ $t('admin.health.detail.notValidatedForCif') }}</UBadge>
              </div>
            </li>
          </ul>
        </section>

        <section>
          <h4 class="font-semibold mb-2">{{ $t('admin.health.detail.sync') }}</h4>
          <p v-if="!detail.sync.enabled" class="text-muted">{{ $t('admin.health.anaf.syncOff') }}</p>
          <p v-else :class="detail.sync.stale ? 'text-warning' : 'text-muted'">
            {{ $t('admin.health.detail.lastSynced', { date: detail.sync.lastSyncedAt ? L.dateTime(detail.sync.lastSyncedAt) : $t('admin.health.anaf.neverSynced') }) }}
          </p>
        </section>

        <section v-if="detail.spv.accessError">
          <h4 class="font-semibold mb-2">{{ $t('admin.health.detail.spv') }}</h4>
          <p class="text-xs text-muted mb-1">{{ L.dateTime(detail.spv.accessErrorAt) }}</p>
          <AdminHealthErrorText :text="detail.spv.accessError" />
        </section>

        <section v-for="g in documentGroups" :key="g.key">
          <h4 class="font-semibold mb-2">
            {{ g.title }}
            <span class="text-muted font-normal">({{ g.total }})</span>
          </h4>
          <p v-if="!g.items.length" class="text-muted">{{ $t('admin.health.detail.noDocuments', { window: L.lastDays(detail.days) }) }}</p>
          <ul v-else class="space-y-3">
            <li v-for="item in g.items" :key="item.id" class="border border-default rounded-md px-3 py-2 space-y-1">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-medium select-text">{{ item.title }}</span>
                <UBadge color="error" variant="subtle" size="xs">{{ item.status }}</UBadge>
                <span v-if="item.extra" class="text-xs text-muted select-text">{{ item.extra }}</span>
                <span class="ml-auto text-xs text-muted" :title="$t('admin.health.detail.updatedAt')">{{ L.dateTime(item.updatedAt) }}</span>
              </div>
              <div v-if="item.date" class="text-xs text-muted">{{ $t('admin.health.detail.documentDate', { date: L.date(item.date) }) }}</div>
              <AdminHealthErrorText :text="item.error" />
            </li>
          </ul>
          <p v-if="g.total > g.items.length" class="text-xs text-muted mt-2">
            {{ $t('admin.health.detail.capped', { shown: g.items.length, total: g.total }) }}
          </p>
        </section>
      </div>
    </template>
  </USlideover>
</template>
