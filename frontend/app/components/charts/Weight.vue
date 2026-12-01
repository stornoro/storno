<script setup lang="ts">
const props = defineProps<{
  /** Share of the whole, 0 to 100. Null hides the figure. */
  percent: number | null
  color?: string
}>()

const intlLocale = useIntlLocale()

// Five ticks of 20% each. Any share above zero lights at least one.
const filled = computed(() => {
  const value = props.percent ?? 0
  if (value <= 0) return 0
  return Math.max(1, Math.min(5, Math.round(value / 20)))
})

const text = computed(() => props.percent === null
  ? ''
  : `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: props.percent < 10 ? 1 : 0 }).format(props.percent)}%`)
</script>

<template>
  <span class="inline-flex items-center gap-2">
    <span class="inline-flex items-end gap-[3px]" aria-hidden="true">
      <span
        v-for="tick in 5"
        :key="tick"
        class="h-2.5 w-0.5 rounded-full"
        :class="tick <= filled ? '' : 'opacity-20'"
        :style="{ backgroundColor: tick <= filled ? (color ?? 'var(--ui-primary)') : 'var(--ui-text-dimmed)' }"
      />
    </span>
    <span class="w-10 text-right text-xs tabular-nums text-(--ui-text-muted)">{{ text }}</span>
  </span>
</template>
