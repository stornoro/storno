<script setup lang="ts">
import type { HealthFailureKind, HealthProblem, HealthSummary, HealthTab } from '~/composables/useAdminHealth'

definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const L = useAdminHealthLabels()
const route = useRoute()
const router = useRouter()

useHead({ title: () => $t('admin.health.title') })

// ── URL state ─────────────────────────────────────────────────────────
// Every filter lives in the query so a link opens the same view. Defaults stay out of the URL.

function qString(key: string): string | undefined {
  const v = route.query[key]
  return typeof v === 'string' && v !== '' ? v : undefined
}

function qInt(key: string, fallback: number): number {
  const n = Number.parseInt(qString(key) ?? '', 10)
  return Number.isFinite(n) && n > 0 ? n : fallback
}

function qOneOf<T extends string>(key: string, allowed: readonly T[], fallback: T): T {
  const v = qString(key)
  return v && (allowed as readonly string[]).includes(v) ? v as T : fallback
}

const tab = ref<HealthTab>(qOneOf('tab', HEALTH_TABS, 'anaf'))

const anaf = reactive({
  search: qString('search') ?? '',
  problem: qOneOf<HealthProblem | 'all'>('problem', [...HEALTH_PROBLEMS, 'all'], 'all'),
  days: qInt('days', HEALTH_ANAF_DEFAULT_DAYS),
  page: qInt('page', 1),
  company: (qString('company') ?? null) as string | null,
})

const failures = reactive({
  kind: qOneOf<HealthFailureKind>('kind', HEALTH_FAILURE_KINDS, 'webhook'),
  days: qInt('fdays', HEALTH_FAILURES_DEFAULT_DAYS),
  page: qInt('fpage', 1),
})

function buildQuery(): Record<string, string> {
  const q: Record<string, string> = {}
  if (tab.value !== 'anaf') q.tab = tab.value
  if (anaf.search.trim()) q.search = anaf.search.trim()
  if (anaf.problem !== 'all') q.problem = anaf.problem
  if (anaf.days !== HEALTH_ANAF_DEFAULT_DAYS) q.days = String(anaf.days)
  if (anaf.page > 1) q.page = String(anaf.page)
  if (anaf.company) q.company = anaf.company
  if (failures.kind !== 'webhook') q.kind = failures.kind
  if (failures.days !== HEALTH_FAILURES_DEFAULT_DAYS) q.fdays = String(failures.days)
  if (failures.page > 1) q.fpage = String(failures.page)
  return q
}

watch([tab, anaf, failures], () => {
  router.replace({ query: buildQuery() })
}, { deep: true })

const tabItems = computed(() => [
  { label: $t('admin.health.tabs.anaf'), value: 'anaf', icon: 'i-lucide-landmark' },
  { label: $t('admin.health.tabs.queue'), value: 'queue', icon: 'i-lucide-list-x' },
  { label: $t('admin.health.tabs.failures'), value: 'failures', icon: 'i-lucide-send-horizontal' },
])

// ── Summary ───────────────────────────────────────────────────────────

const summary = ref<HealthSummary | null>(null)
const summaryLoading = ref(true)
const summaryFailed = ref(false)
const refreshKey = ref(0)

async function fetchSummary() {
  summaryLoading.value = true
  summaryFailed.value = false
  try {
    const { get } = useApi()
    summary.value = await get<HealthSummary>('/v1/admin/health/summary')
  } catch {
    summaryFailed.value = true
  } finally {
    summaryLoading.value = false
  }
}

function refresh() {
  fetchSummary()
  refreshKey.value++
}

onMounted(fetchSummary)

const windows = computed(() => summary.value?.windows ?? {
  anafDays: HEALTH_ANAF_DEFAULT_DAYS,
  failuresDays: HEALTH_FAILURES_DEFAULT_DAYS,
  tokenExpiringDays: 7,
  syncStaleHours: 48,
})

// Counters reflect the summary windows, so a click also sets the list to that window.
function showAnafProblem(problem: HealthProblem) {
  tab.value = 'anaf'
  anaf.problem = problem
  anaf.days = windows.value.anafDays
  anaf.search = ''
  anaf.company = null
}

function showFailures(kind: HealthFailureKind) {
  tab.value = 'failures'
  failures.kind = kind
  failures.days = windows.value.failuresDays
}

