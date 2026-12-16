<script setup lang="ts">
import type { SortingState } from '@tanstack/vue-table'
import type { ProformaStatus } from '~/types/enums'
import type { ProformaInvoice } from '~/types'
import type { ProformaCurrencyAmount, ProformaListRow } from '~/stores/proformaInvoices'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('proformaInvoices.title') })
const { can } = usePermissions()
const router = useRouter()
const route = useRoute()
const toast = useToast()
const proformaStore = useProformaInvoiceStore()
const companyStore = useCompanyStore()
const { money, number: formatNumber, date: formatDate } = useInsightsFormat()

const page = ref(1)
const limit = ref(PAGINATION.DEFAULT_LIMIT)
const search = ref('')
const sorting = ref<SortingState>([])

// ── Create / edit / copy slideover ──────────────────────────────────
const formSlideoverOpen = ref(false)
const formSlideoverTitle = ref('')
const formEditProforma = ref<ProformaInvoice | null>(null)
const formCopyOf = ref<string | undefined>(undefined)

function openCreateSlideover() {
  formEditProforma.value = null
  formCopyOf.value = undefined
  formSlideoverTitle.value = $t('proformaInvoices.newProforma')
  formSlideoverOpen.value = true
}

async function openEditSlideover(uuid: string) {
  const proforma = await proformaStore.fetchProforma(uuid)
  if (!proforma) {
    toast.add({ title: $t('common.error'), color: 'error' })
    return
  }
  if (proforma.status !== 'draft') {
    toast.add({ title: $t('proformaInvoices.notEditable'), color: 'warning' })
    router.replace(`/proforma-invoices/${uuid}`)
    return
  }
  formEditProforma.value = proforma
  formCopyOf.value = undefined
  formSlideoverTitle.value = $t('proformaInvoices.editProforma')
  formSlideoverOpen.value = true
}

function openCopySlideover(uuid: string) {
  formEditProforma.value = null
  formCopyOf.value = uuid
  formSlideoverTitle.value = $t('proformaInvoices.copyProforma')
  formSlideoverOpen.value = true
}

function onFormSaved(proforma: ProformaInvoice) {
  formSlideoverOpen.value = false
  toast.add({
    title: formEditProforma.value ? $t('proformaInvoices.updateSuccess') : $t('proformaInvoices.createSuccess'),
    color: 'success',
    icon: 'i-lucide-check',
  })
  fetchProformas()
  router.push(`/proforma-invoices/${proforma.id}`)
}

function checkSlideoverQueryParams() {
  const copyOfParam = route.query.copyOf as string | undefined
  const editParam = route.query.edit as string | undefined
  if (copyOfParam) {
    openCopySlideover(copyOfParam)
  }
  else if (editParam) {
    openEditSlideover(editParam)
  }
  else if (route.query.create) {
    openCreateSlideover()
  }
}

// ── Row actions ────────────────────────────────────────────────────
function getRowActions(proforma: ProformaListRow) {
  const group: any[] = []

  if (can(P.INVOICE_CREATE)) {
    group.push({
      label: $t('common.copy'),
      icon: 'i-lucide-copy',
      onSelect: () => openCopySlideover(proforma.id),
    })
  }

  if (can(P.INVOICE_EDIT) && proforma.status === 'draft') {
    group.push({
      label: $t('common.edit'),
      icon: 'i-lucide-pencil',
      onSelect: () => openEditSlideover(proforma.id),
    })
  }

  return [group]
}

/** "Facturează" is offered on accepted proformas with no invoice yet, as in the approved design. */
function canInvoice(proforma: ProformaListRow) {
  return can(P.INVOICE_CREATE) && proforma.status === 'accepted' && !proforma.convertedInvoiceId
}

// ── Conversion, same endpoint and confirmation as the proforma page ──
const convertTarget = ref<ProformaListRow | null>(null)
const convertOpen = ref(false)
const converting = ref(false)

function askConvert(proforma: ProformaListRow) {
  convertTarget.value = proforma
  convertOpen.value = true
}

