<script setup lang="ts">
import type { Client } from '~/types'
import type { PartyListRow, PartyOpenBalance } from '~/stores/suppliers'
import type { ClientSort } from '~/stores/clients'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('clients.title') })
const router = useRouter()
const clientsStore = useClientStore()
const companyStore = useCompanyStore()
const { can } = usePermissions()
const toast = useToast()
const { money, date: formatDate, dayMonth, monthLong } = useInsightsFormat()

// The money figures and the filters built on them need the invoices, which not every role sees.
const canSeeInvoices = computed(() => can(P.INVOICE_VIEW))

const { visibility: columnVisibility, toggle: toggleColumn, filterColumns, toggleableColumns } = useColumnVisibility('storno:clients:columns', [
  { key: 'email', label: $t('common.email'), default: false },
  { key: 'phone', label: $t('common.phone'), default: false },
  { key: 'vatCode', label: $t('clients.vatCode'), default: false },
  { key: 'county', label: $t('common.county'), default: false },
  { key: 'country', label: $t('common.country'), default: false },
])

const page = ref(1)
const limit = ref(PAGINATION.DEFAULT_LIMIT)
const search = ref('')

const loading = computed(() => clientsStore.loading)
const clients = computed(() => clientsStore.items)
const total = computed(() => clientsStore.total)

function rowOf(id: string): PartyListRow | undefined {
  return clientsStore.rows[id]
}

const EU_COUNTRY_CODES = [
  'AT', 'BE', 'BG', 'CY', 'CZ', 'DE', 'DK', 'EE', 'EL', 'ES',
  'FI', 'FR', 'GR', 'HR', 'HU', 'IE', 'IT', 'LT', 'LU', 'LV', 'MT',
  'NL', 'PL', 'PT', 'RO', 'SE', 'SI', 'SK',
]

function countryFlag(code: string): string {
  if (!code || code.length !== 2) return ''
  return String.fromCodePoint(...[...code.toUpperCase()].map(c => 0x1F1E6 + c.charCodeAt(0) - 65))
}

// ── Formatting ───────────────────────────────────────────────────────
const plainAmount = (value: string | number) =>
  new Intl.NumberFormat(intlLocale, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number(value || 0))

function getInitials(name: string): string {
  return name
    .split(' ')
    .filter(Boolean)
    .slice(0, 2)
    .map(w => w[0])
    .join('')
    .toUpperCase()
}

/** CUI (or "individual") and city on one line under the name. */
function identityLine(client: Client): string {
  const id = client.type === 'individual' ? $t('clients.list.cell.individual') : client.cui
  return [id, client.city].filter(Boolean).join(' · ')
}

function overdueTotal(balance: PartyOpenBalance): number {
  return Number(balance.overdue || 0)
}

/** The line under an open amount: the overdue part in red, else how many invoices and the next due date. */
function balanceNote(balance: PartyOpenBalance): { text: string, overdue: boolean } {
  if (overdueTotal(balance) > 0 && balance.oldestOverdueDate) {
    return { text: $t('clients.list.cell.overdueSince', { amount: plainAmount(balance.overdue), date: dayMonth(balance.oldestOverdueDate) }), overdue: true }
  }
  if (balance.nextDueDate) {
    return { text: $t('clients.list.cell.openDue', { count: balance.openCount, date: dayMonth(balance.nextDueDate) }, balance.openCount), overdue: false }
  }
  return { text: $t('clients.list.cell.openNoDue', { count: balance.openCount }, balance.openCount), overdue: false }
}

/** How late the client usually pays, from its settled invoices of the last twelve months. */
function paymentHabit(id: string): { text: string, tone: string, hint?: string } | null {
  const payment = rowOf(id)?.payment
  if (!payment) return null
  if (payment.avgDaysLate === null) {
    return { text: $t('clients.list.payment.insufficient'), tone: 'text-muted', hint: $t('clients.list.payment.insufficientHint', { minimum: payment.minimum }) }
  }
  const days = Math.round(payment.avgDaysLate)
  const hint = $t('clients.list.payment.basedOn', { count: payment.paidCount }, payment.paidCount)
  if (days === 0) return { text: $t('clients.list.payment.onTime'), tone: 'text-success', hint }
  if (days < 0) return { text: $t('clients.list.payment.early', { count: -days }, -days), tone: 'text-success', hint }
  return { text: $t('clients.list.payment.late', { count: days }, days), tone: days > 30 ? 'text-error' : 'text-warning', hint }
}

/** The phone list shows one amount per client: the largest balance, labelled overdue when part of it is. */
function phoneBalance(id: string): { amount: string, overdue: boolean } | null {
  const first = rowOf(id)?.open[0]
  if (!first) return null
  return { amount: money(first.total, first.currency), overdue: overdueTotal(first) > 0 }
}

