<script setup lang="ts">
import type { ApiUsageRoute } from '~/composables/useAdminApiUsage'

const props = defineProps<{
  routes: ApiUsageRoute[]
  loading?: boolean
  failed?: boolean
  // Shows the client-side path filter.
  filterable?: boolean
}>()

const { t: $t } = useI18n()
const L = useAdminApiUsageLabels()

const search = ref('')

const columns = [
  { id: 'method', header: $t('admin.apiUsage.routes.method') },
  { id: 'path', header: $t('admin.apiUsage.routes.path') },
  { id: 'hits', header: $t('admin.apiUsage.cols.requests'), meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'share', header: $t('admin.apiUsage.routes.share'), meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'errors', header: $t('admin.apiUsage.cols.errors'), meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'throttled', header: $t('admin.apiUsage.cols.throttled'), meta: { class: { th: 'text-right', td: 'text-right' } } },
  { id: 'avgMs', header: $t('admin.apiUsage.cols.avgMs'), meta: { class: { th: 'text-right', td: 'text-right' } } },
]

const rows = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return props.routes
  return props.routes.filter(r => `${r.path ?? ''} ${r.route} ${L.routeLabel(r)}`.toLowerCase().includes(q))
})
</script>

<template>
  <div class="flex flex-col gap-3">
    <UInput
      v-if="filterable"
      v-model="search"
      icon="i-lucide-search"
      :placeholder="$t('admin.apiUsage.routes.filterPlaceholder')"
      class="max-w-sm"
    />

    <UTable :data="rows" :columns="columns" :loading="loading">
      <template #method-cell="{ row }">
        <UBadge :color="L.methodColor(row.original.method)" variant="subtle" size="sm" class="font-mono">{{ row.original.method }}</UBadge>
      </template>
      <template #path-cell="{ row }">
        <div class="min-w-48 max-w-lg whitespace-normal wrap-anywhere">
          <span v-if="row.original.route === '_unmatched'" class="italic text-muted">{{ L.routeLabel(row.original) }}</span>
          <span v-else class="font-mono text-xs select-text">{{ L.routeLabel(row.original) }}</span>
        </div>
      </template>
      <template #hits-cell="{ row }">
        <span class="tabular-nums">{{ L.number(row.original.hits) }}</span>
      </template>
      <template #share-cell="{ row }">
        <span class="tabular-nums text-muted">{{ L.percent(row.original.share) }}</span>
      </template>
      <template #errors-cell="{ row }">
        <span
          class="tabular-nums"
          :class="row.original.serverErrors > 0 ? 'text-error' : row.original.clientErrors > 0 ? 'text-warning' : 'text-muted'"
          :title="$t('admin.apiUsage.routes.errorsTitle', { client: L.number(row.original.clientErrors), server: L.number(row.original.serverErrors) })"
        >{{ L.number(row.original.clientErrors + row.original.serverErrors) }}</span>
      </template>
      <template #throttled-cell="{ row }">
        <span class="tabular-nums" :class="row.original.throttled > 0 ? 'text-warning' : 'text-muted'">{{ L.number(row.original.throttled) }}</span>
      </template>
      <template #avgMs-cell="{ row }">
        <span class="tabular-nums text-muted whitespace-nowrap">{{ L.ms(row.original.avgMs) }}</span>
      </template>

      <template #empty>
        <div class="py-8 text-center text-sm" :class="failed ? 'text-error' : 'text-muted'">
          {{ failed ? $t('admin.apiUsage.loadFailed') : $t('admin.apiUsage.routes.empty') }}
        </div>
      </template>
    </UTable>
  </div>
</template>