async function onConvert() {
  const target = convertTarget.value
  if (!target) return
  converting.value = true
  const invoice = await proformaStore.convertToInvoice(target.id)
  converting.value = false
  convertOpen.value = false
  if (invoice) {
    toast.add({ title: $t('proformaInvoices.list.convertSuccess', { number: target.number }), color: 'success', icon: 'i-lucide-check' })
    router.push(`/invoices/${invoice.id}`)
  }
  else {
    toast.add({ title: $t('proformaInvoices.convertError'), description: proformaStore.error ?? undefined, color: 'error', icon: 'i-lucide-x' })
  }
}

// ── Selection ──────────────────────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(
  computed(() => proformaStore.items),
)
const bulkLoading = ref(false)
const deleteConfirmOpen = ref(false)

const eligibleForDelete = computed(() =>
  proformaStore.items.filter(i => selectedIds.value.includes(i.id) && ['draft', 'cancelled'].includes(i.status)),
)

async function handleBulkDelete() {
  deleteConfirmOpen.value = false
  if (!eligibleForDelete.value.length) {
    toast.add({ title: $t('bulk.noneEligible'), color: 'warning' })
    return
  }
  bulkLoading.value = true
  const result = await proformaStore.bulkDelete(eligibleForDelete.value.map(i => i.id))
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({
        title: $t('bulk.deletePartial', { deleted: result.deleted, errors: result.errors.length }),
        description: [...new Set(result.errors.map(e => e.error))].join(' '),
        color: 'warning',
      })
    }
    else {
      toast.add({ title: $t('bulk.deleteSuccess', { count: result.deleted }), color: 'success' })
    }
    clearSelection()
    await fetchProformas()
  }
  else {
    toast.add({ title: proformaStore.error || $t('common.error'), color: 'error' })
  }
}

const loading = computed(() => proformaStore.loading)
const proformas = computed(() => proformaStore.items)
const total = computed(() => proformaStore.total)

// ── Quick filters ──────────────────────────────────────────────────
// Each chip is one combination of the lifecycle filters; the counts come from the same conditions
// on the server, for the whole company.
type QuickKey = 'all' | 'drafts' | 'awaitingResponse' | 'acceptedNotInvoiced' | 'expiringSoon' | 'expired' | 'invoiced'

interface LifecycleFilters {
  status: ProformaStatus | null
  convertedToInvoice: '' | 'yes' | 'no'
  expired: '' | 'yes' | 'no' | 'unresolved'
  expiringSoon: boolean
}

const QUICK: Record<QuickKey, LifecycleFilters> = {
  all: { status: null, convertedToInvoice: '', expired: '', expiringSoon: false },
  drafts: { status: 'draft' as ProformaStatus, convertedToInvoice: '', expired: '', expiringSoon: false },
  awaitingResponse: { status: 'sent' as ProformaStatus, convertedToInvoice: '', expired: '', expiringSoon: false },
  acceptedNotInvoiced: { status: 'accepted' as ProformaStatus, convertedToInvoice: 'no', expired: '', expiringSoon: false },
  expiringSoon: { status: null, convertedToInvoice: '', expired: '', expiringSoon: true },
  expired: { status: null, convertedToInvoice: '', expired: 'unresolved', expiringSoon: false },
  invoiced: { status: null, convertedToInvoice: 'yes', expired: '', expiringSoon: false },
}

const activeQuick = computed<QuickKey | null>(() => {
  const f = proformaStore.filters
  for (const [key, combo] of Object.entries(QUICK) as [QuickKey, LifecycleFilters][]) {
    if (f.status === combo.status && f.convertedToInvoice === combo.convertedToInvoice && f.expired === combo.expired && f.expiringSoon === combo.expiringSoon) {
      return key
    }
  }
  return null
})

const quickFilters = computed(() => {
  const c = proformaStore.counts
  const keys: QuickKey[] = ['all', 'drafts', 'awaitingResponse', 'acceptedNotInvoiced', 'expiringSoon', 'expired', 'invoiced']
  return keys.map(key => ({
    key,
    label: $t(`proformaInvoices.list.quick.${key}`),
    count: c?.[key],
    active: activeQuick.value === key,
    urgent: key === 'expiringSoon' && (c?.expiringSoon ?? 0) > 0,
  }))
})

