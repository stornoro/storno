<script setup lang="ts">
import type { CatalogWidget } from '~/stores/dashboardConfig'
import { isWidgetOnWeb } from '~/stores/dashboardConfig'

const props = defineProps<{
  modelValue: boolean
}>()

const emit = defineEmits<{
  'update:modelValue': [value: boolean]
  'add': [id: string]
}>()

const { t: $t } = useI18n()
const configStore = useDashboardConfigStore()
const { isModuleEnabled } = useModules()

const isOpen = computed({
  get: () => props.modelValue,
  set: (v) => emit('update:modelValue', v),
})

const search = ref('')
watch(isOpen, (open) => { if (open) search.value = '' })

const visibleIds = computed(() => new Set(configStore.activeWidgets.map(w => w.id)))

// The catalog the server returned for this company, minus widgets of disabled modules and
// sync-status, which the header pill replaces on the web
const catalog = computed<CatalogWidget[]>(() =>
  configStore.catalog.filter(c => isWidgetOnWeb(c.id, isModuleEnabled)),
)

const shownCount = computed(() => catalog.value.filter(c => visibleIds.value.has(c.id)).length)

const filtered = computed<CatalogWidget[]>(() => {
  const q = search.value.trim().toLocaleLowerCase()
  if (!q) return catalog.value
  return catalog.value.filter(c =>
    $t(c.name_key).toLocaleLowerCase().includes(q) || $t(c.description_key).toLocaleLowerCase().includes(q),
  )
})

const allAdded = computed(() => catalog.value.length > 0 && shownCount.value === catalog.value.length)
</script>

<template>
  <UModal
    v-model:open="isOpen"
    :title="$t('dashboard.edit.addWidget')"
    :description="$t('dashboard.edit.catalogSummary', { total: catalog.length, shown: shownCount })"
    :ui="{ body: 'p-4 sm:p-4' }"
  >
    <template #body>
      <UInput
        v-model="search"
        icon="i-lucide-search"
        :placeholder="$t('dashboard.edit.searchWidget')"
        :aria-label="$t('dashboard.edit.searchWidget')"
        class="mb-3 w-full"
      />

      <p v-if="allAdded" class="mb-3 text-xs text-muted">
        {{ $t('dashboard.edit.allWidgetsAdded') }}. {{ $t('dashboard.edit.allWidgetsAddedDesc') }}
      </p>

      <ul v-if="filtered.length" class="flex flex-col gap-2">
        <li
          v-for="widget in filtered"
          :key="widget.id"
          class="flex items-center gap-3 rounded-md border border-default bg-default p-2.5"
        >
          <div class="min-w-0 flex-1">
            <p class="text-[13px] font-medium text-highlighted">{{ $t(widget.name_key) }}</p>
            <p class="truncate text-xs text-muted">{{ $t(widget.description_key) }}</p>
            <p class="mt-0.5 text-[11px] text-dimmed">
              {{ visibleIds.has(widget.id) ? $t('dashboard.edit.inPanel') : $t('dashboard.edit.notInPanel') }}
            </p>
          </div>
          <UButton
            v-if="!visibleIds.has(widget.id)"
            icon="i-lucide-plus"
            color="neutral"
            variant="outline"
            size="sm"
            square
            class="max-[759px]:min-h-11 max-[759px]:min-w-11"
            :aria-label="$t('dashboard.edit.addNamed', { name: $t(widget.name_key) })"
            @click="emit('add', widget.id)"
          />
          <span
            v-else
            class="flex size-8 items-center justify-center text-success"
            :title="$t('dashboard.edit.inPanel')"
          >
            <UIcon name="i-lucide-check" class="size-4" />
            <span class="sr-only">{{ $t('dashboard.edit.inPanel') }}</span>
          </span>
        </li>
      </ul>

      <p v-else class="py-6 text-center text-[13px] text-muted">{{ $t('dashboard.edit.noMatch') }}</p>
    </template>
  </UModal>
</template>
