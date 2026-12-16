<script setup lang="ts">
import type { Supplier } from '~/types'
import type { PartyListRow, PartyOpenBalance, SupplierSort } from '~/stores/suppliers'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('suppliers.title') })
const router = useRouter()
const store = useSupplierStore()
const companyStore = useCompanyStore()
const { can } = usePermissions()
const toast = useToast()
const { money, date: formatDate, dayMonth, monthLong } = useInsightsFormat()

// The money figures and the filters built on them need the invoices, which not every role sees.
const canSeeInvoices = computed(() => can(P.INVOICE_VIEW))

const { visibility: columnVisibility, toggle: toggleColumn, filterColumns, toggleableColumns } = useColumnVisibility('storno:suppliers:columns', [
  { key: 'email', label: $t('common.email'), default: false },
  { key: 'phone', label: $t('common.phone'), default: false },
  { key: 'vatCode', label: $t('suppliers.vatCode'), default: false },
  { key: 'county', label: $t('common.county'), default: false },
])

const page = ref(1)
const limit = ref(PAGINATION.DEFAULT_LIMIT)
const search = ref('')

const loading = computed(() => store.loading)
const suppliers = computed(() => store.items)
const total = computed(() => store.total)

function rowOf(id: string): PartyListRow | undefined {
  return store.rows[id]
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

/** CIF and city on one line under the name. */
function identityLine(supplier: Supplier): string {
  return [supplier.cif, supplier.city].filter(Boolean).join(' · ')
}

function overdueTotal(balance: PartyOpenBalance): number {
  return Number(balance.overdue || 0)
}

/** The line under an open amount: the overdue part in red, else how many invoices and the next due date. */
function balanceNote(balance: PartyOpenBalance): { text: string, overdue: boolean } {
  if (overdueTotal(balance) > 0 && balance.oldestOverdueDate) {
    return { text: $t('suppliers.list.cell.overdueSince', { amount: plainAmount(balance.overdue), date: dayMonth(balance.oldestOverdueDate) }), overdue: true }
  }
  if (balance.nextDueDate) {
    return { text: $t('suppliers.list.cell.openDue', { count: balance.openCount, date: dayMonth(balance.nextDueDate) }, balance.openCount), overdue: false }
  }
  return { text: $t('suppliers.list.cell.openNoDue', { count: balance.openCount }, balance.openCount), overdue: false }
}

/** The phone list shows one amount per supplier: the largest balance, labelled overdue when part of it is. */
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
  const s = store.summary
  if (!s) return []
  const fallbackCurrency = s.currency
  const open = s.open.filter(o => Number(o.total) > 0)
  const overdue = s.open.filter(o => Number(o.overdue) > 0)
  const firstOpen = open[0]
  const firstOverdue = overdue[0]
  const others = (list: typeof open, key: 'total' | 'overdue') => list.slice(1).map(o => ({ amount: o[key], currency: o.currency }))
  const withOthers = (parts: string[], extra: string) => (extra ? [...parts, $t('suppliers.list.hints.otherCurrencies', { amounts: extra })] : parts).join(' · ')

  return [
    {
      label: $t('suppliers.list.figures.payable'),
      short: $t('suppliers.list.figures.payableShort'),
      value: firstOpen ? money(firstOpen.total, firstOpen.currency) : money(0, fallbackCurrency),
      hint: withOthers([
        $t('suppliers.list.hints.partners', { count: s.openPartners }, s.openPartners),
        $t('suppliers.list.hints.withVat'),
        $t('suppliers.list.hints.asOf', { date: formatDate(s.asOf) }),
      ], joinAmounts(others(open, 'total'))),
    },
    {
      label: $t('suppliers.list.figures.overdue'),
      short: $t('suppliers.list.figures.overdueShort'),
      value: firstOverdue ? money(firstOverdue.overdue, firstOverdue.currency) : money(0, firstOpen?.currency ?? fallbackCurrency),
      tone: firstOverdue ? 'error' as const : undefined,
      hint: firstOverdue
        ? withOthers([
            $t('suppliers.list.hints.partners', { count: s.overduePartners }, s.overduePartners),
            ...(s.oldestOverdueDate ? [$t('suppliers.list.hints.oldestOverdue', { date: formatDate(s.oldestOverdueDate) })] : []),
          ], joinAmounts(others(overdue, 'overdue')))
        : $t('suppliers.list.hints.noOverdue'),
    },
    {
      label: $t('suppliers.list.figures.purchases'),
      short: $t('suppliers.list.figures.purchases'),
      value: money(s.net, s.currency),
      hint: [
        $t('suppliers.list.hints.withoutVat'),
        $t('suppliers.list.hints.since', { month: monthLong(s.period.from) }),
        $t('suppliers.list.hints.invoicedPartners', { count: s.invoicedPartners }, s.invoicedPartners),
      ].join(' · '),
    },
  ]
})

