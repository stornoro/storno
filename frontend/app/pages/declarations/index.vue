<script setup lang="ts">
import { DeclarationStatusColor, DeclarationTypeLabel } from '~/types/enums'
import type { DeclarationType, DeclarationStatus } from '~/types/enums'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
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

onMounted(() => {
  store.fetchFormVersions()
  store.fetchDeclarations()
  // /declarations?create=d300&year=2026&month=9&periodType=monthly — from the fiscal calendar
  const create = route.query.create
  if (typeof create === 'string' && createTypeOptions.flat().some(o => o.value === create)) {
    createForm.type = create
    if (typeof route.query.year === 'string' && Number(route.query.year) > 2000) createForm.year = Number(route.query.year)
    if (typeof route.query.month === 'string' && Number(route.query.month) >= 1 && Number(route.query.month) <= 12) createForm.month = Number(route.query.month)
    if (route.query.periodType === 'quarterly' || route.query.periodType === 'monthly') createForm.periodType = route.query.periodType
    createOpen.value = true
  }
})

watch([() => store.filters, () => store.page], () => {
  store.fetchDeclarations()
}, { deep: true })

// ── Selection ──────────────────────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(
  computed(() => store.items),
)
// ── Agent Bulk Submit ─────────────────────────────────────────────
const companyStore = useCompanyStore()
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
    clearSelection()
    store.fetchDeclarations()
  }
}

onMounted(() => {
  checkAgent()
})

// ── Bulk Validate ────────────────────────────────────────────────────
const bulkValidating = ref(false)

const hasSelectedDrafts = computed(() =>
  store.items.some((d: any) => selectedIds.value.includes(d.id) && d.status === 'draft'),
)

