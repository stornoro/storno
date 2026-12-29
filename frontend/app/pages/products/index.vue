<script setup lang="ts">
import type { SelectOption } from '~/types/ui'
import type { Product, NcCode, CpvCode } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('products.title') })
const { can } = usePermissions()
const productsStore = useProductStore()
const companyStore = useCompanyStore()
const toast = useToast()
const { get } = useApi()
const { fetchDefaults, vatRateOptions, currencyOptions, unitOfMeasureOptions, defaultCurrency, defaultUnitOfMeasure, defaultVatRate } = useInvoiceDefaults()

const { date: formatListDate, number: formatListNumber } = useInsightsFormat()

// ── List state ───────────────────────────────────────────────────────
const page = ref(1)
const limit = ref(PAGINATION.DEFAULT_LIMIT)
const search = ref('')

// Server-side filters now live on the store; these computed proxies translate
// the UI's "all" sentinel into the store's empty-string value (Combobox can't
// hold an empty string itself, see suppliers/clients pages for the same pattern).
const typeSel = computed({
  get: () => productsStore.typeFilter || 'all',
  set: (v: string) => { productsStore.typeFilter = v === 'all' ? '' : v as any },
})
const usageSel = computed({
  get: () => productsStore.usageFilter || 'all',
  set: (v: string) => { productsStore.usageFilter = v === 'all' ? '' : v as any },
})
const statusSel = computed({
  get: () => productsStore.statusFilter || 'all',
  set: (v: string) => { productsStore.statusFilter = v === 'all' ? '' : v as any },
})
const sourceSel = computed({
  get: () => productsStore.sourceFilter || 'all',
  set: (v: string) => { productsStore.sourceFilter = v === 'all' ? '' : v as any },
})
const categorySel = computed({
  get: () => productsStore.categoryFilter || 'all',
  set: (v: string) => { productsStore.categoryFilter = v === 'all' ? '' : v },
})

const loading = computed(() => productsStore.loading)
const products = computed(() => productsStore.items)
const total = computed(() => productsStore.total)

// ── Slideover state ──────────────────────────────────────────────────
const slideoverOpen = ref(false)
const saving = ref(false)
const editingProduct = ref<Product | null>(null)

// ── Delete modal state ───────────────────────────────────────────────
const deleteModalOpen = ref(false)
const deletingProduct = ref<Product | null>(null)
const deleteLoading = ref(false)
const deleteUsage = ref<{ invoices: number, proformaInvoices: number, recurringInvoices: number, total: number } | null>(null)

const form = ref({
  name: '',
  code: '',
  description: '',
  defaultPrice: '',
  currency: 'RON',
  unitOfMeasure: 'buc',
  vatRate: '21.00',
  isService: false,
  isActive: true,
  usage: 'both',
  ncCode: null as string | null,
  cpvCode: null as string | null,
  categoryId: null as string | null,
})

const selectedCategoryId = computed({
  get: () => form.value.categoryId ?? 'none',
  set: (v: string) => { form.value.categoryId = v === 'none' ? null : v },
})

const formCategoryOptions = computed(() => [
  { value: 'none', label: $t('products.noCategory') },
  ...(categoriesStore.items ?? []).map(c => ({ value: c.id, label: c.name })),
])

// Quick-create category from inside the product form so users don't have to
// jump to /settings/product-categories. Auto-selects the new category on save.
const newCategoryModalOpen = ref(false)
const newCategorySaving = ref(false)
const newCategory = ref<{ name: string, color: string | null }>({ name: '', color: null })
const categoryPalette = [
  '#1e40af', '#0284c7', '#16a34a', '#d97706',
  '#dc2626', '#7c3aed', '#0891b2', '#db2777',
  '#475569', '#84cc16', '#f59e0b', '#ec4899',
]

function openNewCategory() {
  newCategory.value = { name: '', color: null }
  newCategoryModalOpen.value = true
}

async function saveNewCategory() {
  const name = newCategory.value.name.trim()
  if (!name) return
  newCategorySaving.value = true
  const created = await categoriesStore.createCategory({
    name,
    color: newCategory.value.color,
    sortOrder: categoriesStore.items.length,
  })
  newCategorySaving.value = false
  if (created) {
    form.value.categoryId = created.id
    newCategoryModalOpen.value = false
    toast.add({ title: $t('productCategories.createSuccess'), color: 'success' })
  }
  else if (categoriesStore.error) {
    toast.add({ title: categoriesStore.error, color: 'error' })
  }
}

// ── NC Code search ──────────────────────────────────────────────────
const ncCodeSearchTerm = ref('')
const ncCodeSearchResults = ref<SelectOption[]>([])
const ncCodeLoading = ref(false)

const _doNcSearch = useDebounceFn(async (term: string) => {
  if (!term || term.length < 2) {
    ncCodeSearchResults.value = []
    ncCodeLoading.value = false
    return
  }
  ncCodeLoading.value = true
  try {
    const results = await get<NcCode[]>('/v1/nc-codes', { search: term, limit: 30 })
    ncCodeSearchResults.value = results.map(nc => ({
      label: `${nc.cod} - ${nc.denumire}`,
      value: nc.cod,
    }))
  }
  catch {
    ncCodeSearchResults.value = []
  }
  finally {
    ncCodeLoading.value = false
  }
}, 300)

watch(ncCodeSearchTerm, (val) => {
  if (!val || val.length < 2) {
    ncCodeSearchResults.value = []
    return
  }
  ncCodeLoading.value = true
  _doNcSearch(val)
})

