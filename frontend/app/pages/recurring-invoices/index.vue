<script setup lang="ts">
import type { RecurringInvoice } from '~/types'
import type { RecurringBulkError, RecurringCurrencyAmount, RecurringListRow } from '~/stores/recurringInvoices'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('recurringInvoices.title') })
const { can } = usePermissions()
const router = useRouter()
const route = useRoute()
const toast = useToast()
const store = useRecurringInvoiceStore()
const companyStore = useCompanyStore()
const { money, number: formatNumber, date: formatDate } = useInsightsFormat()

const page = ref(1)
const limit = ref(PAGINATION.DEFAULT_LIMIT)
const search = ref('')

// ── Create slideover ────────────────────────────────────────────────
const formSlideoverOpen = ref(false)

function openCreateSlideover() {
  formSlideoverOpen.value = true
}

function onFormSaved(ri: RecurringInvoice) {
  formSlideoverOpen.value = false
  toast.add({
    title: $t('recurringInvoices.createSuccess'),
    color: 'success',
    icon: 'i-lucide-check',
  })
  fetchData()
  router.push(`/recurring-invoices/${ri.id}`)
}

const loading = computed(() => store.loading)
const recurringInvoices = computed(() => store.items)
const total = computed(() => store.total)

// ── Error messages from bulk and row actions ────────────────────────
function templateName(id: string) {
  const ri = store.items.find(i => i.id === id)
  return ri?.reference || ri?.clientName || id.slice(0, 8)
}

/** The reasons behind a partial failure, so they are not dropped: at most three, then a count. */
function describeErrors(errors: RecurringBulkError[]) {
  const shown = errors.slice(0, 3).map(e => `${templateName(e.id)}: ${e.error}`)
  if (errors.length > 3) shown.push($t('recurringInvoices.list.moreErrors', { n: errors.length - 3 }))
  return shown.join('; ')
}

// ── Selection and bulk actions ──────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(
  computed(() => store.items),
)
const bulkLoading = ref(false)
const deleteConfirmOpen = ref(false)
const issueNowConfirmOpen = ref(false)

const eligibleForIssueNow = computed(() =>
  store.items.filter(i => selectedIds.value.includes(i.id) && i.isActive),
)

async function handleBulkDelete() {
  deleteConfirmOpen.value = false
  bulkLoading.value = true
  const result = await store.bulkDelete(selectedIds.value)
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.deletePartial', { deleted: result.deleted, errors: result.errors.length }), description: describeErrors(result.errors), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.deleteSuccess', { count: result.deleted }), color: 'success' })
    }
    clearSelection()
    await fetchData()
  }
  else {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
  }
}

async function handleBulkToggle(isActive: boolean) {
  bulkLoading.value = true
  const result = await store.bulkToggleActive(selectedIds.value, isActive)
  bulkLoading.value = false
  if (!result) {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
    return
  }
  const done = isActive ? $t('bulk.activateSuccess', { count: result.updated }) : $t('bulk.deactivateSuccess', { count: result.updated })
  if (result.errors.length > 0) {
    toast.add({ title: $t('recurringInvoices.list.bulkPartial', { done, errors: result.errors.length }), description: describeErrors(result.errors), color: 'warning' })
  }
  else {
    toast.add({ title: done, color: 'success' })
  }
  clearSelection()
  fetchData()
}

async function handleBulkIssueNow() {
  issueNowConfirmOpen.value = false
  bulkLoading.value = true
  const ids = eligibleForIssueNow.value.map(i => i.id)
  const result = await store.bulkIssueNow(ids)
  bulkLoading.value = false
  if (!result) {
    toast.add({ title: $t('recurringInvoices.issueNowError'), description: store.error ?? undefined, color: 'error' })
    return
  }
  if (result.errors.length > 0) {
    toast.add({ title: $t('bulk.issueNowPartial', { issued: result.issued, errors: result.errors.length }), description: describeErrors(result.errors), color: 'warning' })
  }
  else {
    toast.add({ title: $t('bulk.issueNowSuccess', { count: result.issued }), color: 'success' })
  }
  clearSelection()
  fetchData()
}

// ── Row actions: pause, resume, issue now, each confirmed first ─────
type RowAction = 'pause' | 'resume' | 'issue'
const pending = ref<{ action: RowAction, row: RecurringListRow } | null>(null)
const pendingOpen = ref(false)
const rowBusy = ref(false)

