<script setup lang="ts">
import type { AnafHealthRow, HealthProblem, Paged } from '~/composables/useAdminHealth'

const props = defineProps<{ refreshKey: number }>()

const search = defineModel<string>('search', { required: true })
const problem = defineModel<HealthProblem | 'all'>('problem', { required: true })
const days = defineModel<number>('days', { required: true })
const page = defineModel<number>('page', { required: true })
const companyId = defineModel<string | null>('companyId', { required: true })

const { t: $t } = useI18n()
const L = useAdminHealthLabels()

const rows = ref<AnafHealthRow[]>([])
const total = ref(0)
const loading = ref(true)
const failed = ref(false)
const limit = PAGINATION.DEFAULT_LIMIT
let requestId = 0

const columns = [
  { id: 'company', header: $t('admin.health.anaf.company') },
  { id: 'organization', header: $t('admin.health.anaf.organization') },
  { id: 'problems', header: $t('admin.health.anaf.problems') },
  { id: 'token', header: $t('admin.health.anaf.token') },
  { id: 'sync', header: $t('admin.health.anaf.lastSync') },
  { id: 'counts', header: $t('admin.health.anaf.failedDocuments') },
]

const problemOptions = computed(() => [
  { label: $t('common.all'), value: 'all' },
  ...HEALTH_PROBLEMS.map(p => ({ label: L.problemLabel(p), value: p })),
])

const dayOptions = computed(() => L.dayOptions(days.value))

async function fetchRows() {
  const id = ++requestId
  loading.value = true
  failed.value = false
  try {
    const { get } = useApi()
    const params: Record<string, string | number> = { page: page.value, limit, days: days.value }
    if (problem.value !== 'all') params.problem = problem.value
    if (search.value.trim()) params.search = search.value.trim()
    const data = await get<Paged<AnafHealthRow>>('/v1/admin/health/anaf', params)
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

function resetAndFetch() {
  if (page.value !== 1) page.value = 1
  else fetchRows()
}

const onSearch = useDebounceFn(resetAndFetch, 300)

watch(search, () => onSearch())
watch([problem, days], resetAndFetch)
watch(page, fetchRows)
watch(() => props.refreshKey, fetchRows)

onMounted(fetchRows)

function documentCounts(row: AnafHealthRow) {
  return [
    { key: 'invoices', value: row.invoices.rejected, label: $t('admin.health.anaf.countInvoices') },
    { key: 'submissions', value: row.einvoiceSubmissions.failed, label: $t('admin.health.anaf.countSubmissions') },
    { key: 'etransport', value: row.etransport.failed, label: $t('admin.health.anaf.countEtransport') },
    { key: 'declarations', value: row.declarations.failed, label: $t('admin.health.anaf.countDeclarations') },
  ].filter(c => c.value > 0)
}

function problemColor(p: HealthProblem): 'error' | 'warning' {
  return p === 'sync' ? 'warning' : 'error'
}

const emptyText = computed(() => {
  if (failed.value) return $t('admin.health.loadFailed')
  if (search.value.trim()) return $t('admin.health.anaf.emptySearch')
  if (problem.value !== 'all') {
    return $t('admin.health.anaf.emptyProblem', { problem: L.problemLabel(problem.value), window: L.lastDays(days.value) })
  }
  return $t('admin.health.anaf.empty', { window: L.lastDays(days.value) })
})

function onSelectRow(_e: Event, row: { original: AnafHealthRow }) {
  companyId.value = row.original.company.id
}
</script>

<template>
  <div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center gap-3">
      <UInput
        v-model="search"
        :placeholder="$t('admin.health.anaf.searchPlaceholder')"
        icon="i-lucide-search"
        class="w-72"
      />
      <USelectMenu
        v-model="problem"
        :items="problemOptions"
        value-key="value"
        :search-input="false"
        class="w-52"
      />
      <USelect v-model="days" :items="dayOptions" class="w-44" />
    </div>

    <!-- The token counters count expired or expiring tokens; the filter also has firms with sync on and no token. -->
    <p v-if="problem === 'token'" class="text-xs text-muted flex items-start gap-1.5">
      <UIcon name="i-lucide-info" class="size-4 shrink-0" />
      {{ $t('admin.health.anaf.tokenFilterNote') }}
    </p>

    <UTable
      :data="rows"
      :columns="columns"
      :loading="loading"
      :ui="{ tbody: '[&>tr]:cursor-pointer', td: 'align-top' }"
      @select="onSelectRow"
    >
      <template #company-cell="{ row }">
        <div class="min-w-40">
          <div class="font-medium text-highlighted whitespace-normal">{{ row.original.company.name }}</div>
          <div class="text-xs text-muted font-mono">{{ row.original.company.cif }}</div>
        </div>
      </template>

      <template #organization-cell="{ row }">
        <div class="min-w-40">
          <NuxtLink
            :to="`/admin/organizations/${row.original.organization.id}`"
            class="text-primary hover:underline whitespace-normal"
            @click.stop
          >{{ row.original.organization.name }}</NuxtLink>
          <NuxtLink
            v-if="row.original.organization.ownerId && row.original.organization.ownerEmail"
            :to="`/admin/users/${row.original.organization.ownerId}`"
            class="block text-xs text-muted hover:underline"
            @click.stop
          >{{ row.original.organization.ownerEmail }}</NuxtLink>
          <div v-else class="text-xs text-muted select-text">{{ row.original.organization.ownerEmail || '-' }}</div>
        </div>
      </template>

      <template #problems-cell="{ row }">
        <div class="flex flex-wrap gap-1 max-w-56">
          <UBadge
            v-for="p in row.original.problems"
            :key="p"
            :color="problemColor(p)"
            variant="subtle"
            size="sm"
          >{{ L.problemLabel(p) }}</UBadge>
        </div>
      </template>

      <template #token-cell="{ row }">
        <UBadge :color="tokenStateColor(row.original.token.state)" variant="subtle" size="sm">
          {{ L.tokenStateLabel(row.original.token.state) }}
        </UBadge>
        <div v-if="row.original.token.expireAt" class="text-xs text-muted mt-0.5">
          {{ $t('admin.health.anaf.expiresAt', { date: L.date(row.original.token.expireAt) }) }}
        </div>
        <div v-if="row.original.token.exclusive" class="text-xs text-dimmed">{{ $t('admin.health.anaf.exclusive') }}</div>
      </template>

      <template #sync-cell="{ row }">
        <span v-if="!row.original.sync.enabled" class="text-xs text-muted">{{ $t('admin.health.anaf.syncOff') }}</span>
        <span
          v-else
          class="text-sm"
          :class="row.original.sync.stale ? 'text-warning' : 'text-muted'"
          :title="L.dateTime(row.original.sync.lastSyncedAt)"
        >{{ row.original.sync.lastSyncedAt ? L.relative(row.original.sync.lastSyncedAt) : $t('admin.health.anaf.neverSynced') }}</span>
      </template>

      <template #counts-cell="{ row }">
        <div class="flex flex-col gap-0.5 text-xs">
          <span v-for="c in documentCounts(row.original)" :key="c.key" class="text-error whitespace-nowrap">
            {{ c.value }} {{ c.label }}
          </span>
          <span v-if="row.original.spv.accessError" class="text-error whitespace-nowrap">{{ $t('admin.health.problems.spv') }}</span>
          <span v-if="!documentCounts(row.original).length && !row.original.spv.accessError" class="text-muted">-</span>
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
