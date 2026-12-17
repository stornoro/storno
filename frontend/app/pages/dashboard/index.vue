<script setup lang="ts">
import Sortable from 'sortablejs'
import { storeToRefs } from 'pinia'
import { createReusableTemplate } from '@vueuse/core'
import type { DropdownMenuItem } from '@nuxt/ui'
import { isWidgetOnWeb, WEB_HIDDEN_WIDGETS } from '~/stores/dashboardConfig'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('dashboard.title') })
const { isNotificationsSlideoverOpen } = useDashboard()
const dashboardStore = useDashboardStore()
const configStore = useDashboardConfigStore()
const syncStore = useSyncStore()
const companyStore = useCompanyStore()
const toast = useToast()
const { can } = usePermissions()
const { isModuleEnabled, MODULE_KEYS } = useModules()
const { visibleForCompany } = useIndividual()
const {
  isSyncEnabled,
  lastSyncedAt,
} = storeToRefs(dashboardStore)

const { syncing } = storeToRefs(syncStore)
const { activeWidgets, saving } = storeToRefs(configStore)

// ── Period selector ───────────────────────────────────────────────
const {
  selectedPreset,
  customDateFrom,
  customDateTo,
  presets,
  resolvedRange,
  isCustom,
  displayLabel,
} = usePeriodSelector('currentMonth')

function fetchWithPeriod() {
  const { dateFrom, dateTo } = resolvedRange.value
  if (dateFrom && dateTo) {
    dashboardStore.fetchStats({ dateFrom, dateTo })
  }
}

// Debounce for custom date inputs
let customDebounceTimer: ReturnType<typeof setTimeout> | null = null
watch([customDateFrom, customDateTo], () => {
  if (!isCustom.value) return
  if (customDebounceTimer) clearTimeout(customDebounceTimer)
  customDebounceTimer = setTimeout(() => fetchWithPeriod(), 500)
})

// Immediate fetch when preset changes (non-custom presets resolve instantly)
watch(selectedPreset, () => {
  if (!isCustom.value) {
    fetchWithPeriod()
  }
})

// ── Header actions ────────────────────────────────────────────────
const canSync = computed(() => can(P.EFACTURA_VIEW) && isModuleEnabled(MODULE_KEYS.EFACTURA))
const showSyncStatus = computed(() => isModuleEnabled(MODULE_KEYS.EFACTURA) && can(P.EFACTURA_VIEW))
const canCreateInvoice = computed(() => can(P.INVOICE_CREATE))

// The sync store refreshes after each sync; the stats only after the next fetch
const headerSyncEnabled = computed(() => syncStore.syncStatus ? syncStore.isSyncEnabled : isSyncEnabled.value)
const headerLastSyncedAt = computed(() => syncStore.lastSyncedAt ?? lastSyncedAt.value)

// Menu of the "Factură nouă" split button: the quick actions and the customize entry
const quickActions = computed<DropdownMenuItem[][]>(() => {
  const create: DropdownMenuItem[] = [
    {
      label: $t('invoices.newInvoice'),
      icon: 'i-lucide-file-text',
      kbds: ['C', 'I'],
      onSelect: () => navigateTo('/invoices?create=true'),
    },
  ]
  if (isModuleEnabled(MODULE_KEYS.PROFORMA_INVOICES) && visibleForCompany({ to: '/proforma-invoices' })) {
    create.push({
      label: $t('nav.proformaInvoices'),
      icon: 'i-lucide-file-check',
      kbds: ['C', 'P'],
      to: '/proforma-invoices/new',
    })
  }
  const other: DropdownMenuItem[] = []
  if (canSync.value) {
    other.push({
      label: $t('dashboard.syncNow'),
      icon: 'i-lucide-refresh-cw',
      onSelect: () => triggerSync(),
    })
  }
  other.push({
    label: $t('dashboard.edit.editDashboard'),
    icon: 'i-lucide-layout-grid',
    onSelect: () => enterEditMode(),
  })
  return canCreateInvoice.value ? [create, other] : [other]
})

async function triggerSync() {
  await syncStore.triggerSync()
}

// Drive NuxtLoadingIndicator with sync progress
const { start: startLoading, finish: finishLoading, set: setLoading } = useLoadingIndicator()

watch(() => syncStore.syncing, (isSyncing) => {
  if (isSyncing) startLoading()
  else finishLoading()
})

watch(() => syncStore.syncProgress?.processed, () => {
  const p = syncStore.syncProgress
  if (p && p.total > 0) {
    setLoading(Math.round((p.processed / p.total) * 100))
  }
})

