<script setup lang="ts">
// Side panel for creating or editing one record from a Settings list.
const open = defineModel<boolean>('open', { default: false })

withDefaults(defineProps<{
  title: string
  description?: string
  submitLabel?: string
  loading?: boolean
  disabled?: boolean
  /** Hide the footer buttons, for a panel that ends in a result instead of a form. */
  hideFooter?: boolean
  wide?: boolean
}>(), {})

defineEmits<{ submit: [] }>()

const { t: $t } = useI18n()
</script>

<template>
  <USlideover
    v-model:open="open"
    :title="title"
    :description="description"
    :ui="{ content: wide ? 'sm:max-w-2xl' : 'sm:max-w-lg', footer: 'bg-muted/60', body: 'space-y-4' }"
  >
    <template #body>
      <slot />
    </template>
    <template v-if="!hideFooter" #footer>
      <div class="flex w-full items-center justify-between gap-2">
        <div class="min-w-0"><slot name="footer-start" /></div>
        <div class="flex gap-2">
          <UButton variant="ghost" color="neutral" @click="open = false">{{ $t('common.cancel') }}</UButton>
          <UButton :loading="loading" :disabled="disabled" @click="$emit('submit')">
            {{ submitLabel || $t('common.save') }}
          </UButton>
        </div>
      </div>
    </template>
  </USlideover>
</template>
