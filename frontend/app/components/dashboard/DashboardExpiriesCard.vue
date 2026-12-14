<script setup lang="ts">
import type { ExpiryRow } from '~/types'

/**
 * Vehicle documents and company items expiring in the next 60 days (expired ones first). Read
 * from the shared dashboard store, which "De rezolvat" uses too, so one request serves both.
 */
const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const sources = useDashboardSourcesStore()
const loading = computed(() => sources.expiriesState === 'idle' || sources.expiriesState === 'loading')
const failed = computed(() => sources.expiriesState === 'error')
const items = computed<ExpiryRow[]>(() => sources.expiries?.data ?? [])
const counts = computed(() => sources.expiries?.counts ?? { total: 0, expired: 0, due: 0, ok: 0 })

function dateParts(d: string) {
  const date = new Date(`${d.slice(0, 10)}T00:00:00`)
  return {
    day: date.toLocaleDateString(intlLocale, { day: '2-digit' }),
    month: date.toLocaleDateString(intlLocale, { month: 'short' }),
    full: date.toLocaleDateString(intlLocale, { day: 'numeric', month: 'long', year: 'numeric' }),
  }
}

function load() {
  return sources.loadExpiries(true)
}

onMounted(() => sources.loadExpiries())
// The store keys its data by company and shares an in-flight request, so this does not double it
watch(() => useCompanyStore().currentCompanyId, () => sources.loadExpiries())

const shown = computed(() => items.value.slice(0, 5))
function daysLabel(item: ExpiryRow): string {
  return item.daysLeft < 0 ? $t('fleet.daysOverdue', { count: -item.daysLeft }, -item.daysLeft) : $t('fleet.daysLeft', { count: item.daysLeft }, item.daysLeft)
}
function title(item: ExpiryRow): string {
  const vehicle = item.vehicle ? item.vehicle.displayName || item.vehicle.plate : ''
  return vehicle ? `${item.label} · ${vehicle}` : item.label
}
</script>

<template>
  <UCard class="@container/card h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <div class="mb-3 flex items-center justify-between gap-2.5">
      <h2 class="min-w-0 truncate text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.expiries') }}</h2>
      <UButton to="/expiries" variant="link" size="xs" trailing-icon="i-lucide-arrow-right" class="shrink-0 px-0 max-md:min-h-11" :aria-label="$t('common.viewAll')">
        <span class="@max-[260px]/card:sr-only">{{ $t('common.viewAll') }}</span>
      </UButton>
    </div>

    <div v-if="loading" class="space-y-3">
      <div v-for="i in 2" :key="i" class="flex items-center gap-3">
        <USkeleton class="size-9 rounded" />
        <div class="flex-1 space-y-1.5">
          <USkeleton class="h-3.5 w-3/4 rounded" />
          <USkeleton class="h-2.5 w-1/3 rounded" />
        </div>
      </div>
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </div>

    <div v-else-if="failed" class="flex flex-col items-start gap-3">
      <p class="text-sm text-error">{{ $t('dashboard.cards.loadError') }}</p>
      <UButton color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-refresh-cw" class="max-md:min-h-11" @click="load">
        {{ $t('dashboard.cards.retry') }}
      </UButton>
    </div>

    <template v-else-if="shown.length">
      <p class="mb-3 text-[11px] tabular-nums text-muted">
        <span :class="counts.expired ? 'text-error' : ''">{{ $t('dashboard.widgets.expiries.expired', { count: counts.expired }) }}</span>
        · {{ $t('dashboard.widgets.expiries.due', { count: counts.due }) }}
      </p>
      <ul>
        <li v-for="item in shown" :key="item.id" class="border-t border-default">
          <NuxtLink
            :to="item.vehicleId ? `/vehicles/${item.vehicleId}` : '/expiries'"
            class="-mx-1.5 flex items-center gap-3 rounded px-1.5 py-[11px] transition-colors hover:bg-elevated/60"
            :aria-label="`${title(item)}, ${dateParts(item.expiresAt).full}, ${daysLabel(item)}`"
          >
            <span class="w-[34px] shrink-0 text-center text-[11px] leading-[1.35] text-muted" aria-hidden="true">
              <strong class="block text-[17px] font-medium tabular-nums text-highlighted">{{ dateParts(item.expiresAt).day }}</strong>
              {{ dateParts(item.expiresAt).month }}
            </span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-[13px] text-highlighted">{{ title(item) }}</span>
              <span class="mt-1 block truncate text-[11px]" :class="item.status === 'expired' ? 'text-error' : 'text-muted'">{{ daysLabel(item) }}</span>
            </span>
            <UIcon name="i-lucide-chevron-right" class="size-4 shrink-0 text-muted" />
          </NuxtLink>
        </li>
      </ul>
    </template>

    <div v-else class="flex flex-col items-start gap-3 text-sm text-muted">
      <p>{{ $t('dashboard.cards.expiriesEmpty') }}</p>
      <UButton to="/expiries" color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-arrow-right" class="max-md:min-h-11">
        {{ $t('dashboard.cards.viewExpiries') }}
      </UButton>
    </div>
  </UCard>
</template>
