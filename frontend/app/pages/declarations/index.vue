<script setup lang="ts">
import { declarationStateOf } from '~/stores/declarations'
import type { DeclarationPeriod, DeclarationPeriodGroup, DeclarationRow, DeclarationState, DueNextItem, ObligationState, RejectedDeclaration } from '~/stores/declarations'
import type { DeclarationType } from '~/types/enums'

definePageMeta({ middleware: 'auth' })

const { t: $t, te } = useI18n()
const { can } = usePermissions()
const store = useDeclarationStore()
const toast = useToast()
const router = useRouter()
const route = useRoute()

useHead({ title: $t('declarations.title') })

const intlLocale = useIntlLocale()
function formatDate(d: string | null): string {
  return d ? new Date(d).toLocaleDateString(intlLocale, { day: 'numeric', month: 'long', year: 'numeric' }) : ''
}
const formChanges = computed(() => (store.formVersions?.forms ?? []).filter(f => store.formVersions?.changedRecently.includes(f.form)))
const formOutdated = computed(() => store.formVersions?.localOutdated ?? [])

// ── Formatting ─────────────────────────────────────────────────────
/** 28.12.2026. A plain YYYY-MM-DD is read as written, without a time zone shift. */
function formatDay(value: string | null | undefined): string {
  if (!value) return ''
  const plain = /^(\d{4})-(\d{2})-(\d{2})$/.exec(value)
  if (plain) return `${plain[3]}.${plain[2]}.${plain[1]}`
  return new Date(value).toLocaleDateString(intlLocale, { day: '2-digit', month: '2-digit', year: 'numeric' })
}

function monthLabel(year: number, month: number): string {
  return new Date(year, month - 1, 1).toLocaleDateString(intlLocale, { month: 'long', year: 'numeric' })
}

function capitalize(s: string): string {
  return s.charAt(0).toUpperCase() + s.slice(1)
}

/** "noiembrie 2026", "trimestrul 3 2026" or "anul 2026", for a stored declaration or a calendar obligation. */
function periodLabel(p: Partial<DeclarationPeriod> & { year: number }): string {
  if (p.month) return monthLabel(p.year, p.month)
  if (p.quarter) return $t('declarations.overview.period.quarter', { quarter: p.quarter, year: p.year })
  return $t('fiscalCalendar.year', { year: p.year })
}

/** Plain name of a form ("Decont de TVA"), by declaration type or calendar code. */
function formName(code: string, fallback?: string): string {
  const typeKey = `declarations.overview.forms.${code.toLowerCase()}`
  if (te(typeKey)) return $t(typeKey)
  const calendarKey = `fiscalCalendar.codes.${code.toUpperCase()}`
  if (te(calendarKey)) return $t(calendarKey)
  return fallback ?? code.toUpperCase()
}

function obligationCode(item: DueNextItem): string {
  return item.declarationType ? item.declarationType.toUpperCase() : '-'
}

/** The line under the form name: the dosar for a dosar deadline, the period otherwise. */
function obligationContext(item: DueNextItem): string {
  return item.dosarTitle ?? periodLabel(item.period)
}

function daysLabel(daysLeft: number): string {
  return daysLeft < 0
    ? $t('fiscalCalendar.daysOverdue', { count: -daysLeft }, -daysLeft)
    : $t('fiscalCalendar.daysLeft', { count: daysLeft }, daysLeft)
}

const stateColor: Record<ObligationState, 'neutral' | 'warning' | 'info' | 'success' | 'error'> = {
  missing: 'neutral',
  untracked: 'neutral',
  draft: 'warning',
  processing: 'info',
  accepted: 'success',
  rejected: 'error',
}

function rowStatusColor(status: string) {
  return status === 'error' ? 'error' : stateColor[declarationStateOf(status)]
}

// ── Loading ────────────────────────────────────────────────────────
const companyStore = useCompanyStore()

function reload() {
  clearSelection()
  store.fetchOverview()
}

onMounted(() => {
  store.fetchFormVersions()
  store.fetchOverview()
  // /declarations?create=d300&year=2026&month=9&periodType=monthly, from the fiscal calendar
  const create = route.query.create
  if (typeof create === 'string' && createTypeOptions.flat().some(o => o.value === create)) {
    const year = typeof route.query.year === 'string' && Number(route.query.year) > 2000 ? Number(route.query.year) : undefined
    const month = typeof route.query.month === 'string' && Number(route.query.month) >= 1 && Number(route.query.month) <= 12 ? Number(route.query.month) : undefined
    const pt = route.query.periodType
    const periodType = pt === 'quarterly' || pt === 'monthly' || pt === 'annual' ? pt : undefined
    openCreate({ type: create, year, month, periodType })
  }
})

// Another company: its own declarations, filters back to the defaults.
watch(() => companyStore.currentCompanyId, (id, old) => {
  if (!id || id === old) return
  clearSelection()
  store.$reset()
  store.fetchOverview()
})

async function loadOlderPeriods() {
  const ok = await store.loadMorePeriods()
  if (!ok) toast.add({ title: $t('declarations.overview.groups.loadMoreError'), color: 'error' })
}

// ── Filters ────────────────────────────────────────────────────────
const currentYear = new Date().getFullYear()
const yearOptions = Array.from({ length: 5 }, (_, i) => ({
  label: String(currentYear - i),
  value: currentYear - i,
}))

const monthOptions = Array.from({ length: 12 }, (_, i) => ({
  label: String(i + 1).padStart(2, '0'),
  value: i + 1,
}))

const formCodes = ['d300', 'd394', 'd390', 'd392', 'd393', 'd100', 'd101', 'd106', 'd112', 'd120', 'd130', 'd180', 'd205', 'd208', 'd212', 'd301', 'd311', 'd398', 'd406', 'c168']

const typeFilterOptions = computed(() => [
  { label: $t('declarations.overview.filters.allForms'), value: 'all' },
  ...formCodes.map(code => ({ label: `${code.toUpperCase()} · ${formName(code)}`, value: code })),
])
const typeSel = computed({
  get: () => store.typeFilter ?? 'all',
  set: (v: string) => {
    clearSelection()
    store.setFilters({ type: v === 'all' ? null : v as DeclarationType })
  },
})

const yearFilterOptions = computed(() => [
  { label: $t('declarations.overview.filters.allYears'), value: 0 },
  ...Array.from({ length: 6 }, (_, i) => ({ label: $t('declarations.overview.filters.year', { year: currentYear - i }), value: currentYear - i })),
])
const yearSel = computed({
  get: () => store.yearFilter ?? 0,
  set: (v: number) => {
    clearSelection()
    store.setFilters({ year: v || null })
  },
})

const stateChips = computed(() => {
  const c = store.counts
  const chips: Array<{ key: DeclarationState | 'all', count: number | undefined }> = [
    { key: 'all', count: c?.all },
    { key: 'draft', count: c?.draft },
    { key: 'processing', count: c?.processing },
    { key: 'rejected', count: c?.rejected },
    { key: 'accepted', count: c?.accepted },
  ]
  return chips.map(chip => ({
    ...chip,
    label: $t(`declarations.overview.chips.${chip.key}`),
    active: chip.key === 'all' ? store.stateFilter === null : store.stateFilter === chip.key,
  }))
})

function selectChip(key: DeclarationState | 'all') {
  const next = key === 'all' ? null : key
  if (next === store.stateFilter) return
  clearSelection()
  store.setFilters({ state: next })
}

const hasFilters = computed(() => store.typeFilter !== null || store.stateFilter !== null)

function clearFilters() {
  clearSelection()
  store.setFilters({ type: null, state: null })
}