// ── Figures on top ───────────────────────────────────────────────────
function joinAmounts(list: Array<{ amount: string, currency: string }>): string {
  return list.map(x => money(x.amount, x.currency)).join(' + ')
}

const stats = computed(() => {
  const s = clientsStore.summary
  if (!s) return []
  const fallbackCurrency = s.currency
  const open = s.open.filter(o => Number(o.total) > 0)
  const overdue = s.open.filter(o => Number(o.overdue) > 0)
  const firstOpen = open[0]
  const firstOverdue = overdue[0]
  const others = (list: typeof open, key: 'total' | 'overdue') => list.slice(1).map(o => ({ amount: o[key], currency: o.currency }))
  const withOthers = (parts: string[], extra: string) => (extra ? [...parts, $t('clients.list.hints.otherCurrencies', { amounts: extra })] : parts).join(' · ')

  return [
    {
      label: $t('clients.list.figures.receivable'),
      short: $t('clients.list.figures.receivableShort'),
      value: firstOpen ? money(firstOpen.total, firstOpen.currency) : money(0, fallbackCurrency),
      hint: withOthers([
        $t('clients.list.hints.partners', { count: s.openPartners }, s.openPartners),
        $t('clients.list.hints.withVat'),
        $t('clients.list.hints.asOf', { date: formatDate(s.asOf) }),
      ], joinAmounts(others(open, 'total'))),
    },
    {
      label: $t('clients.list.figures.overdue'),
      short: $t('clients.list.figures.overdueShort'),
      value: firstOverdue ? money(firstOverdue.overdue, firstOverdue.currency) : money(0, firstOpen?.currency ?? fallbackCurrency),
      tone: firstOverdue ? 'error' as const : undefined,
      hint: firstOverdue
        ? withOthers([
            $t('clients.list.hints.partners', { count: s.overduePartners }, s.overduePartners),
            ...(s.oldestOverdueDate ? [$t('clients.list.hints.oldestOverdue', { date: formatDate(s.oldestOverdueDate) })] : []),
          ], joinAmounts(others(overdue, 'overdue')))
        : $t('clients.list.hints.noOverdue'),
    },
    {
      label: $t('clients.list.figures.sales'),
      short: $t('clients.list.figures.sales'),
      value: money(s.net, s.currency),
      hint: [
        $t('clients.list.hints.withoutVat'),
        $t('clients.list.hints.since', { month: monthLong(s.period.from) }),
        $t('clients.list.hints.invoicedPartners', { count: s.invoicedPartners }, s.invoicedPartners),
      ].join(' · '),
    },
  ]
})

// ── Search, sort, filters ────────────────────────────────────────────
const onSearchInput = useDebounceFn(() => onFilterChange(), 300)

const sortOptions = computed(() => [
  ...(canSeeInvoices.value ? [{ value: 'openBalance', label: $t('clients.list.sort.openBalance') }] : []),
  { value: 'recent', label: $t('suppliers.sort.recent') },
  { value: 'mostInvoiced', label: $t('suppliers.sort.mostInvoiced') },
  { value: 'mostInvoices', label: $t('suppliers.sort.mostInvoices') },
  { value: 'recentActivity', label: $t('suppliers.sort.recentActivity') },
  { value: 'name', label: $t('suppliers.sort.name') },
])

// USelectMenu reserves '' as the cleared sentinel, so every option needs a non-empty value.
// 'all' stands for "no filter" in the UI and becomes '' (or null) in the store.
const countryOptions = computed(() => [
  { label: $t('clients.filters.countryAll'), value: 'all' },
  ...clientsStore.distinctCountries.map(code => ({ label: `${code} ${countryFlag(code)}`.trim(), value: code })),
])
const typeOptions = computed(() => [
  { value: 'all', label: $t('clients.list.filters.typeAll') },
  { value: 'company', label: $t('clients.typeCompany') },
  { value: 'individual', label: $t('clients.typeIndividual') },
])
const vatPayerOptions = computed(() => [
  { value: 'all', label: $t('suppliers.filters.vatPayerAll') },
  { value: 'yes', label: $t('suppliers.filters.vatPayerYes') },
  { value: 'no', label: $t('suppliers.filters.vatPayerNo') },
])
const hasInvoicesOptions = computed(() => [
  { value: 'all', label: $t('suppliers.filters.hasInvoicesAll') },
  { value: 'active', label: $t('suppliers.filters.hasInvoicesActive') },
  { value: 'dormant', label: $t('suppliers.filters.hasInvoicesDormant') },
])
const sourceOptions = computed(() => [
  { value: 'all', label: $t('suppliers.filters.sourceAll') },
  { value: 'anaf_sync', label: $t('suppliers.filters.sourceAnaf') },
  { value: 'manual', label: $t('suppliers.filters.sourceManual') },
])

