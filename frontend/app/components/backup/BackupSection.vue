<script setup lang="ts">
const { t: $t } = useI18n()
const { formatRelative } = useDate()
const backupStore = useBackupStore()
const companyStore = useCompanyStore()
const toast = useToast()

const { subscribe, unsubscribe } = useCentrifugo()

const isActiveJob = computed(() => {
  const job = backupStore.currentJob
  return job && job.type === 'backup' && (job.status === 'pending' || job.status === 'processing')
})

// Latest finished backup, shown while nothing is running and no fresh one is waiting to be downloaded.
const lastBackup = computed(() => backupStore.history.find(j => j.type === 'backup' && j.status === 'completed') ?? null)
const downloading = ref(false)

async function handleDownload(jobId: string, filename?: string) {
  downloading.value = true
  try {
    await backupStore.downloadBackup(jobId, filename ?? undefined)
  }
  finally {
    downloading.value = false
  }
}

// Subscribe to Centrifugo for real-time progress
const channel = computed(() => {
  return companyStore.currentCompanyId
    ? `backup:company_${companyStore.currentCompanyId}`
    : null
})

watch(channel, (newChannel, oldChannel) => {
  if (oldChannel) unsubscribe(oldChannel)
  if (newChannel) {
    subscribe(newChannel, (data: any) => {
      backupStore.handleProgress(data)
    })
  }
}, { immediate: true })

// Toasts follow the job's status, so they show whether Centrifugo or the status poll saw the end.
watch(
  () => backupStore.currentJob ? `${backupStore.currentJob.id}|${backupStore.currentJob.status}` : '',
  (now, before) => {
    const [id, status] = now.split('|')
    const [beforeId, beforeStatus] = (before ?? '').split('|')
    const job = backupStore.currentJob
    if (!job || id !== beforeId || (beforeStatus !== 'pending' && beforeStatus !== 'processing')) return

    if (status === 'completed' && job.type === 'backup') {
      toast.add({
        title: $t('backup.backupReady'),
        description: $t('backup.backupReadyDesc'),
        color: 'success',
        icon: 'i-lucide-check-circle',
      })
    }
    if (status === 'failed') {
      toast.add({
        title: $t('backup.backupFailed'),
        description: job.errorMessage ?? backupStore.error ?? undefined,
        color: 'error',
        icon: 'i-lucide-alert-circle',
      })
    }
  },
)

onUnmounted(() => {
  if (channel.value) unsubscribe(channel.value)
})
</script>

<template>
  <!-- Running backup -->
  <div v-if="isActiveJob && backupStore.currentJob" class="rounded-lg border border-default bg-default p-4">
    <BackupProgressBar
      :progress="backupStore.currentJob.progress"
      :step="backupStore.currentJob.currentStep"
      :status="backupStore.currentJob.status"
    />
  </div>

  <!-- Backup just finished -->
  <div
    v-else-if="backupStore.currentJob?.status === 'completed' && backupStore.currentJob?.type === 'backup'"
    class="flex flex-wrap items-center gap-3 rounded-lg border border-success/30 bg-success/10 p-4"
  >
    <UIcon name="i-lucide-check-circle" class="size-5 shrink-0 text-success" />
    <div class="min-w-0 flex-1">
      <p class="text-sm font-semibold text-highlighted">{{ $t('backup.backupReady') }}</p>
      <p class="truncate text-[13px] text-muted">
        {{ backupStore.currentJob.filename }}
        <span v-if="backupStore.currentJob.fileSize">
          ({{ formatBytes(backupStore.currentJob.fileSize) }})
        </span>
      </p>
    </div>
    <UButton
      :label="$t('backup.downloadButton')"
      icon="i-lucide-download"
      :loading="downloading"
      type="button"
      @click="handleDownload(backupStore.currentJob!.id, backupStore.currentJob!.filename ?? undefined)"
    />
  </div>

  <!-- Last backup on record -->
  <div v-else class="flex flex-wrap items-center gap-3 rounded-lg border border-default bg-default p-4">
    <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-elevated text-muted">
      <UIcon name="i-lucide-archive" class="size-5" />
    </span>
    <div v-if="lastBackup" class="min-w-0 flex-1">
      <p class="text-sm font-semibold text-highlighted">{{ $t('backup.lastBackup') }}</p>
      <p class="truncate text-[13px] text-muted">
        {{ formatRelative(lastBackup.createdAt) }}
        <template v-if="lastBackup.filename"> · {{ lastBackup.filename }}</template>
        <template v-if="lastBackup.fileSize"> · {{ formatBytes(lastBackup.fileSize) }}</template>
      </p>
    </div>
    <div v-else class="min-w-0 flex-1">
      <p class="text-sm font-semibold text-highlighted">{{ $t('backup.noBackupYet') }}</p>
      <p class="text-[13px] text-muted">{{ $t('backup.noBackupYetDesc') }}</p>
    </div>
    <UButton
      v-if="lastBackup"
      :label="$t('backup.downloadButton')"
      icon="i-lucide-download"
      color="neutral"
      variant="outline"
      :loading="downloading"
      type="button"
      @click="handleDownload(lastBackup.id, lastBackup.filename ?? undefined)"
    />
  </div>
</template>

<script lang="ts">
function formatBytes(bytes: number): string {
  if (bytes === 0) return '0 B'
  const k = 1024
  const sizes = ['B', 'KB', 'MB', 'GB']
  const i = Math.floor(Math.log(bytes) / Math.log(k))
  return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i]
}
</script>
