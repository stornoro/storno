<script setup lang="ts">
import type { PdfLabelOverride, PdfTemplateConfig, PdfTemplateInfo } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('pdfTemplates.title') })

const store = usePdfTemplateConfigStore()
const companyStore = useCompanyStore()
const toast = useToast()

const config = computed(() => store.config)
const templates = computed(() => store.templates)
const saving = computed(() => store.saving)
const previewLoading = computed(() => store.previewLoading)

// Local form state
const localSlug = ref('classic')
const localColor = ref<string | null>(null)
const localFont = ref<string | null>(null)
const localShowLogo = ref(true)
const localShowBankInfo = ref(true)
const localShowVatInRon = ref(true)
const localBankDisplaySection = ref<'supplier' | 'payment' | 'both'>('both')
const localBankDisplayMode = ref<'stacked' | 'inline'>('stacked')
const localDefaultNotes = ref<string | null>(null)
const localDefaultPaymentTerms = ref<string | null>(null)
const localDefaultPaymentMethod = ref<string | null>(null)
const localLabelOverrides = ref<Record<string, PdfLabelOverride>>({})

// Label definitions for Texte tab
interface LabelDef {
  key: string
  label: string
  hideable: boolean
}

const generalLabels: LabelDef[] = [
  { key: 'invoice_title', label: 'FACTURA', hideable: false },
  { key: 'proforma_title', label: 'FACTURA PROFORMA', hideable: false },
  { key: 'credit_note_title', label: 'FACTURA DE RAMBURSARE', hideable: false },
  { key: 'delivery_note_title', label: 'AVIZ DE INSOTIRE A MARFII', hideable: false },
  { key: 'receipt_title', label: 'BON FISCAL', hideable: false },
  { key: 'date_label', label: 'Data', hideable: false },
  { key: 'due_date', label: 'Scadenta', hideable: false },
  { key: 'subtotal', label: 'Subtotal', hideable: false },
  { key: 'vat_label', label: 'TVA', hideable: false },
  { key: 'discount_label', label: 'Discount', hideable: false },
  { key: 'total', label: 'TOTAL', hideable: false },
  { key: 'exchange_rate', label: 'Curs valutar', hideable: false },
  { key: 'payment_method', label: 'Modalitate de plata', hideable: true },
  { key: 'notes', label: 'Observatii', hideable: true },
  { key: 'payment_terms', label: 'Conditii de plata', hideable: true },
  { key: 'bank_account', label: 'Cont bancar', hideable: true },
  { key: 'footer_text', label: 'Factura circula fara semnatura si stampila...', hideable: true },
]

const supplierLabels: LabelDef[] = [
  { key: 'supplier', label: 'Furnizor', hideable: false },
  { key: 'supplier_cui', label: 'CUI', hideable: true },
  { key: 'supplier_reg_number', label: 'Nr. Reg. Com.', hideable: true },
  { key: 'supplier_address', label: 'Adresa', hideable: true },
  { key: 'supplier_county', label: 'Judet', hideable: true },
  { key: 'supplier_country', label: 'Tara', hideable: true },
  { key: 'supplier_phone', label: 'Tel', hideable: true },
  { key: 'supplier_email', label: 'Email', hideable: true },
  { key: 'supplier_website', label: 'Web', hideable: true },
]

const clientLabels: LabelDef[] = [
  { key: 'client', label: 'Client', hideable: false },
  { key: 'client_cui', label: 'CUI', hideable: true },
  { key: 'client_reg_number', label: 'Nr. Reg. Com.', hideable: true },
  { key: 'client_cnp', label: 'CNP', hideable: true },
  { key: 'client_address', label: 'Adresa', hideable: true },
  { key: 'client_county', label: 'Judet', hideable: true },
  { key: 'client_country', label: 'Tara', hideable: true },
  { key: 'client_phone', label: 'Tel', hideable: true },
  { key: 'client_email', label: 'Email', hideable: true },
  { key: 'client_contact', label: 'Persoana de contact', hideable: true },
]