const hasSelectedSubmittable = computed(() =>
  store.items.some((d: any) => selectedIds.value.includes(d.id) && ['draft', 'validated', 'queued', 'error'].includes(d.status)),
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
    clearSelection()
    store.fetchDeclarations()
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
    clearSelection()
    store.fetchDeclarations()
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
const prevMonth = now.getMonth()
const defaultYear = prevMonth === 0 ? now.getFullYear() - 1 : now.getFullYear()
const defaultMonth = prevMonth === 0 ? 12 : prevMonth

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

// SAF-T follows the VAT period of the company (quarterly when it is not registered for VAT),
// so the period selector is offered for it and preselected from the company settings.
const periodTypeOptions = computed(() => [
  { label: $t('declarations.periodTypes.monthly'), value: 'monthly' },
  { label: $t('declarations.periodTypes.quarterly'), value: 'quarterly' },
])

const createNeedsPeriodType = computed(() => createForm.type === 'd406')

watch(() => createForm.type, (type) => {
  if (type !== 'd406') return
  const company = companyStore.currentCompany
  createForm.periodType = company?.vatPayer === false ? 'quarterly' : (company?.vatPeriod ?? 'monthly')
})

async function onCreate() {
  submitting.value = true
  try {
    const declaration = await store.createDeclaration({
      type: createForm.type,
      year: createForm.year,
      month: createForm.month,
      periodType: createForm.periodType,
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
const syncPopoverOpen = ref(false)
const syncYear = ref(new Date().getFullYear())

async function handleRefreshStatuses() {
  if (!requireAgentConfig()) return
  refreshing.value = true
  try {
    const stats = await refreshStatusesViaAgent(savedCertId.value!)
    const msg = `${stats.accepted} accepted, ${stats.rejected} rejected`
    toast.add({ title: $t('declarations.refreshSuccess') + ` (${msg})`, color: 'success' })
    store.fetchDeclarations()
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
    syncPopoverOpen.value = false
    store.fetchDeclarations()
  } catch (e: any) {
    const d = describeAgentError(e, $t('declarations.syncError'))
    toast.add({ title: d.title, description: d.description, color: 'error' })
  } finally {
    syncing.value = false
  }
}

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
    store.fetchDeclarations()
  }
}

function resetUpload() {
  uploadFiles.value = []
  uploadResults.value = []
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

const typeOptions = [
  { label: 'D394', value: 'd394' },
  { label: 'D300', value: 'd300' },
  { label: 'D390', value: 'd390' },
  { label: 'D392', value: 'd392' },
  { label: 'D393', value: 'd393' },
  { label: 'D100', value: 'd100' },
  { label: 'D101', value: 'd101' },
  { label: 'D106', value: 'd106' },
  { label: 'D112', value: 'd112' },
  { label: 'D120', value: 'd120' },
  { label: 'D130', value: 'd130' },
  { label: 'D180', value: 'd180' },
  { label: 'D205', value: 'd205' },
  { label: 'D208', value: 'd208' },
  { label: 'D212', value: 'd212' },
  { label: 'D301', value: 'd301' },
  { label: 'D311', value: 'd311' },
  { label: 'D398', value: 'd398' },
  { label: 'D406', value: 'd406' },
]

const statusOptions = [
  { label: $t('declarations.statuses.draft'), value: 'draft' },
  { label: $t('declarations.statuses.validated'), value: 'validated' },
  { label: $t('declarations.statuses.queued'), value: 'queued' },
  { label: $t('declarations.statuses.submitted'), value: 'submitted' },
  { label: $t('declarations.statuses.processing'), value: 'processing' },
  { label: $t('declarations.statuses.accepted'), value: 'accepted' },
  { label: $t('declarations.statuses.rejected'), value: 'rejected' },
  { label: $t('declarations.statuses.error'), value: 'error' },
]

const tableColumns = [
  { id: 'select', header: '', accessorKey: 'id', size: 40 },
  { accessorKey: 'registrationNumber', header: $t('declarations.registrationNumber') },
  { accessorKey: 'type', header: $t('declarations.type') },
  { accessorKey: 'period', header: $t('declarations.period') },
  { accessorKey: 'status', header: $t('declarations.status') },
  { accessorKey: 'submittedAt', header: $t('declarations.submittedAt') },
  { accessorKey: 'actions', header: '' },
]

const tableData = computed(() =>
  store.items.map((d: any) => ({
    ...d,
    period: `${d.year}-${String(d.month).padStart(2, '0')}`,
    registrationNumber: d.metadata?.registrationNumber ?? null,
  }))
)

function onRowClick(_e: Event, row: any) {
  router.push(`/declarations/${row.original.id}`)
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
            :label="$t('declarations.refreshStatuses')"
            icon="i-lucide-refresh-cw"
            variant="outline"
            :loading="refreshing"
            @click="handleRefreshStatuses"
          />
          <UPopover v-if="can(P.DECLARATION_SUBMIT)" v-model:open="syncPopoverOpen">
            <UButton
              :label="$t('declarations.syncFromAnaf')"
              icon="i-lucide-cloud-download"
              variant="outline"
              :loading="syncing"
            />
            <template #content>
              <div class="p-4 space-y-3 w-56">
                <UFormField :label="$t('declarations.selectYear')">
                  <USelectMenu
                    v-model="syncYear"
                    :items="yearOptions"
                    value-key="value"
                  />
                </UFormField>
                <UButton
                  :label="$t('declarations.syncFromAnaf')"
                  icon="i-lucide-cloud-download"
                  color="primary"
                  :loading="syncing"
                  block
                  @click="handleSyncFromAnaf"
                />
              </div>
            </template>
          </UPopover>
          <UButton
            v-if="can(P.DECLARATION_SUBMIT)"
            :label="$t('declarations.uploadXml')"
            icon="i-lucide-upload"
            variant="outline"
            @click="uploadOpen = true; resetUpload()"
          />
          <UButton
            v-if="can(P.DECLARATION_SUBMIT)"
            :label="$t('declarations.create')"
            icon="i-lucide-plus"
            @click="createOpen = true"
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

      <!-- Filters -->
      <div class="flex flex-wrap items-center gap-1.5">
        <USelectMenu
          v-model="(store.filters.type as any)"
          :items="typeOptions"
          value-key="value"
          :placeholder="$t('declarations.filterType')"
          class="w-32"
          nullable
        />
        <USelectMenu
          v-model="(store.filters.status as any)"
          :items="statusOptions"
          value-key="value"
          :placeholder="$t('declarations.filterStatus')"
          class="w-40"
          nullable
        />
        <USelectMenu
          v-model="(store.filters.year as any)"
          :items="yearOptions"
          value-key="value"
          :placeholder="$t('declarations.filterYear')"
          class="w-28"
          nullable
        />
        <USelectMenu
          v-model="(store.filters.month as any)"
          :items="monthOptions"
          value-key="value"
          :placeholder="$t('declarations.filterMonth')"
          class="w-24"
          nullable
        />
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

      <!-- Table -->
      <UTable
        v-if="!store.isEmpty"
        :data="tableData"
        :columns="tableColumns"
        :loading="store.loading"
        class="shrink-0"
        :ui="{
          base: 'table-fixed',
          thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
          tbody: '[&>tr]:last:[&>td]:border-b-0',
          th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
          td: 'border-b border-default',
        }"
        @select="onRowClick"
      >
        <template #select-header>
          <input v-model="allSelected" type="checkbox" class="accent-primary">
        </template>
        <template #select-cell="{ row }">
          <input
            :checked="isSelected(row.original.id)"
            type="checkbox"
            class="accent-primary"
            @click.stop
            @change="toggle(row.original.id)"
          >
        </template>

        <template #registrationNumber-cell="{ row }">
          <span v-if="row.original.registrationNumber" class="text-sm font-mono truncate max-w-48 block">{{ row.original.registrationNumber }}</span>
          <span v-else class="text-sm text-dimmed">—</span>
        </template>

        <template #type-cell="{ row }">
          <span class="font-mono font-medium">{{ row.original.type.toUpperCase() }}</span>
        </template>

        <template #status-cell="{ row }">
          <UBadge :color="(DeclarationStatusColor[row.original.status as DeclarationStatus] ?? 'neutral') as any" variant="subtle" size="xs">
            {{ $t(`declarations.statuses.${row.original.status}`) }}
          </UBadge>
        </template>

        <template #submittedAt-cell="{ row }">
          <span v-if="row.original.submittedAt" class="text-sm text-muted">
            {{ row.original.submittedAt }}
          </span>
          <span v-else class="text-sm text-dimmed">—</span>
        </template>

        <template #actions-cell="{ row }">
          <UButton
            variant="ghost"
            icon="i-lucide-eye"
            size="xs"
            :to="`/declarations/${row.original.id}`"
          />
        </template>
      </UTable>

      <!-- Empty State -->
      <UEmpty v-if="!store.loading && store.isEmpty" icon="i-lucide-file-text" :title="$t('declarations.empty')">
        <UButton v-if="can(P.DECLARATION_SUBMIT)" :label="$t('declarations.create')" icon="i-lucide-plus" @click="createOpen = true" />
      </UEmpty>

      <!-- Pagination -->
      <div v-if="store.totalPages > 1" class="flex items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
        <span class="text-sm text-muted">
          {{ $t('common.showing') }} {{ store.items.length }} {{ $t('common.of') }} {{ store.total }}
        </span>
        <UPagination v-model:page="store.page" :total="store.total" :items-per-page="store.limit" />
      </div>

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

            <UFormField v-if="createNeedsPeriodType" :label="$t('declarations.periodType')" :hint="$t('declarations.periodTypeHint')">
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

              <UFormField :label="$t('declarations.month')">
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
