<script setup lang="ts">
import type { DeltaResult } from '~/stores/dashboard'

const props = defineProps<{
  delta: DeltaResult
  label?: string
  /** For figures where a rise is bad news: expenses, overdue amounts, VAT to pay. */
  invertSemantic?: boolean
  /** The change as an amount, already formatted, shown before the percent. */
  amount?: string
  /** Hide the "against the previous period" text when the card already says it. */
  bare?: boolean
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()

const resolvedLabel = computed(() => props.label ?? $t('dashboard.delta.vsPreviousPeriod'))

const tone = computed(() => {
  if (props.delta.value === null || props.delta.direction === 'flat') return 'text-(--ui-text-muted)'
  const good = props.invertSemantic ? props.delta.direction === 'down' : props.delta.direction === 'up'
  return good ? 'text-(--ui-success)' : 'text-(--ui-error)'
})

const icon = computed(() => {
  if (props.delta.direction === 'up') return 'i-lucide-arrow-up'
  if (props.delta.direction === 'down') return 'i-lucide-arrow-down'
  return 'i-lucide-minus'
})

const percent = computed(() => props.delta.value === null
  ? null
  : `${new Intl.NumberFormat(intlLocale, { maximumFractionDigits: 1 }).format(Math.abs(props.delta.value))}%`)
</script>

<template>
  <span class="inline-flex flex-wrap items-baseline gap-x-1.5 text-xs leading-tight">
    <template v-if="percent !== null">
      <span class="inline-flex items-center gap-0.5 font-medium tabular-nums" :class="tone">
        <UIcon :name="icon" class="size-3 shrink-0 self-center" />
        <template v-if="amount">{{ amount }} ({{ percent }})</template>
        <template v-else>{{ percent }}</template>
      </span>
      <span v-if="!bare" class="text-(--ui-text-muted)">{{ resolvedLabel }}</span>
    </template>
    <span v-else-if="!bare" class="text-(--ui-text-dimmed)">{{ $t('dashboard.delta.noBaseline') }}</span>
  </span>
</template>
