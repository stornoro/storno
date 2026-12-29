import { defineStore } from 'pinia'
import type { BulkEmailResult, Invoice, Payment, EmailLog, CreateInvoicePayload, UpdateInvoicePayload, ValidationResponse } from '~/types'
import type { InvoiceDirection, DocumentStatus, DocumentType } from '~/types/enums'
import { PAGINATION } from '~/utils/constants'

export interface InvoiceFilters {
  direction: InvoiceDirection | null
  status: DocumentStatus | null
  type: DocumentType | null
  search: string
  dateFrom: string | null
  dateTo: string | null
  isDuplicate: boolean | null
  isLateSubmission: boolean | null
  isPaid: boolean | null
  supplierId: string | null
  currency: string | null
  vatTotalMin: string | null
  vatTotalMax: string | null
  totalMin: string | null
  totalMax: string | null
  /** Quick filter on the balance: open, partly paid, overdue. */
  paymentState: InvoicePaymentStateFilter | null
  /** Quick filter on e-Factura, outgoing invoices only. */
  efacturaState: InvoiceEfacturaStateFilter | null
  seriesId: string | null
}

export type InvoicePaymentStateFilter = 'open' | 'partial' | 'overdue'
export type InvoiceEfacturaStateFilter = 'not_sent' | 'rejected'

/** Where an invoice stands with e-Factura, as the list endpoint reports it. */
export type InvoiceEfacturaState =
  | 'draft' | 'cancelled' | 'not_sent' | 'scheduled' | 'processing' | 'validated' | 'rejected'
  | 'received' | 'imported' | 'manual' | 'none'

/** Invoices behind each quick filter, for the direction and period of the list. */
export interface InvoiceListCounts {
  all: number
  draft: number
  open: number
  partial: number
  overdue: number
  /** Absent for incoming invoices. */
  notSent?: number
  rejected?: number
}

export interface InvoiceOpenBalance {
  currency: string
  amount: string
  invoiceCount: number
  overdueAmount: string
  overdueCount: number
  oldestOverdueDueDate: string | null
}

export interface InvoiceInvoicedNet {
  currency: string
  net: string
  invoiceCount: number
}

export interface InvoiceListDirectionSummary {
  /** Over every issue date, one entry per currency, the company currency first. */
  open: InvoiceOpenBalance[]
  /** In the selected period, one entry per currency. */
  invoiced: InvoiceInvoicedNet[]
}

export interface InvoiceListSummary {
  asOf: string
  period: { from: string | null, to: string | null }
  outgoing?: InvoiceListDirectionSummary
  incoming?: InvoiceListDirectionSummary
}

interface InvoiceTotals {
  subtotal: string
  vatTotal: string
  total: string
  receivable: string
  payable: string
}

interface InvoicePaginatedResponse {
  data: Invoice[]
  total: number
  page: number
  limit: number
  totalCapped?: boolean
  totals: InvoiceTotals | null
  currency: string
  distinctCurrencies: string[]
  summary?: InvoiceListSummary
  counts?: InvoiceListCounts
  efacturaStates?: Record<string, InvoiceEfacturaState>
}

