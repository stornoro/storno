// Types and label helpers for /admin/health. Contract: backend AdminHealthController.

export const HEALTH_PROBLEMS = ['token', 'sync', 'spv', 'invoices', 'etransport', 'declarations'] as const
export type HealthProblem = typeof HEALTH_PROBLEMS[number]

export const HEALTH_FAILURE_KINDS = ['webhook', 'import', 'backup', 'push'] as const
export type HealthFailureKind = typeof HEALTH_FAILURE_KINDS[number]

export const HEALTH_TABS = ['anaf', 'queue', 'failures'] as const
export type HealthTab = typeof HEALTH_TABS[number]

// Backend defaults (AdminHealthService::ANAF_WINDOW_DAYS / FAILURES_WINDOW_DAYS), used before
// /summary answers and to keep the default out of the URL.
export const HEALTH_ANAF_DEFAULT_DAYS = 30
export const HEALTH_FAILURES_DEFAULT_DAYS = 7
export const HEALTH_DAY_OPTIONS = [7, 30, 90]

export type TokenState = 'none' | 'valid' | 'expiring' | 'expired'

export interface HealthSummary {
  anaf: {
    tokensExpired: number
    tokensExpiringSoon: number
    companiesTokenExpired: number
    companiesTokenExpiringSoon: number
    companiesSyncStale: number
    companiesSpvError: number
    invoicesRejected: number
    einvoiceSubmissionsFailed: number
    etransportFailed: number
    declarationsFailed: number
  }
  queue: { failed: number, pending: number | null }
  failures: Record<HealthFailureKind, number>
  windows: { anafDays: number, failuresDays: number, tokenExpiringDays: number, syncStaleHours: number }
  generatedAt: string
}

export interface AnafHealthRow {
  company: { id: string, name: string, cif: number }
  organization: { id: string, name: string, ownerEmail: string | null, ownerId: string | null }
  problems: HealthProblem[]
  token: { state: TokenState, expireAt: string | null, lastUsedAt: string | null, exclusive: boolean }
  sync: { enabled: boolean, lastSyncedAt: string | null, stale: boolean }
  spv: { accessError: string | null, accessErrorAt: string | null }
  invoices: { rejected: number, lastError: string | null }
  einvoiceSubmissions: { failed: number, lastError: string | null }
  etransport: { failed: number, lastError: string | null }
  declarations: { failed: number, lastError: string | null }
}

export interface AnafTokenCandidate {
  id: string
  label: string | null
  userEmail: string
  state: TokenState
  expireAt: string | null
  lastUsedAt: string | null
  exclusive: boolean
  hasRefreshToken: boolean
  validatedForCif: boolean
}

interface HealthDocumentBase {
  id: string
  number: string | null
  date: string | null
  status: string
  errorMessage: string | null
  updatedAt: string | null
}

export interface AnafHealthDetail extends Omit<AnafHealthRow, 'token'> {
  token: AnafHealthRow['token'] & { candidates: AnafTokenCandidate[] }
  days: number
  documents: {
    invoices: (HealthDocumentBase & { anafStatus: string | null })[]
    einvoiceSubmissions: (HealthDocumentBase & { invoiceId: string, provider: string | null })[]
    etransport: (HealthDocumentBase & { uploadId: string | null })[]
    declarations: (HealthDocumentBase & { type: string, year: number, month: number, periodType: string | null })[]
  }
}

export interface QueueHealth {
  failed: number
  pending: number | null
  asyncTransport: 'doctrine' | 'redis' | 'unknown'
  messages: {
    id: number
    messageClass: string | null
    failedAt: string | null
    errorClass: string | null
    errorMessage: string | null
    retryCount: number
    originalTransport: string | null
  }[]
  byClass: { messageClass: string, count: number }[]
  byClassScanned: number
  byClassTruncated: boolean
}

export interface FailureRow {
  id: string
  kind: HealthFailureKind
  status: string
  occurredAt: string | null
  error: string | null
  organization: { id: string, name: string } | null
  company: { id: string, name: string, cif: number } | null
  user: { id: string, email: string } | null
  details: Record<string, any>
}

export interface Paged<T> {
  data: T[]
  total: number
  page: number
  limit: number
  days: number
}

export function shortClassName(fqcn: string | null | undefined): string {
  if (!fqcn) return '-'
  const idx = fqcn.lastIndexOf('\\')
  return idx >= 0 ? fqcn.substring(idx + 1) : fqcn
}

export function tokenStateColor(state: TokenState): 'success' | 'warning' | 'error' | 'neutral' {
  switch (state) {
    case 'valid': return 'success'
    case 'expiring': return 'warning'
    case 'expired': return 'error'
    default: return 'neutral'
  }
}

export function useAdminHealthLabels() {
  const { t } = useI18n()

  // Romanian puts "de" between the number and the noun from 20 up ("7 zile", "30 de zile").
  function needsDe(n: number): boolean {
    const r = n % 100
    return n !== 0 && (r === 0 || r >= 20)
  }

  function days(n: number): string {
    if (n === 1) return t('admin.health.oneDay')
    return t(needsDe(n) ? 'admin.health.daysDe' : 'admin.health.days', { n })
  }

  function hours(n: number): string {
    if (n === 1) return t('admin.health.oneHour')
    return t(needsDe(n) ? 'admin.health.hoursDe' : 'admin.health.hours', { n })
  }

  function lastDays(n: number): string {
    if (n === 1) return t('admin.health.lastDay')
    return t('admin.health.lastWindow', { window: days(n) })
  }

  function dayOptions(current: number) {
    const values = HEALTH_DAY_OPTIONS.includes(current) ? HEALTH_DAY_OPTIONS : [...HEALTH_DAY_OPTIONS, current].sort((a, b) => a - b)
    return values.map((v) => {
      const label = lastDays(v)
      return { label: label.charAt(0).toUpperCase() + label.slice(1), value: v }
    })
  }

  function problemLabel(p: HealthProblem): string {
    return t(`admin.health.problems.${p}`)
  }

  function kindLabel(k: HealthFailureKind): string {
    return t(`admin.health.kinds.${k}`)
  }

  function tokenStateLabel(s: TokenState): string {
    return t(`admin.health.tokenStates.${s}`)
  }

  const { dateTime, date, relative } = useAdminDates()

  return { days, hours, lastDays, dayOptions, problemLabel, kindLabel, tokenStateLabel, dateTime, date, relative }
}
