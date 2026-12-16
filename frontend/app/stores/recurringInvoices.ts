import { defineStore } from 'pinia'
import type { RecurringInvoice, CreateRecurringInvoicePayload, UpdateRecurringInvoicePayload } from '~/types'
import { PAGINATION } from '~/utils/constants'

export interface RecurringInvoiceFilters {
  search: string
  isActive: boolean | null
  frequency: string | null
  /** `soon`: active and due within 7 days. `past`: active and the next issue date has gone by. */
  due: '' | 'soon' | 'past'
  /** Only templates whose latest attempt to issue failed. */
  failed: boolean
}

/** A row of the list: the template plus its latest failed attempt, if any. */
export type RecurringListRow = RecurringInvoice & {
  lastFailedAt?: string | null
  lastFailureReason?: string | null
}

export interface RecurringCurrencyAmount {
  currency: string
  amount: string
}

export interface RecurringSummaryItem {
  id: string
  reference: string | null
  clientName: string | null
}

export interface RecurringListSummary {
  /** Estimated amounts with VAT, one entry per currency, largest first. */
  active: { count: number, monthlyTotals: RecurringCurrencyAmount[] }
  dueSoon: { count: number, totals: RecurringCurrencyAmount[], next: (RecurringSummaryItem & { nextIssuanceDate: string }) | null }
  failed: { count: number, latest: (RecurringSummaryItem & { lastFailedAt: string | null, lastFailureReason: string | null }) | null }
}

export interface RecurringListCounts {
  all: number
  active: number
  paused: number
  dueSoon: number
  overdue: number
  failed: number
}

export interface RecurringBulkError { id: string, error: string }

interface RecurringInvoicePaginatedResponse {
  data: RecurringListRow[]
  total: number
  page: number
  limit: number
  summary?: RecurringListSummary
  counts?: RecurringListCounts
}

function emptyFilters(): RecurringInvoiceFilters {
  return { search: '', isActive: null, frequency: null, due: '', failed: false }
}

export const useRecurringInvoiceStore = defineStore('recurringInvoices', () => {
  const items = ref<RecurringListRow[]>([])
  const loading = ref(true)
  const error = ref<string | null>(null)

  const filters = ref<RecurringInvoiceFilters>(emptyFilters())
  /** Company-wide blocks and chip counts; kept from the last answer that had them. */
  const summary = ref<RecurringListSummary | null>(null)
  const counts = ref<RecurringListCounts | null>(null)

  const page = ref(1)
  const limit = ref(PAGINATION.DEFAULT_LIMIT)
  const total = ref(0)

  const totalPages = computed(() => Math.ceil(total.value / limit.value) || 1)
  const isEmpty = computed(() => !loading.value && items.value.length === 0)

  let fetchTicket = 0

  async function fetchRecurringInvoices(): Promise<void> {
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

      if (filters.value.search) params.search = filters.value.search
      if (filters.value.isActive !== null) params.isActive = filters.value.isActive
      if (filters.value.frequency) params.frequency = filters.value.frequency
      if (filters.value.due) params.due = filters.value.due
      if (filters.value.failed) params.failed = 1
      params.withSummary = 1

      const response = await get<RecurringInvoicePaginatedResponse>('/v1/recurring-invoices', params)
      if (mine !== fetchTicket) return

      items.value = response.data
      total.value = response.total
      page.value = response.page
      if (response.summary) summary.value = response.summary
      if (response.counts) counts.value = response.counts
    }
    catch (err: any) {
      if (mine !== fetchTicket) return
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca facturile recurente.'
      items.value = []
      total.value = 0
    }
    finally {
      if (mine === fetchTicket) loading.value = false
    }
  }

  async function fetchRecurringInvoice(uuid: string): Promise<RecurringInvoice | null> {
    const { get } = useApi()

    try {
      return await get<RecurringInvoice>(`/v1/recurring-invoices/${uuid}`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca factura recurenta.'
      return null
    }
  }

  async function createRecurringInvoice(payload: CreateRecurringInvoicePayload): Promise<RecurringInvoice | null> {
    const { post } = useApi()
    try {
      return await post<RecurringInvoice>('/v1/recurring-invoices', payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut crea factura recurenta.'
      return null
    }
  }

  async function updateRecurringInvoice(uuid: string, payload: UpdateRecurringInvoicePayload): Promise<RecurringInvoice | null> {
    const { put } = useApi()
    try {
      return await put<RecurringInvoice>(`/v1/recurring-invoices/${uuid}`, payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut actualiza factura recurenta.'
      return null
    }
  }

  async function deleteRecurringInvoice(uuid: string): Promise<boolean> {
    const { del } = useApi()
    try {
      await del(`/v1/recurring-invoices/${uuid}`)
      items.value = items.value.filter(i => i.id !== uuid)
      total.value = Math.max(0, total.value - 1)
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut sterge factura recurenta.'
      return false
    }
  }

  async function issueNow(uuid: string): Promise<{ invoiceId: string, invoiceNumber: string, documentType: string } | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<{ invoiceId: string, invoiceNumber: string, documentType: string }>(`/v1/recurring-invoices/${uuid}/issue-now`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut emite factura recurenta.'
      return null
    }
  }

  async function toggleRecurringInvoice(uuid: string): Promise<RecurringInvoice | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<RecurringInvoice>(`/v1/recurring-invoices/${uuid}/toggle`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut comuta factura recurenta.'
      return null
    }
  }

  async function bulkDelete(ids: string[]): Promise<{ deleted: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<{ deleted: number, errors: Array<{ id: string, error: string }> }>('/v1/recurring-invoices/bulk-delete', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut sterge facturile recurente in masa.'
      return null
    }
  }

  async function bulkIssueNow(ids: string[]): Promise<{ issued: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<{ issued: number, errors: Array<{ id: string, error: string }> }>('/v1/recurring-invoices/bulk-issue-now', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut emite facturile recurente in masa.'
      return null
    }
  }

  async function bulkToggleActive(ids: string[], isActive: boolean): Promise<{ updated: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<{ updated: number, errors: Array<{ id: string, error: string }> }>('/v1/recurring-invoices/bulk-toggle-active', { ids, isActive })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut comuta facturile recurente in masa.'
      return null
    }
  }

  function setFilters(newFilters: Partial<RecurringInvoiceFilters>) {
    filters.value = { ...filters.value, ...newFilters }
    page.value = 1
  }

  function $reset() {
    items.value = []
    loading.value = false
    error.value = null
    page.value = 1
    total.value = 0
    filters.value = emptyFilters()
    summary.value = null
    counts.value = null
  }

  return {
    items,
    loading,
    error,
    filters,
    page,
    limit,
    total,
    summary,
    counts,
    totalPages,
    isEmpty,
    fetchRecurringInvoices,
    fetchRecurringInvoice,
    createRecurringInvoice,
    updateRecurringInvoice,
    deleteRecurringInvoice,
    bulkDelete,
    bulkIssueNow,
    bulkToggleActive,
    issueNow,
    toggleRecurringInvoice,
    setFilters,
    $reset,
  }
})
