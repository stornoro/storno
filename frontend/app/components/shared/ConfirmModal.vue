<script setup lang="ts">
const open = defineModel<boolean>('open', { default: false })

type Color = 'error' | 'warning' | 'primary' | 'success' | 'neutral'

withDefaults(defineProps<{
  title: string
  description?: string
  icon?: string
  color?: Color
  confirmLabel?: string
  cancelLabel?: string
  loading?: boolean
  /** When set, the confirm button stays off until this exact text is typed. */
  requireText?: string
  requireTextLabel?: string
  confirmDisabled?: boolean
}>(), {
  color: 'primary',
  icon: 'i-lucide-alert-triangle',
})

const emit = defineEmits<{ confirm: [] }>()

const { t: $t } = useI18n()

const typed = ref('')
watch(open, (value) => { if (value) typed.value = '' })

// The tinted tile behind the icon says how serious the action is before the text is read.
const tileClass: Record<Color, string> = {
  error: 'bg-error/10 text-error',
  warning: 'bg-warning/10 text-warning',
  primary: 'bg-primary/10 text-primary',
  success: 'bg-success/10 text-success',
  neutral: 'bg-elevated text-muted',
}
</script>

<template>
  <UModal v-model:open="open" :ui="{ footer: 'bg-muted/60' }">
    <template #header>
      <div class="flex items-center gap-3 min-w-0">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg" :class="tileClass[color]">
          <UIcon :name="icon" class="size-5" />
        </span>
        <h3 class="font-semibold text-highlighted truncate">{{ title }}</h3>
      </div>
    </template>
    <template #body>
      <div class="space-y-3">
        <p v-if="description" class="text-sm text-muted whitespace-pre-line">{{ description }}</p>
        <slot />
        <UFormField v-if="requireText" :label="requireTextLabel || $t('settings.nav.typeToConfirm', { text: requireText })">
          <UInput v-model="typed" :placeholder="requireText" class="w-full" autocomplete="off" />
        </UFormField>
      </div>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton variant="ghost" color="neutral" @click="open = false">
          {{ cancelLabel || $t('common.cancel') }}
        </UButton>
        <slot name="footer-start" />
        <UButton :color="color" :loading="loading" :disabled="confirmDisabled || (!!requireText && typed.trim() !== requireText)" @click="emit('confirm')">
          {{ confirmLabel || $t('common.confirm') }}
        </UButton>
      </div>
    </template>
  </UModal>
</template>
