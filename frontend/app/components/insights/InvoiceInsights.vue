<template>
  <InsightsSkeleton v-if="loading" />

  <UCard v-else-if="data">
    <template #header>
      <h3 class="font-semibold">{{ $t('insights.invoice.title') }}</h3>
    </template>

    <!-- Issued invoice: when it gets paid, how it compares, what the client owes -->
    <div v-if="out" class="space-y-6">
      <div v-if="out.expectedPayment" class="rounded-lg border border-primary/30 bg-primary/5 p-4 space-y-3">
        <template v-if="out.expectedPayment.date">
          <InsightsTakeaway
            :eyebrow="$t('insights.invoice.expectedEyebrow')"
            :title="out.expectedPayment.passed ? $t('insights.invoice.expectedPassed', { date: date(out.expectedPayment.date) }) : $t('insights.invoice.expectedTitle', { date: date(out.expectedPayment.date) })"
            :detail="expectedDetail"
            large
          />
          <UBadge color="warning" variant="subtle" size="sm">{{ $t('insights.invoice.estimateNote') }}</UBadge>
        </template>
        <InsightsTakeaway
          v-else
          :eyebrow="$t('insights.invoice.expectedEyebrow')"
          :title="$t('insights.invoice.expectedUnknown')"
          :detail="$t('insights.invoice.expectedNeeds', { count: out.expectedPayment.basedOn, minimum: out.expectedPayment.minimum })"
          large
        />
      </div>

      <InsightsBlock
        v-if="data.usual"
        :title="$t('insights.invoice.usualTitle')"
        :takeaway="usualTakeaway"
        :caption="usualCaption"
      >
        <InsightsChart
          v-if="data.usual.history.length >= 2"
          :labels="data.usual.history.map(h => h.number)"
          :values="data.usual.history.map(h => Number(h.net))"
          :highlight="data.usual.history.findIndex(h => h.current)"
          :references="data.usual.median !== null ? [{ value: Number(data.usual.median), label: $t('insights.invoice.median', { value: money(data.usual.median, data.currency) }), tone: 'muted' }] : []"
          :format="(v: number) => money(v, data!.currency)"
        />
      </InsightsBlock>

      <div v-if="out.exposure && Number(out.exposure.balance) > 0" class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <InsightsMetric
          :label="$t('insights.invoice.exposureBalance')"
          :value="money(out.exposure.balance, out.exposure.currency)"
          :detail="$t('insights.invoice.exposureOpen', out.exposure.openCount)"
        />
        <InsightsMetric
          :label="$t('insights.invoice.exposureOverdue')"
          :value="money(out.exposure.overdue, out.exposure.currency)"
          :value-class="Number(out.exposure.overdue) > 0 ? 'text-error' : ''"
          :detail="$t('insights.invoice.exposureNote')"
        />
      </div>
    </div>

    <!-- Received invoice: price changes, how it compares, what else is due that week, structure -->
    <div v-else-if="inc" class="space-y-6">
      <div v-if="topChange" class="rounded-lg border p-4 space-y-4" :class="topIsRise ? 'border-primary/30 bg-primary/5' : 'border-default'">
        <InsightsTakeaway
          :eyebrow="$t('insights.invoice.priceEyebrow')"
          :title="topIsRise ? $t('insights.invoice.priceRise', { name: topChange.name || '-', amount: money(topChange.impact, data.currency) }) : $t('insights.invoice.priceDrop', { name: topChange.name || '-', amount: money(Math.abs(Number(topChange.impact)), data.currency) })"
          :detail="$t('insights.invoice.priceDetail', { quantity: number(topChange.quantity), diff: money(Math.abs(Number(topChange.unitPrice) - Number(topChange.previousPrice)), data.currency) })"
          large
        />
        <p class="text-sm">
          <UBadge :color="topIsRise ? 'warning' : 'neutral'" variant="subtle" size="sm" class="tabular-nums mr-1.5">{{ signedPercent(topChange.changePercent) }}</UBadge>
          <span class="text-highlighted font-medium">{{ money(topChange.unitPrice, data.currency) }}</span>
          <span class="text-muted"> {{ $t('insights.invoice.priceVs', { previous: money(topChange.previousPrice, data.currency), month: monthLong(topChange.previousMonth) }) }}</span>
        </p>
        <InsightsBlock
          v-if="topChange.history.length >= 2"
          :title="$t('insights.invoice.priceHistoryTitle', { name: topChange.name || '-', currency: data.currency })"
          :takeaway="$t('insights.invoice.priceHistoryTakeaway', { previous: money(topChange.previousPrice, data.currency), price: money(topChange.unitPrice, data.currency) })"
        >
          <InsightsChart
            type="line"
            :labels="topChange.history.map(h => monthShort(h.month, true))"
            :values="topChange.history.map(h => Number(h.unitPrice))"
            :highlight="topChange.history.findIndex(h => h.current)"
            :format="(v: number) => money(v, data!.currency)"
            height="h-40"
          />
        </InsightsBlock>
        <ul v-if="otherChanges.length" class="divide-y divide-default rounded-lg border border-default bg-default">
          <li v-for="c in otherChanges" :key="c.lineId" class="flex items-center justify-between gap-3 px-3 py-1.5 text-sm">
            <span class="truncate">{{ c.name || '-' }}</span>
            <span class="shrink-0 tabular-nums text-muted">
              {{ signedPercent(c.changePercent) }} &middot; {{ money(c.unitPrice, data.currency) }} {{ $t('insights.invoice.priceVsShort', { previous: money(c.previousPrice, data.currency) }) }}
            </span>
          </li>
        </ul>
      </div>

      <InsightsBlock
        v-if="data.usual"
        :title="$t('insights.invoice.usualTitle')"
        :takeaway="usualTakeaway"
        :caption="usualCaption"
      >
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
          <InsightsMetric
            :label="$t('insights.invoice.netVsUsual')"
            :value="data.usual.median !== null ? `${money(data.usual.net, data.currency)} / ${money(data.usual.median, data.currency)}` : money(data.usual.net, data.currency)"
            :detail="usualMetricDetail"
          />
        </div>
      </InsightsBlock>

      <InsightsBlock
        v-if="inc.dueWeek && Number(inc.dueWeek.total) > 0"
        :title="$t('insights.invoice.dueWeekTitle', { from: dayMonth(inc.dueWeek.from), to: dayMonth(inc.dueWeek.to), currency: inc.dueWeek.currency })"
        :takeaway="dueWeekTakeaway"
        :caption="$t('insights.invoice.dueWeekCaption', { amount: money(inc.dueWeek.others, inc.dueWeek.currency) })"
      >
        <div class="grid grid-cols-7 gap-1.5 items-end">
          <div v-for="day in inc.dueWeek.days" :key="day.date" class="flex flex-col items-center gap-1">
            <div class="h-20 w-full flex flex-col justify-end rounded bg-elevated/40 overflow-hidden" :title="money(Number(day.others) + Number(day.current), inc.dueWeek.currency)">
              <div v-if="Number(day.others) > 0" class="w-full bg-neutral-300 dark:bg-neutral-600" :style="{ height: `${segment(day.others)}%` }" />
              <div v-if="Number(day.current) > 0" class="w-full bg-primary" :style="{ height: `${segment(day.current)}%` }" />
            </div>
            <span class="text-xs text-muted">{{ weekdayShort(day.date) }}</span>
            <span class="text-[10px] text-dimmed tabular-nums">{{ dayMonth(day.date) }}</span>
          </div>
        </div>
      </InsightsBlock>

      <InsightsBlock
        v-if="inc.lines.length"
        :title="$t('insights.invoice.linesTitle')"
        :takeaway="linesTakeaway"
      >
        <InsightsRankedBars :items="lineItems" />
      </InsightsBlock>
    </div>
  </UCard>
