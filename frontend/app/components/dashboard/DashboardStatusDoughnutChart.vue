<template>
  <UCard class="@container/card h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <h2 class="mb-4 min-w-0 truncate text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.statuses') }}</h2>

    <template v-if="loading && !hasData">
      <USkeleton class="h-8 w-24 rounded" />
      <USkeleton class="mt-4 h-2 w-full rounded" />
      <USkeleton v-for="i in 3" :key="i" class="mt-3 h-5 w-full rounded" />
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </template>

    <p v-else-if="dashboardStore.error && !hasData" class="text-sm text-error">{{ $t('dashboard.cards.loadError') }}</p>

    <div v-else-if="!hasData" class="flex flex-col items-start gap-3 text-sm text-muted">
      <p>{{ $t('dashboard.cards.statusesEmpty') }}</p>
      <UButton
        v-if="canCreateInvoice"
        to="/invoices?create=true"
        color="neutral"
        variant="outline"
        size="sm"
        trailing-icon="i-lucide-arrow-right"
        class="max-md:min-h-11"
      >
        {{ $t('dashboard.cards.issueFirst') }}
      </UButton>
    </div>

    <template v-else>
      <p class="flex flex-wrap items-baseline gap-x-1.5 gap-y-1">
        <span class="text-[28px] font-semibold leading-none tracking-[-0.04em] tabular-nums text-highlighted">{{ formatCount(total) }}</span>
        <span class="text-xs text-muted">{{ $t('dashboard.cards.statusesTotal', total) }}</span>
      </p>

      <div
        class="mt-4 mb-3.5 flex h-2 gap-[3px] overflow-hidden rounded-[3px]"
        role="img"
        :aria-label="rows.map(r => `${r.label} ${r.count}`).join(', ')"
      >
        <span
          v-for="row in rows"
          :key="row.status"
          class="h-full min-w-1"
          :class="toneBar[row.tone]"
          :style="{ width: `${row.share}%` }"
        />
      </div>

      <ul>
        <li
          v-for="row in rows"
          :key="row.status"
          class="flex min-h-[34px] items-center gap-2 border-b border-default text-xs last:border-0"
        >
          <span class="inline-flex min-w-0 max-w-full items-center gap-1.5 truncate rounded px-1.5 text-[11px] font-medium leading-5" :class="toneBadge[row.tone]">
            <span class="size-1.5 shrink-0 rounded-full" :class="toneBar[row.tone]" />{{ row.label }}
          </span>
          <span class="ml-auto font-medium tabular-nums text-highlighted">{{ formatCount(row.count) }}</span>
          <span class="w-10 text-right text-[11px] tabular-nums text-muted">{{ formatShare(row.share) }}</span>
        </li>
      </ul>

      <p class="mt-3 text-[11px] text-muted">{{ $t('dashboard.cards.statusesNote') }}</p>
    </template>
  </UCard>
</template>

<script setup lang="ts">
const props = defineProps<{
  data: Record<string, number>
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const dashboardStore = useDashboardStore()
const { can } = usePermissions()
const canCreateInvoice = computed(() => can(P.INVOICE_CREATE))

type Tone = 'success' | 'primary' | 'warning' | 'error' | 'neutral' | 'muted'

// One fixed colour per status, shared by the bar, the dot and the badge, and
// the same as the e-Factura column of the latest invoices card.
const statusTone: Record<string, Tone> = {
  draft: 'neutral',
  issued: 'neutral',
  sent_to_provider: 'warning',
  synced: 'primary',
  validated: 'success',
  rejected: 'error',
  cancelled: 'muted',
  paid: 'success',
  partially_paid: 'warning',
  overdue: 'error',
  converted: 'neutral',
  refund: 'muted',
  refunded: 'muted',
}

const toneBar: Record<Tone, string> = {
  success: 'bg-success',
  primary: 'bg-primary',
  warning: 'bg-warning',
  error: 'bg-error',
  neutral: 'bg-(--ui-text-dimmed)',
  muted: 'bg-(--ui-border-accented)',
}

const toneBadge: Record<Tone, string> = {
  success: 'bg-success/10 text-success',
  primary: 'bg-primary/10 text-primary',
  warning: 'bg-warning/10 text-warning',
  error: 'bg-error/10 text-error',
  neutral: 'bg-elevated text-muted',
  muted: 'bg-elevated/60 text-muted',
}

const total = computed(() => Object.values(props.data).reduce((sum, n) => sum + (n > 0 ? n : 0), 0))

const rows = computed(() => Object.entries(props.data)
  .filter(([, count]) => count > 0)
  .sort((a, b) => b[1] - a[1])
  .map(([status, count]) => ({
    status,
    count,
    label: $t(`documentStatus.${status}`, status),
    tone: statusTone[status] ?? 'neutral',
    share: total.value > 0 ? (count / total.value) * 100 : 0,
  })))

const hasData = computed(() => rows.value.length > 0)
const formatCount = (value: number) => new Intl.NumberFormat(intlLocale).format(value)
const formatShare = (share: number) =>
  `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1 }).format(share)}%`
</script>
