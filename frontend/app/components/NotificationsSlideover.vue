<script setup lang="ts">
import type { BackendNotification } from '~/composables/useExportNotifications'

const { t: $t } = useI18n()
const { isNotificationsSlideoverOpen } = useDashboard()
const authStore = useAuthStore()
const { notifications, unreadCount, markAllRead, downloadExport, start, stop } = useNotifications()

let started = false

if (import.meta.client) {
  watchEffect(() => {
    const userId = authStore.user?.id
    if (userId && !started) {
      start()
      started = true
    }
  })
}

onUnmounted(() => {
  if (started) {
    stop()
    started = false
  }
})

function channelIcon(notification: BackendNotification): string {
  const typeMap: Record<string, string> = {
    'export_ready': 'i-lucide-archive',
    'sync.error': 'i-lucide-alert-circle',
    'sync.completed': 'i-lucide-refresh-cw',
    'efactura.new_documents': 'i-lucide-cloud-download',
    'invoice.validated': 'i-lucide-check-circle',
    'invoice.rejected': 'i-lucide-x-circle',
    'invoice.overdue': 'i-lucide-alert-triangle',
    'invoice.due_today': 'i-lucide-calendar-clock',
    'invoice.due_soon': 'i-lucide-calendar-clock',
    'token.expiring_soon': 'i-lucide-clock',
    'token.refresh_failed': 'i-lucide-key-round',
    'token.missing': 'i-lucide-key-round',
    'payment.received': 'i-lucide-banknote',
    'proforma.expiring_soon': 'i-lucide-clock',
    'proforma.expired': 'i-lucide-calendar-x',
    'fiscal.deadline': 'i-lucide-calendar-days',
    'declaration.draft_ready': 'i-lucide-file-check',
    'declaration.payment_due': 'i-lucide-banknote-arrow-up',
    'declaration.accepted': 'i-lucide-file-check-2',
    'declaration.rejected': 'i-lucide-file-x-2',
    'declaration.retry_exhausted': 'i-lucide-server-crash',
    'spv.unpaid_balance': 'i-lucide-alert-octagon',
    'partner.status_changed': 'i-lucide-shield-alert',
    'expiry.due': 'i-lucide-car',
  }
  return typeMap[notification.type] || 'i-lucide-bell'
}

function iconColor(notification: BackendNotification): string {
  if (notification.isRead) return 'text-(--ui-text-muted)'
  const errorTypes = ['sync.error', 'invoice.rejected', 'token.refresh_failed', 'token.missing', 'spv.unpaid_balance', 'declaration.rejected', 'declaration.retry_exhausted']
  const warnTypes = ['invoice.overdue', 'invoice.due_today', 'invoice.due_soon', 'token.expiring_soon', 'proforma.expiring_soon', 'proforma.expired', 'fiscal.deadline', 'declaration.payment_due', 'partner.status_changed', 'expiry.due']
  const successTypes = ['invoice.validated', 'payment.received', 'efactura.new_documents', 'sync.completed', 'declaration.accepted']
  if (errorTypes.includes(notification.type)) return 'text-error'
  if (warnTypes.includes(notification.type)) return 'text-warning'
  if (successTypes.includes(notification.type)) return 'text-success'
  return 'text-(--ui-text-highlighted)'
}

const { formatRelative } = useDate()

function formatDate(dateStr: string): string {
  if (!dateStr) return ''
  return formatRelative(dateStr)
}

function resolvedTitle(n: BackendNotification): string {
  const key = n.data?.titleKey as string | undefined
  if (key) {
    const titleParams = (n.data?.titleParams as Record<string, string>) || {}
    const messageParams = (n.data?.messageParams as Record<string, string>) || {}
    const translated = $t(`backendMessages.${key}`, { ...messageParams, ...titleParams })
    if (translated !== `backendMessages.${key}`) return translated
  }
  return n.title
}

function resolvedMessage(n: BackendNotification): string {
  const key = n.data?.messageKey as string | undefined
  if (key) {
    const params = (n.data?.messageParams as Record<string, string | number>) || {}
    const count = typeof params.count === 'number' ? params.count : Number(params.count)
    const translated = Number.isFinite(count)
      ? $t(`backendMessages.${key}`, params, count)
      : $t(`backendMessages.${key}`, params)
    if (translated !== `backendMessages.${key}`) return translated
  }
  return n.message
}

