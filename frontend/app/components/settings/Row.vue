<script setup lang="ts">
// A setting with its control on the right: a switch, a button, a badge.
defineProps<{ title: string, description?: string, icon?: string }>()
</script>

<template>
  <div class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 px-4 py-3.5 sm:flex-nowrap">
    <div class="flex min-w-0 flex-1 items-start gap-3">
      <slot name="leading">
        <UIcon v-if="icon" :name="icon" class="mt-0.5 size-4 shrink-0 text-muted" />
      </slot>
      <div class="min-w-0">
        <div class="flex flex-wrap items-center gap-2 text-sm font-semibold text-highlighted">
          {{ title }}
          <slot name="badge" />
        </div>
        <p v-if="description" class="text-[13px] text-muted">{{ description }}</p>
        <slot name="description" />
      </div>
    </div>
    <div v-if="$slots.default" class="flex shrink-0 items-center gap-2">
      <slot />
    </div>
  </div>
</template>
