import type { Ref } from 'vue'

// Typed fetchers for the insight endpoints. Money fields are decimal strings, percent fields
// are numbers, and a null percent means there is no base to compare against.

export interface InsightsTopItem {
  hash: string
  name: string
  unit: string | null
  net: string
  share: number | null
  invoiceCount: number
  quantity: number
  grouped: boolean
  samples: string[]
}

export interface InsightsMonthPoint {
  month: string
  net: string
  invoiceCount: number
}

export interface PaymentPoint {
  invoiceId: string
  number: string
  issueDate: string
  dueDate: string
  paidOn: string
  daysLate: number
}

export interface ClientInsights {
  asOf: string
  currency: string
  period: { from: string, to: string }
  updatedAt: string | null
  payment: {
    avgDaysLate: number | null
    paidCount: number
    previousAvgDaysLate: number | null
    previousPaidCount: number
    minimum: number
    points: PaymentPoint[]
  }
  sales: {
    net: string
    invoiceCount: number
    companyNet: string
    share: number | null
    lastInvoiceDate: string | null
    daysSinceLastInvoice: number | null
  }
  monthly: InsightsMonthPoint[]
  topItems: InsightsTopItem[]
}

export interface PriceWatch {
  hash: string
  name: string
  currency: string
  unitPrice: string
  previousPrice: string
  month: string
  previousMonth: string
  changePercent: number
  quantity: number
  impact: string
  history: { month: string, unitPrice: string, quantity: number }[]
}

export interface PriceTrendItem {
  hash: string
  name: string
  unit: string | null
  currency: string
  firstMonth: string
  firstPrice: string
  lastMonth: string
  lastPrice: string
  changePercent: number
  lastChangePercent: number | null
  direction: 'up' | 'down' | 'stable'
  history: { month: string, unitPrice: string }[]
}

export interface PriceTrends {
  items: PriceTrendItem[]
  up: number
  down: number
  stable: number
  avgChangePercent: number | null
}

export interface BilledPeriods {
  hash: string
  name: string
  months: {
    month: string
    invoices: number
    status: 'ok' | 'missing' | 'repeated'
    periods: { from: string, to: string, invoices: number }[]
  }[]
  missing: string[]
  repeated: string[]
}

export interface PayableNext {
  invoiceId: string
  number: string
  dueDate: string | null
  balance: string
  currency: string
  overdue: boolean
}

export interface SupplierInsights {
  asOf: string
  currency: string
  period: { from: string, to: string }
  updatedAt: string | null
  purchases: {
    net: string
    invoiceCount: number
    companyNet: string
    share: number | null
    currentMonthNet: string
    previousMonthNet: string
    monthChangePercent: number | null
  }
  payable: {
    openCount: number
    totals: { currency: string, total: string, overdue: string }[]
    next: PayableNext[]
  }
  monthly: InsightsMonthPoint[]
  topItems: InsightsTopItem[]
  priceWatch: PriceWatch | null
  prices?: PriceTrends | null
  periods: BilledPeriods | null
}

export interface InvoiceUsual {
  net: string
  median: string | null
  basedOn: number
  minimum: number
  differencePercent: number | null
  history: { invoiceId: string, number: string, issueDate: string, net: string, current: boolean }[]
}

export interface InvoiceExpectedPayment {
  date: string | null
  dueDate: string
  avgDaysLate: number | null
  basedOn: number
  minimum: number
  passed: boolean
}

export interface InvoiceExposure {
  currency: string
  balance: string
  overdue: string
  openCount: number
}

export interface InvoiceLineInsight {
  lineId: string
  name: string
  unit: string | null
  quantity: number
  unitPrice: string
  net: string
  share: number | null
  period: { from: string, to: string } | null
}

export interface InvoicePriceChange {
  lineId: string
  name: string
  unit: string | null
  unitPrice: string
  previousPrice: string
  previousMonth: string
  changePercent: number
  quantity: number
  impact: string
  history: { month: string, unitPrice: string, current: boolean }[]
}

export interface InvoiceDueWeek {
  from: string
  to: string
  currency: string
  current: string
  others: string
  total: string
  days: { date: string, others: string, current: string }[]
}