function notificationLink(n: BackendNotification): string | null {
  const invoiceId = n.data?.invoiceId as string | undefined
  if (invoiceId && n.type.startsWith('invoice.')) return `/invoices/${invoiceId}`
  if (n.type === 'efactura.new_documents') return '/efactura'
  if (n.type === 'spv.document_received') {
    const documentId = n.data?.documentId as string | undefined
    return documentId ? `/spv?document=${documentId}` : '/spv'
  }
  if (n.type === 'spv.new_documents') return '/spv'
  if (n.type === 'spv.unpaid_balance') {
    const documentId = n.data?.documentId as string | undefined
    return documentId ? `/spv?document=${documentId}` : '/spv'
  }
  if (n.type === 'sync.error' || n.type === 'sync.completed') return '/efactura'
  if (n.type === 'token.expiring_soon' || n.type === 'token.refresh_failed' || n.type === 'token.missing') return '/efactura'
  if (n.type === 'fiscal.deadline') return '/fiscal-calendar'
  if (n.type === 'declaration.draft_ready' || n.type === 'declaration.payment_due') {
    const declarationId = n.data?.declarationId as string | undefined
    return declarationId ? `/declarations/${declarationId}` : '/declarations'
  }
  if (n.type === 'expiry.due') {
    const vehicleId = n.data?.vehicleId as string | undefined
    return vehicleId ? `/vehicles/${vehicleId}` : '/expiries'
  }
  if (n.type === 'partner.status_changed') {
    const partnerId = n.data?.partnerId as string | undefined
    const base = n.data?.partnerType === 'supplier' ? '/suppliers' : '/clients'
    return partnerId ? `${base}/${partnerId}` : base
  }
  if (n.type === 'payment.received' && invoiceId) return `/invoices/${invoiceId}`
  return n.link ?? null
}

function onDownload(notification: BackendNotification) {
  const url = notification.data?.downloadUrl
  const filename = notification.data?.filename || 'export.zip'
  downloadExport(url, filename)
}

// Push delivery status — small line under each notification when relevant.
// Hidden when the row was never expected to push (no `push` payload, or push
// wasn't attempted and there's no skip reason).
function pushStatusLabel(n: BackendNotification): string | null {
  const p = n.push
  if (!p) return null
  if (p.skippedReason === 'quiet_hours') return $t('notifications.push.skippedQuietHours')
  if (p.skippedReason === 'no_devices') return $t('notifications.push.skippedNoDevices')
  if (!p.attempted) return null
  if (p.sentAt) return $t('notifications.push.delivered')
  if (p.error) return $t('notifications.push.failed')
  return null
}

function pushStatusIcon(n: BackendNotification): string {
  const p = n.push
  if (p?.sentAt) return 'i-lucide-check-circle-2'
  if (p?.skippedReason) return 'i-lucide-moon'
  return 'i-lucide-alert-triangle'
}

function pushStatusClass(n: BackendNotification): string {
  const p = n.push
  if (p?.sentAt) return 'text-success'
  if (p?.skippedReason) return 'text-(--ui-text-muted)'
  return 'text-warning'
}
</script>

<template>
  <USlideover
    v-model:open="isNotificationsSlideoverOpen"
    :title="$t('notifications.title')"
  >
    <template #header>
      <div class="flex items-center justify-between w-full">
        <span class="text-lg font-semibold">{{ $t('notifications.title') }}</span>
        <UButton
          v-if="unreadCount > 0"
          variant="link"
          size="xs"
          @click="markAllRead"
        >
          {{ $t('notifications.markAllRead') }}
        </UButton>
      </div>
    </template>

    <template #body>
      <div v-if="notifications.length === 0" class="text-center py-12 text-sm text-(--ui-text-muted)">
        {{ $t('notifications.empty') }}
      </div>

      <div
        v-for="n in notifications"
        :key="n.id"
        class="px-3 py-2.5 rounded-md hover:bg-elevated/50 flex items-start gap-3 -mx-3 first:-mt-3 last:-mb-3"
      >
        <div class="mt-0.5 shrink-0">
          <UIcon :name="channelIcon(n)" class="size-5" :class="iconColor(n)" />
        </div>

        <div class="text-sm flex-1 min-w-0">
          <p class="flex items-center justify-between gap-2">
            <span class="font-medium truncate" :class="n.isRead ? 'text-(--ui-text-muted)' : 'text-(--ui-text-highlighted)'">
              {{ resolvedTitle(n) }}
            </span>
            <time :datetime="n.sentAt" class="text-(--ui-text-dimmed) text-xs shrink-0">
              {{ formatDate(n.sentAt) }}
            </time>
          </p>
          <p class="text-(--ui-text-dimmed) mt-0.5">{{ resolvedMessage(n) }}</p>
          <p v-if="pushStatusLabel(n)" class="text-xs mt-0.5 flex items-center gap-1" :class="pushStatusClass(n)">
            <UIcon :name="pushStatusIcon(n)" class="size-3" />
            {{ pushStatusLabel(n) }}
          </p>
          <div class="flex items-center gap-2 mt-1.5">
            <UButton
              v-if="n.type === 'export_ready' && n.data?.downloadUrl"
              size="xs"
              variant="soft"
              icon="i-lucide-download"
              @click="onDownload(n)"
            >
              {{ $t('invoices.exportZipDownload') }}
            </UButton>
            <NuxtLink
              v-if="notificationLink(n)"
              :to="notificationLink(n)!"
              class="text-xs text-primary font-medium hover:underline"
              @click="isNotificationsSlideoverOpen = false"
            >
              {{ $t('notifications.seeDetails') }}
            </NuxtLink>
          </div>
        </div>
      </div>
    </template>
  </USlideover>
</template>
