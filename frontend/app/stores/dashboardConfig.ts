import { defineStore } from 'pinia'

// ── Types ────────────────────────────────────────────────────────────────────

export type WidgetSize = 'sm' | 'md' | 'lg' | 'xl'
export type WidgetCategory = 'sales' | 'expenses' | 'clients' | 'activity' | 'charts' | 'system'

export interface WidgetConfig {
  id: string
  position: number
  visible: boolean
}

export interface CatalogWidget {
  id: string
  name_key: string
  description_key: string
  size: WidgetSize
  category: WidgetCategory
}

export interface DashboardConfigResponse {
  widgets: WidgetConfig[]
}

export interface CatalogResponse {
  widgets: CatalogWidget[]
}

// ── Local catalog: the web translation keys, and the fallback when the server catalog fails ──

export const WIDGET_CATALOG: CatalogWidget[] = [
  { id: 'sales-card', name_key: 'dashboard.widgets.salesCard.name', description_key: 'dashboard.widgets.salesCard.description', size: 'md', category: 'sales' },
  { id: 'expenses-card', name_key: 'dashboard.widgets.expensesCard.name', description_key: 'dashboard.widgets.expensesCard.description', size: 'md', category: 'expenses' },
  { id: 'client-balance-card', name_key: 'dashboard.widgets.clientBalanceCard.name', description_key: 'dashboard.widgets.clientBalanceCard.description', size: 'md', category: 'clients' },
  { id: 'unpaid-card', name_key: 'dashboard.widgets.unpaidCard.name', description_key: 'dashboard.widgets.unpaidCard.description', size: 'md', category: 'sales' },
  { id: 'amounts-to-pay-card', name_key: 'dashboard.widgets.amountsToPayCard.name', description_key: 'dashboard.widgets.amountsToPayCard.description', size: 'md', category: 'expenses' },
  { id: 'activity-card', name_key: 'dashboard.widgets.activityCard.name', description_key: 'dashboard.widgets.activityCard.description', size: 'md', category: 'activity' },
  { id: 'due-today-card', name_key: 'dashboard.widgets.dueTodayCard.name', description_key: 'dashboard.widgets.dueTodayCard.description', size: 'md', category: 'sales' },
  { id: 'cash-balance-card', name_key: 'dashboard.widgets.cashBalanceCard.name', description_key: 'dashboard.widgets.cashBalanceCard.description', size: 'md', category: 'system' },
  { id: 'recent-invoices-table', name_key: 'dashboard.widgets.recentInvoicesTable.name', description_key: 'dashboard.widgets.recentInvoicesTable.description', size: 'xl', category: 'activity' },
  { id: 'status-breakdown-chart', name_key: 'dashboard.widgets.statusBreakdownChart.name', description_key: 'dashboard.widgets.statusBreakdownChart.description', size: 'lg', category: 'charts' },
  { id: 'monthly-charts', name_key: 'dashboard.widgets.monthlyCharts.name', description_key: 'dashboard.widgets.monthlyCharts.description', size: 'xl', category: 'charts' },
  { id: 'sync-status', name_key: 'dashboard.widgets.syncStatus.name', description_key: 'dashboard.widgets.syncStatus.description', size: 'sm', category: 'system' },
  { id: 'top-clients-revenue', name_key: 'dashboard.widgets.topClientsRevenue.name', description_key: 'dashboard.widgets.topClientsRevenue.description', size: 'lg', category: 'clients' },
  { id: 'top-products-revenue', name_key: 'dashboard.widgets.topProductsRevenue.name', description_key: 'dashboard.widgets.topProductsRevenue.description', size: 'lg', category: 'sales' },
  { id: 'top-outstanding-clients', name_key: 'dashboard.widgets.topOutstandingClients.name', description_key: 'dashboard.widgets.topOutstandingClients.description', size: 'lg', category: 'clients' },
  { id: 'dosare-actions', name_key: 'dashboard.widgets.dosareActions.name', description_key: 'dashboard.widgets.dosareActions.description', size: 'md', category: 'activity' },
  { id: 'fiscal-calendar-card', name_key: 'dashboard.widgets.fiscalCalendar.name', description_key: 'dashboard.widgets.fiscalCalendar.description', size: 'md', category: 'activity' },
  { id: 'expiries-card', name_key: 'dashboard.widgets.expiries.name', description_key: 'dashboard.widgets.expiries.description', size: 'md', category: 'activity' },
]

