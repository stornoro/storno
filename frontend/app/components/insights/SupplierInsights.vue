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

    <p v-if="noData" class="text-sm text-muted">{{ $t('insights.empty.supplier') }}</p>

    <div v-else class="space-y-6">
      <!-- Price watch, or the month change when no price rose -->
      <div class="rounded-lg border border-primary/30 bg-primary/5 p-4 space-y-4">
        <template v-if="pw">
          <InsightsTakeaway
            :eyebrow="$t('insights.supplier.watchEyebrow')"
            :title="$t('insights.supplier.watchTitle', { name: pw.name || '-', price: unitPriceText, percent: percent(pw.changePercent) })"
            :detail="$t('insights.supplier.watchDetail', { previous: unitPriceText2, month: monthLong(pw.previousMonth) })"
            large
          />
          <p class="text-sm">
            <span class="font-medium text-highlighted">{{ $t('insights.supplier.watchAction') }}</span>
            <span class="text-muted"> {{ $t('insights.supplier.watchImpact', { quantity: number(pw.quantity), amount: money(pw.impact, pw.currency) }) }}</span>
          </p>
        </template>
        <InsightsTakeaway
          v-else
          :eyebrow="$t('insights.supplier.monthEyebrow')"
          :title="monthTitle"
          :detail="monthDetail"
          large
        />
      </div>

      <!-- Purchases, month against month, payable -->
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <InsightsMetric
          :label="$t('insights.supplier.purchases')"
          :value="money(data.purchases.net, data.currency)"
          :detail="purchasesDetail"
        />
        <InsightsMetric
          :label="$t('insights.supplier.thisMonth', { month: monthLong(data.monthly[data.monthly.length - 1]!.month) })"
          :value="money(data.purchases.currentMonthNet, data.currency)"
          :detail="monthCompare"
        />
        <InsightsMetric :label="$t('insights.supplier.payable')">
          <template v-if="data.payable.totals.length">
            <span v-for="t in data.payable.totals" :key="t.currency" class="block">{{ money(t.total, t.currency) }}</span>
          </template>
          <template v-else>{{ money(0, data.currency) }}</template>
          <template #extra>
            <p class="text-xs mt-0.5" :class="hasOverdue ? 'text-error' : 'text-muted'">
              <template v-if="!data.payable.openCount">{{ $t('insights.supplier.nothingOpen') }}</template>
              <template v-else-if="hasOverdue">
                {{ $t('insights.supplier.openCount', data.payable.openCount) }} &middot;
                <template v-for="(t, i) in overdueTotals" :key="t.currency">{{ i ? ', ' : '' }}{{ $t('insights.supplier.overdue', { amount: money(t.overdue, t.currency) }) }}</template>
              </template>
              <template v-else>{{ $t('insights.supplier.openCount', data.payable.openCount) }} &middot; {{ $t('insights.supplier.nothingOverdue') }}</template>
            </p>
          </template>
        </InsightsMetric>
      </div>

      <InsightsMonthlyCard
        :monthly="data.monthly"
        :currency="data.currency"
        :title="$t('insights.supplier.monthlyTitle')"
        kind="purchases"
      />

      <InsightsTopItems
        v-if="data.topItems.length"
        :items="data.topItems"
        :currency="data.currency"
        :title="$t('insights.supplier.topItemsTitle')"
        kind="supplier"
      />

      <!-- Next payments -->
      <InsightsBlock v-if="data.payable.next.length" :title="$t('insights.supplier.nextTitle')" :takeaway="nextTakeaway">
        <ul class="divide-y divide-default rounded-lg border border-default">
          <li v-for="row in data.payable.next" :key="row.invoiceId">
            <NuxtLink :to="`/invoices/${row.invoiceId}`" class="flex items-center justify-between gap-3 px-3 py-2 hover:bg-elevated/50">
              <span class="min-w-0">
                <span class="text-sm text-highlighted">{{ row.number }}</span>
                <span class="text-xs ml-2" :class="row.overdue ? 'text-error' : 'text-muted'">
                  {{ row.dueDate ? $t('insights.supplier.dueOn', { date: date(row.dueDate) }) : $t('insights.supplier.noDueDate') }}
                </span>
              </span>
              <span class="text-sm font-medium tabular-nums shrink-0" :class="row.overdue ? 'text-error' : ''">{{ money(row.balance, row.currency) }}</span>
            </NuxtLink>
          </li>
        </ul>
        <p v-if="data.payable.openCount > data.payable.next.length" class="text-xs text-muted">
          {{ $t('insights.supplier.moreOpen', data.payable.openCount - data.payable.next.length) }}
        </p>
      </InsightsBlock>

      <!-- How the prices moved over the window, item by item -->
      <InsightsBlock
        v-if="prices && prices.items.length"
        :title="$t('insights.supplier.pricesTitle')"
        :takeaway="pricesTakeaway"
        :caption="$t('insights.supplier.pricesCaption')"
      >
        <ul class="divide-y divide-default rounded-lg border border-default">
          <li v-for="item in prices.items" :key="item.hash + item.currency" class="flex items-center justify-between gap-3 px-3 py-2">
            <div class="min-w-0">
              <p class="text-sm text-highlighted truncate">{{ item.name || '-' }}</p>
              <p class="text-xs text-muted tabular-nums">
                {{ money(item.firstPrice, item.currency) }} ({{ monthShort(item.firstMonth, true) }})
                &rarr; {{ money(item.lastPrice, item.currency) }} ({{ monthShort(item.lastMonth, true) }})<template v-if="item.unit"> / {{ item.unit }}</template>
              </p>
            </div>
            <span
              class="shrink-0 rounded-md px-2 py-0.5 text-sm font-semibold tabular-nums"
              :class="item.direction === 'up' ? 'bg-error/10 text-error' : item.direction === 'down' ? 'bg-success/10 text-success' : 'bg-elevated text-muted'"
            >{{ signedPercent(item.changePercent) }}</span>
          </li>
        </ul>
      </InsightsBlock>

      <!-- Unit price history of the watched item -->
      <InsightsBlock
        v-if="pw && pw.history.length >= 2"
        :title="$t('insights.supplier.priceHistoryTitle', { name: pw.name || '-', currency: pw.currency })"
        :takeaway="$t('insights.supplier.priceHistoryTakeaway', { previous: unitPriceText2, price: unitPriceText })"
        :caption="$t('insights.supplier.priceHistoryCaption', { count: pw.history.length })"
      >
        <InsightsChart
          type="line"
          :labels="pw.history.map(h => monthShort(h.month, true))"
          :values="pw.history.map(h => Number(h.unitPrice))"
          :highlight="pw.history.length - 1"
          :format="(v: number) => money(v, pw!.currency)"
        />
      </InsightsBlock>

      <!-- Billed periods -->
      <InsightsBlock
        v-if="data.periods"
        :title="$t('insights.supplier.periodsTitle', { name: data.periods.name || '-' })"
        :takeaway="periodsTakeaway"
        :caption="$t('insights.supplier.periodsCaption')"
      >
        <div class="grid gap-1.5" style="grid-template-columns: repeat(auto-fit, minmax(3.25rem, 1fr))">
          <div
            v-for="m in data.periods.months"
            :key="m.month"
            class="rounded-md border px-1 py-1.5 text-center"
            :class="cellClass(m.status)"
            :title="m.periods.map(p => `${date(p.from)} - ${date(p.to)}`).join('\n')"
          >
            <p class="text-xs">{{ monthShort(m.month, true) }}</p>
            <p class="text-sm font-semibold tabular-nums">{{ m.invoices }}</p>
          </div>
        </div>
      </InsightsBlock>
    </div>
  </UCard>
