<script setup lang="ts">
const props = defineProps<{
  dateFrom?: string
  dateTo?: string
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const { formatNumber } = useMoney()
const { get } = useApi()

interface TopProduct {
  id: string
  name: string
  amount: string
  quantity: string
}

interface TopProductsResponse {
  currency: string
  products: TopProduct[]
}

const fetching = ref(false)
const failed = ref(false)
const data = ref<TopProductsResponse | null>(null)

async function fetchData() {
  if (!props.dateFrom || !props.dateTo) return
  fetching.value = true
  failed.value = false
  try {
    const params: Record<string, string | number> = {
      dateFrom: props.dateFrom,
      dateTo: props.dateTo,
      limit: 5,
    }
    data.value = await get<TopProductsResponse>('/v1/dashboard/top-products-revenue', params)
  }
  catch {
    data.value = null
    failed.value = true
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
const products = computed(() => data.value?.products ?? [])

const topValue = computed(() => Math.max(...products.value.map(p => Number(p.amount) || 0), 1))
const width = (amount: string) => `${Math.max(0, Math.min(100, ((Number(amount) || 0) / topValue.value) * 100)).toFixed(2)}%`

function formatQuantity(qty: string) {
  return new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 3 }).format(Number(qty || 0))
}
</script>

<template>
  <UCard class="@container/card h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <div class="mb-2 flex items-center justify-between gap-2.5">
      <h2 class="min-w-0 truncate text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.topProducts') }}</h2>
      <UButton to="/products" variant="link" size="xs" trailing-icon="i-lucide-arrow-right" class="shrink-0 px-0 max-md:min-h-11" :aria-label="$t('common.viewAll')">
        <span class="@max-[260px]/card:sr-only">{{ $t('common.viewAll') }}</span>
      </UButton>
    </div>

    <div v-if="isLoading" class="space-y-4 pt-2">
      <div v-for="i in 4" :key="i">
        <USkeleton class="mb-1.5 h-3.5 w-full rounded" />
        <USkeleton class="mb-2 h-2.5 w-1/3 rounded" />
        <USkeleton class="h-[3px] w-full rounded" />
      </div>
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </div>

    <div v-else-if="failed" class="flex flex-col items-start gap-3 pt-2">
      <p class="text-sm text-error">{{ $t('dashboard.cards.loadError') }}</p>
      <UButton color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-refresh-cw" class="max-md:min-h-11" @click="fetchData">
        {{ $t('dashboard.cards.retry') }}
      </UButton>
    </div>

    <ol v-else-if="products.length">
      <li v-for="(product, index) in products" :key="product.id" class="border-b border-default py-[11px] last:border-0 last:pb-0">
        <div class="flex items-center justify-between gap-2 text-[13px]">
          <span class="flex min-w-0 items-baseline">
            <span class="mr-2 shrink-0 text-[11px] tabular-nums text-muted">{{ String(index + 1).padStart(2, '0') }}</span>
            <span class="min-w-0 truncate text-highlighted" :title="product.name">{{ product.name }}</span>
          </span>
          <strong class="shrink-0 whitespace-nowrap font-medium tabular-nums text-highlighted">{{ formatNumber(product.amount) }} {{ currency }}</strong>
        </div>
        <p class="mt-1 mb-2 text-[11px] tabular-nums text-muted">{{ $t('dashboard.cards.quantityUnits', { quantity: formatQuantity(product.quantity) }) }}</p>
        <div class="h-[3px] overflow-hidden rounded-sm bg-elevated">
          <span class="block h-full bg-(--ui-text-dimmed)" :style="{ width: width(product.amount) }" />
        </div>
      </li>
    </ol>

    <div v-else class="flex flex-col items-start gap-3 pt-2 text-sm text-muted">
      <p>{{ $t('dashboard.cards.topProductsEmpty') }}</p>
      <UButton to="/products" color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-arrow-right" class="max-md:min-h-11">
        {{ $t('dashboard.cards.viewProducts') }}
      </UButton>
    </div>
  </UCard>
</template>
