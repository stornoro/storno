<template>
  <UCard class="h-full" :ui="{ root: 'h-full', body: 'p-0 sm:p-0' }">
    <div class="flex items-center justify-between gap-2.5 px-4 pt-4 pb-3 md:px-[18px] md:pt-[17px] md:pb-4">
      <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.recentInvoices') }}</h2>
      <UButton
        to="/invoices"
        variant="link"
        size="xs"
        trailing-icon="i-lucide-arrow-right"
        class="px-0 max-md:min-h-11"
      >
        {{ $t('dashboard.cards.allInvoices') }}
      </UButton>
    </div>

    <div v-if="loading && !rows.length" class="border-t border-default">
      <div v-for="i in 5" :key="i" class="flex h-10 items-center gap-4 border-b border-default px-4 md:px-[18px]">
        <USkeleton class="h-3 w-20 rounded" />
        <USkeleton class="h-3 flex-1 rounded" />
        <USkeleton class="h-3 w-16 rounded" />
        <USkeleton class="h-3 w-20 rounded" />
      </div>
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </div>

    <p v-else-if="dashboardStore.error && !rows.length" class="px-4 pb-4 text-sm text-error md:px-[18px]">
      {{ $t('dashboard.cards.loadError') }}
    </p>

    <div v-else-if="!rows.length" class="flex flex-col items-start gap-3 px-4 pb-4 text-sm text-muted md:px-[18px] md:pb-[18px]">
      <p>{{ $t('dashboard.cards.recentEmpty') }}</p>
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
      <!-- Wide: dense table -->
      <table class="hidden w-full table-fixed border-collapse text-xs md:table">
        <caption class="sr-only">{{ $t('dashboard.cards.titles.recentInvoices') }}</caption>
        <colgroup>
          <col class="w-[13%]">
          <col class="w-[23%]">
          <col class="w-[13%]">
          <col class="w-[14%]">
          <col class="w-[14%]">
          <col class="w-[13%]">
          <col class="w-[10%]">
        </colgroup>
        <thead>
          <tr class="h-8 bg-(--ui-bg-muted) text-left text-[11px] font-medium text-muted">
            <th scope="col" class="border-y border-default pr-3 pl-[18px] font-medium">{{ $t('dashboard.cards.colNumber') }}</th>
            <th scope="col" class="border-y border-default px-3 font-medium">{{ $t('dashboard.cards.colPartner') }}</th>
            <th scope="col" class="border-y border-default px-3 font-medium">{{ $t('dashboard.cards.colEfactura') }}</th>
            <th scope="col" class="border-y border-default px-3 font-medium">{{ $t('dashboard.cards.colPayment') }}</th>
            <th scope="col" class="border-y border-default px-3 text-right font-medium">{{ totalHeader }}</th>
            <th scope="col" class="border-y border-default px-3 font-medium">{{ $t('dashboard.cards.colIssueDate') }}</th>
            <th scope="col" class="border-y border-default px-3 font-medium">{{ $t('dashboard.cards.colDirection') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="row in rows"
            :key="row.item.id"
            class="h-10 cursor-pointer transition-colors hover:bg-elevated/60"
            @click="open(row.item.id, $event)"
          >
            <td class="truncate border-b border-default pr-3 pl-[18px] font-medium text-highlighted">
              <NuxtLink :to="`/invoices/${row.item.id}`" class="rounded-sm hover:text-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">
                {{ row.item.number || '-' }}
              </NuxtLink>
            </td>
            <td class="truncate border-b border-default px-3 text-highlighted" :title="row.partner">{{ row.partner }}</td>
            <td class="border-b border-default px-3">
              <span class="inline-flex max-w-full items-center gap-1.5 truncate rounded px-1.5 text-[11px] font-medium leading-5" :class="toneBadge[row.ef.tone]">
                <span class="size-1.5 shrink-0 rounded-full" :class="toneDot[row.ef.tone]" />{{ row.ef.label }}
              </span>
            </td>
            <td class="border-b border-default px-3">
              <span v-if="row.pay" class="inline-flex max-w-full items-center gap-1.5 truncate rounded px-1.5 text-[11px] font-medium leading-5" :class="toneBadge[row.pay.tone]">
                <span class="size-1.5 shrink-0 rounded-full" :class="toneDot[row.pay.tone]" />{{ row.pay.label }}
              </span>
              <span v-else class="text-muted">-</span>
            </td>
            <td class="truncate border-b border-default px-3 text-right font-medium tabular-nums text-highlighted">
              {{ formatNumber(row.item.total) }}<span v-if="!singleCurrency" class="ml-1 text-[10px] font-normal text-muted">{{ row.currency }}</span>
            </td>
            <td class="truncate border-b border-default px-3 text-[11px] tabular-nums text-muted">{{ row.date }}</td>
            <td class="truncate border-b border-default px-3 text-muted">{{ row.directionLabel }}</td>
          </tr>
        </tbody>
      </table>

      <!-- Narrow: stacked records -->
      <ul class="px-4 md:hidden">
        <li v-for="row in rows" :key="row.item.id" class="border-t border-default">
          <NuxtLink :to="`/invoices/${row.item.id}`" class="block py-3 text-xs">
            <span class="mb-2 flex items-center justify-between gap-1.5">
              <strong class="truncate font-semibold text-highlighted">{{ row.item.number || '-' }}</strong>
              <span class="whitespace-nowrap font-semibold tabular-nums text-highlighted">{{ formatNumber(row.item.total) }} {{ row.currency }}</span>
            </span>
            <span class="mb-2 block truncate text-highlighted">{{ row.partner }}</span>
            <span class="mb-2 flex items-center justify-between gap-1.5">
              <span class="inline-flex items-center gap-1.5 truncate rounded px-1.5 text-[11px] font-medium leading-5" :class="toneBadge[row.ef.tone]">
                <span class="size-1.5 shrink-0 rounded-full" :class="toneDot[row.ef.tone]" />{{ row.ef.label }}
              </span>
              <span v-if="row.pay" class="inline-flex items-center gap-1.5 truncate rounded px-1.5 text-[11px] font-medium leading-5" :class="toneBadge[row.pay.tone]">
                <span class="size-1.5 shrink-0 rounded-full" :class="toneDot[row.pay.tone]" />{{ row.pay.label }}
              </span>
            </span>
            <span class="block text-[11px] text-muted">{{ row.directionLabel }} · {{ row.date }}</span>
          </NuxtLink>
        </li>
      </ul>

      <div class="flex flex-wrap justify-between gap-x-2.5 gap-y-1 border-t border-default px-4 py-3 text-[11px] text-muted md:border-t-0 md:px-[18px]">
        <span class="tabular-nums">{{ $t('dashboard.cards.recentCounts', { outgoing: outgoingCount, incoming: incomingCount }) }}</span>
        <span v-if="singleCurrency" class="tabular-nums">
          {{ $t('dashboard.cards.recentTotals', {
            outgoing: `${formatNumber(outgoingTotal)} ${singleCurrency}`,
            incoming: `${formatNumber(incomingTotal)} ${singleCurrency}`,
          }) }}
        </span>
      </div>
    </template>
  </UCard>
</template>

<script setup lang="ts">
import type { RecentActivityItem } from '~/stores/dashboard'

const props = defineProps<{
  data: RecentActivityItem[]
  loading?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const { formatNumber } = useMoney()
const dashboardStore = useDashboardStore()
const { can } = usePermissions()
const canCreateInvoice = computed(() => can(P.INVOICE_CREATE))

type Tone = 'success' | 'primary' | 'warning' | 'error' | 'neutral' | 'muted'
interface Badge { label: string, tone: Tone }

const toneBadge: Record<Tone, string> = {
  success: 'bg-success/10 text-success',
  primary: 'bg-primary/10 text-primary',
  warning: 'bg-warning/10 text-warning',
  error: 'bg-error/10 text-error',
  neutral: 'bg-elevated text-muted',
  muted: 'bg-elevated/60 text-muted',
}

// The dot carries the status colour; it matches the bar in the statuses card.
const toneDot: Record<Tone, string> = {
  success: 'bg-success',
  primary: 'bg-primary',
  warning: 'bg-warning',
  error: 'bg-error',
  neutral: 'bg-(--ui-text-dimmed)',
  muted: 'bg-(--ui-border-accented)',
}

// Only these statuses describe the e-Factura state. A paid or overdue status
// replaced it, so the state is unknown from the row and is not guessed. The
// colours are the ones the statuses card uses.
const efStates: Record<string, Badge> = {
  draft: { label: 'efDraft', tone: 'neutral' },
  issued: { label: 'efIssued', tone: 'neutral' },
  sent_to_provider: { label: 'efSent', tone: 'warning' },
  validated: { label: 'efValidated', tone: 'success' },
  synced: { label: 'efSynced', tone: 'primary' },
  rejected: { label: 'efRejected', tone: 'error' },
  cancelled: { label: 'efCancelled', tone: 'muted' },
}

function efBadge(item: RecentActivityItem): Badge {
  const state = efStates[item.status]
  if (!state) return { label: $t('dashboard.cards.efUnknown'), tone: 'neutral' }
  return { label: $t(`dashboard.cards.${state.label}`), tone: state.tone }
}

function localToday() {
  const now = new Date()
  return `${now.getFullYear()}-${String(now.getMonth() + 1).padStart(2, '0')}-${String(now.getDate()).padStart(2, '0')}`
}

/** Payment state from the paid date, the amount paid and the due date. */
function payBadge(item: RecentActivityItem): Badge | null {
  if (item.status === 'cancelled') return null
  const incoming = item.direction === 'incoming'
  const total = Number(item.total || 0)
  const paid = item.amountPaid !== undefined ? Number(item.amountPaid || 0) : null

  if (item.paidAt || (paid !== null && total > 0 && paid >= total)) {
    return { label: $t(incoming ? 'dashboard.cards.payPaid' : 'dashboard.cards.payCollected'), tone: 'success' }
  }
  if (paid !== null && paid > 0 && paid < total) {
    return { label: $t(incoming ? 'dashboard.cards.payPartialPaid' : 'dashboard.cards.payPartialCollected'), tone: 'warning' }
  }
  if (item.dueDate) {
    const due = item.dueDate.slice(0, 10)
    const today = localToday()
    if (due < today) return { label: $t('dashboard.cards.payOverdue'), tone: 'error' }
    if (due === today) return { label: $t('dashboard.cards.payDueToday'), tone: 'warning' }
    return { label: $t('dashboard.cards.payInTerm'), tone: 'neutral' }
  }
  if (paid !== null) {
    return { label: $t(incoming ? 'dashboard.cards.payUnpaid' : 'dashboard.cards.payUncollected'), tone: 'neutral' }
  }
  return { label: $t('dashboard.cards.payUnknown'), tone: 'neutral' }
}

function formatDate(value: string | null) {
  if (!value) return '-'
  return new Date(`${value.slice(0, 10)}T00:00:00`).toLocaleDateString(intlLocale, { day: 'numeric', month: 'short', year: 'numeric' })
}

const rows = computed(() => props.data.slice(0, 8).map((item) => {
  const incoming = item.direction === 'incoming'
  return {
    item,
    partner: (incoming ? item.senderName : item.receiverName) || '-',
    currency: item.currency || 'RON',
    ef: efBadge(item),
    pay: payBadge(item),
    date: formatDate(item.issueDate),
    directionLabel: $t(incoming ? 'dashboard.cards.dirReceived' : 'dashboard.cards.dirIssued'),
  }
}))

const singleCurrency = computed(() => {
  const codes = new Set(rows.value.map(r => r.currency))
  return codes.size === 1 ? [...codes][0]! : null
})

const totalHeader = computed(() => singleCurrency.value
  ? `${$t('dashboard.cards.colTotal')} · ${singleCurrency.value}`
  : $t('dashboard.cards.colTotal'))

const outgoingRows = computed(() => rows.value.filter(r => r.item.direction !== 'incoming'))
const incomingRows = computed(() => rows.value.filter(r => r.item.direction === 'incoming'))
const outgoingCount = computed(() => outgoingRows.value.length)
const incomingCount = computed(() => incomingRows.value.length)
const outgoingTotal = computed(() => outgoingRows.value.reduce((sum, r) => sum + (Number(r.item.total) || 0), 0))
const incomingTotal = computed(() => incomingRows.value.reduce((sum, r) => sum + (Number(r.item.total) || 0), 0))

// The whole row opens the invoice; the number stays a real link for keyboard
// and middle-click, so clicks that land on a link are left to it.
function open(id: string, event: MouseEvent) {
  if ((event.target as HTMLElement | null)?.closest('a')) return
  if (window.getSelection()?.toString()) return
  navigateTo(`/invoices/${id}`)
}
</script>