interface InvoiceInsightsBase {
  asOf: string
  currency: string
  partyId: string | null
  usual: InvoiceUsual | null
}

export interface OutgoingInvoiceInsights extends InvoiceInsightsBase {
  direction: 'outgoing'
  expectedPayment: InvoiceExpectedPayment | null
  exposure: InvoiceExposure | null
}

export interface IncomingInvoiceInsights extends InvoiceInsightsBase {
  direction: 'incoming'
  lines: InvoiceLineInsight[]
  priceChanges: InvoicePriceChange[]
  dueWeek: InvoiceDueWeek | null
}

export type InvoiceInsights = OutgoingInvoiceInsights | IncomingInvoiceInsights

export interface ExpensesSupplier {
  id: string | null
  name: string
  net: string
  invoiceCount: number
  previousNet: string | null
  changePercent: number | null
  share: number | null
  growthContribution: number | null
}

export interface ExpensesReport {
  month: string
  currency: string
  updatedAt: string | null
  total: {
    net: string
    invoiceCount: number
    previousMonthNet: string
    changePercent: number | null
    lastYearNet: string | null
    yoyPercent: number | null
  }
  monthly: InsightsMonthPoint[]
  topSuppliers: ExpensesSupplier[]
  topItems: { name: string, net: string, share: number | null, suppliers: number, invoiceCount: number }[]
  signals: {
    kind: 'total' | 'price'
    supplierId: string | null
    supplierName: string
    item: string | null
    changePercent: number | null
    amount: string
  }[]
}

export interface VsNormalParty {
  id: string | null
  name: string
  net: string
  invoiceCount: number
  normal: string | null
  monthsSeen: number
  difference: string | null
  changePercent: number | null
  share: number | null
  isNew: boolean
}

export interface VsNormalReport {
  type: 'supplier' | 'client'
  month: string
  currency: string
  updatedAt: string | null
  windowMonths: number
  total: { net: string, normal: string | null, changePercent: number | null, partyCount: number }
  parties: VsNormalParty[]
  othersNet: string
  missing: { id: string | null, name: string, normal: string, monthsSeen: number }[]
}

export interface RankedItem {
  key: string
  name: string
  /** Already formatted. */
  amount: string
  share: number | null
  to?: string
  note?: string
  detail?: string
  /** Short figure after the bar, such as a change against last month. */
  aside?: string
  asideClass?: string
  /** Descriptions as received, for items grouped under one clean name. */
  samples?: string[]
}

export interface ProductInsightsParty {
  id: string | null
  name: string | null
  net: string
  quantity: number
  invoiceCount: number
  share: number | null
}

/** One direction of a product: what was sold, or what was bought. */
export interface ProductInsightsSide {
  net: string
  invoiceCount: number
  partyCount: number
  /** One total per unit of measure, largest first. Quantities of different units never add up. */
  quantities: { unit: string, quantity: number }[]
  /** Null when the lines mix units or currencies. */
  averageUnitPrice: { amount: string, currency: string, unit: string } | null
  lastInvoiceDate: string | null
  allTimeInvoiceCount: number
  monthly: InsightsMonthPoint[]
  parties: ProductInsightsParty[]
  otherParties: { count: number, net: string }
}

export interface ProductInsights {
  asOf: string
  currency: string
  period: { from: string, to: string }
  sales: ProductInsightsSide
  purchases: ProductInsightsSide
}

export interface ProductLine {
  id: string
  invoiceId: string
  number: string | null
  issueDate: string | null
  direction: 'outgoing' | 'incoming'
  status: string
  paid: boolean
  partyId: string | null
  partyName: string | null
  description: string
  quantity: number
  unit: string
  unitPrice: string
  lineTotal: string
  currency: string
}

export interface ProductLinesPage {
  data: ProductLine[]
  total: number
  documents: number
  page: number
  limit: number
}

