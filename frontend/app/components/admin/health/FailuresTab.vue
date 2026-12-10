<script setup lang="ts">
import type { FailureRow, HealthFailureKind, Paged } from '~/composables/useAdminHealth'

const props = defineProps<{
  refreshKey: number
  // Summary counters, valid only for summaryDays.
  counts: Record<HealthFailureKind, number> | null
  summaryDays: number
}>()

const kind = defineModel<HealthFailureKind>('kind', { required: true })
const days = defineModel<number>('days', { required: true })
const page = defineModel<number>('page', { required: true })

const { t: $t } = useI18n()
const L = useAdminHealthLabels()

const rows = ref<FailureRow[]>([])
const total = ref(0)
const loading = ref(true)
const failed = ref(false)
const limit = PAGINATION.DEFAULT_LIMIT
let requestId = 0

const columns = [
  { id: 'occurredAt', header: $t('admin.health.failures.occurredAt') },
  { id: 'customer', header: $t('admin.health.failures.customer') },
  { id: 'details', header: $t('admin.health.failures.details') },
  { id: 'error', header: $t('admin.health.failures.error') },
]

const dayOptions = computed(() => L.dayOptions(days.value))

// Counters only match the list when it uses the summary window.
const showCounts = computed(() => !!props.counts && days.value === props.summaryDays)

async function fetchRows() {
  const id = ++requestId
  loading.value = true
  failed.value = false
  try {
    const { get } = useApi()
    const data = await get<Paged<FailureRow>>('/v1/admin/health/failures', {
      kind: kind.value,
      days: days.value,
      page: page.value,
      limit,
    })
    if (id !== requestId) return
    rows.value = data.data || []
    total.value = data.total || 0
  } catch {
    if (id !== requestId) return
    rows.value = []
    total.value = 0
    failed.value = true
  } finally {
    if (id === requestId) loading.value = false
  }
}

watch([kind, days], () => {
  if (page.value !== 1) page.value = 1
  else fetchRows()
})
watch(page, fetchRows)
watch(() => props.refreshKey, fetchRows)
onMounted(fetchRows)

function detailLines(row: FailureRow): string[] {
  const d = row.details || {}
  switch (row.kind) {
    case 'webhook':
      return [
        d.eventType,
        d.url,
        $t('admin.health.failures.attempt', { n: d.attempt }),
        d.responseStatusCode != null ? $t('admin.health.failures.httpStatus', { code: d.responseStatusCode }) : $t('admin.health.failures.noResponse'),
      ].filter(Boolean)
    case 'import':
      return [
        [d.importType, d.source].filter(Boolean).join(' · '),
        d.originalFilename,
        $t('admin.health.failures.importRows', { errors: d.errorCount, total: d.totalRows }),
      ].filter(Boolean)
    case 'backup':
      return [
        d.type,
        d.currentStep ? $t('admin.health.failures.backupStep', { step: d.currentStep }) : null,
      ].filter(Boolean) as string[]
    case 'push':
      return [d.notificationType, d.title].filter(Boolean)
    default:
      return []
  }
}

const emptyText = computed(() => failed.value
  ? $t('admin.health.loadFailed')
  : $t('admin.health.failures.empty', { kind: L.kindLabel(kind.value), window: L.lastDays(days.value) }))
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center gap-2">
      <UButton
        v-for="k in HEALTH_FAILURE_KINDS"
        :key="k"
        :variant="kind === k ? 'solid' : 'soft'"
        :color="kind === k ? 'primary' : 'neutral'"
        size="sm"
        @click="kind = k"
      >
        {{ L.kindLabel(k) }}
        <UBadge
          v-if="showCounts && counts"
          :color="counts[k] > 0 ? 'error' : 'neutral'"
          :variant="kind === k ? 'solid' : 'subtle'"
          size="xs"
          class="ml-1"
        >{{ counts[k] }}</UBadge>
      </UButton>
      <USelect v-model="days" :items="dayOptions" class="w-44 ml-auto" />
    </div>

    <UTable :data="rows" :columns="columns" :loading="loading" :ui="{ td: 'align-top' }">
      <template #occurredAt-cell="{ row }">
        <span class="text-sm text-muted whitespace-nowrap" :title="L.dateTime(row.original.occurredAt)">{{ L.relative(row.original.occurredAt) }}</span>
      </template>

      <template #customer-cell="{ row }">
        <div class="min-w-40 whitespace-normal">
          <NuxtLink
            v-if="row.original.organization"
            :to="`/admin/organizations/${row.original.organization.id}`"
            class="text-primary hover:underline"
          >{{ row.original.organization.name }}</NuxtLink>
          <span v-else class="text-muted">-</span>
          <div v-if="row.original.company" class="text-xs text-muted">
            {{ row.original.company.name }} <span class="font-mono">{{ row.original.company.cif }}</span>
          </div>
          <div v-if="row.original.user" class="text-xs text-dimmed select-text">{{ row.original.user.email }}</div>
        </div>
      </template>

      <template #details-cell="{ row }">
        <div class="flex flex-col gap-0.5 text-xs text-muted max-w-xs whitespace-normal wrap-anywhere">
          <span v-for="(line, i) in detailLines(row.original)" :key="i" class="select-text">{{ line }}</span>
        </div>
      </template>

      <template #error-cell="{ row }">
        <div class="min-w-64 max-w-xl">
          <AdminHealthErrorText :text="row.original.error" />
        </div>
      </template>

      <template #empty>
        <div class="py-8 text-center text-sm" :class="failed ? 'text-error' : 'text-muted'">{{ emptyText }}</div>
      </template>
    </UTable>

    <div v-if="total > 0" class="flex items-center justify-between gap-3 border-t border-default pt-4">
      <span class="text-sm text-muted">
        {{ $t('common.showing') }} {{ rows.length }} {{ $t('common.of') }} {{ total }}
      </span>
      <UPagination v-model:page="page" :total="total" :items-per-page="limit" />
    </div>
  </div>
</template>
