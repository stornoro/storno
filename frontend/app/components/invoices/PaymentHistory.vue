<template>
  <div class="space-y-4">
    <!-- How much of the invoice is paid, split by payment method -->
    <section class="rounded-lg border border-default bg-default p-4">
      <div class="flex flex-wrap justify-between gap-3">
        <div>
          <div class="text-xs text-muted">{{ $t('invoices.detail.payments.paidSoFar') }}</div>
          <div class="text-xl font-bold tabular-nums" :class="Number(invoice.amountPaid) > 0 ? 'text-success' : 'text-highlighted'">{{ formatMoney(invoice.amountPaid, invoice.currency) }}</div>
        </div>
        <div class="text-right">
          <div class="text-xs text-muted">{{ $t('invoices.detail.payments.invoiceTotal') }}</div>
          <div class="text-xl font-bold tabular-nums text-highlighted">{{ formatMoney(invoice.total, invoice.currency) }}</div>
        </div>
      </div>
      <template v-if="Number(invoice.total) > 0">
        <div
          class="mt-3 flex h-2.5 gap-0.5 overflow-hidden rounded-full bg-elevated"
          role="img"
          :aria-label="$t('invoices.detail.payments.progressLabel', { percent: Math.round(Math.min(progressPercent, 100)) })"
        >
          <div v-for="seg in methodSegments" :key="seg.method" :class="seg.barClass" :style="{ width: `${seg.percent}%` }" />
          <div v-if="showPlainBar" class="bg-success" :style="{ width: `${Math.min(progressPercent, 100)}%` }" />
        </div>
        <div class="mt-2.5 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted">
          <span v-for="seg in methodSegments" :key="seg.method" class="inline-flex items-center gap-1.5">
            <span class="size-2 rounded-sm" :class="seg.barClass" />
            {{ $t(`invoices.paymentMethods.${seg.method}`) }}, <span class="tabular-nums">{{ formatMoney(seg.amount, invoice.currency) }}</span>
          </span>
          <span v-if="Number(invoice.balance) > 0" class="inline-flex items-center gap-1.5">
            <span class="size-2 rounded-sm bg-(--ui-border-accented)" />
            {{ $t('invoices.balance') }}, <span class="tabular-nums">{{ formatMoney(invoice.balance, invoice.currency) }}</span>
          </span>
        </div>
      </template>
    </section>

    <!-- Payments -->
    <section class="overflow-hidden rounded-lg border border-default bg-default">
      <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
        <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.payments.recorded') }}</h3>
        <slot name="actions" />
      </header>
      <div v-if="payments.length" class="overflow-x-auto">
        <table class="w-full min-w-[680px] text-sm">
          <thead class="bg-muted text-xs text-muted">
            <tr>
              <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('common.date') }}</th>
              <th scope="col" class="px-4 py-2.5 text-right font-semibold">{{ $t('invoices.paymentAmount') }}</th>
              <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('invoices.paymentMethod') }}</th>
              <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('invoices.paymentReference') }}</th>
              <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('invoices.detail.payments.receipt') }}</th>
              <th scope="col" class="px-4 py-2.5 text-right font-semibold">{{ $t('common.actions') }}</th>
            </tr>
          </thead>
          <tbody class="divide-y divide-(--ui-border)">
            <tr v-for="payment in payments" :key="payment.id" class="align-middle">
              <td class="px-4 py-3 tabular-nums whitespace-nowrap">{{ formatDate(payment.paymentDate) }}</td>
              <td class="px-4 py-3 text-right font-semibold tabular-nums text-highlighted whitespace-nowrap">{{ formatMoney(payment.amount, payment.currency) }}</td>
              <td class="px-4 py-3">
                <UBadge color="neutral" variant="subtle">{{ $t(`invoices.paymentMethods.${payment.paymentMethod}`) }}</UBadge>
              </td>
              <td class="px-4 py-3">{{ payment.reference || '-' }}</td>
              <td class="px-4 py-3">
                <UBadge v-if="payment.receiptNumber" color="success" variant="subtle" icon="i-lucide-receipt">
                  {{ $t('invoices.receipt.badge', { number: payment.receiptNumber, date: formatDate(payment.receiptDate!) }) }}
                </UBadge>
                <UButton
                  v-else-if="payment.paymentMethod === 'cash' && invoice.direction === 'outgoing' && props.canDelete !== false"
                  icon="i-lucide-receipt"
                  variant="soft"
                  size="xs"
                  @click="openReceiptModal(payment)"
                >
                  {{ $t('invoices.receipt.issue') }}
                </UButton>
                <span v-else class="text-muted">-</span>
              </td>
              <td class="px-4 py-3">
                <div class="flex justify-end gap-1">
                  <UButton
                    v-if="payment.receiptNumber"
                    icon="i-lucide-file-down"
                    variant="ghost"
                    color="neutral"
                    size="sm"
                    :loading="receiptPdfId === payment.id"
                    :aria-label="$t('invoices.receipt.downloadPdf')"
                    :title="$t('invoices.receipt.downloadPdf')"
                    @click="downloadReceipt(payment)"
                  />
                  <UButton
                    v-if="props.canDelete !== false"
                    icon="i-lucide-trash-2"
                    color="error"
                    variant="ghost"
                    size="sm"
                    :loading="deletingId === payment.id"
                    :aria-label="$t('common.delete')"
                    @click="confirmDelete(payment)"
                  />
                </div>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <div v-else class="py-8 text-center text-sm text-muted">
        {{ $t('invoices.noPayments') }}
      </div>
    </section>

    <!-- Issue receipt (chitanță) modal -->
    <UModal v-model:open="receiptModalOpen" :title="$t('invoices.receipt.issueTitle')">
      <template #body>
        <div class="space-y-4">
          <p class="text-sm text-(--ui-text-muted)">{{ $t('invoices.receipt.issueDescription') }}</p>
          <div v-if="paymentForReceipt" class="p-3 rounded border border-(--ui-border) bg-(--ui-bg-elevated) text-sm">
            <div class="font-medium">{{ formatMoney(paymentForReceipt.amount, paymentForReceipt.currency as 'RON' | 'EUR' | 'USD' | 'GBP') }}</div>
            <div class="text-xs text-(--ui-text-muted)">{{ formatDate(paymentForReceipt.paymentDate) }} &middot; {{ $t('invoices.paymentMethods.cash') }}</div>
          </div>
          <UFormField :label="$t('invoices.receipt.series')" :help="receiptSeriesOptions.length ? undefined : $t('invoices.receipt.noSeries')">
            <USelectMenu v-model="receiptSeriesId" :items="receiptSeriesOptions" value-key="value" class="w-full" />
          </UFormField>
          <UFormField :label="$t('invoices.receipt.date')">
            <UInput v-model="receiptDate" type="date" class="w-full" />
          </UFormField>
          <div class="flex justify-end gap-2">
            <UButton variant="outline" color="neutral" @click="receiptModalOpen = false">{{ $t('common.cancel') }}</UButton>
            <UButton icon="i-lucide-receipt" :loading="issuingReceipt" :disabled="!receiptSeriesOptions.length" @click="issueReceipt">{{ $t('invoices.receipt.issue') }}</UButton>
          </div>
        </div>
      </template>
    </UModal>

    <!-- Delete confirmation modal -->
    <UModal v-model:open="deleteModalOpen">
      <template #content>
        <div class="p-6 space-y-4">
          <div class="flex items-center gap-3">
            <div class="flex items-center justify-center w-10 h-10 rounded-full bg-error-100 dark:bg-error-900/30">
              <UIcon name="i-lucide-trash-2" class="size-5 text-error-500" />
            </div>
            <div>
              <h3 class="font-semibold">{{ $t('invoices.deletePaymentTitle') }}</h3>
              <p class="text-sm text-(--ui-text-muted)">{{ $t('invoices.deletePaymentDescription') }}</p>
            </div>
          </div>

          <div v-if="paymentToDelete" class="p-3 rounded border border-(--ui-border) bg-(--ui-bg-elevated) text-sm">
            <div class="font-medium">{{ formatMoney(paymentToDelete.amount, paymentToDelete.currency) }}</div>
            <div class="text-xs text-(--ui-text-muted)">
              {{ formatDate(paymentToDelete.paymentDate) }} &middot; {{ $t(`invoices.paymentMethods.${paymentToDelete.paymentMethod}`) }}
            </div>
          </div>

          <div class="flex justify-end gap-2">
            <UButton variant="outline" color="neutral" @click="deleteModalOpen = false">
              {{ $t('common.cancel') }}
            </UButton>
            <UButton color="error" :loading="deletingId !== null" @click="onDelete">
              {{ $t('common.delete') }}
            </UButton>
          </div>
        </div>
      </template>
    </UModal>
  </div>
