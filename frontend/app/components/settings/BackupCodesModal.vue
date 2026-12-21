<script setup lang="ts">
defineProps<{
  open: boolean
  codes: string[]
}>()

const emit = defineEmits<{
  'update:open': [value: boolean]
}>()

const { t: $t } = useI18n()
</script>

<template>
  <UModal :open="open" :ui="{ footer: 'bg-muted/60' }" @update:open="emit('update:open', $event)">
    <template #header>
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
          <UIcon name="i-lucide-key-round" class="size-5" />
        </span>
        <div class="min-w-0">
          <h3 class="truncate font-semibold text-highlighted">{{ $t('settings.mfa.backupCodes') }}</h3>
          <p class="text-sm text-muted">{{ $t('settings.mfa.backupCodesWarning') }}</p>
        </div>
      </div>
    </template>

    <template #body>
      <SettingsBackupCodesDisplay :codes="codes" />
    </template>

    <template #footer>
      <div class="flex w-full justify-end">
        <UButton @click="emit('update:open', false)">
          {{ $t('common.close') }}
        </UButton>
      </div>
    </template>
  </UModal>
</template>
