// Types and helpers for /admin/api-usage. Contract: backend AdminApiUsageController.

export const API_USAGE_PERIODS = [24, 168, 720, 2160] as const
export const API_USAGE_DEFAULT_HOURS = 24
export const API_USAGE_ROUTES_LIMIT = 50
export const API_USAGE_ACTORS_LIMIT = 100

export const API_USAGE_TABS = ['suspect', 'callers', 'routes'] as const
export type ApiUsageTab = typeof API_USAGE_TABS[number]

export const API_USAGE_CHANNELS = ['web', 'mobile', 'api_key', 'oauth', 'anonymous'] as const
export type ApiUsageChannel = typeof API_USAGE_CHANNELS[number]

export const API_USAGE_ACTOR_TYPES = ['api_key', 'oauth', 'user', 'ip'] as const
export type ApiUsageActorType = typeof API_USAGE_ACTOR_TYPES[number]

export const API_USAGE_FLAGS = ['rate_limited', 'auth_failures', 'error_rate', 'high_volume'] as const
export type ApiUsageFlag = typeof API_USAGE_FLAGS[number]

export interface ApiUsageSeriesPoint {
  bucket: string
  hits: number
  errors: number
}

export interface ApiUsageRoute {
  route: string
  path: string | null
  method: string
  hits: number
  share: number
  clientErrors: number
  serverErrors: number
  throttled: number
  avgMs: number
}

export interface ApiUsageOverview {
  hours: number
  from: string
  to: string
  channel: string | null
  totals: {
    hits: number
    clientErrors: number
    serverErrors: number
    denied: number
    throttled: number
    avgMs: number
    apiKeys: number
    oauthClients: number
    users: number
    anonymousIps: number
  }
  channels: { channel: string, hits: number, errors: number, avgMs: number }[]
  statuses: { status: number, hits: number }[]
  series: ApiUsageSeriesPoint[]
  routes: ApiUsageRoute[]
}

export interface ApiUsageActor {
  type: ApiUsageActorType
  id: string
  channels: string[]
  hits: number
  clientErrors: number
  serverErrors: number
  denied: number
  throttled: number
  avgMs: number
  peakHourHits: number
  lastSeenAt: string | null
  lastIp: string | null
  flags: ApiUsageFlag[]
  label: string | null
  detail: string | null
  user: { id: string, email: string } | null
  organization: { id: string, name: string } | null
  revoked: boolean
}

export interface ApiUsageThresholds {
  authFailures: number
  errorRate: number
  errorRateMinHits: number
  highVolumePerHour: number
}

export interface ApiUsageActorsResponse {
  data: ApiUsageActor[]
  hours: number
  type: string | null
  flagged: boolean
  limit: number
  thresholds: ApiUsageThresholds
}

export interface ApiUsageCredentialDetail {
  hours: number
  from: string
  to: string
  actor: ApiUsageActor
  series: ApiUsageSeriesPoint[]
  routes: ApiUsageRoute[]
}

export const API_USAGE_UNMATCHED_ROUTE = '_unmatched'

export function isCredentialActor(actor: Pick<ApiUsageActor, 'type'>): boolean {
  return actor.type === 'api_key' || actor.type === 'oauth'
}

export function useAdminApiUsageLabels() {
  const { t } = useI18n()
  const intlLocale = useIntlLocale()
  const { dateTime, relative } = useAdminDates()

  function number(n: number | null | undefined): string {
    return (n ?? 0).toLocaleString(intlLocale)
  }

  function percent(ratio: number, digits = 1): string {
    return (ratio).toLocaleString(intlLocale, { style: 'percent', minimumFractionDigits: 0, maximumFractionDigits: digits })
  }

  function ms(n: number | null | undefined): string {
    return t('admin.apiUsage.ms', { n: Math.round(n ?? 0).toLocaleString(intlLocale) })
  }

  function errorRate(errors: number, hits: number): number {
    return hits > 0 ? errors / hits : 0
  }

  function periodLabel(hours: number): string {
    switch (hours) {
      case 24: return t('admin.apiUsage.periods.h24')
      case 168: return t('admin.apiUsage.periods.d7')
      case 720: return t('admin.apiUsage.periods.d30')
      case 2160: return t('admin.apiUsage.periods.d90')
      default: return t('admin.apiUsage.periods.hours', { n: hours })
    }
  }

  function channelLabel(channel: string): string {
    return (API_USAGE_CHANNELS as readonly string[]).includes(channel) ? t(`admin.apiUsage.channels.${channel}`) : channel
  }

  function typeLabel(type: ApiUsageActorType): string {
    return t(`admin.apiUsage.types.${type}`)
  }

  function flagLabel(flag: ApiUsageFlag): string {
    return t(`admin.apiUsage.flags.${flag}`)
  }

  function flagHint(flag: ApiUsageFlag, thresholds: ApiUsageThresholds | null, hours: number): string {
    return t(`admin.apiUsage.flagHints.${flag}`, {
      period: periodLabel(hours),
      authFailures: thresholds?.authFailures ?? 0,
      errorRate: percent(thresholds?.errorRate ?? 0, 0),
      errorRateMinHits: number(thresholds?.errorRateMinHits),
      highVolumePerHour: number(thresholds?.highVolumePerHour),
    })
  }

  function flagColor(flag: ApiUsageFlag): 'warning' | 'error' | 'info' {
    switch (flag) {
      case 'rate_limited': return 'warning'
      case 'high_volume': return 'info'
      default: return 'error'
    }
  }

  function routeLabel(route: ApiUsageRoute): string {
    if (route.route === API_USAGE_UNMATCHED_ROUTE) return t('admin.apiUsage.unmatchedRoute')
    return route.path || route.route
  }

  function methodColor(method: string): 'success' | 'info' | 'warning' | 'error' | 'neutral' {
    switch (method.toUpperCase()) {
      case 'GET': return 'success'
      case 'POST': return 'info'
      case 'PUT':
      case 'PATCH': return 'warning'
      case 'DELETE': return 'error'
      default: return 'neutral'
    }
  }

  function statusColor(status: number): 'success' | 'info' | 'warning' | 'error' | 'neutral' {
    if (status >= 500) return 'error'
    if (status >= 400) return 'warning'
    if (status >= 300) return 'info'
    if (status >= 200) return 'success'
    return 'neutral'
  }

  function actorName(actor: ApiUsageActor): string {
    if (actor.label) return actor.label
    if (actor.type === 'ip') return actor.id
    return t('admin.apiUsage.deleted')
  }

  // A deleted key, client or account keeps only its id.
  function actorIsDeleted(actor: ApiUsageActor): boolean {
    return actor.type !== 'ip' && !actor.label
  }

  function bucketLabel(iso: string, daily: boolean): string {
    const d = new Date(iso)
    return daily
      ? d.toLocaleDateString(intlLocale, { day: '2-digit', month: '2-digit' })
      : d.toLocaleString(intlLocale, { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })
  }

  return {
    number, percent, ms, errorRate, periodLabel, channelLabel, typeLabel, flagLabel, flagHint, flagColor,
    routeLabel, methodColor, statusColor, actorName, actorIsDeleted, bucketLabel, dateTime, relative,
  }
}