</template>

<script setup lang="ts">
import type { IncomingInvoiceInsights, InvoiceInsights, OutgoingInvoiceInsights, RankedItem } from '~/composables/useInsights'

const props = defineProps<{ invoiceId: string }>()

const { t: $t } = useI18n()
const api = useInsights()
const { money, number, percent, signedPercent, monthShort, monthLong, date, dayMonth, weekday, weekdayShort } = useInsightsFormat()

const { data, loading, load } = useInsightsResource<InvoiceInsights>(() => api.invoice(props.invoiceId))
onMounted(load)
watch(() => props.invoiceId, load)

const out = computed(() => data.value?.direction === 'outgoing' ? data.value as OutgoingInvoiceInsights : null)
const inc = computed(() => data.value?.direction === 'incoming' ? data.value as IncomingInvoiceInsights : null)

const expectedDetail = computed(() => {
  const e = out.value?.expectedPayment
  if (!e || e.avgDaysLate === null) return undefined
  const rounded = Math.round(e.avgDaysLate)
  const behavior = rounded === 0
    ? $t('insights.invoice.paysOnTime')
    : $t(rounded > 0 ? 'insights.invoice.paysLater' : 'insights.invoice.paysEarlier', { days: number(Math.abs(e.avgDaysLate)) })
  return `${$t('insights.invoice.dueOn', { date: date(e.dueDate) })} ${behavior} ${$t('insights.invoice.expectedBasis', e.basedOn)}`
})

