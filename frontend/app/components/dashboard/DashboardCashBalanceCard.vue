<script setup lang="ts">
import type { CashRegisterBalance } from '~/types'

const { t: $t } = useI18n()
const { formatNumber } = useMoney()
const intlLocale = useIntlLocale()

const data = ref<CashRegisterBalance | null>(null)
const loading = ref(true)
const failed = ref(false)

async function load() {
  loading.value = true
  failed.value = false
  try {
    const { get } = useApi()
    data.value = await get<CashRegisterBalance>('/v1/cash-register/balance')
  }
  catch {
    data.value = null
    failed.value = true
  }
  finally {
    loading.value = false
  }
}

onMounted(load)

function formatDate(value?: string) {
  if (!value) return ''
  return new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString(intlLocale, { day: 'numeric', month: 'short', year: 'numeric' })
}

// The figures behind the balance, kept as a tooltip on the amount.
const breakdown = computed(() => {
  if (!data.value?.configured) return undefined
  return $t('dashboard.cards.cashBreakdown', {
    opening: formatNumber(data.value.openingBalance),
    date: formatDate(data.value.openingBalanceDate),
    receipts: formatNumber(data.value.cashReceipts),
    payments: formatNumber(data.value.cashPayments),
  })
})
</script>

<template>
  <DashboardStatCard
    :label="$t('dashboard.cards.titles.cashBalance')"
    :value="data?.configured ? (data.currentBalance ?? '0') : null"
    :currency="data?.currency ?? 'RON'"
    :loading="loading"
    :error="failed ? $t('dashboard.cards.loadAmountError') : null"
    :no-comparison="!!data?.configured"
    :note="data?.configured ? $t('dashboard.cards.cashCurrent') : $t('dashboard.cards.cashNotConfiguredHint')"
    :value-title="breakdown"
    @retry="load"
  >
    <template v-if="!data?.configured" #value>
      <p class="text-base font-medium leading-[1.8] text-muted">{{ $t('dashboard.cards.cashNotConfigured') }}</p>
    </template>
    <div v-if="!data?.configured" class="mt-3">
      <UButton
        to="/settings/bank-accounts"
        color="neutral"
        variant="outline"
        size="sm"
        trailing-icon="i-lucide-arrow-right"
        class="max-md:min-h-11"
      >
        {{ $t('dashboard.cards.setInitialBalance') }}
      </UButton>
    </div>
  </DashboardStatCard>
</template>
