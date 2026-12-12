<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('efactura.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <template v-if="activeTab === 'sync'">
            <UButton
              v-if="showActivateSync"
              icon="i-lucide-power"
              color="warning"
              variant="soft"
              :loading="activatingSync"
              @click="activateSync"
            >
              {{ $t('efactura.activateSync') }}
            </UButton>
            <UButton icon="i-lucide-refresh-cw" :loading="syncing" :disabled="!syncStore.canSync" @click="triggerManualSync">
              {{ $t('efactura.syncNow') }}
            </UButton>
          </template>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <UTabs
        v-if="tabItems.length > 1"
        v-model="activeTab"
        :items="tabItems"
        variant="link"
        :content="false"
        class="w-full shrink-0"
      />

      <div v-if="activeTab === 'sync'" class="space-y-4 shrink-0">
      <!-- Sync progress with live stats -->
      <UCard v-if="syncStore.syncProgress">
        <div class="space-y-3">
          <div class="flex items-center justify-between">
            <h3 class="font-semibold">{{ $t('efactura.syncProgressTitle') }}</h3>
            <span class="text-sm text-muted">{{ syncStore.syncProgress.processed }} / {{ syncStore.syncProgress.total }}</span>
          </div>
          <UProgress
            :value="syncStore.syncProgress.processed"
            :max="syncStore.syncProgress.total"
            size="sm"
          />
          <div v-if="syncStore.syncProgress.stats" class="grid grid-cols-2 sm:grid-cols-4 gap-3 pt-1">
            <div class="text-center">
              <div class="text-lg font-bold">{{ syncStore.syncProgress.stats.newInvoices }}</div>
              <div class="text-xs text-muted">{{ $t('efactura.newInvoices') }}</div>
            </div>
            <div class="text-center">
              <div class="text-lg font-bold">{{ syncStore.syncProgress.stats.newClients }}</div>
              <div class="text-xs text-muted">{{ $t('efactura.newClients') }}</div>
            </div>
            <div class="text-center">
              <div class="text-lg font-bold">{{ syncStore.syncProgress.stats.skippedDuplicates }}</div>
              <div class="text-xs text-muted">{{ $t('efactura.skippedDuplicates') }}</div>
            </div>
            <div class="text-center">
              <div class="text-lg font-bold">{{ syncStore.syncProgress.stats.newProducts }}</div>
              <div class="text-xs text-muted">{{ $t('efactura.newProducts') }}</div>
            </div>
          </div>
        </div>
      </UCard>
      <!-- Persistent error banners -->
      <UAlert
        v-if="syncStore.lastSyncError"
        icon="i-lucide-alert-circle"
        color="error"
        :title="$t('efactura.syncError')"
        :description="syncStore.lastSyncError.message"
        close
        @update:open="syncStore.clearSyncError()"
      />
      <UAlert
        v-else-if="!syncStore.hasValidToken && syncStore.tokenError"
        icon="i-lucide-key-round"
        color="warning"
        :title="$t('efactura.tokenInvalid')"
        :description="syncStore.tokenError"
      />
      <div class="grid grid-cols-1 xl:grid-cols-2 gap-4">
        <!-- Company sync state -->
        <div class="rounded-lg border border-default bg-default overflow-hidden">
          <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-default">
            <span class="text-sm font-semibold text-highlighted">{{ $t('efactura.tabSync') }}</span>
            <USkeleton v-if="statusLoading" class="w-16 h-4" />
            <span
              v-else
              class="flex items-center gap-2 text-xs"
              :class="syncStore.isSyncEnabled ? 'text-success' : 'text-muted'"
            >
              <span
                class="size-2 rounded-full ring-4"
                :class="syncStore.isSyncEnabled ? 'bg-success ring-success/20' : 'bg-(--ui-text-dimmed) ring-(--ui-border)'"
              />
              {{ syncStore.isSyncEnabled ? $t('common.enabled') : $t('common.disabled') }}
            </span>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-3 divide-y sm:divide-y-0 sm:divide-x divide-default">
            <template v-if="statusLoading">
              <div v-for="i in 3" :key="i" class="p-4 space-y-2">
                <USkeleton class="w-24 h-3" />
                <USkeleton class="w-20 h-6" />
                <USkeleton class="w-28 h-3" />
              </div>
            </template>
            <template v-else>
              <div class="p-4 min-w-0">
                <div class="text-xs text-muted">{{ $t('efactura.lastSync') }}</div>
                <div class="mt-1.5 text-xl font-semibold tabular-nums text-highlighted">
                  {{ syncStore.lastSyncedAt ? formatDay(syncStore.lastSyncedAt) : $t('common.never') }}
                </div>
                <div v-if="syncStore.lastSyncedAt" class="mt-1 text-xs text-muted tabular-nums">
                  {{ formatTime(syncStore.lastSyncedAt) }}
                </div>
              </div>
              <div class="p-4 min-w-0">
                <div class="text-xs text-muted">{{ $t('efactura.nextSync') }}</div>
                <div class="mt-1.5 text-xl font-semibold tabular-nums" :class="nextSyncLabel ? 'text-highlighted' : 'text-muted'">
                  {{ nextSyncLabel || '—' }}
                </div>
                <div v-if="nextSyncLabel && syncIntervalLabel" class="mt-1 text-xs text-muted">
                  {{ $t('efactura.syncEvery', { interval: syncIntervalLabel }) }}
                </div>
              </div>
              <div class="p-4 min-w-0">
                <div class="text-xs text-muted">{{ $t('efactura.tokenStatus') }}</div>
                <div
                  class="mt-1.5 flex items-center gap-1.5 text-xl font-semibold"
                  :class="syncStore.hasValidToken ? 'text-highlighted' : 'text-error'"
                >
                  <UIcon
                    :name="syncStore.hasValidToken ? 'i-lucide-check' : 'i-lucide-x'"
                    class="size-5 shrink-0"
                    :class="syncStore.hasValidToken ? 'text-success' : 'text-error'"
                  />
                  {{ syncStore.hasValidToken ? $t('common.valid') : $t('common.invalid') }}
                </div>
                <div v-if="syncStore.hasValidToken" class="mt-1 text-xs text-muted">
                  {{ $t('efactura.tokenConnected') }}
                </div>
                <template v-else>
                  <p v-if="syncStore.tokenError" class="mt-1 text-xs text-error">
                    {{ syncStore.tokenError }}
                  </p>
                  <UButton
                    v-if="companyStore.currentCompanyId"
                    icon="i-lucide-link"
                    size="xs"
                    color="error"
                    variant="soft"
                    class="mt-2"
                    :to="`/companies/${companyStore.currentCompanyId}/anaf`"
                  >
                    {{ $t('companies.connectAnaf') }}
                  </UButton>
                </template>
              </div>
            </template>
          </div>
        </div>

        <!-- ANAF platform stats -->
        <EfacturaAnafStats />
      </div>

      <UCard v-if="syncStore.lastSyncResult">
        <template #header>
          <h3 class="font-semibold">{{ $t('efactura.lastSyncResult') }}</h3>
        </template>
        <div class="space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-sm text-muted">{{ $t('efactura.newInvoices') }}</span>
            <span class="font-medium">{{ syncStore.lastSyncResult.stats.newInvoices }}</span>
          </div>
          <div class="flex items-center justify-between">
            <span class="text-sm text-muted">{{ $t('efactura.newClients') }}</span>
            <span class="font-medium">{{ syncStore.lastSyncResult.stats.newClients }}</span>
          </div>
          <div class="flex items-center justify-between">
            <span class="text-sm text-muted">{{ $t('efactura.skippedDuplicates') }}</span>
            <span class="font-medium">{{ syncStore.lastSyncResult.stats.skippedDuplicates }}</span>
          </div>
          <div class="flex items-center justify-between">
            <span class="text-sm text-muted">{{ $t('efactura.newProducts') }}</span>
            <span class="font-medium">{{ syncStore.lastSyncResult.stats.newProducts }}</span>
          </div>
          <div v-if="syncStore.lastSyncHadErrors" class="flex items-center justify-between">
            <span class="text-sm text-error">{{ $t('efactura.errorsLabel') }}</span>
            <span class="font-medium text-error">{{ syncStore.lastSyncResult.stats.errors.length }}</span>
          </div>
        </div>
      </UCard>

      <UCard :ui="{ header: 'px-4 py-3 sm:px-4', body: 'p-0 sm:p-0' }">
        <template #header>
          <div class="flex items-center justify-between gap-2 flex-wrap">
            <div class="flex items-baseline gap-2">
              <h3 class="text-sm font-semibold text-highlighted">{{ $t('efactura.syncLog') }}</h3>
              <span v-if="syncStore.syncLogTotal" class="text-xs text-muted tabular-nums">
                {{ $t('efactura.logCount', { count: formatCount(syncStore.syncLogTotal) }) }}
              </span>
            </div>
            <div class="flex items-center gap-1.5 flex-wrap">
              <UInput
                v-model="syncStore.syncLogSearch"
                :placeholder="$t('common.search')"
                icon="i-lucide-search"
                size="sm"
                class="w-48"
                @update:model-value="onLogSearch"
              />

              <UPopover>
                <UButton
                  icon="i-lucide-filter"
                  color="neutral"
                  variant="outline"
                  size="sm"
                  :label="logFilterCount ? $t('suppliers.filters.title') + ' · ' + logFilterCount : $t('suppliers.filters.title')"
                />
                <template #content>
                  <div class="p-3 min-w-64 space-y-3">
                    <div>
                      <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('invoices.direction') }}</p>
                      <USelectMenu v-model="logDirectionSel" :items="logDirectionOptions" value-key="value" class="w-full" @update:model-value="onLogFilterChange" />
                    </div>
                    <div>
                      <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('common.status') }}</p>
                      <USelectMenu v-model="logStatusSel" :items="logStatusOptions" value-key="value" class="w-full" @update:model-value="onLogFilterChange" />
                    </div>
                    <div v-if="logFilterCount" class="pt-1 border-t border-default">
                      <UButton block variant="ghost" size="xs" icon="i-lucide-x" :label="$t('suppliers.filters.clear')" @click="clearLogFilters" />
                    </div>
                  </div>
                </template>
              </UPopover>

              <UButton variant="ghost" size="sm" icon="i-lucide-alert-circle" @click="openErrors">
                {{ $t('efactura.viewErrors') }}
              </UButton>
            </div>
          </div>
        </template>
        <div class="divide-y divide-default">
          <template v-if="syncStore.loading">
            <div v-for="i in 5" :key="i" class="flex items-center gap-3 px-4 py-3">
              <USkeleton class="size-8 rounded-md shrink-0" />
              <div class="flex-1 min-w-0 space-y-1.5">
                <USkeleton class="w-40 h-4" />
                <USkeleton class="w-56 h-3" />
              </div>
              <div class="shrink-0 space-y-1.5">
                <USkeleton class="w-24 h-4 ml-auto" />
                <USkeleton class="w-28 h-3" />
              </div>
            </div>
          </template>
          <template v-else>
            <NuxtLink
              v-for="entry in syncStore.syncLog"
              :key="entry.id"
              :to="`/invoices/${entry.id}`"
              class="flex items-center gap-3 px-4 py-3 hover:bg-elevated/50 transition-colors"
            >
              <div
                class="size-8 shrink-0 rounded-md flex items-center justify-center"
                :class="entry.direction === 'incoming' ? 'bg-info/10 text-info' : 'bg-success/10 text-success'"
                :title="entry.direction === 'incoming' ? $t('common.incoming') : $t('common.outgoing')"
              >
                <UIcon
                  :name="entry.direction === 'incoming' ? 'i-lucide-arrow-down-left' : 'i-lucide-arrow-up-right'"
                  class="size-4"
                />
              </div>
              <div class="flex-1 min-w-0">
                <div class="flex items-center gap-2 flex-wrap">
                  <span class="text-sm font-semibold text-highlighted">{{ entry.number }}</span>
                  <UBadge :color="statusColor(entry.status)" variant="subtle" size="sm" class="rounded-full">
                    {{ $t(`documentStatus.${entry.status}`) }}
                  </UBadge>
                </div>
                <div class="mt-0.5 text-sm text-muted truncate">
                  {{ entry.senderName || entry.receiverName }}
                </div>
              </div>
              <div class="shrink-0 text-right">
                <div class="text-sm font-semibold text-highlighted tabular-nums">
                  {{ formatMoney(entry.total, entry.currency) }}
                </div>
                <div class="mt-0.5 text-xs text-muted tabular-nums">
                  {{ formatDate(entry.syncedAt) }}
                </div>
              </div>
            </NuxtLink>
            <div v-if="syncStore.hasMoreLog" ref="scrollSentinel" class="flex justify-center py-4">
              <UButton variant="ghost" size="sm" :loading="syncStore.syncLogLoading" @click="syncStore.fetchMoreLog()">
                {{ $t('common.loadMore') }}
              </UButton>
            </div>
            <div v-if="!syncStore.syncLog.length" class="text-muted text-center py-8">
              {{ $t('common.noData') }}
            </div>
          </template>
        </div>
      </UCard>
      </div>

      <div v-if="activeTab === 'messages'" class="shrink-0">
        <EfacturaSpvMessages />
      </div>
    </template>
  </UDashboardPanel>

  <!-- Rejected invoices slideover -->
  <USlideover v-model:open="errorsOpen" :ui="{ content: 'sm:max-w-2xl' }">
    <template #header>
      <h3 class="font-semibold text-lg">{{ $t('efactura.errors.title') }}</h3>
    </template>
    <template #body>
      <div v-if="errorsLoading" class="flex items-center justify-center py-12">
        <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl text-(--ui-text-muted)" />
      </div>
      <div v-else-if="rejectedInvoices.length === 0" class="text-center py-12">
        <UIcon name="i-lucide-check-circle" class="text-4xl text-success mb-3" />
        <p class="text-muted">{{ $t('efactura.errors.noErrors') }}</p>
      </div>
      <div v-else class="space-y-3">
        <div
          v-for="invoice in rejectedInvoices"
          :key="invoice.id"
          class="rounded-lg border border-error/20 bg-error/5 p-4"
        >
          <div class="flex items-center justify-between mb-2">
            <NuxtLink
              :to="`/invoices/${invoice.id}`"
              class="font-medium hover:text-primary"
              @click="errorsOpen = false"
            >
              {{ invoice.number }}
            </NuxtLink>
            <span class="text-xs text-muted">{{ formatDate(invoice.issueDate) }}</span>
          </div>
          <div class="text-sm text-muted mb-2">
            {{ invoice.senderName || invoice.receiverName || '-' }}
          </div>
          <div class="text-sm text-error flex items-start gap-2">
            <UIcon name="i-lucide-alert-circle" class="shrink-0 mt-0.5" />
            <span class="whitespace-pre-line">{{ invoice.anafErrorMessage || '-' }}</span>
          </div>
        </div>
      </div>
    </template>
  </USlideover>
