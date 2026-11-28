<template>
  <div>
    <p v-if="eyebrow" class="text-xs text-muted uppercase tracking-wide mb-1">{{ eyebrow }}</p>
    <p :class="large ? 'text-lg font-semibold' : 'text-sm font-medium'" class="text-highlighted">{{ title }}</p>
    <p v-if="detail" class="text-sm text-muted mt-0.5">{{ detail }}</p>
  </div>
</template>

<script setup lang="ts">
// The plain-language line above a chart or block: what the numbers say, in a sentence.
defineProps<{
  title: string
  detail?: string
  eyebrow?: string
  large?: boolean
}>()
</script>
