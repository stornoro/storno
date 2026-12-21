/**
 * Period presets for the invoice list. Pure: the clock comes in as an argument.
 *
 * Every range is a calendar range read from the local components of `now` (the device runs on
 * Romanian time), formatted as YYYY-MM-DD. toISOString() is avoided on purpose: local midnight
 * is the previous day in UTC, which moves each boundary back by one day.
 *
 * The mobile app has the same helper in mobile/src/utils/datePresets.ts with the same keys.
 * Keep the two files in step.
 */

export const FIXED_DATE_PRESETS = [
  'today',
  'yesterday',
  'thisWeek',
  'lastWeek',
  'thisMonth',
  'lastMonth',
  'thisQuarter',
  'lastQuarter',
  'thisYear',
  'lastYear',
  'last7Days',
  'last30Days',
  'last90Days',
  'all',
] as const

export type FixedDatePreset = typeof FIXED_DATE_PRESETS[number]

/**
 * A fixed key, `quarter:2026-3` (third quarter of 2026), `month:2026-03` (March 2026) or
 * `custom` (the dates are typed in and no preset applies).
 */
export type DatePreset = FixedDatePreset | `quarter:${number}-${number}` | `month:${number}-${string}` | 'custom'

export interface DatePresetRange {
  from: string
  to: string
}

const pad = (n: number): string => String(n).padStart(2, '0')

export function toIsoDate(d: Date): string {
  return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`
}

export function quarterPreset(year: number, quarter: number): DatePreset {
  return `quarter:${year}-${quarter}` as DatePreset
}

export function monthPreset(year: number, month: number): DatePreset {
  return `month:${year}-${pad(month)}` as DatePreset
}

function quarterRange(year: number, quarter: number): DatePresetRange {
  // Day 0 of the next month is the last day of this one, so no month length table is needed.
  return {
    from: toIsoDate(new Date(year, (quarter - 1) * 3, 1)),
    to: toIsoDate(new Date(year, quarter * 3, 0)),
  }
}

function monthRange(year: number, month: number): DatePresetRange {
  return { from: toIsoDate(new Date(year, month - 1, 1)), to: toIsoDate(new Date(year, month, 0)) }
}

/** The day `n` days from `now`, at local midnight, so a daylight saving change cannot skip a day. */
function addDays(now: Date, n: number): Date {
  return new Date(now.getFullYear(), now.getMonth(), now.getDate() + n)
}

/**
 * The range a preset stands for, or null when the key is unknown or `custom`.
 * `all` gives empty strings: no date filter.
 */
export function resolveDatePreset(preset: string, now: Date = new Date()): DatePresetRange | null {
  const y = now.getFullYear()
  const m = now.getMonth()
  const quarter = Math.floor(m / 3) + 1

  const parametric = /^(quarter|month):(\d{4})-(\d{1,2})$/.exec(preset)
  if (parametric) {
    const year = Number(parametric[2])
    const n = Number(parametric[3])
    if (parametric[1] === 'quarter') return n >= 1 && n <= 4 ? quarterRange(year, n) : null
    return n >= 1 && n <= 12 ? monthRange(year, n) : null
  }

  switch (preset) {
    case 'today':
      return { from: toIsoDate(now), to: toIsoDate(now) }
    case 'yesterday': {
      const iso = toIsoDate(addDays(now, -1))
      return { from: iso, to: iso }
    }
    case 'thisWeek':
    case 'lastWeek': {
      // Weeks start on Monday: getDay() is 0 for Sunday, which belongs to the week before.
      const sinceMonday = (now.getDay() + 6) % 7
      const monday = addDays(now, -sinceMonday - (preset === 'lastWeek' ? 7 : 0))
      return { from: toIsoDate(monday), to: toIsoDate(addDays(monday, 6)) }
    }
    case 'thisMonth':
      return monthRange(y, m + 1)
    case 'lastMonth':
      // Built from day 1, so January gives December of the year before.
      return monthRange(y, m)
    case 'thisQuarter':
      return quarterRange(y, quarter)
    case 'lastQuarter':
      return quarter === 1 ? quarterRange(y - 1, 4) : quarterRange(y, quarter - 1)
    case 'thisYear':
      return { from: `${y}-01-01`, to: `${y}-12-31` }
    case 'lastYear':
      return { from: `${y - 1}-01-01`, to: `${y - 1}-12-31` }
    case 'last7Days':
      return { from: toIsoDate(addDays(now, -6)), to: toIsoDate(now) }
    case 'last30Days':
      return { from: toIsoDate(addDays(now, -29)), to: toIsoDate(now) }
    case 'last90Days':
      return { from: toIsoDate(addDays(now, -89)), to: toIsoDate(now) }
    case 'all':
      return { from: '', to: '' }
    default:
      return null
  }
}

/** True for a key this helper can resolve (not `custom`). */
export function isDatePreset(preset: string): boolean {
  return resolveDatePreset(preset) !== null
}
