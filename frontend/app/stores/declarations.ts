import { defineStore } from 'pinia'
import type { TaxDeclaration, CreateDeclarationPayload, AnafFormVersions, FiscalCalendarItem } from '~/types'
import type { DeclarationType, DeclarationStatus } from '~/types/enums'

/** The status chips of the page; each covers several declaration statuses (see the backend overview). */
export type DeclarationState = 'draft' | 'processing' | 'rejected' | 'accepted'
/** The state of an obligation due soon, as matched with the declarations in Storno. */
export type ObligationState = DeclarationState | 'missing' | 'untracked'

export const DECLARATION_STATE_STATUSES: Record<DeclarationState, string[]> = {
  draft: ['draft', 'validated', 'queued', 'error'],
  processing: ['submitted', 'processing'],
  rejected: ['rejected'],
  accepted: ['accepted'],
}

export function declarationStateOf(status: string): DeclarationState {
  for (const [state, statuses] of Object.entries(DECLARATION_STATE_STATUSES)) {
    if (statuses.includes(status)) return state as DeclarationState
  }
  return 'draft'
}

export interface DeclarationPeriod {
  kind: 'monthly' | 'quarterly' | 'annual'
  year: number
  month?: number
  quarter?: number
  endMonth: number
}

export interface DueNextItem extends FiscalCalendarItem {
  state: ObligationState
  declarationId: string | null
  declarationStatus: DeclarationStatus | null
}

export interface RejectedDeclaration {
  id: string
  type: DeclarationType
  period: DeclarationPeriod
  rejectedAt: string | null
  dueDate: string | null
  followUp: { id: string, status: DeclarationStatus } | null
}

export interface DeclarationRow extends TaxDeclaration {
  period: DeclarationPeriod
  dueDate: string | null
  filedAt: string | null
  registrationNumber: string | null
  uploadIndex: string | null
  hasRecipisa: boolean
  rejectedAt: string | null
}

export interface DeclarationPeriodGroup {
  year: number
  month: number
  expected: { total: number, found: number, rejected: number, missing: string[] } | null
  items: DeclarationRow[]
}

export interface DeclarationStateCounts {
  all: number
  draft: number
  processing: number
  rejected: number
  accepted: number
}

interface DeclarationOverviewResponse {
  dueNext: { from: string, days: number, items: DueNextItem[] }
  rejected: RejectedDeclaration[]
  spv: { lastCheckedAt: string } | null
  counts: DeclarationStateCounts
  groups: DeclarationPeriodGroup[]
  page: number
  limit: number
  totalPeriods: number
}

/** The year of the last month that ended: in January the declarations being filed are for the previous year. */
function defaultYear(): number {
  const now = new Date()
  return now.getMonth() === 0 ? now.getFullYear() - 1 : now.getFullYear()
}