function applyQuick(key: QuickKey) {
  // A second click on the active chip goes back to all proformas.
  const combo = QUICK[activeQuick.value === key ? 'all' : key]
  Object.assign(proformaStore.filters, combo)
  onFilterChange()
}

// ── Advanced filters (popover) ──────────────────────────────────────
const statusOptions = computed(() => [
  { label: $t('common.all'), value: 'all' },
  ...(['draft', 'sent', 'accepted', 'rejected', 'converted', 'cancelled', 'expired'] as const).map(s => ({ label: $t(`proformaInvoices.list.status.${s}`), value: s })),
])

const convertedOptions = computed(() => [
  { value: 'all', label: $t('deliveryNotes.filters.convertedAll') },
  { value: 'yes', label: $t('deliveryNotes.filters.convertedYes') },
  { value: 'no', label: $t('deliveryNotes.filters.convertedNo') },
])

const expiredOptions = computed(() => [
  { value: 'all', label: $t('proformaInvoices.filters.expiredAll') },
  { value: 'yes', label: $t('proformaInvoices.filters.expiredYes') },
  { value: 'unresolved', label: $t('proformaInvoices.list.filters.expiredUnresolved') },
  { value: 'no', label: $t('proformaInvoices.filters.expiredNo') },
])

// The select menus cannot hold an empty string, so "all" stands for no filter.
const statusSel = computed({
  get: () => proformaStore.filters.status || 'all',
  set: (v: string) => { proformaStore.filters.status = v === 'all' ? null : v as ProformaStatus },
})
const convertedSel = computed({
  get: () => proformaStore.filters.convertedToInvoice || 'all',
  set: (v: string) => { proformaStore.filters.convertedToInvoice = (v === 'all' ? '' : v) as any },
})
const expiredSel = computed({
  get: () => proformaStore.filters.expired || 'all',
  set: (v: string) => { proformaStore.filters.expired = (v === 'all' ? '' : v) as any },
})
const dateFrom = computed({
  get: () => proformaStore.filters.dateFrom ?? '',
  set: (v: string) => { proformaStore.filters.dateFrom = v || null },
})
const dateTo = computed({
  get: () => proformaStore.filters.dateTo ?? '',
  set: (v: string) => { proformaStore.filters.dateTo = v || null },
})
const currencySel = computed({
  get: () => proformaStore.filters.currency || 'all',
  set: (v: string) => { proformaStore.filters.currency = v === 'all' ? null : v },
})

const currencyOptions = computed(() => [
  { value: 'all', label: $t('proformaInvoices.list.currencyAll') },
  ...proformaStore.distinctCurrencies.map(c => ({ value: c, label: c })),
])

const popoverFilterCount = computed(() => [
  activeQuick.value === null && proformaStore.filters.status,
  activeQuick.value === null && proformaStore.filters.convertedToInvoice,
  activeQuick.value === null && proformaStore.filters.expired,
  proformaStore.filters.dateFrom,
  proformaStore.filters.dateTo,
].filter(Boolean).length)

const hasAnyFilter = computed(() => activeQuick.value !== 'all' || !!proformaStore.filters.dateFrom || !!proformaStore.filters.dateTo || !!proformaStore.filters.currency || !!search.value)

/** Any filter change starts again from the first page. */
function onFilterChange() {
  clearSelection()
  if (page.value !== 1) {
    page.value = 1 // the page watcher fetches
    return
  }
  fetchProformas()
}

function clearAllFilters() {
  Object.assign(proformaStore.filters, QUICK.all, { dateFrom: null, dateTo: null, currency: null })
  search.value = ''
  onFilterChange()
}

// ── Sorting ─────────────────────────────────────────────────────────
function onSortChange(newSorting: SortingState | undefined) {
  sorting.value = newSorting ?? []
  onFilterChange()
}

function applySortToStore() {
  const firstSort = sorting.value[0]
  proformaStore.sort = firstSort ? firstSort.id : null
  proformaStore.order = firstSort ? (firstSort.desc ? 'desc' : 'asc') : null
}