</template>

<script setup lang="ts">
import type { SupplierInsights } from '~/composables/useInsights'

const props = defineProps<{ supplierId: string }>()

const { t: $t } = useI18n()
const api = useInsights()
const { money, number, percent, signedPercent, monthShort, monthLong, date, dateTime } = useInsightsFormat()

const { data, loading, load } = useInsightsResource<SupplierInsights>(() => api.supplier(props.supplierId))
onMounted(load)
watch(() => props.supplierId, load)

const noData = computed(() => !!data.value && data.value.purchases.invoiceCount === 0 && data.value.monthly.every(m => Number(m.net) === 0))
const pw = computed(() => data.value?.priceWatch ?? null)
const prices = computed(() => data.value?.prices ?? null)

const pricesTakeaway = computed(() => {
  const p = prices.value!
  const counts = $t('insights.supplier.pricesCounts', { up: p.up, down: p.down, stable: p.stable })
  if (p.avgChangePercent === null || p.avgChangePercent === 0) return `${$t('insights.supplier.pricesFlat')} ${counts}`
  return `${$t(p.avgChangePercent > 0 ? 'insights.supplier.pricesUp' : 'insights.supplier.pricesDown', { percent: percent(Math.abs(p.avgChangePercent)) })} ${counts}`
})

const unitLabel = computed(() => {
  const w = pw.value
  const unit = w ? data.value?.topItems.find(i => i.hash === w.hash)?.unit : null
  return unit ? unit : null
})
const priceText = (v: string) => {
  const w = pw.value!
  const base = money(v, w.currency)
  return unitLabel.value ? `${base} / ${unitLabel.value}` : base
}
const unitPriceText = computed(() => pw.value ? priceText(pw.value.unitPrice) : '')
const unitPriceText2 = computed(() => pw.value ? priceText(pw.value.previousPrice) : '')