// ── Due next ───────────────────────────────────────────────────────
const dueUpcoming = computed(() => store.dueNext.filter(i => i.daysLeft >= 0))
const dueOverdue = computed(() => store.dueNext.filter(i => i.daysLeft < 0))
const dueNotStarted = computed(() => store.dueNext.filter(i => i.state === 'missing').length)

function obligationStateLabel(item: DueNextItem): string {
  if (item.state === 'untracked') return $t('fiscalCalendar.notInStorno')
  if (item.state === 'draft' && (item.declarationStatus === 'queued' || item.declarationStatus === 'error')) {
    return $t(`declarations.statuses.${item.declarationStatus}`)
  }
  return $t(`declarations.overview.state.${item.state}`)
}

interface RowAction { label: string, to?: string, onClick?: () => void }
const NuxtLink = resolveComponent('NuxtLink')

function dueAction(item: DueNextItem): RowAction | null {
  if (item.state === 'draft' && item.declarationId) {
    return { label: $t('declarations.overview.actions.continue'), to: `/declarations/${item.declarationId}` }
  }
  if (item.state === 'rejected' && item.declarationId) {
    return { label: $t('declarations.overview.actions.viewRejection'), to: `/declarations/${item.declarationId}` }
  }
  if (item.state !== 'missing') return null
  if (item.dosarId) return { label: $t('fiscalCalendar.openDosar'), to: `/dosare/${item.dosarId}` }
  if (!item.declarationType || !can(P.DECLARATION_SUBMIT)) return null
  return { label: $t('declarations.overview.actions.create'), onClick: () => createFromObligation(item) }
}

function createFromObligation(item: DueNextItem) {
  const p = item.period
  openCreate({
    type: item.declarationType!,
    year: p.year,
    month: p.quarter ? p.quarter * 3 : (p.month ?? 12),
    periodType: p.quarter ? 'quarterly' : (p.month ? 'monthly' : 'annual'),
  })
}

// ── Rejected ───────────────────────────────────────────────────────
const REJECTED_SHOWN = 3
const rejectedShown = computed(() => store.rejected.slice(0, REJECTED_SHOWN))
const today = new Date().toISOString().slice(0, 10)

function rejectedDeadline(r: RejectedDeclaration): string {
  if (!r.dueDate) return ''
  return r.dueDate < today
    ? $t('declarations.overview.rejected.deadlinePassed', { date: formatDay(r.dueDate) })
    : $t('declarations.overview.rejected.deadlineOn', { date: formatDay(r.dueDate) })
}

// ── What Storno knows ──────────────────────────────────────────────
const spvCheckedLabel = computed(() => {
  const at = store.spv?.lastCheckedAt
  if (!at) return null
  const d = new Date(at)
  const time = d.toLocaleTimeString(intlLocale, { hour: '2-digit', minute: '2-digit' })
  const startOfToday = new Date()
  startOfToday.setHours(0, 0, 0, 0)
  const days = Math.round((startOfToday.getTime() - new Date(d.getFullYear(), d.getMonth(), d.getDate()).getTime()) / 86_400_000)
  if (days === 0) return $t('declarations.overview.spv.today', { time })
  if (days === 1) return $t('declarations.overview.spv.yesterday', { time })
  return $t('declarations.overview.spv.onDate', { date: formatDay(at), time })
})

// ── Period groups ──────────────────────────────────────────────────
function groupKey(group: DeclarationPeriodGroup): string {
  return `${group.year}-${group.month}`
}

function groupTitle(group: DeclarationPeriodGroup): string {
  return capitalize(monthLabel(group.year, group.month))
}

function groupExpected(group: DeclarationPeriodGroup): string {
  const e = group.expected
  if (!e) return ''
  let text = $t('declarations.overview.groups.expected', { found: e.found, total: e.total })
  if (e.rejected > 0) text += `, ${$t('declarations.overview.groups.rejected', { count: e.rejected }, e.rejected)}`
  if (e.missing.length) text += ` · ${$t('declarations.overview.groups.missing', { codes: e.missing.join(', ') }, e.missing.length)}`
  return text
}

/** The period shown under the form name when the row is not simply the group's month. */
function rowPeriodNote(row: DeclarationRow): string | null {
  return row.period.kind === 'monthly' ? null : periodLabel(row.period)
}

function rowAction(row: DeclarationRow): RowAction | null {
  const state = declarationStateOf(row.status)
  if (state === 'draft') return { label: $t('declarations.overview.actions.continue'), to: `/declarations/${row.id}` }
  if (state === 'rejected') return { label: $t('declarations.overview.actions.viewRejection'), to: `/declarations/${row.id}` }
  if (row.hasRecipisa) return { label: $t('declarations.overview.actions.receipt'), onClick: () => downloadRecipisa(row) }
  return null
}

function rowRegistration(row: DeclarationRow): string | null {
  if (row.registrationNumber) return row.registrationNumber
  return row.uploadIndex ? $t('declarations.overview.uploadIndex', { index: row.uploadIndex }) : null
}

