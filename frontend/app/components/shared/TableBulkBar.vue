<script setup lang="ts">
const { t: $t } = useI18n()

defineProps<{
  count: number
  loading?: boolean
}>()

const emit = defineEmits<{
  clear: []
}>()
</script>

<template>
  <div
    v-if="count > 0"
    class="flex items-center justify-between gap-3 p-3 rounded-lg bg-primary/5 border border-primary/20"
  >
    <span class="shrink-0 whitespace-nowrap text-sm font-medium">
      {{ $t('bulk.selectedCount', { count }) }}
    </span>

    <!-- Wraps: a list with many actions must not push the last ones out of view -->
    <div class="flex flex-wrap items-center justify-end gap-2">
      <slot name="actions" />

      <UButton
        :label="$t('bulk.deselectAll')"
        icon="i-lucide-x"
        variant="ghost"
        size="sm"
        @click="emit('clear')"
      />
    </div>
  </div>
</template>
