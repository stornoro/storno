<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'permissions'] })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('importExport.title') })

const importStore = useImportStore()
const companyStore = useCompanyStore()
const toast = useToast()

const wizardOpen = ref(false)
const wizardImportType = ref<string | undefined>(undefined)
const wizardSource = ref<string | undefined>(undefined)

// Shown right after the first company is created (?onboarding=1)
const route = useRoute()
const router = useRouter()
const { can } = usePermissions()
const showOnboardingBanner = ref(route.query.onboarding === '1')

type Tab = 'import' | 'export' | 'history'
const tabs = computed(() => [
  { value: 'import', label: $t('importExport.tabImport'), icon: 'i-lucide-upload' },
  { value: 'export', label: $t('importExport.tabExport'), icon: 'i-lucide-download' },
  { value: 'history', label: $t('importExport.tabHistory'), icon: 'i-lucide-history' },
])
const activeTab = computed<Tab>({
  get: () => (tabs.value.find(t => t.value === String(route.query.tab ?? ''))?.value ?? 'import') as Tab,
  set: (val) => { router.replace({ query: { ...route.query, tab: val } }) },
})

function startOnboardingImport() {
  showOnboardingBanner.value = false
  wizardImportType.value = 'clients'
  wizardOpen.value = true
}

// Migration steps configuration
const migrationSteps = [
  {
    key: 'clients',
    title: $t('importExport.stepImportClients'),
    description: $t('importExport.stepImportClientsDesc'),
    icon: 'i-lucide-users',
    importType: 'clients',
  },
  {
    key: 'products',
    title: $t('importExport.stepImportProducts'),
    description: $t('importExport.stepImportProductsDesc'),
    icon: 'i-lucide-package',
    importType: 'products',
  },
  {
    key: 'invoices',
    title: $t('importExport.stepImportInvoices'),
    description: $t('importExport.stepImportInvoicesDesc'),
    icon: 'i-lucide-file-text',
    importType: 'invoices_issued',
  },
  {
    key: 'recurring_invoices',
    title: $t('importExport.stepImportRecurringInvoices'),
    description: $t('importExport.stepImportRecurringInvoicesDesc'),
    icon: 'i-lucide-repeat',
    importType: 'recurring_invoices',
  },
]

function openWizardForStep(importType: string) {
  wizardImportType.value = importType
  wizardSource.value = undefined
  wizardOpen.value = true
}

function openWizardGeneric() {
  wizardImportType.value = undefined
  wizardSource.value = undefined
  wizardOpen.value = true
}

// Sales that arrive as a platform statement, a shop export or a cash register file
const salesSources = computed(() => [
  { key: 'uber', importType: 'platform_sales', label: 'Uber', icon: 'i-lucide-car' },
  { key: 'bolt', importType: 'platform_sales', label: 'Bolt', icon: 'i-lucide-car' },
  { key: 'glovo', importType: 'platform_sales', label: 'Glovo', icon: 'i-lucide-bike' },
  { key: 'tazz', importType: 'platform_sales', label: 'Tazz', icon: 'i-lucide-bike' },
  { key: 'woocommerce', importType: 'invoices_issued', label: 'WooCommerce', icon: 'i-lucide-shopping-cart' },
  { key: 'prestashop', importType: 'invoices_issued', label: 'PrestaShop', icon: 'i-lucide-shopping-bag' },
  { key: 'cash_register', importType: 'receipts', label: $t('importExport.sourceCashRegister'), icon: 'i-lucide-printer' },
])

function openWizardForSource(source: string, importType: string) {
  wizardImportType.value = importType
  wizardSource.value = source
  wizardOpen.value = true
}

const historyColumns = computed(() => [
  { accessorKey: 'createdAt', header: $t('importExport.colDate') },
  { accessorKey: 'source', header: $t('importExport.colSource') },
  { accessorKey: 'importType', header: $t('importExport.colType') },
  { accessorKey: 'originalFilename', header: $t('importExport.colFile') },
  { accessorKey: 'status', header: $t('importExport.colStatus') },
  { accessorKey: 'stats', header: $t('importExport.colResult') },
  { accessorKey: 'actions', header: '' },
])

