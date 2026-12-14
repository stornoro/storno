import { defineStore } from 'pinia'
import type { DosarActionItem, ExpiryRow, FiscalCalendarItem, FiscalCalendarResponse } from '~/types'

export type AttentionSourceState = 'idle' | 'loading' | 'ok' | 'error'

interface ExpiriesResponse {
  data: ExpiryRow[]
  counts: { total: number, expired: number, due: number, ok: number }
}

/**
 * The fiscal deadlines (30 days) and expiries (60 days) the dashboard shows, loaded once per
 * company. Same requests and windows as the fiscal calendar and expiries cards, so a card can
 * read from here instead of sending its own request.
 */
export const useDashboardSourcesStore = defineStore('dashboardSources', () => {
  const fiscal = ref<FiscalCalendarResponse | null>(null)
  const fiscalState = ref<AttentionSourceState>('idle')
  const expiries = ref<ExpiriesResponse | null>(null)
  const expiriesState = ref<AttentionSourceState>('idle')

  let fiscalFor: string | null = null
  let expiriesFor: string | null = null
  let fiscalRequest: Promise<void> | null = null
  let expiriesRequest: Promise<void> | null = null

  function companyKey(): string {
    return useCompanyStore().currentCompanyId ?? ''
  }

  function loadFiscal(force = false): Promise<void> {
    const key = companyKey()
    if (!force && fiscalFor === key) {
      if (fiscalRequest) return fiscalRequest
      if (fiscalState.value === 'ok') return Promise.resolve()
    }
    fiscalFor = key
    fiscalState.value = 'loading'
    const request = useApi().get<FiscalCalendarResponse>('/v1/fiscal-calendar', { days: 30 })
      .then((res) => {
        if (fiscalFor !== key) return
        fiscal.value = res
        fiscalState.value = 'ok'
      })
      .catch(() => {
        if (fiscalFor !== key) return
        fiscal.value = null
        fiscalState.value = 'error'
      })
      .finally(() => {
        if (fiscalRequest === request) fiscalRequest = null
      })
    fiscalRequest = request
    return request
  }

  function loadExpiries(force = false): Promise<void> {
    const key = companyKey()
    if (!force && expiriesFor === key) {
      if (expiriesRequest) return expiriesRequest
      if (expiriesState.value === 'ok') return Promise.resolve()
    }
    expiriesFor = key
    expiriesState.value = 'loading'
    const request = useApi().get<ExpiriesResponse>('/v1/expiries/upcoming', { days: 60 })
      .then((res) => {
        if (expiriesFor !== key) return
        expiries.value = res
        expiriesState.value = 'ok'
      })
      .catch(() => {
        if (expiriesFor !== key) return
        expiries.value = null
        expiriesState.value = 'error'
      })
      .finally(() => {
        if (expiriesRequest === request) expiriesRequest = null
      })
    expiriesRequest = request
    return request
  }

  function $reset() {
    fiscal.value = null
    expiries.value = null
    fiscalState.value = 'idle'
    expiriesState.value = 'idle'
    fiscalFor = null
    expiriesFor = null
    fiscalRequest = null
    expiriesRequest = null
  }

  return { fiscal, fiscalState, expiries, expiriesState, loadFiscal, loadExpiries, $reset }
})

export type AttentionTone = 'error' | 'warning' | 'info' | 'neutral'

export interface AttentionRow {
  key: string
  icon: string
  tone: AttentionTone
  text: string
  /** Amount shown on the right, already formatted, with its currency code apart. */
  amount?: { value: string, currency: string }
  /** Date or count shown on the right when there is no amount. */
  meta?: string
  to: string
  action: string
}

const MAX_ROWS = 5
const FISCAL_DAYS = 7
const EXPIRY_DAYS = 30
const CLOSED_STATUSES = new Set(['draft', 'cancelled', 'rejected', 'paid', 'refund', 'refunded', 'converted'])

function localIsoDate(date: Date): string {
  const y = date.getFullYear()
  const m = String(date.getMonth() + 1).padStart(2, '0')
  const d = String(date.getDate()).padStart(2, '0')
  return `${y}-${m}-${d}`
}

function parseDay(value: string): Date {
  return new Date(value.length === 10 ? `${value}T00:00:00` : value)
}

/**
 * What needs the user's attention now, built only from data the dashboard already loads:
 * overdue receivables and invoices due today (dashboard stats), a failed e-Factura sync,
 * dosare actions, fiscal deadlines within 7 days and expiries within 30 days. Each source
 * follows the permission and module checks of its page. A source that fails is left out.
 */
