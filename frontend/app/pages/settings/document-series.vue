<script setup lang="ts">
import type { DocumentSeries } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('documentSeries.title') })
const { can } = usePermissions()
const store = useDocumentSeriesStore()
const companyStore = useCompanyStore()
const toast = useToast()
const { fetchDefaults, documentSeriesTypeOptions } = useInvoiceDefaults()

const loading = computed(() => store.loading)
const series = computed(() => store.items)

const modalOpen = ref(false)
const saving = ref(false)
const editingSeries = ref<DocumentSeries | null>(null)
const form = ref({ prefix: '', type: 'invoice', currentNumber: 1, active: true })

const deleteModalOpen = ref(false)
const deletingSeries = ref<DocumentSeries | null>(null)
const deleting = ref(false)

const typeOptions = computed(() => documentSeriesTypeOptions.value)

const seriesTypes = ['invoice', 'proforma', 'credit_note', 'delivery_note', 'receipt', 'voucher']

// Every type is listed, so a type without a series shows the warning instead of vanishing.
const groupedSeries = computed(() => seriesTypes.map(type => ({
  type,
  items: series.value.filter(s => s.type === type),
})))

const columns = [
  { accessorKey: 'prefix', header: $t('documentSeries.prefix') },
  { accessorKey: 'nextNumber', header: $t('documentSeries.nextNumber') },
  {
    accessorKey: 'currentNumber',
    header: $t('documentSeries.currentNumber'),
    meta: { class: { th: 'text-right', td: 'text-right' } },
  },
  { id: 'actions', header: '', meta: { class: { th: 'w-32', td: 'w-32' } } },
]

const hasAnySeries = computed(() => series.value.length > 0)

// Preview next number based on form
const nextNumberPreview = computed(() => {
  const num = (form.value.currentNumber || 0) + 1
  return form.value.prefix + String(num).padStart(4, '0')
})

function openCreate(type?: string) {
  editingSeries.value = null
  form.value = { prefix: '', type: type || 'invoice', currentNumber: 0, active: true }
  modalOpen.value = true
}

function openEdit(item: DocumentSeries) {
  editingSeries.value = item
  form.value = {
    prefix: item.prefix,
    type: item.type,
    currentNumber: item.currentNumber,
    active: item.active,
  }
  modalOpen.value = true
}