// Refresh dashboard stats only when sync completes (not on each progress event)
watch(() => syncStore.lastSyncResult, (result) => {
  if (result?.success) {
    fetchWithPeriod()
  }
})

const invoiceRealtime = useInvoiceRealtime(() => fetchWithPeriod())
const syncRealtime = useSyncRealtime()

onMounted(async () => {
  fetchWithPeriod()
  syncStore.fetchStatus()
  invoiceRealtime.start()
  syncRealtime.start()
  await configStore.loadConfig()
})

onUnmounted(() => {
  invoiceRealtime.stop()
  syncRealtime.stop()
})

watch(() => companyStore.currentCompanyId, () => {
  fetchWithPeriod()
  syncStore.fetchStatus()
  configStore.loadConfig()
  invoiceRealtime.stop()
  invoiceRealtime.start()
  syncRealtime.stop()
  syncRealtime.start()
})

const syncPercent = computed(() => {
  const p = syncStore.syncProgress
  return p && p.total > 0 ? Math.round((p.processed / p.total) * 100) : 0
})

// ── Widgets on the page ───────────────────────────────────────────
// Widgets of a disabled module, and sync-status (shown by the header pill), stay in the
// saved layout but are not rendered
const displayedWidgets = computed(() =>
  activeWidgets.value.filter(w => isWidgetOnWeb(w.id, isModuleEnabled)),
)

const availableToAdd = computed(() => {
  const shown = new Set(activeWidgets.value.map(w => w.id))
  return configStore.catalog.filter(c => !shown.has(c.id) && isWidgetOnWeb(c.id, isModuleEnabled)).length
})

function widgetName(id: string): string {
  const key = configStore.getCatalogEntry(id)?.name_key
  return key ? $t(key) : id
}

// Screen reader announcements for moves and hides
const announcement = ref('')
function announce(text: string) {
  announcement.value = ''
  nextTick(() => { announcement.value = text })
}

// Applies a new order of the rendered widgets. Visible widgets of a disabled module keep
// their relative order after them; web-hidden widgets keep their saved position untouched.
function applyOrder(order: string[]) {
  const rendered = new Set(order)
  const rest = activeWidgets.value.map(w => w.id).filter(id => !rendered.has(id) && !WEB_HIDDEN_WIDGETS.has(id))
  configStore.reorderWidgets([...order, ...rest])
}

// ── Edit mode ─────────────────────────────────────────────────────
const editMode = ref(false)
const showAddWidgetModal = ref(false)

function enterEditMode() {
  editMode.value = true
}

async function exitEditMode() {
  // Stay in edit mode when the layout could not be saved, so nothing is lost
  if (await configStore.saveConfig()) {
    editMode.value = false
  }
  else {
    toast.add({ title: configStore.error ?? $t('dashboard.edit.saveFailed'), color: 'error' })
  }
}

function focusIn(selector: string) {
  nextTick(() => {
    const el = document.querySelector<HTMLElement>(selector)
    el?.focus()
  })
}

function handleHideWidget(id: string) {
  const order = displayedWidgets.value.map(w => w.id)
  const index = order.indexOf(id)
  const nextId = order[index + 1] ?? order[index - 1]
  configStore.toggleWidget(id)
  announce($t('dashboard.edit.hidden', { name: widgetName(id) }))
  // Keep focus in the grid: the hide button of the neighbouring widget, or the header action
  focusIn(nextId ? `[data-widget-id="${nextId}"] [data-hide-widget]` : '[data-edit-done]')
}

function handleMoveWidget(id: string, delta: number) {
  const order = displayedWidgets.value.map(w => w.id)
  const from = order.indexOf(id)
  const to = from + delta
  if (from === -1 || to < 0 || to >= order.length) return
  order.splice(from, 1)
  order.splice(to, 0, id)
  applyOrder(order)
  announce($t('dashboard.edit.moved', { name: widgetName(id), position: to + 1, total: order.length }))
  // Vue moves the node, which drops focus; put it back on a move button of the same widget
  nextTick(() => {
    const root = document.querySelector(`[data-widget-id="${id}"]`)
    const same = root?.querySelector<HTMLButtonElement>(`[data-move="${delta}"]:not([disabled])`)
    const other = root?.querySelector<HTMLButtonElement>('[data-move]:not([disabled])')
    ;(same ?? other)?.focus()
  })
}

async function handleAddWidget(id: string) {
  configStore.addWidget(id)
  showAddWidgetModal.value = false
  // Outside edit mode there is no "Gata" to save, so save right away
  if (!editMode.value && !(await configStore.saveConfig())) {
    toast.add({ title: configStore.error ?? $t('dashboard.edit.saveFailed'), color: 'error' })
  }
}

