<script setup lang="ts">
import type { SortingState } from '@tanstack/vue-table'
import type { Invoice, ValidationResponse } from '~/types'
import type { InvoiceDirection } from '~/types/enums'
import type { InvoiceEfacturaState, InvoiceEfacturaStateFilter, InvoicePaymentStateFilter, InvoiceListDirectionSummary } from '~/stores/invoices'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('invoices.title') })
const router = useRouter()
const route = useRoute()
const toast = useToast()
const invoicesStore = useInvoiceStore()
const companyStore = useCompanyStore()
const seriesStore = useDocumentSeriesStore()
const { can } = usePermissions()
const { formatDate, formatMonthYear } = useDate()
const { dayMonth, number: formatCount } = useInsightsFormat()

// ── Date helpers ──────────────────────────────────────────────────
function formatDateISO(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/** Today as YYYY-MM-DD, refreshed on every load so a tab left open overnight moves on. */
const today = ref(formatDateISO(new Date()))

function daysBetween(fromIso: string, toIso: string): number {
  return Math.round((Date.parse(`${toIso}T12:00:00Z`) - Date.parse(`${fromIso}T12:00:00Z`)) / 86_400_000)
}

// ── Filter state (initialised from URL query when available) ─────
type Direction = 'outgoing' | 'incoming' | 'all'
const PAYMENT_STATES: InvoicePaymentStateFilter[] = ['open', 'partial', 'overdue']
const EFACTURA_STATES: InvoiceEfacturaStateFilter[] = ['not_sent', 'rejected']

const thisMonth = resolveDatePreset('thisMonth')!

function directionFromQuery(value: unknown): Direction {
  return value === 'incoming' || value === 'all' ? value : 'outgoing'
}

const page = ref(Number(route.query.page) || 1)
const limit = ref(PAGINATION.DEFAULT_LIMIT)
const search = ref((route.query.search as string) || '')
const statusFilter = ref((route.query.status as string) || 'all')
// The list opens on issued invoices; "all" is one click away.
const activeDirection = ref<Direction>(directionFromQuery(route.query.direction))
const paidFilter = ref((route.query.paid as string) || 'all')
const paymentState = ref<InvoicePaymentStateFilter | null>(PAYMENT_STATES.includes(route.query.paymentState as any) ? route.query.paymentState as InvoicePaymentStateFilter : null)
const efacturaState = ref<InvoiceEfacturaStateFilter | null>(EFACTURA_STATES.includes(route.query.efacturaState as any) ? route.query.efacturaState as InvoiceEfacturaStateFilter : null)
const seriesFilter = ref((route.query.seriesId as string) || '')
// Every currency by default: the figures are kept per currency, so the list no longer needs one.
const currencyFilter = ref((route.query.currency as string) || '')
// The list opens on the current month, except when the URL asks for every period or carries a
// search without dates: a search looks in every period (see alignDatesWithSearch).
function datesFromQuery(q: typeof route.query) {
  const explicit = !!(q.dateFrom || q.dateTo || q.datePreset)
  const preset = (q.datePreset as string) || (q.search && !explicit ? 'all' : 'thisMonth')
  const everyPeriod = preset === 'all'
  // A link that names a preset without dates (datePreset=lastQuarter) gets that preset's range.
  const named = resolveDatePreset(preset) ?? thisMonth
  return {
    preset,
    from: (q.dateFrom as string) || (everyPeriod ? '' : named.from),
    to: (q.dateTo as string) || (everyPeriod ? '' : named.to),
  }
}
const initialDates = datesFromQuery(route.query)
const dateFrom = ref(initialDates.from)
const dateTo = ref(initialDates.to)
const activeDatePreset = ref(initialDates.preset)
const vatTotalMin = ref((route.query.vatTotalMin as string) || '')
const vatTotalMax = ref((route.query.vatTotalMax as string) || '')
const totalMin = ref((route.query.totalMin as string) || '')
const totalMax = ref((route.query.totalMax as string) || '')

const sorting = ref<SortingState>(
  route.query.sort
    ? [{ id: route.query.sort as string, desc: route.query.order === 'desc' }]
    : [],
)

/** Query params that open a slideover; the list keeps them while its filters change. */
const SLIDEOVER_PARAMS = ['create', 'edit', 'refundOf', 'copyOf', 'clientId', 'productId'] as const

/** The URL query that describes the current filters. */
function filtersQuery(): Record<string, string> {
  const q: Record<string, string> = {}
  if (search.value) q.search = search.value
  if (statusFilter.value !== 'all') q.status = statusFilter.value
  if (activeDirection.value !== 'outgoing') q.direction = activeDirection.value
  if (paidFilter.value !== 'all') q.paid = paidFilter.value
  if (paymentState.value) q.paymentState = paymentState.value
  if (efacturaState.value) q.efacturaState = efacturaState.value
  if (seriesFilter.value) q.seriesId = seriesFilter.value
  if (currencyFilter.value) q.currency = currencyFilter.value
  if (dateFrom.value) q.dateFrom = dateFrom.value
  if (dateTo.value) q.dateTo = dateTo.value
  if (activeDatePreset.value && activeDatePreset.value !== 'thisMonth') q.datePreset = activeDatePreset.value
  if (vatTotalMin.value) q.vatTotalMin = vatTotalMin.value
  if (vatTotalMax.value) q.vatTotalMax = vatTotalMax.value
  if (totalMin.value) q.totalMin = totalMin.value
  if (totalMax.value) q.totalMax = totalMax.value
  if (page.value > 1) q.page = String(page.value)
  const firstSort = sorting.value[0]
  if (firstSort) {
    q.sort = firstSort.id
    q.order = firstSort.desc ? 'desc' : 'asc'
  }

  for (const key of SLIDEOVER_PARAMS) {
    const v = route.query[key]
    if (v) q[key] = String(v)
  }
  return q
}

function queryKey(q: Record<string, unknown>): string {
  return JSON.stringify(Object.keys(q).filter(k => q[k] != null && q[k] !== '').sort().map(k => [k, String(q[k])]))
}

/**
 * The last queries this page wrote. The route watcher skips them, so a quick second change is
 * not undone when the URL of the first one lands.
 */
const ownWrites: string[] = []

/** Writes the filters to the URL without adding a history entry. */
function syncFiltersToUrl() {
  const q = filtersQuery()
  const key = queryKey(q)
  if (key === queryKey(route.query)) return
  ownWrites.push(key)
  if (ownWrites.length > 5) ownWrites.shift()
  router.replace({ query: q })
}

// ── Quick date presets ────────────────────────────────────────────
// The ranges come from utils/datePresets.ts. Order: the short spans first, then the calendar ones.
const datePresets = computed<{ label: string, value: FixedDatePreset }[]>(() =>
  FIXED_DATE_PRESETS.map(value => ({ label: $t(`invoices.datePresets.${value}`), value })),
)

// A quarter or a month of a chosen year (an accountant closing T3 2025 or March of last year).
const pickerYear = ref(Number(/^(?:quarter|month):(\d{4})-/.exec(activeDatePreset.value)?.[1]) || new Date().getFullYear())
const yearOptions = computed(() => {
  const current = new Date().getFullYear()
  return Array.from({ length: 6 }, (_, i) => ({ label: String(current - i), value: current - i }))
})
const monthOptions = computed(() =>
  Array.from({ length: 12 }, (_, i) => ({
    label: new Intl.DateTimeFormat(intlLocale, { month: 'long' }).format(new Date(2000, i, 1)),
    value: i + 1,
  })),
)
const pickerMonth = computed({
  get: () => {
    const m = /^month:(\d{4})-(\d{2})$/.exec(activeDatePreset.value)
    return m && Number(m[1]) === pickerYear.value ? Number(m[2]) : undefined
  },
  set: (value: number | undefined) => {
    if (value) applyDatePreset(monthPreset(pickerYear.value, value))
  },
})

function setDatePreset(value: string) {
  const range = resolveDatePreset(value)
  if (!range) return
  activeDatePreset.value = value
  dateFrom.value = range.from
  dateTo.value = range.to
}

function applyDatePreset(value: string) {
  widenedForSearch = false
  setDatePreset(value)
  onFiltersChanged()
}

function onDateManualChange() {
  activeDatePreset.value = 'custom'
  widenedForSearch = false
  onFiltersChanged()
}

// Typing a search while the list still shows its default month widens it to every period,
// otherwise an invoice from another month looks missing. Clearing the search brings the month
// back. A period the user picked is left alone.
let widenedForSearch = false
function alignDatesWithSearch() {
  const searching = search.value.trim() !== ''
  if (searching && activeDatePreset.value === 'thisMonth') {
    widenedForSearch = true
    setDatePreset('all')
  }
  else if (!searching && widenedForSearch) {
    widenedForSearch = false
    if (activeDatePreset.value === 'all') setDatePreset('thisMonth')
  }
}

/** How the selected period reads in a sentence: a month, a year, a range, or every period. */
const period = computed<{ kind: 'month' | 'year' | 'range' | 'all', label: string }>(() => {
  const from = dateFrom.value
  const to = dateTo.value
  if (!from && !to) return { kind: 'all', label: $t('invoices.list.period.all') }
  if (from && to) {
    const [fy, fm, fd] = from.split('-').map(Number)
    const lastOfMonth = formatDateISO(new Date(fy!, fm!, 0))
    if (fd === 1 && to === lastOfMonth) return { kind: 'month', label: formatMonthYear(`${from}T12:00:00Z`) }
    if (from.endsWith('-01-01') && to === `${fy}-12-31`) return { kind: 'year', label: String(fy) }
    return { kind: 'range', label: `${formatDate(`${from}T12:00:00Z`)} - ${formatDate(`${to}T12:00:00Z`)}` }
  }
  return from
    ? { kind: 'range', label: $t('invoices.list.period.since', { date: formatDate(`${from}T12:00:00Z`) }) }
    : { kind: 'range', label: $t('invoices.list.period.until', { date: formatDate(`${to}T12:00:00Z`) }) }
})

// ── Other filters (the "currency, series" popover) ────────────────
const otherFilterCount = computed(() => [
  currencyFilter.value,
  seriesFilter.value,
  statusFilter.value !== 'all' && statusFilter.value !== 'draft' ? statusFilter.value : '',
  paidFilter.value !== 'all' ? paidFilter.value : '',
  vatTotalMin.value || vatTotalMax.value,
  totalMin.value || totalMax.value,
].filter(Boolean).length)

const statusOptions = computed(() => [
  { label: $t('common.all'), value: 'all' },
  { label: $t('documentStatus.draft'), value: 'draft' },
  { label: $t('documentStatus.issued'), value: 'issued' },
  { label: $t('documentStatus.synced'), value: 'synced' },
  { label: $t('documentStatus.validated'), value: 'validated' },
  { label: $t('documentStatus.rejected'), value: 'rejected' },
  { label: $t('documentStatus.sent_to_provider'), value: 'sent_to_provider' },
  { label: $t('documentStatus.cancelled'), value: 'cancelled' },
  { label: $t('documentStatus.refund'), value: 'refund' },
])

const paidOptions = computed(() => [
  { label: $t('common.all'), value: 'all' },
  { label: $t('invoices.filterPaid'), value: 'paid' },
  { label: $t('invoices.filterUnpaid'), value: 'unpaid' },
])

const currencyOptions = computed(() => [
  { label: $t('invoices.list.filters.allCurrencies'), value: 'all' },
  ...invoicesStore.distinctCurrencies.map(c => ({ label: c, value: c })),
])

const seriesOptions = computed(() => [
  { label: $t('invoices.list.filters.allSeries'), value: 'all' },
  ...seriesStore.items
    .filter(s => s.type === 'invoice' || s.type === 'credit_note')
    .map(s => ({ label: s.prefix, value: s.id })),
])

// The selects cannot hold an empty string, so "all" stands in for it.
const currencySel = computed({
  get: () => currencyFilter.value || 'all',
  set: (v: string) => { currencyFilter.value = v === 'all' ? '' : v },
})
const seriesSel = computed({
  get: () => seriesFilter.value || 'all',
  set: (v: string) => { seriesFilter.value = v === 'all' ? '' : v },
})

function clearOtherFilters() {
  currencyFilter.value = ''
  seriesFilter.value = ''
  if (statusFilter.value !== 'draft') statusFilter.value = 'all'
  paidFilter.value = 'all'
  vatTotalMin.value = ''
  vatTotalMax.value = ''
  totalMin.value = ''
  totalMax.value = ''
  onFiltersChanged()
}

// ── Direction and quick filters ───────────────────────────────────
const directionOptions = computed(() => [
  { value: 'outgoing' as const, label: $t('invoices.list.direction.outgoing') },
  { value: 'incoming' as const, label: $t('invoices.list.direction.incoming') },
  { value: 'all' as const, label: $t('invoices.list.direction.all') },
])

function setDirection(dir: Direction) {
  if (activeDirection.value === dir) return
  activeDirection.value = dir
  // Nothing is submitted to ANAF for a received invoice, so those chips have nothing to show.
  if (dir === 'incoming') efacturaState.value = null
  clearSelection()
  onFiltersChanged()
}

type ChipKey = 'all' | 'draft' | 'open' | 'partial' | 'overdue' | 'notSent' | 'rejected'

const quickFilters = computed(() => {
  const c = invoicesStore.counts
  const dir = activeDirection.value
  const noChip = statusFilter.value === 'all' && !paymentState.value && !efacturaState.value
  const chips: Array<{ key: ChipKey, label: string, count?: number, alert?: boolean, active: boolean }> = [
    { key: 'all', label: $t('invoices.list.chips.all'), count: c?.all, active: noChip },
  ]
  if (dir !== 'incoming') {
    chips.push({ key: 'draft', label: $t('invoices.list.chips.draft'), count: c?.draft, active: statusFilter.value === 'draft' })
  }
  chips.push(
    { key: 'open', label: $t(`invoices.list.chips.open.${dir}`), count: c?.open, active: paymentState.value === 'open' },
    { key: 'partial', label: $t('invoices.list.chips.partial'), count: c?.partial, active: paymentState.value === 'partial' },
    { key: 'overdue', label: $t('invoices.list.chips.overdue'), count: c?.overdue, alert: true, active: paymentState.value === 'overdue' },
  )
  if (dir !== 'incoming') {
    chips.push(
      { key: 'notSent', label: $t('invoices.list.chips.notSent'), count: c?.notSent, active: efacturaState.value === 'not_sent' },
      { key: 'rejected', label: $t('invoices.list.chips.rejected'), count: c?.rejected, alert: true, active: efacturaState.value === 'rejected' },
    )
  }
  return chips
})

/** One quick filter at a time; clicking the active one goes back to all invoices. */
function applyQuickFilter(key: ChipKey) {
  const wasActive = quickFilters.value.find(c => c.key === key)?.active
  if (statusFilter.value === 'draft' || key === 'all') statusFilter.value = 'all'
  paymentState.value = null
  efacturaState.value = null
  if (!wasActive) {
    if (key === 'draft') statusFilter.value = 'draft'
    if (key === 'open' || key === 'partial' || key === 'overdue') paymentState.value = key
    if (key === 'notSent') efacturaState.value = 'not_sent'
    if (key === 'rejected') efacturaState.value = 'rejected'
  }
  onFiltersChanged()
}

/** Every overdue invoice, whatever its issue date: the figure above counts all of them. */
function showAllOverdue() {
  if (statusFilter.value === 'draft') statusFilter.value = 'all'
  efacturaState.value = null
  paymentState.value = 'overdue'
  widenedForSearch = false
  setDatePreset('all')
  onFiltersChanged()
}

const hasActiveFilters = computed(() =>
  !!search.value
  || statusFilter.value !== 'all'
  || !!paymentState.value
  || !!efacturaState.value
  || otherFilterCount.value > 0
  || activeDatePreset.value !== 'thisMonth',
)

function resetAllFilters() {
  search.value = ''
  statusFilter.value = 'all'
  paidFilter.value = 'all'
  paymentState.value = null
  efacturaState.value = null
  seriesFilter.value = ''
  currencyFilter.value = ''
  vatTotalMin.value = ''
  vatTotalMax.value = ''
  totalMin.value = ''
  totalMax.value = ''
  widenedForSearch = false
  setDatePreset('thisMonth')
  onFiltersChanged()
}

// ── Figures above the list ────────────────────────────────────────
interface Amount { amount: string, currency: string }
interface Figure {
  key: string
  label: string
  amounts: Amount[]
  note: string
  alert?: boolean
  /** Shown on wider screens only; the phone keeps the first two figures. */
  wideOnly?: boolean
  onNote?: () => void
}

const defaultCurrency = computed(() => companyStore.currentCompany?.defaultCurrency || 'RON')

function orZero(amounts: Amount[]): Amount[] {
  return amounts.length ? amounts : [{ amount: '0', currency: defaultCurrency.value }]
}

function openFigure(side: InvoiceListDirectionSummary | undefined, key: string, label: string): Figure {
  const open = side?.open ?? []
  const count = open.reduce((n, o) => n + o.invoiceCount, 0)
  return { key, label, amounts: orZero(open.map(o => ({ amount: o.amount, currency: o.currency }))), note: $t('invoices.list.figures.openNote', { count }, count) }
}

function overdueFigure(side: InvoiceListDirectionSummary | undefined): Figure {
  const late = (side?.open ?? []).filter(o => o.overdueCount > 0)
  const count = late.reduce((n, o) => n + o.overdueCount, 0)
  const oldest = late.map(o => o.oldestOverdueDueDate).filter((d): d is string => !!d).sort()[0]
  return {
    key: 'overdue',
    label: $t('invoices.list.figures.overdue'),
    amounts: orZero(late.map(o => ({ amount: o.overdueAmount, currency: o.currency }))),
    note: count && oldest
      ? $t('invoices.list.figures.overdueNote', { count, date: formatDate(`${oldest}T12:00:00Z`) }, count)
      : $t('invoices.list.figures.overdueNone'),
    alert: count > 0,
    onNote: count ? showAllOverdue : undefined,
  }
}

function invoicedFigure(side: InvoiceListDirectionSummary | undefined, dir: 'outgoing' | 'incoming'): Figure {
  const rows = side?.invoiced ?? []
  const count = rows.reduce((n, r) => n + r.invoiceCount, 0)
  return {
    key: 'invoiced',
    label: $t(`invoices.list.figures.${dir === 'outgoing' ? 'invoiced' : 'purchased'}.${period.value.kind}`, { period: period.value.label }),
    amounts: orZero(rows.map(r => ({ amount: r.net, currency: r.currency }))),
    note: $t('invoices.list.figures.invoicedNote', { count }, count),
    wideOnly: true,
  }
}

const figures = computed<Figure[] | null>(() => {
  const s = invoicesStore.summary
  if (!s) return null
  const dir = activeDirection.value
  if (dir === 'all') {
    // Receivables and payables side by side, never added together.
    const out = openFigure(s.outgoing, 'receivable', $t('invoices.list.figures.receivable'))
    const inc = openFigure(s.incoming, 'payable', $t('invoices.list.figures.payable'))
    for (const [fig, side] of [[out, s.outgoing], [inc, s.incoming]] as const) {
      const late = overdueFigure(side)
      if (late.alert) {
        fig.note = $t('invoices.list.figures.ofWhichOverdue', { amount: late.amounts.map(a => formatMoney(a.amount, a.currency)).join(', ') })
        fig.alert = true
        fig.onNote = showAllOverdue
      }
    }
    return [out, inc, invoicedFigure(s.outgoing, 'outgoing')]
  }
  return [
    openFigure(s[dir], 'open', $t(`invoices.list.figures.${dir === 'outgoing' ? 'receivable' : 'payable'}`)),
    overdueFigure(s[dir]),
    invoicedFigure(s[dir], dir),
  ]
})

// ── Create/Edit slideover state ───────────────────────────────────
const formSlideoverOpen = ref(false)
const formSlideoverTitle = ref('')
const formEditInvoice = ref<Invoice | null>(null)
const formRefundOf = ref<string | undefined>(undefined)
const formCopyOf = ref<string | undefined>(undefined)
const formPrefillClientId = ref<string | undefined>(undefined)
const formPrefillProductId = ref<string | undefined>(undefined)

function openCreateSlideover(clientId?: string, productId?: string) {
  formEditInvoice.value = null
  formRefundOf.value = undefined
  formCopyOf.value = undefined
  formPrefillClientId.value = clientId
  formPrefillProductId.value = productId
  formSlideoverTitle.value = $t('invoices.newInvoice')
  formSlideoverOpen.value = true
}

function onFormSaved(invoice: Invoice, validation: ValidationResponse | null) {
  formSlideoverOpen.value = false
  toast.add({
    title: formEditInvoice.value ? $t('invoices.updateSuccess') : $t('invoices.createSuccess'),
    color: 'success',
    icon: 'i-lucide-check',
  })
  fetchInvoices()
  router.push(`/invoices/${invoice.id}`)
}

async function openEditSlideover(uuid: string) {
  const invoice = await invoicesStore.fetchInvoice(uuid)
  if (!invoice) {
    toast.add({ title: $t('common.error'), color: 'error' })
    return
  }
  if (invoice.status !== 'draft') {
    toast.add({ title: $t('invoices.notEditable'), color: 'warning' })
    router.replace(`/invoices/${uuid}`)
    return
  }
  formEditInvoice.value = invoice
  formRefundOf.value = undefined
  formCopyOf.value = undefined
  formSlideoverTitle.value = $t('invoices.editInvoice')
  formSlideoverOpen.value = true
}

function openCopySlideover(uuid: string) {
  formEditInvoice.value = null
  formRefundOf.value = undefined
  formCopyOf.value = uuid
  formSlideoverTitle.value = $t('invoices.copyInvoice')
  formSlideoverOpen.value = true
}

function openRefundSlideover(uuid: string) {
  formEditInvoice.value = null
  formCopyOf.value = undefined
  formRefundOf.value = uuid
  formSlideoverTitle.value = $t('invoices.createRefund')
  formSlideoverOpen.value = true
}

function checkSlideoverQueryParams() {
  const refundOfParam = route.query.refundOf as string | undefined
  const copyOfParam = route.query.copyOf as string | undefined
  const editParam = route.query.edit as string | undefined
  if (refundOfParam) {
    openRefundSlideover(refundOfParam)
  }
  else if (copyOfParam) {
    openCopySlideover(copyOfParam)
  }
  else if (editParam) {
    openEditSlideover(editParam)
  }
  else if (route.query.create) {
    openCreateSlideover(route.query.clientId as string | undefined, route.query.productId as string | undefined)
  }
}

// ── Row state: payment and e-Factura ──────────────────────────────
type PaymentState = 'none' | 'paid' | 'partial' | 'unpaid'
interface PaymentInfo { state: PaymentState, overdue: boolean, daysOverdue: number, balance: number }

/**
 * Payment comes from the amounts, not from the document status. Drafts, cancelled invoices and
 * credit notes have nothing to collect. Overdue sits on top of unpaid or partly paid.
 */
function paymentInfo(inv: Invoice): PaymentInfo {
  const none: PaymentInfo = { state: 'none', overdue: false, daysOverdue: 0, balance: 0 }
  if (inv.status === 'draft' || inv.status === 'cancelled' || Number(inv.total) <= 0) return none
  const balance = Number(inv.balance ?? (Number(inv.total) - Number(inv.amountPaid || 0)))
  if (inv.paidAt || balance <= 0) return { ...none, state: 'paid' }
  const due = inv.dueDate?.slice(0, 10)
  const overdue = !!due && due < today.value
  return {
    state: Number(inv.amountPaid) > 0 ? 'partial' : 'unpaid',
    overdue,
    daysOverdue: overdue ? daysBetween(due!, today.value) : 0,
    balance,
  }
}

/** The server reports it per row; the fallback covers a row that arrived without it. */
function efacturaStateOf(inv: Invoice): InvoiceEfacturaState {
  const known = invoicesStore.efacturaStates[inv.id]
  if (known) return known
  if (inv.status === 'draft') return 'draft'
  if (inv.status === 'cancelled') return 'cancelled'
  if (inv.direction === 'incoming') return inv.status === 'synced' ? 'received' : 'manual'
  if (inv.status === 'rejected') return 'rejected'
  if (inv.status === 'sent_to_provider') return 'processing'
  if (inv.status === 'validated' || inv.status === 'synced') return 'validated'
  if (['issued', 'refund', 'refunded'].includes(inv.status)) return inv.scheduledSendAt ? 'scheduled' : 'not_sent'
  return 'none'
}

type BadgeColor = 'primary' | 'secondary' | 'success' | 'info' | 'warning' | 'error' | 'neutral'

const EFACTURA_COLORS: Record<InvoiceEfacturaState, BadgeColor> = {
  draft: 'neutral',
  not_sent: 'warning',
  scheduled: 'neutral',
  processing: 'info',
  validated: 'success',
  rejected: 'error',
  received: 'neutral',
  imported: 'neutral',
  manual: 'neutral',
  cancelled: 'neutral',
  none: 'neutral',
}

function efacturaBadge(inv: Invoice): { label: string, color: BadgeColor } | null {
  const state = efacturaStateOf(inv)
  if (state === 'cancelled' || state === 'none') return null
  const label = state === 'scheduled' && inv.scheduledSendAt
    ? $t('invoices.list.efactura.scheduledOn', { date: dayMonth(inv.scheduledSendAt) })
    : $t(`invoices.list.efactura.${state}`)
  return { label, color: EFACTURA_COLORS[state] }
}

function paymentBadge(inv: Invoice): { label: string, color: BadgeColor } | null {
  const p = paymentInfo(inv)
  if (p.state === 'none') return null
  if (p.state === 'paid') {
    return { label: inv.paidAt ? $t('invoices.list.payment.paidOn', { date: dayMonth(inv.paidAt) }) : $t('invoices.list.payment.paid'), color: 'success' }
  }
  if (p.state === 'partial') return { label: $t('invoices.list.payment.partial'), color: 'warning' }
  return p.overdue
    ? { label: $t('invoices.list.payment.overdue'), color: 'error' }
    : { label: $t('invoices.list.payment.unpaid'), color: 'neutral' }
}

/** The line under the total: what is left to pay and for how long it is overdue. */
function balanceLine(inv: Invoice): { text: string, alert: boolean } | null {
  const p = paymentInfo(inv)
  const late = p.overdue ? $t('invoices.list.overdueFor', { count: p.daysOverdue }, p.daysOverdue) : ''
  if (p.state === 'partial') {
    const rest = $t('invoices.list.remaining', { amount: formatPlainMoney(p.balance) })
    return { text: late ? `${rest} · ${late}` : rest, alert: p.overdue }
  }
  if (p.state === 'unpaid' && p.overdue) return { text: late, alert: true }
  return null
}

function isDueDateLate(inv: Invoice): boolean {
  return paymentInfo(inv).overdue
}

// ── Row actions ────────────────────────────────────────────────────
function getRowActions(inv: Invoice) {
  const group: any[] = []

  if (inv.status === 'draft' && can(P.INVOICE_EDIT)) {
    group.push({
      label: $t('common.edit'),
      icon: 'i-lucide-pencil',
      onSelect: () => openEditSlideover(inv.id),
    })
  }

  if (can(P.INVOICE_CREATE)) {
    group.push({
      label: $t('common.copy'),
      icon: 'i-lucide-copy',
      onSelect: () => openCopySlideover(inv.id),
    })
  }

  // The payment endpoints check the payment permissions, so the menu does too.
  if (!['draft', 'cancelled'].includes(inv.status) && Number(inv.total) >= 0) {
    if (!inv.paidAt && can(P.PAYMENT_CREATE)) {
      group.push({
        label: $t('bulk.markPaid'),
        icon: 'i-lucide-circle-check',
        onSelect: () => handleRowMarkPaid(inv.id),
      })
    }
    if ((inv.paidAt || Number(inv.amountPaid) > 0) && can(P.PAYMENT_DELETE)) {
      group.push({
        label: $t('bulk.markUnpaid'),
        icon: 'i-lucide-circle-x',
        onSelect: () => handleRowMarkUnpaid(inv.id),
      })
    }
  }

  if (inv.status !== 'draft') {
    group.push({
      label: $t('invoices.downloadPdf'),
      icon: 'i-lucide-download',
      onSelect: () => handleRowDownloadPdf(inv),
    })
  }

  const corrections: any[] = []
  if (['validated', 'synced', 'issued', 'sent_to_provider'].includes(inv.status) && inv.direction === 'outgoing' && !inv.parentDocumentId && can(P.INVOICE_REFUND)) {
    corrections.push({
      label: $t('common.refund'),
      icon: 'i-lucide-file-minus',
      onSelect: () => openRefundSlideover(inv.id),
    })
  }

  // Cancel only for issued (backend rejects cancel on sent-to-provider / validated
  // and on issued invoices already uploaded to ANAF).
  if (inv.status === 'issued' && can(P.INVOICE_CANCEL)) {
    corrections.push({
      label: $t('bulk.cancel'),
      icon: 'i-lucide-x-circle',
      onSelect: () => openRowCancelConfirm(inv.id),
    })
  }

  if (['draft', 'cancelled'].includes(inv.status) && can(P.INVOICE_DELETE)) {
    corrections.push({
      label: $t('common.delete'),
      icon: 'i-lucide-trash-2',
      color: 'error',
      onSelect: () => handleDeleteInvoice(inv.id),
    })
  }

  return [group, corrections].filter(g => g.length)
}

async function handleDeleteInvoice(uuid: string) {
  const success = await invoicesStore.deleteInvoice(uuid)
  if (success) {
    toast.add({ title: $t('invoices.deleteSuccess'), color: 'success' })
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('invoices.deleteError'), color: 'error' })
  }
}

