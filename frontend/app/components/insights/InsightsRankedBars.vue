<template>
  <ChartsAllocation v-if="segments.length > 1" :segments="segments" class="mb-3" />
  <ul class="space-y-3">
    <li v-for="(item, index) in items" :key="item.key">
      <div class="flex items-baseline justify-between gap-3">
        <NuxtLink v-if="item.to" :to="item.to" class="text-sm text-highlighted truncate hover:underline">{{ item.name }}</NuxtLink>
        <span v-else class="text-sm text-highlighted truncate">{{ item.name }}</span>
        <span class="text-sm font-medium tabular-nums shrink-0">{{ item.amount }}</span>
      </div>
      <div class="mt-1 flex items-center justify-between gap-3">
        <ChartsWeight :percent="item.share" :color="allocationColor(index)" />
        <span v-if="item.aside" class="text-xs tabular-nums shrink-0" :class="item.asideClass ?? 'text-muted'">{{ item.aside }}</span>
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
import { allocationColor, ALLOCATION_REST, type AllocationSegment } from '~/components/charts/Allocation.vue'

const props = defineProps<{ items: RankedItem[] }>()

const { t: $t } = useI18n()

// The strip on top shows how the listed rows split the whole, with what is
// left over in grey. It needs every row to carry a share.
const segments = computed<AllocationSegment[]>(() => {
  if (props.items.some(item => item.share === null)) return []
  const rows = props.items.map((item, i) => ({
    key: item.key,
    label: item.name,
    value: Math.max(0, item.share ?? 0),
    color: allocationColor(i),
  }))
  const rest = 100 - rows.reduce((sum, r) => sum + r.value, 0)
  return rest > 0.5
    ? [...rows, { key: 'rest', label: $t('insights.rest'), value: rest, color: ALLOCATION_REST }]
    : rows
})
</script>
