<script setup lang="ts">
// One source of imported collections: couriers, bank statements or marketplace. The page
// mounts one workbench at a time and keys it by source, so state never leaks between tabs.
const props = defineProps<{
  sourceType: 'borderou' | 'bank_statement' | 'marketplace'
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const store = useBordereauStore()
const companyStore = useCompanyStore()
const toast = useToast()

const copy = computed(() => {
  if (props.sourceType === 'bank_statement') {
    return {
      description: `${$t('bankStatement.description')} ${$t('borderou.dropPageHint')}`,
      importButton: $t('bankStatement.importButton'),
      dropHint: $t('settings.collections.dropHintBank'),
    }
  }
  if (props.sourceType === 'marketplace') {
    return {
      description: $t('marketplace.description'),
      importButton: $t('marketplace.importButton'),
      dropHint: $t('settings.collections.dropHintMarketplace'),
    }
  }
  return {
    description: $t('settings.collections.couriersDescription'),
    importButton: $t('borderou.importButton'),
    dropHint: $t('borderou.dropOverlay'),
  }
})

const importModalOpen = ref(false)
const importModal = ref<{ openWith: (files: File[]) => Promise<void> } | null>(null)
const dropEnabled = computed(() => !importModalOpen.value)
const { dragging } = usePageFileDrop(files => importModal.value?.openWith(files), {
  accept: ['.csv', '.xlsx', '.xls', '.pdf'],
  enabled: dropEnabled,
  onRejected: files => toast.add({ title: $t('borderou.dropRejected', { names: files.map(f => f.name).join(', ') }), color: 'warning' }),
})
const editModalOpen = ref(false)
const editTransaction = ref<any>(null)
const selectedRows = ref<string[]>([])

function handleFilter() {
  store.fetchTransactions()
}

function handleEdit(id: string) {
  editTransaction.value = store.transactions.find(t => t.id === id) || null
  editModalOpen.value = true
}

function handleEditUpdated() {
  store.fetchTransactions()
  selectedRows.value = []
}

function handleBulkSaved() {
  selectedRows.value = []
}

watch(importModalOpen, (val) => {
  if (!val) selectedRows.value = []
})

const totalAmount = computed(() => {
  const sum = store.transactions.reduce((acc, t) => acc + Number(t.amount), 0)
  return new Intl.NumberFormat(intlLocale, {
    minimumFractionDigits: 2,
    maximumFractionDigits: 2,
  }).format(sum)
})

watch(() => companyStore.currentCompanyId, () => {
  store.fetchTransactions()
  store.fetchProviders()
})

onMounted(() => {
  // The store is shared by the three sources: a provider filter or a summary from another one would not apply here.
  if (store.filters.sourceType !== props.sourceType) {
    store.filters.provider = undefined
    store.summary = { total: 0, certain: 0, attention: 0, noMatch: 0, totalAmount: '0.00' }
  }
  store.filters.sourceType = props.sourceType
  store.pagination.page = 1
  store.fetchTransactions()
  store.fetchProviders()
})
</script>

<template>
  <div class="space-y-5">
    <!-- Whole-page drop zone: dropping a file opens the import with it already attached -->
    <div
      v-if="dragging"
      class="fixed inset-0 z-50 flex items-center justify-center bg-primary/10 backdrop-blur-[2px] border-4 border-dashed border-primary pointer-events-none"
    >
      <div class="rounded-xl bg-default px-8 py-6 shadow-lg text-center">
        <UIcon name="i-lucide-file-down" class="size-10 text-primary mx-auto mb-2" />
        <p class="text-lg font-semibold text-highlighted">{{ copy.dropHint }}</p>
        <p class="text-sm text-muted">.csv, .xlsx, .xls, .pdf</p>
      </div>
    </div>

    <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
      <p class="min-w-0 max-w-2xl text-sm text-muted">{{ copy.description }}</p>
      <UButton
        :label="copy.importButton"
        icon="i-lucide-upload"
        @click="importModalOpen = true"
      />
    </div>

    <BorderouSummaryCard
      v-if="store.summary.total > 0"
      :summary="store.summary"
    />

    <BorderouFilters @filter="handleFilter" />

    <BorderouBulkActions
      :selected-ids="selectedRows"
      @saved="handleBulkSaved"
      @cleared="selectedRows = []"
    />

    <SettingsTableCard>
      <BorderouTable
        v-model:selected="selectedRows"
        :transactions="store.transactions"
        :loading="store.loading"
        @edit="handleEdit"
      />
      <template v-if="store.transactions.length > 0" #footer>
        <span class="font-medium text-default">{{ $t('borderou.total') }}</span>
        <span class="font-semibold tabular-nums text-highlighted">{{ totalAmount }} RON</span>
      </template>
    </SettingsTableCard>

    <div v-if="store.pagination.total > store.pagination.limit" class="flex justify-center">
      <UPagination
        v-model:page="store.pagination.page"
        :total="store.pagination.total"
        :items-per-page="store.pagination.limit"
        @update:page="store.fetchTransactions()"
      />
    </div>

    <BorderouImportModal
      ref="importModal"
      v-model:open="importModalOpen"
      :source-type="sourceType"
    />

    <BorderouEditModal
      v-model:open="editModalOpen"
      :transaction="editTransaction"
      @updated="handleEditUpdated"
    />
  </div>
</template>
