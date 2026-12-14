<script setup lang="ts">
import type { PresetKey } from '~/composables/usePeriodSelector'

const props = defineProps<{
  selectedPreset: PresetKey
  displayLabel: string
  isCustom: boolean
  customDateFrom: string
  customDateTo: string
  presets: { label: string; value: PresetKey }[]
  /** Show under the label what the figures are compared against (the dashboard stats do this). */
  showComparison?: boolean
}>()

const emit = defineEmits<{
  'update:selectedPreset': [value: PresetKey]
  'update:customDateFrom': [value: string]
  'update:customDateTo': [value: string]
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const open = ref(false)

const COMPARE_KEY: Partial<Record<PresetKey, string>> = {
  today: 'today',
  yesterday: 'yesterday',
  currentWeek: 'week',
  lastWeek: 'week',
  currentMonth: 'month',
  lastMonth: 'month',
  currentYear: 'year',
  lastYear: 'year',
  last7Days: 'last7Days',
  last30Days: 'last30Days',
}

const hasCustomRange = computed(() => props.isCustom && !!props.customDateFrom && !!props.customDateTo)

// The stats compare with the period of the same length right before the selected one
const comparisonLabel = computed(() => {
  if (!props.showComparison) return ''
  if (props.isCustom) return hasCustomRange.value ? $t('dashboard.header.compare.custom') : ''
  const key = COMPARE_KEY[props.selectedPreset]
  return key ? $t(`dashboard.header.compare.${key}`) : ''
})

function formatDay(value: string, withYear: boolean): string {
  return new Date(`${value}T00:00:00`).toLocaleDateString(intlLocale, withYear
    ? { day: 'numeric', month: 'short', year: 'numeric' }
    : { day: 'numeric', month: 'short' })
}

const label = computed(() => {
  if (!hasCustomRange.value) return props.displayLabel
  const sameYear = props.customDateFrom.slice(0, 4) === props.customDateTo.slice(0, 4)
  return $t('dashboard.header.customRange', {
    from: formatDay(props.customDateFrom, !sameYear),
    to: formatDay(props.customDateTo, true),
  })
})

function select(value: PresetKey) {
  emit('update:selectedPreset', value)
  if (value !== 'custom') open.value = false
}
</script>

<template>
  <UPopover v-model:open="open" :content="{ align: 'start', sideOffset: 6 }">
    <button
      type="button"
      class="flex min-h-11 w-full min-w-0 items-center gap-2.5 rounded-md border border-default bg-default px-3 py-1 text-start transition-colors hover:bg-elevated focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary min-[760px]:w-auto"
      :aria-label="comparisonLabel ? `${$t('dashboard.header.period')}: ${label}, ${comparisonLabel}` : `${$t('dashboard.header.period')}: ${label}`"
    >
      <UIcon name="i-lucide-calendar" class="size-4 shrink-0 text-muted" />
      <span class="min-w-0 flex-1">
        <span class="block truncate text-[13px] font-medium leading-tight text-highlighted">{{ label }}</span>
        <span v-if="comparisonLabel" class="mt-0.5 block truncate text-[11px] leading-tight text-muted">{{ comparisonLabel }}</span>
      </span>
      <UIcon name="i-lucide-chevron-down" class="size-4 shrink-0 text-muted" />
    </button>

    <template #content>
      <div class="w-64 p-1.5">
        <ul class="flex flex-col" role="listbox" :aria-label="$t('dashboard.header.period')">
          <li v-for="preset in presets" :key="preset.value" role="none">
            <button
              type="button"
              role="option"
              :aria-selected="selectedPreset === preset.value"
              class="flex w-full items-center gap-2 rounded-md px-2.5 py-1.5 text-start text-sm transition-colors hover:bg-elevated focus-visible:outline-2 focus-visible:outline-primary max-[759px]:min-h-11"
              :class="selectedPreset === preset.value ? 'font-medium text-highlighted' : 'text-default'"
              @click="select(preset.value)"
            >
              <span class="flex-1">{{ preset.label }}</span>
              <UIcon v-if="selectedPreset === preset.value" name="i-lucide-check" class="size-4 shrink-0 text-primary" />
            </button>
          </li>
        </ul>

        <div v-if="isCustom" class="mt-1.5 grid grid-cols-2 gap-2 border-t border-default px-1 pt-2.5 pb-1">
          <label class="flex flex-col gap-1 text-xs text-muted">
            {{ $t('period.dateFrom') }}
            <UInput
              type="date"
              size="sm"
              :model-value="customDateFrom"
              @update:model-value="emit('update:customDateFrom', $event as string)"
            />
          </label>
          <label class="flex flex-col gap-1 text-xs text-muted">
            {{ $t('period.dateTo') }}
            <UInput
              type="date"
              size="sm"
              :model-value="customDateTo"
              @update:model-value="emit('update:customDateTo', $event as string)"
            />
          </label>
        </div>
      </div>
    </template>
  </UPopover>
</template>
