import { defineStore } from 'pinia'
import type { Product } from '~/types'
import { PAGINATION } from '~/utils/constants'

export interface ProductCatalogCounts {
  all: number
  active: number
  services: number
  anaf: number
  uncategorized: number
  unused: number
}

/** One invoice line text grouped under a product. */
export interface ProductAlias {
  id: string
  name: string
  unitOfMeasure: string
  origin: 'rule' | 'manual'
  locked: boolean
  lineCount: number
  firstSeenAt: string
  lastSeenAt: string
}

/** Products an AI review said are one product. Nothing is merged until the user accepts. */
export interface ProductGroupingSuggestion {
  id: string
  proposedName: string
  confidence: number
  reason: string
  /** Checks the set fails; empty when it fails none. */
  checks: { code: 'units' | 'vat' | 'suppliers' | 'split' | 'kept' | string, detail: string }[]
  origin: string
  status: string
  createdAt: string
  products: { id: string, name: string, code: string | null, unitOfMeasure: string }[]
}

interface ProductPaginatedResponse {
  data: Product[]
  total: number
  page: number
  limit: number
  counts?: ProductCatalogCounts
  lastInvoiced?: Record<string, string>
  nameVariants?: Record<string, number>
}

export const useProductStore = defineStore('products', () => {
  // ── State ──────────────────────────────────────────────────────────
  const items = ref<Product[]>([])
  const loading = ref(true)
  const error = ref<string | null>(null)

  const search = ref('')
  const page = ref(1)
  const limit = ref(PAGINATION.DEFAULT_LIMIT)
  const total = ref(0)
  // Alphabetical by default: sorted by creation, the products imported from ANAF fill the first pages.
  const sort = ref<'recent' | 'name' | 'priceHigh' | 'priceLow'>('name')
  const typeFilter = ref<'' | 'product' | 'service'>('')
  const statusFilter = ref<'' | 'active' | 'inactive'>('')
  const usageFilter = ref<'' | 'sales' | 'purchases' | 'both' | 'internal'>('')
  const sourceFilter = ref<'' | 'anaf_sync' | 'manual'>('')
  const categoryFilter = ref<string>('')
  /** Only products that were never put on an invoice line. */
  const unusedFilter = ref(false)
  const counts = ref<ProductCatalogCounts | null>(null)
  /** Product id to the issue date of its latest invoice. */
  const lastInvoiced = ref<Record<string, string>>({})
  /** Product id to the number of invoice line texts it groups, for products with more than one. */
  const nameVariants = ref<Record<string, number>>({})
  /** Open grouping suggestions of the current company. */
  const groupingSuggestions = ref<ProductGroupingSuggestion[]>([])

  // ── Getters ────────────────────────────────────────────────────────
  const totalPages = computed(() => Math.ceil(total.value / limit.value) || 1)
  const hasNextPage = computed(() => page.value < totalPages.value)
  const hasPreviousPage = computed(() => page.value > 1)
  const isEmpty = computed(() => !loading.value && items.value.length === 0)

  // ── Actions ────────────────────────────────────────────────────────
  let fetchTicket = 0

  async function fetchProducts(): Promise<void> {
    const { get } = useApi()
    // A slow answer to an older request must not overwrite a newer one.
    const mine = ++fetchTicket
    loading.value = true
    error.value = null

    try {
      const params: Record<string, any> = {
        page: page.value,
        limit: limit.value,
      }

      if (search.value) {
        params.search = search.value
      }

      params.sort = sort.value
      if (typeFilter.value) params.type = typeFilter.value
      if (statusFilter.value) params.status = statusFilter.value
      if (usageFilter.value) params.usage = usageFilter.value
      if (sourceFilter.value) params.source = sourceFilter.value
      if (categoryFilter.value) params.categoryId = categoryFilter.value
      if (unusedFilter.value) params.unused = 1
      params.withSummary = 1

      const response = await get<ProductPaginatedResponse>('/v1/products', params)
      if (mine !== fetchTicket) return

      items.value = response.data
      total.value = response.total
      page.value = response.page
      if (response.counts) counts.value = response.counts
      lastInvoiced.value = response.lastInvoiced ?? {}
      nameVariants.value = response.nameVariants ?? {}
    }
    catch (err: any) {
      if (mine !== fetchTicket) return
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca produsele.'
      items.value = []
      total.value = 0
    }
    finally {
      if (mine === fetchTicket) loading.value = false
    }
  }

  async function fetchProduct(uuid: string): Promise<Product | null> {
    const { get } = useApi()

    try {
      return await get<Product>(`/v1/products/${uuid}`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca produsul.'
      return null
    }
  }

  async function createProduct(data: Record<string, any>): Promise<Product | null> {
    const { post } = useApi()
    error.value = null
    try {
      const result = await post<Product>('/v1/products', data)
      await fetchProducts()
      return result
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut crea produsul.'
      return null
    }
  }

  async function updateProduct(id: string, data: Record<string, any>): Promise<boolean> {
    const { patch } = useApi()
    error.value = null
    try {
      await patch(`/v1/products/${id}`, data)
      await fetchProducts()
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut actualiza produsul.'
      return false
    }
  }

  async function checkProductUsage(id: string): Promise<{ invoices: number, proformaInvoices: number, recurringInvoices: number, total: number } | null> {
    const { get } = useApi()
    try {
      return await get(`/v1/products/${id}/usage`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut verifica utilizarea produsului.'
      return null
    }
  }

  async function deleteProduct(id: string): Promise<boolean> {
    const { del } = useApi()
    error.value = null
    try {
      await del(`/v1/products/${id}`)
      await fetchProducts()
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut sterge produsul.'
      return false
    }
  }

  async function bulkDelete(ids: string[]): Promise<{ deleted: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ deleted: number, errors: Array<{ id: string, error: string }> }>('/v1/products/bulk-delete', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut sterge produsele in masa.'
      return null
    }
  }

  async function fetchAliases(id: string): Promise<ProductAlias[]> {
    const { get } = useApi()
    try {
      return (await get<{ data: ProductAlias[] }>(`/v1/products/${id}/aliases`)).data
    }
    catch {
      return []
    }
  }

  /** Moves the lines with this text to a new product; returns the new product. */
  async function splitAlias(id: string, aliasId: string): Promise<Product | null> {
    const { post } = useApi()
    error.value = null
    try {
      return (await post<{ product: Product, movedLines: number }>(`/v1/products/${id}/aliases/${aliasId}/split`, {})).product
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut desparti denumirea.'
      return null
    }
  }

  async function fetchGroupingSuggestions(): Promise<void> {
    const { get } = useApi()
    try {
      groupingSuggestions.value = (await get<{ data: ProductGroupingSuggestion[] }>('/v1/products/grouping-suggestions')).data
    }
    catch {
      groupingSuggestions.value = []
    }
  }

  /** Merges the products of a suggestion, or records that they differ. Returns false on error. */
  async function decideGroupingSuggestion(id: string, decision: 'accept' | 'dismiss'): Promise<boolean> {
    const { post } = useApi()
    error.value = null
    try {
      await post(`/v1/products/grouping-suggestions/${id}/${decision}`, {})
      groupingSuggestions.value = groupingSuggestions.value.filter(s => s.id !== id)
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut salva decizia.'
      return false
    }
  }

  function setSearch(query: string) {
    search.value = query
    page.value = 1
  }

  function setPage(newPage: number) {
    page.value = newPage
  }

  function nextPage() {
    if (hasNextPage.value) {
      page.value++
    }
  }

  function previousPage() {
    if (hasPreviousPage.value) {
      page.value--
    }
  }

  function $reset() {
    items.value = []
    loading.value = false
    error.value = null
    search.value = ''
    page.value = 1
    total.value = 0
    sort.value = 'name'
    typeFilter.value = ''
    statusFilter.value = ''
    usageFilter.value = ''
    sourceFilter.value = ''
    categoryFilter.value = ''
    unusedFilter.value = false
    counts.value = null
    lastInvoiced.value = {}
    nameVariants.value = {}
    groupingSuggestions.value = []
  }

  return {
    // State
    items,
    loading,
    error,
    search,
    page,
    limit,
    total,
    sort,
    typeFilter,
    statusFilter,
    usageFilter,
    sourceFilter,
    categoryFilter,
    unusedFilter,
    counts,
    lastInvoiced,
    nameVariants,
    groupingSuggestions,

    // Getters
    totalPages,
    hasNextPage,
    hasPreviousPage,
    isEmpty,

    // Actions
    fetchProducts,
    fetchProduct,
    createProduct,
    updateProduct,
    checkProductUsage,
    deleteProduct,
    bulkDelete,
    fetchAliases,
    splitAlias,
    fetchGroupingSuggestions,
    decideGroupingSuggestion,
    setSearch,
    setPage,
    nextPage,
    previousPage,
    $reset,
  }
})
