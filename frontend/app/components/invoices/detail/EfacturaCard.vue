<script setup lang="ts">
// Where the invoice stands with ANAF: the steps taken so far, the SPV indexes and the signature check.
const props = defineProps<{
  invoice: any
  events: any[]
  signatureResult: { valid: boolean, message: string } | null
  verifying?: boolean
}>()

const emit = defineEmits<{ verify: [] }>()

const { t: $t } = useI18n()
const { formatDateTime } = useDate()

type StepState = 'done' | 'pending' | 'error'
interface Step { key: string, title: string, meta: string, state: StepState }

/** The latest event that matches, whatever order the API returns them in. */
function lastEvent(match: (e: any) => boolean): any | null {
  const found = props.events.filter(match)
  if (!found.length) return null
  return found.reduce((a, b) => (new Date(a.createdAt) > new Date(b.createdAt) ? a : b))
}

function when(event: any | null): string {
  if (!event) return ''
  return [formatDateTime(event.createdAt), event.createdBy].filter(Boolean).join(' · ')
}

const steps = computed<Step[]>(() => {
  const inv = props.invoice
  if (inv.direction === 'incoming') {
    const synced = lastEvent(e => e.metadata?.action === 'synced_from_anaf' || e.newStatus === 'synced')
    return [{ key: 'synced', title: $t('invoices.eventSyncedFromAnaf'), meta: when(synced), state: 'done' }]
  }

  const issued = lastEvent(e => e.newStatus === 'issued')
  const sent = lastEvent(e => e.metadata?.action === 'submitted_to_anaf' || e.newStatus === 'sent_to_provider')
  const validated = lastEvent(e => e.newStatus === 'validated')
  const rejected = lastEvent(e => e.newStatus === 'rejected')
  const isDraft = inv.status === 'draft'
  const isSent = !!inv.anafUploadId

  const list: Step[] = [
    { key: 'issued', title: $t('invoices.detail.stepIssued'), meta: isDraft ? $t('invoices.detail.stepWaiting') : when(issued), state: isDraft ? 'pending' : 'done' },
    {
      key: 'sent',
      title: $t('invoices.detail.stepSent'),
      meta: isSent
        ? when(sent)
        : (inv.scheduledSendAt ? $t('invoices.detail.stepScheduled', { date: formatDateTime(inv.scheduledSendAt) }) : $t('invoices.detail.stepWaiting')),
      state: isSent ? 'done' : 'pending',
    },
  ]
  if (inv.status === 'rejected') {
    list.push({ key: 'rejected', title: $t('invoices.detail.stepRejected'), meta: when(rejected), state: 'error' })
  }
  else {
    const done = inv.status === 'validated'
    list.push({ key: 'validated', title: $t('invoices.detail.stepValidated'), meta: done ? when(validated) : $t('invoices.detail.stepWaiting'), state: done ? 'done' : 'pending' })
  }
  return list
})

const badge = computed(() => {
  const status = props.invoice.status
  if (status === 'validated') return { color: 'success' as const, label: $t('documentStatus.validated') }
  if (status === 'rejected') return { color: 'error' as const, label: $t('documentStatus.rejected') }
  if (status === 'sent_to_provider') return { color: 'warning' as const, label: $t('documentStatus.sent_to_provider') }
  if (props.invoice.direction === 'incoming') return { color: 'info' as const, label: $t('documentStatus.synced') }
  return { color: 'neutral' as const, label: $t('invoices.detail.efacturaNotSent') }
})

const dotClass: Record<StepState, string> = {
  done: 'bg-success text-inverted',
  pending: 'bg-elevated text-muted ring-1 ring-inset ring-(--ui-border)',
  error: 'bg-error text-inverted',
}
const dotIcon: Record<StepState, string> = {
  done: 'i-lucide-check',
  pending: 'i-lucide-clock',
  error: 'i-lucide-x',
}
</script>

<template>
  <section class="rounded-lg border border-default bg-default">
    <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
      <h3 class="text-sm font-semibold text-highlighted">e-Factura</h3>
      <UBadge :color="badge.color" variant="subtle">{{ badge.label }}</UBadge>
    </header>

    <ol class="px-4 pt-4 pb-2">
      <li v-for="(step, idx) in steps" :key="step.key" class="flex gap-3">
        <div class="flex flex-col items-center">
          <span class="flex size-[22px] shrink-0 items-center justify-center rounded-full" :class="dotClass[step.state]">
            <UIcon :name="dotIcon[step.state]" class="size-3.5" />
          </span>
          <span v-if="idx < steps.length - 1" class="my-0.5 w-0.5 flex-1" :class="step.state === 'done' ? 'bg-success/30' : 'bg-(--ui-border)'" />
        </div>
        <div class="min-w-0" :class="idx < steps.length - 1 ? 'pb-3.5' : 'pb-1'">
          <div class="text-sm font-semibold" :class="step.state === 'pending' ? 'text-muted' : 'text-highlighted'">{{ step.title }}</div>
          <div v-if="step.meta" class="text-xs text-muted">{{ step.meta }}</div>
        </div>
      </li>
    </ol>

    <dl v-if="invoice.anafUploadId || invoice.anafDownloadId || invoice.anafMessageId" class="border-t border-default px-4 py-2 text-sm">
      <div v-if="invoice.anafUploadId" class="flex items-center justify-between gap-4 py-1.5">
        <dt class="text-muted">{{ $t('invoices.detail.uploadIndex') }}</dt>
        <dd class="font-mono text-xs font-semibold text-highlighted">{{ invoice.anafUploadId }}</dd>
      </div>
      <div v-if="invoice.anafDownloadId" class="flex items-center justify-between gap-4 py-1.5">
        <dt class="text-muted">{{ $t('invoices.detail.downloadIndex') }}</dt>
        <dd class="font-mono text-xs font-semibold text-highlighted">{{ invoice.anafDownloadId }}</dd>
      </div>
      <div v-if="invoice.anafMessageId" class="flex items-center justify-between gap-4 py-1.5">
        <dt class="text-muted">{{ $t('invoices.detail.signature') }}</dt>
        <dd>
          <span v-if="signatureResult?.valid" class="font-semibold text-success">{{ $t('invoices.signatureValid') }}</span>
          <span v-else-if="signatureResult" class="font-semibold text-error">{{ $t('invoices.signatureInvalid') }}</span>
          <UButton v-else size="xs" variant="soft" color="neutral" icon="i-lucide-shield" :loading="verifying" @click="emit('verify')">
            {{ $t('invoices.verifySignature') }}
          </UButton>
        </dd>
      </div>
    </dl>
  </section>
</template>
