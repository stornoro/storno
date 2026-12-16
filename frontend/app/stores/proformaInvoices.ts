import { defineStore } from 'pinia'
import type { ProformaInvoice, CreateProformaPayload, UpdateProformaPayload, Invoice } from '~/types'
import type { ProformaStatus } from '~/types/enums'
import { PAGINATION } from '~/utils/constants'

export interface ProformaFilters {
  status: ProformaStatus | null
  search: string
  dateFrom: string | null
  dateTo: string | null
  currency: string | null
  convertedToInvoice: '' | 'yes' | 'no'
  /** `unresolved`: past the validity date and not converted, cancelled or rejected. */
  expired: '' | 'yes' | 'no' | 'unresolved'
  /** Valid until a date from today to 7 days ahead, still open. */
  expiringSoon: boolean
}

/** A row of the list: the proforma plus the invoice made from it. */
export type ProformaListRow = ProformaInvoice & {
  convertedInvoiceId?: string | null
  convertedInvoiceNumber?: string | null
}

export interface ProformaCurrencyAmount {
  currency: string
  amount: string
}

export interface ProformaSummaryBlock {
  count: number
  /** One entry per currency, largest first. Never added across currencies. */
  totals: ProformaCurrencyAmount[]
}

export interface ProformaListSummary {
  awaitingResponse: ProformaSummaryBlock
  acceptedNotInvoiced: ProformaSummaryBlock
  expiringSoon: ProformaSummaryBlock & { firstValidUntil: string | null }
}

export interface ProformaListCounts {
  all: number
  drafts: number
  awaitingResponse: number
  acceptedNotInvoiced: number
  expiringSoon: number
  expired: number
  invoiced: number
}

interface DocumentTotals {
  subtotal: string
  vatTotal: string
  total: string
}

interface ProformaPaginatedResponse {
  data: ProformaListRow[]
  total: number
  page: number
  limit: number
  totals: DocumentTotals
  currency: string
  distinctCurrencies: string[]
  summary?: ProformaListSummary
  counts?: ProformaListCounts
}

function emptyFilters(): ProformaFilters {
  return {
    status: null,
    search: '',
    dateFrom: null,
    dateTo: null,
    currency: null,
    convertedToInvoice: '',
    expired: '',
    expiringSoon: false,
  }
}