const sourceLabels = computed<Record<string, string>>(() => ({
  smartbill: 'SmartBill',
  saga: 'SAGA',
  oblio: 'Oblio',
  fgo: 'FGO',
  facturis_online: 'FacturisOnline',
  easybill: 'EasyBill',
  ciel: 'Ciel',
  factureaza: 'Factureaza',
  facturare_pro: 'FacturarePro',
  icefact: 'IceFact',
  bolt: 'Bolt',
  facturis: 'Facturis',
  emag: 'eMag',
  uber: 'Uber',
  glovo: 'Glovo',
  tazz: 'Tazz',
  woocommerce: 'WooCommerce',
  prestashop: 'PrestaShop',
  cash_register: $t('importExport.historySourceCashRegister'),
  efactura: 'XML e-Factura',
  generic: $t('importExport.historySourceGeneric'),
}))

const importTypeLabels = computed<Record<string, string>>(() => ({
  clients: $t('importExport.importTypeClients'),
  products: $t('importExport.importTypeProducts'),
  invoices_issued: $t('importExport.importTypeInvoicesIssued'),
  invoices_received: $t('importExport.importTypeInvoicesReceived'),
  recurring_invoices: $t('importExport.historyTypeRecurring'),
  platform_sales: $t('importExport.importTypePlatformSales'),
  receipts: $t('importExport.historyTypeReceipts'),
  payments: $t('importExport.historyTypePayments'),
}))

const statusColors: Record<string, string> = {
  pending: 'neutral',
  preview: 'info',
  mapping: 'info',
  processing: 'warning',
  completed: 'success',
  failed: 'error',
  cancelled: 'warning',
  reverted: 'neutral',
}