export function useInsights() {
  const { get } = useApi()

  return {
    client: (uuid: string) => get<ClientInsights>(`/v1/clients/${uuid}/insights`),
    supplier: (uuid: string) => get<SupplierInsights>(`/v1/suppliers/${uuid}/insights`),
    invoice: (uuid: string) => get<InvoiceInsights>(`/v1/invoices/${uuid}/insights`),
    product: (uuid: string) => get<ProductInsights>(`/v1/products/${uuid}/insights`),
    productLines: (uuid: string, params: { page: number, limit: number, direction?: string, search?: string }) =>
      get<ProductLinesPage>(`/v1/products/${uuid}/lines`, params),
    expenses: (month: string) => get<ExpensesReport>('/v1/reports/expenses', { month }),
    vsNormal: (type: 'supplier' | 'client', month: string) =>
      get<VsNormalReport>('/v1/reports/vs-normal', { type, month }),
  }
}

/**
 * Loads one insight on mount without ever blocking or breaking the page around it: a failed
 * request leaves `data` null and the component renders nothing.
 */
export function useInsightsResource<T>(fetcher: () => Promise<T>) {
  const data = ref<T | null>(null) as Ref<T | null>
  const loading = ref(true)
  let ticket = 0

  async function load() {
    const mine = ++ticket
    loading.value = true
    try {
      const result = await fetcher()
      if (mine === ticket) data.value = result
    }
    catch {
      if (mine === ticket) data.value = null
    }
    finally {
      if (mine === ticket) loading.value = false
    }
  }

  return { data, loading, load }
}

/** Number, date and month formatting shared by the insight components. */
export function useInsightsFormat() {
  const intlLocale = useIntlLocale()
  const { formatMoney } = useMoney()
  const { formatDate, formatDateTime, formatMonthYear } = useDate()

  const money = (value: string | number | null | undefined, currency: string) =>
    formatMoney(value, currency as 'RON')

  const signedMoney = (value: string | number, currency: string) => {
    const n = Number(value)
    return `${n > 0 ? '+' : ''}${money(n, currency)}`
  }

  const number = (value: number, digits = 1) =>
    new Intl.NumberFormat(intlLocale, { maximumFractionDigits: digits }).format(value)

  const signed = (value: number, digits = 1) =>
    new Intl.NumberFormat(intlLocale, { maximumFractionDigits: digits, signDisplay: 'exceptZero' }).format(value)

  const percent = (value: number) => `${number(value)}%`

  const signedPercent = (value: number) =>
    `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1, signDisplay: 'exceptZero' }).format(value)}%`

  const compact = (value: number) =>
    new Intl.NumberFormat(intlLocale, { notation: 'compact', maximumFractionDigits: 1 }).format(value)

  // Months arrive as YYYY-MM. Noon UTC keeps the day stable in any timezone.
  const monthDate = (ym: string) => new Date(`${ym.slice(0, 7)}-01T12:00:00Z`)

  const monthShort = (ym: string, withYear = false) => {
    const d = monthDate(ym)
    const short = new Intl.DateTimeFormat(intlLocale, { month: 'short', timeZone: 'UTC' }).format(d)
    return withYear ? `${short} ${String(d.getUTCFullYear()).slice(2)}` : short
  }

  const monthLong = (ym: string) => formatMonthYear(`${ym.slice(0, 7)}-01T12:00:00Z`)

  const dayMonth = (iso: string) =>
    new Intl.DateTimeFormat(intlLocale, { day: '2-digit', month: '2-digit', timeZone: 'UTC' })
      .format(new Date(`${iso.slice(0, 10)}T12:00:00Z`))

  const weekday = (iso: string) =>
    new Intl.DateTimeFormat(intlLocale, { weekday: 'long', timeZone: 'UTC' })
      .format(new Date(`${iso.slice(0, 10)}T12:00:00Z`))

  const weekdayShort = (iso: string) =>
    new Intl.DateTimeFormat(intlLocale, { weekday: 'short', timeZone: 'UTC' })
      .format(new Date(`${iso.slice(0, 10)}T12:00:00Z`))

  return {
    money,
    signedMoney,
    number,
    percent,
    signedPercent,
    signed,
    compact,
    monthShort,
    monthLong,
    date: formatDate,
    dateTime: formatDateTime,
    dayMonth,
    weekday,
    weekdayShort,
  }
}