export const useDeclarationStore = defineStore('declarations', () => {
  // ── State ──────────────────────────────────────────────────────────
  /** ANAF form versions (validator/PDF) and what changed lately; public, cached */
  const formVersions = ref<AnafFormVersions | null>(null)
  async function fetchFormVersions(): Promise<void> {
    try {
      const { get } = useApi()
      formVersions.value = await get<AnafFormVersions>('/v1/public/declarations/form-versions')
    } catch {
      formVersions.value = null
    }
  }

  /** Days ahead the "due next" block looks. */
  const horizonDays = ref(14)
  const typeFilter = ref<DeclarationType | null>(null)
  const yearFilter = ref<number | null>(defaultYear())
  const stateFilter = ref<DeclarationState | null>(null)
  /** Reporting periods per page; "show older months" loads the next page below. */
  const limit = ref(6)
  const page = ref(1)

  const dueNext = ref<DueNextItem[]>([])
  const rejected = ref<RejectedDeclaration[]>([])
  const spv = ref<{ lastCheckedAt: string } | null>(null)
  const counts = ref<DeclarationStateCounts | null>(null)
  const groups = ref<DeclarationPeriodGroup[]>([])
  const totalPeriods = ref(0)

  const loading = ref(true)
  const loadingMore = ref(false)
  /** The last load failed; `error` holds the server's reason when it gave one. */
  const failed = ref(false)
  const error = ref<string | null>(null)

  // ── Getters ────────────────────────────────────────────────────────
  /** Every declaration currently shown, across the period groups (for selection and bulk actions). */
  const items = computed<DeclarationRow[]>(() => groups.value.flatMap(g => g.items))
  const hasMorePeriods = computed(() => groups.value.length < totalPeriods.value)
  const isEmpty = computed(() => !loading.value && !failed.value && groups.value.length === 0)

  // ── Actions ────────────────────────────────────────────────────────
  let fetchTicket = 0

  function params(forPage: number): Record<string, any> {
    const p: Record<string, any> = { days: horizonDays.value, page: forPage, limit: limit.value }
    if (typeFilter.value) p.type = typeFilter.value
    if (yearFilter.value) p.year = yearFilter.value
    if (stateFilter.value) p.state = stateFilter.value
    return p
  }

  /** Loads the first page of periods and everything above the list. A failure clears the rows. */
  async function fetchOverview(): Promise<void> {
    const { get } = useApi()
    // A slow answer to an older request must not overwrite a newer one.
    const mine = ++fetchTicket
    loading.value = true
    failed.value = false
    error.value = null
    page.value = 1

    try {
      const res = await get<DeclarationOverviewResponse>('/v1/declarations/overview', params(1))
      if (mine !== fetchTicket) return
      dueNext.value = res.dueNext?.items ?? []
      rejected.value = res.rejected ?? []
      spv.value = res.spv ?? null
      counts.value = res.counts ?? null
      groups.value = res.groups ?? []
      totalPeriods.value = res.totalPeriods ?? 0
    } catch (err: any) {
      if (mine !== fetchTicket) return
      failed.value = true
      error.value = err?.data?.error ? translateApiError(err.data.error) : null
      dueNext.value = []
      rejected.value = []
      counts.value = null
      groups.value = []
      totalPeriods.value = 0
    } finally {
      if (mine === fetchTicket) loading.value = false
    }
  }

  /** Appends the next page of periods. Returns false when the request failed. */
  async function loadMorePeriods(): Promise<boolean> {
    if (!hasMorePeriods.value || loadingMore.value) return true
    const { get } = useApi()
    const mine = fetchTicket
    loadingMore.value = true
    try {
      const res = await get<DeclarationOverviewResponse>('/v1/declarations/overview', params(page.value + 1))
      if (mine !== fetchTicket) return true
      page.value += 1
      groups.value = [...groups.value, ...(res.groups ?? [])]
      totalPeriods.value = res.totalPeriods ?? totalPeriods.value
      return true
    } catch {
      return false
    } finally {
      loadingMore.value = false
    }
  }

  /** Filters always start again from the newest period. */
  function setFilters(next: { type?: DeclarationType | null, year?: number | null, state?: DeclarationState | null }): void {
    if (next.type !== undefined) typeFilter.value = next.type
    if (next.year !== undefined) yearFilter.value = next.year
    if (next.state !== undefined) stateFilter.value = next.state
    fetchOverview()
  }

  function $reset(): void {
    fetchTicket++
    typeFilter.value = null
    yearFilter.value = defaultYear()
    stateFilter.value = null
    page.value = 1
    dueNext.value = []
    rejected.value = []
    spv.value = null
    counts.value = null
    groups.value = []
    totalPeriods.value = 0
    failed.value = false
    error.value = null
    loading.value = true
  }

  async function fetchDeclaration(uuid: string): Promise<TaxDeclaration | null> {
    const { get } = useApi()
    try {
      return await get<TaxDeclaration>(`/v1/declarations/${uuid}`)
    } catch {
      return null
    }
  }

  async function createDeclaration(payload: CreateDeclarationPayload): Promise<TaxDeclaration> {
    const { post } = useApi()
    return await post<TaxDeclaration>('/v1/declarations', payload)
  }

  async function updateDeclaration(uuid: string, data: Record<string, unknown>): Promise<TaxDeclaration> {
    const { patch } = useApi()
    return await patch<TaxDeclaration>(`/v1/declarations/${uuid}`, data)
  }

  async function deleteDeclaration(uuid: string): Promise<void> {
    const { del } = useApi()
    await del(`/v1/declarations/${uuid}`)
  }

  async function bulkDeleteDeclarations(ids: string[]): Promise<{ deleted: number }> {
    const { post } = useApi()
    return await post<{ deleted: number }>('/v1/declarations/bulk-delete', { ids })
  }

  async function bulkValidateDeclarations(ids: string[]): Promise<{ validated: number; errors: Array<{ id: string; error: string }> }> {
    const { post } = useApi()
    return await post<{ validated: number; errors: Array<{ id: string; error: string }> }>('/v1/declarations/batch-validate', { ids })
  }

  async function recalculateDeclaration(uuid: string): Promise<TaxDeclaration> {
    const { post } = useApi()
    return await post<TaxDeclaration>(`/v1/declarations/${uuid}/recalculate`)
  }

  async function validateDeclaration(uuid: string): Promise<TaxDeclaration> {
    const { post } = useApi()
    return await post<TaxDeclaration>(`/v1/declarations/${uuid}/validate`)
  }

  async function submitDeclaration(uuid: string): Promise<TaxDeclaration> {
    const { post } = useApi()
    return await post<TaxDeclaration>(`/v1/declarations/${uuid}/submit`)
  }

  async function uploadXml(file: File): Promise<TaxDeclaration> {
    const { apiFetch } = useApi()
    const formData = new FormData()
    formData.append('file', file)
    return await apiFetch<TaxDeclaration>('/v1/declarations/upload', {
      method: 'POST',
      body: formData,
    })
  }

  async function bulkSubmit(ids: string[]): Promise<{ submitted: number }> {
    const { post } = useApi()
    return await post<{ submitted: number }>('/v1/declarations/bulk-submit', { ids })
  }

  async function syncFromAnaf(year: number): Promise<void> {
    const { post } = useApi()
    await post('/v1/declarations/sync', { year })
  }

  async function refreshStatuses(): Promise<void> {
    const { post } = useApi()
    await post('/v1/declarations/refresh-statuses')
  }

  return {
    formVersions,
    fetchFormVersions,
    horizonDays,
    typeFilter,
    yearFilter,
    stateFilter,
    limit,
    page,
    dueNext,
    rejected,
    spv,
    counts,
    groups,
    totalPeriods,
    loading,
    loadingMore,
    failed,
    error,
    items,
    hasMorePeriods,
    isEmpty,
    fetchOverview,
    loadMorePeriods,
    setFilters,
    $reset,
    fetchDeclaration,
    createDeclaration,
    updateDeclaration,
    deleteDeclaration,
    bulkDeleteDeclarations,
    bulkValidateDeclarations,
    recalculateDeclaration,
    validateDeclaration,
    submitDeclaration,
    uploadXml,
    bulkSubmit,
    syncFromAnaf,
    refreshStatuses,
  }
})
