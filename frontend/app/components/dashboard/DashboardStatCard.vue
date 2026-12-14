<script setup lang="ts">
import type { DeltaResult } from '~/stores/dashboard'

/**
 * Shell for the dashboard indicator cards: label, one amount, a comparison
 * line, a context line and an optional sparkline. The amount shrinks with the
 * card width so it never wraps, from 28px down to 16px.
 */
const props = withDefaults(defineProps<{
  label: string
  /** Amount as a number or an API decimal string. Null hides the amount row. */
  value?: number | string | null
  currency?: string
  loading?: boolean
  /** A failed request. Shown instead of the amount, never as a zero. */
  error?: string | null
  /** Change against the previous period. A null value reads "no baseline". */
  delta?: DeltaResult | null
  /** For figures where a rise is bad news, such as expenses. */
  invertSemantic?: boolean
  /** The figure has no previous-period value to compare with. */
  noComparison?: boolean
  note?: string
  /** Monthly values for the sparkline. Fewer than two points hide it. */
  spark?: number[]
  sparkTone?: 'primary' | 'neutral'
  /** Tooltip on the amount, for the figures behind it. */
  valueTitle?: string
  onRetry?: () => void
}>(), {
  value: null,
  currency: 'RON',
  loading: false,
  error: null,
  delta: undefined,
  invertSemantic: false,
  noComparison: false,
  note: undefined,
  spark: undefined,
  sparkTone: 'primary',
  valueTitle: undefined,
  onRetry: undefined,
})

const { t: $t } = useI18n()
const { formatNumber } = useMoney()

const formatted = computed(() => props.value === null ? '' : formatNumber(props.value))

// Digits and separators are about 0.6em wide in tabular Public Sans. The
// currency code takes roughly 2.5rem after the amount.
const valueStyle = computed(() => {
  const chars = Math.max(formatted.value.length, 4)
  return { fontSize: `clamp(16px, calc((100cqi - 2.5rem) / ${(chars * 0.6).toFixed(2)}), 28px)` }
})

const sparkPoints = computed(() => {
  const values = props.spark ?? []
  if (values.length < 2) return ''
  const max = Math.max(...values)
  const min = Math.min(...values, 0)
  const range = max - min || 1
  const step = 100 / (values.length - 1)
  return values
    .map((v, i) => `${(i * step).toFixed(2)},${(27 - ((v - min) / range) * 23).toFixed(2)}`)
    .join(' ')
})
</script>

<template>
  <UCard
    class="h-full"
    :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }"
    :aria-busy="loading || undefined"
  >
    <p class="mb-2.5 text-xs text-muted">{{ label }}</p>

    <template v-if="loading">
      <USkeleton class="h-8 w-2/3 rounded" />
      <USkeleton class="mt-3 h-3 w-1/2 rounded" />
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </template>

    <div v-else-if="error" class="flex flex-col items-start gap-3">
      <p class="text-sm text-error">{{ error }}</p>
      <UButton
        v-if="onRetry"
        color="neutral"
        variant="outline"
        size="sm"
        trailing-icon="i-lucide-refresh-cw"
        class="max-md:min-h-11"
        @click="onRetry()"
      >
        {{ $t('dashboard.cards.retry') }}
      </UButton>
    </div>

    <template v-else>
      <div class="@container">
        <slot name="value">
          <p
            v-if="value !== null"
            class="whitespace-nowrap font-semibold leading-[1.15] tracking-[-0.04em] tabular-nums text-highlighted"
            :style="valueStyle"
            :title="valueTitle"
          >
            {{ formatted }}<span class="ml-1 text-[11px] font-normal tracking-normal text-muted">{{ currency }}</span>
          </p>
        </slot>
      </div>

      <div class="mt-3 flex min-h-7 items-end justify-between gap-2">
        <div class="min-w-0 text-xs leading-snug">
          <p v-if="delta" class="mb-1">
            <DashboardStatDelta v-if="delta.value !== null" :delta="delta" :invert-semantic="invertSemantic" bare />
            <span v-else class="text-muted">{{ $t('dashboard.delta.noBaseline') }}</span>
          </p>
          <p v-else-if="noComparison" class="mb-1 text-muted">{{ $t('dashboard.cards.noComparison') }}</p>
          <p v-if="note" class="text-[11px] text-muted">{{ note }}</p>
        </div>
        <svg
          v-if="sparkPoints"
          class="h-7 w-[79px] max-w-[38%] shrink-0 overflow-visible"
          viewBox="0 0 100 30"
          preserveAspectRatio="none"
          aria-hidden="true"
        >
          <polyline
            :points="sparkPoints"
            fill="none"
            :stroke="sparkTone === 'neutral' ? 'var(--ui-text-dimmed)' : 'var(--ui-primary)'"
            stroke-width="1.8"
            stroke-linejoin="round"
            stroke-linecap="round"
            vector-effect="non-scaling-stroke"
          />
        </svg>
      </div>

      <slot />
    </template>
  </UCard>
</template>