export const useProformaInvoiceStore = defineStore('proformaInvoices', () => {
  // ── State ──────────────────────────────────────────────────────────
  const items = ref<ProformaListRow[]>([])
  const loading = ref(true)
  const error = ref<string | null>(null)

  const filters = ref<ProformaFilters>(emptyFilters())
  /** Company-wide blocks and chip counts; kept from the last answer that had them. */
  const summary = ref<ProformaListSummary | null>(null)
  const counts = ref<ProformaListCounts | null>(null)

  const page = ref(1)
  const limit = ref(PAGINATION.DEFAULT_LIMIT)
  const total = ref(0)
  const totals = ref<DocumentTotals>({ subtotal: '0.00', vatTotal: '0.00', total: '0.00' })
  const activeCurrency = ref<string>('RON')
  const distinctCurrencies = ref<string[]>([])
  const sort = ref<string | null>(null)
  const order = ref<'asc' | 'desc' | null>(null)

  // ── Getters ────────────────────────────────────────────────────────
  const totalPages = computed(() => Math.ceil(total.value / limit.value) || 1)
  const hasNextPage = computed(() => page.value < totalPages.value)
  const hasPreviousPage = computed(() => page.value > 1)
  const isEmpty = computed(() => !loading.value && items.value.length === 0)

  const activeFilterCount = computed(() => {
    let count = 0
    if (filters.value.status) count++
    if (filters.value.search) count++
    if (filters.value.dateFrom || filters.value.dateTo) count++
    return count
  })

  // ── Actions ────────────────────────────────────────────────────────
  let fetchTicket = 0

  async function fetchProformas(): Promise<void> {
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

      if (filters.value.status) params.status = filters.value.status
      if (filters.value.search) params.search = filters.value.search
      if (filters.value.dateFrom) params.dateFrom = filters.value.dateFrom
      if (filters.value.dateTo) params.dateTo = filters.value.dateTo
      if (filters.value.currency) params.currency = filters.value.currency
      if (filters.value.convertedToInvoice) params.convertedToInvoice = filters.value.convertedToInvoice
      if (filters.value.expired) params.expired = filters.value.expired
      if (filters.value.expiringSoon) params.expiringSoon = 1
      if (sort.value) params.sort = sort.value
      if (order.value) params.order = order.value
      params.withSummary = 1

      const response = await get<ProformaPaginatedResponse>('/v1/proforma-invoices', params)
      if (mine !== fetchTicket) return

      items.value = response.data
      total.value = response.total
      page.value = response.page
      totals.value = response.totals ?? { subtotal: '0.00', vatTotal: '0.00', total: '0.00' }
      activeCurrency.value = response.currency ?? 'RON'
      distinctCurrencies.value = response.distinctCurrencies ?? []
      if (response.summary) summary.value = response.summary
      if (response.counts) counts.value = response.counts
    }
    catch (err: any) {
      if (mine !== fetchTicket) return
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca profacturile.'
      items.value = []
      total.value = 0
    }
    finally {
      if (mine === fetchTicket) loading.value = false
    }
  }

  async function fetchProforma(uuid: string): Promise<ProformaInvoice | null> {
    const { get } = useApi()

    try {
      return await get<ProformaInvoice>(`/v1/proforma-invoices/${uuid}`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca profactura.'
      return null
    }
  }

  async function createProforma(payload: CreateProformaPayload): Promise<ProformaInvoice | null> {
    const { post } = useApi()
    try {
      return await post<ProformaInvoice>('/v1/proforma-invoices', payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut crea profactura.'
      return null
    }
  }

  async function updateProforma(uuid: string, payload: UpdateProformaPayload): Promise<ProformaInvoice | null> {
    const { put } = useApi()
    try {
      return await put<ProformaInvoice>(`/v1/proforma-invoices/${uuid}`, payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut actualiza profactura.'
      return null
    }
  }

  async function deleteProforma(uuid: string): Promise<boolean> {
    const { del } = useApi()
    try {
      await del(`/v1/proforma-invoices/${uuid}`)
      items.value = items.value.filter(i => i.id !== uuid)
      total.value = Math.max(0, total.value - 1)
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut sterge profactura.'
      return false
    }
  }

  async function sendProforma(uuid: string): Promise<ProformaInvoice | null> {
    const { post } = useApi()
    try {
      return await post<ProformaInvoice>(`/v1/proforma-invoices/${uuid}/send`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut trimite profactura.'
      return null
    }
  }

  async function acceptProforma(uuid: string): Promise<ProformaInvoice | null> {
    const { post } = useApi()
    try {
      return await post<ProformaInvoice>(`/v1/proforma-invoices/${uuid}/accept`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut accepta profactura.'
      return null
    }
  }

  async function rejectProforma(uuid: string): Promise<ProformaInvoice | null> {
    const { post } = useApi()
    try {
      return await post<ProformaInvoice>(`/v1/proforma-invoices/${uuid}/reject`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut respinge profactura.'
      return null
    }
  }

  async function cancelProforma(uuid: string): Promise<ProformaInvoice | null> {
    const { post } = useApi()
    try {
      return await post<ProformaInvoice>(`/v1/proforma-invoices/${uuid}/cancel`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut anula profactura.'
      return null
    }
  }

  async function convertToInvoice(uuid: string): Promise<Invoice | null> {
    const { post } = useApi()
    try {
      return await post<Invoice>(`/v1/proforma-invoices/${uuid}/convert`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut converti profactura.'
      return null
    }
  }

  function setFilters(newFilters: Partial<ProformaFilters>) {
    filters.value = { ...filters.value, ...newFilters }
    page.value = 1
  }

  function clearFilters() {
    filters.value = emptyFilters()
    page.value = 1
  }

  function setPage(newPage: number) {
    page.value = newPage
  }

  async function bulkDelete(ids: string[]): Promise<{ deleted: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ deleted: number, errors: Array<{ id: string, error: string }> }>('/v1/proforma-invoices/bulk-delete', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut sterge profacturile in masa.'
      return null
    }
  }

  function $reset() {
    items.value = []
    loading.value = false
    error.value = null
    page.value = 1
    total.value = 0
    sort.value = null
    order.value = null
    summary.value = null
    counts.value = null
    clearFilters()
  }

  return {
    // State
    items,
    loading,
    error,
    filters,
    page,
    limit,
    total,
    totals,
    activeCurrency,
    distinctCurrencies,
    sort,
    order,
    summary,
    counts,

    // Getters
    totalPages,
    hasNextPage,
    hasPreviousPage,
    isEmpty,
    activeFilterCount,

    // Actions
    fetchProformas,
    fetchProforma,
    createProforma,
    updateProforma,
    deleteProforma,
    bulkDelete,
    sendProforma,
    acceptProforma,
    rejectProforma,
    cancelProforma,
    convertToInvoice,
    setFilters,
    clearFilters,
    setPage,
    $reset,
  }
})