// ── Search, sort, filters ────────────────────────────────────────────
const onSearchInput = useDebounceFn(() => onFilterChange(), 300)

const sortOptions = computed(() => [
  ...(canSeeInvoices.value ? [{ value: 'openBalance', label: $t('suppliers.list.sort.openBalance') }] : []),
  { value: 'recent', label: $t('suppliers.sort.recent') },
  { value: 'mostInvoiced', label: $t('suppliers.sort.mostInvoiced') },
  { value: 'mostInvoices', label: $t('suppliers.sort.mostInvoices') },
  { value: 'recentActivity', label: $t('suppliers.sort.recentActivity') },
  { value: 'name', label: $t('suppliers.sort.name') },
])

// USelectMenu reserves '' as the cleared sentinel, so every option needs a non-empty value.
// 'all' stands for "no filter" in the UI and becomes '' in the store.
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

const vatPayerSel = computed({
  get: () => store.vatPayerFilter || 'all',
  set: (v: string) => { store.vatPayerFilter = v === 'all' ? '' : v as any },
})
const hasInvoicesSel = computed({
  get: () => store.hasInvoicesFilter || 'all',
  set: (v: string) => { store.hasInvoicesFilter = v === 'all' ? '' : v as any },
})
const sourceSel = computed({
  get: () => store.sourceFilter || 'all',
  set: (v: string) => { store.sourceFilter = v === 'all' ? '' : v as any },
})

const advancedFilterCount = computed(() =>
  [store.hasInvoicesFilter, store.sourceFilter, store.vatPayerFilter === 'yes'].filter(Boolean).length,
)

const anyFilter = computed(() =>
  !!search.value || !!store.vatPayerFilter || !!store.hasInvoicesFilter || !!store.sourceFilter
  || store.unpaidFilter || store.overdueFilter || store.inactiveFilter || store.noRecentFilter,
)

// Quick filters: one click for the questions asked most often. "Non VAT payer" is the vat payer
// filter of the popover, so the two always agree.
const quickFilters = computed(() => {
  const c = store.counts
  const chips = [
    { key: 'all', label: $t('suppliers.list.quick.all'), short: $t('suppliers.list.quick.all'), count: c?.all, active: !store.unpaidFilter && !store.overdueFilter && !store.inactiveFilter && !store.noRecentFilter && !store.vatPayerFilter && !store.hasInvoicesFilter && !store.sourceFilter, money: false },
    { key: 'unpaid', label: $t('suppliers.list.quick.unpaid'), short: $t('suppliers.list.quick.unpaidShort'), count: c?.unpaid, active: store.unpaidFilter, money: true },
    { key: 'overdue', label: $t('suppliers.list.quick.overdue'), short: $t('suppliers.list.quick.overdueShort'), count: c?.overdue, active: store.overdueFilter, money: true },
    { key: 'inactive', label: $t('suppliers.list.quick.inactive'), short: $t('suppliers.list.quick.inactiveShort'), count: c?.inactive, active: store.inactiveFilter, money: false },
    { key: 'nonVatPayer', label: $t('suppliers.list.quick.nonVatPayer'), short: $t('suppliers.list.quick.nonVatPayerShort'), count: c?.nonVatPayer, active: store.vatPayerFilter === 'no', money: false },
    { key: 'noRecent', label: $t('suppliers.list.quick.noRecent'), short: $t('suppliers.list.quick.noRecentShort'), count: c?.noRecentInvoices, active: store.noRecentFilter, money: true },
  ]
  return chips.filter(chip => !chip.money || canSeeInvoices.value)
})

