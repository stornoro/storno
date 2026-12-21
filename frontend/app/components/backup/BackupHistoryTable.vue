<script setup lang="ts">
const { t: $t } = useI18n()
const backupStore = useBackupStore()
const { formatDateTime, formatRelative } = useDate()

const statusConfig: Record<string, { color: string, icon: string }> = {
  pending: { color: 'neutral', icon: 'i-lucide-clock' },
  processing: { color: 'warning', icon: 'i-lucide-loader' },
  completed: { color: 'success', icon: 'i-lucide-check-circle' },
  failed: { color: 'error', icon: 'i-lucide-x-circle' },
}

const columns = computed(() => [
  { accessorKey: 'type', header: $t('backup.type') },
  { accessorKey: 'status', header: $t('backup.status') },
  { accessorKey: 'createdAt', header: $t('backup.date') },
  { accessorKey: 'filename', header: $t('backup.file') },
  { accessorKey: 'fileSize', header: $t('backup.size') },
  { id: 'actions', header: '' },
])

function formatBytes(bytes: number | null): string {
  if (!bytes) return '-'
  const k = 1024
  const sizes = ['B', 'KB', 'MB', 'GB']
  const i = Math.floor(Math.log(bytes) / Math.log(k))
  return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i]
}

const downloading = ref<string | null>(null)

async function handleDownload(jobId: string, filename?: string) {
  downloading.value = jobId
  try {
    await backupStore.downloadBackup(jobId, filename ?? undefined)
  }
  finally {
    downloading.value = null
  }
}
</script>

<template>
  <section class="space-y-3 border-t border-default pt-7">
    <h2 class="text-[15px] font-semibold text-highlighted">{{ $t('backup.historyTitle') }}</h2>
    <SettingsTableCard>
      <div v-if="backupStore.loading" class="flex justify-center py-12">
        <UIcon name="i-lucide-loader" class="size-5 animate-spin text-muted" />
      </div>

      <UEmpty
        v-else-if="backupStore.history.length === 0"
        icon="i-lucide-archive"
        :title="$t('backup.noHistory')"
        :ui="{ root: 'ring-0 rounded-none' }"
        class="py-12"
      />

      <UTable
        v-else
        :data="backupStore.history"
        :columns="columns"
        :ui="settingsTableUi"
      >
        <template #type-cell="{ row }">
          <span class="flex items-center gap-2 text-sm font-medium text-highlighted">
            <UIcon
              :name="row.original.type === 'backup' ? 'i-lucide-archive' : 'i-lucide-archive-restore'"
              class="size-4 text-muted"
            />
            {{ row.original.type === 'backup' ? $t('backup.typeBackup') : $t('backup.typeRestore') }}
          </span>
        </template>

        <template #status-cell="{ row }">
          <div class="space-y-0.5">
            <UBadge
              :label="$t(`backup.status${row.original.status.charAt(0).toUpperCase() + row.original.status.slice(1)}`)"
              :color="(statusConfig[row.original.status]?.color as any) || 'neutral'"
              :icon="statusConfig[row.original.status]?.icon"
              variant="subtle"
              size="sm"
            />
            <p v-if="row.original.errorMessage && row.original.status === 'failed'" class="max-w-64 truncate text-xs text-error" :title="row.original.errorMessage">
              {{ row.original.errorMessage }}
            </p>
          </div>
        </template>

        <template #createdAt-cell="{ row }">
          <span class="text-sm text-muted" :title="formatDateTime(row.original.createdAt)">
            {{ formatRelative(row.original.createdAt) }}
          </span>
        </template>

        <template #filename-cell="{ row }">
          <span class="block max-w-56 truncate font-mono text-xs text-muted" :title="row.original.filename ?? ''">
            {{ row.original.status === 'completed' && row.original.filename ? row.original.filename : '-' }}
          </span>
        </template>

        <template #fileSize-cell="{ row }">
          <span class="text-sm tabular-nums text-muted">
            {{ row.original.status === 'completed' ? formatBytes(row.original.fileSize) : '-' }}
          </span>
        </template>

        <template #actions-cell="{ row }">
          <div class="flex justify-end">
            <UButton
              v-if="row.original.status === 'completed' && row.original.type === 'backup'"
              icon="i-lucide-download"
              color="neutral"
              variant="ghost"
              size="xs"
              :aria-label="$t('backup.downloadButton')"
              :loading="downloading === row.original.id"
              type="button"
              @click="handleDownload(row.original.id, row.original.filename ?? undefined)"
            />
          </div>
        </template>
      </UTable>
    </SettingsTableCard>
  </section>
</template>
