<template>
  <InsightsBlock :title="title" :takeaway="headline" :detail="subline" :caption="caption ?? $t('insights.monthly.currentMonthNote')">
    <InsightsChart
      :labels="labels"
      :values="values"
      :highlight="values.length - 1"
      :references="reference ? [{ value: reference.value, label: reference.label, tone: 'muted' }] : []"
      :format="(v: number) => money(v, currency)"
      height="h-52"
    />
  </InsightsBlock>
</template>

<script setup lang="ts">
import type { InsightsMonthPoint } from '~/composables/useInsights'

const props = defineProps<{
  monthly: InsightsMonthPoint[]
  currency: string
  title: string
  kind: 'sales' | 'purchases'
  /** Replaces the generated sentence when the page knows better. */
  takeaway?: string
  reference?: { value: number, label: string }
  caption?: string
}>()

const { t: $t } = useI18n()
const { money, monthShort, monthLong } = useInsightsFormat()

const values = computed(() => props.monthly.map(m => Number(m.net) || 0))
const labels = computed(() => props.monthly.map((m, i) => monthShort(m.month, i === 0 || m.month.endsWith('-01'))))

// How many months in a row, ending with the last one, the amount went up.
const riseStreak = computed(() => {
  let n = 0
  for (let i = values.value.length - 1; i > 0 && values.value[i]! > values.value[i - 1]!; i--) n++
  return n
})

const best = computed(() => {
  let idx = -1
  values.value.forEach((v, i) => {
    if (v > 0 && (idx < 0 || v >= values.value[idx]!)) idx = i
  })
  return idx
})

const headline = computed(() => {
  if (props.takeaway) return props.takeaway
  if (props.kind === 'purchases' && riseStreak.value >= 2) {
    return $t('insights.monthly.streak', { count: riseStreak.value })
  }
  if (best.value < 0) return ''
  const m = props.monthly[best.value]!
  return $t(props.kind === 'sales' ? 'insights.monthly.bestSales' : 'insights.monthly.bestPurchases', {
    month: monthLong(m.month),
    amount: money(m.net, props.currency),
  })
})

const subline = computed(() => {
  if (props.takeaway) return undefined
  if (props.kind === 'purchases' && riseStreak.value >= 2) {
    const from = props.monthly[values.value.length - 1 - riseStreak.value]!
    return $t('insights.monthly.streakDetail', {
      amounts: props.monthly.slice(-riseStreak.value - 1).map(m => money(m.net, props.currency)).join(' → '),
      month: monthLong(from.month),
    })
  }
  const i = best.value
  if (i < 1) return undefined
  const diff = values.value[i]! - values.value[i - 1]!
  if (diff === 0) return undefined
  return $t(diff > 0 ? 'insights.monthly.above' : 'insights.monthly.below', {
    amount: money(Math.abs(diff), props.currency),
    month: monthLong(props.monthly[i - 1]!.month),
  })
})
</script>