const tableLabels: LabelDef[] = [
  { key: 'col_description', label: 'Articol', hideable: false },
  { key: 'col_code', label: 'Cod', hideable: true },
  { key: 'col_unit', label: 'U.M.', hideable: true },
  { key: 'col_quantity', label: 'Cant.', hideable: true },
  { key: 'col_unit_price', label: 'Pret unitar', hideable: true },
  { key: 'col_line_total', label: 'Valoare', hideable: true },
  { key: 'col_vat_percent', label: 'Procent TVA', hideable: true },
  { key: 'col_vat', label: 'TVA', hideable: true },
  { key: 'col_total', label: 'Total', hideable: true },
]

const labelGroups = computed(() => [
  { slot: 'labelsGeneral', defs: generalLabels },
  { slot: 'labelsSupplier', defs: supplierLabels },
  { slot: 'labelsClient', defs: clientLabels },
  { slot: 'labelsTable', defs: tableLabels },
])

// Address, county and country are printed as one block, so their label cannot be renamed.
function labelLocked(key: string): boolean {
  return key.endsWith('_address') || key.endsWith('_county') || key.endsWith('_country')
}

const labelSubTabs = computed(() => [
  { label: $t('pdfTemplates.labelsGeneral'), slot: 'labelsGeneral' },
  { label: $t('pdfTemplates.labelsSupplier'), slot: 'labelsSupplier' },
  { label: $t('pdfTemplates.labelsClient'), slot: 'labelsClient' },
  { label: $t('pdfTemplates.labelsTable'), slot: 'labelsTable' },
])

function getLabelOverride(key: string): PdfLabelOverride {
  return localLabelOverrides.value[key] || {}
}

function setLabelVisible(key: string, visible: boolean) {
  const current = localLabelOverrides.value[key] || {}
  localLabelOverrides.value = {
    ...localLabelOverrides.value,
    [key]: { ...current, visible },
  }
}

function setLabelText(key: string, text: string) {
  const current = localLabelOverrides.value[key] || {}
  localLabelOverrides.value = {
    ...localLabelOverrides.value,
    [key]: { ...current, text: text || null },
  }
}

// Logo
const logoFile = ref<File | null>(null)
const logoPreviewUrl = ref<string | null>(null)
const uploadingLogo = ref(false)

// Tabs
const tabItems = computed(() => [
  { label: $t('pdfTemplates.tabTemplate'), slot: 'template' },
  { label: $t('pdfTemplates.tabStyle'), slot: 'style' },
  { label: $t('pdfTemplates.tabOptions'), slot: 'options' },
  { label: $t('pdfTemplates.tabLogo'), slot: 'logo' },
  { label: $t('pdfTemplates.tabLabels'), slot: 'labels' },
])

const fontOptions = [
  { label: 'DejaVu Sans (implicit)', value: null },
  { label: 'DejaVu Serif', value: 'DejaVu Serif' },
  { label: 'DejaVu Sans Mono', value: 'DejaVu Sans Mono' },
  { label: 'PT Sans', value: 'PT Sans' },
  { label: 'Arial', value: 'Arial' },
  { label: 'Verdana', value: 'Verdana' },
  { label: 'Tahoma', value: 'Tahoma' },
  { label: 'Trebuchet MS', value: 'Trebuchet MS' },
  { label: 'Poppins', value: 'Poppins' },
]

const colorPresets = [
  '#2563eb', '#6366f1', '#8b5cf6', '#ec4899',
  '#dc2626', '#ea580c', '#059669', '#374151',
]

const snapshot = ref('')
const dirty = computed(() => snapshot.value !== '' && JSON.stringify(previewOverrides()) !== snapshot.value)

function discard() {
  if (config.value) applyConfig(config.value)
}

