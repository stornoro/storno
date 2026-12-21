<template>
  <UModal v-model:open="open" :ui="{ footer: 'bg-muted/60' }">
    <template #header>
      <div class="flex items-center gap-3 min-w-0">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
          <UIcon name="i-lucide-banknote" class="size-5" />
        </span>
        <div class="min-w-0">
          <h3 class="font-semibold text-highlighted">{{ $t('invoices.recordPayment') }}</h3>
          <p class="truncate text-sm text-muted">{{ invoice.number }}<span v-if="partnerName"> · {{ partnerName }}</span></p>
        </div>
      </div>
    </template>
    <template #body>
      <div class="space-y-4">
        <!-- Balance summary -->
        <div class="overflow-hidden rounded-lg border border-default text-sm">
          <div class="space-y-1 px-3.5 py-2.5">
            <div class="flex items-center justify-between text-muted">
              <span>{{ $t('invoices.total') }}</span>
              <span class="tabular-nums font-medium text-highlighted">{{ formatMoney(invoice.total, invoice.currency as any) }}</span>
            </div>
            <div v-if="Number(invoice.amountPaid) > 0" class="flex items-center justify-between text-muted">
              <span>{{ $t('invoices.amountPaid') }}</span>
              <span class="tabular-nums font-medium text-success">-{{ formatMoney(invoice.amountPaid, invoice.currency as any) }}</span>
            </div>
          </div>
          <div class="flex items-center justify-between border-t border-default bg-muted px-3.5 py-2.5">
            <span class="font-semibold text-highlighted">{{ $t('invoices.balance') }}</span>
            <span class="text-xl font-bold tabular-nums text-highlighted">{{ formatMoney(invoice.balance, invoice.currency as any) }}</span>
          </div>
        </div>

        <!-- Amount input + quick shortcuts -->
        <UFormField :label="$t('invoices.paymentAmount')">
          <UInput
            v-model="form.amount"
            type="number"
            step="0.01"
            min="0.01"
            :max="invoice.balance"
            placeholder="0.00"
            size="xl"
            class="w-full"
            :ui="{ base: 'text-xl font-bold tabular-nums', trailing: 'pe-3' }"
          >
            <template #trailing>
              <span class="text-sm font-semibold text-muted">{{ invoice.currency }}</span>
            </template>
          </UInput>
          <template #hint>
            <div class="flex items-center gap-1.5 mt-2">
              <UButton
                v-for="shortcut in amountShortcuts"
                :key="shortcut.pct"
                size="xs"
                :variant="isActiveShortcut(shortcut.value) ? 'solid' : 'outline'"
                :color="isActiveShortcut(shortcut.value) ? 'primary' : 'neutral'"
                @click="form.amount = shortcut.value"
              >
                {{ shortcut.label }}
              </UButton>
            </div>
          </template>
        </UFormField>

        <!-- Payment method + date side by side -->
        <div class="grid grid-cols-2 gap-3">
          <UFormField :label="$t('invoices.paymentMethod')">
            <USelectMenu v-model="form.paymentMethod" :items="paymentMethodOptions" value-key="value" class="w-full" />
          </UFormField>
          <UFormField :label="$t('invoices.paymentDate')">
            <UInput v-model="form.paymentDate" type="date" class="w-full" />
          </UFormField>
        </div>

        <!-- Reference -->
        <UFormField :label="$t('invoices.paymentReference')">
          <UInput v-model="form.reference" :placeholder="'OP-001'" class="w-full" />
        </UFormField>

        <!-- Notes -->
        <UFormField :label="$t('common.notes')">
          <UTextarea v-model="form.notes" :rows="2" class="w-full" />
        </UFormField>

        <!-- What the invoice looks like after this payment -->
        <div
          v-if="isValid"
          class="flex items-start gap-2.5 rounded-lg border px-3 py-2.5 text-sm"
          :class="remainingAfter <= 0 ? 'border-success/25 bg-success/10 text-success' : 'border-default bg-muted text-toned'"
        >
          <UIcon :name="remainingAfter <= 0 ? 'i-lucide-check' : 'i-lucide-info'" class="mt-0.5 size-4 shrink-0" />
          <span v-if="remainingAfter <= 0">{{ $t('invoices.detail.payments.afterPaid') }}</span>
          <span v-else>{{ $t('invoices.detail.payments.afterPartial', { amount: formatMoney(remainingAfter, invoice.currency as any) }) }}</span>
        </div>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton variant="ghost" color="neutral" @click="open = false">{{ $t('common.cancel') }}</UButton>
        <UButton :loading="saving" :disabled="!isValid" @click="onSave">
          {{ $t('invoices.recordPayment') }}
        </UButton>
      </div>
    </template>
  </UModal>
</template>

<script setup lang="ts">
import type { Invoice } from '~/types'

const props = defineProps<{
  invoice: Invoice
}>()

const emit = defineEmits<{
  recorded: []
}>()

const { t: $t } = useI18n()
const { formatMoney } = useMoney()
const { fetchDefaults, paymentMethodOptions } = useInvoiceDefaults()

const open = defineModel<boolean>('open', { default: false })
const saving = ref(false)
const invoiceStore = useInvoiceStore()

fetchDefaults()

const form = ref({
  amount: '',
  paymentMethod: 'bank_transfer',
  paymentDate: new Date().toISOString().split('T')[0],
  reference: '',
  notes: '',
})

const amountShortcuts = computed(() => {
  const balance = Number(props.invoice.balance)
  return [
    { pct: 25, label: '25%', value: (balance * 0.25).toFixed(2) },
    { pct: 50, label: '50%', value: (balance * 0.5).toFixed(2) },
    { pct: 75, label: '75%', value: (balance * 0.75).toFixed(2) },
    { pct: 100, label: '100%', value: balance.toFixed(2) },
  ]
})

function isActiveShortcut(value: string): boolean {
  return Number(form.value.amount).toFixed(2) === value
}

const partnerName = computed(() => props.invoice.direction === 'incoming'
  ? props.invoice.senderName
  : (props.invoice.clientName || props.invoice.receiverName))

/** The balance left once this payment is saved, rounded to cents so 0.1 + 0.2 cannot leave a stray cent. */
const remainingAfter = computed(() =>
  Math.round((Number(props.invoice.balance) - Number(form.value.amount || 0)) * 100) / 100,
)

const isValid = computed(() => {
  const amount = Number(form.value.amount)
  return amount > 0 && amount <= Number(props.invoice.balance) && form.value.paymentMethod
})

watch(open, (val) => {
  if (val) {
    form.value.amount = props.invoice.balance
    form.value.paymentMethod = 'bank_transfer'
    form.value.paymentDate = new Date().toISOString().split('T')[0]
    form.value.reference = ''
    form.value.notes = ''
  }
})

async function onSave() {
  saving.value = true
  const result = await invoiceStore.recordPayment(props.invoice.id, {
    amount: form.value.amount,
    paymentMethod: form.value.paymentMethod,
    paymentDate: form.value.paymentDate || undefined,
    reference: form.value.reference || undefined,
    notes: form.value.notes || undefined,
  })
  saving.value = false

  if (result) {
    open.value = false
    useToast().add({ title: $t('invoices.paymentRecorded'), color: 'success' })
    emit('recorded')
  }
  else {
    useToast().add({ title: invoiceStore.error || $t('invoices.paymentError'), color: 'error' })
  }
}
</script>
