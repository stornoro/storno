<script setup lang="ts">
// The one way a form page in Settings is saved. It stays out of the way until something changed.
defineProps<{ dirty: boolean, loading?: boolean, disabled?: boolean, saveLabel?: string }>()
defineEmits<{ save: [], discard: [] }>()

const { t: $t } = useI18n()
</script>

<template>
  <Transition
    enter-active-class="transition duration-150"
    enter-from-class="translate-y-2 opacity-0"
    leave-active-class="transition duration-100"
    leave-to-class="translate-y-2 opacity-0"
  >
    <div
      v-if="dirty"
      class="sticky bottom-4 z-10 mt-6 flex flex-wrap items-center justify-between gap-3 rounded-lg border border-default bg-default px-4 py-3 shadow-lg"
      role="region"
      :aria-label="$t('settings.nav.unsaved')"
    >
      <span class="text-sm text-muted">{{ $t('settings.nav.unsaved') }}</span>
      <div class="flex gap-2">
        <UButton variant="ghost" color="neutral" :disabled="loading" @click="$emit('discard')">
          {{ $t('settings.nav.discard') }}
        </UButton>
        <UButton :loading="loading" :disabled="disabled" @click="$emit('save')">
          {{ saveLabel || $t('settings.nav.saveChanges') }}
        </UButton>
      </div>
    </div>
  </Transition>
</template>