// ── Sortable (drag and drop) ──────────────────────────────────────
const gridRef = ref<HTMLElement | null>(null)
let sortableInstance: ReturnType<typeof Sortable.create> | null = null

function initSortable() {
  if (!gridRef.value) return
  sortableInstance = Sortable.create(gridRef.value, {
    animation: 150,
    handle: '.dashboard-drag-handle',
    ghostClass: 'dashboard-widget-ghost',
    chosenClass: 'dashboard-widget-chosen',
    dragClass: 'dashboard-widget-dragging',
    // Touch: a short press starts the drag, a swipe still scrolls
    delay: 120,
    delayOnTouchOnly: true,
    touchStartThreshold: 4,
    fallbackTolerance: 3,
    onEnd(evt) {
      const { item, from, oldIndex, newIndex } = evt
      if (oldIndex === undefined || newIndex === undefined) return

      // Sortable moved the node itself; put it back where Vue rendered it, otherwise Vue's
      // keyed re-render fights the manual DOM change (widgets jump or land elsewhere).
      // Vue then applies the new order from the store.
      const siblings = Array.from(from.children).filter(el => el !== item)
      from.insertBefore(item, siblings[oldIndex] ?? null)
      if (oldIndex === newIndex) return

      const order = displayedWidgets.value.map(w => w.id)
      const [moved] = order.splice(oldIndex, 1)
      if (!moved) return
      order.splice(newIndex, 0, moved)
      applyOrder(order)
      announce($t('dashboard.edit.moved', { name: widgetName(moved), position: newIndex + 1, total: order.length }))
    },
  })
}

function destroySortable() {
  sortableInstance?.destroy()
  sortableInstance = null
}

watch(editMode, async (isEdit) => {
  if (isEdit) {
    await nextTick()
    initSortable()
  }
  else {
    destroySortable()
  }
})

onUnmounted(() => {
  destroySortable()
})

// Resolved period for widgets that need it
const resolvedDateFrom = computed(() => resolvedRange.value.dateFrom)
const resolvedDateTo = computed(() => resolvedRange.value.dateTo)

// The e-Factura pill and the sync button sit on the right on desktop and on the second row on phones
const [DefineSyncControls, ReuseSyncControls] = createReusableTemplate()
</script>

