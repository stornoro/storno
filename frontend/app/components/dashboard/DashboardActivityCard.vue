<script setup lang="ts">
import type { RecentActivityItem } from '~/stores/dashboard'

const props = defineProps<{
  data: RecentActivityItem[]
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const dashboardStore = useDashboardStore()
const activities = computed(() => props.data.slice(0, 5))

function formatDate(dateStr: string | null) {
  if (!dateStr) return ''
  const date = new Date(dateStr)
  const dateFormatted = date.toLocaleDateString(intlLocale, { day: 'numeric', month: 'short', year: 'numeric' })
  // Issue dates have no time of day; sync timestamps do.
  if (dateStr.length <= 10) return dateFormatted
  const time = date.toLocaleTimeString(intlLocale, { hour: '2-digit', minute: '2-digit' })
  return date.toDateString() === new Date().toDateString()
    ? `${$t('common.today')}, ${time}`
    : `${dateFormatted}, ${time}`
}

function partner(item: RecentActivityItem) {
  return (item.direction === 'incoming' ? item.senderName : item.receiverName) || '-'
}

function icon(item: RecentActivityItem) {
  return item.paidAt ? 'i-lucide-check' : 'i-lucide-file-text'
}

function label(item: RecentActivityItem) {
  const incoming = item.direction === 'incoming'
  if (item.paidAt) return $t(incoming ? 'dashboard.cards.activityPayment' : 'dashboard.cards.activityCollection')
  return $t(incoming ? 'dashboard.cards.activityReceived' : 'dashboard.cards.activityIssued')
}
</script>

<template>
  <UCard class="h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <h2 class="mb-3 text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.activity') }}</h2>

    <div v-if="loading && !activities.length" class="space-y-3">
      <div v-for="i in 3" :key="i" class="flex gap-2.5">
        <USkeleton class="size-4 rounded" />
        <div class="flex-1 space-y-1.5">
          <USkeleton class="h-3.5 w-3/4 rounded" />
          <USkeleton class="h-2.5 w-1/2 rounded" />
        </div>
      </div>
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </div>

    <p v-else-if="dashboardStore.error && !activities.length" class="text-sm text-error">{{ $t('dashboard.cards.loadError') }}</p>

    <ul v-else-if="activities.length">
      <li v-for="item in activities" :key="item.id" class="border-t border-default">
        <NuxtLink
          :to="`/invoices/${item.id}`"
          class="-mx-1.5 flex items-start gap-2.5 rounded px-1.5 py-2.5 transition-colors hover:bg-elevated/60"
        >
          <UIcon :name="icon(item)" class="mt-0.5 size-4 shrink-0 text-muted" />
          <span class="min-w-0">
            <span class="block truncate text-xs text-highlighted">{{ label(item) }} · {{ item.number || '-' }}</span>
            <span class="mt-1 block truncate text-[11px] text-muted">{{ partner(item) }} · {{ formatDate(item.syncedAt || item.issueDate) }}</span>
          </span>
        </NuxtLink>
      </li>
    </ul>

    <div v-else class="flex flex-col items-start gap-3 text-sm text-muted">
      <p>{{ $t('dashboard.cards.activityEmpty') }}</p>
      <UButton to="/invoices" color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-arrow-right" class="max-md:min-h-11">
        {{ $t('dashboard.cards.viewInvoices') }}
      </UButton>
    </div>
  </UCard>
</template>