</template>

<script setup lang="ts">
import type { BadgeColor } from '~/types/ui'
import { storeToRefs } from 'pinia'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('efactura.title') })
const route = useRoute()
const syncStore = useSyncStore()
const companyStore = useCompanyStore()
const { syncing } = storeToRefs(syncStore)

const { isModuleEnabled, MODULE_KEYS } = useModules()
const activeTab = ref(route.query.tab === 'messages' ? 'messages' : 'sync')
const tabItems = computed(() => {
  const items = [
    { label: $t('efactura.tabSync'), value: 'sync' },
  ]
  if (isModuleEnabled(MODULE_KEYS.SPV_MESSAGES)) {
    items.push({ label: $t('efactura.tabMessages'), value: 'messages' })
  }
  return items
})

const intlLocale = useIntlLocale()

function formatDate(date: string | null): string {
  if (!date) return $t('common.never')
  return new Intl.DateTimeFormat(intlLocale, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(new Date(date))
}

function formatDay(date: string): string {
  return new Intl.DateTimeFormat(intlLocale, { dateStyle: 'medium' }).format(new Date(date))
}

function formatTime(date: string): string {
  return new Intl.DateTimeFormat(intlLocale, { timeStyle: 'short' }).format(new Date(date))
}

function formatCount(n: number): string {
  return new Intl.NumberFormat(intlLocale).format(n)
}

const statusLoading = computed(() => syncStore.loading && !syncStore.syncStatus)

const nextSyncLabel = computed(() =>
  syncStore.isSyncEnabled && syncStore.nextSyncAt ? formatRelativeTime(syncStore.nextSyncAt) : '',
)

const syncIntervalLabel = computed(() => {
  const seconds = syncStore.syncStatus?.syncInterval
  if (!seconds) return ''
  const minutes = Math.round(seconds / 60)
  return minutes % 60 === 0 ? `${minutes / 60}h` : `${minutes} min`
})

function formatRelativeTime(dateStr: string): string {
  const target = new Date(dateStr)
  const now = new Date()
  const diff = target.getTime() - now.getTime()

  if (diff <= 0) return $t('efactura.syncAvailableNow')

  const minutes = Math.ceil(diff / 60000)
  if (minutes < 60) return `${minutes} min`
  const hours = Math.floor(minutes / 60)
  const remainingMinutes = minutes % 60
  if (remainingMinutes === 0) return `${hours}h`
  return `${hours}h ${remainingMinutes}min`
}

function formatMoney(amount: string | number, currency = 'RON'): string {
  const num = Number(amount || 0)
  return new Intl.NumberFormat(intlLocale, { style: 'currency', currency }).format(num)
}

function statusColor(status: string): BadgeColor {
  const colors: Record<string, BadgeColor> = {
    synced: 'info',
    validated: 'success',
    rejected: 'error',
    draft: 'neutral',
    issued: 'info',
    sent_to_provider: 'warning',
    paid: 'success',
    overdue: 'error',
    cancelled: 'neutral',
  }
  return colors[status] || 'neutral'
}

async function triggerManualSync() {
  await syncStore.triggerSync()
}

const activatingSync = ref(false)
const showActivateSync = computed(() =>
  !syncStore.loading && syncStore.syncStatus !== null && !syncStore.isSyncEnabled,
)

async function activateSync() {
  const companyId = companyStore.currentCompanyId
  if (!companyId) return
  activatingSync.value = true
  const { post } = useApi()
  try {
    const response = await post<{ syncEnabled: boolean }>(`/v1/companies/${companyId}/toggle-sync`)
    const company = companyStore.companies.find(c => c.id === companyId)
    if (company) company.syncEnabled = response.syncEnabled
    if (response.syncEnabled) {
      useToast().add({ title: $t('companies.syncEnabledSuccess'), color: 'success' })
      await syncStore.fetchStatus()
    }
  }
  catch (err: any) {
    const messageKey = err?.data?.messageKey
    const message = err?.data?.error
      ? translateApiError(err.data.error)
      : $t('companies.toggleSyncError')
    if (messageKey === 'error.sync.enable_no_token') {
      useToast().add({
        title: message,
        color: 'error',
        actions: [
          {
            label: $t('companies.connectAnaf'),
            color: 'error',
            variant: 'solid',
            onClick: async () => { await navigateTo(`/companies/${companyId}/anaf`) },
          },
        ],
      })
    }
    else {
      useToast().add({ title: message, color: 'error' })
    }
  }
  finally {
    activatingSync.value = false
  }
}

// Rejected invoices slideover
const errorsOpen = ref(false)
const errorsLoading = ref(false)
const rejectedInvoices = ref<any[]>([])

async function fetchRejectedInvoices() {
  const { get } = useApi()
  errorsLoading.value = true
  try {
    const response = await get<{ data: any[] }>('/v1/invoices', { status: 'rejected' })
    rejectedInvoices.value = response.data
  } catch {
    useToast().add({ title: $t('efactura.errors.fetchError'), color: 'error' })
  } finally {
    errorsLoading.value = false
  }
}

function openErrors() {
  errorsOpen.value = true
  fetchRejectedInvoices()
}

// ── Sync log filters ───────────────────────────────────────────────
const logDirectionOptions = computed(() => [
  { value: 'all', label: $t('efactura.filters.directionAll') },
  { value: 'incoming', label: $t('common.incoming') },
  { value: 'outgoing', label: $t('common.outgoing') },
])

const logStatusOptions = computed(() => [
  { value: 'all', label: $t('efactura.filters.statusAll') },
  { value: 'synced', label: $t('documentStatus.synced') },
  { value: 'validated', label: $t('documentStatus.validated') },
  { value: 'rejected', label: $t('documentStatus.rejected') },
  { value: 'paid', label: $t('documentStatus.paid') },
])

const logDirectionSel = computed({
  get: () => syncStore.syncLogDirection || 'all',
  set: (v: string) => { syncStore.syncLogDirection = v === 'all' ? '' : v as any },
})
const logStatusSel = computed({
  get: () => syncStore.syncLogStatus || 'all',
  set: (v: string) => { syncStore.syncLogStatus = v === 'all' ? '' : v },
})

const logFilterCount = computed(() =>
  [syncStore.syncLogDirection, syncStore.syncLogStatus].filter(Boolean).length,
)

function onLogFilterChange() {
  syncStore.fetchLog()
}

function clearLogFilters() {
  syncStore.syncLogDirection = ''
  syncStore.syncLogStatus = ''
  onLogFilterChange()
}

const onLogSearch = useDebounceFn(() => {
  syncStore.fetchLog()
}, 300)

const syncRealtime = useSyncRealtime()

// Infinite scroll for sync log
const scrollSentinel = ref<HTMLElement | null>(null)
let observer: IntersectionObserver | null = null

onMounted(() => {
  syncStore.fetchStatus()
  syncStore.fetchLog()
  syncRealtime.start()

  observer = new IntersectionObserver((entries) => {
    if (entries[0]?.isIntersecting) {
      syncStore.fetchMoreLog()
    }
  }, { rootMargin: '100px' })

  watch(scrollSentinel, (el) => {
    observer?.disconnect()
    if (el) observer?.observe(el)
  })
})

onUnmounted(() => {
  observer?.disconnect()
  syncRealtime.stop()
})

watch(() => companyStore.currentCompanyId, () => {
  syncStore.fetchStatus()
  syncStore.fetchLog()
  syncRealtime.stop()
  syncRealtime.start()
})
</script>