<template>
  <DefineSyncControls>
    <DashboardSyncStatus
      v-if="showSyncStatus"
      variant="header"
      :sync-enabled="headerSyncEnabled"
      :last-synced-at="headerLastSyncedAt"
      :syncing="syncing"
      :can-sync="canSync"
      :last-sync-error="syncStore.lastSyncError?.message ?? null"
      @sync="triggerSync"
    />
    <DashboardAgentStatus />
    <UTooltip v-if="canSync" :text="$t('dashboard.syncNow')">
      <UButton
        icon="i-lucide-refresh-cw"
        color="neutral"
        variant="ghost"
        square
        class="max-[759px]:min-h-11 max-[759px]:min-w-11"
        :loading="syncing"
        :aria-label="$t('dashboard.syncNow')"
        @click="triggerSync"
      />
    </UTooltip>
  </DefineSyncControls>

  <UDashboardPanel id="home" :ui="{ body: 'p-4 pb-20 sm:p-4 sm:pb-20 min-[760px]:p-6 min-[760px]:pb-20 gap-0 sm:gap-0' }">
    <template #header>
      <UDashboardNavbar
        :title="$t('dashboard.title')"
        :ui="{
          root: '@container/nav h-auto min-h-(--ui-header-height) flex-wrap gap-x-3 gap-y-2 px-4 py-2 sm:px-6',
          left: 'shrink-0 @max-[760px]/nav:min-w-0 @max-[760px]/nav:flex-1',
          title: 'text-base @min-[760px]/nav:text-[17px]',
          center: 'order-last flex min-w-0 basis-full items-center gap-1 @min-[760px]/nav:order-none @min-[760px]/nav:basis-0 @min-[760px]/nav:flex-1 @min-[760px]/nav:ms-2',
          right: 'shrink-0 gap-1 @min-[760px]/nav:gap-1.5',
        }"
      >
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>

        <!-- Period, then on phones the sync controls on the same second row -->
        <div class="min-w-0 flex-1 @min-[760px]/nav:flex-initial">
          <DashboardPeriodSelector
            v-model:selected-preset="selectedPreset"
            v-model:custom-date-from="customDateFrom"
            v-model:custom-date-to="customDateTo"
            :display-label="displayLabel"
            :is-custom="isCustom"
            :presets="presets"
            show-comparison
          />
        </div>
        <div class="flex shrink-0 items-center gap-1 @min-[760px]/nav:hidden">
          <ReuseSyncControls />
        </div>

        <template #right>
          <div class="hidden items-center gap-1 @min-[760px]/nav:flex">
            <ReuseSyncControls />
          </div>

          <!-- Edit mode actions -->
          <template v-if="editMode">
            <UButton
              color="neutral"
              variant="outline"
              icon="i-lucide-plus"
              class="max-[759px]:min-h-11"
              :aria-label="$t('dashboard.edit.addWidget')"
              @click="showAddWidgetModal = true"
            >
              <span class="@max-[760px]/nav:sr-only">{{ $t('dashboard.edit.addWidget') }}</span>
            </UButton>
            <UButton
              color="neutral"
              variant="outline"
              icon="i-lucide-check"
              class="max-[759px]:min-h-11"
              data-edit-done
              :loading="saving"
              @click="exitEditMode"
            >
              {{ $t('dashboard.edit.done') }}
            </UButton>
          </template>

          <!-- Normal mode actions -->
          <template v-else>
            <UTooltip :text="$t('notifications.title')" :kbds="['N']">
              <UButton
                color="neutral"
                variant="ghost"
                square
                class="@max-[760px]/nav:hidden"
                :aria-label="$t('notifications.title')"
                @click="isNotificationsSlideoverOpen = true"
              >
                <UIcon name="i-lucide-bell" class="size-5 shrink-0" />
              </UButton>
            </UTooltip>

            <UTooltip :text="$t('dashboard.edit.editDashboard')">
              <UButton
                color="neutral"
                variant="ghost"
                square
                class="@max-[760px]/nav:hidden"
                :aria-label="$t('dashboard.edit.editDashboard')"
                @click="enterEditMode"
              >
                <UIcon name="i-lucide-layout-grid" class="size-5 shrink-0" />
              </UButton>
            </UTooltip>

            <!-- Split primary action: new invoice, the rest of the quick actions in the menu -->
            <UFieldGroup v-if="canCreateInvoice">
              <UButton
                to="/invoices?create=true"
                icon="i-lucide-plus"
                color="primary"
                class="max-[759px]:min-h-11"
              >
                {{ $t('dashboard.header.newInvoice') }}
              </UButton>
              <UDropdownMenu :items="quickActions" :content="{ align: 'end' }">
                <UButton
                  icon="i-lucide-chevron-down"
                  color="primary"
                  square
                  class="border-s border-(--ui-bg)/30 max-[759px]:min-h-11 max-[759px]:min-w-11"
                  :aria-label="$t('dashboard.header.moreActions')"
                />
              </UDropdownMenu>
            </UFieldGroup>
            <UDropdownMenu v-else :items="quickActions" :content="{ align: 'end' }">
              <UButton
                icon="i-lucide-ellipsis"
                color="neutral"
                variant="ghost"
                square
                class="max-[759px]:min-h-11 max-[759px]:min-w-11"
                :aria-label="$t('dashboard.header.moreActions')"
              />
            </UDropdownMenu>
          </template>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div class="mx-auto flex w-full max-w-[1600px] flex-col gap-3 min-[760px]:gap-4">
        <!-- Update available banner (admins only) -->
        <AppUpdateBanner />

        <!-- Usage nudge banner (non-paid plans at ≥80% usage) -->
        <SharedUsageBanner />

        <!-- Read-only company banner -->
        <SharedCompanyReadOnlyBanner />

        <!-- Edit mode banner -->
        <div
          v-if="editMode"
          class="flex shrink-0 items-center gap-2.5 rounded-md border border-primary/60 bg-primary/10 px-4 py-3 text-[13px] text-primary"
        >
          <UIcon name="i-lucide-grip-vertical" class="size-4 shrink-0" />
          <p>{{ $t('dashboard.edit.editModeHint') }}</p>
        </div>

        <!-- Sync progress stats (live during sync) -->
        <section
          v-if="syncStore.syncProgress?.stats"
          class="shrink-0 rounded-lg border border-default bg-default px-4 py-3 min-[760px]:px-[18px]"
          role="status"
        >
          <div class="flex flex-wrap items-center gap-x-5 gap-y-1.5">
            <h2 class="text-sm font-semibold text-highlighted">{{ $t('efactura.syncProgressTitle') }}</h2>
            <dl class="flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
              <div>
                <dt class="inline">{{ $t('efactura.newInvoices') }}</dt>
                <dd class="ms-1 inline font-semibold tabular-nums text-highlighted">{{ syncStore.syncProgress.stats.newInvoices }}</dd>
              </div>
              <div>
                <dt class="inline">{{ $t('efactura.newClients') }}</dt>
                <dd class="ms-1 inline font-semibold tabular-nums text-highlighted">{{ syncStore.syncProgress.stats.newClients }}</dd>
              </div>
              <div>
                <dt class="inline">{{ $t('efactura.skippedDuplicates') }}</dt>
                <dd class="ms-1 inline font-semibold tabular-nums text-highlighted">{{ syncStore.syncProgress.stats.skippedDuplicates }}</dd>
              </div>
              <div>
                <dt class="inline">{{ $t('efactura.newProducts') }}</dt>
                <dd class="ms-1 inline font-semibold tabular-nums text-highlighted">{{ syncStore.syncProgress.stats.newProducts }}</dd>
              </div>
            </dl>
            <span v-if="syncStore.syncProgress.total > 0" class="ms-auto text-xs tabular-nums text-muted">
              {{ $t('dashboard.header.syncProgress', { processed: syncStore.syncProgress.processed, total: syncStore.syncProgress.total }) }}
            </span>
          </div>
          <div v-if="syncStore.syncProgress.total > 0" class="mt-2.5 h-[3px] overflow-hidden rounded-full bg-elevated">
            <span class="block h-full bg-primary transition-[width]" :style="{ width: `${syncPercent}%` }" />
          </div>
        </section>

        <!-- What needs attention now; not part of the saved layout -->
        <DashboardAttention :refetch-stats="fetchWithPeriod" />

        <!-- Onboarding checklist -->
        <DashboardOnboardingChecklist />

        <!-- Widget grid. Client only: the server renders the default layout with its own view of
             the company modules, and when that list differs from the client's, hydration reuses
             the server nodes by position and keeps their column classes (a full-width table
             ends up in a 4-column slot). The widgets load their data on mount anyway. -->
        <ClientOnly>
        <div class="@container/grid">
        <div
          ref="gridRef"
          class="grid grid-cols-12 gap-3 @min-[760px]/grid:gap-4"
          :class="{ 'select-none': editMode }"
        >
          <div
            v-for="(widget, index) in displayedWidgets"
            :key="widget.id"
            :data-widget-id="widget.id"
            class="min-w-0"
            :class="configStore.getColSpanClass(widget.id)"
          >
            <DashboardWidget
              :id="widget.id"
              :edit-mode="editMode"
              :date-from="resolvedDateFrom"
              :date-to="resolvedDateTo"
              :index="index"
              :total="displayedWidgets.length"
              @hide="handleHideWidget"
              @move="handleMoveWidget"
            />
          </div>
        </div>
        </div>
        </ClientOnly>

        <!-- Empty state when all widgets are hidden -->
        <div
          v-if="displayedWidgets.length === 0"
          class="flex shrink-0 flex-col items-start gap-3 rounded-lg border border-default bg-default p-4 min-[760px]:p-[18px]"
        >
          <p class="text-[13px] text-muted">{{ $t('dashboard.edit.noWidgets') }}. {{ $t('dashboard.edit.noWidgetsDesc') }}</p>
          <UButton color="neutral" variant="outline" icon="i-lucide-plus" class="max-[759px]:min-h-11" @click="showAddWidgetModal = true">
            {{ $t('dashboard.edit.addWidget') }}
          </UButton>
        </div>

        <!-- Catalog entry point below the grid -->
        <div v-else-if="!editMode && availableToAdd > 0" class="shrink-0">
          <UButton
            color="neutral"
            variant="ghost"
            icon="i-lucide-plus"
            size="sm"
            class="text-muted max-[759px]:min-h-11"
            @click="showAddWidgetModal = true"
          >
            {{ $t('dashboard.edit.addWidget') }}
            <span class="text-dimmed">· {{ $t('dashboard.edit.available', { count: availableToAdd }) }}</span>
          </UButton>
        </div>

        <p class="sr-only" aria-live="polite">{{ announcement }}</p>
      </div>
    </template>
  </UDashboardPanel>

  <!-- Add Widget Modal -->
  <DashboardAddWidgetModal
    v-model="showAddWidgetModal"
    @add="handleAddWidget"
  />
</template>

<style scoped>
.dashboard-widget-ghost {
  opacity: 0.35;
}
.dashboard-widget-chosen {
  outline: 2px solid var(--ui-primary);
  outline-offset: 2px;
  border-radius: 0.5rem;
}
</style>