</template>

<script setup lang="ts">
import type { Payment, Invoice } from '~/types'

const props = defineProps<{
  payments: Payment[]
  invoice: Invoice
  canDelete?: boolean
}>()

const emit = defineEmits<{
  deleted: []
  receiptIssued: []
}>()

const { t: $t } = useI18n()
const { formatMoney } = useMoney()
const { formatDate } = useDate()
const invoiceStore = useInvoiceStore()

const deletingId = ref<string | null>(null)

// Chitanță for a cash payment: number from the receipt series, dated, documents the existing payment
const seriesStore = useDocumentSeriesStore()
const receiptModalOpen = ref(false)
const paymentForReceipt = ref<Payment | null>(null)
const receiptSeriesId = ref('')
const receiptDate = ref('')
const issuingReceipt = ref(false)
const receiptPdfId = ref<string | null>(null)

const receiptSeriesOptions = computed(() =>
  seriesStore.items.filter(s => s.type === 'receipt' && s.active !== false).map(s => ({ label: `${s.prefix} (${s.nextNumber})`, value: s.id })),
)

async function openReceiptModal(payment: Payment) {
  paymentForReceipt.value = payment
  receiptDate.value = payment.paymentDate.slice(0, 10)
  if (!seriesStore.items.length) await seriesStore.fetchSeries()
  const def = seriesStore.items.find(s => s.type === 'receipt' && s.isDefault) ?? seriesStore.items.find(s => s.type === 'receipt')
  receiptSeriesId.value = def?.id ?? ''
  receiptModalOpen.value = true
}