function applyConfig(cfg: PdfTemplateConfig) {
  localSlug.value = cfg.templateSlug
  localColor.value = cfg.primaryColor
  localFont.value = cfg.fontFamily
  localShowLogo.value = cfg.showLogo
  localShowBankInfo.value = cfg.showBankInfo
  localShowVatInRon.value = cfg.showVatInRon ?? true
  localBankDisplaySection.value = cfg.bankDisplaySection ?? 'both'
  localBankDisplayMode.value = cfg.bankDisplayMode ?? 'stacked'
  localDefaultNotes.value = cfg.defaultNotes
  localDefaultPaymentTerms.value = cfg.defaultPaymentTerms
  localDefaultPaymentMethod.value = cfg.defaultPaymentMethod
  localLabelOverrides.value = cfg.labelOverrides ? { ...cfg.labelOverrides } : {}
  snapshot.value = JSON.stringify(previewOverrides())
}

// Initialize form from config
watch(config, (cfg) => {
  if (cfg) applyConfig(cfg)
}, { immediate: true })

// Collect all current overrides for preview
function previewOverrides(): Partial<PdfTemplateConfig> {
  return {
    templateSlug: localSlug.value,
    primaryColor: localColor.value,
    fontFamily: localFont.value,
    showLogo: localShowLogo.value,
    showBankInfo: localShowBankInfo.value,
    showVatInRon: localShowVatInRon.value,
    bankDisplaySection: localBankDisplaySection.value,
    bankDisplayMode: localBankDisplayMode.value,
    defaultNotes: localDefaultNotes.value,
    defaultPaymentTerms: localDefaultPaymentTerms.value,
    defaultPaymentMethod: localDefaultPaymentMethod.value,
    labelOverrides: Object.keys(localLabelOverrides.value).length > 0 ? localLabelOverrides.value : null,
  }
}

// Debounced preview update — triggers on ANY option change
const previewDebounce = ref<ReturnType<typeof setTimeout> | null>(null)

function requestPreview() {
  if (previewDebounce.value) clearTimeout(previewDebounce.value)
  previewDebounce.value = setTimeout(() => {
    store.fetchPreviewHtml(previewOverrides())
  }, 400)
}

watch(
  [localSlug, localColor, localFont, localShowLogo, localShowBankInfo, localShowVatInRon, localBankDisplaySection, localBankDisplayMode, localDefaultNotes, localDefaultPaymentTerms, localDefaultPaymentMethod, localLabelOverrides],
  () => requestPreview(),
  { deep: true },
)

async function saveConfig() {
  await store.updateConfig({
    templateSlug: localSlug.value,
    primaryColor: localColor.value,
    fontFamily: localFont.value,
    showLogo: localShowLogo.value,
    showBankInfo: localShowBankInfo.value,
    showVatInRon: localShowVatInRon.value,
    bankDisplaySection: localBankDisplaySection.value,
    bankDisplayMode: localBankDisplayMode.value,
    defaultNotes: localDefaultNotes.value,
    defaultPaymentTerms: localDefaultPaymentTerms.value,
    defaultPaymentMethod: localDefaultPaymentMethod.value,
    labelOverrides: Object.keys(localLabelOverrides.value).length > 0 ? localLabelOverrides.value : null,
  })
  if (!store.error) {
    snapshot.value = JSON.stringify(previewOverrides())
    toast.add({ title: $t('pdfTemplates.saveSuccess'), color: 'success' })
  } else {
    toast.add({ title: store.error, color: 'error' })
  }
}

function selectTemplate(slug: string) {
  localSlug.value = slug
}

function selectColor(color: string) {
  localColor.value = color
}

function onLogoFileChange(event: Event) {
  const target = event.target as HTMLInputElement
  const file = target.files?.[0]
  if (!file) return
  logoFile.value = file
  logoPreviewUrl.value = URL.createObjectURL(file)
}

