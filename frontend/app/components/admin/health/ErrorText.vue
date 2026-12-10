<script setup lang="ts">
withDefaults(defineProps<{
  text: string | null | undefined
  // Clamp to a few lines in table cells; the slideover shows everything.
  clamp?: boolean
}>(), { clamp: false })
</script>

<template>
  <pre
    v-if="text"
    class="text-xs font-mono whitespace-pre-wrap wrap-anywhere select-text text-error bg-error/5 rounded px-2 py-1.5"
    :class="clamp ? 'line-clamp-3 max-w-xl' : ''"
    :title="clamp ? text : undefined"
  >{{ text }}</pre>
  <span v-else class="text-xs text-muted">-</span>
</template>