async function issueReceipt() {
  if (!paymentForReceipt.value) return
  issuingReceipt.value = true
  const result = await invoiceStore.issuePaymentReceipt(props.invoice.id, paymentForReceipt.value.id, {
    seriesId: receiptSeriesId.value || undefined,
    date: receiptDate.value || undefined,
  })
  issuingReceipt.value = false
  if (result) {
    receiptModalOpen.value = false
    useToast().add({ title: $t('invoices.receipt.issued', { number: result.receiptNumber }), color: 'success' })
    emit('receiptIssued')
  }
  else {
    useToast().add({ title: invoiceStore.error || $t('invoices.paymentError'), color: 'error' })
  }
}

async function downloadReceipt(payment: Payment) {
  receiptPdfId.value = payment.id
  const blob = await invoiceStore.downloadPaymentReceiptPdf(props.invoice.id, payment.id)
  receiptPdfId.value = null
  if (!blob) {
    useToast().add({ title: invoiceStore.error || $t('invoices.paymentError'), color: 'error' })
    return
  }
  const url = URL.createObjectURL(blob)
  const a = document.createElement('a')
  a.href = url
  a.download = `chitanta-${payment.receiptNumber}.pdf`
  a.click()
  URL.revokeObjectURL(url)
}
const deleteModalOpen = ref(false)
const paymentToDelete = ref<Payment | null>(null)

const progressPercent = computed(() => {
  const total = Number(props.invoice.total)
  if (total === 0) return 0
  return (Number(props.invoice.amountPaid) / total) * 100
})

// One segment of the bar per payment method, widest first. The shade steps down so neighbours differ.
const SEGMENT_CLASSES = ['bg-success', 'bg-success/70', 'bg-success/50', 'bg-success/35']
const methodSegments = computed(() => {
  const total = Number(props.invoice.total)
  if (total <= 0) return []
  const byMethod = new Map<string, number>()
  for (const p of props.payments) {
    byMethod.set(p.paymentMethod, (byMethod.get(p.paymentMethod) ?? 0) + Number(p.amount))
  }
  return [...byMethod.entries()]
    .sort((a, b) => b[1] - a[1])
    .map(([method, amount], i) => ({
      method,
      amount,
      percent: Math.min(100, (amount / total) * 100),
      barClass: SEGMENT_CLASSES[Math.min(i, SEGMENT_CLASSES.length - 1)],
    }))
})

// An invoice can be marked paid with no payment rows behind it (imports, older data). The bar
// then shows the paid share in one piece, with no legend by method.
const showPlainBar = computed(() => !methodSegments.value.length && Number(props.invoice.amountPaid) > 0)

function confirmDelete(payment: Payment) {
  paymentToDelete.value = payment
  deleteModalOpen.value = true
}

async function onDelete() {
  if (!paymentToDelete.value) return
  deletingId.value = paymentToDelete.value.id
  const ok = await invoiceStore.deletePayment(props.invoice.id, paymentToDelete.value.id)
  deletingId.value = null
  deleteModalOpen.value = false
  paymentToDelete.value = null

  if (ok) {
    useToast().add({ title: $t('invoices.paymentDeleted'), color: 'success' })
    emit('deleted')
  }
  else {
    useToast().add({ title: $t('invoices.paymentError'), color: 'error' })
  }
}
</script>
