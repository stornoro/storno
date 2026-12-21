<script setup lang="ts">
// Permission picker used by API keys, OAuth apps and team members: one bordered box per
// category with a select-all link and a two-column grid of checkboxes.
export interface ScopePickerCategory {
  key: string
  label: string
  items: { value: string, label?: string }[]
}

const props = defineProps<{
  categories: ScopePickerCategory[]
  disabled?: boolean
  /** Values to flag with a small shield, for example the defaults of a role. */
  marked?: string[]
  markedLabel?: string
  hideCount?: boolean
}>()

const model = defineModel<string[]>({ default: () => [] })

const total = computed(() => props.categories.reduce((sum, c) => sum + c.items.length, 0))
const selectedCount = computed(() => {
  const all = new Set(props.categories.flatMap(c => c.items.map(i => i.value)))
  return model.value.filter(v => all.has(v)).length
})

function isChecked(value: string) {
  return model.value.includes(value)
}

function setValue(value: string, checked: boolean) {
  if (checked) {
    if (!isChecked(value)) model.value = [...model.value, value]
  }
  else {
    model.value = model.value.filter(v => v !== value)
  }
}

function isFull(category: ScopePickerCategory) {
  return category.items.length > 0 && category.items.every(i => isChecked(i.value))
}

function toggleCategory(category: ScopePickerCategory) {
  const values = category.items.map(i => i.value)
  if (isFull(category)) {
    model.value = model.value.filter(v => !values.includes(v))
  }
  else {
    model.value = [...model.value, ...values.filter(v => !isChecked(v))]
  }
}
</script>

<template>
  <div class="space-y-3">
    <p v-if="!hideCount" class="text-right text-[13px] text-muted">
      {{ $t('apiKeys.selectedCount', { n: selectedCount, total }) }}
    </p>
    <div
      v-for="category in categories"
      :key="category.key"
      class="overflow-hidden rounded-lg border border-default bg-default"
      :class="{ 'opacity-60': disabled }"
    >
      <div class="flex items-center justify-between gap-2 border-b border-default bg-elevated/50 px-3.5 py-2">
        <span class="text-[13px] font-semibold text-highlighted">{{ category.label }}</span>
        <button
          type="button"
          class="text-[13px] font-medium text-primary hover:underline disabled:pointer-events-none"
          :disabled="disabled"
          @click="toggleCategory(category)"
        >
          {{ isFull(category) ? $t('apiKeys.clearCategory') : $t('apiKeys.selectCategory') }}
        </button>
      </div>
      <div class="grid grid-cols-1 gap-x-4 gap-y-2.5 p-3.5 sm:grid-cols-2">
        <div v-for="item in category.items" :key="item.value" class="flex min-w-0 items-center gap-1.5">
          <UCheckbox
            :model-value="isChecked(item.value)"
            :disabled="disabled"
            :label="item.label || item.value"
            :ui="{ label: 'truncate' }"
            @update:model-value="(v: boolean | 'indeterminate') => setValue(item.value, v === true)"
          />
          <UIcon
            v-if="marked?.includes(item.value)"
            name="i-lucide-shield"
            class="size-3 shrink-0 text-dimmed"
            :title="markedLabel"
          />
        </div>
      </div>
    </div>
  </div>
</template>