const countrySel = computed({
  get: () => clientsStore.country || 'all',
  set: (v: string) => { clientsStore.country = v === 'all' ? null : v },
})
const typeSel = computed({
  get: () => clientsStore.typeFilter || 'all',
  set: (v: string) => { clientsStore.typeFilter = v === 'all' ? '' : v as any },
})
const vatPayerSel = computed({
  get: () => clientsStore.vatPayerFilter || 'all',
  set: (v: string) => { clientsStore.vatPayerFilter = v === 'all' ? '' : v as any },
})
const hasInvoicesSel = computed({
  get: () => clientsStore.hasInvoicesFilter || 'all',
  set: (v: string) => { clientsStore.hasInvoicesFilter = v === 'all' ? '' : v as any },
})
const sourceSel = computed({
  get: () => clientsStore.sourceFilter || 'all',
  set: (v: string) => { clientsStore.sourceFilter = v === 'all' ? '' : v as any },
})

const advancedFilterCount = computed(() =>
  [clientsStore.country, clientsStore.typeFilter, clientsStore.vatPayerFilter, clientsStore.hasInvoicesFilter, clientsStore.sourceFilter].filter(Boolean).length,
)

const quickFilterOn = computed(() =>
  clientsStore.unpaidFilter || clientsStore.overdueFilter || clientsStore.remindersOffFilter || clientsStore.recurringFilter || clientsStore.noRecentFilter,
)

const anyFilter = computed(() => !!search.value || advancedFilterCount.value > 0 || quickFilterOn.value)

// Quick filters: one click for the questions asked most often.
const quickFilters = computed(() => {
  const c = clientsStore.counts
  const chips = [
    { key: 'all', label: $t('clients.list.quick.all'), short: $t('clients.list.quick.all'), count: c?.all, active: !quickFilterOn.value && advancedFilterCount.value === 0, money: false },
    { key: 'unpaid', label: $t('clients.list.quick.unpaid'), short: $t('clients.list.quick.unpaidShort'), count: c?.unpaid, active: clientsStore.unpaidFilter, money: true },
    { key: 'overdue', label: $t('clients.list.quick.overdue'), short: $t('clients.list.quick.overdueShort'), count: c?.overdue, active: clientsStore.overdueFilter, money: true },
    { key: 'remindersOff', label: $t('clients.list.quick.remindersOff'), short: $t('clients.list.quick.remindersOff'), count: c?.remindersDisabled, active: clientsStore.remindersOffFilter, money: false },
    { key: 'recurring', label: $t('clients.list.quick.recurring'), short: $t('clients.list.quick.recurringShort'), count: c?.recurring, active: clientsStore.recurringFilter, money: false },
    { key: 'noRecent', label: $t('clients.list.quick.noRecent'), short: $t('clients.list.quick.noRecentShort'), count: c?.noRecentInvoices, active: clientsStore.noRecentFilter, money: true },
  ]
  return chips.filter(chip => !chip.money || canSeeInvoices.value)
})

function toggleQuickFilter(key: string) {
  if (key === 'all') return clearFilters()
  if (key === 'unpaid') clientsStore.unpaidFilter = !clientsStore.unpaidFilter
  if (key === 'overdue') clientsStore.overdueFilter = !clientsStore.overdueFilter
  if (key === 'remindersOff') clientsStore.remindersOffFilter = !clientsStore.remindersOffFilter
  if (key === 'recurring') clientsStore.recurringFilter = !clientsStore.recurringFilter
  if (key === 'noRecent') clientsStore.noRecentFilter = !clientsStore.noRecentFilter
  onFilterChange()
}

// Back to the first page. The page watcher fetches when the page changes, so fetch here only
// when it does not, else every filter change on page two loads twice.
function onFilterChange() {
  if (page.value !== 1) page.value = 1
  else fetchClients()
}

function clearFilters() {
  clientsStore.country = null
  clientsStore.typeFilter = ''
  clientsStore.vatPayerFilter = ''
  clientsStore.hasInvoicesFilter = ''
  clientsStore.sourceFilter = ''
  clientsStore.unpaidFilter = false
  clientsStore.overdueFilter = false
  clientsStore.remindersOffFilter = false
  clientsStore.recurringFilter = false
  clientsStore.noRecentFilter = false
  onFilterChange()
}