function ask(action: RowAction, row: RecurringListRow) {
  pending.value = { action, row }
  pendingOpen.value = true
}

function getRowActions(row: RecurringListRow) {
  const items: any[] = [{
    label: $t('recurringInvoices.list.actions.open'),
    icon: 'i-lucide-arrow-up-right',
    onSelect: () => router.push(`/recurring-invoices/${row.id}`),
  }]
  if (can(P.RECURRING_INVOICE_MANAGE)) {
    items.push({
      label: $t('recurringInvoices.issueNow'),
      icon: 'i-lucide-file-plus',
      onSelect: () => ask('issue', row),
    })
    items.push(row.isActive
      ? { label: $t('recurringInvoices.list.actions.pause'), icon: 'i-lucide-pause', onSelect: () => ask('pause', row) }
      : { label: $t('recurringInvoices.list.actions.resume'), icon: 'i-lucide-play', onSelect: () => ask('resume', row) })
  }
  return [items]
}

const pendingText = computed(() => {
  const p = pending.value
  if (!p) return { title: '', description: '', confirm: '', icon: 'i-lucide-alert-triangle', color: 'primary' as const }
  const name = p.row.reference || p.row.clientName || ''
  if (p.action === 'issue') {
    return { title: $t('recurringInvoices.list.confirm.issueTitle', { name }), description: $t('recurringInvoices.list.confirm.issueDescription'), confirm: $t('recurringInvoices.issueNow'), icon: 'i-lucide-file-plus', color: 'primary' as const }
  }
  if (p.action === 'pause') {
    return { title: $t('recurringInvoices.list.confirm.pauseTitle', { name }), description: $t('recurringInvoices.list.confirm.pauseDescription'), confirm: $t('recurringInvoices.list.actions.pause'), icon: 'i-lucide-pause', color: 'warning' as const }
  }
  return { title: $t('recurringInvoices.list.confirm.resumeTitle', { name }), description: $t('recurringInvoices.list.confirm.resumeDescription'), confirm: $t('recurringInvoices.list.actions.resume'), icon: 'i-lucide-play', color: 'success' as const }
})

async function confirmPending() {
  const p = pending.value
  if (!p) return
  rowBusy.value = true
  if (p.action === 'issue') {
    const result = await store.issueNow(p.row.id)
    rowBusy.value = false
    pendingOpen.value = false
    if (result) {
      const path = result.documentType === 'proforma' ? `/proforma-invoices/${result.invoiceId}` : `/invoices/${result.invoiceId}`
      toast.add({
        title: $t('recurringInvoices.issueNowSuccess', { number: result.invoiceNumber }),
        color: 'success',
        icon: 'i-lucide-check',
        actions: result.invoiceId ? [{ label: $t('recurringInvoices.list.actions.openDocument'), onClick: () => { router.push(path) } }] : undefined,
      })
    }
    else {
      // The reason is also kept on the template and shown in its row after the refresh.
      toast.add({ title: $t('recurringInvoices.issueNowError'), description: store.error ?? undefined, color: 'error', icon: 'i-lucide-x' })
    }
  }
  else {
    const result = await store.toggleRecurringInvoice(p.row.id)
    rowBusy.value = false
    pendingOpen.value = false
    if (result) {
      toast.add({ title: result.isActive ? $t('recurringInvoices.activated') : $t('recurringInvoices.deactivated'), color: 'success' })
    }
    else {
      toast.add({ title: $t('recurringInvoices.toggleError'), description: store.error ?? undefined, color: 'error' })
    }
  }
  fetchData()
}

// ── Quick filters ───────────────────────────────────────────────────
type QuickKey = 'all' | 'active' | 'paused' | 'dueSoon' | 'overdue' | 'failed'

interface StateFilters {
  isActive: boolean | null
  due: '' | 'soon' | 'past'
  failed: boolean
}

const QUICK: Record<QuickKey, StateFilters> = {
  all: { isActive: null, due: '', failed: false },
  active: { isActive: true, due: '', failed: false },
  paused: { isActive: false, due: '', failed: false },
  dueSoon: { isActive: null, due: 'soon', failed: false },
  overdue: { isActive: null, due: 'past', failed: false },
  failed: { isActive: null, due: '', failed: true },
}

