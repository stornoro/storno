<template>
  <InsightsBlock :title="title" :takeaway="takeaway">
    <InsightsRankedBars :items="ranked" />
  </InsightsBlock>
</template>

<script setup lang="ts">
import type { InsightsTopItem, RankedItem } from '~/composables/useInsights'

const props = defineProps<{
  items: InsightsTopItem[]
  currency: string
  title: string
  kind: 'client' | 'supplier'
}>()

const { t: $t } = useI18n()
const { money, percent } = useInsightsFormat()

const ranked = computed<RankedItem[]>(() => props.items.map(item => ({
  key: item.hash,
  name: item.name || '-',
  amount: money(item.net, props.currency),
  share: item.share,
  note: item.grouped ? $t('insights.groupedNote', item.invoiceCount) : undefined,
  samples: item.grouped ? item.samples : undefined,
})))

const takeaway = computed(() => {
  const top = props.items[0]
  if (!top || top.share === null) return undefined
  return $t(props.kind === 'client' ? 'insights.topItems.client' : 'insights.topItems.supplier', {
    name: top.name || '-',
    percent: percent(top.share),
  })
})
</script>
