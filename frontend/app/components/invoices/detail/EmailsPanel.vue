<script setup lang="ts">
// Emails sent for one invoice: the list on the left, the delivery of the chosen one on the right.
const props = defineProps<{
  logs: any[]
  /** Shows the send button (outgoing invoices that are issued and not cancelled). */
  canSend?: boolean
}>()

const emit = defineEmits<{ send: [] }>()

const { t: $t } = useI18n()
const { formatDateTime } = useDate()

const selectedId = ref<string | null>(null)
const selected = computed(() => props.logs.find(l => l.id === selectedId.value) ?? props.logs[0] ?? null)

function statusColor(status: string): 'info' | 'success' | 'warning' | 'error' | 'neutral' {
  const map: Record<string, 'info' | 'success' | 'warning' | 'error' | 'neutral'> = { queued: 'neutral', sent: 'info', delivered: 'success', bounced: 'warning', failed: 'error' }
  return map[status] || 'neutral'
}

function eventTileClass(eventType: string) {
  const map: Record<string, string> = {
    send: 'bg-elevated text-toned',
    delivery: 'bg-success/10 text-success',
    bounce: 'bg-warning/10 text-warning',
    complaint: 'bg-error/10 text-error',
    reject: 'bg-error/10 text-error',
    open: 'bg-info/10 text-info',
    click: 'bg-info/10 text-info',
  }
  return map[eventType] || 'bg-elevated text-muted'
}

function eventIcon(eventType: string) {
  const map: Record<string, string> = {
    send: 'send', delivery: 'check', bounce: 'alert-triangle',
    complaint: 'flag', reject: 'x', open: 'eye', click: 'mouse-pointer-click',
  }
  return `i-lucide-${map[eventType] || 'circle'}`
}

/** The time of an event, with the delay since the email was sent when there is one. */
function eventTime(sentAt: string, eventTimestamp: string) {
  const diffMs = new Date(eventTimestamp).getTime() - new Date(sentAt).getTime()
  if (diffMs < 1000) return formatDateTime(eventTimestamp)

  const diffMin = Math.floor(diffMs / 60000)
  const diffHours = Math.floor(diffMs / 3600000)
  const diffDays = Math.floor(diffMs / 86400000)

  let relative = ''
  if (diffDays > 0) {
    const remainHours = Math.floor((diffMs % 86400000) / 3600000)
    relative = `+${diffDays}z${remainHours > 0 ? ` ${remainHours}h` : ''}`
  }
  else if (diffHours > 0) {
    const remainMin = Math.floor((diffMs % 3600000) / 60000)
    relative = `+${diffHours}h${remainMin > 0 ? ` ${remainMin}min` : ''}`
  }
  else {
    relative = `+${diffMin}min`
  }
  return `${formatDateTime(eventTimestamp)} (${relative})`
}
</script>