async function onSave() {
  saving.value = true
  if (editingSeries.value) {
    const ok = await store.updateSeries(editingSeries.value.id, {
      currentNumber: form.value.currentNumber,
      active: form.value.active,
    })
    if (ok) {
      toast.add({ title: $t('documentSeries.updateSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  else {
    const result = await store.createSeries(form.value)
    if (result) {
      toast.add({ title: $t('documentSeries.createSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  saving.value = false
}

function openDelete(item: DocumentSeries) {
  deletingSeries.value = item
  deleteModalOpen.value = true
}

async function onDelete() {
  if (!deletingSeries.value) return
  deleting.value = true
  const ok = await store.deleteSeries(deletingSeries.value.id)
  if (ok) {
    toast.add({ title: $t('documentSeries.deleteSuccess'), color: 'success' })
    deleteModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  deleting.value = false
}

async function onSetDefault(item: DocumentSeries) {
  const ok = await store.setDefault(item.id)
  if (ok) {
    toast.add({ title: $t('documentSeries.defaultSuccess'), color: 'success' })
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
}

// Decizia de numerotare (yearly numbering decision PDF)
const decisionModalOpen = ref(false)
const decisionDownloading = ref(false)
const currentYear = new Date().getFullYear()
const decisionForm = ref({
  year: currentYear,
  decisionNumber: 1,
  decisionDate: `${currentYear}-01-01`,
  responsible: '',
  rangeSize: 9999,
})

function openDecision() {
  decisionForm.value = {
    year: currentYear,
    decisionNumber: 1,
    decisionDate: `${currentYear}-01-01`,
    responsible: companyStore.currentCompany?.representative || '',
    rangeSize: 9999,
  }
  decisionModalOpen.value = true
}

watch(() => decisionForm.value.year, (year) => {
  if (year >= 2000 && year <= 2100 && /^\d{4}-\d{2}-\d{2}$/.test(decisionForm.value.decisionDate)) {
    decisionForm.value.decisionDate = `${year}${decisionForm.value.decisionDate.slice(4)}`
  }
})

async function downloadDecision() {
  const { apiFetch } = useApi()
  decisionDownloading.value = true
  try {
    const f = decisionForm.value
    const params = new URLSearchParams({ year: String(f.year), decisionNumber: String(f.decisionNumber), rangeSize: String(f.rangeSize) })
    if (f.decisionDate) params.set('decisionDate', f.decisionDate)
    if (f.responsible.trim()) params.set('responsible', f.responsible.trim())
    const blob = await apiFetch<Blob>(`/v1/document-series/numbering-decision.pdf?${params.toString()}`, { responseType: 'blob' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `decizie-numerotare-${f.year}-nr-${f.decisionNumber}.pdf`
    a.click()
    URL.revokeObjectURL(url)
    decisionModalOpen.value = false
  }
  catch (e: unknown) {
    const message = (e as { data?: { error?: string } })?.data?.error
    toast.add({ title: message || $t('documentSeries.decision.error'), color: 'error' })
  }
  finally {
    decisionDownloading.value = false
  }
}

watch(() => companyStore.currentCompanyId, () => store.fetchSeries())

onMounted(() => {
  store.fetchSeries()
  fetchDefaults()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('settings.documentSeriesDescription')">
      <UButton
        v-if="can(P.SERIES_VIEW) && hasAnySeries"
        :label="$t('documentSeries.decision.button')"
        color="neutral"
        variant="outline"
        icon="i-lucide-file-signature"
        @click="openDecision()"
      />
      <UButton
        v-if="can(P.SERIES_MANAGE)"
        :label="$t('documentSeries.addSeries')"
        icon="i-lucide-plus"
        @click="openCreate()"
      />
    </SettingsPageHeader>

    <div v-if="loading && !hasAnySeries" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="size-6 animate-spin text-muted" />
    </div>

    <div v-else class="space-y-6">
      <section v-for="group in groupedSeries" :key="group.type">
        <div class="mb-2 flex items-center justify-between gap-2">
          <h2 class="text-sm font-semibold text-highlighted">{{ $t(`documentSeries.types.${group.type}`) }}</h2>
          <UButton
            v-if="can(P.SERIES_MANAGE) && group.items.length > 0"
            :label="$t('documentSeries.addSeries')"
            icon="i-lucide-plus"
            size="xs"
            variant="ghost"
            color="neutral"
            @click="openCreate(group.type)"
          />
        </div>

        <SettingsTableCard v-if="group.items.length > 0">
          <UTable :data="group.items" :columns="columns" :ui="settingsTableUi">
            <template #prefix-cell="{ row }">
              <div class="flex flex-wrap items-center gap-2">
                <span class="font-mono text-sm font-semibold text-highlighted">{{ row.original.prefix }}</span>
                <UBadge v-if="row.original.isDefault" color="primary" variant="subtle" size="sm" icon="i-lucide-star">
                  {{ $t('documentSeries.isDefault') }}
                </UBadge>
                <UBadge v-if="!row.original.active" color="neutral" variant="subtle" size="sm">
                  {{ $t('common.inactive') }}
                </UBadge>
              </div>
            </template>
            <template #nextNumber-cell="{ row }">
              <span class="font-mono text-xs">{{ row.original.nextNumber }}</span>
            </template>
            <template #actions-cell="{ row }">
              <div v-if="can(P.SERIES_MANAGE)" class="flex justify-end gap-1">
                <UTooltip v-if="!row.original.isDefault && row.original.active" :text="$t('documentSeries.setDefault')">
                  <UButton
                    icon="i-lucide-star"
                    variant="ghost"
                    color="neutral"
                    size="xs"
                    :aria-label="$t('documentSeries.setDefault')"
                    @click="onSetDefault(row.original)"
                  />
                </UTooltip>
                <UButton icon="i-lucide-pencil" variant="ghost" color="neutral" size="xs" :aria-label="$t('common.edit')" @click="openEdit(row.original)" />
                <UButton icon="i-lucide-trash-2" variant="ghost" color="error" size="xs" :aria-label="$t('common.delete')" @click="openDelete(row.original)" />
              </div>
            </template>
          </UTable>
        </SettingsTableCard>

        <div
          v-else
          class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-dashed border-warning/50 bg-warning/10 px-4 py-3"
        >
          <p class="text-sm text-warning">{{ $t('documentSeries.noSeriesWarning') }}</p>
          <UButton
            v-if="can(P.SERIES_MANAGE)"
            :label="$t('documentSeries.addSeries')"
            icon="i-lucide-plus"
            size="sm"
            color="neutral"
            variant="outline"
            @click="openCreate(group.type)"
          />
        </div>
      </section>
    </div>

    <SettingsFormSlideover
      v-model:open="modalOpen"
      :title="editingSeries ? $t('documentSeries.editSeries') : $t('documentSeries.addSeries')"
      :loading="saving"
      :disabled="!form.prefix"
      @submit="onSave"
    >
      <div class="space-y-5">
        <div class="grid grid-cols-2 gap-3">
          <UFormField :label="$t('documentSeries.prefix')" required>
            <UInput v-model="form.prefix" placeholder="ex: FACT" size="xl" class="w-full" :disabled="!!editingSeries" />
          </UFormField>
          <UFormField :label="$t('documentSeries.type')" required>
            <USelectMenu v-model="form.type" :items="typeOptions" value-key="value" size="xl" class="w-full" :disabled="!!editingSeries" />
          </UFormField>
        </div>

        <UFormField :label="$t('documentSeries.currentNumber')">
          <UInput v-model.number="form.currentNumber" type="number" :min="0" size="xl" class="w-full" />
        </UFormField>

        <div v-if="form.prefix" class="rounded-lg bg-elevated p-3">
          <p class="mb-1 text-xs text-muted">{{ $t('documentSeries.nextNumberPreview') }}</p>
          <p class="font-mono text-lg font-semibold text-highlighted">{{ nextNumberPreview }}</p>
        </div>

        <SettingsCard rows>
          <SettingsRow :title="$t('documentSeries.active')">
            <USwitch v-model="form.active" />
          </SettingsRow>
        </SettingsCard>
      </div>
    </SettingsFormSlideover>

    <UModal v-model:open="decisionModalOpen" :ui="{ footer: 'bg-muted/60' }">
      <template #header>
        <div class="flex min-w-0 items-center gap-3">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
            <UIcon name="i-lucide-file-signature" class="size-5" />
          </span>
          <h3 class="truncate font-semibold text-highlighted">{{ $t('documentSeries.decision.title') }}</h3>
        </div>
      </template>
      <template #body>
        <div class="space-y-4">
          <p class="text-sm text-muted">{{ $t('documentSeries.decision.description') }}</p>
          <div class="grid grid-cols-2 gap-3">
            <UFormField :label="$t('documentSeries.decision.year')" required>
              <UInput v-model.number="decisionForm.year" type="number" :min="2000" :max="2100" class="w-full" />
            </UFormField>
            <UFormField :label="$t('documentSeries.decision.number')" required>
              <UInput v-model.number="decisionForm.decisionNumber" type="number" :min="1" class="w-full" />
            </UFormField>
          </div>
          <UFormField :label="$t('documentSeries.decision.date')" required>
            <UInput v-model="decisionForm.decisionDate" type="date" class="w-full" />
          </UFormField>
          <UFormField :label="$t('documentSeries.decision.responsible')" :help="$t('documentSeries.decision.responsibleHelp')">
            <UInput v-model="decisionForm.responsible" :placeholder="companyStore.currentCompany?.representative || ''" class="w-full" />
          </UFormField>
          <UFormField :label="$t('documentSeries.decision.rangeSize')" :help="$t('documentSeries.decision.rangeSizeHelp')">
            <UInput v-model.number="decisionForm.rangeSize" type="number" :min="1" :max="9999999" class="w-full" />
          </UFormField>
        </div>
      </template>
      <template #footer>
        <div class="flex w-full justify-end gap-2">
          <UButton variant="ghost" color="neutral" @click="decisionModalOpen = false">{{ $t('common.cancel') }}</UButton>
          <UButton
            icon="i-lucide-download"
            :loading="decisionDownloading"
            :disabled="!decisionForm.year || !decisionForm.decisionNumber || !decisionForm.decisionDate || !decisionForm.rangeSize"
            @click="downloadDecision"
          >
            {{ $t('documentSeries.decision.download') }}
          </UButton>
        </div>
      </template>
    </UModal>

    <SharedConfirmModal
      v-model:open="deleteModalOpen"
      :title="$t('documentSeries.deleteSeries')"
      :description="deletingSeries ? $t('documentSeries.deleteDescription', { prefix: deletingSeries.prefix }) : ''"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deleting"
      @confirm="onDelete"
    />
  </div>
</template>