function toggleQuickFilter(key: string) {
  if (key === 'all') return clearFilters()
  if (key === 'unpaid') store.unpaidFilter = !store.unpaidFilter
  if (key === 'overdue') store.overdueFilter = !store.overdueFilter
  if (key === 'inactive') store.inactiveFilter = !store.inactiveFilter
  if (key === 'nonVatPayer') store.vatPayerFilter = store.vatPayerFilter === 'no' ? '' : 'no'
  if (key === 'noRecent') store.noRecentFilter = !store.noRecentFilter
  onFilterChange()
}

// Back to the first page. The page watcher fetches when the page changes, so fetch here only
// when it does not, else every filter change on page two loads twice.
function onFilterChange() {
  if (page.value !== 1) page.value = 1
  else fetchSuppliers()
}

function clearFilters() {
  store.vatPayerFilter = ''
  store.hasInvoicesFilter = ''
  store.sourceFilter = ''
  store.unpaidFilter = false
  store.overdueFilter = false
  store.inactiveFilter = false
  store.noRecentFilter = false
  onFilterChange()
}

// ── Table ────────────────────────────────────────────────────────────
const allColumnDefs = computed(() => [
  { id: 'select', header: '', accessorKey: 'id', size: 40, _always: true },
  { id: 'supplier', header: $t('suppliers.list.columns.supplier'), accessorFn: (row: any) => row.name, _always: true },
  ...(canSeeInvoices.value
    ? [
        { id: 'purchases', header: $t('suppliers.list.columns.purchases'), _always: true },
        { id: 'payable', header: $t('suppliers.list.columns.payable'), _always: true },
        { id: 'lastInvoice', header: $t('suppliers.list.columns.lastInvoice'), _always: true },
      ]
    : []),
  { accessorKey: 'vatCode', header: $t('suppliers.vatCode'), _toggle: 'vatCode' },
  { accessorKey: 'email', header: $t('common.email'), _toggle: 'email' },
  { accessorKey: 'phone', header: $t('common.phone'), _toggle: 'phone' },
  { accessorKey: 'county', header: $t('common.county'), _toggle: 'county' },
  { id: 'actions', header: '', _always: true },
])

const columns = computed(() => filterColumns(allColumnDefs.value))

function openSupplier(supplier: Supplier) {
  router.push(`/suppliers/${supplier.id}`)
}

function rowActions(supplier: Supplier) {
  const items = []
  if (can(P.CLIENT_EDIT)) {
    items.push({ label: $t('common.edit'), icon: 'i-lucide-pencil', onSelect: () => openEdit(supplier) })
  }
  if (can(P.CLIENT_DELETE)) {
    items.push({ label: $t('common.delete'), icon: 'i-lucide-trash-2', color: 'error' as const, onSelect: () => openDelete(supplier) })
  }
  return items
}

// ── Selection and bulk delete ────────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(suppliers)
const bulkLoading = ref(false)
const bulkDeleteOpen = ref(false)

async function handleBulkDelete() {
  bulkDeleteOpen.value = false
  bulkLoading.value = true
  const result = await store.bulkDelete(selectedIds.value)
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.deletePartial', { deleted: result.deleted, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.deleteSuccess', { count: result.deleted }), color: 'success' })
    }
    clearSelection()
    await fetchSuppliers()
  }
  else {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
  }
}