const anafCounters = computed(() => {
  const a = summary.value?.anaf
  const w = windows.value
  return [
    {
      key: 'tokenExpired',
      value: a?.companiesTokenExpired,
      label: $t('admin.health.counters.tokenExpired'),
      hint: a ? $t('admin.health.counters.tokensHint', { n: a.tokensExpired }) : undefined,
      tone: 'error' as const,
      problem: 'token' as const,
    },
    {
      key: 'tokenExpiring',
      value: a?.companiesTokenExpiringSoon,
      label: $t('admin.health.counters.tokenExpiring', { window: L.days(w.tokenExpiringDays) }),
      hint: a ? $t('admin.health.counters.tokensHint', { n: a.tokensExpiringSoon }) : undefined,
      tone: 'warning' as const,
      problem: 'token' as const,
    },
    {
      key: 'syncStale',
      value: a?.companiesSyncStale,
      label: $t('admin.health.counters.syncStale', { window: L.hours(w.syncStaleHours) }),
      tone: 'warning' as const,
      problem: 'sync' as const,
    },
    {
      key: 'spvError',
      value: a?.companiesSpvError,
      label: $t('admin.health.counters.spvError'),
      tone: 'error' as const,
      problem: 'spv' as const,
    },
    {
      key: 'invoicesRejected',
      value: a?.invoicesRejected,
      label: $t('admin.health.counters.invoicesRejected'),
      hint: L.lastDays(w.anafDays),
      tone: 'error' as const,
      problem: 'invoices' as const,
    },
    {
      key: 'submissionsFailed',
      value: a?.einvoiceSubmissionsFailed,
      label: $t('admin.health.counters.submissionsFailed'),
      hint: L.lastDays(w.anafDays),
      tone: 'error' as const,
      problem: 'invoices' as const,
    },
    {
      key: 'etransportFailed',
      value: a?.etransportFailed,
      label: $t('admin.health.counters.etransportFailed'),
      hint: L.lastDays(w.anafDays),
      tone: 'error' as const,
      problem: 'etransport' as const,
    },
    {
      key: 'declarationsFailed',
      value: a?.declarationsFailed,
      label: $t('admin.health.counters.declarationsFailed'),
      hint: L.lastDays(w.anafDays),
      tone: 'error' as const,
      problem: 'declarations' as const,
    },
  ]
})
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('admin.health.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <span v-if="summary" class="text-xs text-muted hidden sm:inline" :title="L.dateTime(summary.generatedAt)">
            {{ $t('admin.health.generatedAt', { time: L.dateTime(summary.generatedAt) }) }}
          </span>
          <UButton
            icon="i-lucide-refresh-cw"
            variant="ghost"
            size="sm"
            :loading="summaryLoading"
            @click="refresh"
          >
            {{ $t('common.refresh') }}
          </UButton>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <UPageHeader :title="$t('admin.health.title')" :description="$t('admin.health.description')" />

      <p v-if="summaryFailed" class="text-sm text-error shrink-0">{{ $t('admin.health.loadFailed') }}</p>

      <!-- shrink-0 on the cards: see the note in admin/index.vue. -->
      <div class="grid grid-cols-1 xl:grid-cols-[2fr_1fr] gap-4 shrink-0">
        <UCard class="shrink-0">
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.health.groups.anaf') }}</h3>
          </template>
          <div class="grid grid-cols-2 md:grid-cols-4 gap-2">
            <AdminHealthCounter
              v-for="c in anafCounters"
              :key="c.key"
              :value="c.value"
              :label="c.label"
              :hint="c.hint"
              :tone="c.tone"
              @select="showAnafProblem(c.problem)"
            />
          </div>
        </UCard>

        <div class="flex flex-col gap-4">
          <UCard class="shrink-0">
            <template #header>
              <h3 class="font-semibold">{{ $t('admin.health.groups.queue') }}</h3>
            </template>
            <div class="grid grid-cols-2 gap-2">
              <AdminHealthCounter
                :value="summary?.queue.failed"
                :label="$t('admin.health.counters.queueFailed')"
                tone="error"
                @select="tab = 'queue'"
              />
              <AdminHealthCounter
                :value="summary ? summary.queue.pending : undefined"
                :label="$t('admin.health.counters.queuePending')"
                tone="neutral"
                :null-text="$t('admin.health.queue.unavailable')"
                @select="tab = 'queue'"
              />
            </div>
          </UCard>

          <UCard class="shrink-0">
            <template #header>
              <h3 class="font-semibold">
                {{ $t('admin.health.groups.failures') }}
                <span class="text-xs font-normal text-muted">· {{ L.lastDays(windows.failuresDays) }}</span>
              </h3>
            </template>
            <div class="grid grid-cols-2 gap-2">
              <AdminHealthCounter
                v-for="k in HEALTH_FAILURE_KINDS"
                :key="k"
                :value="summary?.failures[k]"
                :label="L.kindLabel(k)"
                tone="error"
                @select="showFailures(k)"
              />
            </div>
          </UCard>
        </div>
      </div>

      <UTabs v-model="tab" :items="tabItems" :content="false" class="mt-6 shrink-0" />

      <div class="mt-4">
        <AdminHealthAnafTab
          v-if="tab === 'anaf'"
          v-model:search="anaf.search"
          v-model:problem="anaf.problem"
          v-model:days="anaf.days"
          v-model:page="anaf.page"
          v-model:company-id="anaf.company"
          :refresh-key="refreshKey"
        />
        <AdminHealthQueueTab v-else-if="tab === 'queue'" :refresh-key="refreshKey" />
        <AdminHealthFailuresTab
          v-else
          v-model:kind="failures.kind"
          v-model:days="failures.days"
          v-model:page="failures.page"
          :refresh-key="refreshKey"
          :counts="summary?.failures ?? null"
          :summary-days="windows.failuresDays"
        />
      </div>

      <AdminHealthAnafDetail v-model:company-id="anaf.company" :days="anaf.days" />
    </template>
  </UDashboardPanel>
</template>
