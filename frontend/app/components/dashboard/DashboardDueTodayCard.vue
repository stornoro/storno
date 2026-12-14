<script setup lang="ts">
const props = defineProps<{
  overdueAmount: string | number
  outstandingAmount: string | number
  currency?: string
  loading?: boolean
}>()

const { t: $t } = useI18n()
const { formatNumber } = useMoney()
const dashboardStore = useDashboardStore()

const currencyCode = computed(() => props.currency ?? 'RON')
const figures = computed(() => [
  { key: 'overdue', label: $t('dashboard.cards.overdue'), value: props.overdueAmount, alert: Number(props.overdueAmount || 0) > 0 },
  { key: 'outstanding', label: $t('dashboard.cards.toCollect'), value: props.outstandingAmount, alert: false },
])
</script>

<template>
  <UCard class="h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <h2 class="mb-4 text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.dueToday') }}</h2>

    <div v-if="loading" class="grid grid-cols-2 gap-4">
      <USkeleton class="h-8 rounded" />
      <USkeleton class="h-8 rounded" />
    </div>

    <p v-else-if="dashboardStore.error" class="text-sm text-error">{{ $t('dashboard.cards.loadAmountError') }}</p>

    <dl v-else class="grid grid-cols-2 gap-4">
      <div v-for="figure in figures" :key="figure.key" class="@container min-w-0">
        <dt class="mb-1.5 text-xs text-muted">{{ figure.label }}</dt>
        <dd
          class="whitespace-nowrap font-semibold leading-[1.15] tracking-[-0.04em] tabular-nums"
          :class="figure.alert ? 'text-error' : 'text-highlighted'"
          :style="{ fontSize: `clamp(15px, calc((100cqi - 2.5rem) / ${(Math.max(formatNumber(figure.value).length, 4) * 0.6).toFixed(2)}), 22px)` }"
        >
          {{ formatNumber(figure.value) }}<span class="ml-1 text-[11px] font-normal tracking-normal text-muted">{{ currencyCode }}</span>
        </dd>
      </div>
    </dl>
  </UCard>
</template>
