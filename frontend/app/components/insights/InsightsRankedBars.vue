<template>
  <ul class="space-y-3">
    <li v-for="item in items" :key="item.key">
      <div class="flex items-baseline justify-between gap-3">
        <NuxtLink v-if="item.to" :to="item.to" class="text-sm text-highlighted truncate hover:underline">{{ item.name }}</NuxtLink>
        <span v-else class="text-sm text-highlighted truncate">{{ item.name }}</span>
        <span class="text-sm font-medium tabular-nums shrink-0">{{ item.amount }}</span>
      </div>
      <div class="mt-1 flex items-center gap-3">
        <div class="h-1.5 flex-1 rounded-full bg-elevated overflow-hidden">
          <div class="h-full rounded-full bg-primary" :style="{ width: `${width(item.share)}%` }" />
        </div>
        <span class="text-xs text-muted tabular-nums shrink-0 w-24 text-right">
          <template v-if="item.share !== null">{{ $t('insights.shareOfTotal', { percent: percent(item.share) }) }}</template>
        </span>
        <span v-if="item.aside" class="text-xs tabular-nums shrink-0 w-16 text-right" :class="item.asideClass ?? 'text-muted'">{{ item.aside }}</span>
      </div>
      <p v-if="item.note" class="text-xs text-muted mt-1">{{ item.note }}</p>
      <p v-if="item.detail" class="text-xs text-dimmed mt-0.5">{{ item.detail }}</p>
      <details v-if="item.samples?.length" class="mt-1 group">
        <summary class="text-xs text-primary cursor-pointer select-none list-none flex items-center gap-1">
          <UIcon name="i-lucide-chevron-right" class="size-3 transition-transform group-open:rotate-90" />
          {{ $t('insights.originalNames') }}
        </summary>
        <p class="text-xs text-muted mt-1">{{ $t('insights.originalNamesHint') }}</p>
        <pre class="mt-1 rounded-md bg-elevated p-2 text-xs font-mono whitespace-pre-wrap break-words">{{ item.samples.join('\n') }}</pre>
      </details>
    </li>
  </ul>
</template>

<script setup lang="ts">
import type { RankedItem } from '~/composables/useInsights'

defineProps<{ items: RankedItem[] }>()

const { percent } = useInsightsFormat()
const width = (share: number | null) => share === null ? 0 : Math.max(0, Math.min(100, share))
</script>