// ── CPV Code search ─────────────────────────────────────────────────
const cpvCodeSearchTerm = ref('')
const cpvCodeSearchResults = ref<SelectOption[]>([])
const cpvCodeLoading = ref(false)

const _doCpvSearch = useDebounceFn(async (term: string) => {
  if (!term || term.length < 2) {
    cpvCodeSearchResults.value = []
    cpvCodeLoading.value = false
    return
  }
  cpvCodeLoading.value = true
  try {
    const results = await get<CpvCode[]>('/v1/cpv-codes', { search: term, limit: 30 })
    cpvCodeSearchResults.value = results.map(cpv => ({
      label: `${cpv.cod} - ${cpv.denumire}`,
      value: cpv.cod,
    }))
  }
  catch {
    cpvCodeSearchResults.value = []
  }
  finally {
    cpvCodeLoading.value = false
  }
}, 300)

watch(cpvCodeSearchTerm, (val) => {
  if (!val || val.length < 2) {
    cpvCodeSearchResults.value = []
    return
  }
  cpvCodeLoading.value = true
  _doCpvSearch(val)
})

const canSave = computed(() =>
  form.value.name.trim().length > 0
  && !!form.value.unitOfMeasure
  && !!form.value.vatRate
  && form.value.defaultPrice !== '',
)

// ── Filter options ───────────────────────────────────────────────────
const typeOptions = [
  { label: $t('products.allTypes'), value: 'all' },
  { label: $t('products.servicesOnly'), value: 'service' },
  { label: $t('products.goodsOnly'), value: 'product' },
]

const usageOptions = [
  { label: $t('products.allTypes'), value: 'all' },
  { label: $t('products.usageOptions.sales'), value: 'sales' },
  { label: $t('products.usageOptions.purchases'), value: 'purchases' },
  { label: $t('products.usageOptions.both'), value: 'both' },
  { label: $t('products.usageOptions.internal'), value: 'internal' },
]

const sortOptions = computed(() => [
  { value: 'recent', label: $t('suppliers.sort.recent') },
  { value: 'name', label: $t('suppliers.sort.name') },
  { value: 'priceHigh', label: $t('products.filters.priceHigh') },
  { value: 'priceLow', label: $t('products.filters.priceLow') },
])

const statusOptions = computed(() => [
  { value: 'all', label: $t('products.filters.statusAll') },
  { value: 'active', label: $t('products.filters.statusActive') },
  { value: 'inactive', label: $t('products.filters.statusInactive') },
])

const sourceOptions = computed(() => [
  { value: 'all', label: $t('suppliers.filters.sourceAll') },
  { value: 'anaf_sync', label: $t('suppliers.filters.sourceAnaf') },
  { value: 'manual', label: $t('suppliers.filters.sourceManual') },
])

const categoriesStore = useProductCategoriesStore()
const categoryOptions = computed(() => [
  { value: 'all', label: $t('products.filters.categoryAll') },
  { value: 'none', label: $t('products.filters.categoryNone') },
  ...(categoriesStore.items ?? []).map(c => ({ value: c.id, label: c.name })),
])

const activeFilterCount = computed(() => [
  productsStore.typeFilter,
  productsStore.usageFilter,
  productsStore.statusFilter,
  productsStore.sourceFilter,
  productsStore.categoryFilter,
  productsStore.unusedFilter,
].filter(Boolean).length)

// Quick filters: one click for the questions asked most often. They set the same store filters
// as the selects in the popover, so the two always agree.
const quickFilters = computed(() => {
  const c = productsStore.counts
  return [
    { key: 'all', label: $t('products.list.quick.all'), count: c?.all, active: activeFilterCount.value === 0 },
    { key: 'active', label: $t('products.list.quick.active'), count: c?.active, active: productsStore.statusFilter === 'active' },
    { key: 'services', label: $t('products.list.quick.services'), count: c?.services, active: productsStore.typeFilter === 'service' },
    { key: 'anaf', label: $t('products.list.quick.anaf'), count: c?.anaf, active: productsStore.sourceFilter === 'anaf_sync' },
    { key: 'uncategorized', label: $t('products.list.quick.uncategorized'), count: c?.uncategorized, active: productsStore.categoryFilter === 'none' },
    { key: 'unused', label: $t('products.list.quick.unused'), count: c?.unused, active: productsStore.unusedFilter },
  ]
})

function toggleQuickFilter(key: string) {
  if (key === 'all') return clearFilters()
  if (key === 'active') productsStore.statusFilter = productsStore.statusFilter === 'active' ? '' : 'active'
  if (key === 'services') productsStore.typeFilter = productsStore.typeFilter === 'service' ? '' : 'service'
  if (key === 'anaf') productsStore.sourceFilter = productsStore.sourceFilter === 'anaf_sync' ? '' : 'anaf_sync'
  if (key === 'uncategorized') productsStore.categoryFilter = productsStore.categoryFilter === 'none' ? '' : 'none'
  if (key === 'unused') productsStore.unusedFilter = !productsStore.unusedFilter
  onFilterChange()
}

function tileColor(product: Product) {
  return product.color || product.category?.color || null
}

function openProduct(product: Product) {
  navigateTo(`/products/${product.id}`)
}

function onFilterChange() {
  page.value = 1
  fetchProducts()
}

function clearFilters() {
  productsStore.typeFilter = ''
  productsStore.usageFilter = ''
  productsStore.statusFilter = ''
  productsStore.sourceFilter = ''
  productsStore.categoryFilter = ''
  productsStore.unusedFilter = false
  onFilterChange()
}

