<template>
  <div class="rounded-lg border border-default p-3 min-w-0">
    <p class="text-xs text-muted">{{ label }}</p>
    <p class="text-lg font-semibold tabular-nums mt-0.5 break-words" :class="valueClass">
      <slot>{{ value }}</slot>
    </p>
    <p v-if="detail" class="text-xs text-muted mt-0.5">{{ detail }}</p>
    <slot name="extra" />
  </div>
</template>

<script setup lang="ts">
defineProps<{
  label: string
  value?: string
  detail?: string
  valueClass?: string
}>()
</script>
