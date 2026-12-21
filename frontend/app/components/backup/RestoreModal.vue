<script setup lang="ts">
const { t: $t } = useI18n()
const backupStore = useBackupStore()
const toast = useToast()

const open = defineModel<boolean>('open', { default: false })

const selectedFile = ref<File | null>(null)
const purgeExisting = ref(false)
const fileInput = ref<HTMLInputElement | null>(null)

const isRestoring = computed(() => {
  const job = backupStore.currentJob
  return job && job.type === 'restore' && (job.status === 'pending' || job.status === 'processing')
})

function handleFileSelect(event: Event) {
  const target = event.target as HTMLInputElement
  if (target.files?.[0]) {
    selectedFile.value = target.files[0]
  }
}

function handleDrop(event: DragEvent) {
  event.preventDefault()
  if (event.dataTransfer?.files[0]) {
    selectedFile.value = event.dataTransfer.files[0]
  }
}

function handleDragOver(event: DragEvent) {
  event.preventDefault()
}

async function startRestore() {
  if (!selectedFile.value) return

  const job = await backupStore.uploadRestore(selectedFile.value, purgeExisting.value)
  if (job) {
    toast.add({
      title: $t('backup.restoreStarted'),
      description: $t('backup.restoreStartedDesc'),
      color: 'info',
      icon: 'i-lucide-archive-restore',
    })
    open.value = false
    selectedFile.value = null
    purgeExisting.value = false
  }
  else if (backupStore.error) {
    toast.add({
      title: $t('backup.restoreTitle'),
      description: backupStore.error,
      color: 'error',
    })
  }
}

function formatBytes(bytes: number): string {
  if (bytes === 0) return '0 B'
  const k = 1024
  const sizes = ['B', 'KB', 'MB', 'GB']
  const i = Math.floor(Math.log(bytes) / Math.log(k))
  return parseFloat((bytes / Math.pow(k, i)).toFixed(1)) + ' ' + sizes[i]
}
</script>

<template>
  <UModal v-model:open="open" :ui="{ footer: 'bg-muted/60' }">
    <template #header>
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-warning/10 text-warning">
          <UIcon name="i-lucide-archive-restore" class="size-5" />
        </span>
        <div class="min-w-0">
          <h3 class="truncate font-semibold text-highlighted">{{ $t('backup.restoreTitle') }}</h3>
          <p class="text-sm text-muted">{{ $t('backup.restoreDescription') }}</p>
        </div>
      </div>
    </template>

    <template #body>
      <div class="space-y-4">
        <div
          class="cursor-pointer rounded-lg border-2 border-dashed border-default p-8 text-center transition-colors hover:border-accented"
          @click="fileInput?.click()"
          @drop="handleDrop"
          @dragover="handleDragOver"
        >
          <input
            ref="fileInput"
            type="file"
            accept=".zip"
            class="hidden"
            @change="handleFileSelect"
          >
          <UIcon name="i-lucide-upload" class="mx-auto mb-2 size-8 text-muted" />
          <p v-if="!selectedFile" class="text-sm text-muted">
            {{ $t('backup.restoreUploadHint') }}
          </p>
          <div v-else class="flex items-center justify-center gap-2">
            <UIcon name="i-lucide-file-archive" class="size-5 text-primary" />
            <span class="text-sm font-medium text-highlighted">{{ selectedFile.name }}</span>
            <span class="text-xs text-muted">({{ formatBytes(selectedFile.size) }})</span>
          </div>
        </div>

        <div class="flex items-start justify-between gap-4 rounded-lg border border-default p-4">
          <div class="min-w-0">
            <p class="text-sm font-semibold text-highlighted">{{ $t('backup.purgeExisting') }}</p>
            <p class="text-[13px] text-muted">{{ $t('backup.purgeExistingDesc') }}</p>
          </div>
          <USwitch v-model="purgeExisting" class="shrink-0" />
        </div>

        <div class="flex items-start gap-2 rounded-lg bg-error/10 p-3 text-error">
          <UIcon name="i-lucide-alert-triangle" class="mt-0.5 size-5 shrink-0" />
          <p class="text-xs">{{ $t('backup.restoreWarning') }}</p>
        </div>
      </div>
    </template>

    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton
          :label="$t('common.cancel')"
          variant="ghost"
          color="neutral"
          type="button"
          @click="open = false"
        />
        <UButton
          :label="$t('backup.restoreButton')"
          icon="i-lucide-archive-restore"
          color="warning"
          :loading="backupStore.uploading"
          :disabled="!selectedFile"
          type="button"
          @click="startRestore"
        />
      </div>
    </template>
  </UModal>
</template>
