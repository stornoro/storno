<script setup lang="ts">
// Shows a secret that the server returns once: an API key, a client secret, a licence key.
const open = defineModel<boolean>('open', { default: false })

defineProps<{
  title: string
  description?: string
  /** One row per value to copy. */
  secrets: { label?: string, value: string }[]
  warning?: string
}>()

const { t: $t } = useI18n()
const toast = useToast()
const copied = ref(false)

async function copy(value: string) {
  await navigator.clipboard.writeText(value)
  copied.value = true
  toast.add({ title: $t('common.copied'), color: 'success' })
}

watch(open, (value) => { if (value) copied.value = false })
</script>

<template>
  <UModal v-model:open="open" :dismissible="false" :ui="{ footer: 'bg-muted/60' }">
    <template #header>
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-success/10 text-success">
          <UIcon name="i-lucide-key-round" class="size-5" />
        </span>
        <div class="min-w-0">
          <h3 class="truncate font-semibold text-highlighted">{{ title }}</h3>
          <p class="text-[13px] text-muted">{{ description || $t('settings.nav.secretOnce') }}</p>
        </div>
      </div>
    </template>
    <template #body>
      <div class="space-y-3">
        <div v-for="secret in secrets" :key="secret.value" class="space-y-1.5">
          <div v-if="secret.label" class="text-[13px] font-semibold text-highlighted">{{ secret.label }}</div>
          <div class="flex gap-2">
            <UInput :model-value="secret.value" readonly class="min-w-0 flex-1 font-mono" :aria-label="secret.label || title" />
            <UButton icon="i-lucide-copy" :label="$t('common.copy')" @click="copy(secret.value)" />
          </div>
        </div>
        <UAlert color="warning" variant="subtle" icon="i-lucide-triangle-alert" :description="warning || $t('settings.nav.secretWarning')" />
        <slot />
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end">
        <UButton :color="copied ? 'primary' : 'neutral'" :variant="copied ? 'solid' : 'outline'" @click="open = false">
          {{ $t('settings.nav.secretDone') }}
        </UButton>
      </div>
    </template>
  </UModal>
</template>