function formatDate(dateStr: string): string {
  if (!dateStr) return '-'
  return new Date(dateStr).toLocaleDateString(intlLocale, {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

function handleWizardComplete() {
  importStore.fetchHistory()
  subscribeImportProgress()
  toast.add({
    title: $t('importExport.completed'),
    color: 'success',
    icon: 'i-lucide-check-circle',
  })
}

const reverting = ref<string | null>(null)

async function handleRevert(jobId: string) {
  reverting.value = jobId
  await importStore.revertImport(jobId)
  reverting.value = null
}

// ── Accounting Export Modal ────────────────────────────────────────
const accountingExportOpen = ref(false)

// Export comes with Starter and up: on other plans the buttons open the upgrade modal.
const { canExport, upgradeOpen: exportUpgradeOpen, requireExport, handlePlanRefusal } = useExportGate()

function openAccountingExport() {
  if (requireExport()) accountingExportOpen.value = true
}

// ── e-Factura Export ──────────────────────────────────────────────
// Same period picker and default (last month) as the accounting export.
const {
  selectedPreset: efacturaPreset,
  customDateFrom: efacturaDateFrom,
  customDateTo: efacturaDateTo,
  presets: efacturaPresets,
  resolvedRange: efacturaRange,
  isCustom: efacturaIsCustom,
} = usePeriodSelector('lastMonth')
const efacturaRangeLabel = computed(() => {
  const { dateFrom, dateTo } = efacturaRange.value
  const show = (d: string) => d ? new Date(d).toLocaleDateString(intlLocale, { day: '2-digit', month: 'short', year: 'numeric' }) : '...'
  return `${$t('accountingExport.selectedRange')}: ${show(dateFrom)} - ${show(dateTo)}`
})
const efacturaExportingKey = ref<string | null>(null)

async function runEfacturaExport(direction: 'outgoing' | 'incoming') {
  if (!requireExport()) return
  const { dateFrom, dateTo } = efacturaRange.value
  if (!dateFrom || !dateTo || dateFrom > dateTo) {
    toast.add({ title: $t('accountingExport.efacturaTitle'), description: $t('accountingExport.invalidDateRange'), color: 'error' })
    return
  }
  const { apiFetch } = useApi()
  efacturaExportingKey.value = direction
  // The API answers with the ZIP, or with 202 and a JSON body when it builds a large one in the background.
  const meta = { status: 0, disposition: null as string | null }
  try {
    const blob = await apiFetch<Blob>('/v1/invoices/export/efactura-zip', {
      method: 'POST',
      body: { direction, dateFrom, dateTo },
      responseType: 'blob',
      onResponse({ response }) {
        meta.status = response.status
        meta.disposition = response.headers.get('content-disposition')
      },
    })
    if (meta.status === 202) {
      toast.add({ title: $t('invoices.exportZipStarted'), description: $t('invoices.exportZipStartedDescription'), color: 'info', icon: 'i-lucide-clock' })
      return
    }
    const label = direction === 'outgoing' ? 'clienti' : 'furnizori'
    downloadBlob(blob, filenameFromContentDisposition(meta.disposition, `efactura-${label}_${dateFrom}_${dateTo}.zip`))
  }
  catch (err: any) {
    if (handlePlanRefusal(err)) return
    // A blob response type also turns the error body into a Blob.
    const data = err?.data instanceof Blob ? await err.data.text().then((t: string) => { try { return JSON.parse(t) } catch { return null } }) : err?.data
    const key = data?.messageKey ? `backendMessages.${data.messageKey}` : null
    const msg = key && $t(key) !== key ? $t(key) : (data?.error ? translateApiError(data.error) : $t('importExport.exportError'))
    toast.add({ title: $t('accountingExport.efacturaTitle'), description: msg, color: 'error' })
  }
  finally {
    efacturaExportingKey.value = null
  }
}

// ── Individual Export ─────────────────────────────────────────────
interface ExportFormat {
  label: string
  url: string
  filename: () => string
}

interface ExportCategory {
  key: string
  label: string
  icon: string
  formats: ExportFormat[]
}

const today = () => new Date().toISOString().slice(0, 10)

// Period for the invoice, receipt and payment exports. Defaults to the current month;
// without it the backend would serialize the company's whole history in one response.
const fmtLocalDate = (date: Date) => `${date.getFullYear()}-${String(date.getMonth() + 1).padStart(2, '0')}-${String(date.getDate()).padStart(2, '0')}`
const exportDateFrom = ref(fmtLocalDate(new Date(new Date().getFullYear(), new Date().getMonth(), 1)))
const exportDateTo = ref(fmtLocalDate(new Date(new Date().getFullYear(), new Date().getMonth() + 1, 0)))
const DATED_EXPORT_CATEGORIES = ['invoices', 'receipts', 'payments']

const exportCategories = computed<ExportCategory[]>(() => [
  {
    key: 'clients',
    label: $t('importExport.exportClients'),
    icon: 'i-lucide-users',
    formats: [
      { label: 'CSV', url: '/v1/clients/export/csv', filename: () => `clienti-${today()}.csv` },
      { label: 'SAGA XML', url: '/v1/clients/export/saga-xml', filename: () => `CLI_${today()}.xml` },
    ],
  },
  {
    key: 'suppliers',
    label: $t('importExport.exportSuppliers'),
    icon: 'i-lucide-building-2',
    formats: [
      { label: 'CSV', url: '/v1/suppliers/export/csv', filename: () => `furnizori-${today()}.csv` },
      { label: 'SAGA XML', url: '/v1/suppliers/export/saga-xml', filename: () => `FRN_${today()}.xml` },
    ],
  },
  {
    key: 'products',
    label: $t('importExport.exportProducts'),
    icon: 'i-lucide-package',
    formats: [
      { label: 'CSV', url: '/v1/products/export/csv', filename: () => `produse-${today()}.csv` },
      { label: 'SAGA XML', url: '/v1/products/export/saga-xml', filename: () => `ART_${today()}.xml` },
    ],
  },
  {
    key: 'invoices',
    label: $t('importExport.exportInvoices'),
    icon: 'i-lucide-file-text',
    formats: [
      { label: 'CSV', url: '/v1/invoices/export/csv', filename: () => `facturi-${exportDateFrom.value}_${exportDateTo.value}.csv` },
      { label: 'SAGA XML', url: '/v1/invoices/export/saga-xml', filename: () => `FCT_${exportDateFrom.value}_${exportDateTo.value}.xml` },
    ],
  },
  {
    key: 'receipts',
    label: $t('importExport.exportReceipts'),
    icon: 'i-lucide-wallet',
    formats: [
      { label: 'SAGA XML', url: '/v1/invoices/export/receipts-saga-xml', filename: () => `INC_${exportDateFrom.value}_${exportDateTo.value}.xml` },
    ],
  },
  {
    key: 'payments',
    label: $t('importExport.exportPayments'),
    icon: 'i-lucide-banknote',
    formats: [
      { label: 'SAGA XML', url: '/v1/invoices/export/payments-saga-xml', filename: () => `PLT_${exportDateFrom.value}_${exportDateTo.value}.xml` },
    ],
  },
])

const exportingKey = ref<string | null>(null)

async function runExport(categoryKey: string, format: ExportFormat) {
  if (!requireExport()) return
  const { apiFetch } = useApi()
  const key = `${categoryKey}-${format.label}`
  const dated = DATED_EXPORT_CATEGORIES.includes(categoryKey)
  if (dated && (!exportDateFrom.value || !exportDateTo.value || exportDateFrom.value > exportDateTo.value)) {
    toast.add({ title: $t('importExport.exportTitle'), description: $t('importExport.exportPeriodInvalid'), color: 'error' })
    return
  }
  exportingKey.value = key
  try {
    const blob = await apiFetch<Blob>(format.url, {
      method: 'GET',
      responseType: 'blob',
      query: dated ? { dateFrom: exportDateFrom.value, dateTo: exportDateTo.value } : undefined,
    })
    downloadBlob(blob, format.filename())
  }
  catch (err: any) {
    if (handlePlanRefusal(err)) return
    toast.add({ title: $t('importExport.exportTitle'), description: $t('importExport.exportError'), color: 'error' })
  }
  finally {
    exportingKey.value = null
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

// Real-time progress for import history table
const progressMap = ref<Record<string, { processed: number; totalRows: number; created: number; updated: number; skipped: number; errors: number }>>({})
let importChannel: string | null = null

function subscribeImportProgress() {
  if (importChannel) {
    const { unsubscribe } = useCentrifugo()
    unsubscribe(importChannel)
  }
  if (!companyStore.currentCompanyId) return

  const { subscribe } = useCentrifugo()
  const channel = `import:company_${companyStore.currentCompanyId}`
  importChannel = channel

  subscribe(channel, (data: any) => {
    if (data?.type !== 'import_progress') return
    const jobId = data.jobId

    // Only accept progress if it moves forward (ignore out-of-order messages)
    const prev = progressMap.value[jobId]
    const processed = data.processed ?? 0
    if (prev && processed < prev.processed) return

    progressMap.value[jobId] = {
      processed,
      totalRows: data.totalRows ?? 0,
      created: data.created ?? 0,
      updated: data.updated ?? 0,
      skipped: data.skipped ?? 0,
      errors: data.errors ?? 0,
    }

    // Update job status in history list
    const job = importStore.history.find(j => j.id === jobId)
    if (job) {
      job.status = data.status
      if (data.status === 'completed' || data.status === 'cancelled' || data.status === 'failed') {
        job.createdCount = data.created
        job.updatedCount = data.updated
        job.skippedCount = data.skipped
        job.errorCount = data.errors
        delete progressMap.value[jobId]
      }
    }
  })
}

function progressPercent(jobId: string): number {
  const p = progressMap.value[jobId]
  if (!p || p.totalRows === 0) return 0
  return Math.min(Math.round((p.processed / p.totalRows) * 100), 100)
}

watch(() => companyStore.currentCompanyId, () => {
  importStore.fetchHistory()
  subscribeImportProgress()
})

onMounted(() => {
  importStore.fetchHistory()
  subscribeImportProgress()
})

onUnmounted(() => {
  if (importChannel) {
    const { unsubscribe } = useCentrifugo()
    unsubscribe(importChannel)
    importChannel = null
  }
})
</script>


<template>
  <div>
    <SettingsPageHeader>
      <UButton
        :label="$t('importExport.startImport')"
        icon="i-lucide-upload"
        @click="openWizardGeneric"
      />
    </SettingsPageHeader>

    <UTabs
      v-model="activeTab"
      :items="tabs"
      variant="link"
      :content="false"
      class="mb-6"
    />

    <!-- Import -->
    <div v-if="activeTab === 'import'" class="space-y-6">
      <!-- Onboarding: migration first, empty dashboard never -->
      <UAlert
        v-if="showOnboardingBanner"
        color="primary"
        variant="soft"
        icon="i-lucide-import"
        :title="$t('importExport.onboardingBannerTitle')"
        :description="$t('importExport.onboardingBannerDescription')"
        :actions="[
          { label: $t('importExport.onboardingBannerStart'), color: 'primary', variant: 'solid', icon: 'i-lucide-upload', onClick: startOnboardingImport },
          { label: $t('importExport.onboardingBannerSkip'), color: 'neutral', variant: 'ghost', to: '/dashboard' },
        ]"
      />

      <div>
        <SettingsSection
          :title="$t('importExport.migrationTitle')"
          :description="$t('importExport.migrationDescription')"
        >
          <SettingsCard rows>
            <div
              v-for="(step, index) in migrationSteps"
              :key="step.key"
              class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3.5"
            >
              <div class="flex min-w-0 items-center gap-3">
                <span class="flex size-7 shrink-0 items-center justify-center rounded-full bg-primary/10 text-[13px] font-semibold text-primary">{{ index + 1 }}</span>
                <div class="min-w-0">
                  <p class="text-sm font-semibold text-highlighted">{{ step.title }}</p>
                  <p class="text-[13px] text-muted">{{ step.description }}</p>
                </div>
              </div>
              <UButton
                :label="$t('importExport.importAction')"
                icon="i-lucide-upload"
                size="sm"
                @click="openWizardForStep(step.importType)"
              />
            </div>
          </SettingsCard>
          <p class="text-[13px] text-muted">{{ $t('importExport.migrationNote') }}</p>
        </SettingsSection>

        <SettingsSection
          :title="$t('importExport.salesImportsTitle')"
          :description="$t('importExport.salesImportsDescription')"
        >
          <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <button
              v-for="src in salesSources"
              :key="src.key"
              type="button"
              class="flex items-start gap-3 rounded-lg border border-default bg-default p-3.5 text-left transition-colors hover:bg-elevated/50"
              @click="openWizardForSource(src.key, src.importType)"
            >
              <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
                <UIcon :name="src.icon" class="size-4.5" />
              </span>
              <span class="min-w-0 flex-1">
                <span class="block text-sm font-semibold text-highlighted">{{ src.label }}</span>
                <span class="block text-[13px] text-muted">{{ $t(`importExport.sourceInstructions.${src.key}`) }}</span>
              </span>
            </button>
          </div>
        </SettingsSection>

        <SettingsSection
          :title="$t('borderou.sectionTitle')"
          :description="$t('borderou.sectionDescription')"
        >
          <SettingsCard rows>
            <SettingsRow
              :title="$t('importExport.collectionsRowTitle')"
              :description="$t('importExport.collectionsRowDescription')"
              icon="i-lucide-download"
            >
              <UButton
                :label="$t('importExport.collectionsRowButton')"
                trailing-icon="i-lucide-chevron-right"
                color="neutral"
                variant="outline"
                to="/settings/collections"
              />
            </SettingsRow>
          </SettingsCard>
        </SettingsSection>
      </div>
    </div>

    <!-- Export -->
    <div v-else-if="activeTab === 'export'">
      <UAlert
        v-if="!canExport"
        class="mb-6"
        color="warning"
        variant="subtle"
        icon="i-lucide-lock"
        :title="$t('importExport.exportPlanLockedTitle')"
        :description="$t('importExport.exportPlanLockedDescription')"
        :actions="[{ label: $t('upgrade.seePlans'), icon: 'i-lucide-sparkles', to: '/settings/billing' }]"
      />
      <SettingsSection
        :title="$t('accountingExport.title')"
        :description="$t('accountingExport.description')"
      >
        <SettingsCard rows>
          <SettingsRow
            :title="$t('accountingExport.title')"
            icon="i-lucide-file-archive"
          >
            <UButton
              :label="$t('accountingExport.exportButton')"
              icon="i-lucide-download"
              type="button"
              @click="openAccountingExport"
            />
          </SettingsRow>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection
        :title="$t('accountingExport.efacturaTitle')"
        :description="$t('accountingExport.efacturaDescription')"
      >
        <SettingsCard rows>
          <SettingsRow :title="$t('accountingExport.intervalLabel')" :description="efacturaRangeLabel" icon="i-lucide-calendar">
            <div class="flex flex-wrap items-center justify-end gap-2">
              <USelectMenu v-model="efacturaPreset" :items="efacturaPresets" value-key="value" size="sm" class="w-44" />
              <template v-if="efacturaIsCustom">
                <UInput v-model="efacturaDateFrom" type="date" size="sm" class="w-36" :aria-label="$t('period.dateFrom')" />
                <UInput v-model="efacturaDateTo" type="date" size="sm" class="w-36" :aria-label="$t('period.dateTo')" />
              </template>
            </div>
          </SettingsRow>
          <SettingsRow :title="$t('accountingExport.efacturaClientsLabel')" icon="i-lucide-send">
            <UButton
              :label="$t('accountingExport.efacturaExport')"
              icon="i-lucide-download"
              size="sm"
              color="neutral"
              variant="outline"
              :loading="efacturaExportingKey === 'outgoing'"
              type="button"
              @click="runEfacturaExport('outgoing')"
            />
          </SettingsRow>
          <SettingsRow :title="$t('accountingExport.efacturaSuppliersLabel')" icon="i-lucide-inbox">
            <UButton
              :label="$t('accountingExport.efacturaExport')"
              icon="i-lucide-download"
              size="sm"
              color="neutral"
              variant="outline"
              :loading="efacturaExportingKey === 'incoming'"
              type="button"
              @click="runEfacturaExport('incoming')"
            />
          </SettingsRow>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection
        :title="$t('importExport.exportTitle')"
        :description="$t('importExport.exportDescription')"
      >
        <div class="flex flex-wrap items-end gap-3">
          <UFormField :label="$t('importExport.exportPeriodFrom')" size="sm">
            <UInput v-model="exportDateFrom" type="date" size="sm" />
          </UFormField>
          <UFormField :label="$t('importExport.exportPeriodTo')" size="sm">
            <UInput v-model="exportDateTo" type="date" size="sm" />
          </UFormField>
          <p class="pb-2 text-xs text-muted">{{ $t('importExport.exportPeriodHint') }}</p>
        </div>
        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div
            v-for="category in exportCategories"
            :key="category.key"
            class="flex items-center gap-3 rounded-lg border border-default bg-default p-3.5"
          >
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
              <UIcon :name="category.icon" class="size-4.5" />
            </span>
            <div class="min-w-0 flex-1">
              <p class="text-sm font-semibold text-highlighted">{{ category.label }}</p>
              <div class="mt-1.5 flex flex-wrap gap-1.5">
                <UButton
                  v-for="format in category.formats"
                  :key="format.label"
                  :label="format.label"
                  icon="i-lucide-download"
                  size="xs"
                  color="neutral"
                  variant="outline"
                  :loading="exportingKey === `${category.key}-${format.label}`"
                  @click="runExport(category.key, format)"
                />
              </div>
            </div>
          </div>
        </div>
      </SettingsSection>

      <SettingsSection
        v-if="can(P.BACKUP_MANAGE)"
        :title="$t('backup.title')"
        :description="$t('importExport.backupRowDescription')"
      >
        <SettingsCard rows>
          <SettingsRow
            :title="$t('importExport.backupRowTitle')"
            icon="i-lucide-database"
          >
            <UButton
              :label="$t('importExport.backupRowButton')"
              trailing-icon="i-lucide-chevron-right"
              color="neutral"
              variant="outline"
              to="/settings/backup"
            />
          </SettingsRow>
        </SettingsCard>
      </SettingsSection>
    </div>

    <!-- History -->
    <div v-else>
      <SettingsTableCard>
        <UTable
          v-if="importStore.loading || importStore.history.length > 0"
          :data="importStore.history"
          :columns="historyColumns"
          :loading="importStore.loading"
          :ui="settingsTableUi"
        >
          <template #createdAt-cell="{ row }">
            <span class="text-sm text-default">{{ formatDate(row.original.createdAt) }}</span>
          </template>

          <template #source-cell="{ row }">
            <span class="text-sm text-default">{{ sourceLabels[row.original.source] || row.original.source }}</span>
          </template>

          <template #importType-cell="{ row }">
            <span class="text-sm text-default">{{ importTypeLabels[row.original.importType] || row.original.importType }}</span>
          </template>

          <template #originalFilename-cell="{ row }">
            <span class="block max-w-48 truncate font-mono text-sm text-muted">{{ row.original.originalFilename || '-' }}</span>
          </template>

          <template #status-cell="{ row }">
            <UBadge
              :label="$t(`importExport.status${row.original.status.charAt(0).toUpperCase() + row.original.status.slice(1)}`)"
              :color="(statusColors[row.original.status] as any) || 'neutral'"
              variant="subtle"
              size="sm"
            />
          </template>

          <template #stats-cell="{ row }">
            <div v-if="row.original.status === 'processing' && progressMap[row.original.id]" class="space-y-1">
              <div class="flex items-center gap-2 text-xs">
                <span class="text-success">+{{ progressMap[row.original.id]?.created }}</span>
                <span class="text-info">~{{ progressMap[row.original.id]?.updated }}</span>
                <span v-if="(progressMap[row.original.id]?.errors ?? 0) > 0" class="text-error">!{{ progressMap[row.original.id]?.errors }}</span>
                <span class="text-muted">{{ progressPercent(row.original.id) }}%</span>
              </div>
              <div class="h-1.5 w-full rounded-full bg-accented">
                <div class="h-1.5 rounded-full bg-primary transition-all duration-300" :style="{ width: `${progressPercent(row.original.id)}%` }" />
              </div>
            </div>
            <div v-else-if="['completed', 'cancelled'].includes(row.original.status)" class="flex items-center gap-2 text-xs">
              <span class="text-success">+{{ row.original.createdCount }}</span>
              <span class="text-info">~{{ row.original.updatedCount }}</span>
              <span v-if="row.original.errorCount > 0" class="text-error">!{{ row.original.errorCount }}</span>
            </div>
            <span v-else class="text-sm text-muted">-</span>
          </template>

          <template #actions-cell="{ row }">
            <div class="flex justify-end">
              <UButton
                v-if="['completed', 'cancelled'].includes(row.original.status)"
                :label="$t('importExport.revert')"
                size="xs"
                color="error"
                variant="ghost"
                icon="i-lucide-undo-2"
                :loading="reverting === row.original.id"
                @click="handleRevert(row.original.id)"
              />
            </div>
          </template>
        </UTable>

        <UEmpty
          v-else
          icon="i-lucide-inbox"
          :title="$t('importExport.noHistory')"
          :ui="{ root: 'ring-0 rounded-none' }"
          class="py-12"
        />
      </SettingsTableCard>
    </div>

    <ExportAccountingExportModal v-model:open="accountingExportOpen" />
    <SharedUpgradeModal v-model:open="exportUpgradeOpen" :description="$t('upgrade.exportUnavailable')" />

    <ImportWizard
      :open="wizardOpen"
      :initial-import-type="wizardImportType"
      :initial-source="wizardSource"
      @update:open="wizardOpen = $event"
      @completed="handleWizardComplete"
    />
  </div>
</template>