// ── Table ────────────────────────────────────────────────────────────
const allColumnDefs = computed(() => [
  { id: 'select', header: '', accessorKey: 'id', size: 40, _always: true },
  { id: 'client', header: $t('clients.list.columns.client'), accessorFn: (row: any) => row.name, _always: true },
  ...(canSeeInvoices.value
    ? [
        { id: 'sales', header: $t('clients.list.columns.sales'), _always: true },
        { id: 'receivable', header: $t('clients.list.columns.receivable'), _always: true },
        { id: 'payment', header: $t('clients.list.columns.payment'), _always: true },
        { id: 'lastInvoice', header: $t('clients.list.columns.lastInvoice'), _always: true },
      ]
    : []),
  { accessorKey: 'vatCode', header: $t('clients.vatCode'), _toggle: 'vatCode' },
  { accessorKey: 'email', header: $t('common.email'), _toggle: 'email' },
  { accessorKey: 'phone', header: $t('common.phone'), _toggle: 'phone' },
  { accessorKey: 'county', header: $t('common.county'), _toggle: 'county' },
  { accessorKey: 'country', header: $t('common.country'), _toggle: 'country' },
  { id: 'actions', header: '', _always: true },
])

const columns = computed(() => filterColumns(allColumnDefs.value))

function openClient(client: Client) {
  router.push(`/clients/${client.id}`)
}

function rowActions(client: Client) {
  const items = []
  if (can(P.INVOICE_CREATE)) {
    items.push({ label: $t('clients.list.actions.newInvoice'), icon: 'i-lucide-file-plus', onSelect: () => navigateTo({ path: '/invoices', query: { create: '1', clientId: client.id } }) })
  }
  if (canSeeInvoices.value) {
    items.push({ label: $t('clients.list.actions.statement'), icon: 'i-lucide-file-down', onSelect: () => downloadStatement(client) })
  }
  if (can(P.CLIENT_EDIT)) {
    items.push({ label: $t('common.edit'), icon: 'i-lucide-pencil', onSelect: () => openEdit(client) })
  }
  if (can(P.CLIENT_DELETE)) {
    items.push({ label: $t('common.delete'), icon: 'i-lucide-trash-2', color: 'error' as const, onSelect: () => openDelete(client) })
  }
  return items
}

async function downloadStatement(client: Client) {
  const { apiFetch } = useApi()
  try {
    const blob = await apiFetch<Blob>(`/v1/clients/${client.id}/statement.pdf`, { responseType: 'blob' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `situatie-facturi-${client.name}.pdf`
    a.click()
    URL.revokeObjectURL(url)
  }
  catch {
    toast.add({ title: $t('clients.statement.pdfError'), color: 'error' })
  }
}

// ── Selection and bulk delete ────────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(clients)
const bulkLoading = ref(false)
const bulkDeleteOpen = ref(false)

async function handleBulkDelete() {
  bulkDeleteOpen.value = false
  bulkLoading.value = true
  const result = await clientsStore.bulkDelete(selectedIds.value)
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.deletePartial', { deleted: result.deleted, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.deleteSuccess', { count: result.deleted }), color: 'success' })
    }
    clearSelection()
    await fetchClients()
  }
  else {
    toast.add({ title: clientsStore.error || $t('common.error'), color: 'error' })
  }
}

// ── Statement of unpaid invoices: send to every client with a balance ──
const statementBulkOpen = ref(false)
const statementBulkChecking = ref(false)
const statementBulkSending = ref(false)
const statementBulkPreview = ref<{ sent: number, skipped: number, clientsWithBalance: number } | null>(null)
const statementBulkMinBalance = ref(0.01)
const statementBulkMessage = ref('')

async function previewStatementBulk() {
  statementBulkChecking.value = true
  try {
    const { post } = useApi()
    const res = await post<any>('/v1/clients/statements/email', { dryRun: true, minBalance: statementBulkMinBalance.value })
    statementBulkPreview.value = { sent: res.sent ?? 0, skipped: res.skipped ?? 0, clientsWithBalance: res.clientsWithBalance ?? 0 }
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error || $t('clients.statement.bulkError'), color: 'error' })
  }
  finally {
    statementBulkChecking.value = false
  }
}

async function openStatementBulkModal() {
  statementBulkPreview.value = null
  statementBulkMessage.value = ''
  statementBulkOpen.value = true
  await previewStatementBulk()
}

async function sendStatementBulk() {
  statementBulkSending.value = true
  try {
    const { post } = useApi()
    const res = await post<any>('/v1/clients/statements/email', {
      minBalance: statementBulkMinBalance.value,
      message: statementBulkMessage.value || undefined,
    })
    statementBulkOpen.value = false
    toast.add({
      title: $t('clients.statement.bulkDone', { sent: res.sent ?? 0, skipped: res.skipped ?? 0, failed: res.failed ?? 0 }),
      color: (res.failed ?? 0) > 0 ? 'warning' : 'success',
    })
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error || $t('clients.statement.bulkError'), color: 'error' })
  }
  finally {
    statementBulkSending.value = false
  }
}