const usageFormOptions = [
  { label: $t('products.usageOptions.sales'), value: 'sales' },
  { label: $t('products.usageOptions.purchases'), value: 'purchases' },
  { label: $t('products.usageOptions.both'), value: 'both' },
  { label: $t('products.usageOptions.internal'), value: 'internal' },
]

// ── Selection ──────────────────────────────────────────────────────
const { selectedIds, allSelected, toggle, isSelected, clear: clearSelection, count: selectionCount } = useTableSelection(products)
const bulkLoading = ref(false)
const bulkDeleteConfirmOpen = ref(false)

async function handleBulkDelete() {
  bulkDeleteConfirmOpen.value = false
  bulkLoading.value = true
  const result = await productsStore.bulkDelete(selectedIds.value)
  bulkLoading.value = false
  if (result) {
    if (result.errors.length > 0) {
      toast.add({ title: $t('bulk.deletePartial', { deleted: result.deleted, errors: result.errors.length }), color: 'warning' })
    }
    else {
      toast.add({ title: $t('bulk.deleteSuccess', { count: result.deleted }), color: 'success' })
    }
    clearSelection()
    await fetchProducts()
  }
  else if (productsStore.error) {
    toast.add({ title: productsStore.error, color: 'error' })
  }
}

// ── Table columns ────────────────────────────────────────────────────
const columns = computed(() => [
  { id: 'select', header: '', accessorKey: 'id', size: 40 },
  { accessorKey: 'name', header: $t('products.list.product') },
  { accessorKey: 'category', header: $t('products.category') },
  { accessorKey: 'defaultPrice', header: $t('products.list.catalogPrice') },
  { accessorKey: 'usage', header: $t('products.usage') },
  { id: 'lastInvoiced', header: $t('products.page.lastInvoice') },
  { id: 'actions', header: '' },
])

const intlLocale = useIntlLocale()

function formatPrice(amount: number | string, currency?: string) {
  return new Intl.NumberFormat(intlLocale, {
    style: 'currency',
    currency: currency || companyStore.currentCompany?.defaultCurrency || 'RON',
    minimumFractionDigits: 2,
  }).format(Number(amount || 0))
}

// ── Search ───────────────────────────────────────────────────────────
const onSearchInput = useDebounceFn(() => {
  page.value = 1
  fetchProducts()
}, 300)

// ── CRUD ─────────────────────────────────────────────────────────────
async function fetchProducts() {
  productsStore.search = search.value
  productsStore.page = page.value
  await productsStore.fetchProducts()
}

function openCreate() {
  editingProduct.value = null
  form.value = {
    name: '',
    code: '',
    description: '',
    defaultPrice: '',
    currency: defaultCurrency.value,
    unitOfMeasure: defaultUnitOfMeasure.value,
    vatRate: defaultVatRate.value,
    isService: false,
    isActive: true,
    usage: 'both',
    ncCode: null,
    cpvCode: null,
    categoryId: null,
  }
  ncCodeSearchTerm.value = ''
  ncCodeSearchResults.value = []
  cpvCodeSearchTerm.value = ''
  cpvCodeSearchResults.value = []
  slideoverOpen.value = true
}

function openEdit(product: Product) {
  editingProduct.value = product
  form.value = {
    name: product.name,
    code: product.code ?? '',
    description: product.description ?? '',
    defaultPrice: product.defaultPrice,
    currency: product.currency,
    unitOfMeasure: product.unitOfMeasure,
    vatRate: parseFloat(product.vatRate).toFixed(2),
    isService: product.isService,
    isActive: product.isActive,
    usage: product.usage ?? 'both',
    ncCode: product.ncCode ?? null,
    cpvCode: product.cpvCode ?? null,
    categoryId: product.category?.id ?? null,
  }
  ncCodeSearchTerm.value = ''
  cpvCodeSearchTerm.value = ''
  // Pre-populate NC code label if editing product has one
  if (product.ncCode) {
    ncCodeSearchResults.value = [{ label: product.ncCode, value: product.ncCode }]
    get<NcCode[]>('/v1/nc-codes', { search: product.ncCode, limit: 1 }).then((results) => {
      const first = results[0]
      if (first) {
        ncCodeSearchResults.value = [{ label: `${first.cod} - ${first.denumire}`, value: first.cod }]
      }
    }).catch(() => {})
  }
  else {
    ncCodeSearchResults.value = []
  }
  // Pre-populate CPV code label if editing product has one
  if (product.cpvCode) {
    cpvCodeSearchResults.value = [{ label: product.cpvCode, value: product.cpvCode }]
    get<CpvCode[]>('/v1/cpv-codes', { search: product.cpvCode, limit: 1 }).then((results) => {
      const first = results[0]
      if (first) {
        cpvCodeSearchResults.value = [{ label: `${first.cod} - ${first.denumire}`, value: first.cod }]
      }
    }).catch(() => {})
  }
  else {
    cpvCodeSearchResults.value = []
  }
  slideoverOpen.value = true
  // The list does not carry the description, so saving from list data alone would erase it.
  if (product.description == null) {
    productsStore.fetchProduct(product.id).then((full) => {
      if (full?.description && editingProduct.value?.id === product.id && !form.value.description) {
        form.value.description = full.description
      }
    })
  }
}

