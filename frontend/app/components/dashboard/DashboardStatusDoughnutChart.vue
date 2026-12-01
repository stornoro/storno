<template>
  <UCard variant="outline">
    <template #header>
      <h3 class="font-semibold text-(--ui-text)">{{ $t('dashboard.charts.statusDistribution') }}</h3>
    </template>

    <USkeleton v-if="loading && !hasData" class="w-full h-44" />
    <UEmpty v-else-if="!hasData" icon="i-lucide-pie-chart" :title="$t('dashboard.noChartData')" class="h-44" />
    <ClientOnly v-else>
      <template #fallback>
        <USkeleton class="w-full h-44" />
      </template>
      <ChartsDonut
        :segments="segments"
        :total-label="$t('common.total')"
        :format="formatCount"
        :aria-label="$t('dashboard.charts.statusDistribution')"
      />
    </ClientOnly>
  </UCard>
</template>

<script setup lang="ts">
import type { ChartTone } from '~/composables/useChartColors'
import type { DonutSegment } from '~/components/charts/Donut.vue'

const props = defineProps<{
  data: Record<string, number>
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()

// Statuses that share a tone get a different strength, so they stay apart
// in the ring. The list beside it names each one.
const statusTone: Record<string, [ChartTone, number]> = {
  paid: ['success', 1],
  validated: ['success', 0.6],
  issued: ['primary', 1],
  synced: ['primary', 0.6],
  converted: ['primary', 0.35],
  partially_paid: ['warning', 1],
  sent_to_provider: ['warning', 0.6],
  refund: ['warning', 0.4],
  refunded: ['warning', 0.4],
  overdue: ['error', 1],
  rejected: ['error', 0.6],
  draft: ['neutral', 1],
  cancelled: ['neutral', 0.55],
}

const segments = computed<DonutSegment[]>(() =>
  Object.entries(props.data)
    .filter(([, count]) => count > 0)
    .map(([status, count]) => {
      const [tone, alpha] = statusTone[status] ?? ['neutral', 0.8]
      return { key: status, label: $t(`documentStatus.${status}`, status), value: count, tone, alpha }
    }),
)

const hasData = computed(() => segments.value.length > 0)
const formatCount = (value: number) => new Intl.NumberFormat(intlLocale).format(value)
</script>
