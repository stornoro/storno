import { defineStore } from 'pinia'
import type { Supplier } from '~/types'
import { PAGINATION } from '~/utils/constants'

/** What one partner owes, or is owed, in one currency. Amounts include VAT. */
export interface PartyOpenBalance {
  currency: string
  total: string
  overdue: string
  openCount: number
  overdueCount: number
  oldestOverdueDate: string | null
  nextDueDate: string | null
}

/** The figures of one row of the client or supplier list, sent with withSummary=1. */
export interface PartyListRow {
  /** Net of the last twelve months, in the company currency. */
  net: string
  invoiceCount: number
  open: PartyOpenBalance[]
  lastInvoiceDate: string | null
  /** Clients only. */
  payment?: { avgDaysLate: number | null, paidCount: number, minimum: number }
  hasActiveRecurring?: boolean
}

/** The company-wide figures on top of the client or supplier list. */
export interface PartyListSummary {
  asOf: string
  currency: string
  period: { from: string, to: string }
  open: Array<{ currency: string, total: string, overdue: string, partners: number, overduePartners: number, oldestOverdueDate: string | null }>
  openPartners: number
  overduePartners: number
  oldestOverdueDate: string | null
  net: string
  invoicedPartners: number
}

export interface SupplierListCounts {
  all: number
  unpaid: number
  overdue: number
  inactive: number
  nonVatPayer: number
  noRecentInvoices: number
}

interface SupplierPaginatedResponse {
  data: Supplier[]
  total: number
  page: number
  limit: number
  currency: string
  hasForeignCurrencies: boolean
  counts?: SupplierListCounts
  summary?: PartyListSummary | null
  rows?: Record<string, PartyListRow>
}

export type SupplierSort = 'openBalance' | 'recent' | 'mostInvoiced' | 'mostInvoices' | 'recentActivity' | 'name'

export interface SupplierDetailResponse {
  supplier: Supplier
  invoiceHistory: any[]
  invoiceCount: number
}

export const useSupplierStore = defineStore('suppliers', () => {
  const items = ref<Supplier[]>([])
  const loading = ref(true)
  const error = ref<string | null>(null)

  const search = ref('')
  const page = ref(1)
  const limit = ref(PAGINATION.DEFAULT_LIMIT)
  const total = ref(0)
  const currency = ref('RON')
  const hasForeignCurrencies = ref(false)
  // The list asks for the largest open balance first: the suppliers to pay come on top.
  const sort = ref<SupplierSort>('openBalance')
  const vatPayerFilter = ref<'' | 'yes' | 'no'>('')
  const hasInvoicesFilter = ref<'' | 'active' | 'dormant'>('')
  const sourceFilter = ref<'' | 'anaf_sync' | 'manual'>('')
  // Quick filters of the list page.
  const unpaidFilter = ref(false)
  const overdueFilter = ref(false)
  const inactiveFilter = ref(false)
  const noRecentFilter = ref(false)
  const counts = ref<SupplierListCounts | null>(null)
  const summary = ref<PartyListSummary | null>(null)
  /** Supplier id to the figures of its row. */
  const rows = ref<Record<string, PartyListRow>>({})

  const totalPages = computed(() => Math.ceil(total.value / limit.value) || 1)
  const hasNextPage = computed(() => page.value < totalPages.value)
  const hasPreviousPage = computed(() => page.value > 1)
  const isEmpty = computed(() => !loading.value && items.value.length === 0)

  let fetchTicket = 0

  async function fetchSuppliers(): Promise<void> {
    const { get } = useApi()
    // A slow answer to an older request must not overwrite a newer one.
    const mine = ++fetchTicket
    loading.value = true
    error.value = null

    try {
      const params: Record<string, any> = {
        page: page.value,
        limit: limit.value,
        sort: sort.value,
        withSummary: 1,
      }
      if (search.value) params.search = search.value
      if (vatPayerFilter.value) params.vatPayer = vatPayerFilter.value
      if (hasInvoicesFilter.value) params.hasInvoices = hasInvoicesFilter.value
      if (sourceFilter.value) params.source = sourceFilter.value
      if (unpaidFilter.value) params.hasOpenBalance = 1
      if (overdueFilter.value) params.hasOverdue = 1
      if (inactiveFilter.value) params.anafInactive = 1
      if (noRecentFilter.value) params.noRecentInvoices = 1

      const response = await get<SupplierPaginatedResponse>('/v1/suppliers', params)
      if (mine !== fetchTicket) return
      items.value = response.data
      total.value = response.total
      page.value = response.page
      currency.value = response.currency || 'RON'
      hasForeignCurrencies.value = response.hasForeignCurrencies ?? false
      if (response.counts) counts.value = response.counts
      summary.value = response.summary ?? null
      rows.value = response.rows ?? {}
    }
    catch (err: any) {
      if (mine !== fetchTicket) return
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca furnizorii.'
      // A failed load shows no figures rather than the ones of the previous page.
      items.value = []
      total.value = 0
      summary.value = null
      rows.value = {}
    }
    finally {
      if (mine === fetchTicket) loading.value = false
    }
  }

  async function fetchSupplier(uuid: string): Promise<SupplierDetailResponse | null> {
    const { get } = useApi()
    try {
      return await get<SupplierDetailResponse>(`/v1/suppliers/${uuid}`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca furnizorul.'
      return null
    }
  }

  function setSearch(query: string) {
    search.value = query
    page.value = 1
  }

  function setPage(newPage: number) {
    page.value = newPage
  }

  async function createSupplier(payload: Record<string, any>): Promise<Supplier | null> {
    const { post } = useApi()
    try {
      const res = await post<{ supplier: Supplier }>('/v1/suppliers', payload)
      return res.supplier
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut crea furnizorul.'
      return null
    }
  }

  async function updateSupplier(uuid: string, payload: Record<string, any>): Promise<Supplier | null> {
    const { patch } = useApi()
    try {
      const res = await patch<{ supplier: Supplier }>(`/v1/suppliers/${uuid}`, payload)
      return res.supplier
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut actualiza furnizorul.'
      return null
    }
  }

  async function deleteSupplier(uuid: string): Promise<boolean> {
    const { del } = useApi()
    try {
      await del(`/v1/suppliers/${uuid}`)
      items.value = items.value.filter(i => i.id !== uuid)
      total.value = Math.max(0, total.value - 1)
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut sterge furnizorul.'
      return false
    }
  }

  async function bulkDelete(ids: string[]): Promise<{ deleted: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ deleted: number, errors: Array<{ id: string, error: string }> }>('/v1/suppliers/bulk-delete', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut sterge furnizorii in masa.'
      return null
    }
  }

  function $reset() {
    items.value = []
    loading.value = false
    error.value = null
    search.value = ''
    page.value = 1
    total.value = 0
    sort.value = 'openBalance'
    vatPayerFilter.value = ''
    hasInvoicesFilter.value = ''
    sourceFilter.value = ''
    unpaidFilter.value = false
    overdueFilter.value = false
    inactiveFilter.value = false
    noRecentFilter.value = false
    counts.value = null
    summary.value = null
    rows.value = {}
  }

  return {
    items, loading, error, search, page, limit, total, currency, hasForeignCurrencies,
    sort, vatPayerFilter, hasInvoicesFilter, sourceFilter,
    unpaidFilter, overdueFilter, inactiveFilter, noRecentFilter, counts, summary, rows,
    totalPages, hasNextPage, hasPreviousPage, isEmpty,
    fetchSuppliers, fetchSupplier, createSupplier, updateSupplier, deleteSupplier, bulkDelete, setSearch, setPage, $reset,
  }
})