// ── Create, edit, delete ─────────────────────────────────────────────
const createModalOpen = ref(false)
const editModalOpen = ref(false)
const editingClient = ref<Client | null>(null)

async function openEdit(client: Client) {
  // The list row lacks the bank and address details, so saving it as is would erase them.
  const full = await clientsStore.fetchClient(client.id)
  if (!full) {
    toast.add({ title: clientsStore.error || $t('common.error'), color: 'error' })
    return
  }
  editingClient.value = full.client
  editModalOpen.value = true
}

function onClientCreated() {
  createModalOpen.value = false
  fetchClients()
}

function onClientUpdated() {
  editModalOpen.value = false
  toast.add({ title: $t('clients.clientUpdated'), color: 'success' })
  fetchClients()
}

const deleteOpen = ref(false)
const deleting = ref<Client | null>(null)
const deleteLoading = ref(false)

function openDelete(client: Client) {
  deleting.value = client
  deleteOpen.value = true
}

async function confirmDelete() {
  if (!deleting.value) return
  deleteLoading.value = true
  const ok = await clientsStore.deleteClient(deleting.value.id)
  deleteLoading.value = false
  if (ok) {
    toast.add({ title: $t('clients.clientDeleted'), color: 'success' })
    deleteOpen.value = false
    deleting.value = null
    fetchClients()
  }
  else {
    toast.add({ title: clientsStore.error || $t('common.error'), color: 'error' })
  }
}

// ── Loading ──────────────────────────────────────────────────────────
async function fetchClients() {
  clientsStore.search = search.value
  clientsStore.page = page.value
  await clientsStore.fetchClients({ withSummary: true })
}

// Another user, another tab or a background job changed something: show it without a reload
useDocumentRealtime(['client.'], () => fetchClients())

const rangeLabel = computed(() => {
  if (!total.value) return ''
  const from = (page.value - 1) * limit.value + 1
  return $t('clients.list.range', { from, to: from + clients.value.length - 1, total: total.value })
})

watch(page, () => fetchClients())

watch(() => companyStore.currentCompanyId, () => {
  search.value = ''
  clientsStore.counts = null
  clearFilters()
})