const activeQuick = computed<QuickKey | null>(() => {
  const f = store.filters
  for (const [key, combo] of Object.entries(QUICK) as [QuickKey, StateFilters][]) {
    if (f.isActive === combo.isActive && f.due === combo.due && f.failed === combo.failed) return key
  }
  return null
})

const quickFilters = computed(() => {
  const c = store.counts
  const keys: QuickKey[] = ['all', 'active', 'paused', 'dueSoon', 'overdue', 'failed']
  return keys.map(key => ({
    key,
    label: $t(`recurringInvoices.list.quick.${key}`),
    count: c?.[key],
    active: activeQuick.value === key,
    urgent: (key === 'failed' || key === 'overdue') && (c?.[key] ?? 0) > 0,
  }))
})

function applyQuick(key: QuickKey) {
  // A second click on the active chip goes back to all templates.
  Object.assign(store.filters, QUICK[activeQuick.value === key ? 'all' : key])
  onFilterChange()
}

const frequencyOptions = computed(() => [
  { label: $t('recurringInvoices.list.frequencyAll'), value: 'all' },
  ...(['once', 'weekly', 'monthly', 'bimonthly', 'quarterly', 'semi_annually', 'yearly'] as const).map(f => ({ label: $t(`recurringInvoices.frequencies.${f}`), value: f })),
])

const frequencySel = computed({
  get: () => store.filters.frequency || 'all',
  set: (v: string) => { store.filters.frequency = v === 'all' ? null : v },
})

const hasAnyFilter = computed(() => activeQuick.value !== 'all' || !!store.filters.frequency || !!search.value)

/** Any filter change starts again from the first page. */
function onFilterChange() {
  clearSelection()
  if (page.value !== 1) {
    page.value = 1 // the page watcher fetches
    return
  }
  fetchData()
}

function clearAllFilters() {
  Object.assign(store.filters, QUICK.all, { frequency: null })
  search.value = ''
  onFilterChange()
}

// ── Table ───────────────────────────────────────────────────────────
const columns = computed(() => [
  { id: 'select', header: '', accessorKey: 'id', size: 40 },
  { id: 'template', header: $t('recurringInvoices.list.columns.template') },
  { id: 'frequency', header: $t('recurringInvoices.list.columns.frequency') },
  { id: 'next', header: $t('recurringInvoices.list.columns.next') },
  { id: 'estimate', header: $t('recurringInvoices.list.columns.estimate'), meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'last', header: $t('recurringInvoices.list.columns.last') },
  { id: 'state', header: $t('recurringInvoices.list.columns.state') },
  { id: 'actions', header: '', meta: { class: { th: 'text-right', td: 'text-right' } } },
])

function onRowClick(_e: Event, row: any) {
  router.push(`/recurring-invoices/${row.original.id}`)
}

// ── Formatting ──────────────────────────────────────────────────────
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
  if (days === 0) return $t('recurringInvoices.list.next.today')
  if (days > 0) return $t(`recurringInvoices.list.next.inDays.${pluralKey(days)}`, { n: days })
  return $t(`recurringInvoices.list.next.daysAgo.${pluralKey(-days)}`, { n: -days })
}

function invoicesText(n: number) {
  if (n === 0) return $t('recurringInvoices.list.units.invoices.zero')
  return $t(`recurringInvoices.list.units.invoices.${pluralKey(n)}`, { n: formatNumber(n, 0) })
}

function templatesText(n: number) {
  if (n === 0) return $t('recurringInvoices.list.units.templates.zero')
  return $t(`recurringInvoices.list.units.templates.${pluralKey(n)}`, { n: formatNumber(n, 0) })
}

function amountsText(totals: RecurringCurrencyAmount[]) {
  return totals.map(t => `≈ ${money(t.amount, t.currency)}`).join(' · ')
}

function frequencyText(ri: RecurringListRow) {
  const f = ri.frequency
  if (f === 'weekly') return $t('recurringInvoices.list.frequency.weekly', { day: $t(`recurringInvoices.list.weekdays.${ri.frequencyDay}`) })
  if (['monthly', 'bimonthly'].includes(f)) return $t(`recurringInvoices.list.frequency.${f}`, { day: ri.frequencyDay })
  return $t(`recurringInvoices.list.frequency.${f}`)
}

