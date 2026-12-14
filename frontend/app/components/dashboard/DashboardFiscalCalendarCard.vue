<script setup lang="ts">
import type { FiscalCalendarItem } from '~/types'

/**
 * The next filing deadlines of the company (30 days), with what is overdue and what is already
 * filed. Read from the shared dashboard store, which "De rezolvat" uses too, so one request serves both.
 */
const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const sources = useDashboardSourcesStore()
const loading = computed(() => sources.fiscalState === 'idle' || sources.fiscalState === 'loading')
const failed = computed(() => sources.fiscalState === 'error')
const items = computed<FiscalCalendarItem[]>(() => sources.fiscal?.data ?? [])
const counts = computed(() => sources.fiscal?.counts ?? { due: 0, overdue: 0, filed: 0 })

function dateParts(d: string) {
  const date = new Date(`${d.slice(0, 10)}T00:00:00`)
  return {
    day: date.toLocaleDateString(intlLocale, { day: '2-digit' }),
    month: date.toLocaleDateString(intlLocale, { month: 'short' }),
    full: date.toLocaleDateString(intlLocale, { day: 'numeric', month: 'long', year: 'numeric' }),
  }
}

function load() {
  return sources.loadFiscal(true)
}

onMounted(() => sources.loadFiscal())
// The store keys its data by company and shares an in-flight request, so this does not double it
watch(() => useCompanyStore().currentCompanyId, () => sources.loadFiscal())

// Five rows keep the card close to its neighbours' height; "Vezi toate" opens the rest.
const shown = computed(() => items.value.filter(i => i.status !== 'filed').slice(0, 5))
function codeLabel(item: FiscalCalendarItem): string {
  const key = `fiscalCalendar.codes.${item.code}`
  const translated = $t(key)
  return translated === key ? item.label : translated
}
function daysLabel(item: FiscalCalendarItem): string {
  return item.daysLeft < 0 ? $t('fiscalCalendar.daysOverdue', { count: -item.daysLeft }, -item.daysLeft) : $t('fiscalCalendar.daysLeft', { count: item.daysLeft }, item.daysLeft)
}
</script>

<template>
  <UCard class="@container/card h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <div class="mb-3 flex items-center justify-between gap-2.5">
      <h2 class="min-w-0 truncate text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.fiscalCalendar') }}</h2>
      <UButton to="/fiscal-calendar" variant="link" size="xs" trailing-icon="i-lucide-arrow-right" class="shrink-0 px-0 max-md:min-h-11" :aria-label="$t('common.viewAll')">
        <span class="@max-[260px]/card:sr-only">{{ $t('common.viewAll') }}</span>
      </UButton>
    </div>

    <div v-if="loading" class="space-y-3">
      <div v-for="i in 3" :key="i" class="flex items-center gap-3">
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
        <span :class="counts.overdue ? 'text-error' : ''">{{ $t('dashboard.widgets.fiscalCalendar.overdue', { count: counts.overdue }) }}</span>
        · {{ $t('dashboard.widgets.fiscalCalendar.due', { count: counts.due }) }}
      </p>
      <ul>
        <li v-for="item in shown" :key="item.code + item.dueDate" class="border-t border-default">
          <NuxtLink
            to="/fiscal-calendar"
            class="-mx-1.5 flex items-center gap-3 rounded px-1.5 py-[11px] transition-colors hover:bg-elevated/60"
            :aria-label="`${item.code} · ${codeLabel(item)}, ${dateParts(item.dueDate).full}, ${daysLabel(item)}`"
          >
            <span class="w-[34px] shrink-0 text-center text-[11px] leading-[1.35] text-muted" aria-hidden="true">
              <strong class="block text-[17px] font-medium tabular-nums text-highlighted">{{ dateParts(item.dueDate).day }}</strong>
              {{ dateParts(item.dueDate).month }}
            </span>
            <span class="min-w-0 flex-1">
              <span class="block truncate text-[13px] text-highlighted">{{ item.code }} · {{ codeLabel(item) }}</span>
              <span class="mt-1 block truncate text-[11px]" :class="item.status === 'overdue' ? 'text-error' : 'text-muted'">{{ daysLabel(item) }}</span>
            </span>
            <UIcon name="i-lucide-chevron-right" class="size-4 shrink-0 text-muted" />
          </NuxtLink>
        </li>
      </ul>
    </template>

    <div v-else class="flex flex-col items-start gap-3 text-sm text-muted">
      <p>{{ $t('dashboard.cards.fiscalEmpty') }}</p>
      <UButton to="/fiscal-calendar" color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-arrow-right" class="max-md:min-h-11">
        {{ $t('dashboard.cards.viewCalendar') }}
      </UButton>
    </div>
  </UCard>
</template>