export function useDashboardAttention(options: { refetchStats?: () => void } = {}) {
  const { t } = useI18n()
  const intlLocale = useIntlLocale()
  const { formatNumber } = useMoney()
  const { can } = usePermissions()
  const { isModuleEnabled, MODULE_KEYS } = useModules()
  const { isIndividual } = useIndividual()

  const dashboardStore = useDashboardStore()
  const syncStore = useSyncStore()
  const dosareStore = useDosareStore()
  const companyStore = useCompanyStore()
  const sources = useDashboardSourcesStore()

  const dosareState = ref<AttentionSourceState>('idle')

  const allowed = computed(() => ({
    invoices: can(P.INVOICE_VIEW),
    sync: can(P.EFACTURA_VIEW) && isModuleEnabled(MODULE_KEYS.EFACTURA),
    dosare: can(P.DECLARATION_VIEW),
    fiscal: can(P.DECLARATION_VIEW),
    // Expiries are vehicle and company documents, a person has no such widget either
    expiries: can(P.SETTINGS_VIEW) && !isIndividual.value,
  }))

  const statsState = computed<AttentionSourceState>(() => {
    if (dashboardStore.stats) return 'ok'
    if (dashboardStore.error) return 'error'
    return 'loading'
  })

  const syncState = computed<AttentionSourceState>(() => {
    if (syncStore.syncStatus || syncStore.lastSyncError) return 'ok'
    if (syncStore.error) return 'error'
    return 'loading'
  })

  async function loadDosare() {
    dosareState.value = 'loading'
    const company = companyStore.currentCompanyId
    await dosareStore.fetchActions()
    if (company !== companyStore.currentCompanyId) return
    // fetchActions keeps actions null when the request fails
    dosareState.value = dosareStore.actions ? 'ok' : 'error'
  }

  function load(force = false) {
    if (allowed.value.fiscal) sources.loadFiscal(force)
    if (allowed.value.expiries) sources.loadExpiries(force)
    if (allowed.value.dosare) loadDosare()
  }

  function formatDay(value: string): string {
    return parseDay(value).toLocaleDateString(intlLocale, { day: 'numeric', month: 'short' })
  }

  function dayLabel(value: string, daysLeft: number): string {
    return daysLeft === 0 ? t('dashboard.attention.today') : formatDay(value)
  }

  function fiscalCodeLabel(item: FiscalCalendarItem): string {
    const key = `fiscalCalendar.codes.${item.code}`
    const translated = t(key)
    return translated === key ? item.label : translated
  }

  const rows = computed<AttentionRow[]>(() => {
    const ranked: { rank: number, order: number, row: AttentionRow }[] = []
    const today = localIsoDate(new Date())
    const currency = dashboardStore.currency

    // Overdue receivables: the count and total the dashboard stats already return
    if (allowed.value.invoices && !isIndividual.value && statsState.value === 'ok') {
      const count = dashboardStore.overdueCount
      if (count > 0) {
        ranked.push({
          rank: 0,
          order: 0,
          row: {
            key: 'overdue',
            icon: 'i-lucide-triangle-alert',
            tone: 'error',
            text: t('dashboard.attention.overdue', { count }, count),
            amount: { value: formatNumber(dashboardStore.overdueAmount), currency },
            to: '/invoices?direction=outgoing&paid=unpaid',
            action: t('dashboard.attention.viewInvoices'),
          },
        })
      }
    }

    // Due today, from the recent invoices the stats include. A subset, so each row names one invoice.
    if (allowed.value.invoices && statsState.value === 'ok') {
      for (const inv of dashboardStore.recentActivity) {
        if (inv.dueDate !== today || inv.paidAt || CLOSED_STATUSES.has(inv.status)) continue
        const remaining = Number(inv.total || 0) - Number(inv.amountPaid || 0)
        if (remaining <= 0) continue
        const incoming = inv.direction === 'incoming'
        if (!incoming && isIndividual.value) continue
        ranked.push({
          rank: incoming ? 9 : 1,
          order: 0,
          row: {
            key: `due-${inv.id}`,
            icon: 'i-lucide-clock',
            tone: 'warning',
            text: t(incoming ? 'dashboard.attention.dueTodayIncoming' : 'dashboard.attention.dueTodayOutgoing', { number: inv.number }),
            amount: { value: formatNumber(remaining), currency: inv.currency || currency },
            to: `/invoices/${inv.id}`,
            action: t('dashboard.attention.open'),
          },
        })
      }
    }

    // e-Factura: a sync that failed in this session, or a connection the server flags
    if (allowed.value.sync && syncState.value === 'ok') {
      if (syncStore.lastSyncError) {
        ranked.push({
          rank: 2,
          order: 0,
          row: {
            key: 'sync-error',
            icon: 'i-lucide-cloud-alert',
            tone: 'error',
            text: t('dashboard.attention.syncFailed'),
            to: '/efactura',
            action: t('dashboard.attention.viewEfactura'),
          },
        })
      }
      else if (syncStore.isSyncEnabled && syncStore.tokenError) {
        ranked.push({
          rank: 2,
          order: 0,
          row: {
            key: 'sync-token',
            icon: 'i-lucide-cloud-alert',
            tone: 'warning',
            text: t('dashboard.attention.tokenError'),
            to: '/efactura',
            action: t('dashboard.attention.viewEfactura'),
          },
        })
      }
    }

    // Dosare: the urgent part of the to-do feed
    const dosarDeadlineIds = new Set<string>()
    if (allowed.value.dosare && dosareState.value === 'ok') {
      const todo: DosarActionItem[] = dosareStore.actions?.todo ?? []
      todo.forEach((a, index) => {
        if (a.severity !== 'critical' && a.severity !== 'high') return
        if (a.kind === 'deadline' && a.dosarId) dosarDeadlineIds.add(a.dosarId)
        const dated = (a.kind === 'deadline' || a.kind === 'expiry') && a.date
        ranked.push({
          rank: a.severity === 'critical' ? 3 : 4,
          order: index,
          row: {
            key: `dosar-${a.kind}-${a.id}`,
            icon: 'i-lucide-folder-open',
            tone: a.severity === 'critical' ? 'error' : 'warning',
            text: a.title,
            meta: dated ? formatDay(a.date as string) : undefined,
            to: a.dosarId ? `/dosare/${a.dosarId}` : '/dosare',
            action: t('dashboard.attention.viewDosar'),
          },
        })
      })
    }

    // Fiscal deadlines within a week, overdue ones included. A deadline the dosare feed
    // already lists for the same dosar is left out.
    if (allowed.value.fiscal && sources.fiscalState === 'ok') {
      for (const item of sources.fiscal?.data ?? []) {
        if (item.status === 'filed' || item.daysLeft > FISCAL_DAYS) continue
        if (item.dosarId && dosarDeadlineIds.has(item.dosarId)) continue
        const overdue = item.status === 'overdue' || item.daysLeft < 0
        ranked.push({
          rank: 5,
          order: item.daysLeft,
          row: {
            key: `fiscal-${item.code}-${item.dueDate}`,
            icon: 'i-lucide-calendar-days',
            tone: overdue ? 'error' : 'warning',
            text: t(overdue ? 'dashboard.attention.fiscalOverdue' : 'dashboard.attention.fiscalDue', { code: item.code, label: fiscalCodeLabel(item) }),
            meta: dayLabel(item.dueDate, item.daysLeft),
            to: '/fiscal-calendar',
            action: t('dashboard.attention.viewDeadline'),
          },
        })
      }
    }

    // Documents expiring within 30 days, expired ones included
    if (allowed.value.expiries && sources.expiriesState === 'ok') {
      for (const item of sources.expiries?.data ?? []) {
        if (item.daysLeft > EXPIRY_DAYS) continue
        const expired = item.status === 'expired' || item.daysLeft < 0
        const label = item.vehicle ? `${item.label} · ${item.vehicle.displayName || item.vehicle.plate}` : item.label
        ranked.push({
          rank: 5,
          order: item.daysLeft,
          row: {
            key: `expiry-${item.id}`,
            icon: item.vehicleId ? 'i-lucide-car' : 'i-lucide-file-clock',
            tone: expired ? 'error' : 'warning',
            text: t(expired ? 'dashboard.attention.expiryExpired' : 'dashboard.attention.expiryDue', { label }),
            meta: dayLabel(item.expiresAt, item.daysLeft),
            to: item.vehicleId ? `/vehicles/${item.vehicleId}` : '/expiries',
            action: t('dashboard.attention.viewDocument'),
          },
        })
      }
    }

    return ranked
      .sort((a, b) => a.rank - b.rank || a.order - b.order)
      .map(r => r.row)
  })

  const visibleRows = computed(() => rows.value.slice(0, MAX_ROWS))
  const extraRows = computed(() => rows.value.slice(MAX_ROWS))

  const states = computed<AttentionSourceState[]>(() => {
    const list: AttentionSourceState[] = []
    if (allowed.value.invoices) list.push(statsState.value)
    if (allowed.value.sync) list.push(syncState.value)
    if (allowed.value.dosare) list.push(dosareState.value)
    if (allowed.value.fiscal) list.push(sources.fiscalState)
    if (allowed.value.expiries) list.push(sources.expiriesState)
    return list
  })

  /** Nothing to show yet and at least one source is still on its way. */
  const loading = computed(() =>
    rows.value.length === 0 && states.value.some(s => s === 'loading' || s === 'idle'),
  )

  /** Every source failed, so the empty list says nothing. */
  const unavailable = computed(() =>
    rows.value.length === 0 && states.value.length > 0 && states.value.every(s => s === 'error'),
  )

  const asOf = computed(() =>
    new Date().toLocaleDateString(intlLocale, { day: 'numeric', month: 'short', year: 'numeric' }),
  )

  onMounted(() => load())

  watch(() => companyStore.currentCompanyId, () => load(true))

  function retry() {
    if (allowed.value.invoices && statsState.value === 'error') options.refetchStats?.()
    if (allowed.value.sync && syncState.value === 'error') syncStore.fetchStatus()
    load(true)
  }

  return { rows, visibleRows, extraRows, loading, unavailable, asOf, retry, reload: load }
}