function templateTitle(ri: RecurringListRow) {
  return ri.reference || $t('recurringInvoices.list.untitled')
}

function templateSub(ri: RecurringListRow) {
  const parts = [ri.client?.name || ri.clientName || $t('recurringInvoices.list.noClient')]
  if (ri.documentType && ri.documentType !== 'invoice') parts.push($t(`documentType.${ri.documentType}`))
  return parts.join(' · ')
}

/** Next issue: a paused template shows that it does not issue, not a date it will skip. */
function nextIssue(ri: RecurringListRow): { main: string, sub: string, late: boolean, muted: boolean } {
  if (!ri.isActive || !ri.nextIssuanceDate) {
    return { main: '-', sub: $t('recurringInvoices.list.next.notIssuing'), late: false, muted: true }
  }
  const days = daysFromToday(ri.nextIssuanceDate)
  return { main: formatDay(ri.nextIssuanceDate), sub: distanceText(days), late: days < 0, muted: false }
}

function lastDocumentPath(ri: RecurringListRow) {
  if (!ri.lastInvoiceId) return null
  return ri.lastDocumentType === 'proforma' ? `/proforma-invoices/${ri.lastInvoiceId}` : `/invoices/${ri.lastInvoiceId}`
}

type BadgeColor = 'success' | 'neutral' | 'error'

function stateOf(ri: RecurringListRow): { key: 'failed' | 'active' | 'paused', color: BadgeColor } {
  if (ri.lastFailedAt) return { key: 'failed', color: 'error' }
  return ri.isActive ? { key: 'active', color: 'success' } : { key: 'paused', color: 'neutral' }
}

const rangeText = computed(() => {
  if (!total.value) return ''
  const from = (page.value - 1) * limit.value + 1
  return $t('recurringInvoices.list.range', { from, to: from + recurringInvoices.value.length - 1, total: total.value })
})

const dueSoonLine = computed(() => {
  const d = store.summary?.dueSoon
  if (!d || d.count === 0 || !d.next) return null
  if (d.count === 1) {
    return [d.next.reference || $t('recurringInvoices.list.untitled'), d.next.clientName, formatDay(d.next.nextIssuanceDate)].filter(Boolean).join(' · ')
  }
  return $t('recurringInvoices.list.blocks.dueSoonMany', { amount: amountsText(d.totals), date: formatDay(d.next.nextIssuanceDate) })
})

const failedLine = computed(() => {
  const latest = store.summary?.failed.latest
  if (!latest) return null
  return [latest.reference || $t('recurringInvoices.list.untitled'), latest.clientName].filter(Boolean).join(' · ')
})

// ── Data ────────────────────────────────────────────────────────────
// Another user, another tab or a background job changed something: show it without a reload
useDocumentRealtime(['recurring_invoice.'], () => fetchData())

const onSearchInput = useDebounceFn(() => {
  onFilterChange()
}, 300)

async function fetchData() {
  store.filters.search = search.value
  store.page = page.value
  store.limit = limit.value
  await store.fetchRecurringInvoices()
}

watch(page, () => fetchData())

// A new company starts from a clean list: no filter or selection of the previous one.
watch(() => companyStore.currentCompanyId, () => {
  search.value = ''
  Object.assign(store.filters, QUICK.all, { frequency: null, search: '' })
  store.summary = null
  store.counts = null
  clearSelection()
  if (page.value !== 1) {
    page.value = 1
    return
  }
  fetchData()
})