// Web grid width of each widget, by id. The server catalog also carries a `size`, but the
// mobile app reads that same catalog, so the web layout keeps its own map here.
// Columns of a 12-column grid: sm = 3, md = 4, lg = 8, xl = 12 on wide screens.
export const WEB_WIDGET_SIZES: Record<string, WidgetSize> = {
  'sales-card': 'sm',
  'expenses-card': 'sm',
  'client-balance-card': 'md',
  'unpaid-card': 'sm',
  'amounts-to-pay-card': 'md',
  'activity-card': 'md',
  'due-today-card': 'md',
  'cash-balance-card': 'sm',
  'recent-invoices-table': 'xl',
  'status-breakdown-chart': 'md',
  'monthly-charts': 'lg',
  'sync-status': 'sm',
  'top-clients-revenue': 'md',
  'top-products-revenue': 'md',
  'top-outstanding-clients': 'md',
  'dosare-actions': 'md',
  'fiscal-calendar-card': 'md',
  'expiries-card': 'md',
}

// Spans follow the width of the grid container (the `grid` container query on the page), so a
// collapsed or resized sidebar gets the right layout. Below 760px: sm = 6, the rest full width.
// 760 to 1000px: sm = 6, md = 4, lg = 8, so the chart sits next to the status card and three
// md cards share a row (at least about 240px each). From 1000px: sm = 3 as well.
const COL_SPAN_CLASSES: Record<WidgetSize, string> = {
  sm: 'col-span-6 @min-[1000px]/grid:col-span-3',
  md: 'col-span-12 @min-[760px]/grid:col-span-4',
  lg: 'col-span-12 @min-[760px]/grid:col-span-8',
  xl: 'col-span-12',
}

export function webWidgetSize(id: string): WidgetSize {
  return WEB_WIDGET_SIZES[id] ?? 'md'
}

// Widgets that only make sense while a module is on. They stay in the saved layout and come
// back in their slot when the module is turned on again.
const WIDGET_MODULES: Record<string, string> = {
  'cash-balance-card': 'cash_register',
  'sync-status': 'efactura',
}

export function isWidgetAvailable(id: string, isModuleEnabled: (key: string) => boolean): boolean {
  const key = WIDGET_MODULES[id]
  return key === undefined || isModuleEnabled(key)
}

// Widgets the web app neither renders nor offers in its catalog. The header pill replaces
// `sync-status`; the mobile app still shows it, so the web keeps its saved position and
// visibility as they are.
export const WEB_HIDDEN_WIDGETS: ReadonlySet<string> = new Set(['sync-status'])

/** Whether the web dashboard renders this widget and offers it in the catalog. */
export function isWidgetOnWeb(id: string, isModuleEnabled: (key: string) => boolean): boolean {
  return !WEB_HIDDEN_WIDGETS.has(id) && isWidgetAvailable(id, isModuleEnabled)
}

// Same default as DashboardConfigController::buildDefaultConfig: 14 widgets visible in this
// order, the other four in the catalog only. `sync-status` is visible for the mobile app,
// which pins it; the web never renders it (see WEB_HIDDEN_WIDGETS).
const DEFAULT_VISIBLE_ORDER = [
  'sales-card',
  'expenses-card',
  'unpaid-card',
  'cash-balance-card',
  'monthly-charts',
  'status-breakdown-chart',
  'recent-invoices-table',
  'top-clients-revenue',
  'top-products-revenue',
  'top-outstanding-clients',
  'fiscal-calendar-card',
  'expiries-card',
  'activity-card',
  'sync-status',
]

const DEFAULT_CONFIG: WidgetConfig[] = [
  ...DEFAULT_VISIBLE_ORDER.map((id, position) => ({ id, position, visible: true })),
  ...WIDGET_CATALOG
    .filter(w => !DEFAULT_VISIBLE_ORDER.includes(w.id))
    .map((w, i) => ({ id: w.id, position: DEFAULT_VISIBLE_ORDER.length + i, visible: false })),
]

function defaultConfig(): WidgetConfig[] {
  return DEFAULT_CONFIG.map(w => ({ ...w }))
}

// The server catalog uses its own translation keys, which the web app does not define.
// Keep the server's list (it is filtered per company) and take keys and size from here.
function withLocalMetadata(entry: CatalogWidget): CatalogWidget {
  const local = WIDGET_CATALOG.find(c => c.id === entry.id)
  return {
    ...entry,
    name_key: local?.name_key ?? entry.name_key,
    description_key: local?.description_key ?? entry.description_key,
    category: local?.category ?? entry.category,
    size: webWidgetSize(entry.id),
  }
}

// ── Store ─────────────────────────────────────────────────────────────────────