async function onSave() {
  saving.value = true
  const payload = {
    name: form.value.name.trim(),
    code: form.value.code.trim() || null,
    description: form.value.description.trim() || null,
    defaultPrice: form.value.defaultPrice || '0',
    currency: form.value.currency,
    unitOfMeasure: form.value.unitOfMeasure,
    vatRate: form.value.vatRate,
    isService: form.value.isService,
    isActive: form.value.isActive,
    usage: form.value.usage,
    ncCode: form.value.ncCode || null,
    cpvCode: form.value.cpvCode || null,
    categoryId: form.value.categoryId,
  }

  if (editingProduct.value) {
    const ok = await productsStore.updateProduct(editingProduct.value.id, payload)
    if (ok) {
      toast.add({ title: $t('products.updateSuccess'), color: 'success' })
      slideoverOpen.value = false
    }
    else if (productsStore.error) {
      toast.add({ title: productsStore.error, color: 'error' })
    }
  }
  else {
    const result = await productsStore.createProduct(payload)
    if (result) {
      toast.add({ title: $t('products.createSuccess'), color: 'success' })
      slideoverOpen.value = false
    }
    else if (productsStore.error) {
      toast.add({ title: productsStore.error, color: 'error' })
    }
  }
  saving.value = false
}

async function openDelete(product: Product) {
  deletingProduct.value = product
  deleteUsage.value = null
  deleteLoading.value = true
  deleteModalOpen.value = true
  deleteUsage.value = await productsStore.checkProductUsage(product.id)
  deleteLoading.value = false
}

async function confirmDelete() {
  if (!deletingProduct.value) return
  const ok = await productsStore.deleteProduct(deletingProduct.value.id)
  if (ok) {
    toast.add({ title: $t('products.deleteSuccess'), color: 'success' })
    deleteModalOpen.value = false
    deletingProduct.value = null
  }
  else if (productsStore.error) {
    toast.add({ title: productsStore.error, color: 'error' })
  }
}

// ── Grouping suggestions (AI review) ─────────────────────────────────
const suggestionsExpanded = ref(false)
const deciding = ref<string | null>(null)
const visibleSuggestions = computed(() => suggestionsExpanded.value
  ? productsStore.groupingSuggestions
  : productsStore.groupingSuggestions.slice(0, 3))

/** The failed checks of a suggestion as one translated line, or '' when it fails none. */
function suggestionChecks(suggestion: { checks: { code: string }[] }): string {
  const known = ['units', 'vat', 'suppliers', 'split', 'kept']
  const codes = [...new Set(suggestion.checks.map(c => c.code))]
  return codes.map(code => $t(`products.list.suggestions.checks.${known.includes(code) ? code : 'other'}`)).join(', ')
}

async function decideSuggestion(id: string, decision: 'accept' | 'dismiss') {
  deciding.value = id
  const ok = await productsStore.decideGroupingSuggestion(id, decision)
  deciding.value = null
  if (!ok) {
    toast.add({ title: productsStore.error || $t('products.list.suggestions.failed'), color: 'error' })
    return
  }
  toast.add({ title: $t(decision === 'accept' ? 'products.list.suggestions.merged' : 'products.list.suggestions.dismissed'), color: 'success' })
  if (decision === 'accept') fetchProducts()
}

// ── Watchers ─────────────────────────────────────────────────────────
watch([page], () => fetchProducts())

watch(() => companyStore.currentCompanyId, () => {
  page.value = 1
  search.value = ''
  productsStore.typeFilter = ''
  productsStore.usageFilter = ''
  productsStore.statusFilter = ''
  productsStore.sourceFilter = ''
  productsStore.categoryFilter = ''
  productsStore.unusedFilter = false
  productsStore.counts = null
  fetchProducts()
  productsStore.fetchGroupingSuggestions()
})


// The product page sends its Edit button here as ?edit=<uuid>; closing the form goes back to it.
const route = useRoute()
const editFromDetail = ref<string | null>(null)

watch(slideoverOpen, (open) => {
  if (!open && editFromDetail.value) {
    const id = editFromDetail.value
    editFromDetail.value = null
    navigateTo(`/products/${id}`)
  }
})

