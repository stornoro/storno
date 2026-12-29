<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'permissions'] })

const { t: $t } = useI18n()
useHead({ title: $t('backup.title') })

const backupStore = useBackupStore()
const companyStore = useCompanyStore()
const toast = useToast()

const restoreModalOpen = ref(false)

const isActiveBackup = computed(() => {
  const job = backupStore.currentJob
  return !!job && job.type === 'backup' && (job.status === 'pending' || job.status === 'processing')
})

const isActiveRestore = computed(() => {
  const job = backupStore.currentJob
  return !!job && job.type === 'restore' && (job.status === 'pending' || job.status === 'processing')
})

async function startBackup() {
  const job = await backupStore.createBackup(true)
  if (job) {
    toast.add({
      title: $t('backup.backupStarted'),
      description: $t('backup.backupStartedDesc'),
      color: 'info',
      icon: 'i-lucide-archive',
    })
  }
  else if (backupStore.error) {
    toast.add({
      title: $t('backup.title'),
      description: backupStore.error,
      color: 'error',
    })
  }
}

watch(() => companyStore.currentCompanyId, () => {
  // The job on screen belonged to the previous company.
  backupStore.$reset()
  backupStore.fetchHistory()
})

onMounted(() => {
  backupStore.enablePolling()
  backupStore.fetchHistory()
})

onUnmounted(() => {
  backupStore.stopPolling()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('backup.description')">
      <UButton
        :label="$t('backup.createButton')"
        icon="i-lucide-archive"
        :loading="backupStore.creating"
        :disabled="isActiveBackup"
        type="button"
        @click="startBackup"
      />
    </SettingsPageHeader>

    <div class="space-y-6">
      <BackupSection />

      <SettingsSection
        :title="$t('backup.restoreTitle')"
        :description="$t('backup.restoreWarning')"
      >
        <SettingsCard rows>
          <SettingsRow
            :title="$t('backup.restoreDescription')"
            icon="i-lucide-archive-restore"
          >
            <UButton
              :label="$t('backup.restoreButton')"
              icon="i-lucide-archive-restore"
              color="neutral"
              variant="outline"
              :disabled="isActiveRestore"
              type="button"
              @click="restoreModalOpen = true"
            />
          </SettingsRow>
          <div v-if="isActiveRestore && backupStore.currentJob" class="px-4 py-3.5">
            <BackupProgressBar
              :progress="backupStore.currentJob.progress"
              :step="backupStore.currentJob.currentStep"
              :status="backupStore.currentJob.status"
            />
          </div>
        </SettingsCard>
      </SettingsSection>

      <BackupHistoryTable />
    </div>

    <BackupRestoreModal v-model:open="restoreModalOpen" />
  </div>
</template>
