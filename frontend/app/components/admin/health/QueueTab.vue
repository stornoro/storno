<script setup lang="ts">
import type { QueueHealth } from '~/composables/useAdminHealth'

const props = defineProps<{ refreshKey: number }>()

const { t: $t } = useI18n()
const L = useAdminHealthLabels()

const queue = ref<QueueHealth | null>(null)
const loading = ref(true)
const failed = ref(false)

const messageColumns = [
  { id: 'failedAt', header: $t('admin.health.queue.failedAt') },
  { id: 'messageClass', header: $t('admin.health.queue.messageClass') },
  { id: 'retries', header: $t('admin.health.queue.retries') },
  { id: 'error', header: $t('admin.health.queue.error') },
]

async function fetchQueue() {
  loading.value = true
  failed.value = false
  try {
    const { get } = useApi()
    queue.value = await get<QueueHealth>('/v1/admin/health/queue')
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}

watch(() => props.refreshKey, fetchQueue)
onMounted(fetchQueue)

const transportLabel = computed(() => queue.value ? $t(`admin.health.queue.transports.${queue.value.asyncTransport}`) : '')
</script>

<template>
  <div class="flex flex-col gap-4">
    <div v-if="loading && !queue" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl" />
    </div>

    <div v-else-if="failed && !queue" class="text-center py-8 text-sm text-error">{{ $t('admin.health.loadFailed') }}</div>

    <template v-else-if="queue">
      <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
        <AdminHealthCounter :value="queue.failed" :label="$t('admin.health.queue.failed')" tone="error" />
        <AdminHealthCounter
          :value="queue.pending"
          :label="$t('admin.health.queue.pending')"
          tone="neutral"
          :null-text="$t('admin.health.queue.unavailable')"
          :hint="queue.pending === null ? $t('admin.health.queue.unavailableHint', { transport: transportLabel }) : undefined"
        />
        <div class="rounded-md border border-default px-3 py-2">
          <div class="text-base font-medium text-highlighted mt-1">{{ transportLabel }}</div>
          <div class="text-xs text-muted mt-1.5">{{ $t('admin.health.queue.transport') }}</div>
        </div>
      </div>

      <div v-if="!queue.failed" class="text-center py-8 text-sm text-muted">{{ $t('admin.health.queue.empty') }}</div>

      <template v-else>
        <UCard class="shrink-0">
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.health.queue.byClass') }}</h3>
          </template>
          <ul class="divide-y divide-default text-sm">
            <li v-for="c in queue.byClass" :key="c.messageClass" class="flex items-center gap-3 py-2">
              <UTooltip :text="c.messageClass">
                <span class="font-mono text-xs truncate">{{ shortClassName(c.messageClass) }}</span>
              </UTooltip>
              <span class="ml-auto tabular-nums font-medium text-error">{{ c.count }}</span>
            </li>
          </ul>
          <p v-if="queue.byClassTruncated" class="text-xs text-muted mt-3">
            {{ $t('admin.health.queue.byClassTruncated', { scanned: queue.byClassScanned, total: queue.failed }) }}
          </p>
        </UCard>

        <div>
          <h3 class="font-semibold mb-2">{{ $t('admin.health.queue.latest', { n: queue.messages.length }) }}</h3>
          <UTable :data="queue.messages" :columns="messageColumns" :ui="{ td: 'align-top' }">
            <template #failedAt-cell="{ row }">
              <span class="text-sm text-muted whitespace-nowrap" :title="L.dateTime(row.original.failedAt)">{{ L.relative(row.original.failedAt) }}</span>
            </template>
            <template #messageClass-cell="{ row }">
              <UTooltip :text="row.original.messageClass || ''" :disabled="!row.original.messageClass">
                <span class="font-mono text-xs">{{ shortClassName(row.original.messageClass) }}</span>
              </UTooltip>
              <div v-if="row.original.originalTransport" class="text-xs text-dimmed">{{ row.original.originalTransport }}</div>
            </template>
            <template #retries-cell="{ row }">
              <span class="tabular-nums text-sm">{{ row.original.retryCount }}</span>
            </template>
            <template #error-cell="{ row }">
              <div class="min-w-64 max-w-2xl space-y-1">
                <UTooltip v-if="row.original.errorClass" :text="row.original.errorClass">
                  <span class="font-mono text-xs text-muted">{{ shortClassName(row.original.errorClass) }}</span>
                </UTooltip>
                <AdminHealthErrorText :text="row.original.errorMessage" />
              </div>
            </template>
          </UTable>
        </div>
      </template>
    </template>
  </div>
</template>