onMounted(() => {
  fetchData()
  if (route.query.create) {
    openCreateSlideover()
  }
})
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('recurringInvoices.title')" :ui="{ right: 'gap-1.5' }">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #trailing>
          <span v-if="store.counts" class="text-sm text-muted tabular-nums">{{ formatNumber(store.counts.all, 0) }}</span>
        </template>
        <template #right>
          <UTooltip :kbds="['C', 'R']">
            <UButton v-if="can(P.RECURRING_INVOICE_MANAGE)" icon="i-lucide-plus" @click="openCreateSlideover">
              {{ $t('recurringInvoices.newRecurringInvoice') }}
            </UButton>
          </UTooltip>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <!-- What will issue next and what needs a look, for the whole company -->
      <div class="grid grid-cols-2 gap-px overflow-hidden rounded-lg border border-default bg-(--ui-border) sm:grid-cols-3">
        <button
          type="button"
          class="flex flex-col gap-1 bg-default px-4 py-3 text-left hover:bg-elevated/50 sm:px-5 sm:py-4"
          :aria-pressed="activeQuick === 'active'"
          @click="applyQuick('active')"
        >
          <span class="text-xs text-muted">{{ $t('recurringInvoices.list.blocks.active') }}</span>
          <span class="text-xl font-bold tabular-nums text-highlighted sm:text-2xl">{{ store.summary ? formatNumber(store.summary.active.count, 0) : '-' }}</span>
          <span v-if="store.summary?.active.monthlyTotals.length" class="hidden text-xs text-muted sm:block">
            {{ $t('recurringInvoices.list.blocks.monthly', { amount: amountsText(store.summary.active.monthlyTotals) }) }}
          </span>
        </button>
        <button
          type="button"
          class="hidden flex-col gap-1 bg-default px-5 py-4 text-left hover:bg-elevated/50 sm:flex"
          :aria-pressed="activeQuick === 'dueSoon'"
          @click="applyQuick('dueSoon')"
        >
          <span class="text-xs text-muted">{{ $t('recurringInvoices.list.blocks.dueSoon') }}</span>
          <span class="text-2xl font-bold tabular-nums text-highlighted">{{ store.summary ? invoicesText(store.summary.dueSoon.count) : '-' }}</span>
          <span v-if="dueSoonLine" class="truncate text-xs text-muted">{{ dueSoonLine }}</span>
        </button>
        <button
          type="button"
          class="flex flex-col gap-1 bg-default px-4 py-3 text-left hover:bg-elevated/50 sm:px-5 sm:py-4"
          :aria-pressed="activeQuick === 'failed'"
          @click="applyQuick('failed')"
        >
          <span class="text-xs text-muted">{{ $t('recurringInvoices.list.blocks.failed') }}</span>
          <span
            class="text-xl font-bold tabular-nums sm:text-2xl"
            :class="(store.summary?.failed.count ?? 0) > 0 ? 'text-error' : 'text-highlighted'"
          >{{ store.summary ? templatesText(store.summary.failed.count) : '-' }}</span>
          <span v-if="failedLine" class="hidden truncate text-xs text-muted sm:block">{{ failedLine }}</span>
        </button>
      </div>

      <!-- Search and frequency -->
      <div class="flex flex-wrap items-end gap-2">
        <UFormField :label="$t('recurringInvoices.list.searchLabel')" class="min-w-0 flex-1 basis-72" :ui="{ label: 'text-xs text-muted font-normal' }">
          <UInput
            v-model="search"
            type="search"
            :placeholder="$t('recurringInvoices.list.searchPlaceholder')"
            icon="i-lucide-search"
            size="xl"
            class="w-full"
            @update:model-value="onSearchInput"
          />
        </UFormField>
        <USelectMenu
          v-model="frequencySel"
          :items="frequencyOptions"
          value-key="value"
          size="xl"
          class="w-48"
          :aria-label="$t('recurringInvoices.frequency')"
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
          <UButton v-if="can(P.RECURRING_INVOICE_MANAGE)" :label="$t('bulk.issueNow')" icon="i-lucide-file-output" variant="soft" size="sm" :loading="bulkLoading" :disabled="eligibleForIssueNow.length === 0" @click="issueNowConfirmOpen = true" />
          <UButton v-if="can(P.RECURRING_INVOICE_MANAGE)" :label="$t('bulk.activate')" icon="i-lucide-play" variant="soft" size="sm" :loading="bulkLoading" @click="handleBulkToggle(true)" />
          <UButton v-if="can(P.RECURRING_INVOICE_MANAGE)" :label="$t('bulk.deactivate')" icon="i-lucide-pause" color="warning" variant="soft" size="sm" :loading="bulkLoading" @click="handleBulkToggle(false)" />
          <UButton v-if="can(P.RECURRING_INVOICE_MANAGE)" :label="$t('bulk.delete')" icon="i-lucide-trash-2" color="error" variant="soft" size="sm" @click="deleteConfirmOpen = true" />
        </template>
      </SharedTableBulkBar>

      <!-- Table, from the small breakpoint up -->
      <UTable
        v-if="recurringInvoices.length || loading"
        :data="recurringInvoices"
        :columns="columns"
        :loading="loading"
        class="hidden shrink-0 cursor-pointer sm:block"
        :ui="{
          base: 'w-full min-w-[920px]',
          thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
          tbody: '[&>tr]:last:[&>td]:border-b-0',
          th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
          td: 'border-b border-default',
        }"
        @select="onRowClick"
      >
        <template #select-header>
          <input v-model="allSelected" type="checkbox" class="accent-primary" :aria-label="$t('recurringInvoices.list.selectAll')">
        </template>
        <template #select-cell="{ row }">
          <input :checked="isSelected(row.original.id)" type="checkbox" class="accent-primary" :aria-label="$t('recurringInvoices.list.selectRow', { name: templateTitle(row.original) })" @click.stop @change="toggle(row.original.id)">
        </template>
        <template #template-cell="{ row }">
          <NuxtLink :to="`/recurring-invoices/${row.original.id}`" class="block min-w-0" @click.stop>
            <span class="block max-w-72 truncate font-semibold text-highlighted">{{ templateTitle(row.original) }}</span>
            <span class="block max-w-72 truncate text-xs text-muted">{{ templateSub(row.original) }}</span>
          </NuxtLink>
        </template>
        <template #frequency-cell="{ row }">
          <span>{{ frequencyText(row.original) }}</span>
        </template>
        <template #next-cell="{ row }">
          <span class="block tabular-nums" :class="nextIssue(row.original).muted ? 'text-muted' : 'text-highlighted'">{{ nextIssue(row.original).main }}</span>
          <span class="block text-xs" :class="nextIssue(row.original).late ? 'font-medium text-error' : 'text-muted'">{{ nextIssue(row.original).sub }}</span>
        </template>
        <template #estimate-cell="{ row }">
          <span class="block font-semibold tabular-nums text-highlighted">≈ {{ money(row.original.estimatedTotal ?? row.original.total, row.original.currency) }}</span>
          <span class="block text-xs text-muted">{{ $t('recurringInvoices.list.estimateNote') }}</span>
        </template>
        <template #last-cell="{ row }">
          <template v-if="row.original.lastFailedAt">
            <span class="block font-semibold text-error">{{ $t('recurringInvoices.list.last.failedOn', { date: formatDate(row.original.lastFailedAt) }) }}</span>
            <span class="block max-w-64 truncate text-xs font-medium text-error" :title="row.original.lastFailureReason ?? undefined">{{ row.original.lastFailureReason || $t('recurringInvoices.list.last.noReason') }}</span>
          </template>
          <template v-else-if="row.original.lastInvoiceNumber">
            <NuxtLink v-if="lastDocumentPath(row.original)" :to="lastDocumentPath(row.original)!" class="block font-medium text-primary hover:underline" @click.stop>{{ row.original.lastInvoiceNumber }}</NuxtLink>
            <span v-else class="block font-medium">{{ row.original.lastInvoiceNumber }}</span>
            <span v-if="row.original.lastIssuedAt" class="block text-xs text-muted">{{ formatDate(row.original.lastIssuedAt) }}</span>
          </template>
          <span v-else class="text-muted">{{ $t('recurringInvoices.list.last.never') }}</span>
        </template>
        <template #state-cell="{ row }">
          <UBadge :color="stateOf(row.original).color" variant="subtle" size="sm">
            {{ $t(`recurringInvoices.list.state.${stateOf(row.original).key}`) }}
          </UBadge>
        </template>
        <template #actions-cell="{ row }">
          <UDropdownMenu :items="getRowActions(row.original)">
            <UButton icon="i-lucide-ellipsis" variant="ghost" color="neutral" size="sm" :aria-label="$t('recurringInvoices.list.moreActions')" @click.stop />
          </UDropdownMenu>
        </template>
      </UTable>

      <!-- Phone: one row per template -->
      <ul v-if="recurringInvoices.length" class="divide-y divide-default rounded-lg border border-default bg-default sm:hidden">
        <li v-for="ri in recurringInvoices" :key="ri.id">
          <NuxtLink :to="`/recurring-invoices/${ri.id}`" class="flex items-start gap-3 px-4 py-3">
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-semibold text-highlighted">{{ templateTitle(ri) }}</span>
              <span class="block truncate text-xs text-muted">{{ ri.client?.name || ri.clientName || $t('recurringInvoices.list.noClient') }} &middot; {{ frequencyText(ri) }}</span>
              <span v-if="ri.lastFailedAt" class="block truncate text-xs font-medium text-error">{{ ri.lastFailureReason || $t('recurringInvoices.list.last.noReason') }}</span>
              <UBadge :color="stateOf(ri).color" variant="subtle" size="sm" class="mt-1">
                {{ $t(`recurringInvoices.list.state.${stateOf(ri).key}`) }}
              </UBadge>
            </span>
            <span class="shrink-0 text-right">
              <span class="block text-sm font-semibold tabular-nums text-highlighted">≈ {{ money(ri.estimatedTotal ?? ri.total, ri.currency) }}</span>
              <span class="block text-xs" :class="nextIssue(ri).late ? 'font-medium text-error' : 'text-muted'">{{ nextIssue(ri).muted ? nextIssue(ri).sub : nextIssue(ri).main }}</span>
            </span>
          </NuxtLink>
        </li>
      </ul>

      <!-- A failed request is not an empty list -->
      <UEmpty
        v-if="!loading && !recurringInvoices.length && store.error"
        icon="i-lucide-cloud-off"
        :title="store.error"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('recurringInvoices.list.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="fetchData" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !recurringInvoices.length && hasAnyFilter"
        icon="i-lucide-filter-x"
        :title="$t('recurringInvoices.list.emptyFiltered')"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('suppliers.filters.clear')" icon="i-lucide-x" variant="outline" color="neutral" @click="clearAllFilters" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !recurringInvoices.length"
        icon="i-lucide-repeat"
        :title="$t('recurringInvoices.noRecurringInvoices')"
        :description="$t('recurringInvoices.noRecurringInvoicesDesc')"
        class="py-12"
      >
        <template #actions>
          <UButton v-if="can(P.RECURRING_INVOICE_MANAGE)" :label="$t('recurringInvoices.newRecurringInvoice')" icon="i-lucide-plus" @click="openCreateSlideover" />
        </template>
      </UEmpty>

      <!-- Pagination -->
      <div v-if="total > 0" class="flex flex-wrap items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
        <span class="text-sm text-muted tabular-nums">{{ rangeText }}</span>
        <UPagination v-if="total > limit" v-model:page="page" :total="total" :items-per-page="limit" />
      </div>

      <!-- Row action confirm: pause, resume or issue now -->
      <SharedConfirmModal
        v-model:open="pendingOpen"
        :title="pendingText.title"
        :description="pendingText.description"
        :icon="pendingText.icon"
        :color="pendingText.color"
        :confirm-label="pendingText.confirm"
        :loading="rowBusy"
        @confirm="confirmPending"
      />

      <!-- Bulk Delete Confirm -->
      <UModal v-model:open="deleteConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.deleteConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.deleteConfirmDescription', { count: selectionCount }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="deleteConfirmOpen = false" />
            <UButton :label="$t('common.delete')" color="error" :loading="bulkLoading" @click="handleBulkDelete" />
          </div>
        </template>
      </UModal>

      <!-- Bulk Issue Now Confirm -->
      <UModal v-model:open="issueNowConfirmOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('bulk.issueNowConfirmTitle') }}</h3>
        </template>
        <template #body>
          <p class="text-sm">{{ $t('bulk.issueNowConfirmDescription', { count: eligibleForIssueNow.length }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton :label="$t('common.cancel')" variant="ghost" @click="issueNowConfirmOpen = false" />
            <UButton :label="$t('bulk.issueNow')" color="primary" :loading="bulkLoading" @click="handleBulkIssueNow" />
          </div>
        </template>
      </UModal>

      <!-- Create Recurring Invoice Slideover -->
      <USlideover
        v-model:open="formSlideoverOpen"
        :ui="{ content: 'sm:max-w-2xl' }"
      >
        <template #header>
          <span class="text-lg font-semibold">{{ $t('recurringInvoices.newRecurringInvoice') }}</span>
        </template>
        <template #body>
          <RecurringInvoicesRecurringInvoiceForm
            v-if="formSlideoverOpen"
            @saved="onFormSaved"
            @cancel="formSlideoverOpen = false"
          />
        </template>
      </USlideover>
    </template>
  </UDashboardPanel>
</template>