async function uploadLogo() {
  const company = companyStore.currentCompany
  if (!company || !logoFile.value) return

  uploadingLogo.value = true
  try {
    await store.uploadLogo(company.id, logoFile.value)
    toast.add({ title: $t('pdfTemplates.logoUploadSuccess'), color: 'success' })
    logoFile.value = null
    requestPreview()
  } catch {
    toast.add({ title: $t('pdfTemplates.logoUploadError'), color: 'error' })
  } finally {
    uploadingLogo.value = false
  }
}

async function removeLogo() {
  const company = companyStore.currentCompany
  if (!company) return

  try {
    await store.deleteLogo(company.id)
    logoPreviewUrl.value = null
    toast.add({ title: $t('pdfTemplates.logoRemoved'), color: 'success' })
    requestPreview()
  } catch {
    toast.add({ title: $t('pdfTemplates.logoRemoveError'), color: 'error' })
  }
}

function getTemplateIcon(slug: string): string {
  const icons: Record<string, string> = {
    classic: 'i-lucide-file-text',
    modern: 'i-lucide-layout',
    minimal: 'i-lucide-minus-square',
    bold: 'i-lucide-bold',
  }
  return icons[slug] || 'i-lucide-file'
}

onMounted(async () => {
  await Promise.all([
    store.fetchConfig(),
    store.fetchTemplates(),
  ])
  requestPreview()

  // Load existing logo preview
  const company = companyStore.currentCompany
  if (company) {
    const { apiFetch } = useApi()
    try {
      const blob = await apiFetch<Blob>(`/v1/companies/${company.id}/logo`, {
        method: 'GET',
        responseType: 'blob',
      })
      if (blob && blob.size > 0) {
        logoPreviewUrl.value = URL.createObjectURL(blob)
      }
    } catch {
      // No logo exists
    }
  }
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('pdfTemplates.description')" />

    <div class="grid grid-cols-1 items-start gap-6 xl:grid-cols-2">
      <div class="min-w-0">
        <UTabs :items="tabItems" variant="link" class="w-full" :ui="{ content: 'pt-5' }">
          <template #template>
            <div class="grid grid-cols-2 gap-3">
              <button
                v-for="tpl in templates"
                :key="tpl.slug"
                type="button"
                class="relative flex cursor-pointer flex-col items-center gap-2 rounded-lg border-2 bg-default p-4 transition-colors hover:border-primary/50"
                :class="localSlug === tpl.slug ? 'border-primary bg-primary/5' : 'border-default'"
                @click="selectTemplate(tpl.slug)"
              >
                <UIcon :name="getTemplateIcon(tpl.slug)" class="size-8" :class="localSlug === tpl.slug ? 'text-primary' : 'text-muted'" />
                <span class="text-sm font-medium" :class="localSlug === tpl.slug ? 'text-primary' : 'text-highlighted'">{{ tpl.name }}</span>
                <span class="text-center text-xs leading-tight text-muted">{{ tpl.description }}</span>
                <UIcon v-if="localSlug === tpl.slug" name="i-lucide-check-circle" class="absolute right-2 top-2 size-5 text-primary" />
              </button>
            </div>
          </template>

          <template #style>
            <div class="flex flex-col gap-5">
              <div>
                <p class="mb-2 text-sm font-medium text-highlighted">{{ $t('pdfTemplates.primaryColor') }}</p>
                <div class="mb-3 flex flex-wrap gap-2">
                  <button
                    v-for="color in colorPresets"
                    :key="color"
                    type="button"
                    :aria-label="color"
                    class="size-8 rounded-full ring-offset-2 ring-offset-(--ui-bg) transition-all"
                    :class="localColor === color ? 'ring-2 ring-primary' : 'ring-0'"
                    :style="{ backgroundColor: color }"
                    @click="selectColor(color)"
                  />
                </div>
                <UFormField :label="$t('pdfTemplates.customColor')">
                  <div class="flex items-center gap-2">
                    <input
                      type="color"
                      :value="localColor || '#2563eb'"
                      class="h-9 w-12 cursor-pointer rounded border border-default bg-default"
                      @input="localColor = ($event.target as HTMLInputElement).value"
                    >
                    <UInput v-model="localColor" placeholder="#2563eb" class="flex-1 font-mono" />
                    <UButton
                      v-if="localColor"
                      icon="i-lucide-x"
                      variant="ghost"
                      color="neutral"
                      size="xs"
                      :aria-label="$t('common.delete')"
                      @click="localColor = null"
                    />
                  </div>
                </UFormField>
              </div>

              <UFormField :label="$t('pdfTemplates.fontFamily')">
                <USelectMenu v-model="localFont" :items="fontOptions" value-key="value" class="w-full" />
              </UFormField>
            </div>
          </template>

          <template #options>
            <div class="flex flex-col gap-4">
              <SettingsCard rows>
                <SettingsRow :title="$t('pdfTemplates.showLogo')">
                  <USwitch v-model="localShowLogo" />
                </SettingsRow>
                <SettingsRow :title="$t('pdfTemplates.showBankInfo')">
                  <USwitch v-model="localShowBankInfo" />
                </SettingsRow>
                <SettingsRow :title="$t('pdfTemplates.showVatInRon')">
                  <template #description>
                    <p class="max-w-72 text-[13px] text-muted">{{ $t('pdfTemplates.showVatInRonHint') }}</p>
                  </template>
                  <USwitch v-model="localShowVatInRon" />
                </SettingsRow>
              </SettingsCard>

              <template v-if="localShowBankInfo">
                <UFormField :label="$t('pdfTemplates.bankDisplaySection')">
                  <USelectMenu
                    v-model="localBankDisplaySection"
                    :items="[
                      { label: $t('pdfTemplates.bankDisplaySectionSupplier'), value: 'supplier' },
                      { label: $t('pdfTemplates.bankDisplaySectionBoth'), value: 'both' },
                      { label: $t('pdfTemplates.bankDisplaySectionPayment'), value: 'payment' },
                    ]"
                    value-key="value"
                    class="w-full"
                  />
                </UFormField>

                <UFormField :label="$t('pdfTemplates.bankDisplayMode')">
                  <URadioGroup
                    v-model="localBankDisplayMode"
                    orientation="horizontal"
                    :items="[
                      { label: $t('pdfTemplates.bankDisplayModeStacked'), value: 'stacked' },
                      { label: $t('pdfTemplates.bankDisplayModeInline'), value: 'inline' },
                    ]"
                  />
                </UFormField>
              </template>

              <UFormField :label="$t('pdfTemplates.defaultPaymentMethod')">
                <USelectMenu
                  v-model="localDefaultPaymentMethod"
                  :items="[
                    { label: $t('pdfTemplates.paymentMethodNone'), value: null },
                    { label: $t('pdfTemplates.paymentMethodBankTransfer'), value: 'bank_transfer' },
                    { label: $t('pdfTemplates.paymentMethodCash'), value: 'cash' },
                    { label: $t('pdfTemplates.paymentMethodCard'), value: 'card' },
                    { label: $t('pdfTemplates.paymentMethodCheque'), value: 'cheque' },
                    { label: $t('pdfTemplates.paymentMethodOther'), value: 'other' },
                  ]"
                  value-key="value"
                  class="w-full"
                />
              </UFormField>

              <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <UFormField :label="$t('pdfTemplates.defaultNotes')">
                  <UTextarea
                    v-model="localDefaultNotes"
                    class="w-full"
                    :placeholder="$t('pdfTemplates.defaultNotesPlaceholder')"
                    :rows="2"
                  />
                </UFormField>

                <UFormField :label="$t('pdfTemplates.defaultPaymentTerms')">
                  <UTextarea
                    v-model="localDefaultPaymentTerms"
                    class="w-full"
                    :placeholder="$t('pdfTemplates.defaultPaymentTermsPlaceholder')"
                    :rows="2"
                  />
                </UFormField>
              </div>
            </div>
          </template>

          <template #logo>
            <div class="flex flex-col gap-4">
              <div v-if="logoPreviewUrl" class="flex items-center gap-4">
                <img :src="logoPreviewUrl" :alt="$t('pdfTemplates.tabLogo')" class="max-h-16 max-w-40 rounded border border-default bg-elevated object-contain p-1">
                <UButton
                  :label="$t('pdfTemplates.removeLogo')"
                  icon="i-lucide-trash-2"
                  variant="soft"
                  color="error"
                  size="sm"
                  @click="removeLogo"
                />
              </div>

              <div class="flex items-center gap-3">
                <label class="flex cursor-pointer items-center gap-2 rounded-lg border border-dashed border-default px-3 py-2 transition-colors hover:border-primary">
                  <UIcon name="i-lucide-upload" class="size-4 text-muted" />
                  <span class="text-sm text-default">{{ $t('pdfTemplates.chooseLogo') }}</span>
                  <input
                    type="file"
                    accept="image/png,image/jpeg,image/svg+xml"
                    class="hidden"
                    @change="onLogoFileChange"
                  >
                </label>
                <UButton
                  v-if="logoFile"
                  :label="$t('pdfTemplates.uploadLogo')"
                  icon="i-lucide-upload"
                  size="sm"
                  :loading="uploadingLogo"
                  @click="uploadLogo"
                />
              </div>
              <p class="text-xs text-muted">{{ $t('pdfTemplates.logoHint') }}</p>
            </div>
          </template>

          <template #labels>
            <UTabs :items="labelSubTabs" class="w-full" variant="link" :ui="{ list: 'overflow-x-auto', trigger: 'grow-0 shrink-0', label: 'whitespace-nowrap', content: 'pt-4' }">
              <template v-for="group in labelGroups" :key="group.slot" #[group.slot]>
                <SettingsCard rows>
                  <div v-for="def in group.defs" :key="def.key" class="flex items-center gap-3 px-4 py-2.5">
                    <USwitch
                      v-if="def.hideable"
                      :model-value="getLabelOverride(def.key).visible !== false"
                      size="xs"
                      @update:model-value="setLabelVisible(def.key, $event)"
                    />
                    <div v-else class="w-9 shrink-0" />
                    <UInput
                      :model-value="getLabelOverride(def.key).text || ''"
                      :placeholder="def.label"
                      size="sm"
                      class="flex-1"
                      :disabled="labelLocked(def.key)"
                      @update:model-value="setLabelText(def.key, $event)"
                    />
                  </div>
                </SettingsCard>
              </template>
            </UTabs>
          </template>
        </UTabs>
      </div>

      <div class="rounded-lg border border-default bg-default p-4 xl:sticky xl:top-4">
        <div class="mb-3 flex items-center justify-between">
          <div class="flex items-center gap-2">
            <UIcon name="i-lucide-eye" class="size-4 text-muted" />
            <span class="text-sm font-semibold text-highlighted">{{ $t('pdfTemplates.preview') }}</span>
          </div>
          <UButton
            icon="i-lucide-refresh-cw"
            variant="outline"
            color="neutral"
            size="xs"
            :aria-label="$t('pdfTemplates.refreshPreview')"
            :loading="previewLoading"
            @click="requestPreview"
          />
        </div>

        <div class="relative overflow-hidden rounded-lg border border-default bg-elevated" style="aspect-ratio: 210/297;">
          <div v-if="previewLoading" class="absolute inset-0 flex items-center justify-center">
            <UIcon name="i-lucide-loader-2" class="size-8 animate-spin text-muted" />
          </div>
          <iframe
            v-else-if="store.previewHtml"
            :srcdoc="store.previewHtml"
            class="h-full w-full border-0"
            sandbox="allow-same-origin"
          />
          <div v-else class="flex h-full items-center justify-center text-sm text-muted">
            {{ $t('pdfTemplates.noPreview') }}
          </div>
        </div>
      </div>
    </div>

    <SettingsSaveBar :dirty="dirty" :loading="saving" @save="saveConfig" @discard="discard" />
  </div>
</template>
