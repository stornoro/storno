<script setup lang="ts">
// The invoice a modal acts on: number, partner, date and total, so nobody confirms on the wrong document.
const props = defineProps<{ invoice: any }>()
const { formatMoney } = useMoney()
const { formatDate } = useDate()

const partner = computed(() => props.invoice.direction === 'incoming'
  ? props.invoice.senderName
  : (props.invoice.clientName || props.invoice.receiverName))
</script>

<template>
  <div class="flex items-center justify-between gap-3 rounded-lg border border-default bg-muted px-3 py-2.5">
    <div class="min-w-0">
      <div class="font-semibold text-highlighted truncate">{{ invoice.number }}</div>
      <div class="text-xs text-muted truncate">
        <span v-if="partner">{{ partner }} · </span>{{ formatDate(invoice.issueDate) }}
      </div>
    </div>
    <div class="shrink-0 font-bold tabular-nums text-highlighted">{{ formatMoney(invoice.total, invoice.currency) }}</div>
  </div>
</template>