// The bulk endpoints answer 200 with per-invoice errors, so a single row reads its own error.
async function handleRowMarkPaid(uuid: string) {
  const result = await invoicesStore.bulkMarkPaid([uuid])
  const failure = result ? result.errors[0]?.error : invoicesStore.error
  if (result && result.marked > 0) {
    toast.add({ title: $t('bulk.markPaidSuccess', { count: 1 }), color: 'success' })
    await fetchInvoices()
  }
  else {
    toast.add({ title: $t('invoices.list.rowPaymentFailed'), description: failure || undefined, color: 'error' })
  }
}

async function handleRowMarkUnpaid(uuid: string) {
  const result = await invoicesStore.bulkMarkUnpaid([uuid])
  const failure = result ? result.errors[0]?.error : invoicesStore.error
  if (result && result.unmarked > 0) {
    toast.add({ title: $t('bulk.markUnpaidSuccess', { count: 1 }), color: 'success' })
    await fetchInvoices()
  }
  else {
    toast.add({ title: $t('invoices.list.rowUnpaidFailed'), description: failure || undefined, color: 'error' })
  }
}

async function handleRowDownloadPdf(inv: Invoice) {
  const blob = await invoicesStore.downloadPdf(inv.id)
  if (!blob) {
    toast.add({ title: invoicesStore.error || $t('invoices.pdfError'), color: 'error' })
    return
  }
  // The server answers 202 with JSON while the PDF is still being generated.
  if (blob.type === 'application/json') {
    toast.add({ title: $t('invoices.pdfGenerating'), description: $t('invoices.pdfGeneratingDescription'), icon: 'i-lucide-loader-2', color: 'info' })
    return
  }
  downloadBlob(blob, `invoice-${inv.number || 'download'}.pdf`)
}

