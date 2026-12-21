<script setup lang="ts">
// The white bordered box used across Settings. `rows` stacks SettingsRow children with
// dividers and no padding, `tone="danger"` marks a destructive block.
withDefaults(defineProps<{ rows?: boolean, tone?: 'default' | 'danger' }>(), { tone: 'default' })
</script>

<template>
  <div
    class="rounded-lg border bg-default"
    :class="[
      tone === 'danger' ? 'border-error/30' : 'border-default',
      rows ? 'divide-y divide-default overflow-hidden' : 'space-y-4 p-4',
    ]"
  >
    <slot />
  </div>
</template>
