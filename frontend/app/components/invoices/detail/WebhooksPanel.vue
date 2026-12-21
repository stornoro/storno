<script setup lang="ts">
// Webhook deliveries of one invoice: four figures, then one row per delivery with a retry action.
const props = defineProps<{
  deliveries: any[]
  loading?: boolean
  retryingId: string | null
}>()

const emit = defineEmits<{ retry: [delivery: any] }>()

const { t: $t } = useI18n()
const { formatDateTime } = useDate()

const stats = computed(() => {
  const list = props.deliveries
  const timed = list.filter(d => d.durationMs != null)
  const avg = timed.length ? Math.round(timed.reduce((sum, d) => sum + Number(d.durationMs), 0) / timed.length) : null
  return [
    { label: $t('invoices.detail.webhooks.deliveries'), value: list.length },
    { label: $t('invoices.detail.webhooks.succeeded'), value: list.filter(d => d.status === 'success').length, tone: 'success' as const },
    { label: $t('invoices.detail.webhooks.failed'), value: list.filter(d => d.status === 'failed').length, tone: 'error' as const },
    { label: $t('invoices.detail.webhooks.avgDuration'), value: avg != null ? `${avg} ms` : '-' },
  ]
})

function statusColor(status: string) {
  if (status === 'success') return 'success' as const
  if (status === 'failed') return 'error' as const
  if (status === 'retrying') return 'warning' as const
  return 'neutral' as const
}

function statusIcon(status: string) {
  if (status === 'success') return 'i-lucide-check'
  if (status === 'failed') return 'i-lucide-x'
  if (status === 'retrying') return 'i-lucide-rotate-cw'
  return 'i-lucide-clock'
}
</script>

<template>
  <div class="mt-4 space-y-4">
    <div v-if="loading" class="rounded-lg border border-default bg-default py-10 text-center">
      <UIcon name="i-lucide-loader-2" class="mx-auto size-6 animate-spin text-muted" />
    </div>

    <template v-else-if="deliveries.length">
      <SharedStatStrip :items="stats" />

      <section class="overflow-hidden rounded-lg border border-default bg-default">
        <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
          <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.webhooks.title') }}</h3>
          <UButton to="/settings/webhooks" variant="link" size="sm" class="px-0">{{ $t('invoices.detail.webhooks.settings') }}</UButton>
        </header>
        <div class="overflow-x-auto">
          <table class="w-full min-w-[820px] text-sm">
            <thead class="bg-muted text-xs text-muted">
              <tr>
                <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('invoices.detail.webhooks.event') }}</th>
                <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('common.status') }}</th>
                <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('invoices.detail.webhooks.endpoint') }}</th>
                <th scope="col" class="px-4 py-2.5 text-right font-semibold">HTTP</th>
                <th scope="col" class="px-4 py-2.5 text-right font-semibold">{{ $t('invoices.detail.webhooks.duration') }}</th>
                <th scope="col" class="px-4 py-2.5 text-left font-semibold">{{ $t('invoices.detail.webhooks.triggered') }}</th>
                <th scope="col" class="px-4 py-2.5 text-right font-semibold">{{ $t('common.actions') }}</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-(--ui-border)">
              <tr v-for="d in deliveries" :key="d.id" class="align-top">
                <td class="px-4 py-3">
                  <div class="font-mono text-xs font-semibold text-highlighted">{{ d.eventType }}</div>
                  <div v-if="d.attempt > 1 || d.errorMessage" class="mt-1 text-xs break-words" :class="d.errorMessage ? 'text-error' : 'text-muted'">
                    <span v-if="d.attempt > 1">{{ $t('invoices.webhookAttempt', { n: d.attempt }) }}</span>
                    <span v-if="d.attempt > 1 && d.errorMessage"> · </span>
                    <span v-if="d.errorMessage">{{ d.errorMessage }}</span>
                  </div>
                </td>
                <td class="px-4 py-3">
                  <UBadge :color="statusColor(d.status)" variant="subtle" :icon="statusIcon(d.status)">{{ d.status }}</UBadge>
                </td>
                <td class="max-w-72 px-4 py-3">
                  <template v-if="d.endpoint?.url">
                    <div v-if="d.endpoint.description" class="font-semibold text-highlighted truncate">{{ d.endpoint.description }}</div>
                    <div class="font-mono text-xs text-muted truncate" :title="d.endpoint.url">{{ d.endpoint.url }}</div>
                  </template>
                  <span v-else class="text-muted">-</span>
                </td>
                <td class="px-4 py-3 text-right tabular-nums" :class="d.responseStatusCode >= 400 ? 'font-semibold text-error' : ''">{{ d.responseStatusCode || '-' }}</td>
                <td class="px-4 py-3 text-right tabular-nums whitespace-nowrap">{{ d.durationMs != null ? `${d.durationMs} ms` : '-' }}</td>
                <td class="px-4 py-3 tabular-nums whitespace-nowrap">{{ formatDateTime(d.triggeredAt) }}</td>
                <td class="px-4 py-3 text-right">
                  <UButton
                    v-if="d.endpoint?.id"
                    icon="i-lucide-rotate-cw"
                    size="xs"
                    variant="outline"
                    color="neutral"
                    :loading="retryingId === d.id"
                    :disabled="retryingId !== null"
                    @click="emit('retry', d)"
                  >
                    {{ $t('invoices.webhookRetry') }}
                  </UButton>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>
    </template>

    <div v-else class="rounded-lg border border-default bg-default">
      <UEmpty icon="i-lucide-webhook" :title="$t('invoices.noWebhooks')" class="py-8" />
    </div>
  </div>
</template>
