// Helpers shared by the super admin pages under /admin.

export const ADMIN_SETTABLE_PLANS = ['freemium', 'starter', 'professional', 'business'] as const
export type AdminPlan = typeof ADMIN_SETTABLE_PLANS[number]

type BadgeColor = 'success' | 'warning' | 'error' | 'neutral' | 'info' | 'primary'

export function adminPlanColor(plan: string | null | undefined): BadgeColor {
  switch (plan) {
    case 'starter': return 'info'
    case 'professional': return 'success'
    case 'business': return 'warning'
    default: return 'neutral'
  }
}

export function adminSubscriptionColor(status: string | null | undefined): BadgeColor {
  switch (status) {
    case 'active': return 'success'
    case 'trialing': return 'info'
    case 'past_due':
    case 'unpaid': return 'warning'
    case 'canceled':
    case 'incomplete_expired': return 'error'
    default: return 'neutral'
  }
}

// Plan limits: the backend uses 0 or 999999 for "no limit".
export function adminIsUnlimited(limit: number | null | undefined): boolean {
  return limit == null || limit <= 0 || limit >= 999999
}

/** The `error` string of a failed API call, or the fallback. */
export function adminApiError(e: unknown, fallback: string): string {
  const err = e as { data?: { error?: unknown }, response?: { _data?: { error?: unknown } } } | null
  const msg = err?.data?.error ?? err?.response?._data?.error
  return typeof msg === 'string' && msg !== '' ? msg : fallback
}

export function adminApiStatus(e: unknown): number | undefined {
  const err = e as { statusCode?: number, response?: { status?: number } } | null
  return err?.statusCode ?? err?.response?.status
}

export function adminDownloadBlob(blob: Blob, filename: string) {
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = filename
  a.click()
  URL.revokeObjectURL(url)
}

/**
 * A reactive object mirrored in the route query. Keys equal to their default stay out of the
 * URL; numbers are parsed back; `allowed` drops values a shared link should not carry.
 */
export function useAdminQueryState<T extends Record<string, string | number>>(
  defaults: T,
  allowed: Partial<Record<keyof T, readonly (string | number)[]>> = {},
): T {
  const route = useRoute()
  const router = useRouter()
  const initial: Record<string, string | number> = { ...defaults }

  for (const key of Object.keys(defaults)) {
    const raw = route.query[key]
    if (typeof raw !== 'string' || raw === '') continue
    const value = typeof defaults[key] === 'number' ? Number(raw) : raw
    if (typeof value === 'number' && !Number.isFinite(value)) continue
    const list = allowed[key as keyof T]
    if (list && !list.includes(value)) continue
    initial[key] = value
  }

  const state = reactive(initial) as T

  watch(state, () => {
    const query: Record<string, string> = {}
    for (const key of Object.keys(defaults)) {
      const value = state[key]
      if (value !== defaults[key] && value !== '' && value !== undefined) query[key] = String(value)
    }
    router.replace({ query })
  }, { deep: true })

  return state
}

export function useAdminDates() {
  const { t } = useI18n()
  const intlLocale = useIntlLocale()

  function dateTime(iso: string | null | undefined): string {
    if (!iso) return '-'
    return new Date(iso).toLocaleString(intlLocale, { dateStyle: 'short', timeStyle: 'short' })
  }

  function date(iso: string | null | undefined): string {
    if (!iso) return '-'
    return new Date(iso).toLocaleDateString(intlLocale)
  }

  function time(iso: string | null | undefined): string {
    if (!iso) return '-'
    return new Date(iso).toLocaleTimeString(intlLocale, { hour: '2-digit', minute: '2-digit' })
  }

  function relative(iso: string | null | undefined): string {
    if (!iso) return '-'
    const diff = Date.now() - new Date(iso).getTime()
    // Future dates (token expiry, trial end) read as a plain date.
    if (diff < 0) return date(iso)
    const minutes = Math.round(diff / 60000)
    if (minutes < 1) return t('admin.justNow')
    if (minutes < 60) return t('admin.minutesAgo', { n: minutes })
    const h = Math.round(minutes / 60)
    if (h < 24) return t('admin.hoursAgo', { n: h })
    const d = Math.round(h / 24)
    if (d < 7) return t('admin.daysAgo', { n: d })
    return date(iso)
  }

  function isPast(iso: string | null | undefined): boolean {
    return !!iso && new Date(iso).getTime() < Date.now()
  }

  /** Amount in bani as RON. */
  function money(bani: number | null | undefined): string {
    return ((bani ?? 0) / 100).toLocaleString(intlLocale, { minimumFractionDigits: 2, maximumFractionDigits: 2 })
  }

  return { dateTime, date, time, relative, isPast, money }
}