const usualTakeaway = computed(() => {
  const u = data.value?.usual
  if (!u) return undefined
  if (u.differencePercent === null) return $t('insights.invoice.usualInsufficient')
  if (Math.abs(u.differencePercent) < 1) return $t('insights.invoice.usualSame')
  return $t(u.differencePercent > 0 ? 'insights.invoice.usualAbove' : 'insights.invoice.usualBelow', { percent: percent(Math.abs(u.differencePercent)) })
})

const usualCaption = computed(() => {
  const u = data.value?.usual
  if (!u) return undefined
  if (u.differencePercent === null) return $t('insights.invoice.usualNeeds', { count: u.basedOn, minimum: u.minimum })
  return $t('insights.invoice.usualCaption', { count: u.basedOn })
})

const usualMetricDetail = computed(() => {
  const u = data.value?.usual
  if (!u) return undefined
  if (u.differencePercent === null) return $t('insights.invoice.usualNeeds', { count: u.basedOn, minimum: u.minimum })
  return $t(u.differencePercent >= 0 ? 'insights.invoice.metricAbove' : 'insights.invoice.metricBelow', { percent: percent(Math.abs(u.differencePercent)) })
})

// Changes arrive sorted by impact, so the first one is the one worth the callout.
const topChange = computed(() => inc.value?.priceChanges[0] ?? null)
const topIsRise = computed(() => !!topChange.value && topChange.value.changePercent > 0)
const otherChanges = computed(() => inc.value?.priceChanges.slice(1) ?? [])

const dueWeekMax = computed(() => Math.max(1, ...(inc.value?.dueWeek?.days ?? []).map(d => Number(d.others) + Number(d.current))))
const segment = (amount: string) => Math.max(4, (Number(amount) / dueWeekMax.value) * 100)

const dueWeekTakeaway = computed(() => {
  const w = inc.value?.dueWeek
  if (!w) return undefined
  const own = w.days.find(d => Number(d.current) > 0)
  return own
    ? $t('insights.invoice.dueWeekWithOwn', { total: money(w.total, w.currency), amount: money(own.current, w.currency), day: weekday(own.date) })
    : $t('insights.invoice.dueWeekTotal', { total: money(w.total, w.currency) })
})

const lineItems = computed<RankedItem[]>(() => (inc.value?.lines ?? []).map(l => ({
  key: l.lineId,
  name: l.name || '-',
  amount: money(l.net, data.value!.currency),
  share: l.share,
  note: `${number(l.quantity, 3)} × ${money(l.unitPrice, data.value!.currency)}`,
  detail: l.period ? $t('insights.invoice.linePeriod', { from: date(l.period.from), to: date(l.period.to) }) : undefined,
})))

const linesTakeaway = computed(() => {
  const top = inc.value?.lines[0]
  if (!top || top.share === null) return undefined
  return $t('insights.invoice.linesTop', { name: top.name || '-', percent: percent(top.share) })
})
</script>