// ── Table ───────────────────────────────────────────────────────────
const columns = computed(() => [
  { id: 'select', header: '', accessorKey: 'id', size: 40, enableSorting: false },
  { accessorKey: 'number', header: $t('proformaInvoices.list.columns.document'), enableSorting: true },
  { id: 'client', header: $t('proformaInvoices.list.columns.client'), enableSorting: false },
  { accessorKey: 'total', header: $t('proformaInvoices.list.columns.total'), enableSorting: true, meta: { class: { th: 'text-right', td: 'text-right' } } },
  { accessorKey: 'validUntil', header: $t('proformaInvoices.list.columns.validity'), enableSorting: true },
  { accessorKey: 'status', header: $t('proformaInvoices.list.columns.status'), enableSorting: true },
  { id: 'actions', header: '', enableSorting: false, meta: { class: { th: 'text-right', td: 'text-right' } } },
])

function onRowClick(_e: Event, row: any) {
  router.push(`/proforma-invoices/${row.original.id}`)
}

// ── Formatting ──────────────────────────────────────────────────────
type BadgeColor = 'primary' | 'secondary' | 'success' | 'info' | 'warning' | 'error' | 'neutral'

function statusColor(status: string): BadgeColor {
  const map: Record<string, BadgeColor> = { draft: 'neutral', sent: 'info', accepted: 'success', rejected: 'error', converted: 'neutral', cancelled: 'neutral', expired: 'warning' }
  return map[status] || 'neutral'
}

/** Local calendar date as YYYY-MM-DD. */
function todayIso() {
  const d = new Date()
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}

/** Whole days from today to a date (negative when it has passed). */
function daysFromToday(iso: string) {
  const [y, m, d] = iso.slice(0, 10).split('-').map(Number)
  const [ty, tm, td] = todayIso().split('-').map(Number)
  return Math.round((Date.UTC(y!, m! - 1, d!) - Date.UTC(ty!, tm! - 1, td!)) / 86_400_000)
}

/** A calendar date, printed the same in every timezone. */
function formatDay(iso: string) {
  return formatDate(`${iso.slice(0, 10)}T12:00:00Z`)
}

/** Romanian puts "de" before counts from 20 up ("20 de zile"); the many form carries it. */
function pluralKey(n: number): 'one' | 'few' | 'many' {
  if (n === 1) return 'one'
  const rest = n % 100
  return n !== 0 && (rest === 0 || rest >= 20) ? 'many' : 'few'
}

function distanceText(days: number) {
  if (days === 0) return $t('proformaInvoices.list.validity.today')
  if (days > 0) return $t(`proformaInvoices.list.validity.inDays.${pluralKey(days)}`, { n: days })
  return $t(`proformaInvoices.list.validity.daysAgo.${pluralKey(-days)}`, { n: -days })
}

function countText(n: number) {
  if (n === 0) return $t('proformaInvoices.list.units.zero')
  return $t(`proformaInvoices.list.units.${pluralKey(n)}`, { n: formatNumber(n, 0) })
}

function amountsText(totals: ProformaCurrencyAmount[]) {
  return totals.map(t => money(t.amount, t.currency)).join(' · ')
}

/** What the validity cell says. Closed proformas have no validity worth showing. */
function validity(p: ProformaListRow): { main: string, sub: string | null, soon: boolean, muted: boolean } {
  if (['converted', 'cancelled', 'rejected'].includes(p.status) || p.convertedInvoiceId) {
    return { main: '-', sub: null, soon: false, muted: true }
  }
  if (!p.validUntil) {
    return { main: $t('proformaInvoices.list.validity.none'), sub: null, soon: false, muted: false }
  }
  const days = daysFromToday(p.validUntil)
  const date = formatDay(p.validUntil)
  return days >= 0
    ? { main: $t('proformaInvoices.list.validity.expiresOn', { date }), sub: distanceText(days), soon: days <= 7, muted: false }
    : { main: $t('proformaInvoices.list.validity.expiredOn', { date }), sub: distanceText(days), soon: false, muted: false }
}