async function downloadRecipisa(row: DeclarationRow) {
  const { apiFetch } = useApi()
  try {
    const blob = await apiFetch<Blob>(`/v1/declarations/${row.id}/recipisa`, { responseType: 'blob' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `${row.type}_${row.year}_${String(row.month).padStart(2, '0')}_recipisa.pdf`
    a.click()
    URL.revokeObjectURL(url)
  } catch (e: any) {
    toast.add({ title: e?.message ?? 'Download failed.', color: 'error' })
  }
}

const tableColumns = [
  { id: 'select', header: '', size: 40 },
  { accessorKey: 'type', header: $t('declarations.overview.columns.declaration') },
  { accessorKey: 'dueDate', header: $t('declarations.overview.columns.deadline') },
  { accessorKey: 'status', header: $t('declarations.overview.columns.status') },
  { accessorKey: 'filedAt', header: $t('declarations.overview.columns.filedAt') },
  { accessorKey: 'registrationNumber', header: $t('declarations.overview.columns.registrationNumber') },
  { id: 'actions', header: '' },
]

function onRowClick(_e: Event, row: any) {
  router.push(`/declarations/${row.original.id}`)
}

// ── Selection ──────────────────────────────────────────────────────
const { selectedIds, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(
  computed(() => store.items),
)

function groupAllSelected(group: DeclarationPeriodGroup): boolean {
  return group.items.length > 0 && group.items.every(i => isSelected(i.id))
}

function toggleGroup(group: DeclarationPeriodGroup, on: boolean) {
  const ids = group.items.map(i => i.id)
  selectedIds.value = on
    ? [...new Set([...selectedIds.value, ...ids])]
    : selectedIds.value.filter(id => !ids.includes(id))
}

// ── Agent Bulk Submit ─────────────────────────────────────────────
const { agentAvailable, agentVersion, agentUpdateAvailable, agentLatestVersion, checkAgent, bulkSubmitViaAgent, syncViaAgent, refreshStatusesViaAgent, tryAutoStart, triggerAgentUpdate, getPreferredCertId } = useAnafAgent()
const { describeAgentError } = useAgentError()
const agentUpdating = ref(false)

async function onUpdateAgent() {
  agentUpdating.value = true
  try {
    const result = await triggerAgentUpdate()
    if (result.success) {
      toast.add({ title: $t('anaf.agentUpdateStarted'), color: 'success' })
      await new Promise(r => setTimeout(r, 3000))
      await checkAgent()
    } else {
      toast.add({ title: result.message, color: 'error' })
    }
  } finally {
    agentUpdating.value = false
  }
}

const savedCertId = computed(() => {
  const companyId = companyStore.currentCompanyId
  return companyId ? getPreferredCertId(companyId) : null
})

// Returns true if agent+cert are configured, otherwise opens setup modal
function requireAgentConfig(): boolean {
  if (!savedCertId.value) {
    agentBulkModalOpen.value = true
    agentBulkState.value = 'no-cert'
    return false
  }
  return true
}

const agentBulkModalOpen = ref(false)
const agentBulkState = ref<'idle' | 'no-cert' | 'no-agent' | 'starting' | 'preparing' | 'signing' | 'submitting' | 'done'>('idle')
const agentBulkCurrent = ref(0)
const agentBulkTotal = ref(0)
const agentBulkProcessed = ref(0)
const agentBulkErrors = ref<Array<{ declarationId: string; error: string }>>([])
const agentBulkRetryableIds = ref<string[]>([])

async function runBulkAgentSubmit(ids: string[]) {
  agentBulkCurrent.value = 0
  agentBulkTotal.value = ids.length

  // Check certificate configuration
  if (!savedCertId.value) {
    agentBulkState.value = 'no-cert'
    return
  }

  // Check agent availability
  const ok = await checkAgent()
  if (!ok) {
    agentBulkState.value = 'starting'
    const started = await tryAutoStart()
    if (!started) {
      agentBulkState.value = 'no-agent'
      return
    }
  }

  agentBulkState.value = 'preparing'

  try {
    const result = await bulkSubmitViaAgent(
      ids,
      savedCertId.value,
      (progress) => {
        agentBulkState.value = progress.phase
        agentBulkCurrent.value = progress.current
        agentBulkTotal.value = progress.total
      },
    )
    agentBulkProcessed.value += result.processed
    agentBulkErrors.value.push(...result.errors)
    agentBulkRetryableIds.value = result.retryableIds
  } catch (e: any) {
    const d = describeAgentError(e)
    agentBulkErrors.value.push({ declarationId: '', error: d.description ? `${d.title}: ${d.description}` : d.title })
  }

  agentBulkState.value = 'done'
}

function handleBulkAgentSubmit() {
  agentBulkModalOpen.value = true
  agentBulkProcessed.value = 0
  agentBulkErrors.value = []
  agentBulkRetryableIds.value = []
  runBulkAgentSubmit(selectedIds.value)
}

function handleBulkAgentRetry() {
  const ids = [...agentBulkRetryableIds.value]
  agentBulkRetryableIds.value = []
  runBulkAgentSubmit(ids)
}

function closeAgentBulkModal() {
  agentBulkModalOpen.value = false
  if (agentBulkProcessed.value > 0) {
    reload()
  }
}

onMounted(() => {
  checkAgent()
})

// ── Bulk Validate ────────────────────────────────────────────────────
const bulkValidating = ref(false)

const hasSelectedDrafts = computed(() =>
  store.items.some(d => selectedIds.value.includes(d.id) && d.status === 'draft'),
)

const hasSelectedSubmittable = computed(() =>
  store.items.some(d => selectedIds.value.includes(d.id) && ['draft', 'validated', 'queued', 'error'].includes(d.status)),
)

async function handleBulkValidate() {
  bulkValidating.value = true
  try {
    const result = await store.bulkValidateDeclarations(selectedIds.value)
    if (result.validated > 0) {
      toast.add({ title: $t('declarations.bulkValidateSuccess', { count: result.validated }), color: 'success' })
    }
    if (result.errors.length > 0) {
      toast.add({ title: `${result.errors.length} declaration(s) skipped`, color: 'warning' })
    }
    reload()
  } catch (e: any) {
    toast.add({ title: e?.message ?? 'Validation failed', color: 'error' })
  } finally {
    bulkValidating.value = false
  }
}

// ── Bulk Delete ──────────────────────────────────────────────────────
const bulkDeleteModalOpen = ref(false)
const bulkDeleting = ref(false)

async function handleBulkDelete() {
  bulkDeleting.value = true
  try {
    const result = await store.bulkDeleteDeclarations(selectedIds.value)
    toast.add({ title: $t('declarations.bulkDeleteSuccess', { count: result.deleted }), color: 'success' })
    bulkDeleteModalOpen.value = false
    reload()
  } catch (e: any) {
    toast.add({ title: e?.message ?? $t('declarations.bulkDeleteError'), color: 'error' })
  } finally {
    bulkDeleting.value = false
  }
}

// ── Create Slideover ───────────────────────────────────────────────
const createOpen = ref(false)
const submitting = ref(false)

const now = new Date()
const lastMonth = now.getMonth() // 1-based number of the month that ended last; 0 in January
const defaultYear = lastMonth === 0 ? now.getFullYear() - 1 : now.getFullYear()
const defaultMonth = lastMonth === 0 ? 12 : lastMonth

const createForm = reactive({
  type: 'd394',
  year: defaultYear,
  month: defaultMonth,
  periodType: 'monthly',
})

// Two visual groups: auto-populated (system fills numbers from invoices) vs
// manual (user fills the form). USelectMenu renders Item[][] as separated groups.
const createTypeOptions = [
  [
    { label: 'D394 - Declaratie informativa livr/achiz', value: 'd394' },
    { label: 'D300 - Decont TVA', value: 'd300' },
    { label: 'D390 - Declaratie recapitulativa VIES', value: 'd390' },
    { label: 'D392 - Operatiuni intracomunitare', value: 'd392' },
    { label: 'D393 - VIES servicii', value: 'd393' },
    { label: 'D301 - Decont special TVA (neplatitori)', value: 'd301' },
    { label: 'D398 - Declaratie speciala TVA (OSS, regimul UE)', value: 'd398' },
    { label: 'D406 - SAF-T (fisierul standard de control fiscal)', value: 'd406' },
  ],
  [
    { label: 'D100 - Obligatii plata buget de stat', value: 'd100' },
    { label: 'D101 - Impozit pe profit', value: 'd101' },
    { label: 'D106 - Declaratie informativa dividende actionari', value: 'd106' },
    { label: 'D112 - Declaratie unica (CAS/CASS)', value: 'd112' },
    { label: 'D120 - Decont accize', value: 'd120' },
    { label: 'D130 - Decont impozit titei productie interna', value: 'd130' },
    { label: 'D180 - Nota de certificare (consultant fiscal)', value: 'd180' },
    { label: 'D205 - Informativa retineri la sursa', value: 'd205' },
    { label: 'D208 - Declaratie informativa transferuri imobiliare', value: 'd208' },
    { label: 'D212 - Declaratie unica PF', value: 'd212' },
    { label: 'D311 - Declaratie TVA colectat (cod anulat)', value: 'd311' },
  ],
]

const periodTypeOptions = computed(() => [
  { label: $t('declarations.periodTypes.monthly'), value: 'monthly' },
  { label: $t('declarations.periodTypes.quarterly'), value: 'quarterly' },
])

// The forms a company files monthly or quarterly depending on its profile: VAT (D300, D394),
// SAF-T (quarterly when the company is not registered for VAT) and the income tax (D100).
// The others take the period type of the form, so none is sent for them.
const PERIOD_CHOICE_TYPES = ['d300', 'd394', 'd406', 'd100']
const createNeedsPeriodType = computed(() => PERIOD_CHOICE_TYPES.includes(createForm.type))
const createIsQuarterly = computed(() => createNeedsPeriodType.value && createForm.periodType === 'quarterly')

function defaultPeriodType(type: string): string {
  const company = companyStore.currentCompany
  if (type === 'd406') return company?.vatPayer === false ? 'quarterly' : (company?.vatPeriod ?? 'monthly')
  if (type === 'd300' || type === 'd394') return company?.vatPeriod ?? 'monthly'
  if (type === 'd100') return company?.incomeTaxPeriod ?? 'quarterly'
  return 'monthly'
}

const quarterOptions = computed(() => [1, 2, 3, 4].map(q => ({
  label: $t('declarations.overview.quarterOption', { quarter: q }),
  value: q * 3,
})))

/** Set when the form is opened for a given period, so choosing the type does not overwrite it. */
let keepPrefilledPeriod = false

watch(() => createForm.type, (type) => {
  if (keepPrefilledPeriod) {
    keepPrefilledPeriod = false
    return
  }
  createForm.periodType = defaultPeriodType(type)
})

// A quarterly period is stored on the last month of the quarter; the last quarter that ended, when
// the switch would land on a quarter still running.
watch(createIsQuarterly, (quarterly) => {
  if (!quarterly || createForm.month % 3 === 0) return
  let month = Math.ceil(createForm.month / 3) * 3
  let year = createForm.year
  if (year * 100 + month > defaultYear * 100 + defaultMonth) {
    month -= 3
    if (month === 0) {
      month = 12
      year -= 1
    }
  }
  createForm.month = month
  createForm.year = year
})

function openCreate(prefill?: { type: string, year?: number, month?: number, periodType?: string }) {
  if (prefill) {
    keepPrefilledPeriod = prefill.periodType !== undefined && prefill.type !== createForm.type
    createForm.type = prefill.type
    if (prefill.year) createForm.year = prefill.year
    if (prefill.month) createForm.month = prefill.month
    createForm.periodType = prefill.periodType && prefill.periodType !== 'annual' ? prefill.periodType : defaultPeriodType(prefill.type)
  } else {
    createForm.periodType = defaultPeriodType(createForm.type)
  }
  createOpen.value = true
}

async function onCreate() {
  submitting.value = true
  try {
    const declaration = await store.createDeclaration({
      type: createForm.type,
      year: createForm.year,
      month: createForm.month,
      ...(createNeedsPeriodType.value ? { periodType: createForm.periodType } : {}),
    })
    toast.add({ title: $t('declarations.createSuccess'), color: 'success' })
    createOpen.value = false
    router.push(`/declarations/${declaration.id}`)
  } catch (e: any) {
    toast.add({ title: e?.message ?? $t('declarations.createError'), color: 'error' })
  } finally {
    submitting.value = false
  }
}

// ── Sync & Refresh ──────────────────────────────────────────────────
const refreshing = ref(false)
const syncing = ref(false)
const syncModalOpen = ref(false)
// The SPV listing Storno asks for covers the last 60 days, so only the years those days touch are offered.
const SPV_SYNC_DAYS = 60
const syncYearOptions = computed(() => {
  const from = new Date(Date.now() - SPV_SYNC_DAYS * 86_400_000).getFullYear()
  const years: Array<{ label: string, value: number }> = []
  for (let y = currentYear; y >= from; y--) years.push({ label: String(y), value: y })
  return years
})
const syncYear = ref(currentYear)

async function handleRefreshStatuses() {
  if (!requireAgentConfig()) return
  refreshing.value = true
  try {
    const stats = await refreshStatusesViaAgent(savedCertId.value!)
    const msg = `${stats.accepted} accepted, ${stats.rejected} rejected`
    toast.add({ title: $t('declarations.refreshSuccess') + ` (${msg})`, color: 'success' })
    reload()
  } catch (e: any) {
    const d = describeAgentError(e, $t('declarations.syncError'))
    toast.add({ title: d.title, description: d.description, color: 'error' })
  } finally {
    refreshing.value = false
  }
}

async function handleSyncFromAnaf() {
  if (!requireAgentConfig()) return
  syncing.value = true
  try {
    const stats = await syncViaAgent(syncYear.value, savedCertId.value!)
    const msg = `${stats.created} created, ${stats.updated} updated`
    toast.add({ title: $t('declarations.syncSuccess') + ` (${msg})`, color: 'success' })
    syncModalOpen.value = false
    reload()
  } catch (e: any) {
    const d = describeAgentError(e, $t('declarations.syncError'))
    toast.add({ title: d.title, description: d.description, color: 'error' })
  } finally {
    syncing.value = false
  }
}

const moreMenuItems = computed(() => [
  { label: $t('declarations.overview.menu.syncSpv'), icon: 'i-lucide-cloud-download', onSelect: () => { syncModalOpen.value = true } },
  { label: $t('declarations.uploadXml'), icon: 'i-lucide-upload', onSelect: () => { uploadOpen.value = true; resetUpload() } },
])

// ── Upload Slideover ───────────────────────────────────────────────
const uploadOpen = ref(false)
const uploadFiles = ref<File[]>([])
const uploading = ref(false)
const uploadResults = ref<Array<{ file: string; success: boolean; id?: string; error?: string }>>([])

function onUploadFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  if (input.files) {
    uploadFiles.value = [...uploadFiles.value, ...Array.from(input.files)]
  }
}

function removeUploadFile(index: number) {
  uploadFiles.value.splice(index, 1)
}

function onUploadDrop(event: DragEvent) {
  event.preventDefault()
  if (event.dataTransfer?.files) {
    const xmlFiles = Array.from(event.dataTransfer.files).filter(f => /\.(xml|pdf)$/i.test(f.name))
    uploadFiles.value = [...uploadFiles.value, ...xmlFiles]
  }
}

function onUploadDragOver(event: DragEvent) {
  event.preventDefault()
}

async function uploadAll() {
  if (!uploadFiles.value.length) return
  uploading.value = true
  uploadResults.value = []

  for (const file of uploadFiles.value) {
    try {
      const declaration = await store.uploadXml(file)
      uploadResults.value.push({ file: file.name, success: true, id: declaration.id })
    } catch (e: any) {
      uploadResults.value.push({ file: file.name, success: false, error: e?.message ?? 'Upload failed' })
    }
  }

  uploading.value = false

  const successCount = uploadResults.value.filter(r => r.success).length
  if (successCount > 0) {
    toast.add({ title: $t('declarations.uploadSuccess', { count: successCount }), color: 'success' })
    reload()
  }
}

function resetUpload() {
  uploadFiles.value = []
  uploadResults.value = []
}
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('declarations.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <UButton
            v-if="can(P.DECLARATION_SUBMIT)"
            icon="i-lucide-refresh-cw"
            variant="outline"
            color="neutral"
            :loading="refreshing"
            :aria-label="$t('declarations.overview.checkAtAnaf')"
            :title="$t('declarations.overview.checkAtAnafHint')"
            @click="handleRefreshStatuses"
          >
            <span class="hidden sm:inline">{{ $t('declarations.overview.checkAtAnaf') }}</span>
          </UButton>
          <UDropdownMenu v-if="can(P.DECLARATION_SUBMIT)" :items="moreMenuItems">
            <UButton
              icon="i-lucide-ellipsis"
              variant="outline"
              color="neutral"
              :loading="syncing"
              :aria-label="$t('declarations.overview.more')"
            />
          </UDropdownMenu>
          <UButton
            v-if="can(P.DECLARATION_SUBMIT)"
            :label="$t('declarations.create')"
            icon="i-lucide-plus"
            @click="openCreate()"
          />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <!-- ANAF changed a form lately, or this installation's validators lag behind ANAF -->
      <div v-if="formChanges.length || formOutdated.length" class="flex items-start gap-3 p-3 rounded-lg bg-info/10 border border-info/20">
        <UIcon name="i-lucide-file-diff" class="text-info shrink-0 mt-0.5" />
        <div class="text-sm flex-1 space-y-1">
          <p v-for="c in formChanges" :key="c.form">{{ $t('declarations.formVersions.changed', { form: c.form, date: formatDate(c.changedAt), from: c.previousP ?? c.previousJ ?? '?', to: c.versionP }) }}</p>
          <p v-if="formOutdated.length">{{ $t('declarations.formVersions.outdated', { forms: formOutdated.join(', ') }) }}</p>
        </div>
      </div>

      <!-- Agent update banner -->
      <div v-if="agentAvailable && agentUpdateAvailable" class="flex items-center gap-3 p-3 rounded-lg bg-warning/10 border border-warning/20">
        <UIcon name="i-lucide-download" class="text-warning shrink-0" />
        <p class="text-sm flex-1">
          {{ $t('anaf.agentUpdateAvailable', { current: agentVersion, latest: agentLatestVersion }) }}
        </p>
        <UButton
          :label="$t('anaf.agentUpdate')"
          size="xs"
          color="warning"
          :loading="agentUpdating"
          @click="onUpdateAgent"
        />
      </div>

      <!-- A failed request is not an empty list: no old rows, a way to try again -->
      <UEmpty
        v-if="!store.loading && store.failed"
        icon="i-lucide-cloud-off"
        :title="$t('declarations.overview.loadError')"
        :description="store.error ?? undefined"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('declarations.overview.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="reload" />
        </template>
      </UEmpty>

      <template v-else>
        <!-- What needs attention: due next on the left, rejections and what Storno knows on the right.
             On a phone the rejections come first and the SPV note goes to the bottom. -->
        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:gap-6">
          <section class="min-w-0 flex-1 rounded-lg border border-default bg-default px-4 pt-4 pb-1 sm:px-6 sm:pt-5" aria-labelledby="due-next-title">
            <div class="flex flex-wrap items-baseline justify-between gap-2 pb-3">
              <h2 id="due-next-title" class="text-base font-bold text-highlighted sm:text-lg">
                {{ $t('declarations.overview.dueNext.title', { count: dueUpcoming.length, days: store.horizonDays }, dueUpcoming.length) }}
              </h2>
              <span v-if="!store.loading && (dueNotStarted || dueOverdue.length)" class="text-sm text-muted">
                <template v-if="dueNotStarted">{{ $t('declarations.overview.dueNext.notStarted', { count: dueNotStarted }, dueNotStarted) }}</template>
                <template v-if="dueNotStarted && dueOverdue.length"> · </template>
                <template v-if="dueOverdue.length">{{ $t('declarations.overview.dueNext.overdue', { count: dueOverdue.length }, dueOverdue.length) }}</template>
              </span>
            </div>

            <div v-if="store.loading && !store.dueNext.length" class="space-y-3 border-t border-default py-3">
              <USkeleton v-for="i in 3" :key="i" class="h-10 w-full" />
            </div>

            <p v-else-if="!store.dueNext.length" class="border-t border-default py-4 text-sm text-muted">
              {{ $t('declarations.overview.dueNext.empty', { days: store.horizonDays }) }}
              <NuxtLink to="/fiscal-calendar" class="font-medium text-primary">{{ $t('declarations.overview.dueNext.calendarLink') }}</NuxtLink>
            </p>

            <ul v-else>
              <li v-for="item in store.dueNext" :key="`${item.code}-${item.dueDate}-${item.dosarId ?? ''}`" class="border-t border-default">
                <!-- From the small breakpoint up: one row, one button -->
                <div class="hidden flex-wrap items-center gap-x-4 gap-y-2 py-3 sm:flex">
                  <span class="w-14 shrink-0 font-mono text-sm font-semibold text-highlighted">{{ obligationCode(item) }}</span>
                  <span class="flex min-w-48 flex-1 flex-col gap-0.5">
                    <span class="text-sm font-semibold text-highlighted">{{ formName(item.code, item.label) }}</span>
                    <span class="text-xs text-muted">{{ obligationContext(item) }}</span>
                  </span>
                  <span class="flex w-28 shrink-0 flex-col gap-0.5 tabular-nums">
                    <span class="text-sm text-highlighted">{{ formatDay(item.dueDate) }}</span>
                    <span class="text-xs" :class="item.daysLeft < 0 ? 'text-error' : 'text-muted'">{{ daysLabel(item.daysLeft) }}</span>
                  </span>
                  <span class="w-44 shrink-0">
                    <UBadge :color="stateColor[item.state]" variant="subtle" size="sm">{{ obligationStateLabel(item) }}</UBadge>
                  </span>
                  <span class="flex w-28 shrink-0 justify-end">
                    <template v-if="dueAction(item)">
                      <UButton
                        v-if="dueAction(item)!.to"
                        :to="dueAction(item)!.to"
                        :label="dueAction(item)!.label"
                        variant="outline"
                        color="neutral"
                        size="sm"
                      />
                      <UButton
                        v-else
                        :label="dueAction(item)!.label"
                        variant="outline"
                        color="neutral"
                        size="sm"
                        @click="dueAction(item)!.onClick?.()"
                      />
                    </template>
                  </span>
                </div>

                <!-- Phone: the whole card is the next step -->
                <component
                  :is="dueAction(item)?.to ? NuxtLink : (dueAction(item)?.onClick ? 'button' : 'div')"
                  :to="dueAction(item)?.to"
                  :type="dueAction(item)?.onClick && !dueAction(item)?.to ? 'button' : undefined"
                  class="flex w-full items-center gap-3 py-3 text-left sm:hidden"
                  @click="!dueAction(item)?.to && dueAction(item)?.onClick?.()"
                >
                  <span class="min-w-0 flex-1">
                    <span class="block text-sm font-semibold text-highlighted">
                      <span class="font-mono">{{ obligationCode(item) }}</span> {{ formName(item.code, item.label) }}
                    </span>
                    <span class="block text-xs text-muted">
                      {{ obligationContext(item) }} · {{ formatDay(item.dueDate) }} ·
                      <span :class="item.daysLeft < 0 ? 'text-error' : ''">{{ daysLabel(item.daysLeft) }}</span>
                    </span>
                    <UBadge :color="stateColor[item.state]" variant="subtle" size="sm" class="mt-1.5">{{ obligationStateLabel(item) }}</UBadge>
                  </span>
                  <span v-if="dueAction(item)" class="shrink-0 text-sm font-medium text-primary">{{ dueAction(item)!.label }}</span>
                </component>
              </li>
            </ul>
          </section>

          <div class="order-first flex flex-col gap-4 lg:order-none lg:w-80 lg:shrink-0 lg:gap-6 xl:w-96">
            <!-- Rejected by ANAF and not replaced by an accepted filing -->
            <section v-if="store.rejected.length" class="flex flex-col gap-2 rounded-lg border border-error/40 bg-default px-5 py-4" aria-labelledby="rejected-title">
              <h2 id="rejected-title" class="text-sm font-semibold text-error">
                {{ $t('declarations.overview.rejected.title', { count: store.rejected.length }, store.rejected.length) }}
              </h2>
              <div v-for="r in rejectedShown" :key="r.id" class="flex flex-col gap-1">
                <p class="text-sm text-highlighted">
                  <span class="font-mono font-semibold">{{ r.type.toUpperCase() }}</span> · {{ periodLabel(r.period) }}
                </p>
                <p class="text-sm text-muted">
                  <template v-if="r.rejectedAt">{{ $t('declarations.overview.rejected.rejectedOn', { date: formatDay(r.rejectedAt) }) }} </template>{{ rejectedDeadline(r) }}
                  <template v-if="r.followUp"> {{ $t('declarations.overview.rejected.followUp') }}</template>
                </p>
                <NuxtLink v-if="r.followUp" :to="`/declarations/${r.followUp.id}`" class="text-sm font-semibold text-primary">
                  {{ $t('declarations.overview.rejected.continueFix') }}
                </NuxtLink>
                <NuxtLink v-else :to="`/declarations/${r.id}`" class="text-sm font-semibold text-primary">
                  {{ $t('declarations.overview.rejected.fix') }}
                </NuxtLink>
              </div>
              <button
                v-if="store.rejected.length > REJECTED_SHOWN"
                type="button"
                class="self-start text-sm font-medium text-primary"
                @click="selectChip('rejected')"
              >
                {{ $t('declarations.overview.rejected.more', { count: store.rejected.length - REJECTED_SHOWN }, store.rejected.length - REJECTED_SHOWN) }}
              </button>
            </section>

            <!-- What Storno knows about the filings -->
            <section class="hidden flex-col gap-2 rounded-lg border border-default bg-default px-5 py-4 sm:flex" aria-labelledby="spv-title">
              <h2 id="spv-title" class="text-sm font-semibold text-highlighted">{{ $t('declarations.overview.spv.title') }}</h2>
              <p class="text-sm">
                {{ spvCheckedLabel ? $t('declarations.overview.spv.lastCheck', { when: spvCheckedLabel }) : $t('declarations.overview.spv.never') }}
              </p>
              <p class="text-sm text-muted">{{ $t('declarations.overview.spv.note') }}</p>
              <button
                v-if="can(P.DECLARATION_SUBMIT)"
                type="button"
                class="self-start text-sm font-medium text-primary"
                @click="syncModalOpen = true"
              >
                {{ $t('declarations.overview.spv.sync') }}
              </button>
            </section>
          </div>
        </div>

        <!-- Status chips with counts, then the form and year filters -->
        <div class="flex flex-wrap items-center gap-2">
          <UButton
            v-for="chip in stateChips"
            :key="chip.key"
            color="neutral"
            :variant="chip.active ? 'solid' : 'outline'"
            size="sm"
            class="rounded-full"
            :aria-pressed="chip.active"
            @click="selectChip(chip.key)"
          >
            {{ chip.label }}
            <span v-if="chip.count !== undefined" class="tabular-nums opacity-70">{{ chip.count }}</span>
          </UButton>
          <div class="flex w-full gap-2 sm:ml-auto sm:w-auto">
            <USelectMenu
              v-model="typeSel"
              :items="typeFilterOptions"
              value-key="value"
              :aria-label="$t('declarations.overview.filters.form')"
              :search-input="false"
              class="min-w-0 flex-1 sm:w-56 sm:flex-none"
            />
            <USelectMenu
              v-model="yearSel"
              :items="yearFilterOptions"
              value-key="value"
              :aria-label="$t('declarations.year')"
              :search-input="false"
              class="w-32"
            />
          </div>
        </div>

        <!-- Bulk Actions Bar -->
        <SharedTableBulkBar :count="selectionCount" :loading="['preparing', 'signing', 'submitting'].includes(agentBulkState)" @clear="clearSelection">
          <template #actions>
            <UButton
              :label="$t('declarations.bulkValidate')"
              icon="i-lucide-check-circle"
              color="primary"
              variant="soft"
              size="sm"
              :loading="bulkValidating"
              :disabled="!hasSelectedDrafts"
              @click="handleBulkValidate"
            />
            <UButton
              :label="$t('declarations.bulkAgentSubmit')"
              icon="i-lucide-shield-check"
              color="warning"
              variant="soft"
              size="sm"
              :disabled="!hasSelectedSubmittable"
              @click="handleBulkAgentSubmit"
            />
            <UButton
              :label="$t('declarations.bulkDelete')"
              icon="i-lucide-trash-2"
              color="error"
              variant="soft"
              size="sm"
              @click="bulkDeleteModalOpen = true"
            />
          </template>
        </SharedTableBulkBar>

        <!-- Bulk Delete Confirmation Modal -->
        <UModal v-model:open="bulkDeleteModalOpen">
          <template #header>
            <h3 class="font-semibold">{{ $t('declarations.bulkDeleteTitle') }}</h3>
          </template>
          <template #body>
            <p class="text-sm">{{ $t('declarations.bulkDeleteConfirm', { count: selectionCount }) }}</p>
          </template>
          <template #footer>
            <div class="flex justify-end gap-2">
              <UButton variant="ghost" @click="bulkDeleteModalOpen = false">{{ $t('common.cancel') }}</UButton>
              <UButton color="error" :loading="bulkDeleting" @click="handleBulkDelete">{{ $t('common.delete') }}</UButton>
            </div>
          </template>
        </UModal>

        <div v-if="store.loading && !store.groups.length" class="space-y-3">
          <USkeleton class="h-5 w-48" />
          <USkeleton v-for="i in 4" :key="i" class="h-11 w-full" />
        </div>

        <!-- One table per reporting period, newest first -->
        <section v-for="group in store.groups" :key="groupKey(group)" class="flex flex-col gap-2" :aria-label="groupTitle(group)">
          <h2 class="text-[15px] font-semibold text-highlighted">
            {{ groupTitle(group) }}
            <span v-if="group.expected" class="font-normal text-muted">· {{ groupExpected(group) }}</span>
          </h2>

          <UTable
            :data="group.items"
            :columns="tableColumns"
            class="hidden shrink-0 cursor-pointer rounded-lg border border-default bg-default sm:block"
            :ui="{
              base: 'w-full table-fixed min-w-[820px]',
              thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
              tbody: '[&>tr]:last:[&>td]:border-b-0',
              th: 'border-b border-default text-xs font-medium text-muted',
              td: 'border-b border-default text-sm',
            }"
            @select="onRowClick"
          >
            <template #select-header>
              <input
                :checked="groupAllSelected(group)"
                type="checkbox"
                class="accent-primary"
                :aria-label="$t('declarations.overview.selectGroup', { period: groupTitle(group) })"
                @change="toggleGroup(group, ($event.target as HTMLInputElement).checked)"
              >
            </template>
            <template #select-cell="{ row }">
              <input
                :checked="isSelected(row.original.id)"
                type="checkbox"
                class="accent-primary"
                :aria-label="`${row.original.type.toUpperCase()} ${periodLabel(row.original.period)}`"
                @click.stop
                @change="toggle(row.original.id)"
              >
            </template>

            <template #type-cell="{ row }">
              <NuxtLink :to="`/declarations/${row.original.id}`" class="flex items-baseline gap-3" @click.stop>
                <span class="font-mono font-semibold text-highlighted">{{ row.original.type.toUpperCase() }}</span>
                <span class="min-w-0">
                  <span class="block truncate">{{ formName(row.original.type) }}</span>
                  <span v-if="rowPeriodNote(row.original)" class="block text-xs text-muted">{{ rowPeriodNote(row.original) }}</span>
                </span>
              </NuxtLink>
            </template>

            <template #dueDate-cell="{ row }">
              <span class="tabular-nums">{{ formatDay(row.original.dueDate) || '-' }}</span>
            </template>

            <template #status-cell="{ row }">
              <UBadge :color="rowStatusColor(row.original.status)" variant="subtle" size="sm">
                {{ $t(`declarations.statuses.${row.original.status}`) }}
              </UBadge>
            </template>

            <template #filedAt-cell="{ row }">
              <span class="tabular-nums">{{ formatDay(row.original.filedAt) || '-' }}</span>
            </template>

            <template #registrationNumber-cell="{ row }">
              <span class="block truncate font-mono text-xs text-muted">{{ rowRegistration(row.original) ?? '-' }}</span>
            </template>

            <template #actions-cell="{ row }">
              <div class="flex justify-end">
                <template v-if="rowAction(row.original)">
                  <UButton
                    v-if="rowAction(row.original)!.to"
                    :to="rowAction(row.original)!.to"
                    :label="rowAction(row.original)!.label"
                    variant="link"
                    size="sm"
                    @click.stop
                  />
                  <UButton
                    v-else
                    :label="rowAction(row.original)!.label"
                    variant="link"
                    size="sm"
                    @click.stop="rowAction(row.original)!.onClick?.()"
                  />
                </template>
              </div>
            </template>
          </UTable>

          <!-- Phone: one card per declaration -->
          <ul class="divide-y divide-default rounded-lg border border-default bg-default sm:hidden">
            <li v-for="row in group.items" :key="row.id">
              <NuxtLink :to="`/declarations/${row.id}`" class="flex items-center gap-3 px-4 py-3">
                <span class="min-w-0 flex-1">
                  <span class="block truncate text-sm font-semibold text-highlighted">
                    <span class="font-mono">{{ row.type.toUpperCase() }}</span> {{ formName(row.type) }}
                  </span>
                  <span class="block truncate text-xs text-muted">
                    <template v-if="rowPeriodNote(row)">{{ rowPeriodNote(row) }} · </template>
                    <template v-if="row.dueDate">{{ $t('declarations.overview.deadlineShort', { date: formatDay(row.dueDate) }) }}</template>
                  </span>
                </span>
                <UBadge :color="rowStatusColor(row.status)" variant="subtle" size="sm" class="shrink-0">
                  {{ $t(`declarations.statuses.${row.status}`) }}
                </UBadge>
              </NuxtLink>
            </li>
          </ul>
        </section>

        <UButton
          v-if="store.hasMorePeriods"
          :label="$t('declarations.overview.groups.olderMonths')"
          variant="link"
          class="self-start"
          :loading="store.loadingMore"
          @click="loadOlderPeriods"
        />

        <!-- Empty State -->
        <UEmpty
          v-if="store.isEmpty"
          icon="i-lucide-file-text"
          :title="hasFilters ? $t('declarations.overview.emptyFiltered') : $t('declarations.empty')"
          class="py-12"
        >
          <template #actions>
            <UButton v-if="hasFilters" :label="$t('declarations.overview.filters.clear')" icon="i-lucide-x" variant="outline" color="neutral" @click="clearFilters" />
            <UButton v-else-if="can(P.DECLARATION_SUBMIT)" :label="$t('declarations.create')" icon="i-lucide-plus" @click="openCreate()" />
          </template>
        </UEmpty>

        <!-- Phone: what Storno knows, under the list -->
        <p class="text-xs text-muted sm:hidden">
          {{ spvCheckedLabel ? $t('declarations.overview.spv.lastCheck', { when: spvCheckedLabel }) : $t('declarations.overview.spv.never') }}
          {{ $t('declarations.overview.spv.noteShort') }}
        </p>
      </template>

      <!-- Sync from SPV -->
      <UModal v-model:open="syncModalOpen" :title="$t('declarations.overview.sync.title')">
        <template #body>
          <div class="space-y-4">
            <p class="text-sm text-muted">{{ $t('declarations.overview.sync.body', { days: SPV_SYNC_DAYS }) }}</p>
            <UFormField :label="$t('declarations.overview.sync.year')">
              <USelectMenu
                v-model="syncYear"
                :items="syncYearOptions"
                value-key="value"
                :search-input="false"
                class="w-40"
              />
            </UFormField>
          </div>
        </template>
        <template #footer>
          <div class="flex w-full justify-end gap-2">
            <UButton variant="ghost" color="neutral" @click="syncModalOpen = false">{{ $t('common.cancel') }}</UButton>
            <UButton
              :label="$t('declarations.overview.sync.submit')"
              icon="i-lucide-cloud-download"
              :loading="syncing"
              @click="handleSyncFromAnaf"
            />
          </div>
        </template>
      </UModal>

      <!-- Upload XML Slideover -->
      <USlideover v-model:open="uploadOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('declarations.uploadTitle') }}</h3>
        </template>
        <template #body>
          <div class="space-y-6">
            <!-- Drop zone -->
            <div
              class="border-2 border-dashed border-default rounded-lg p-6 text-center cursor-pointer hover:border-primary transition-colors"
              @drop="onUploadDrop"
              @dragover="onUploadDragOver"
              @click="($refs.uploadFileInput as HTMLInputElement)?.click()"
            >
              <UIcon name="i-lucide-upload" class="text-2xl text-dimmed mb-2" />
              <p class="text-sm text-muted">{{ $t('declarations.dropZone') }}</p>
              <input
                ref="uploadFileInput"
                type="file"
                accept=".xml,.pdf"
                multiple
                class="hidden"
                @change="onUploadFileChange"
              >
            </div>

            <!-- File list -->
            <div v-if="uploadFiles.length" class="space-y-2">
              <div v-for="(file, i) in uploadFiles" :key="i" class="flex items-center justify-between p-2 rounded-lg bg-elevated">
                <div class="flex items-center gap-2">
                  <UIcon :name="file.name.toLowerCase().endsWith('.pdf') ? 'i-lucide-file-text' : 'i-lucide-file-code'" class="text-muted" />
                  <span class="text-sm">{{ file.name }}</span>
                  <span class="text-xs text-dimmed">({{ (file.size / 1024).toFixed(1) }} KB)</span>
                </div>
                <UButton icon="i-lucide-x" variant="ghost" color="error" size="xs" @click="removeUploadFile(i)" />
              </div>
            </div>

            <!-- Upload button -->
            <UButton
              v-if="uploadFiles.length"
              :label="$t('declarations.uploadAll', { count: uploadFiles.length })"
              icon="i-lucide-upload"
              color="primary"
              :loading="uploading"
              block
              @click="uploadAll"
            />

            <!-- Results -->
            <div v-if="uploadResults.length" class="space-y-2">
              <div v-for="(r, i) in uploadResults" :key="i" class="flex items-center justify-between p-2 rounded-lg" :class="r.success ? 'bg-green-50 dark:bg-green-900/20' : 'bg-red-50 dark:bg-red-900/20'">
                <span class="text-sm">{{ r.file }}</span>
                <div class="flex items-center gap-2">
                  <UBadge v-if="r.success" color="success" variant="subtle" size="xs">OK</UBadge>
                  <UBadge v-else color="error" variant="subtle" size="xs">{{ r.error }}</UBadge>
                  <UButton v-if="r.success" icon="i-lucide-eye" variant="ghost" size="xs" :to="`/declarations/${r.id}`" @click="uploadOpen = false" />
                </div>
              </div>
            </div>
          </div>
        </template>
      </USlideover>

      <!-- Agent Bulk Submit Modal -->
      <UModal v-model:open="agentBulkModalOpen" :close="false">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('declarations.bulkAgentSubmit') }}</h3>
        </template>
        <template #body>
          <div class="space-y-4 p-4">
            <!-- No certificate configured -->
            <template v-if="agentBulkState === 'no-cert'">
              <div class="flex flex-col items-center gap-3 py-4">
                <UIcon name="i-lucide-key-round" class="text-3xl text-warning" />
                <p class="text-sm font-medium">{{ $t('declarations.agentNoCertConfigured') }}</p>
                <p class="text-sm text-muted text-center">{{ $t('declarations.agentConfigureFirstHint') }}</p>
                <UButton
                  :label="$t('declarations.agentConfigureFirst')"
                  icon="i-lucide-settings"
                  variant="outline"
                  :to="`/companies/${companyStore.currentCompanyId}/anaf`"
                  @click="agentBulkModalOpen = false"
                />
              </div>
            </template>

            <!-- Agent not running -->
            <template v-else-if="agentBulkState === 'no-agent' || agentBulkState === 'starting'">
              <div class="flex flex-col items-center gap-3 py-4">
                <UIcon name="i-lucide-wifi-off" class="text-3xl text-warning" />
                <p class="text-sm font-medium">{{ $t('declarations.bulkAgentNotRunning') }}</p>
                <p class="text-sm text-muted text-center">{{ $t('declarations.bulkAgentStartHint') }}</p>
                <UButton
                  v-if="agentBulkState === 'starting'"
                  :label="$t('common.loading')"
                  loading
                  variant="outline"
                  disabled
                />
                <div v-else class="flex gap-2">
                  <UButton
                    :label="$t('declarations.agentConfigureFirst')"
                    icon="i-lucide-settings"
                    variant="outline"
                    :to="`/companies/${companyStore.currentCompanyId}/anaf`"
                    @click="agentBulkModalOpen = false"
                  />
                </div>
              </div>
            </template>

            <!-- Active phases: preparing / signing / submitting -->
            <template v-else-if="['preparing', 'signing', 'submitting'].includes(agentBulkState)">
              <div class="flex flex-col gap-4 py-4">
                <!-- Phase steps -->
                <div class="flex items-center gap-3">
                  <div class="flex items-center justify-center size-7 rounded-full" :class="agentBulkState === 'preparing' ? 'bg-primary text-white' : 'bg-success text-white'">
                    <UIcon v-if="agentBulkState === 'preparing'" name="i-lucide-loader" class="size-4 animate-spin" />
                    <UIcon v-else name="i-lucide-check" class="size-4" />
                  </div>
                  <span class="text-sm" :class="agentBulkState === 'preparing' ? 'font-medium' : 'text-muted'">{{ $t('declarations.bulkAgentPreparing') }}</span>
                </div>

                <div class="flex items-center gap-3">
                  <div class="flex items-center justify-center size-7 rounded-full" :class="agentBulkState === 'signing' ? 'bg-primary text-white' : agentBulkState === 'submitting' ? 'bg-success text-white' : 'bg-gray-200 dark:bg-gray-700 text-muted'">
                    <UIcon v-if="agentBulkState === 'signing'" name="i-lucide-loader" class="size-4 animate-spin" />
                    <UIcon v-else-if="agentBulkState === 'submitting'" name="i-lucide-check" class="size-4" />
                    <span v-else class="text-xs font-medium">2</span>
                  </div>
                  <div class="flex-1">
                    <span class="text-sm" :class="agentBulkState === 'signing' ? 'font-medium' : 'text-muted'">
                      <template v-if="agentBulkState === 'signing'">
                        {{ $t('declarations.bulkAgentSigning', { current: agentBulkCurrent, total: agentBulkTotal }) }}
                      </template>
                      <template v-else>{{ $t('declarations.bulkAgentSignPhase') }}</template>
                    </span>
                    <div v-if="agentBulkState === 'signing'" class="w-full bg-gray-200 dark:bg-gray-700 rounded-full h-1.5 mt-1.5">
                      <div
                        class="bg-primary h-1.5 rounded-full transition-all duration-300"
                        :style="{ width: agentBulkTotal ? `${(agentBulkCurrent / agentBulkTotal) * 100}%` : '0%' }"
                      />
                    </div>
                  </div>
                </div>

                <div class="flex items-center gap-3">
                  <div class="flex items-center justify-center size-7 rounded-full" :class="agentBulkState === 'submitting' ? 'bg-primary text-white' : 'bg-gray-200 dark:bg-gray-700 text-muted'">
                    <UIcon v-if="agentBulkState === 'submitting'" name="i-lucide-loader" class="size-4 animate-spin" />
                    <span v-else class="text-xs font-medium">3</span>
                  </div>
                  <span class="text-sm" :class="agentBulkState === 'submitting' ? 'font-medium' : 'text-muted'">{{ $t('declarations.bulkAgentSubmitPhase') }}</span>
                </div>

                <!-- PIN hint during signing -->
                <p v-if="agentBulkState === 'signing' && agentBulkCurrent <= 1" class="text-xs text-muted text-center mt-2">
                  {{ $t('declarations.bulkAgentPinHint') }}
                </p>
              </div>
            </template>

            <!-- Done -->
            <template v-else-if="agentBulkState === 'done'">
              <div class="flex flex-col items-center gap-3 py-4">
                <UIcon
                  :name="agentBulkErrors.length ? 'i-lucide-alert-triangle' : 'i-lucide-check-circle'"
                  :class="agentBulkErrors.length ? 'text-3xl text-warning' : 'text-3xl text-success'"
                />
                <p v-if="!agentBulkErrors.length" class="text-sm font-medium">
                  {{ $t('declarations.bulkAgentSuccess', { count: agentBulkProcessed }) }}
                </p>
                <p v-else class="text-sm font-medium">
                  {{ $t('declarations.bulkAgentPartialError', { success: agentBulkProcessed, failed: agentBulkErrors.length }) }}
                </p>
                <!-- Error list -->
                <div v-if="agentBulkErrors.length" class="w-full max-h-40 overflow-y-auto space-y-1">
                  <div v-for="(err, i) in agentBulkErrors" :key="i" class="text-xs text-error bg-error/10 rounded px-2 py-1">
                    {{ err.error }}
                  </div>
                </div>
              </div>
            </template>
          </div>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton
              v-if="agentBulkState === 'done' && agentBulkRetryableIds.length > 0"
              :label="$t('declarations.bulkAgentRetry', { count: agentBulkRetryableIds.length })"
              icon="i-lucide-refresh-cw"
              color="warning"
              @click="handleBulkAgentRetry"
            />
            <UButton
              :label="['done', 'no-cert', 'no-agent'].includes(agentBulkState) ? $t('common.close') : $t('common.cancel')"
              variant="outline"
              :disabled="['preparing', 'signing', 'submitting'].includes(agentBulkState)"
              @click="closeAgentBulkModal"
            />
          </div>
        </template>
      </UModal>

      <!-- Create Declaration Slideover -->
      <USlideover v-model:open="createOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('declarations.createTitle') }}</h3>
        </template>
        <template #body>
          <form class="space-y-4" @submit.prevent="onCreate">
            <UFormField :label="$t('declarations.type')">
              <USelectMenu
                v-model="createForm.type"
                :items="createTypeOptions"
                value-key="value"
              />
            </UFormField>

            <UFormField v-if="createNeedsPeriodType" :label="$t('declarations.periodType')" :hint="$t('declarations.overview.periodTypeHint')">
              <USelectMenu
                v-model="createForm.periodType"
                :items="periodTypeOptions"
                value-key="value"
              />
            </UFormField>

            <div class="grid grid-cols-2 gap-4">
              <UFormField :label="$t('declarations.year')">
                <USelectMenu
                  v-model="createForm.year"
                  :items="yearOptions"
                  value-key="value"
                />
              </UFormField>

              <UFormField v-if="createIsQuarterly" :label="$t('declarations.overview.quarter')">
                <USelectMenu
                  v-model="createForm.month"
                  :items="quarterOptions"
                  value-key="value"
                />
              </UFormField>
              <UFormField v-else :label="$t('declarations.month')">
                <USelectMenu
                  v-model="createForm.month"
                  :items="monthOptions"
                  value-key="value"
                />
              </UFormField>
            </div>

            <UButton
              type="submit"
              :label="$t('declarations.createAndPopulate')"
              icon="i-lucide-plus"
              color="primary"
              :loading="submitting"
              block
            />
          </form>
        </template>
      </USlideover>
    </template>
  </UDashboardPanel>
</template>