export const useInvoiceStore = defineStore('invoices', () => {
  // ── State ──────────────────────────────────────────────────────────
  const items = ref<Invoice[]>([])
  const loading = ref(true)
  const error = ref<string | null>(null)

  const filters = ref<InvoiceFilters>({
    direction: null,
    status: null,
    type: null,
    search: '',
    dateFrom: null,
    dateTo: null,
    isDuplicate: null,
    isLateSubmission: null,
    isPaid: null,
    supplierId: null,
    currency: null,
    vatTotalMin: null,
    vatTotalMax: null,
    totalMin: null,
    totalMax: null,
    paymentState: null,
    efacturaState: null,
    seriesId: null,
  })

  const page = ref(1)
  const limit = ref(PAGINATION.DEFAULT_LIMIT)
  const total = ref(0)
  const totalCapped = ref(false)
  const totalsAvailable = ref(true)
  const sort = ref<string | null>('issueDate')
  const order = ref<'asc' | 'desc' | null>('desc')
  const totals = ref<InvoiceTotals>({ subtotal: '0.00', vatTotal: '0.00', total: '0.00', receivable: '0.00', payable: '0.00' })
  const activeCurrency = ref<string>('RON')
  const distinctCurrencies = ref<string[]>([])
  const summary = ref<InvoiceListSummary | null>(null)
  const counts = ref<InvoiceListCounts | null>(null)
  /** Invoice id to its e-Factura state, for the rows on the current page. */
  const efacturaStates = ref<Record<string, InvoiceEfacturaState>>({})

  // ── Getters ────────────────────────────────────────────────────────
  const totalPages = computed(() => Math.ceil(total.value / limit.value) || 1)

  const hasNextPage = computed(() => page.value < totalPages.value)
  const hasPreviousPage = computed(() => page.value > 1)

  const isEmpty = computed(() => !loading.value && items.value.length === 0)

  const activeFilterCount = computed(() => {
    let count = 0
    if (filters.value.direction) count++
    if (filters.value.status) count++
    if (filters.value.type) count++
    if (filters.value.search) count++
    if (filters.value.dateFrom || filters.value.dateTo) count++
    return count
  })

  // ── Actions ────────────────────────────────────────────────────────
  let fetchTicket = 0

  async function fetchInvoices(): Promise<void> {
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

      if (filters.value.direction) params.direction = filters.value.direction
      if (filters.value.status) params.status = filters.value.status
      if (filters.value.type) params.type = filters.value.type
      if (filters.value.search) params.search = filters.value.search
      if (filters.value.dateFrom) params.dateFrom = filters.value.dateFrom
      if (filters.value.dateTo) params.dateTo = filters.value.dateTo
      if (filters.value.isDuplicate !== null) params.isDuplicate = filters.value.isDuplicate
      if (filters.value.isLateSubmission !== null) params.isLateSubmission = filters.value.isLateSubmission
      if (filters.value.isPaid !== null) params.isPaid = filters.value.isPaid
      if (filters.value.supplierId) params.supplierId = filters.value.supplierId
      if (filters.value.currency) params.currency = filters.value.currency
      if (filters.value.vatTotalMin) params.vatTotalMin = filters.value.vatTotalMin
      if (filters.value.vatTotalMax) params.vatTotalMax = filters.value.vatTotalMax
      if (filters.value.totalMin) params.totalMin = filters.value.totalMin
      if (filters.value.totalMax) params.totalMax = filters.value.totalMax
      if (filters.value.paymentState) params.paymentState = filters.value.paymentState
      if (filters.value.efacturaState) params.efacturaState = filters.value.efacturaState
      if (filters.value.seriesId) params.seriesId = filters.value.seriesId
      if (sort.value) params.sort = sort.value
      if (order.value) params.order = order.value
      params.withSummary = 1

      const response = await get<InvoicePaginatedResponse>('/v1/invoices', params)
      if (mine !== fetchTicket) return

      items.value = response.data
      total.value = response.total
      // A search too common to count in a large company: the count stops at a cap and there are no totals.
      totalCapped.value = response.totalCapped === true
      totalsAvailable.value = response.totals != null
      page.value = response.page
      totals.value = response.totals ?? { subtotal: '0.00', vatTotal: '0.00', total: '0.00', receivable: '0.00', payable: '0.00' }
      activeCurrency.value = response.currency ?? 'RON'
      distinctCurrencies.value = response.distinctCurrencies ?? []
      summary.value = response.summary ?? null
      counts.value = response.counts ?? null
      efacturaStates.value = response.efacturaStates ?? {}
    }
    catch (err: any) {
      if (mine !== fetchTicket) return
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca facturile.'
      items.value = []
      total.value = 0
      // Figures from another filter set would read as current, so they go too.
      summary.value = null
      counts.value = null
      efacturaStates.value = {}
    }
    finally {
      if (mine === fetchTicket) loading.value = false
    }
  }

  async function downloadPdf(uuid: string): Promise<Blob | null> {
    const { apiFetch } = useApi()
    error.value = null
    try {
      return await apiFetch<Blob>(`/v1/invoices/${uuid}/pdf`, { method: 'GET', responseType: 'blob' })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut descărca PDF-ul.'
      return null
    }
  }

  async function fetchInvoice(uuid: string): Promise<Invoice | null> {
    const { get } = useApi()

    try {
      return await get<Invoice>(`/v1/invoices/${uuid}`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca factura.'
      return null
    }
  }

  async function fetchInvoiceEvents(uuid: string): Promise<any[]> {
    const { get } = useApi()

    try {
      return await get<any[]>(`/v1/invoices/${uuid}/events`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca evenimentele.'
      return []
    }
  }

  function setFilters(newFilters: Partial<InvoiceFilters>) {
    filters.value = { ...filters.value, ...newFilters }
    page.value = 1 // Reset to first page when filters change
  }

  function clearFilters() {
    filters.value = {
      direction: null,
      status: null,
      type: null,
      search: '',
      dateFrom: null,
      dateTo: null,
      isDuplicate: null,
      isLateSubmission: null,
      isPaid: null,
      supplierId: null,
      currency: null,
      vatTotalMin: null,
      vatTotalMax: null,
      totalMin: null,
      totalMax: null,
      paymentState: null,
      efacturaState: null,
      seriesId: null,
    }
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

  /** Issue the chitanță for a cash payment already recorded on the invoice (idempotent). */
  async function issuePaymentReceipt(invoiceId: string, paymentId: string, body: { seriesId?: string, date?: string } = {}): Promise<Payment | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<Payment>(`/v1/invoices/${invoiceId}/payments/${paymentId}/receipt`, body)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut emite chitanța.'
      return null
    }
  }

  async function downloadPaymentReceiptPdf(invoiceId: string, paymentId: string): Promise<Blob | null> {
    const { apiFetch } = useApi()
    error.value = null
    try {
      return await apiFetch<Blob>(`/v1/invoices/${invoiceId}/payments/${paymentId}/receipt/pdf`, { method: 'GET', responseType: 'blob' })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut descărca chitanța.'
      return null
    }
  }

  async function exportCsv(): Promise<Blob | null> {
    const { apiFetch } = useApi()
    error.value = null
    try {
      const params: Record<string, any> = {}
      if (filters.value.direction) params.direction = filters.value.direction
      if (filters.value.status) params.status = filters.value.status
      if (filters.value.dateFrom) params.dateFrom = filters.value.dateFrom
      if (filters.value.dateTo) params.dateTo = filters.value.dateTo

      return await apiFetch<Blob>('/v1/invoices/export/csv', {
        method: 'GET',
        params,
        responseType: 'blob',
      })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut exporta CSV-ul.'
      return null
    }
  }

  async function exportZip(invoiceIds: string[]): Promise<boolean> {
    const { post } = useApi()
    error.value = null
    try {
      await post('/v1/invoices/export/zip', { ids: invoiceIds })
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut exporta arhiva ZIP.'
      return false
    }
  }

  async function deleteAllPayments(uuid: string): Promise<boolean> {
    const { del } = useApi()
    error.value = null
    try {
      const payments = await fetchPayments(uuid)
      for (const payment of payments) {
        await del(`/v1/invoices/${uuid}/payments/${payment.id}`)
      }
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut sterge platile.'
      return false
    }
  }

  async function fetchPayments(uuid: string): Promise<Payment[]> {
    const { get } = useApi()
    try {
      return await get<Payment[]>(`/v1/invoices/${uuid}/payments`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca platile.'
      return []
    }
  }

  async function recordPayment(uuid: string, payload: { amount: string; paymentMethod: string; paymentDate?: string; reference?: string; notes?: string }): Promise<Payment | null> {
    const { post } = useApi()
    try {
      return await post<Payment>(`/v1/invoices/${uuid}/payments`, payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut inregistra plata.'
      return null
    }
  }

  async function deletePayment(uuid: string, paymentId: string): Promise<boolean> {
    const { del } = useApi()
    error.value = null
    try {
      await del(`/v1/invoices/${uuid}/payments/${paymentId}`)
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut sterge plata.'
      return false
    }
  }

  async function sendEmail(uuid: string, params: { to: string, subject?: string, body?: string, cc?: string[], bcc?: string[], templateId?: string }): Promise<EmailLog | null> {
    const { post } = useApi()
    error.value = null
    try {
      const payload: Record<string, any> = { to: params.to }
      if (params.subject) payload.subject = params.subject
      if (params.body) payload.body = params.body
      if (params.cc?.length) payload.cc = params.cc
      if (params.bcc?.length) payload.bcc = params.bcc
      if (params.templateId) payload.templateId = params.templateId
      return await post<EmailLog>(`/v1/invoices/${uuid}/email`, payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut trimite emailul.'
      return null
    }
  }

  /** Queues one email per invoice, to its client. The server takes at most 500 ids per call. */
  async function bulkEmail(ids: string[]): Promise<BulkEmailResult> {
    const { post } = useApi()
    const total: BulkEmailResult = { queued: 0, errors: [] }
    error.value = null
    for (let i = 0; i < ids.length; i += 500) {
      const chunk = ids.slice(i, i + 500)
      try {
        const result = await post<BulkEmailResult>('/v1/invoices/bulk-email', { ids: chunk })
        total.queued += result.queued
        total.errors.push(...result.errors)
      }
      catch (err: any) {
        error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut trimite facturile pe email.'
        // Keep what earlier chunks queued; the rest was not sent.
        const message = err?.data?.error || 'Nu s-au putut trimite facturile pe email.'
        total.errors.push(...ids.slice(i).map(id => ({ id, error: message })))
        break
      }
    }
    return total
  }

  async function fetchEmailLogs(uuid: string): Promise<EmailLog[]> {
    const { get } = useApi()
    try {
      return await get<EmailLog[]>(`/v1/invoices/${uuid}/emails`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut incarca emailurile.'
      return []
    }
  }

  async function fetchEmailDefaults(uuid: string): Promise<{ to: string | null, subject: string | null, body: string | null, templateId: string | null }> {
    const { get } = useApi()
    try {
      return await get<{ to: string | null, subject: string | null, body: string | null, templateId: string | null }>(`/v1/invoices/${uuid}/email-defaults`)
    }
    catch {
      return { to: null, subject: null, body: null, templateId: null }
    }
  }

  async function createInvoice(payload: CreateInvoicePayload): Promise<{ invoice: Invoice, validation: ValidationResponse } | null> {
    const { post } = useApi()
    try {
      return await post<{ invoice: Invoice, validation: ValidationResponse }>('/v1/invoices', payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut crea factura.'
      return null
    }
  }

  async function updateInvoice(uuid: string, payload: UpdateInvoicePayload): Promise<{ invoice: Invoice, validation: ValidationResponse } | null> {
    const { put } = useApi()
    try {
      return await put<{ invoice: Invoice, validation: ValidationResponse }>(`/v1/invoices/${uuid}`, payload)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut actualiza factura.'
      return null
    }
  }

  async function deleteInvoice(uuid: string): Promise<boolean> {
    const { del } = useApi()
    try {
      await del(`/v1/invoices/${uuid}`)
      // Optimistically remove from local list
      items.value = items.value.filter(i => i.id !== uuid)
      total.value = Math.max(0, total.value - 1)
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut sterge factura.'
      return false
    }
  }

  type IssueWarning = { code: string; message: string; creditLimit: string; outstanding: string; invoiceTotal: string; projected: string; currency: string }

  async function issueInvoice(uuid: string): Promise<{ status: string; number: string; efacturaDelayHours: number | null; scheduledSendAt: string | null; warning?: IssueWarning | null } | null> {
    const { post } = useApi()
    try {
      return await post<{ status: string; number: string; efacturaDelayHours: number | null; scheduledSendAt: string | null; warning?: IssueWarning | null }>(`/v1/invoices/${uuid}/issue`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut emite factura.'
      return null
    }
  }

  async function setOverdueReminders(uuid: string, enabled: boolean): Promise<Invoice | null> {
    const { post } = useApi()
    error.value = null
    try {
      return await post<Invoice>(`/v1/invoices/${uuid}/overdue-reminders`, { enabled })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut actualiza reamintirea.'
      return null
    }
  }

  async function submitInvoice(uuid: string): Promise<{ message: string; status: string } | null> {
    const { post } = useApi()
    try {
      return await post<{ message: string; status: string }>(`/v1/invoices/${uuid}/submit`)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut trimite factura.'
      return null
    }
  }

  async function cancelInvoice(uuid: string, reason?: string): Promise<Invoice | null> {
    const { post } = useApi()
    try {
      return await post<Invoice>(`/v1/invoices/${uuid}/cancel`, { reason })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut anula factura.'
      return null
    }
  }

  async function validateInvoice(uuid: string, mode: 'quick' | 'full' = 'quick'): Promise<ValidationResponse | null> {
    const { post } = useApi()
    try {
      return await post<ValidationResponse>(`/v1/invoices/${uuid}/validate`, { mode })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Validarea a esuat.'
      return null
    }
  }

  async function bulkFinalize(ids: string[]): Promise<{ issued: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ issued: number, errors: Array<{ id: string, error: string }> }>('/v1/invoices/bulk-finalize', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut finaliza facturile in masa.'
      return null
    }
  }

  async function bulkMarkPaid(ids: string[], paymentMethod = 'bank_transfer'): Promise<{ marked: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ marked: number, errors: Array<{ id: string, error: string }> }>('/v1/invoices/bulk-mark-paid', { ids, paymentMethod })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut marca facturile ca platite.'
      return null
    }
  }

  async function bulkDelete(ids: string[]): Promise<{ deleted: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ deleted: number, errors: Array<{ id: string, error: string }> }>('/v1/invoices/bulk-delete', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut sterge facturile in masa.'
      return null
    }
  }

  async function bulkCancel(ids: string[], reason?: string): Promise<{ cancelled: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ cancelled: number, errors: Array<{ id: string, error: string }> }>('/v1/invoices/bulk-cancel', { ids, reason })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut anula facturile in masa.'
      return null
    }
  }

  async function bulkMarkUnpaid(ids: string[]): Promise<{ unmarked: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ unmarked: number, errors: Array<{ id: string, error: string }> }>('/v1/invoices/bulk-mark-unpaid', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut marca facturile ca neplatite.'
      return null
    }
  }

  async function bulkStorno(ids: string[]): Promise<{ created: number, errors: Array<{ id: string, error: string }> } | null> {
    const { post } = useApi()
    try {
      return await post<{ created: number, errors: Array<{ id: string, error: string }> }>('/v1/invoices/bulk-storno', { ids })
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-au putut storna facturile in masa.'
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
    efacturaStates.value = {}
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
    totalCapped,
    totalsAvailable,
    sort,
    order,
    totals,
    activeCurrency,
    distinctCurrencies,
    summary,
    counts,
    efacturaStates,

    // Getters
    totalPages,
    hasNextPage,
    hasPreviousPage,
    isEmpty,
    activeFilterCount,

    // Actions
    fetchInvoices,
    fetchInvoice,
    fetchInvoiceEvents,
    setFilters,
    clearFilters,
    setPage,
    nextPage,
    previousPage,
    exportCsv,
    exportZip,
    downloadPdf,
    deleteAllPayments,
    fetchPayments,
    recordPayment,
    deletePayment,
    issuePaymentReceipt,
    downloadPaymentReceiptPdf,
    sendEmail,
    fetchEmailLogs,
    fetchEmailDefaults,
    createInvoice,
    updateInvoice,
    deleteInvoice,
    issueInvoice,
    setOverdueReminders,
    submitInvoice,
    cancelInvoice,
    validateInvoice,
    bulkFinalize,
    bulkMarkPaid,
    bulkMarkUnpaid,
    bulkDelete,
    bulkEmail,
    bulkCancel,
    bulkStorno,
    $reset,
  }
})