const rowCancelId = ref<string | null>(null)
const rowCancelConfirmOpen = ref(false)
const rowCancelLoading = ref(false)

function openRowCancelConfirm(uuid: string) {
  rowCancelId.value = uuid
  rowCancelConfirmOpen.value = true
}

async function handleRowCancel() {
  if (!rowCancelId.value) return
  rowCancelLoading.value = true
  const result = await invoicesStore.cancelInvoice(rowCancelId.value)
  rowCancelLoading.value = false
  rowCancelConfirmOpen.value = false
  rowCancelId.value = null
  if (result) {
    toast.add({ title: $t('bulk.cancelSuccess', { count: 1 }), color: 'success' })
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
}

// ── Selection ──────────────────────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(
  computed(() => invoicesStore.items),
)

const bulkLoading = ref(false)

const finalizeConfirmOpen = ref(false)
const deleteConfirmOpen = ref(false)
const cancelConfirmOpen = ref(false)
const stornoConfirmOpen = ref(false)
const markPaidConfirmOpen = ref(false)
const markUnpaidConfirmOpen = ref(false)
const emailConfirmOpen = ref(false)
const emailResultOpen = ref(false)
const emailResult = ref<{ queued: number, failed: number, reasons: Array<{ message: string, count: number }> }>({ queued: 0, failed: 0, reasons: [] })
const qrPayModalOpen = ref(false)