function clientName(p: ProformaListRow) {
  return p.client?.name || p.clientName || '-'
}

function clientTaxId(p: ProformaListRow) {
  return p.client?.cui || null
}

const rangeText = computed(() => {
  if (!total.value) return ''
  const from = (page.value - 1) * limit.value + 1
  return $t('proformaInvoices.list.range', { from, to: from + proformas.value.length - 1, total: total.value })
})

// ── Data ────────────────────────────────────────────────────────────
// Another user, another tab or a background job changed something: show it without a reload
useDocumentRealtime(['proforma.'], () => fetchProformas())

const onSearchInput = useDebounceFn(() => {
  onFilterChange()
}, 300)

async function fetchProformas() {
  proformaStore.filters.search = search.value
  proformaStore.page = page.value
  proformaStore.limit = limit.value
  applySortToStore()
  await proformaStore.fetchProformas()
}

watch(page, () => fetchProformas())

// A new company starts from a clean list: no filter, sort or selection of the previous one.
watch(() => companyStore.currentCompanyId, () => {
  search.value = ''
  sorting.value = []
  proformaStore.clearFilters()
  proformaStore.summary = null
  proformaStore.counts = null
  clearSelection()
  if (page.value !== 1) {
    page.value = 1
    return
  }
  fetchProformas()
})