onMounted(() => {
  if (!canSeeInvoices.value && clientsStore.sort === 'openBalance') {
    clientsStore.sort = 'name' as ClientSort
  }
  fetchClients()
})
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar>
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #title>
          <span class="flex items-center gap-2">
            {{ $t('clients.title') }}
            <span v-if="total" class="text-sm font-normal text-muted tabular-nums">{{ total }}</span>
          </span>
        </template>
        <template #right>
          <UButton
            v-if="can(P.INVOICE_SEND)"
            icon="i-lucide-mail"
            color="neutral"
            variant="outline"
            class="hidden lg:inline-flex"
            :label="$t('clients.statement.bulkAction')"
            :loading="statementBulkChecking"
            @click="openStatementBulkModal"
          />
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
          <UButton v-if="can(P.CLIENT_CREATE)" icon="i-lucide-plus" @click="createModalOpen = true">
            <span class="hidden sm:inline">{{ $t('clients.addClient') }}</span>
            <span class="sm:hidden">{{ $t('clients.list.addShort') }}</span>
          </UButton>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <!-- Company-wide figures -->
      <template v-if="canSeeInvoices">
        <div v-if="stats.length" class="mb-4">
          <div class="hidden sm:block">
            <SharedStatStrip :items="stats" />
          </div>
          <div class="sm:hidden">
            <SharedStatStrip :items="stats.slice(0, 2).map(s => ({ label: s.short, value: s.value, tone: s.tone }))" />
          </div>
        </div>
        <div v-else-if="loading" class="mb-4 grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-default sm:grid-cols-3">
          <USkeleton v-for="n in 3" :key="n" class="h-20 rounded-none" :class="n === 3 ? 'hidden sm:block' : ''" />
        </div>
      </template>

      <!-- Search, sort, filters -->
      <div class="mb-3 flex flex-wrap items-center gap-1.5">
        <UInput
          v-model="search"
          :placeholder="$t('clients.list.searchPlaceholder')"
          :aria-label="$t('clients.list.searchLabel')"
          icon="i-lucide-search"
          size="lg"
          class="min-w-0 flex-1 basis-64"
          @update:model-value="onSearchInput"
        />

        <UPopover>
          <UButton
            icon="i-lucide-filter"
            color="neutral"
            variant="outline"
            :label="advancedFilterCount ? $t('clients.list.filters.button') + ' · ' + advancedFilterCount : $t('clients.list.filters.button')"
            class="hidden sm:inline-flex"
          />
          <template #content>
            <div class="p-3 min-w-64 space-y-3">
              <div v-if="clientsStore.distinctCountries.length">
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('common.country') }}</p>
                <USelectMenu v-model="countrySel" :items="countryOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('clients.list.filters.type') }}</p>
                <USelectMenu v-model="typeSel" :items="typeOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.source') }}</p>
                <USelectMenu v-model="sourceSel" :items="sourceOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.vatPayer') }}</p>
                <USelectMenu v-model="vatPayerSel" :items="vatPayerOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.hasInvoices') }}</p>
                <USelectMenu v-model="hasInvoicesSel" :items="hasInvoicesOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div v-if="anyFilter" class="pt-1 border-t border-default">
                <UButton block variant="ghost" size="xs" icon="i-lucide-x" :label="$t('suppliers.filters.clear')" @click="clearFilters" />
              </div>
            </div>
          </template>
        </UPopover>

        <USelectMenu
          v-model="clientsStore.sort"
          :items="sortOptions"
          value-key="value"
          icon="i-lucide-arrow-up-down"
          class="hidden w-56 sm:flex"
          @update:model-value="onFilterChange"
        />
      </div>

      <!-- Quick filters, scrolled sideways on a phone -->
      <div class="-mx-4 mb-4 flex gap-2 overflow-x-auto px-4 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0">
        <UButton
          v-for="chip in quickFilters"
          :key="chip.key"
          :color="chip.active ? 'primary' : 'neutral'"
          :variant="chip.active ? 'solid' : 'outline'"
          size="sm"
          class="shrink-0 rounded-full"
          :aria-pressed="chip.active"
          @click="toggleQuickFilter(chip.key)"
        >
          <span class="sm:hidden">{{ chip.short }}</span>
          <span class="hidden sm:inline">{{ chip.label }}</span>
          <span v-if="chip.count !== undefined" class="tabular-nums opacity-70">{{ chip.count }}</span>
        </UButton>
      </div>

      <SharedTableBulkBar :count="selectionCount" :loading="bulkLoading" @clear="clearSelection">
        <template #actions>
          <UButton v-if="can(P.CLIENT_DELETE)" :label="$t('bulk.delete')" icon="i-lucide-trash-2" color="error" variant="soft" size="sm" @click="bulkDeleteOpen = true" />
        </template>
      </SharedTableBulkBar>

      <!-- Table, from the small breakpoint up -->
      <UTable
        v-if="!clientsStore.error"
        :data="clients"
        :columns="columns"
        :loading="loading"
        class="hidden shrink-0 cursor-pointer sm:block"
        :ui="{
          thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
          tbody: '[&>tr]:last:[&>td]:border-b-0',
          th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
          td: 'border-b border-default align-top',
        }"
        @select="(_e: Event, row: any) => openClient(row.original)"
      >
        <template #select-header>
          <input v-model="allSelected" type="checkbox" class="accent-primary" :aria-label="$t('clients.list.selectAll')">
        </template>
        <template #select-cell="{ row }">
          <input :checked="isSelected(row.original.id)" type="checkbox" class="accent-primary" :aria-label="$t('clients.list.selectOne', { name: row.original.name })" @click.stop @change="toggle(row.original.id)">
        </template>
        <template #client-cell="{ row }">
          <div class="flex items-center gap-3">
            <UAvatar :text="getInitials(row.original.name)" size="sm" />
            <div class="min-w-0">
              <p class="flex flex-wrap items-center gap-1.5 font-semibold text-highlighted">
                <span class="max-w-80 truncate">{{ row.original.name }}</span>
                <UBadge v-if="row.original.country && row.original.country !== 'RO'" variant="subtle" size="xs" color="neutral">{{ row.original.country }}</UBadge>
                <UBadge
                  v-if="row.original.country && row.original.country !== 'RO' && EU_COUNTRY_CODES.includes(row.original.country) && row.original.viesValid !== null && row.original.viesValid !== undefined"
                  :color="row.original.viesValid ? 'success' : 'error'"
                  variant="subtle"
                  size="xs"
                >
                  {{ row.original.viesValid ? 'VIES ✓' : 'VIES ✗' }}
                </UBadge>
                <SharedPartnerStatusBadges :partner="row.original" size="xs" />
                <UBadge v-if="row.original.overdueRemindersDisabled" color="neutral" variant="outline" size="xs">{{ $t('clients.list.badges.remindersOff') }}</UBadge>
                <UBadge v-if="rowOf(row.original.id)?.hasActiveRecurring" color="info" variant="subtle" size="xs">{{ $t('clients.list.badges.recurring') }}</UBadge>
              </p>
              <p v-if="identityLine(row.original)" class="text-xs text-muted">{{ identityLine(row.original) }}</p>
            </div>
          </div>
        </template>
        <template #sales-cell="{ row }">
          <template v-if="rowOf(row.original.id)">
            <p class="font-semibold tabular-nums text-highlighted">{{ money(rowOf(row.original.id)!.net, clientsStore.summary?.currency ?? clientsStore.currency) }}</p>
            <p class="text-xs text-muted">{{ $t('clients.list.cell.invoices', { count: rowOf(row.original.id)!.invoiceCount }, rowOf(row.original.id)!.invoiceCount) }}</p>
          </template>
          <span v-else class="text-muted">-</span>
        </template>
        <template #receivable-cell="{ row }">
          <template v-if="rowOf(row.original.id)?.open.length">
            <div v-for="balance in rowOf(row.original.id)!.open" :key="balance.currency" class="not-last:mb-1">
              <p class="font-semibold tabular-nums text-highlighted">{{ money(balance.total, balance.currency) }}</p>
              <p class="text-xs" :class="balanceNote(balance).overdue ? 'text-error font-medium' : 'text-muted'">{{ balanceNote(balance).text }}</p>
            </div>
          </template>
          <span v-else-if="rowOf(row.original.id)" class="text-sm text-success">{{ $t('clients.list.cell.upToDate') }}</span>
          <span v-else class="text-muted">-</span>
        </template>
        <template #payment-cell="{ row }">
          <UTooltip v-if="paymentHabit(row.original.id)" :text="paymentHabit(row.original.id)!.hint" :disabled="!paymentHabit(row.original.id)!.hint">
            <span class="text-sm" :class="paymentHabit(row.original.id)!.tone">{{ paymentHabit(row.original.id)!.text }}</span>
          </UTooltip>
          <span v-else class="text-muted">-</span>
        </template>
        <template #lastInvoice-cell="{ row }">
          <span v-if="rowOf(row.original.id)?.lastInvoiceDate" class="tabular-nums">{{ formatDate(rowOf(row.original.id)!.lastInvoiceDate!) }}</span>
          <span v-else class="text-muted">-</span>
        </template>
        <template #vatCode-cell="{ row }">
          <span class="font-mono text-sm">{{ row.original.vatCode || '-' }}</span>
        </template>
        <template #email-cell="{ row }">
          <span class="text-sm">{{ row.original.email || '-' }}</span>
        </template>
        <template #phone-cell="{ row }">
          <span class="text-sm">{{ row.original.phone || '-' }}</span>
        </template>
        <template #county-cell="{ row }">
          <span class="text-sm">{{ row.original.county || '-' }}</span>
        </template>
        <template #country-cell="{ row }">
          <span v-if="row.original.country" class="text-sm">{{ countryFlag(row.original.country) }} {{ row.original.country }}</span>
          <span v-else class="text-sm">-</span>
        </template>
        <template #actions-cell="{ row }">
          <div class="flex justify-end" @click.stop>
            <UDropdownMenu v-if="rowActions(row.original).length" :items="rowActions(row.original)" :content="{ align: 'end' }">
              <UButton icon="i-lucide-ellipsis" variant="ghost" color="neutral" size="xs" :aria-label="$t('clients.list.actionsFor', { name: row.original.name })" />
            </UDropdownMenu>
          </div>
        </template>
      </UTable>

      <!-- Phone: one row per client -->
      <section v-if="clients.length" class="overflow-hidden rounded-lg border border-default bg-default sm:hidden">
        <p class="border-b border-default px-4 py-2 text-xs text-muted">{{ rangeLabel }}</p>
        <ul class="divide-y divide-default">
          <li v-for="client in clients" :key="client.id">
            <NuxtLink :to="`/clients/${client.id}`" class="flex items-center gap-3 px-4 py-3">
              <span class="min-w-0 flex-1">
                <span class="flex items-center gap-1.5">
                  <span class="truncate text-sm font-semibold text-highlighted">{{ client.name }}</span>
                  <SharedPartnerStatusBadges :partner="client" size="xs" />
                </span>
                <span v-if="canSeeInvoices && rowOf(client.id)" class="block truncate text-xs text-muted">
                  {{ $t('clients.list.phone.in12Months', { amount: money(rowOf(client.id)!.net, clientsStore.summary?.currency ?? clientsStore.currency) }) }}<template v-if="rowOf(client.id)!.lastInvoiceDate"> · {{ formatDate(rowOf(client.id)!.lastInvoiceDate!) }}</template>
                </span>
                <span v-else-if="identityLine(client)" class="block truncate text-xs text-muted">{{ identityLine(client) }}</span>
              </span>
              <span v-if="canSeeInvoices && rowOf(client.id)" class="shrink-0 text-right">
                <template v-if="phoneBalance(client.id)">
                  <span class="block text-sm font-semibold tabular-nums" :class="phoneBalance(client.id)!.overdue ? 'text-error' : 'text-highlighted'">{{ phoneBalance(client.id)!.amount }}</span>
                  <span class="block text-xs" :class="phoneBalance(client.id)!.overdue ? 'text-error' : 'text-muted'">{{ phoneBalance(client.id)!.overdue ? $t('clients.list.phone.overdue') : $t('clients.list.phone.receivable') }}</span>
                </template>
                <span v-else class="block text-sm text-success">{{ $t('clients.list.cell.upToDate') }}</span>
              </span>
            </NuxtLink>
          </li>
        </ul>
      </section>

      <!-- A failed request is not an empty list -->
      <UEmpty
        v-if="!loading && clientsStore.error"
        icon="i-lucide-cloud-off"
        :title="clientsStore.error"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('clients.list.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="fetchClients" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !clients.length && anyFilter"
        icon="i-lucide-search-x"
        :title="$t('clients.list.noMatches')"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('suppliers.filters.clear')" icon="i-lucide-x" variant="outline" color="neutral" @click="search = ''; clearFilters()" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !clients.length"
        icon="i-lucide-users"
        :title="$t('clients.noClients')"
        :description="$t('clients.noClientsDesc')"
        class="py-12"
      >
        <template #actions>
          <UButton v-if="can(P.CLIENT_CREATE)" :label="$t('clients.addClient')" icon="i-lucide-plus" @click="createModalOpen = true" />
        </template>
      </UEmpty>

      <!-- Pagination -->
      <div v-if="total > 0" class="mt-auto flex items-center justify-between gap-3 border-t border-default pt-4">
        <span class="hidden text-sm text-muted sm:inline">{{ rangeLabel }}</span>
        <UPagination v-if="total > limit" v-model:page="page" :total="total" :items-per-page="limit" />
      </div>

      <SharedClientFormModal v-model:open="createModalOpen" @saved="onClientCreated" />
      <SharedClientFormModal v-model:open="editModalOpen" :client="editingClient" @saved="onClientUpdated" />

      <!-- Delete one client -->
      <UModal v-model:open="deleteOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('clients.deleteClient') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('clients.deleteClientConfirm') }}</p>
          <p class="mt-2 text-sm text-muted">{{ $t('clients.deleteClientNote') }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="deleteOpen = false" />
            <UButton :label="$t('common.delete')" color="error" :loading="deleteLoading" @click="confirmDelete" />
          </div>
        </template>
      </UModal>

      <!-- Bulk delete -->
      <UModal v-model:open="bulkDeleteOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.deleteConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.deleteConfirmDescription', { count: selectionCount }) }}</p>
          <p class="mt-2 text-sm text-muted">{{ $t('clients.deleteClientNote') }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="bulkDeleteOpen = false" />
            <UButton :label="$t('common.delete')" color="error" :loading="bulkLoading" @click="handleBulkDelete" />
          </div>
        </template>
      </UModal>

      <!-- Send statement to all clients with a balance -->
      <UModal v-model:open="statementBulkOpen" :title="$t('clients.statement.bulkTitle')">
        <template #body>
          <div class="space-y-4">
            <UFormField :label="$t('clients.statement.bulkMinBalance')">
              <UInput v-model.number="statementBulkMinBalance" type="number" min="0" step="0.01" class="w-40" @change="previewStatementBulk" />
            </UFormField>
            <UFormField :label="$t('clients.statement.message')">
              <UTextarea v-model="statementBulkMessage" :rows="3" :placeholder="$t('clients.statement.messagePlaceholder')" class="w-full" />
            </UFormField>
            <div v-if="statementBulkChecking" class="text-sm text-muted">{{ $t('clients.statement.bulkChecking') }}</div>
            <div v-else-if="statementBulkPreview" class="text-sm space-y-1">
              <p class="font-medium">{{ $t('clients.statement.bulkSummary', statementBulkPreview.sent) }}</p>
              <p class="text-muted">{{ $t('clients.statement.bulkSkipped', statementBulkPreview.skipped) }}</p>
              <p v-if="statementBulkPreview.clientsWithBalance > 0 && statementBulkPreview.sent === 0" class="text-warning">{{ $t('clients.statement.bulkNoRecipients') }}</p>
            </div>
          </div>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2 w-full">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="statementBulkOpen = false" />
            <UButton
              :label="$t('clients.statement.bulkConfirm', { count: statementBulkPreview?.sent ?? 0 })"
              icon="i-lucide-send"
              :loading="statementBulkSending"
              :disabled="statementBulkChecking || !statementBulkPreview || statementBulkPreview.sent === 0"
              @click="sendStatementBulk"
            />
          </div>
        </template>
      </UModal>
    </template>
  </UDashboardPanel>
</template>