const eligibleForFinalize = computed(() =>
  invoicesStore.items.filter(i => selectedIds.value.includes(i.id) && i.status === 'draft' && i.direction === 'outgoing'),
)

const eligibleForDelete = computed(() =>
  invoicesStore.items.filter(i => selectedIds.value.includes(i.id) && ['draft', 'cancelled'].includes(i.status)),
)

const eligibleForCancel = computed(() =>
  invoicesStore.items.filter(i => selectedIds.value.includes(i.id) && ['draft', 'issued'].includes(i.status)),
)

const eligibleForStorno = computed(() =>
  invoicesStore.items.filter(i =>
    selectedIds.value.includes(i.id)
    && ['issued', 'sent_to_provider', 'validated', 'synced'].includes(i.status)
    && i.direction === 'outgoing'
    && !i.parentDocumentId,
  ),
)

const eligibleForMarkPaid = computed(() =>
  invoicesStore.items.filter(i =>
    selectedIds.value.includes(i.id)
    && !i.paidAt
    && !['draft', 'cancelled'].includes(i.status)
    && Number(i.total) >= 0,
  ),
)

const eligibleForMarkUnpaid = computed(() =>
  invoicesStore.items.filter(i =>
    selectedIds.value.includes(i.id)
    && (i.paidAt || parseFloat(i.amountPaid) > 0)
    && !['draft', 'cancelled'].includes(i.status)
    && Number(i.total) >= 0,
  ),
)

// Same rule as the single send: outgoing, neither draft nor cancelled.
const eligibleForEmail = computed(() =>
  invoicesStore.items.filter(i =>
    selectedIds.value.includes(i.id)
    && i.direction === 'outgoing'
    && !['draft', 'cancelled'].includes(i.status),
  ),
)

const selectedIncomingUnpaid = computed(() =>
  invoicesStore.items.filter(i =>
    selectedIds.value.includes(i.id)
    && i.direction === 'incoming'
    && !['draft', 'cancelled'].includes(i.status)
    && Number(i.balance || 0) > 0,
  ),
)

function invoicePayIban(inv: typeof selectedIncomingUnpaid.value[number]) {
  return inv.payeeBankAccount || inv.supplier?.bankAccount || null
}

const qrPayWithIban = computed(() =>
  selectedIncomingUnpaid.value.filter(i => isValidIban(invoicePayIban(i))),
)

const qrPaySupplierIds = computed(() => {
  const ids = new Set<string>()
  for (const inv of qrPayWithIban.value) {
    if (inv.supplier?.id) ids.add(inv.supplier.id)
  }
  return ids
})

const qrPayMixedCurrency = computed(() => {
  const currencies = new Set(qrPayWithIban.value.map(i => i.currency))
  return currencies.size > 1
})

const qrPayDisabled = computed(() =>
  qrPayWithIban.value.length === 0
  || qrPaySupplierIds.value.size > 1
  || qrPayMixedCurrency.value,
)

const qrPayTooltip = computed(() => {
  if (selectedIncomingUnpaid.value.length === 0) return ''
  if (qrPayWithIban.value.length === 0) return $t('qrPay.noIban')
  if (qrPaySupplierIds.value.size > 1) return $t('qrPay.differentSuppliers')
  if (qrPayMixedCurrency.value) return $t('qrPay.differentCurrencies')
  return ''
})

/** Storno and cancellation are rare and hard to undo, so they sit behind a second menu. */
const bulkSecondaryActions = computed(() => {
  const items: any[] = []
  if (can(P.INVOICE_REFUND) && eligibleForStorno.value.length > 0) {
    items.push({ label: `${$t('bulk.storno')} (${eligibleForStorno.value.length})`, icon: 'i-lucide-file-minus', onSelect: () => { stornoConfirmOpen.value = true } })
  }
  if (can(P.INVOICE_CANCEL) && eligibleForCancel.value.length > 0) {
    items.push({ label: `${$t('bulk.cancel')} (${eligibleForCancel.value.length})`, icon: 'i-lucide-x-circle', onSelect: () => { cancelConfirmOpen.value = true } })
  }
  return items.length ? [items] : []
})

/** The numbers a confirmation names, so the user sees what the action touches. */
const PREVIEW_LIMIT = 8
function previewNumbers(list: Invoice[]): { shown: string[], more: number } {
  return {
    shown: list.slice(0, PREVIEW_LIMIT).map(i => `${i.number} · ${getCounterparty(i)}`),
    more: Math.max(0, list.length - PREVIEW_LIMIT),
  }
}

async function handleBulkFinalize() {
  finalizeConfirmOpen.value = false
  if (!eligibleForFinalize.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await invoicesStore.bulkFinalize(eligibleForFinalize.value.map(i => i.id))
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.finalizePartial', { issued: result.issued, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.finalizeSuccess', { count: result.issued }), color: 'success' })
    }
    clearSelection()
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
}

async function handleBulkDelete() {
  deleteConfirmOpen.value = false
  if (!eligibleForDelete.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await invoicesStore.bulkDelete(eligibleForDelete.value.map(i => i.id))
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.deletePartial', { deleted: result.deleted, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.deleteSuccess', { count: result.deleted }), color: 'success' })
    }
    clearSelection()
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
}

async function handleBulkCancel() {
  cancelConfirmOpen.value = false
  if (!eligibleForCancel.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await invoicesStore.bulkCancel(eligibleForCancel.value.map(i => i.id))
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.deletePartial', { deleted: result.cancelled, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.cancelSuccess', { count: result.cancelled }), color: 'success' })
    }
    clearSelection()
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
}

async function handleBulkExportZip() {
  if (!selectedIds.value.length || !requireExport()) return
  bulkLoading.value = true
  const success = await invoicesStore.exportZip(selectedIds.value)
  bulkLoading.value = false
  if (success) {
    toast.add({ title: $t('bulk.exportSuccess'), color: 'info', icon: 'i-lucide-archive' })
  }
}

async function handleBulkStorno() {
  stornoConfirmOpen.value = false
  if (!eligibleForStorno.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await invoicesStore.bulkStorno(eligibleForStorno.value.map(i => i.id))
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.stornoPartial', { created: result.created, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.stornoSuccess', { count: result.created }), color: 'success' })
    }
    clearSelection()
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
}

async function handleBulkMarkPaid() {
  markPaidConfirmOpen.value = false
  if (!eligibleForMarkPaid.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await invoicesStore.bulkMarkPaid(eligibleForMarkPaid.value.map(i => i.id))
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.markPaidPartial', { marked: result.marked, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.markPaidSuccess', { count: result.marked }), color: 'success' })
    }
    clearSelection()
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
  bulkLoading.value = false
}

async function handleBulkMarkUnpaid() {
  markUnpaidConfirmOpen.value = false
  if (!eligibleForMarkUnpaid.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await invoicesStore.bulkMarkUnpaid(eligibleForMarkUnpaid.value.map(i => i.id))
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.markUnpaidPartial', { unmarked: result.unmarked, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.markUnpaidSuccess', { count: result.unmarked }), color: 'success' })
    }
    clearSelection()
    await fetchInvoices()
  }
  else {
    toast.add({ title: invoicesStore.error || $t('common.error'), color: 'error' })
  }
  bulkLoading.value = false
}