onMounted(() => {
  fetchProformas()
  checkSlideoverQueryParams()
})
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('proformaInvoices.title')" :ui="{ right: 'gap-1.5' }">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #trailing>
          <span v-if="proformaStore.counts" class="text-sm text-muted tabular-nums">{{ formatNumber(proformaStore.counts.all, 0) }}</span>
        </template>
        <template #right>
          <UTooltip :kbds="['C', 'P']">
            <UButton v-if="can(P.INVOICE_CREATE)" icon="i-lucide-plus" @click="openCreateSlideover">
              {{ $t('proformaInvoices.newProforma') }}
            </UButton>
          </UTooltip>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <!-- What needs follow-up, for the whole company -->
      <div class="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-default bg-(--ui-border) sm:grid-cols-3">
        <button
          type="button"
          class="flex flex-col gap-1 bg-default px-4 py-3 text-left hover:bg-elevated/50 sm:px-5 sm:py-4"
          :aria-pressed="activeQuick === 'awaitingResponse'"
          @click="applyQuick('awaitingResponse')"
        >
          <span class="text-xs text-muted">{{ $t('proformaInvoices.list.blocks.awaitingResponse') }}</span>
          <span class="text-xl font-bold tabular-nums text-highlighted sm:text-2xl">
            <template v-if="proformaStore.summary">{{ countText(proformaStore.summary.awaitingResponse.count) }}</template>
            <template v-else>-</template>
          </span>
          <span v-if="proformaStore.summary?.awaitingResponse.totals.length" class="hidden text-xs text-muted sm:block">
            {{ $t('proformaInvoices.list.blocks.withVat', { amount: amountsText(proformaStore.summary.awaitingResponse.totals) }) }}
          </span>
        </button>
        <button
          type="button"
          class="hidden flex-col gap-1 bg-default px-5 py-4 text-left hover:bg-elevated/50 sm:flex"
          :aria-pressed="activeQuick === 'acceptedNotInvoiced'"
          @click="applyQuick('acceptedNotInvoiced')"
        >
          <span class="text-xs text-muted">{{ $t('proformaInvoices.list.blocks.acceptedNotInvoiced') }}</span>
          <span class="text-2xl font-bold tabular-nums text-highlighted">
            <template v-if="proformaStore.summary">{{ countText(proformaStore.summary.acceptedNotInvoiced.count) }}</template>
            <template v-else>-</template>
          </span>
          <span v-if="proformaStore.summary?.acceptedNotInvoiced.totals.length" class="text-xs text-muted">
            {{ $t('proformaInvoices.list.blocks.toInvoice', { amount: amountsText(proformaStore.summary.acceptedNotInvoiced.totals) }) }}
          </span>
        </button>
        <button
          type="button"
          class="flex flex-col gap-1 bg-default px-4 py-3 text-left hover:bg-elevated/50 sm:px-5 sm:py-4"
          :aria-pressed="activeQuick === 'expiringSoon'"
          @click="applyQuick('expiringSoon')"
        >
          <span class="text-xs text-muted">{{ $t('proformaInvoices.list.blocks.expiringSoon') }}</span>
          <span
            class="text-xl font-bold tabular-nums sm:text-2xl"
            :class="(proformaStore.summary?.expiringSoon.count ?? 0) > 0 ? 'text-error' : 'text-highlighted'"
          >
            <template v-if="proformaStore.summary">{{ countText(proformaStore.summary.expiringSoon.count) }}</template>
            <template v-else>-</template>
          </span>
          <span v-if="proformaStore.summary?.expiringSoon.firstValidUntil" class="hidden text-xs text-muted sm:block">
            {{ $t('proformaInvoices.list.blocks.firstOn', { date: formatDay(proformaStore.summary.expiringSoon.firstValidUntil) }) }}
          </span>
        </button>
      </div>

      <!-- Search and filters -->
      <div class="flex flex-wrap items-end gap-2">
        <UFormField :label="$t('proformaInvoices.list.searchLabel')" class="min-w-0 flex-1 basis-72" :ui="{ label: 'text-xs text-muted font-normal' }">
          <UInput
            v-model="search"
            type="search"
            :placeholder="$t('proformaInvoices.list.searchPlaceholder')"
            icon="i-lucide-search"
            size="xl"
            class="w-full"
            @update:model-value="onSearchInput"
          />
        </UFormField>

        <UPopover>
          <UButton
            icon="i-lucide-filter"
            color="neutral"
            variant="outline"
            size="xl"
            :label="popoverFilterCount ? $t('proformaInvoices.list.filters.title') + ' · ' + popoverFilterCount : $t('proformaInvoices.list.filters.title')"
          />
          <template #content>
            <div class="p-3 min-w-72 space-y-3">
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('proformaInvoices.list.columns.status') }}</p>
                <USelectMenu v-model="statusSel" :items="statusOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('deliveryNotes.filters.converted') }}</p>
                <USelectMenu v-model="convertedSel" :items="convertedOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('proformaInvoices.filters.expired') }}</p>
                <USelectMenu v-model="expiredSel" :items="expiredOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('proformaInvoices.list.filters.period') }}</p>
                <div class="grid grid-cols-2 gap-2">
                  <UFormField :label="$t('receipts.filters.dateFrom')">
                    <UInput v-model="dateFrom" type="date" class="w-full" @update:model-value="onFilterChange" />
                  </UFormField>
                  <UFormField :label="$t('receipts.filters.dateTo')">
                    <UInput v-model="dateTo" type="date" class="w-full" @update:model-value="onFilterChange" />
                  </UFormField>
                </div>
              </div>
              <div v-if="hasAnyFilter" class="pt-1 border-t border-default">
                <UButton block variant="ghost" size="xs" icon="i-lucide-x" :label="$t('suppliers.filters.clear')" @click="clearAllFilters" />
              </div>
            </div>
          </template>
        </UPopover>

        <USelectMenu
          v-if="proformaStore.distinctCurrencies.length > 1"
          v-model="currencySel"
          :items="currencyOptions"
          value-key="value"
          size="xl"
          class="w-40"
          :aria-label="$t('proformaInvoices.list.currency')"
          @update:model-value="onFilterChange"
        />
      </div>

      <!-- Quick filters; on a phone they scroll sideways -->
      <div class="-mx-4 flex gap-2 overflow-x-auto px-4 pb-1 sm:mx-0 sm:flex-wrap sm:overflow-visible sm:px-0 sm:pb-0">
        <UButton
          v-for="chip in quickFilters"
          :key="chip.key"
          color="neutral"
          :variant="chip.active ? 'solid' : 'outline'"
          size="md"
          class="shrink-0 rounded-full"
          :aria-pressed="chip.active"
          @click="applyQuick(chip.key)"
        >
          {{ chip.label }}
          <span
            v-if="chip.count !== undefined"
            class="tabular-nums"
            :class="chip.urgent && !chip.active ? 'font-semibold text-error' : 'opacity-70'"
          >{{ formatNumber(chip.count, 0) }}</span>
        </UButton>
      </div>

      <SharedTableBulkBar :count="selectionCount" :loading="bulkLoading" @clear="clearSelection">
        <template #actions>
          <UButton v-if="can(P.INVOICE_DELETE) && eligibleForDelete.length > 0" :label="`${$t('bulk.delete')} (${eligibleForDelete.length})`" icon="i-lucide-trash-2" color="error" variant="soft" size="sm" @click="deleteConfirmOpen = true" />
        </template>
      </SharedTableBulkBar>

      <!-- Table, from the small breakpoint up -->
      <UTable
        v-if="proformas.length || loading"
        :data="proformas"
        :columns="columns"
        :loading="loading"
        :sorting="sorting"
        class="hidden shrink-0 cursor-pointer sm:block"
        :ui="{
          base: 'w-full min-w-[920px]',
          thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
          tbody: '[&>tr]:last:[&>td]:border-b-0',
          th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
          td: 'border-b border-default',
        }"
        @select="onRowClick"
        @update:sorting="onSortChange"
      >
        <template #select-header>
          <input v-model="allSelected" type="checkbox" class="accent-primary" :aria-label="$t('proformaInvoices.list.selectAll')">
        </template>
        <template #select-cell="{ row }">
          <input :checked="isSelected(row.original.id)" type="checkbox" class="accent-primary" :aria-label="$t('proformaInvoices.list.selectRow', { number: row.original.number })" @click.stop @change="toggle(row.original.id)">
        </template>
        <template #number-cell="{ row }">
          <NuxtLink :to="`/proforma-invoices/${row.original.id}`" class="block" @click.stop>
            <span class="block font-semibold" :class="row.original.status === 'draft' ? 'text-muted' : 'text-highlighted'">{{ row.original.number }}</span>
            <span class="block text-xs text-muted">{{ row.original.issueDate ? formatDay(row.original.issueDate) : '-' }}</span>
          </NuxtLink>
        </template>
        <template #client-cell="{ row }">
          <span class="block max-w-72 truncate font-semibold text-highlighted">{{ clientName(row.original) }}</span>
          <span v-if="clientTaxId(row.original)" class="block text-xs text-muted">{{ clientTaxId(row.original) }}</span>
        </template>
        <template #total-cell="{ row }">
          <span class="font-semibold tabular-nums text-highlighted">{{ money(row.original.total, row.original.currency) }}</span>
        </template>
        <template #validUntil-cell="{ row }">
          <span class="block" :class="validity(row.original).muted ? 'text-muted' : 'text-highlighted'">{{ validity(row.original).main }}</span>
          <span
            v-if="validity(row.original).sub"
            class="block text-xs"
            :class="validity(row.original).soon ? 'font-medium text-error' : 'text-muted'"
          >{{ validity(row.original).sub }}</span>
        </template>
        <template #status-cell="{ row }">
          <UBadge :color="statusColor(row.original.status)" variant="subtle" size="sm">
            {{ $t(`proformaInvoices.list.status.${row.original.status}`) }}
          </UBadge>
        </template>
        <template #actions-cell="{ row }">
          <div class="flex items-center justify-end gap-1">
            <UButton
              v-if="canInvoice(row.original)"
              :label="$t('proformaInvoices.list.invoiceAction')"
              variant="link"
              size="sm"
              @click.stop="askConvert(row.original)"
            />
            <UButton
              v-else-if="row.original.convertedInvoiceId"
              :to="`/invoices/${row.original.convertedInvoiceId}`"
              :label="$t('proformaInvoices.list.invoiceLink', { number: row.original.convertedInvoiceNumber || '' })"
              variant="link"
              size="sm"
              @click.stop
            />
            <UDropdownMenu v-if="getRowActions(row.original)[0]!.length" :items="getRowActions(row.original)">
              <UButton icon="i-lucide-ellipsis" variant="ghost" color="neutral" size="sm" :aria-label="$t('proformaInvoices.list.moreActions')" @click.stop />
            </UDropdownMenu>
          </div>
        </template>
      </UTable>

      <!-- Phone: one row per proforma -->
      <ul v-if="proformas.length" class="divide-y divide-default rounded-lg border border-default bg-default sm:hidden">
        <li v-for="p in proformas" :key="p.id">
          <NuxtLink :to="`/proforma-invoices/${p.id}`" class="flex items-start gap-3 px-4 py-3">
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-semibold text-highlighted">{{ p.number }} &middot; {{ clientName(p) }}</span>
              <span class="block truncate text-xs text-muted">
                <template v-if="validity(p).muted || !p.validUntil">{{ validity(p).muted ? (p.issueDate ? formatDay(p.issueDate) : '-') : validity(p).main }}</template>
                <template v-else>{{ validity(p).main }} &middot; {{ validity(p).sub }}</template>
              </span>
              <UBadge :color="statusColor(p.status)" variant="subtle" size="sm" class="mt-1">
                {{ $t(`proformaInvoices.list.status.${p.status}`) }}
              </UBadge>
            </span>
            <span class="shrink-0 text-right">
              <span class="block text-sm font-semibold tabular-nums text-highlighted">{{ money(p.total, p.currency) }}</span>
              <span v-if="!validity(p).muted && validity(p).soon" class="block text-xs font-medium text-error">{{ $t('proformaInvoices.list.soonHint') }}</span>
            </span>
          </NuxtLink>
        </li>
      </ul>

      <!-- A failed request is not an empty list -->
      <UEmpty
        v-if="!loading && !proformas.length && proformaStore.error"
        icon="i-lucide-cloud-off"
        :title="proformaStore.error"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('proformaInvoices.list.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="fetchProformas" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !proformas.length && hasAnyFilter"
        icon="i-lucide-filter-x"
        :title="$t('proformaInvoices.list.emptyFiltered')"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('suppliers.filters.clear')" icon="i-lucide-x" variant="outline" color="neutral" @click="clearAllFilters" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !proformas.length"
        icon="i-lucide-file-check"
        :title="$t('proformaInvoices.noProformas')"
        :description="$t('proformaInvoices.noProformasDesc')"
        class="py-12"
      >
        <template #actions>
          <UButton v-if="can(P.INVOICE_CREATE)" :label="$t('proformaInvoices.newProforma')" icon="i-lucide-plus" @click="openCreateSlideover" />
        </template>
      </UEmpty>

      <!-- Pagination -->
      <div v-if="total > 0" class="flex flex-wrap items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
        <span class="text-sm text-muted tabular-nums">{{ rangeText }}</span>
        <UPagination v-if="total > limit" v-model:page="page" :total="total" :items-per-page="limit" />
      </div>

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

      <!-- Convert confirm, the same request as the proforma page -->
      <SharedConfirmModal
        v-model:open="convertOpen"
        :title="$t('proformaInvoices.list.convertTitle', { number: convertTarget?.number ?? '' })"
        :description="$t('proformaInvoices.convertConfirmDescription')"
        icon="i-lucide-file-output"
        :confirm-label="$t('proformaInvoices.list.invoiceAction')"
        :loading="converting"
        @confirm="onConvert"
      >
        <p v-if="convertTarget" class="mt-3 text-sm">
          {{ clientName(convertTarget) }} &middot; <span class="font-semibold tabular-nums">{{ money(convertTarget.total, convertTarget.currency) }}</span>
        </p>
      </SharedConfirmModal>

      <!-- Create / Edit Proforma Slideover -->
      <USlideover
        v-model:open="formSlideoverOpen"
        :ui="{ content: 'sm:max-w-2xl' }"
      >
        <template #header>
          <span class="text-lg font-semibold">{{ formSlideoverTitle }}</span>
        </template>
        <template #body>
          <ProformaInvoicesProformaInvoiceForm
            v-if="formSlideoverOpen"
            :proforma="formEditProforma"
            :copy-of="formCopyOf"
            @saved="onFormSaved"
            @cancel="formSlideoverOpen = false"
          />
        </template>
      </USlideover>
    </template>
  </UDashboardPanel>
</template>
