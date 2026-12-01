<script setup lang="ts">
import { allocationColor, ALLOCATION_REST, type AllocationSegment } from '~/components/charts/Allocation.vue'
const props = defineProps<{
  dateFrom?: string
  dateTo?: string
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const { get } = useApi()

interface TopClient {
  id: string
  name: string
  amount: string
  invoiceCount: number
}

interface TopClientsResponse {
  currency: string
  totalAmount?: string
  clients: TopClient[]
}

const fetching = ref(false)
const data = ref<TopClientsResponse | null>(null)

async function fetchData() {
  if (!props.dateFrom || !props.dateTo) return
  fetching.value = true
  try {
    const params: Record<string, string | number> = {
      dateFrom: props.dateFrom,
      dateTo: props.dateTo,
      limit: 5,
    }
    data.value = await get<TopClientsResponse>('/v1/dashboard/top-clients-revenue', params)
  }
  catch {
    data.value = null
  }
  finally {
    fetching.value = false
  }
}

watch([() => props.dateFrom, () => props.dateTo], () => {
  fetchData()
}, { immediate: true })

const isLoading = computed(() => props.loading || fetching.value)
const currency = computed(() => data.value?.currency ?? 'RON')
// Shares are of the whole figure the API reports, not of the rows shown, so
// five rows do not add up to 100% when there are more clients behind them.
const listed = computed(() => (data.value?.clients ?? []).reduce((sum, c) => sum + Number(c.amount), 0))
const total = computed(() => Math.max(Number(data.value?.totalAmount ?? 0), listed.value))
const restAmount = computed(() => Math.max(0, total.value - listed.value))
const restShare = computed(() => total.value > 0 ? (restAmount.value / total.value) * 100 : 0)

const rows = computed(() => (data.value?.clients ?? []).map((c, i) => ({
  id: c.id,
  name: c.name,
  invoiceCount: c.invoiceCount,
  amount: Number(c.amount),
  share: total.value > 0 ? (Number(c.amount) / total.value) * 100 : null,
  color: allocationColor(i),
})))

const segments = computed<AllocationSegment[]>(() => [
  ...rows.value.map(r => ({ key: r.id, label: r.name, value: r.amount, color: r.color })),
  ...(restAmount.value > 0
    ? [{ key: 'rest', label: $t('dashboard.cards.otherClients'), value: restAmount.value, color: ALLOCATION_REST }]
    : []),
])

function formatMoney(amount: string | number) {
  return new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 0 }).format(Number(amount || 0))
}
</script>

<template>
  <div class="rounded-lg border border-(--ui-border) bg-(--ui-bg) overflow-hidden flex flex-col h-full">
    <div class="px-5 pt-4 pb-2">
      <h3 class="text-sm font-bold tracking-wide text-(--ui-text) uppercase">
        {{ $t('dashboard.widgets.topClientsRevenue.name') }}
      </h3>
    </div>

    <div class="px-5 pb-5 flex-1 flex flex-col">
      <template v-if="isLoading">
        <div v-for="i in 5" :key="i" class="mb-3">
          <USkeleton class="w-full h-4 mb-1" />
          <USkeleton class="w-3/4 h-2" />
        </div>
      </template>
      <template v-else>
        <div v-if="rows.length" class="flex-1">
          <ChartsAllocation :segments="segments" class="mb-3" />
          <ul class="divide-y divide-(--ui-border)">
            <li v-for="row in rows" :key="row.id" class="flex items-center gap-3 py-2 text-sm">
              <span class="size-2 shrink-0 rounded-full" :style="{ backgroundColor: row.color }" />
              <div class="min-w-0 flex-1">
                <NuxtLink :to="`/clients/${row.id}`" class="block truncate text-(--ui-text) hover:underline">{{ row.name }}</NuxtLink>
                <span class="text-xs text-(--ui-text-muted)">{{ $t('dashboard.cards.invoiceCount', row.invoiceCount) }}</span>
              </div>
              <ChartsWeight :percent="row.share" :color="row.color" class="hidden sm:inline-flex" />
              <span class="w-28 text-right font-semibold tabular-nums whitespace-nowrap text-(--ui-text)">{{ formatMoney(row.amount) }} {{ currency }}</span>
            </li>
            <li v-if="restAmount > 0" class="flex items-center gap-3 py-2 text-sm">
              <span class="size-2 shrink-0 rounded-full bg-(--ui-border-accented)" />
              <span class="min-w-0 flex-1 truncate text-(--ui-text-muted)">{{ $t('dashboard.cards.otherClients') }}</span>
              <ChartsWeight :percent="restShare" color="var(--ui-text-dimmed)" class="hidden sm:inline-flex" />
              <span class="w-28 text-right tabular-nums whitespace-nowrap text-(--ui-text-muted)">{{ formatMoney(restAmount) }} {{ currency }}</span>
            </li>
          </ul>
        </div>

        <div v-else class="flex-1 flex flex-col items-center justify-center text-center py-4">
          <UIcon name="i-lucide-users" class="size-10 text-(--ui-text-muted) mb-3" />
          <p class="text-sm text-(--ui-text-muted)">{{ $t('dashboard.cards.noPeriodData') }}</p>
        </div>
      </template>
    </div>
  </div>
</template>