onMounted(async () => {
  fetchProducts()
  productsStore.fetchGroupingSuggestions()
  fetchDefaults()
  categoriesStore.fetchCategories()

  const editId = typeof route.query.edit === 'string' ? route.query.edit : null
  if (editId && can(P.PRODUCT_EDIT)) {
    const product = await productsStore.fetchProduct(editId)
    if (product) {
      editFromDetail.value = product.id
      openEdit(product)
    }
  }
})
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('products.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <UButton
            v-if="can(P.PRODUCT_CREATE)"
            :label="$t('products.addProduct')"
            icon="i-lucide-plus"
            @click="openCreate"
          />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <!-- Filters bar -->
      <div class="flex flex-wrap items-center gap-1.5 mb-4">
        <UInput
          v-model="search"
          :placeholder="$t('products.list.searchPlaceholder')"
          icon="i-lucide-search"
          size="lg"
          class="min-w-0 flex-1 basis-64"
          @update:model-value="onSearchInput"
        />

        <USelectMenu
          v-model="productsStore.sort"
          :items="sortOptions"
          value-key="value"
          icon="i-lucide-arrow-up-down"
          class="w-52"
          @update:model-value="onFilterChange"
        />

        <UPopover>
          <UButton
            icon="i-lucide-filter"
            color="neutral"
            variant="outline"
            :label="activeFilterCount ? $t('suppliers.filters.title') + ' · ' + activeFilterCount : $t('suppliers.filters.title')"
          />
          <template #content>
            <div class="p-3 min-w-72 space-y-3">
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('products.type') }}</p>
                <USelectMenu v-model="typeSel" :items="typeOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('products.usage') }}</p>
                <USelectMenu v-model="usageSel" :items="usageOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('products.filters.status') }}</p>
                <USelectMenu v-model="statusSel" :items="statusOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('productCategories.title') }}</p>
                <USelectMenu v-model="categorySel" :items="categoryOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div>
                <p class="text-xs font-semibold text-muted mb-1.5">{{ $t('suppliers.filters.source') }}</p>
                <USelectMenu v-model="sourceSel" :items="sourceOptions" value-key="value" class="w-full" @update:model-value="onFilterChange" />
              </div>
              <div v-if="activeFilterCount" class="pt-1 border-t border-default">
                <UButton block variant="ghost" size="xs" icon="i-lucide-x" :label="$t('suppliers.filters.clear')" @click="clearFilters" />
              </div>
            </div>
          </template>
        </UPopover>
      </div>

      <!-- Quick filters -->
      <div class="flex flex-wrap gap-2 mb-4">
        <UButton
          v-for="chip in quickFilters"
          :key="chip.key"
          :color="chip.active ? 'primary' : 'neutral'"
          :variant="chip.active ? 'solid' : 'outline'"
          size="sm"
          class="rounded-full"
          :aria-pressed="chip.active"
          @click="toggleQuickFilter(chip.key)"
        >
          {{ chip.label }}
          <span v-if="chip.count !== undefined" class="tabular-nums opacity-70">{{ formatListNumber(chip.count, 0) }}</span>
        </UButton>
      </div>

      <!-- Products an AI review found to be one product, waiting for the user -->
      <div v-if="productsStore.groupingSuggestions.length" class="mb-4 rounded-lg border border-primary/30 bg-primary/5 px-3 py-2">
        <div v-for="suggestion in visibleSuggestions" :key="suggestion.id" class="flex flex-wrap items-center gap-x-3 gap-y-1 py-1.5 [&:not(:first-child)]:border-t [&:not(:first-child)]:border-primary/15">
          <UIcon name="i-lucide-combine" class="size-4 shrink-0 text-primary" />
          <p class="min-w-0 flex-1 text-sm">
            <span class="font-medium">{{ $t('products.list.suggestions.title', { count: suggestion.products.length }) }}:</span>
            <span class="text-muted"> {{ suggestion.products.map(p => p.name).join(' · ') }}</span>
            <span v-if="suggestion.checks.length" class="block text-xs text-warning">
              {{ $t('products.list.suggestions.checks.label') }} {{ suggestionChecks(suggestion) }}
            </span>
          </p>
          <div v-if="can(P.PRODUCT_EDIT)" class="flex shrink-0 gap-1.5">
            <UButton
              size="xs"
              icon="i-lucide-merge"
              :label="$t('products.list.suggestions.merge')"
              :title="$t('products.list.suggestions.mergeHint', { name: suggestion.proposedName })"
              :loading="deciding === suggestion.id"
              :disabled="deciding !== null"
              @click="decideSuggestion(suggestion.id, 'accept')"
            />
            <UButton
              size="xs"
              color="neutral"
              variant="ghost"
              :label="$t('products.list.suggestions.dismiss')"
              :disabled="deciding !== null"
              @click="decideSuggestion(suggestion.id, 'dismiss')"
            />
          </div>
        </div>
        <UButton
          v-if="productsStore.groupingSuggestions.length > 3"
          size="xs"
          variant="link"
          class="px-0"
          :label="suggestionsExpanded ? $t('products.list.suggestions.showLess') : $t('products.list.suggestions.showAll', { count: productsStore.groupingSuggestions.length })"
          @click="suggestionsExpanded = !suggestionsExpanded"
        />
      </div>

      <!-- Bulk Bar -->
      <SharedTableBulkBar :count="selectionCount" :loading="bulkLoading" @clear="clearSelection">
        <template #actions>
          <UButton v-if="can(P.PRODUCT_DELETE)" :label="$t('bulk.delete')" icon="i-lucide-trash-2" color="error" variant="soft" size="sm" @click="bulkDeleteConfirmOpen = true" />
        </template>
      </SharedTableBulkBar>

      <!-- Table, from the small breakpoint up -->
      <UTable
        :data="products"
        :columns="columns"
        :loading="loading"
        class="hidden shrink-0 cursor-pointer sm:block"
        :ui="{
          thead: '[&>tr]:bg-elevated/50 [&>tr]:after:content-none',
          tbody: '[&>tr]:last:[&>td]:border-b-0',
          th: 'first:rounded-l-lg last:rounded-r-lg border-y border-default first:border-l last:border-r',
          td: 'border-b border-default',
        }"
        @select="(_e: Event, row: any) => openProduct(row.original)"
      >
        <template #select-header>
          <input v-model="allSelected" type="checkbox" class="accent-primary" :aria-label="$t('products.list.selectAll')">
        </template>
        <template #select-cell="{ row }">
          <input :checked="isSelected(row.original.id)" type="checkbox" class="accent-primary" :aria-label="row.original.name" @click.stop @change="toggle(row.original.id)">
        </template>
        <template #name-cell="{ row }">
          <div class="flex items-center gap-3">
            <span
              class="size-8 shrink-0 rounded-md"
              :class="tileColor(row.original) ? '' : 'bg-accented'"
              :style="tileColor(row.original) ? { backgroundColor: tileColor(row.original)! } : undefined"
              aria-hidden="true"
            />
            <div class="min-w-0">
              <p class="flex flex-wrap items-center gap-1.5 font-semibold" :class="row.original.isActive ? 'text-highlighted' : 'text-muted'">
                <span class="max-w-80 truncate">{{ row.original.name }}</span>
                <UBadge v-if="!row.original.isActive" color="warning" variant="subtle" size="sm">{{ $t('products.page.inactive') }}</UBadge>
                <UBadge v-if="row.original.source === 'anaf_sync'" color="info" variant="subtle" size="sm">ANAF</UBadge>
              </p>
              <p class="text-xs text-muted">
                <span v-if="row.original.code" class="font-mono">{{ row.original.code }} &middot; </span>{{ row.original.isService ? $t('products.isService') : $t('products.isGoods') }}
                <template v-if="(productsStore.nameVariants[row.original.id] ?? 0) > 1"> &middot; {{ $t('products.list.nameVariants', { count: productsStore.nameVariants[row.original.id] }) }}</template>
              </p>
            </div>
          </div>
        </template>
        <template #category-cell="{ row }">
          <span v-if="row.original.category">{{ row.original.category.name }}</span>
          <span v-else class="text-muted">{{ $t('products.noCategory') }}</span>
        </template>
        <template #defaultPrice-cell="{ row }">
          <p class="font-semibold tabular-nums" :class="row.original.isActive ? 'text-highlighted' : 'text-muted'">{{ formatPrice(row.original.defaultPrice, row.original.currency) }}</p>
          <p class="text-xs text-muted">{{ row.original.unitOfMeasure }} &middot; {{ $t('products.page.vat', { rate: formatListNumber(Number(row.original.vatRate), 2) }) }}</p>
        </template>
        <template #usage-cell="{ row }">
          <span>{{ $t(`products.usageOptions.${row.original.usage}`) }}</span>
        </template>
        <template #lastInvoiced-cell="{ row }">
          <span v-if="productsStore.lastInvoiced[row.original.id]" class="tabular-nums">{{ formatListDate(productsStore.lastInvoiced[row.original.id]!) }}</span>
          <span v-else class="text-muted">-</span>
        </template>
        <template #actions-cell="{ row }">
          <div class="flex justify-end gap-1">
            <UButton v-if="can(P.PRODUCT_EDIT)" icon="i-lucide-pencil" variant="ghost" color="neutral" size="xs" :aria-label="$t('common.edit')" @click.stop="openEdit(row.original)" />
            <UButton v-if="can(P.PRODUCT_DELETE)" icon="i-lucide-trash-2" variant="ghost" size="xs" color="error" :aria-label="$t('common.delete')" @click.stop="openDelete(row.original)" />
          </div>
        </template>
      </UTable>

      <!-- Phone: one row per product -->
      <ul v-if="products.length" class="divide-y divide-default rounded-lg border border-default bg-default sm:hidden">
        <li v-for="product in products" :key="product.id">
          <NuxtLink :to="`/products/${product.id}`" class="flex items-center gap-3 px-4 py-3">
            <span
              class="size-8 shrink-0 rounded-md"
              :class="tileColor(product) ? '' : 'bg-accented'"
              :style="tileColor(product) ? { backgroundColor: tileColor(product)! } : undefined"
              aria-hidden="true"
            />
            <span class="min-w-0 flex-1">
              <span class="block truncate text-sm font-semibold" :class="product.isActive ? 'text-highlighted' : 'text-muted'">{{ product.name }}</span>
              <span class="block truncate text-xs text-muted">
                <template v-if="product.code">{{ product.code }} &middot; </template>{{ product.isService ? $t('products.isService') : $t('products.isGoods') }}<template v-if="!product.isActive"> &middot; {{ $t('products.page.inactive') }}</template>
              </span>
            </span>
            <span class="shrink-0 text-right">
              <span class="block text-sm font-semibold tabular-nums text-highlighted">{{ formatPrice(product.defaultPrice, product.currency) }}</span>
              <span class="block text-xs text-muted">/ {{ product.unitOfMeasure }}</span>
            </span>
          </NuxtLink>
        </li>
      </ul>

      <!-- A failed request is not an empty catalogue -->
      <UEmpty
        v-if="!loading && !products.length && productsStore.error"
        icon="i-lucide-cloud-off"
        :title="productsStore.error"
        class="py-12"
      >
        <template #actions>
          <UButton :label="$t('products.list.retry')" icon="i-lucide-refresh-cw" variant="outline" color="neutral" @click="fetchProducts" />
        </template>
      </UEmpty>

      <UEmpty
        v-else-if="!loading && !products.length"
        icon="i-lucide-package"
        :title="$t('products.noProducts')"
        :description="$t('products.noProductsDesc')"
        class="py-12"
      >
        <template #actions>
          <UButton v-if="can(P.PRODUCT_CREATE)" :label="$t('products.addProduct')" icon="i-lucide-plus" @click="openCreate" />
        </template>
      </UEmpty>

      <!-- Pagination -->
      <div v-if="total > limit" class="flex items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
        <span class="text-sm text-muted">
          {{ $t('common.showing') }} {{ products.length }} {{ $t('common.of') }} {{ total }}
        </span>
        <UPagination v-model:page="page" :total="total" :items-per-page="limit" />
      </div>
    </template>
  </UDashboardPanel>

  <!-- Create / Edit Slideover -->
  <USlideover v-model:open="slideoverOpen" :ui="{ content: 'sm:max-w-lg' }">
    <template #header>
      <h3 class="text-lg font-semibold">
        {{ editingProduct ? $t('products.editProduct') : $t('products.addProduct') }}
      </h3>
    </template>
    <template #body>
      <div class="space-y-4">
        <!-- Name -->
        <UFormField :label="$t('products.name')">
          <UInput
            v-model="form.name"
            size="xl"
            class="w-full"
            :placeholder="$t('products.namePlaceholder')"
          />
        </UFormField>

        <!-- Code + Type row -->
        <div class="grid grid-cols-2 gap-3">
          <UFormField :label="$t('products.code')">
            <UInput
              v-model="form.code"
              size="xl"
              class="w-full"
              :placeholder="$t('products.codePlaceholder')"
            />
          </UFormField>
          <UFormField :label="$t('products.isService')">
            <div class="flex items-center gap-2 h-[42px]">
              <USwitch v-model="form.isService" />
              <span class="text-sm">{{ form.isService ? $t('products.isService') : $t('products.isGoods') }}</span>
            </div>
          </UFormField>
        </div>

        <UFormField :label="$t('products.category')">
          <div class="flex items-center gap-2">
            <USelectMenu
              v-model="selectedCategoryId"
              :items="formCategoryOptions"
              value-key="value"
              class="w-full"
            />
            <UButton
              icon="i-lucide-plus"
              variant="soft"
              color="neutral"
              :title="$t('productCategories.add')"
              @click="openNewCategory"
            />
          </div>
        </UFormField>

        <!-- Price + Currency row -->
        <div class="grid grid-cols-3 gap-3">
          <UFormField :label="$t('products.defaultPrice')" class="col-span-2">
            <UInput
              v-model="form.defaultPrice"
              size="xl"
              class="w-full"
              type="number"
              step="0.01"
              placeholder="0.00"
            />
          </UFormField>
          <UFormField :label="$t('products.currency')">
            <USelectMenu
              v-model="form.currency"
              :items="currencyOptions"
              value-key="value"
              size="xl"
              class="w-full"
            />
          </UFormField>
          <p class="col-span-3 -mt-1 text-xs text-muted">
            {{ $t('products.defaultPriceHint') }}
          </p>
        </div>

        <!-- VAT + Unit row -->
        <div class="grid grid-cols-2 gap-3">
          <UFormField :label="$t('products.vatRate')">
            <USelectMenu
              v-model="form.vatRate"
              :items="vatRateOptions"
              value-key="value"
              size="xl"
              class="w-full"
            />
          </UFormField>
          <UFormField :label="$t('products.unitOfMeasure')">
            <USelectMenu
              v-model="form.unitOfMeasure"
              :items="unitOfMeasureOptions"
              value-key="value"
              size="xl"
              class="w-full"
            />
          </UFormField>
        </div>

        <!-- Usage -->
        <UFormField :label="$t('products.usage')">
          <USelectMenu
            v-model="form.usage"
            :items="usageFormOptions"
            value-key="value"
            size="xl"
            class="w-full"
          />
        </UFormField>

        <!-- NC Code -->
        <UFormField :label="$t('products.ncCode')" :description="$t('products.ncCodeDescription')">
          <USelectMenu
            v-model="form.ncCode"
            v-model:search-term="ncCodeSearchTerm"
            :items="ncCodeSearchResults"
            value-key="value"
            size="xl"
            class="w-full"
            :ignore-filter="true"
            :loading="ncCodeLoading"
            :placeholder="$t('products.ncCodePlaceholder')"
          />
          <div v-if="form.ncCode" class="mt-1">
            <UButton
              variant="link"
              size="xs"
              color="neutral"
              :label="$t('products.ncCodeNone')"
              @click="form.ncCode = null; ncCodeSearchResults = []"
            />
          </div>
        </UFormField>

        <!-- CPV Code -->
        <UFormField :label="$t('products.cpvCode')" :description="$t('products.cpvCodeDescription')">
          <USelectMenu
            v-model="form.cpvCode"
            v-model:search-term="cpvCodeSearchTerm"
            :items="cpvCodeSearchResults"
            value-key="value"
            size="xl"
            class="w-full"
            :ignore-filter="true"
            :loading="cpvCodeLoading"
            :placeholder="$t('products.cpvCodePlaceholder')"
          />
          <div v-if="form.cpvCode" class="mt-1">
            <UButton
              variant="link"
              size="xs"
              color="neutral"
              :label="$t('products.cpvCodeNone')"
              @click="form.cpvCode = null; cpvCodeSearchResults = []"
            />
          </div>
        </UFormField>

        <!-- Description -->
        <UFormField :label="$t('products.description2')">
          <UTextarea
            v-model="form.description"
            class="w-full"
            :placeholder="$t('products.descriptionPlaceholder')"
            :rows="3"
          />
        </UFormField>

        <!-- Active toggle (only when editing) -->
        <div v-if="editingProduct" class="flex items-center justify-between pt-2 border-t border-default">
          <div>
            <p class="text-sm font-medium">{{ $t('products.active') }}</p>
            <p class="text-xs text-muted">{{ form.isActive ? $t('products.active') : $t('products.inactive') }}</p>
          </div>
          <USwitch v-model="form.isActive" />
        </div>
      </div>
    </template>
    <template #footer>
      <div class="flex justify-end gap-2">
        <UButton variant="ghost" @click="slideoverOpen = false">{{ $t('common.cancel') }}</UButton>
        <UButton :loading="saving" :disabled="!canSave" @click="onSave">{{ $t('common.save') }}</UButton>
      </div>
    </template>
  </USlideover>

  <!-- Bulk Delete Confirm -->
  <UModal v-model:open="bulkDeleteConfirmOpen">
    <template #header>
      <h3 class="text-lg font-semibold">{{ $t('bulk.deleteConfirmTitle') }}</h3>
    </template>
    <template #body>
      <p class="text-sm">{{ $t('bulk.deleteConfirmDescription', { count: selectionCount }) }}</p>
    </template>
    <template #footer>
      <div class="flex justify-end gap-2">
        <UButton :label="$t('common.cancel')" variant="ghost" @click="bulkDeleteConfirmOpen = false" />
        <UButton :label="$t('common.delete')" color="error" :loading="bulkLoading" @click="handleBulkDelete" />
      </div>
    </template>
  </UModal>

  <!-- Delete Confirmation Modal -->
  <UModal v-model:open="deleteModalOpen">
    <template #header>
      <div class="flex items-center gap-2">
        <UIcon name="i-lucide-triangle-alert" class="text-red-500 size-5" />
        <h3 class="text-lg font-semibold">{{ $t('products.deleteConfirm') }}</h3>
      </div>
    </template>
    <template #body>
      <div v-if="deletingProduct" class="space-y-3">
        <p class="text-sm">
          {{ $t('products.deleteWarning', { name: deletingProduct.name }) }}
        </p>

        <div v-if="deleteLoading" class="flex items-center gap-2 text-sm text-muted">
          <UIcon name="i-lucide-loader-2" class="animate-spin size-4" />
          {{ $t('common.loading') }}
        </div>

        <div v-else-if="deleteUsage && deleteUsage.total > 0" class="rounded-lg border border-amber-200 bg-amber-50 dark:border-amber-800 dark:bg-amber-950/30 p-3 space-y-2">
          <p class="text-sm font-medium text-amber-800 dark:text-amber-200">
            {{ $t('products.usedInDocuments') }}
          </p>
          <ul class="text-sm text-amber-700 dark:text-amber-300 space-y-1">
            <li v-if="deleteUsage.invoices > 0" class="flex items-center gap-2">
              <UIcon name="i-lucide-file-text" class="size-4" />
              {{ deleteUsage.invoices }} {{ $t('products.usageInvoices') }}
            </li>
            <li v-if="deleteUsage.proformaInvoices > 0" class="flex items-center gap-2">
              <UIcon name="i-lucide-file-clock" class="size-4" />
              {{ deleteUsage.proformaInvoices }} {{ $t('products.usageProformas') }}
            </li>
            <li v-if="deleteUsage.recurringInvoices > 0" class="flex items-center gap-2">
              <UIcon name="i-lucide-repeat" class="size-4" />
              {{ deleteUsage.recurringInvoices }} {{ $t('products.usageRecurring') }}
            </li>
          </ul>
          <p class="text-xs text-amber-600 dark:text-amber-400">
            {{ $t('products.deleteImpact') }}
          </p>
        </div>

        <div v-else-if="deleteUsage && deleteUsage.total === 0" class="rounded-lg border border-default bg-elevated/50 p-3">
          <p class="text-sm text-muted">{{ $t('products.notUsedAnywhere') }}</p>
        </div>
      </div>
    </template>
    <template #footer>
      <div class="flex justify-end gap-2">
        <UButton variant="ghost" @click="deleteModalOpen = false">{{ $t('common.cancel') }}</UButton>
        <UButton color="error" :loading="deleteLoading" @click="confirmDelete">{{ $t('common.delete') }}</UButton>
      </div>
    </template>
  </UModal>

  <!-- Quick-create category modal — opened from the product form's category picker -->
  <UModal v-model:open="newCategoryModalOpen">
    <template #header>
      <h3 class="font-semibold">{{ $t('productCategories.add') }}</h3>
    </template>
    <template #body>
      <div class="space-y-4">
        <UFormField :label="$t('productCategories.name')" required>
          <UInput v-model="newCategory.name" :placeholder="$t('productCategories.namePlaceholder')" autofocus />
        </UFormField>
        <UFormField :label="$t('productCategories.color')">
          <div class="space-y-3">
            <div class="flex items-center gap-2">
              <UInput v-model="newCategory.color" placeholder="#1e40af" class="flex-1 font-mono" />
              <UButton
                v-if="newCategory.color"
                icon="i-lucide-x"
                size="xs"
                variant="ghost"
                @click="newCategory.color = null"
              />
            </div>
            <div class="flex flex-wrap gap-2">
              <button
                v-for="hex in categoryPalette"
                :key="hex"
                type="button"
                class="size-7 rounded-full border-2 transition"
                :class="newCategory.color === hex ? 'border-(--ui-text) scale-110' : 'border-transparent hover:scale-110'"
                :style="{ backgroundColor: hex }"
                :aria-label="hex"
                @click="newCategory.color = hex"
              />
            </div>
          </div>
        </UFormField>
      </div>
    </template>
    <template #footer>
      <div class="flex justify-end gap-2">
        <UButton variant="ghost" @click="newCategoryModalOpen = false">{{ $t('common.cancel') }}</UButton>
        <UButton :loading="newCategorySaving" :disabled="!newCategory.name.trim()" @click="saveNewCategory">
          {{ $t('common.save') }}
        </UButton>
      </div>
    </template>
  </UModal>
</template>