const BULK_EMAIL_TRANSLATED_CODES = ['EMAIL_NO_RECIPIENT', 'EMAIL_RECIPIENT_SUPPRESSED', 'EMAIL_DAILY_LIMIT', 'EMAIL_SENDING_PAUSED', 'PLAN_LIMIT']

function groupEmailErrors(errors: Array<{ error: string, code?: string }>) {
  const counts = new Map<string, number>()
  for (const e of errors) {
    const message = e.code && BULK_EMAIL_TRANSLATED_CODES.includes(e.code)
      ? $t(`invoices.list.bulkEmail.errors.${e.code}`)
      : translateApiError(e.error)
    counts.set(message, (counts.get(message) ?? 0) + 1)
  }
  return [...counts].map(([message, count]) => ({ message, count })).sort((a, b) => b.count - a.count)
}

async function handleBulkEmail() {
  emailConfirmOpen.value = false
  if (!eligibleForEmail.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const { queued, errors } = await invoicesStore.bulkEmail(eligibleForEmail.value.map(i => i.id))
  bulkLoading.value = false
  if (errors.length) {
    emailResult.value = { queued, failed: errors.length, reasons: groupEmailErrors(errors) }
    emailResultOpen.value = true
  }
  else {
    toast.add({ title: $t('invoices.list.bulkEmail.queued', { count: queued }, queued), color: 'success', icon: 'i-lucide-mail-check' })
  }
  if (queued > 0) clearSelection()
}

// ── Table ──────────────────────────────────────────────────────────
const loading = computed(() => invoicesStore.loading)
const invoices = computed(() => invoicesStore.items)
const total = computed(() => invoicesStore.total)

const exportItems = computed(() => [[
  {
    label: $t('invoices.exportCsv'),
    icon: 'i-lucide-file-spreadsheet',
    onSelect: exportCsv,
  },
  {
    label: $t('invoices.exportZip'),
    icon: 'i-lucide-archive',
    onSelect: exportZip,
  },
]])

// ── Column visibility ────────────────────────────────────────────
// A new key: the old one stored toggles for columns that are now always shown.
const { visibility: columnVisibility, toggle: toggleColumn, filterColumns, toggleableColumns } = useColumnVisibility('storno:invoices:columns:v2', [
  { key: 'subtotal', label: $t('invoices.subtotal'), default: false },
  { key: 'vatTotal', label: $t('invoices.vatLabel'), default: false },
])

const counterpartyHeader = computed(() => $t(`invoices.list.columns.counterparty.${activeDirection.value}`))

const columns = computed(() => filterColumns([
  { id: 'select', header: '', size: 40, _always: true },
  { id: 'document', header: $t('invoices.list.columns.invoice'), _always: true },
  { id: 'counterparty', header: counterpartyHeader.value, _always: true },
  { id: 'subtotal', header: $t('invoices.subtotal'), _toggle: 'subtotal', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'vatTotal', header: $t('invoices.vatLabel'), _toggle: 'vatTotal', meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'total', header: $t('invoices.total'), _always: true, meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'dueDate', header: $t('invoices.list.columns.dueDate'), _always: true },
  { id: 'efactura', header: $t('invoices.list.columns.efactura'), _always: true },
  { id: 'payment', header: $t('invoices.list.columns.payment'), _always: true },
  { id: 'actions', header: '', size: 50, _always: true },
]))

function getCounterparty(inv: Invoice): string {
  if (inv.direction === 'incoming') {
    return inv.senderName || formatCif(inv.senderCif, inv.supplier?.isVatPayer) || '-'
  }
  return inv.receiverName || formatCif(inv.receiverCif, inv.client?.isVatPayer) || '-'
}

function getCounterpartyCif(inv: Invoice): string {
  return (inv.direction === 'incoming' ? inv.senderCif : inv.receiverCif) || ''
}

/** Flag emoji for a two-letter country code, empty when the code is missing. */
function countryFlag(code: string): string {
  if (!code || code.length !== 2) return ''
  return String.fromCodePoint(...[...code.toUpperCase()].map(c => 0x1F1E6 + c.charCodeAt(0) - 65))
}

function getCounterpartyCountry(inv: Invoice): string {
  return (inv.direction === 'incoming' ? inv.supplier?.country : inv.client?.country) || ''
}

const countryNames = new Intl.DisplayNames([intlLocale], { type: 'region' })
function countryName(code: string): string {
  if (!code || code.length !== 2) return ''
  try { return countryNames.of(code) || code } catch { return code }
}

/** Tax id, plus the country when the partner is abroad. */
function counterpartyDetail(inv: Invoice): string {
  const country = getCounterpartyCountry(inv)
  return [getCounterpartyCif(inv), country && country !== 'RO' ? countryName(country) : ''].filter(Boolean).join(' · ')
}

function formatMoney(amount?: string | number, currency = 'RON') {
  return new Intl.NumberFormat(intlLocale, { style: 'currency', currency }).format(Number(amount || 0))
}

function formatPlainMoney(amount?: string | number) {
  return new Intl.NumberFormat(intlLocale, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(amount || 0))
}

function shortDate(value: string | null | undefined): string {
  return value ? formatDate(`${value.slice(0, 10)}T12:00:00Z`) : '-'
}

const rangeLabel = computed(() => {
  if (!total.value) return ''
  const from = (page.value - 1) * limit.value + 1
  const to = from + invoices.value.length - 1
  return $t(invoicesStore.totalCapped ? 'invoices.list.rangeCapped' : 'invoices.list.range', {
    from: formatCount(from, 0),
    to: formatCount(to, 0),
    total: formatCount(total.value, 0),
  })
})
const lastPage = computed(() => Math.max(1, Math.ceil(total.value / limit.value)))

const onSearchInput = useDebounceFn(() => {
  alignDatesWithSearch()
  onFiltersChanged()
}, 300)

const onRangeFilterInput = useDebounceFn(() => {
  onFiltersChanged()
}, 400)

/** Any filter change starts again from the first page. */
function onFiltersChanged() {
  page.value = 1
  syncFiltersToUrl()
  fetchInvoices()
}

function onPageChange(value: number) {
  page.value = value
  syncFiltersToUrl()
  fetchInvoices()
}

function applySortToStore() {
  const firstSort = sorting.value[0]
  if (firstSort) {
    invoicesStore.sort = firstSort.id
    invoicesStore.order = firstSort.desc ? 'desc' : 'asc'
  }
}

function onRowClick(_e: Event, row: any) {
  router.push(`/invoices/${row.original.id}`)
}

// Export comes with Starter and up: on other plans the menu opens the upgrade modal.
const { upgradeOpen: exportUpgradeOpen, requireExport } = useExportGate()

async function exportCsv() {
  if (!requireExport()) return
  const blob = await invoicesStore.exportCsv()
  if (blob) {
    downloadBlob(blob, 'facturi.csv')
  }
  else if (invoicesStore.error) {
    toast.add({ title: invoicesStore.error, color: 'error' })
  }
}

async function exportZip() {
  if (!requireExport()) return
  const ids = invoices.value.map(i => i.id)
  if (!ids.length) return
  const success = await invoicesStore.exportZip(ids)
  if (success) {
    toast.add({
      title: $t('invoices.exportZipStarted'),
      description: $t('invoices.exportZipStartedDescription'),
      icon: 'i-lucide-archive',
      color: 'info',
    })
  }
}

function downloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}

async function fetchInvoices() {
  today.value = formatDateISO(new Date())
  invoicesStore.setFilters({
    direction: activeDirection.value === 'all' ? null : activeDirection.value as InvoiceDirection,
    status: statusFilter.value !== 'all' ? statusFilter.value as any : null,
    search: search.value,
    isPaid: paidFilter.value === 'paid' ? true : paidFilter.value === 'unpaid' ? false : null,
    dateFrom: dateFrom.value || null,
    dateTo: dateTo.value || null,
    currency: currencyFilter.value || null,
    vatTotalMin: vatTotalMin.value || null,
    vatTotalMax: vatTotalMax.value || null,
    totalMin: totalMin.value || null,
    totalMax: totalMax.value || null,
    paymentState: paymentState.value,
    efacturaState: activeDirection.value === 'incoming' ? null : efacturaState.value,
    seriesId: seriesFilter.value || null,
  })
  invoicesStore.page = page.value
  invoicesStore.limit = limit.value
  applySortToStore()
  await invoicesStore.fetchInvoices()
}

watch(() => companyStore.currentCompanyId, () => {
  sorting.value = []
  invoicesStore.sort = 'issueDate'
  invoicesStore.order = 'desc'
  clearSelection()
  resetAllFilters()
  seriesStore.fetchSeries()
  invoiceRealtime.stop()
  invoiceRealtime.start()
})

const invoiceRealtime = useInvoiceRealtime(() => fetchInvoices())

// Restore filters when the URL changes from outside: back/forward, or a link to the list.
// The queries written by syncFiltersToUrl() are skipped.
watch(() => route.query, (q, old) => {
  // A link that asks for a form while the list is already open.
  const formAsked = (['create', 'edit', 'refundOf', 'copyOf'] as const).some(key => q[key] && q[key] !== old?.[key])
  const key = queryKey(q)
  if (ownWrites.includes(key) || key === queryKey(filtersQuery())) {
    if (formAsked) checkSlideoverQueryParams()
    return
  }
  search.value = (q.search as string) || ''
  statusFilter.value = (q.status as string) || 'all'
  activeDirection.value = directionFromQuery(q.direction)
  paidFilter.value = (q.paid as string) || 'all'
  paymentState.value = PAYMENT_STATES.includes(q.paymentState as any) ? q.paymentState as InvoicePaymentStateFilter : null
  efacturaState.value = EFACTURA_STATES.includes(q.efacturaState as any) ? q.efacturaState as InvoiceEfacturaStateFilter : null
  seriesFilter.value = (q.seriesId as string) || ''
  currencyFilter.value = (q.currency as string) || ''
  const dates = datesFromQuery(q)
  dateFrom.value = dates.from
  dateTo.value = dates.to
  activeDatePreset.value = dates.preset
  widenedForSearch = false
  vatTotalMin.value = (q.vatTotalMin as string) || ''
  vatTotalMax.value = (q.vatTotalMax as string) || ''
  totalMin.value = (q.totalMin as string) || ''
  totalMax.value = (q.totalMax as string) || ''
  page.value = Number(q.page) || 1
  sorting.value = q.sort ? [{ id: q.sort as string, desc: q.order === 'desc' }] : []
  clearSelection()
  fetchInvoices()
  if (formAsked) checkSlideoverQueryParams()
})

