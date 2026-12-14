<script setup lang="ts">
const props = defineProps<{
  outstandingAmount: string | number
  outstandingCount: number
  overdueAmount: string | number
  overdueCount: number
  currency?: string
  loading?: boolean
}>()

const { t: $t } = useI18n()
const { formatNumber } = useMoney()
const dashboardStore = useDashboardStore()

// Outstanding already includes overdue (overdue is a subset).
const totalAmount = computed(() => Number(props.outstandingAmount || 0))
const overdueNum = computed(() => Number(props.overdueAmount || 0))
const inTermAmount = computed(() => Math.max(totalAmount.value - overdueNum.value, 0))
const hasData = computed(() => totalAmount.value > 0)
const currencyCode = computed(() => props.currency || 'RON')

const overdueShare = computed(() => hasData.value ? Math.min((overdueNum.value / totalAmount.value) * 100, 100) : 0)
</script>

<template>
  <DashboardStatCard
    :label="$t('dashboard.cards.titles.amountsToPay')"
    :value="outstandingAmount"
    :currency="currencyCode"
    :loading="loading"
    :error="dashboardStore.error ? $t('dashboard.cards.loadAmountError') : null"
    :note="hasData ? $t('dashboard.cards.unpaidCount', { count: outstandingCount }, outstandingCount) : $t('dashboard.cards.nothingToCollect')"
  >
    <div v-if="hasData" class="mt-3">
      <div
        class="flex h-1.5 gap-[3px] overflow-hidden rounded-[3px]"
        role="img"
        :aria-label="`${$t('dashboard.cards.inTermen')} ${formatNumber(inTermAmount)} ${currencyCode}, ${$t('dashboard.cards.overdue')} ${formatNumber(overdueNum)} ${currencyCode}`"
      >
        <span v-if="inTermAmount > 0" class="h-full bg-(--ui-text-dimmed)" :style="{ width: `${100 - overdueShare}%` }" />
        <span v-if="overdueNum > 0" class="h-full bg-error" :style="{ width: `${overdueShare}%` }" />
      </div>
      <dl class="mt-2.5 space-y-1.5 text-xs">
        <div class="flex items-center justify-between gap-2">
          <dt class="text-muted">{{ $t('dashboard.cards.inTermen') }}</dt>
          <dd class="font-medium tabular-nums text-highlighted">{{ formatNumber(inTermAmount) }} {{ currencyCode }}</dd>
        </div>
        <div class="flex items-center justify-between gap-2">
          <dt class="text-muted">
            {{ $t('dashboard.cards.overdue') }}
            <span v-if="overdueCount > 0" class="tabular-nums">· {{ overdueCount }}</span>
          </dt>
          <dd class="font-medium tabular-nums" :class="overdueNum > 0 ? 'text-error' : 'text-highlighted'">
            {{ formatNumber(overdueNum) }} {{ currencyCode }}
          </dd>
        </div>
      </dl>
    </div>
  </DashboardStatCard>
</template>