// ── Create, edit, delete ─────────────────────────────────────────────
const createModalOpen = ref(false)
const editModalOpen = ref(false)
const editingSupplier = ref<Supplier | null>(null)

async function openEdit(supplier: Supplier) {
  // The list row lacks the bank and address details, so saving it as is would erase them.
  const full = await store.fetchSupplier(supplier.id)
  if (!full) {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
    return
  }
  editingSupplier.value = full.supplier
  editModalOpen.value = true
}

function onSupplierCreated() {
  toast.add({ title: $t('suppliers.supplierCreated'), color: 'success' })
  fetchSuppliers()
}

function onSupplierUpdated() {
  editModalOpen.value = false
  toast.add({ title: $t('suppliers.supplierUpdated'), color: 'success' })
  fetchSuppliers()
}

const deleteOpen = ref(false)
const deleting = ref<Supplier | null>(null)
const deleteLoading = ref(false)

function openDelete(supplier: Supplier) {
  deleting.value = supplier
  deleteOpen.value = true
}

async function confirmDelete() {
  if (!deleting.value) return
  deleteLoading.value = true
  const ok = await store.deleteSupplier(deleting.value.id)
  deleteLoading.value = false
  if (ok) {
    toast.add({ title: $t('suppliers.supplierDeleted'), color: 'success' })
    deleteOpen.value = false
    deleting.value = null
    fetchSuppliers()
  }
  else {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
  }
}

// ── Loading ──────────────────────────────────────────────────────────
async function fetchSuppliers() {
  store.search = search.value
  store.page = page.value
  await store.fetchSuppliers()
}

const rangeLabel = computed(() => {
  if (!total.value) return ''
  const from = (page.value - 1) * limit.value + 1
  return $t('suppliers.list.range', { from, to: from + suppliers.value.length - 1, total: total.value })
})

watch(page, () => fetchSuppliers())

watch(() => companyStore.currentCompanyId, () => {
  search.value = ''
  store.counts = null
  clearFilters()
})