onMounted(() => {
  fetchInvoices()
  seriesStore.fetchSeries()
  invoiceRealtime.start()
  checkSlideoverQueryParams()
})

onUnmounted(() => {
  invoiceRealtime.stop()
})
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :ui="{ right: 'gap-1.5' }">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #title>
          <span>{{ $t('invoices.title') }} <span class="text-sm font-normal text-muted">{{ $t(`invoices.list.heading.${activeDirection}`) }}</span></span>
        </template>
        <template #right>
          <UPopover>
            <UButton icon="i-lucide-columns-3" color="neutral" variant="outline" class="hidden sm:inline-flex" :aria-label="$t('invoices.toggleColumns')" />
            <template #content>
              <div class="p-2 min-w-48">
                <p class="text-xs font-semibold text-muted px-2 pb-1.5">{{ $t('invoices.toggleColumns') }}</p>
                <label
                  v-for="col in toggleableColumns"
                  :key="col.key"
                  class="flex items-center gap-2 px-2 py-1.5 rounded hover:bg-elevated cursor-pointer"
                >
                  <input
                    type="checkbox"
                    :checked="columnVisibility[col.key]"
                    class="accent-primary"
                    @change="toggleColumn(col.key)"
                  >
                  <span class="text-sm">{{ col.label }}</span>
                </label>
              </div>
            </template>
          </UPopover>
          <UDropdownMenu :items="exportItems">
            <UButton icon="i-lucide-download" color="neutral" variant="outline" :aria-label="$t('invoices.list.export')" />
          </UDropdownMenu>
          <UDropdownMenu
            v-if="can(P.INVOICE_CREATE)"
            :items="[
              { label: $t('invoices.newInvoice'), icon: 'i-lucide-file-text', onSelect: () => openCreateSlideover() },
              { label: $t('invoices.createRecurring'), icon: 'i-lucide-repeat', onSelect: () => router.push('/recurring-invoices?create=true') },
            ]"
          >
            <UButton icon="i-lucide-plus" trailing-icon="i-lucide-chevron-down">
              {{ $t('invoices.newInvoice') }}
            </UButton>
          </UDropdownMenu>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div class="flex flex-col gap-4">
        <!-- Direction -->
        <div role="group" :aria-label="$t('invoices.list.direction.label')" class="inline-flex self-start overflow-hidden rounded-md border border-accented">
          <button
            v-for="opt in directionOptions"
            :key="opt.value"
            type="button"
            class="h-10 px-4 text-sm transition-colors"
            :class="activeDirection === opt.value ? 'bg-inverted text-inverted font-semibold' : 'bg-default text-toned hover:bg-elevated'"
            :aria-pressed="activeDirection === opt.value"
            @click="setDirection(opt.value)"
          >
            {{ opt.label }}
          </button>
        </div>

        <!-- Figures -->
        <div v-if="figures" class="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-default bg-(--ui-border) sm:grid-cols-3">
          <div
            v-for="fig in figures"
            :key="fig.key"
            class="flex-col gap-1 bg-default px-4 py-3 sm:px-5 sm:py-4"
            :class="fig.wideOnly ? 'hidden sm:flex' : 'flex'"
          >
            <p class="text-xs text-muted">{{ fig.label }}</p>
            <p class="text-lg font-bold tabular-nums sm:text-2xl" :class="fig.key === 'overdue' && fig.alert ? 'text-error' : 'text-highlighted'">
              {{ formatMoney(fig.amounts[0]!.amount, fig.amounts[0]!.currency) }}
            </p>
            <p v-for="extra in fig.amounts.slice(1)" :key="extra.currency" class="text-sm font-semibold tabular-nums" :class="fig.key === 'overdue' && fig.alert ? 'text-error' : 'text-toned'">
              {{ $t('invoices.list.figures.otherCurrency', { amount: formatMoney(extra.amount, extra.currency) }) }}
            </p>
            <button
              v-if="fig.onNote"
              type="button"
              class="hidden self-start text-left text-xs hover:underline sm:block"
              :class="fig.alert ? 'text-error' : 'text-muted'"
              :title="$t('invoices.list.figures.showOverdue')"
              @click="fig.onNote"
            >
              {{ fig.note }}
            </button>
            <p v-else class="hidden text-xs text-muted sm:block">{{ fig.note }}</p>
          </div>
        </div>
        <div v-else-if="loading" class="grid grid-cols-2 gap-3 sm:grid-cols-3">
          <USkeleton v-for="n in 3" :key="n" class="h-24" :class="n === 3 ? 'hidden sm:block' : ''" />
        </div>

        <!-- Search, period, other filters -->
        <div class="flex flex-wrap items-end gap-2.5">
          <label class="flex min-w-0 flex-1 basis-80 flex-col gap-1 text-xs text-muted">
            <span class="hidden sm:inline">{{ $t(`invoices.list.search.label.${activeDirection}`) }}</span>
            <UInput
              v-model="search"
              :placeholder="$t('invoices.list.search.placeholder')"
              :aria-label="$t(`invoices.list.search.label.${activeDirection}`)"
              icon="i-lucide-search"
              size="xl"
              type="search"
              class="w-full"
              @update:model-value="onSearchInput"
            />
          </label>

          <UPopover>
            <UButton color="neutral" variant="outline" size="xl" icon="i-lucide-calendar" :label="$t('invoices.list.period.button', { period: period.label })" />
            <template #content>
              <div class="w-[22rem] max-w-[calc(100vw-2rem)] space-y-3 p-3">
                <div class="flex flex-wrap gap-1.5">
                  <UButton
                    v-for="preset in datePresets"
                    :key="preset.value"
                    :label="preset.label"
                    size="xs"
                    :color="activeDatePreset === preset.value ? 'primary' : 'neutral'"
                    :variant="activeDatePreset === preset.value ? 'solid' : 'outline'"
                    @click="applyDatePreset(preset.value)"
                  />
                </div>
                <div class="space-y-2 border-t border-default pt-3">
                  <div class="flex items-center gap-2">
                    <USelect v-model="pickerYear" :items="yearOptions" value-key="value" class="w-24" :aria-label="$t('invoices.datePresets.year')" />
                    <UButton
                      v-for="q in 4"
                      :key="q"
                      :label="$t('invoices.datePresets.quarterShort', { quarter: q })"
                      size="xs"
                      :aria-label="$t('invoices.datePresets.quarterOf', { quarter: q, year: pickerYear })"
                      :color="activeDatePreset === quarterPreset(pickerYear, q) ? 'primary' : 'neutral'"
                      :variant="activeDatePreset === quarterPreset(pickerYear, q) ? 'solid' : 'outline'"
                      @click="applyDatePreset(quarterPreset(pickerYear, q))"
                    />
                  </div>
                  <USelect
                    v-model="pickerMonth"
                    :items="monthOptions"
                    value-key="value"
                    :placeholder="$t('invoices.datePresets.pickMonth')"
                    class="w-full"
                    :aria-label="$t('invoices.datePresets.month')"
                  />
                </div>
                <div class="grid grid-cols-2 gap-2">
                  <UFormField :label="$t('invoices.dateFrom')">
                    <UInput v-model="dateFrom" type="date" class="w-full" @update:model-value="onDateManualChange" />
                  </UFormField>
                  <UFormField :label="$t('invoices.dateTo')">
                    <UInput v-model="dateTo" type="date" class="w-full" @update:model-value="onDateManualChange" />
                  </UFormField>
                </div>
              </div>
            </template>
          </UPopover>

          <UPopover>
            <UButton
              color="neutral"
              variant="outline"
              size="xl"
              icon="i-lucide-sliders-horizontal"
              :label="otherFilterCount ? $t('invoices.list.moreFiltersActive', { count: otherFilterCount }) : $t('invoices.list.moreFilters')"
            />
            <template #content>
              <div class="w-80 space-y-3 p-3">
                <UFormField v-if="invoicesStore.distinctCurrencies.length > 1 || currencyFilter" :label="$t('invoices.list.filters.currency')">
                  <USelectMenu v-model="currencySel" :items="currencyOptions" value-key="value" class="w-full" @update:model-value="onFiltersChanged" />
                </UFormField>
                <UFormField v-if="seriesOptions.length > 1 || seriesFilter" :label="$t('invoices.list.filters.series')">
                  <USelectMenu v-model="seriesSel" :items="seriesOptions" value-key="value" class="w-full" @update:model-value="onFiltersChanged" />
                </UFormField>
                <UFormField :label="$t('invoices.list.filters.status')">
                  <USelectMenu v-model="statusFilter" :items="statusOptions" value-key="value" class="w-full" @update:model-value="onFiltersChanged" />
                </UFormField>
                <UFormField :label="$t('invoices.list.filters.paid')">
                  <USelectMenu v-model="paidFilter" :items="paidOptions" value-key="value" class="w-full" @update:model-value="onFiltersChanged" />
                </UFormField>
                <UFormField :label="$t('invoices.total')">
                  <div class="flex items-center gap-1.5">
                    <UInput v-model="totalMin" type="number" :placeholder="$t('invoices.totalMin')" class="w-full" @update:model-value="onRangeFilterInput" />
                    <span class="text-xs text-muted">-</span>
                    <UInput v-model="totalMax" type="number" :placeholder="$t('invoices.totalMax')" class="w-full" @update:model-value="onRangeFilterInput" />
                  </div>
                </UFormField>
                <UFormField :label="$t('invoices.vatLabel')">
                  <div class="flex items-center gap-1.5">
                    <UInput v-model="vatTotalMin" type="number" :placeholder="$t('invoices.vatTotalMin')" class="w-full" @update:model-value="onRangeFilterInput" />
                    <span class="text-xs text-muted">-</span>
                    <UInput v-model="vatTotalMax" type="number" :placeholder="$t('invoices.vatTotalMax')" class="w-full" @update:model-value="onRangeFilterInput" />
                  </div>
                </UFormField>
                <div v-if="otherFilterCount" class="border-t border-default pt-2">
                  <UButton block variant="ghost" size="xs" icon="i-lucide-x" :label="$t('invoices.list.filters.clear')" @click="clearOtherFilters" />
                </div>
              </div>
            </template>
          </UPopover>
        </div>

        <!-- Quick filters: they wrap from the small breakpoint up and scroll sideways on a phone -->
        <div class="-mx-1 flex gap-2 overflow-x-auto px-1 pb-1 sm:flex-wrap sm:overflow-visible">
          <UButton
            v-for="chip in quickFilters"
            :key="chip.key"
            color="neutral"
            :variant="chip.active ? 'solid' : 'outline'"
            size="md"
            class="shrink-0 rounded-full"
            :aria-pressed="chip.active"
            @click="applyQuickFilter(chip.key)"
          >
            {{ chip.label }}
            <span
              v-if="chip.count !== undefined"
              class="tabular-nums"
              :class="chip.active ? 'opacity-70' : chip.alert && chip.count > 0 ? 'font-semibold text-error' : 'text-muted'"
            >{{ formatCount(chip.count, 0) }}</span>
          </UButton>
          <UButton
            v-if="hasActiveFilters"
            variant="link"
            color="neutral"
            size="md"
            class="shrink-0"
            :label="$t('invoices.resetFilters')"
            @click="resetAllFilters"
          />
        </div>

        <p v-if="invoicesStore.totalCapped" class="text-sm text-muted">{{ $t('invoices.list.searchCapped') }}</p>

        <!-- Bulk bar -->
        <SharedTableBulkBar :count="selectionCount" :loading="bulkLoading" @clear="clearSelection">
          <template #actions>
            <UButton v-if="can(P.INVOICE_ISSUE) && eligibleForFinalize.length > 0" :label="`${$t('bulk.finalize')} (${eligibleForFinalize.length})`" icon="i-lucide-file-check" color="primary" variant="soft" size="sm" @click="finalizeConfirmOpen = true" />
            <UTooltip v-if="selectedIncomingUnpaid.length > 0" :text="qrPayTooltip" :disabled="!qrPayTooltip">
              <UButton
                :label="`${$t('qrPay.action')} (${qrPayDisabled ? selectedIncomingUnpaid.length : qrPayWithIban.length})`"
                icon="i-lucide-qr-code"
                color="primary"
                variant="soft"
                size="sm"
                :disabled="qrPayDisabled"
                @click="qrPayModalOpen = true"
              />
            </UTooltip>
            <UButton :label="$t('bulk.export')" icon="i-lucide-archive" variant="soft" size="sm" :loading="bulkLoading" @click="handleBulkExportZip" />
            <UButton v-if="can(P.INVOICE_SEND) && eligibleForEmail.length > 0" :label="`${$t('invoices.list.bulkEmail.action')} (${eligibleForEmail.length})`" icon="i-lucide-mail" variant="soft" size="sm" :loading="bulkLoading" @click="emailConfirmOpen = true" />
            <UButton v-if="can(P.PAYMENT_CREATE) && eligibleForMarkPaid.length > 0" :label="`${$t('bulk.markPaid')} (${eligibleForMarkPaid.length})`" icon="i-lucide-banknote" color="success" variant="soft" size="sm" @click="markPaidConfirmOpen = true" />
            <UButton v-if="can(P.PAYMENT_DELETE) && eligibleForMarkUnpaid.length > 0" :label="`${$t('bulk.markUnpaid')} (${eligibleForMarkUnpaid.length})`" icon="i-lucide-banknote-x" color="warning" variant="soft" size="sm" @click="markUnpaidConfirmOpen = true" />
            <UButton v-if="can(P.INVOICE_DELETE) && eligibleForDelete.length > 0" :label="`${$t('bulk.delete')} (${eligibleForDelete.length})`" icon="i-lucide-trash-2" color="error" variant="soft" size="sm" @click="deleteConfirmOpen = true" />
            <UDropdownMenu v-if="bulkSecondaryActions.length" :items="bulkSecondaryActions">
              <UButton :label="$t('invoices.list.bulk.more')" icon="i-lucide-ellipsis" trailing-icon="i-lucide-chevron-down" color="neutral" variant="soft" size="sm" />
            </UDropdownMenu>
          </template>
        </SharedTableBulkBar>

        <!-- Table, from the small breakpoint up -->
        <UTable
          :data="invoices"
          :columns="columns"
          :loading="loading"
          class="hidden shrink-0 cursor-pointer sm:block"
          :ui="{
            base: 'w-full min-w-[920px]',
            thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
            tbody: '[&>tr]:last:[&>td]:border-b-0',
            th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
            td: 'border-b border-default align-top',
          }"
          @select="onRowClick"
        >
          <template #select-header>
            <input v-model="allSelected" type="checkbox" class="accent-primary" :aria-label="$t('invoices.list.selectAll')">
          </template>
          <template #select-cell="{ row }">
            <input :checked="isSelected(row.original.id)" type="checkbox" class="accent-primary" :aria-label="$t('invoices.list.select', { number: row.original.number })" @click.stop @change="toggle(row.original.id)">
          </template>
          <template #document-cell="{ row }">
            <NuxtLink :to="`/invoices/${row.original.id}`" class="block" @click.stop>
              <span v-if="row.original.status === 'draft'" class="font-semibold text-muted">{{ $t('documentStatus.draft') }}</span>
              <span v-else class="flex items-center gap-1.5 font-semibold" :class="row.original.status === 'cancelled' ? 'text-muted line-through' : 'text-highlighted'">
                <span v-if="row.original.invoiceTypeCode && invoiceTypeCodeShort[row.original.invoiceTypeCode]" class="text-[10px] font-bold text-primary no-underline">{{ invoiceTypeCodeShort[row.original.invoiceTypeCode] }}</span>
                {{ row.original.number }}
              </span>
              <span class="block text-xs text-muted">
                {{ shortDate(row.original.issueDate) }}<template v-if="activeDirection === 'all'"> · {{ $t(`invoices.list.directionBadge.${row.original.direction === 'incoming' ? 'incoming' : 'outgoing'}`) }}</template>
              </span>
              <UBadge v-if="row.original.status === 'cancelled'" color="neutral" variant="subtle" size="sm" class="mt-1">{{ $t('documentStatus.cancelled') }}</UBadge>
            </NuxtLink>
          </template>
          <template #counterparty-cell="{ row }">
            <div class="flex min-w-0 items-center gap-2">
              <span v-if="countryFlag(getCounterpartyCountry(row.original))" class="text-base leading-none" aria-hidden="true">{{ countryFlag(getCounterpartyCountry(row.original)) }}</span>
              <div class="min-w-0">
                <p class="truncate font-semibold text-highlighted">{{ getCounterparty(row.original) }}</p>
                <p v-if="counterpartyDetail(row.original)" class="truncate text-xs text-muted">{{ counterpartyDetail(row.original) }}</p>
              </div>
            </div>
          </template>
          <template #subtotal-cell="{ row }">
            <span class="tabular-nums">{{ formatMoney(row.original.subtotal, row.original.currency) }}</span>
          </template>
          <template #vatTotal-cell="{ row }">
            <span class="tabular-nums">{{ formatMoney(row.original.vatTotal, row.original.currency) }}</span>
          </template>
          <template #total-cell="{ row }">
            <p class="font-semibold tabular-nums text-highlighted">{{ formatMoney(row.original.total, row.original.currency) }}</p>
            <p v-if="balanceLine(row.original)" class="text-xs font-medium" :class="balanceLine(row.original)!.alert ? 'text-error' : 'text-muted'">
              {{ balanceLine(row.original)!.text }}
            </p>
          </template>
          <template #dueDate-cell="{ row }">
            <span class="tabular-nums" :class="isDueDateLate(row.original) ? 'text-error' : ''">
              {{ row.original.status === 'draft' ? '-' : shortDate(row.original.dueDate) }}
            </span>
          </template>
          <template #efactura-cell="{ row }">
            <div class="flex flex-wrap items-center gap-1">
              <UBadge v-if="efacturaBadge(row.original)" :color="efacturaBadge(row.original)!.color" variant="subtle" size="sm" class="whitespace-nowrap">
                {{ efacturaBadge(row.original)!.label }}
              </UBadge>
              <span v-else class="text-muted">-</span>
              <UTooltip v-if="row.original.isDuplicate" :text="$t('invoices.isDuplicate')">
                <UIcon name="i-lucide-copy" class="text-warning" />
              </UTooltip>
              <UTooltip v-if="row.original.isLateSubmission" :text="$t('invoices.isLateSubmission')">
                <UIcon name="i-lucide-clock" class="text-error" />
              </UTooltip>
            </div>
          </template>
          <template #payment-cell="{ row }">
            <UBadge v-if="paymentBadge(row.original)" :color="paymentBadge(row.original)!.color" variant="subtle" size="sm" class="whitespace-nowrap">
              {{ paymentBadge(row.original)!.label }}
            </UBadge>
            <span v-else class="text-muted">-</span>
          </template>
          <template #actions-cell="{ row }">
            <div class="flex justify-end">
              <UDropdownMenu :items="getRowActions(row.original)">
                <UButton icon="i-lucide-ellipsis" color="neutral" variant="ghost" size="sm" :aria-label="$t('invoices.list.rowActions')" @click.stop />
              </UDropdownMenu>
            </div>
          </template>
        </UTable>

        <!-- Phone: one row per invoice -->
        <div v-if="loading && !invoices.length" class="space-y-2 sm:hidden">
          <USkeleton v-for="n in 5" :key="n" class="h-20" />
        </div>
        <section v-else-if="invoices.length" class="flex flex-col rounded-lg border border-default bg-default sm:hidden">
          <p class="px-4 py-2.5 text-xs text-muted">{{ rangeLabel }}</p>
          <NuxtLink
            v-for="inv in invoices"
            :key="inv.id"
            :to="`/invoices/${inv.id}`"
            class="flex items-center gap-3 border-t border-default px-4 py-3"
          >
            <span class="flex min-w-0 flex-1 flex-col gap-1">
              <span class="truncate text-sm font-semibold text-highlighted">
                {{ inv.status === 'draft' ? $t('documentStatus.draft') : inv.number }} · {{ countryFlag(getCounterpartyCountry(inv)) }} {{ getCounterparty(inv) }}
              </span>
              <span class="text-xs text-muted">
                {{ shortDate(inv.issueDate) }}<template v-if="inv.dueDate && inv.status !== 'draft'"> · {{ $t('invoices.list.dueOn', { date: shortDate(inv.dueDate) }) }}</template>
              </span>
              <span class="flex flex-wrap gap-1">
                <UBadge v-if="inv.status === 'cancelled'" color="neutral" variant="subtle" size="sm">{{ $t('documentStatus.cancelled') }}</UBadge>
                <UBadge v-if="efacturaBadge(inv)" :color="efacturaBadge(inv)!.color" variant="subtle" size="sm">{{ efacturaBadge(inv)!.label }}</UBadge>
                <UBadge v-if="paymentBadge(inv)" :color="paymentBadge(inv)!.color" variant="subtle" size="sm">{{ paymentBadge(inv)!.label }}</UBadge>
              </span>
            </span>
            <span class="shrink-0 text-right">
              <span class="block text-sm font-semibold tabular-nums text-highlighted">{{ formatMoney(inv.total, inv.currency) }}</span>
              <span v-if="paymentInfo(inv).overdue" class="text-xs font-medium text-error">{{ $t('invoices.list.overdueShort') }}</span>
            </span>
          </NuxtLink>
        </section>

        <!-- A failed request is not an empty list -->
        <UEmpty
          v-if="!loading && !invoices.length && invoicesStore.error"
          icon="i-lucide-cloud-off"
          :title="invoicesStore.error"
          class="py-12"
        >
          <template #actions>
            <UButton :label="$t('invoices.list.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="fetchInvoices" />
          </template>
        </UEmpty>

        <UEmpty
          v-else-if="!loading && !invoices.length && hasActiveFilters"
          icon="i-lucide-search-x"
          :title="$t('invoices.list.emptyFiltered')"
          :description="$t('invoices.list.emptyFilteredDesc')"
          class="py-12"
        >
          <template #actions>
            <UButton :label="$t('invoices.resetFilters')" variant="outline" color="neutral" @click="resetAllFilters" />
          </template>
        </UEmpty>

        <UEmpty
          v-else-if="!loading && !invoices.length"
          icon="i-lucide-file-text"
          :title="$t('invoices.noInvoices')"
          :description="$t('invoices.noInvoicesDesc')"
          class="py-12"
        >
          <template #actions>
            <UButton v-if="can(P.INVOICE_CREATE)" :label="$t('invoices.newInvoice')" icon="i-lucide-plus" @click="openCreateSlideover()" />
          </template>
        </UEmpty>

        <!-- Pagination -->
        <div v-if="invoices.length" class="hidden items-center justify-between gap-3 text-sm text-muted sm:flex">
          <span class="tabular-nums">{{ rangeLabel }}</span>
          <UPagination v-if="total > limit" :page="page" :total="total" :items-per-page="limit" @update:page="onPageChange" />
        </div>
        <div v-if="total > limit" class="flex gap-2 sm:hidden">
          <UButton block size="xl" color="neutral" variant="outline" :label="$t('common.previous')" :disabled="page <= 1" class="flex-1" @click="onPageChange(page - 1)" />
          <UButton block size="xl" color="neutral" variant="outline" :label="$t('common.next')" :disabled="page >= lastPage" class="flex-1" @click="onPageChange(page + 1)" />
        </div>
      </div>

      <!-- Bulk Finalize Confirm -->
      <UModal v-model:open="finalizeConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.finalizeConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.finalizeConfirmDescription', { count: eligibleForFinalize.length }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="finalizeConfirmOpen = false" />
            <UButton :label="$t('bulk.finalize')" color="primary" :loading="bulkLoading" @click="handleBulkFinalize" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Delete Confirm -->
      <UModal v-model:open="deleteConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.deleteConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.deleteConfirmDescription', { count: eligibleForDelete.length }) }}</p>
          <p v-if="eligibleForDelete.length < selectionCount" class="text-sm text-(--ui-text-muted) mt-2">
            {{ $t('bulk.onlyDraftsCanBeDeleted') }}
          </p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="deleteConfirmOpen = false" />
            <UButton :label="$t('common.delete')" color="error" :loading="bulkLoading" @click="handleBulkDelete" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Cancel Confirm -->
      <UModal v-model:open="cancelConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.cancelConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.cancelConfirmDescription', { count: eligibleForCancel.length }) }}</p>
          <div class="mt-3 text-sm">
            <p class="font-medium">{{ $t('invoices.list.bulk.affected') }}</p>
            <ul class="mt-1 list-disc pl-5 text-muted">
              <li v-for="line in previewNumbers(eligibleForCancel).shown" :key="line">{{ line }}</li>
            </ul>
            <p v-if="previewNumbers(eligibleForCancel).more" class="mt-1 text-muted">
              {{ $t('invoices.list.bulk.andMore', { count: previewNumbers(eligibleForCancel).more }, previewNumbers(eligibleForCancel).more) }}
            </p>
          </div>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="cancelConfirmOpen = false" />
            <UButton :label="$t('bulk.cancel')" color="warning" :loading="bulkLoading" @click="handleBulkCancel" />
          </div>
        </template>
      </UModal>

      <!-- Row Cancel Confirm -->
      <UModal v-model:open="rowCancelConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.cancelConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.cancelConfirmDescription', { count: 1 }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="rowCancelConfirmOpen = false" />
            <UButton :label="$t('bulk.cancel')" color="warning" :loading="rowCancelLoading" @click="handleRowCancel" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Storno Confirm -->
      <UModal v-model:open="stornoConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.stornoConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.stornoConfirmDescription', { count: eligibleForStorno.length }) }}</p>
          <div class="mt-3 text-sm">
            <p class="font-medium">{{ $t('invoices.list.bulk.affected') }}</p>
            <ul class="mt-1 list-disc pl-5 text-muted">
              <li v-for="line in previewNumbers(eligibleForStorno).shown" :key="line">{{ line }}</li>
            </ul>
            <p v-if="previewNumbers(eligibleForStorno).more" class="mt-1 text-muted">
              {{ $t('invoices.list.bulk.andMore', { count: previewNumbers(eligibleForStorno).more }, previewNumbers(eligibleForStorno).more) }}
            </p>
          </div>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="stornoConfirmOpen = false" />
            <UButton :label="$t('bulk.storno')" color="warning" :loading="bulkLoading" @click="handleBulkStorno" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Mark Paid Confirm -->
      <UModal v-model:open="markPaidConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.markPaidConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.markPaidConfirmDescription', { count: eligibleForMarkPaid.length }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="markPaidConfirmOpen = false" />
            <UButton :label="$t('bulk.markPaid')" color="success" :loading="bulkLoading" @click="handleBulkMarkPaid" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Email Confirm -->
      <UModal v-model:open="emailConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('invoices.list.bulkEmail.confirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('invoices.list.bulkEmail.confirmDescription', { count: eligibleForEmail.length }, eligibleForEmail.length) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="emailConfirmOpen = false" />
            <UButton :label="$t('invoices.list.bulkEmail.action')" icon="i-lucide-send" :loading="bulkLoading" @click="handleBulkEmail" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Email Result, shown when some invoices were not queued -->
      <UModal v-model:open="emailResultOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('invoices.list.bulkEmail.resultTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('invoices.list.bulkEmail.queued', { count: emailResult.queued }, emailResult.queued) }}</p>
          <p class="mt-3 text-sm font-medium">{{ $t('invoices.list.bulkEmail.notSent', { count: emailResult.failed }) }}</p>
          <ul class="mt-1 max-h-64 list-disc overflow-y-auto pl-5 text-sm text-muted">
            <li v-for="reason in emailResult.reasons" :key="reason.message">{{ reason.message }} ({{ reason.count }})</li>
          </ul>
        </template>
        <template #footer>
          <div class="flex justify-end">
            <UButton :label="$t('common.close')" variant="ghost" @click="emailResultOpen = false" />
          </div>
        </template>
      </UModal>

      <!-- QR Pay Modal -->
      <InvoicesQrPayModal v-model:open="qrPayModalOpen" :invoices="qrPayWithIban" />

      <!-- Bulk Mark Unpaid Confirm -->
      <UModal v-model:open="markUnpaidConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.markUnpaidConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.markUnpaidConfirmDescription', { count: eligibleForMarkUnpaid.length }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="markUnpaidConfirmOpen = false" />
            <UButton :label="$t('bulk.markUnpaid')" color="warning" :loading="bulkLoading" @click="handleBulkMarkUnpaid" />
          </div>
        </template>
      </UModal>

      <!-- Create / Edit / Copy / Refund Invoice Slideover -->
      <USlideover
        v-model:open="formSlideoverOpen"
        :ui="{ content: 'sm:max-w-2xl' }"
      >
        <template #header>
          <span class="text-lg font-semibold">{{ formSlideoverTitle }}</span>
        </template>
        <template #body>
          <InvoicesInvoiceForm
            v-if="formSlideoverOpen"
            :invoice="formEditInvoice"
            :refund-of="formRefundOf"
            :copy-of="formCopyOf"
            :prefill-client-id="formPrefillClientId"
            :prefill-product-id="formPrefillProductId"
            @saved="onFormSaved"
            @cancel="formSlideoverOpen = false"
          />
        </template>
      </USlideover>

      <SharedUpgradeModal v-model:open="exportUpgradeOpen" :description="$t('upgrade.exportUnavailable')" />
    </template>
  </UDashboardPanel>
</template>
