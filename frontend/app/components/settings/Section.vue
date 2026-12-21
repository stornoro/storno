<script setup lang="ts">
// One block of a form page: what it is about on the left, the controls on the right.
defineProps<{ title: string, description?: string }>()
</script>

<template>
  <section class="grid gap-x-10 gap-y-3 border-t border-default py-7 first:border-t-0 first:pt-0 lg:grid-cols-[minmax(0,17rem)_minmax(0,1fr)]">
    <header>
      <h2 class="text-[15px] font-semibold text-highlighted">{{ title }}</h2>
      <p v-if="description" class="mt-1 text-sm text-muted">{{ description }}</p>
      <slot name="aside" />
    </header>
    <div class="min-w-0 space-y-4">
      <slot />
    </div>
  </section>
</template>