export const useDashboardConfigStore = defineStore('dashboardConfig', () => {
  const widgets = ref<WidgetConfig[]>(defaultConfig())
  const catalog = ref<CatalogWidget[]>(WIDGET_CATALOG.map(withLocalMetadata))
  const loading = ref(false)
  const saving = ref(false)
  const error = ref<string | null>(null)

  // Widgets sorted by position, visible only
  const activeWidgets = computed<WidgetConfig[]>(() =>
    widgets.value
      .filter(w => w.visible)
      .sort((a, b) => a.position - b.position),
  )

  // Widgets that are hidden (can be added)
  const hiddenWidgets = computed<WidgetConfig[]>(() =>
    widgets.value.filter(w => !w.visible),
  )

  // Get catalog entry for a widget id
  function getCatalogEntry(id: string): CatalogWidget | undefined {
    return catalog.value.find(c => c.id === id)
  }

  // Grid classes for a widget, from the web size map (unknown ids are md)
  function getColSpanClass(id: string): string {
    return COL_SPAN_CLASSES[webWidgetSize(id)]
  }

  async function loadConfig(): Promise<void> {
    const { get } = useApi()
    loading.value = true
    error.value = null

    try {
      // the catalog depends on the company (an individual person gets fewer widgets), so load it first
      await loadCatalog()
      const response = await get<DashboardConfigResponse>('/v1/dashboard/config')
      if (response.widgets?.length) {
        // Merge with catalog to ensure all known widgets are represented
        const catalogIds = new Set(catalog.value.map(c => c.id))
        const serverIds = new Set(response.widgets.map(w => w.id))
        const serverWidgets = response.widgets.filter(w => catalogIds.has(w.id))

        // Add any catalog widgets not in server config as hidden
        for (const catalogItem of catalog.value) {
          if (!serverIds.has(catalogItem.id)) {
            serverWidgets.push({
              id: catalogItem.id,
              position: serverWidgets.length,
              visible: false,
            })
          }
        }

        widgets.value = serverWidgets
      }
    }
    catch {
      // Fall back to the default config silently, the backend may not be deployed yet
      widgets.value = defaultConfig()
    }
    finally {
      loading.value = false
    }
  }

  /** Saves the layout. Returns false when the request failed, `error` then holds the reason. */
  async function saveConfig(): Promise<boolean> {
    const { put } = useApi()
    saving.value = true
    error.value = null

    try {
      await put<DashboardConfigResponse>('/v1/dashboard/config', {
        widgets: widgets.value,
      })
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : useNuxtApp().$i18n.t('dashboard.edit.saveFailed')
      return false
    }
    finally {
      saving.value = false
    }
  }

  async function loadCatalog(): Promise<void> {
    const { get } = useApi()

    try {
      const response = await get<CatalogResponse>('/v1/dashboard/widgets/catalog')
      if (response.widgets?.length) {
        catalog.value = (response.widgets as CatalogWidget[]).map(withLocalMetadata)
      }
    }
    catch {
      // Use local catalog as fallback
      catalog.value = WIDGET_CATALOG.map(withLocalMetadata)
    }
  }

  function toggleWidget(id: string): void {
    const idx = widgets.value.findIndex(w => w.id === id)
    if (idx === -1) return
    const widget = widgets.value[idx]
    if (!widget) return

    if (widget.visible) {
      // Hide it: keep in list but mark invisible
      widget.visible = false
    }
    else {
      // Show it: append to end of visible widgets
      const maxPos = widgets.value
        .filter(w => w.visible)
        .reduce((max, w) => Math.max(max, w.position), -1)
      widget.visible = true
      widget.position = maxPos + 1
    }
  }

  function reorderWidgets(newOrder: string[]): void {
    // newOrder is an array of widget ids in the new visible order
    const hiddenSet = new Set(widgets.value.filter(w => !w.visible).map(w => w.id))

    // Assign new positions to visible widgets
    for (let i = 0; i < newOrder.length; i++) {
      const id = newOrder[i]
      if (!id) continue
      // A widget the web does not render keeps its saved position for the mobile app
      if (WEB_HIDDEN_WIDGETS.has(id)) continue
      const widget = widgets.value.find(w => w.id === id)
      if (widget && !hiddenSet.has(id)) {
        widget.position = i
      }
    }
  }

  function addWidget(id: string): void {
    toggleWidget(id)
  }

  function $reset(): void {
    widgets.value = defaultConfig()
    catalog.value = WIDGET_CATALOG.map(withLocalMetadata)
    loading.value = false
    saving.value = false
    error.value = null
  }

  return {
    // State
    widgets,
    catalog,
    loading,
    saving,
    error,

    // Computed
    activeWidgets,
    hiddenWidgets,

    // Methods
    getCatalogEntry,
    getColSpanClass,
    loadConfig,
    saveConfig,
    loadCatalog,
    toggleWidget,
    reorderWidgets,
    addWidget,
    $reset,
  }
})
