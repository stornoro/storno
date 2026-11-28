<template>
  <InsightsSkeleton v-if="loading" />

  <UCard v-else-if="data">
    <template #header>
      <div class="flex flex-wrap items-baseline justify-between gap-2">
        <h3 class="font-semibold">{{ $t('insights.summary') }}</h3>
        <p class="text-xs text-muted">
          {{ $t('insights.last12Months') }}
          <template v-if="data.updatedAt"> &middot; {{ $t('insights.updatedAt', { date: dateTime(data.updatedAt) }) }}</template>
        </p>
      </div>
    </template>

    <p v-if="noData" class="text-sm text-muted">{{ $t('insights.empty.client') }}</p>

    <div v-else class="space-y-6">
      <!-- Payment behaviour -->
      <div class="rounded-lg border border-primary/30 bg-primary/5 p-4 space-y-4">
        <InsightsTakeaway
          :eyebrow="$t('insights.payment.eyebrow')"
          :title="paymentTitle"
          :detail="paymentDetail"
          large
        />

        <InsightsBlock
          v-if="enough && payment.points.length"
          :title="$t('insights.payment.chartTitle', payment.points.length)"
          :takeaway="$t('insights.payment.lateCount', { late: lateCount, total: payment.points.length })"
          :caption="$t('insights.payment.chartCaption', { from: monthLong(firstPoint.issueDate), to: monthLong(lastPoint.issueDate) })"
        >
          <InsightsChart
            :labels="payment.points.map(p => monthShort(p.issueDate))"
            :values="payment.points.map(p => p.daysLate)"
            :references="references"
            :format="(v: number) => daysText(v)"
            thin
            height="h-56"
          />
        </InsightsBlock>
      </div>

      <!-- Sales, share, last invoice -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <InsightsMetric
          :label="$t('insights.client.sales')"
          :value="money(data.sales.net, data.currency)"
          :detail="$t('insights.client.salesCount', data.sales.invoiceCount)"
        />
        <InsightsMetric
          :label="$t('insights.client.share')"
          :value="data.sales.share === null ? '-' : percent(data.sales.share)"
          :detail="data.sales.share === null ? undefined : $t('insights.client.shareOf', { amount: money(data.sales.companyNet, data.currency) })"
        />
        <InsightsMetric
          :label="$t('insights.client.lastInvoice')"
          :value="data.sales.lastInvoiceDate ? date(data.sales.lastInvoiceDate) : '-'"
          :detail="lastInvoiceDetail"
        />
      </div>

      <InsightsMonthlyCard
        :monthly="data.monthly"
        :currency="data.currency"
        :title="$t('insights.client.monthlyTitle')"
        kind="sales"
      />

      <InsightsTopItems
        v-if="data.topItems.length"
        :items="data.topItems"
        :currency="data.currency"
        :title="$t('insights.client.topItemsTitle')"
        kind="client"
      />
    </div>
  </UCard>
</template>

<script setup lang="ts">
import type { ClientInsights } from '~/composables/useInsights'

const props = defineProps<{ clientId: string }>()

const { t: $t } = useI18n()
const api = useInsights()
const { money, number, percent, signed, monthShort, monthLong, date, dateTime } = useInsightsFormat()

const { data, loading, load } = useInsightsResource<ClientInsights>(() => api.client(props.clientId))
onMounted(load)
watch(() => props.clientId, load)

const payment = computed(() => data.value!.payment)
const noData = computed(() => !!data.value && data.value.sales.invoiceCount === 0 && data.value.monthly.every(m => Number(m.net) === 0))
const enough = computed(() => payment.value.avgDaysLate !== null && payment.value.paidCount >= payment.value.minimum)
const firstPoint = computed(() => payment.value.points[0]!)
const lastPoint = computed(() => payment.value.points[payment.value.points.length - 1]!)
const lateCount = computed(() => payment.value.points.filter(p => p.daysLate > 0).length)

// Positive means after the due date, negative means paid early.
const daysText = (n: number) => $t('insights.days', { n: signed(n) })

const paymentTitle = computed(() => {
  const avg = payment.value.avgDaysLate
  if (!enough.value || avg === null) return $t('insights.payment.notEnoughTitle')
  if (Math.round(avg) === 0) return $t('insights.payment.onTime')
  return $t(avg > 0 ? 'insights.payment.late' : 'insights.payment.early', { days: number(Math.abs(avg)) })
})

const paymentDetail = computed(() => {
  const p = payment.value
  if (!enough.value) {
    return $t('insights.payment.notEnoughDetail', { count: p.paidCount, minimum: p.minimum, missing: p.minimum - p.paidCount })
  }
  const parts: string[] = []
  if (p.previousAvgDaysLate !== null) parts.push($t('insights.payment.previous', { value: daysText(p.previousAvgDaysLate) }))
  parts.push($t('insights.payment.basedOn', p.paidCount))
  return parts.join(' ')
})

const references = computed(() => {
  const p = payment.value
  const list: { value: number, label: string, tone: 'primary' | 'muted' }[] = []
  if (p.avgDaysLate !== null) list.push({ value: p.avgDaysLate, label: $t('insights.payment.currentAvg', { value: daysText(p.avgDaysLate) }), tone: 'primary' })
  if (p.previousAvgDaysLate !== null) list.push({ value: p.previousAvgDaysLate, label: $t('insights.payment.previousAvg', { value: daysText(p.previousAvgDaysLate) }), tone: 'muted' })
  return list
})

const lastInvoiceDetail = computed(() => {
  const days = data.value?.sales.daysSinceLastInvoice
  if (days === null || days === undefined) return $t('insights.client.noInvoice')
  return days < 0 ? undefined : $t('insights.daysAgo', days)
})
</script>
