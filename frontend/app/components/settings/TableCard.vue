<template>
  <div class="overflow-hidden rounded-lg border border-default bg-default">
    <slot />
    <div v-if="$slots.footer" class="flex flex-wrap items-center justify-between gap-2 border-t border-default px-4 py-2.5 text-[13px] text-muted">
      <slot name="footer" />
    </div>
  </div>
</template>