<template>
  <div class="mt-4 grid grid-cols-1 items-start gap-4" :class="selected ? 'lg:grid-cols-[minmax(0,5fr)_minmax(0,7fr)]' : ''">
    <section class="overflow-hidden rounded-lg border border-default bg-default">
      <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
        <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.emails.sent') }}</h3>
        <UButton v-if="canSend" icon="i-lucide-send" size="sm" @click="emit('send')">{{ $t('invoices.sendEmail') }}</UButton>
      </header>

      <ul v-if="logs.length" class="divide-y divide-(--ui-border)">
        <li v-for="log in logs" :key="log.id">
          <button
            type="button"
            class="flex w-full items-start gap-3 px-4 py-3 text-left transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary"
            :class="selected?.id === log.id ? 'bg-primary/5 shadow-[inset_3px_0_0_var(--ui-primary)]' : 'hover:bg-elevated/50'"
            :aria-current="selected?.id === log.id ? 'true' : undefined"
            @click="selectedId = log.id"
          >
            <UIcon name="i-lucide-mail" class="mt-0.5 size-4 shrink-0 text-muted" />
            <span class="min-w-0 flex-1">
              <span class="flex flex-wrap items-center gap-2">
                <span class="truncate font-semibold text-highlighted">{{ log.toEmail }}</span>
                <UBadge :color="statusColor(log.status)" variant="subtle" size="sm">{{ $t(`emailStatus.${log.status}`) }}</UBadge>
              </span>
              <span class="mt-0.5 block truncate text-sm text-muted">{{ log.subject }}</span>
              <span class="mt-0.5 block text-xs tabular-nums text-muted">{{ formatDateTime(log.sentAt) }}</span>
            </span>
          </button>
        </li>
      </ul>
      <UEmpty v-else icon="i-lucide-mail" :title="$t('invoices.noEmails')" class="py-8" />
    </section>

    <section v-if="selected" class="rounded-lg border border-default bg-default">
      <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
        <h3 class="min-w-0 truncate text-sm font-semibold text-highlighted">{{ selected.subject }}</h3>
        <UBadge :color="statusColor(selected.status)" variant="subtle">{{ $t(`emailStatus.${selected.status}`) }}</UBadge>
      </header>

      <dl class="border-b border-default px-4 py-2 text-sm">
        <div v-if="selected.fromEmail" class="flex justify-between gap-4 py-1.5">
          <dt class="shrink-0 text-muted">{{ $t('emailAudit.from') }}</dt>
          <dd class="min-w-0 break-words text-right font-medium text-highlighted">{{ selected.fromName ? `${selected.fromName} <${selected.fromEmail}>` : selected.fromEmail }}</dd>
        </div>
        <div class="flex justify-between gap-4 py-1.5">
          <dt class="shrink-0 text-muted">{{ $t('invoices.detail.emails.to') }}</dt>
          <dd class="min-w-0 break-words text-right font-medium text-highlighted">{{ selected.toEmail }}</dd>
        </div>
        <div v-if="selected.ccEmails?.length" class="flex justify-between gap-4 py-1.5">
          <dt class="shrink-0 text-muted">CC</dt>
          <dd class="min-w-0 break-words text-right font-medium text-highlighted">{{ selected.ccEmails.join(', ') }}</dd>
        </div>
        <div v-if="selected.bccEmails?.length" class="flex justify-between gap-4 py-1.5">
          <dt class="shrink-0 text-muted">BCC</dt>
          <dd class="min-w-0 break-words text-right font-medium text-highlighted">{{ selected.bccEmails.join(', ') }}</dd>
        </div>
        <div class="flex justify-between gap-4 py-1.5">
          <dt class="shrink-0 text-muted">{{ $t('invoices.detail.emails.sentAt') }}</dt>
          <dd class="tabular-nums font-medium text-highlighted">{{ formatDateTime(selected.sentAt) }}</dd>
        </div>
      </dl>

      <ol v-if="selected.events?.length" class="p-4">
        <li v-for="(event, idx) in selected.events" :key="event.id" class="flex gap-3">
          <div class="flex flex-col items-center">
            <span class="flex size-[26px] shrink-0 items-center justify-center rounded-full" :class="eventTileClass(event.eventType)">
              <UIcon :name="eventIcon(event.eventType)" class="size-3.5" />
            </span>
            <span v-if="idx < selected.events.length - 1" class="my-0.5 w-0.5 flex-1 bg-(--ui-border)" />
          </div>
          <div class="min-w-0 flex-1" :class="idx < selected.events.length - 1 ? 'pb-4' : ''">
            <div class="text-sm font-semibold text-highlighted">{{ $t(`emailEventType.${event.eventType}`) }}</div>
            <div class="text-xs tabular-nums text-muted">
              {{ eventTime(selected.sentAt, event.timestamp) }}<span v-if="event.eventDetail"> · {{ event.eventDetail }}</span>
            </div>
            <div v-if="event.bounceType" class="mt-1.5 flex items-start gap-2 rounded-md border border-error/25 bg-error/10 px-2.5 py-1.5 text-xs text-error">
              <UIcon name="i-lucide-alert-triangle" class="mt-0.5 size-3.5 shrink-0" />
              <span>{{ event.bounceType }}{{ event.bounceSubType ? ` / ${event.bounceSubType}` : '' }}</span>
            </div>
            <div v-if="event.linkClicked" class="mt-1 flex items-center gap-1.5 truncate text-xs text-muted">
              <UIcon name="i-lucide-external-link" class="size-3 shrink-0" /><span class="truncate">{{ event.linkClicked }}</span>
            </div>
          </div>
        </li>
      </ol>
      <p v-else class="p-4 text-sm text-muted">{{ $t('emailAudit.noEvents') }}</p>
    </section>
  </div>
</template>
