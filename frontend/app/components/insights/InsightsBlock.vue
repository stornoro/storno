<template>
  <section class="space-y-3">
    <InsightsTakeaway :eyebrow="title" :title="takeaway ?? ''" :detail="detail" />
    <slot />
    <p v-if="caption" class="text-xs text-muted">{{ caption }}</p>
  </section>
</template>

<script setup lang="ts">
// One titled block: label, takeaway sentence, content, and a muted caption under it.
defineProps<{
  title: string
  takeaway?: string
  detail?: string
  caption?: string
}>()
</script>