const hasOverdue = computed(() => (data.value?.payable.totals ?? []).some(t => Number(t.overdue) > 0))
const overdueTotals = computed(() => (data.value?.payable.totals ?? []).filter(t => Number(t.overdue) > 0))

const purchasesDetail = computed(() => {
  const p = data.value!.purchases
  if (p.share === null) return $t('insights.supplier.purchasesCount', p.invoiceCount)
  return $t('insights.supplier.purchasesShare', { percent: percent(p.share), amount: money(p.companyNet, data.value!.currency) })
})

const monthCompare = computed(() => {
  const p = data.value!.purchases
  if (p.monthChangePercent === null) return $t('insights.noBaseDetail', { month: monthLong(data.value!.monthly[data.value!.monthly.length - 2]!.month) })
  return $t('insights.supplier.vsPrevious', {
    percent: signedPercent(p.monthChangePercent),
    amount: money(p.previousMonthNet, data.value!.currency),
  })
})

const monthTitle = computed(() => {
  const p = data.value!.purchases
  if (p.monthChangePercent === null) {
    return Number(p.currentMonthNet) > 0 ? $t('insights.supplier.monthNoBase') : $t('insights.supplier.monthNone')
  }
  if (p.monthChangePercent === 0) return $t('insights.supplier.monthSame')
  return $t(p.monthChangePercent > 0 ? 'insights.supplier.monthUp' : 'insights.supplier.monthDown', { percent: percent(Math.abs(p.monthChangePercent)) })
})
const monthDetail = computed(() => {
  const p = data.value!.purchases
  return $t('insights.supplier.monthDetail', { current: money(p.currentMonthNet, data.value!.currency), previous: money(p.previousMonthNet, data.value!.currency) })
})

const nextTakeaway = computed(() => {
  const d = data.value!
  const first = d.payable.next[0]
  if (!first) return undefined
  if (hasOverdue.value) return $t('insights.supplier.nextOverdue', d.payable.next.filter(n => n.overdue).length)
  return first.dueDate
    ? $t('insights.supplier.nextPrepare', { amount: money(first.balance, first.currency), date: date(first.dueDate) })
    : undefined
})

const periodsTakeaway = computed(() => {
  const p = data.value!.periods!
  const list = (months: string[]) => months.map(m => monthLong(m)).join(', ')
  const parts: string[] = []
  if (p.missing.length) parts.push($t('insights.supplier.periodsMissing', { months: list(p.missing) }))
  if (p.repeated.length) parts.push($t('insights.supplier.periodsRepeated', { months: list(p.repeated) }))
  return parts.length ? parts.join(' ') : $t('insights.supplier.periodsAllOk')
})

function cellClass(status: 'ok' | 'missing' | 'repeated') {
  if (status === 'missing') return 'border-dashed border-warning text-warning'
  if (status === 'repeated') return 'border-warning bg-warning/15 text-warning'
  return 'border-default bg-elevated/50 text-highlighted'
}
</script>