onMounted(() => {
  if (!canSeeInvoices.value && store.sort === 'openBalance') {
    store.sort = 'name' as SupplierSort
  }
  fetchSuppliers()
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
            {{ $t('suppliers.title') }}
            <span v-if="total" class="text-sm font-normal text-muted tabular-nums">{{ total }}</span>
          </span>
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
          <UButton v-if="can(P.CLIENT_CREATE)" icon="i-lucide-plus" @click="createModalOpen = true">
            <span class="hidden sm:inline">{{ $t('suppliers.addSupplier') }}</span>
            <span class="sm:hidden">{{ $t('suppliers.list.addShort') }}</span>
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
          :placeholder="$t('suppliers.list.searchPlaceholder')"
          :aria-label="$t('suppliers.list.searchLabel')"
          icon="i-lucide-search"
          size="lg"
          class="min-w-0 flex-1 basis-64"
          @update:model-value="onSearchInput"
        />

        <USelectMenu
          v-model="store.sort"
          :items="sortOptions"
          value-key="value"
          icon="i-lucide-arrow-up-down"
          class="hidden w-56 sm:flex"
          @update:model-value="onFilterChange"
        />

        <UPopover>
          <UButton
            icon="i-lucide-filter"
            color="neutral"
            variant="outline"
            :label="advancedFilterCount ? $t('suppliers.filters.title') + ' · ' + advancedFilterCount : $t('suppliers.filters.title')"
            class="hidden sm:inline-flex"
          />
          <template #content>
            <div class="p-3 min-w-64 space-y-3">
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.vatPayer') }}</p>
                <USelectMenu v-model="vatPayerSel" :items="vatPayerOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.hasInvoices') }}</p>
                <USelectMenu v-model="hasInvoicesSel" :items="hasInvoicesOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.source') }}</p>
                <USelectMenu v-model="sourceSel" :items="sourceOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div v-if="anyFilter" class="pt-1 border-t border-default">
                <UButton block variant="ghost" size="xs" icon="i-lucide-x" :label="$t('suppliers.filters.clear')" @click="clearFilters" />
              </div>
            </div>
          </template>
        </UPopover>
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
        v-if="!store.error"
        :data="suppliers"
        :columns="columns"
        :loading="loading"
        class="hidden shrink-0 cursor-pointer sm:block"
        :ui="{
          thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
          tbody: '[&>tr]:last:[&>td]:border-b-0',
          th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
          td: 'border-b border-default align-top',
        }"
        @select="(_e: Event, row: any) => openSupplier(row.original)"
      >
        <template #select-header>
          <input v-model="allSelected" type="checkbox" class="accent-primary" :aria-label="$t('suppliers.list.selectAll')">
        </template>
        <template #select-cell="{ row }">
          <input :checked="isSelected(row.original.id)" type="checkbox" class="accent-primary" :aria-label="$t('suppliers.list.selectOne', { name: row.original.name })" @click.stop @change="toggle(row.original.id)">
        </template>
        <template #supplier-cell="{ row }">
          <div class="flex items-center gap-3">
            <UAvatar :text="getInitials(row.original.name)" size="sm" />
            <div class="min-w-0">
              <p class="flex flex-wrap items-center gap-1.5 font-semibold text-highlighted">
                <span class="max-w-80 truncate">{{ row.original.name }}</span>
                <SharedPartnerStatusBadges :partner="row.original" size="xs" vies />
              </p>
              <p v-if="identityLine(row.original)" class="text-xs text-muted">
                <span class="font-mono">{{ row.original.cif }}</span><template v-if="row.original.cif && row.original.city"> · </template>{{ row.original.city }}
              </p>
            </div>
          </div>
        </template>
        <template #purchases-cell="{ row }">
          <template v-if="rowOf(row.original.id)">
            <p class="font-semibold tabular-nums text-highlighted">{{ money(rowOf(row.original.id)!.net, store.summary?.currency ?? store.currency) }}</p>
            <p class="text-xs text-muted">{{ $t('suppliers.list.cell.invoices', { count: rowOf(row.original.id)!.invoiceCount }, rowOf(row.original.id)!.invoiceCount) }}</p>
          </template>
          <span v-else class="text-muted">-</span>
        </template>
        <template #payable-cell="{ row }">
          <template v-if="rowOf(row.original.id)?.open.length">
            <div v-for="balance in rowOf(row.original.id)!.open" :key="balance.currency" class="not-last:mb-1">
              <p class="font-semibold tabular-nums text-highlighted">{{ money(balance.total, balance.currency) }}</p>
              <p class="text-xs" :class="balanceNote(balance).overdue ? 'text-error font-medium' : 'text-muted'">{{ balanceNote(balance).text }}</p>
            </div>
          </template>
          <span v-else-if="rowOf(row.original.id)" class="text-sm text-success">{{ $t('suppliers.list.cell.upToDate') }}</span>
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
        <template #actions-cell="{ row }">
          <div class="flex justify-end" @click.stop>
            <UDropdownMenu v-if="rowActions(row.original).length" :items="rowActions(row.original)" :content="{ align: 'end' }">
              <UButton icon="i-lucide-ellipsis" variant="ghost" color="neutral" size="xs" :aria-label="$t('suppliers.list.actionsFor', { name: row.original.name })" />
            </UDropdownMenu>
          </div>
        </template>
      </UTable>

      <!-- Phone: one row per supplier -->
      <section v-if="suppliers.length" class="overflow-hidden rounded-lg border border-default bg-default sm:hidden">
        <p class="border-b border-default px-4 py-2 text-xs text-muted">{{ rangeLabel }}</p>
        <ul class="divide-y divide-default">
          <li v-for="supplier in suppliers" :key="supplier.id">
            <NuxtLink :to="`/suppliers/${supplier.id}`" class="flex items-center gap-3 px-4 py-3">
              <span class="min-w-0 flex-1">
                <span class="flex items-center gap-1.5">
                  <span class="truncate text-sm font-semibold text-highlighted">{{ supplier.name }}</span>
                  <SharedPartnerStatusBadges :partner="supplier" size="xs" />
                </span>
                <span v-if="canSeeInvoices && rowOf(supplier.id)" class="block truncate text-xs text-muted">
                  {{ $t('suppliers.list.phone.in12Months', { amount: money(rowOf(supplier.id)!.net, store.summary?.currency ?? store.currency) }) }}<template v-if="rowOf(supplier.id)!.lastInvoiceDate"> · {{ formatDate(rowOf(supplier.id)!.lastInvoiceDate!) }}</template>
                </span>
                <span v-else-if="identityLine(supplier)" class="block truncate text-xs text-muted">{{ identityLine(supplier) }}</span>
              </span>
              <span v-if="canSeeInvoices && rowOf(supplier.id)" class="shrink-0 text-right">
                <template v-if="phoneBalance(supplier.id)">
                  <span class="block text-sm font-semibold tabular-nums" :class="phoneBalance(supplier.id)!.overdue ? 'text-error' : 'text-highlighted'">{{ phoneBalance(supplier.id)!.amount }}</span>
                  <span class="block text-xs" :class="phoneBalance(supplier.id)!.overdue ? 'text-error' : 'text-muted'">{{ phoneBalance(supplier.id)!.overdue ? $t('suppliers.list.phone.overdue') : $t('suppliers.list.phone.payable') }}</span>
                </template>
                <span v-else class="block text-sm text-success">{{ $t('suppliers.list.cell.upToDate') }}</span>
              </span>
            </NuxtLink>
          </li>
        </ul>
      </section>

      <!-- A failed request is not an empty list -->
      <UEmpty
        v-if="!loading && store.error"
        icon="i-lucide-cloud-off"
        :title="store.error"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('suppliers.list.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="fetchSuppliers" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !suppliers.length && anyFilter"
        icon="i-lucide-search-x"
        :title="$t('suppliers.list.noMatches')"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('suppliers.filters.clear')" icon="i-lucide-x" variant="outline" color="neutral" @click="search = ''; clearFilters()" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !suppliers.length"
        icon="i-lucide-truck"
        :title="$t('suppliers.noSuppliers')"
        :description="$t('suppliers.noSuppliersDesc')"
        class="py-12"
      >
        <template #actions>
          <UButton v-if="can(P.CLIENT_CREATE)" :label="$t('suppliers.addSupplier')" icon="i-lucide-plus" @click="createModalOpen = true" />
        </template>
      </UEmpty>

      <!-- Pagination -->
      <div v-if="total > 0" class="mt-auto flex items-center justify-between gap-3 border-t border-default pt-4">
        <span class="hidden text-sm text-muted sm:inline">{{ rangeLabel }}</span>
        <UPagination v-if="total > limit" v-model:page="page" :total="total" :items-per-page="limit" />
      </div>

      <SharedSupplierFormModal v-model:open="createModalOpen" @saved="onSupplierCreated" />
      <SharedSupplierFormModal v-model:open="editModalOpen" :supplier="editingSupplier" @saved="onSupplierUpdated" />

      <!-- Delete one supplier -->
      <UModal v-model:open="deleteOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('suppliers.deleteSupplier') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('suppliers.deleteSupplierConfirm') }}</p>
          <p v-if="deleting" class="mt-2 text-sm text-muted">{{ $t('suppliers.list.deleteNote', { name: deleting.name }) }}</p>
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
          <p class="mt-2 text-sm text-muted">{{ $t('suppliers.list.bulkDeleteNote') }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="bulkDeleteOpen = false" />
            <UButton :label="$t('common.delete')" color="error" :loading="bulkLoading" @click="handleBulkDelete" />
          </div>
        </template>
      </UModal>
    </template>
  </UDashboardPanel>
</template>
