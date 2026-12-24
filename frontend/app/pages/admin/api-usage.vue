<script setup lang="ts">
import type {
  ApiUsageActor,
  ApiUsageActorsResponse,
  ApiUsageActorType,
  ApiUsageOverview,
  ApiUsageTab,
  ApiUsageThresholds,
} from '~/composables/useAdminApiUsage'

import { API_USAGE_DEFAULT_HOURS } from '~/composables/useAdminApiUsage'

definePageMeta({ middleware: ['auth', 'admin'] })

const { t: $t } = useI18n()
const L = useAdminApiUsageLabels()
const route = useRoute()
const router = useRouter()

useHead({ title: () => $t('admin.apiUsage.title') })

// ── URL state ─────────────────────────────────────────────────────────
// Period, channel, tab and caller type live in the query. Defaults stay out of the URL.

function qString(key: string): string | undefined {
  const v = route.query[key]
  return typeof v === 'string' && v !== '' ? v : undefined
}

function qOneOf<T extends string | number>(key: string, allowed: readonly T[], fallback: T): T {
  const v = qString(key)
  return allowed.find(a => String(a) === v) ?? fallback
}

const hours = ref<number>(qOneOf('hours', API_USAGE_PERIODS, API_USAGE_DEFAULT_HOURS))
const channel = ref<string | null>(qOneOf<string>('channel', API_USAGE_CHANNELS, '') || null)
const tab = ref<ApiUsageTab>(qOneOf('tab', API_USAGE_TABS, 'suspect'))
const type = ref<ApiUsageActorType | 'all'>(qOneOf<ApiUsageActorType | 'all'>('type', [...API_USAGE_ACTOR_TYPES, 'all'], 'all'))

watch([hours, channel, tab, type], () => {
  const q: Record<string, string> = {}
  if (hours.value !== API_USAGE_DEFAULT_HOURS) q.hours = String(hours.value)
  if (channel.value) q.channel = channel.value
  if (tab.value !== 'suspect') q.tab = tab.value
  if (type.value !== 'all') q.type = type.value
  router.replace({ query: q })
})

const periodItems = computed(() => API_USAGE_PERIODS.map(h => ({ label: L.periodLabel(h), value: h as number })))

const tabItems = computed(() => [
  { label: $t('admin.apiUsage.tabs.suspect'), value: 'suspect', icon: 'i-lucide-shield-alert' },
  { label: $t('admin.apiUsage.tabs.callers'), value: 'callers', icon: 'i-lucide-users' },
  { label: $t('admin.apiUsage.tabs.routes'), value: 'routes', icon: 'i-lucide-route' },
])

const typeItems = computed(() => [
  { label: $t('admin.apiUsage.typeAll'), value: 'all' },
  ...API_USAGE_ACTOR_TYPES.map(v => ({ label: L.typeLabel(v), value: v })),
])

// ── Data ──────────────────────────────────────────────────────────────

const overview = ref<ApiUsageOverview | null>(null)
const overviewLoading = ref(true)
const overviewFailed = ref(false)

const suspects = ref<ApiUsageActor[]>([])
const suspectsLoading = ref(true)
const suspectsFailed = ref(false)

const callers = ref<ApiUsageActor[]>([])
const callersLoading = ref(true)
const callersFailed = ref(false)

const thresholds = ref<ApiUsageThresholds | null>(null)
const selectedActor = ref<ApiUsageActor | null>(null)

let overviewReq = 0
let suspectsReq = 0
let callersReq = 0

async function fetchOverview() {
  const id = ++overviewReq
  overviewLoading.value = true
  overviewFailed.value = false
  try {
    const { get } = useApi()
    const data = await get<ApiUsageOverview>('/v1/admin/api-usage', {
      hours: hours.value,
      channel: channel.value ?? '',
      routes: API_USAGE_ROUTES_LIMIT,
    })
    if (id === overviewReq) overview.value = data
  } catch {
    if (id === overviewReq) {
      overview.value = null
      overviewFailed.value = true
    }
  } finally {
    if (id === overviewReq) overviewLoading.value = false
  }
}

async function fetchSuspects() {
  const id = ++suspectsReq
  suspectsLoading.value = true
  suspectsFailed.value = false
  try {
    const { get } = useApi()
    const data = await get<ApiUsageActorsResponse>('/v1/admin/api-usage/actors', {
      hours: hours.value,
      flagged: 1,
      limit: API_USAGE_ACTORS_LIMIT,
    })
    if (id !== suspectsReq) return
    suspects.value = data.data || []
    thresholds.value = data.thresholds
  } catch {
    if (id !== suspectsReq) return
    suspects.value = []
    suspectsFailed.value = true
  } finally {
    if (id === suspectsReq) suspectsLoading.value = false
  }
}

async function fetchCallers() {
  const id = ++callersReq
  callersLoading.value = true
  callersFailed.value = false
  try {
    const { get } = useApi()
    const data = await get<ApiUsageActorsResponse>('/v1/admin/api-usage/actors', {
      hours: hours.value,
      type: type.value === 'all' ? '' : type.value,
      flagged: 0,
      limit: API_USAGE_ACTORS_LIMIT,
    })
    if (id !== callersReq) return
    callers.value = data.data || []
    thresholds.value = data.thresholds
  } catch {
    if (id !== callersReq) return
    callers.value = []
    callersFailed.value = true
  } finally {
    if (id === callersReq) callersLoading.value = false
  }
}

function refresh() {
  fetchOverview()
  fetchSuspects()
  fetchCallers()
}

// Changing the period reloads everything. The channel only filters the overview.
watch(hours, refresh)
watch(channel, fetchOverview)
watch(type, fetchCallers)
onMounted(refresh)

// ── Derived ───────────────────────────────────────────────────────────

const totals = computed(() => overview.value?.totals ?? null)
const errorCount = computed(() => (totals.value?.clientErrors ?? 0) + (totals.value?.serverErrors ?? 0))
const errorRate = computed(() => L.errorRate(errorCount.value, totals.value?.hits ?? 0))

const callerCounts = computed(() => {
  const t = totals.value
  if (!t) return null
  return [
    { key: 'apiKeys', n: t.apiKeys, label: $t('admin.apiUsage.callerCounts.apiKeys') },
    { key: 'oauthClients', n: t.oauthClients, label: $t('admin.apiUsage.callerCounts.oauthClients') },
    { key: 'users', n: t.users, label: $t('admin.apiUsage.callerCounts.users') },
    { key: 'anonymousIps', n: t.anonymousIps, label: $t('admin.apiUsage.callerCounts.anonymousIps') },
  ]
})

const activeCallers = computed(() => callerCounts.value?.reduce((sum, c) => sum + c.n, 0) ?? 0)

const maxChannelHits = computed(() => Math.max(1, ...(overview.value?.channels ?? []).map(c => c.hits)))
const maxStatusHits = computed(() => Math.max(1, ...(overview.value?.statuses ?? []).map(s => s.hits)))

function toggleChannel(c: string) {
  channel.value = channel.value === c ? null : c
}
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('admin.apiUsage.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
        <template #right>
          <USelect v-model="hours" :items="periodItems" class="w-40" :aria-label="$t('admin.apiUsage.period')" />
          <UButton
            icon="i-lucide-refresh-cw"
            variant="ghost"
            size="sm"
            :loading="overviewLoading"
            @click="refresh"
          >
            {{ $t('common.refresh') }}
          </UButton>
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <UPageHeader :title="$t('admin.apiUsage.title')" :description="$t('admin.apiUsage.description')" />

      <p v-if="overviewFailed" class="text-sm text-error shrink-0">{{ $t('admin.apiUsage.loadFailed') }}</p>

      <!-- shrink-0 on the cards: see the note in admin/index.vue. -->
      <div class="grid grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-3 shrink-0">
        <UCard class="shrink-0">
          <div class="text-xs text-muted">{{ $t('admin.apiUsage.stats.requests') }}</div>
          <div class="text-2xl font-semibold tabular-nums mt-1">
            <USkeleton v-if="overviewLoading && !totals" class="h-8 w-20" />
            <template v-else>{{ L.number(totals?.hits) }}</template>
          </div>
        </UCard>
        <UCard class="shrink-0">
          <div class="text-xs text-muted">{{ $t('admin.apiUsage.stats.errorRate') }}</div>
          <div
            class="text-2xl font-semibold tabular-nums mt-1"
            :class="(totals?.serverErrors ?? 0) > 0 ? 'text-error' : ''"
          >
            <USkeleton v-if="overviewLoading && !totals" class="h-8 w-20" />
            <template v-else>{{ L.percent(errorRate) }}</template>
          </div>
          <div v-if="totals" class="text-xs text-dimmed">
            {{ $t('admin.apiUsage.stats.errorSplit', { client: L.number(totals.clientErrors), server: L.number(totals.serverErrors) }) }}
          </div>
        </UCard>
        <UCard class="shrink-0">
          <div class="text-xs text-muted">{{ $t('admin.apiUsage.stats.throttled') }}</div>
          <div class="text-2xl font-semibold tabular-nums mt-1" :class="(totals?.throttled ?? 0) > 0 ? 'text-warning' : ''">
            <USkeleton v-if="overviewLoading && !totals" class="h-8 w-20" />
            <template v-else>{{ L.number(totals?.throttled) }}</template>
          </div>
          <div class="text-xs text-dimmed">{{ $t('admin.apiUsage.stats.throttledHint') }}</div>
        </UCard>
        <UCard class="shrink-0">
          <div class="text-xs text-muted">{{ $t('admin.apiUsage.stats.denied') }}</div>
          <div class="text-2xl font-semibold tabular-nums mt-1" :class="(totals?.denied ?? 0) > 0 ? 'text-error' : ''">
            <USkeleton v-if="overviewLoading && !totals" class="h-8 w-20" />
            <template v-else>{{ L.number(totals?.denied) }}</template>
          </div>
          <div class="text-xs text-dimmed">{{ $t('admin.apiUsage.stats.deniedHint') }}</div>
        </UCard>
        <UCard class="shrink-0">
          <div class="text-xs text-muted">{{ $t('admin.apiUsage.stats.avgMs') }}</div>
          <div class="text-2xl font-semibold tabular-nums mt-1">
            <USkeleton v-if="overviewLoading && !totals" class="h-8 w-20" />
            <template v-else>{{ L.ms(totals?.avgMs) }}</template>
          </div>
        </UCard>
        <UCard class="shrink-0">
          <div class="text-xs text-muted">{{ $t('admin.apiUsage.stats.callers') }}</div>
          <div class="text-2xl font-semibold tabular-nums mt-1">
            <USkeleton v-if="overviewLoading && !totals" class="h-8 w-20" />
            <template v-else>{{ L.number(activeCallers) }}</template>
          </div>
          <div v-if="callerCounts" class="text-xs text-dimmed flex flex-wrap gap-x-2">
            <span v-for="c in callerCounts" :key="c.key" class="whitespace-nowrap">{{ L.number(c.n) }} {{ c.label }}</span>
          </div>
        </UCard>
      </div>

      <UCard class="shrink-0">
        <template #header>
          <div class="flex flex-wrap items-center justify-between gap-2">
            <h3 class="font-semibold">
              {{ $t('admin.apiUsage.chart.title') }}
              <span class="text-xs font-normal text-muted">· {{ L.periodLabel(hours) }}</span>
            </h3>
            <UBadge v-if="channel" color="primary" variant="subtle" size="md" class="gap-1">
              {{ $t('admin.apiUsage.channelFilter', { channel: L.channelLabel(channel) }) }}
              <UButton
                icon="i-lucide-x"
                size="xs"
                variant="link"
                color="neutral"
                class="p-0"
                :aria-label="$t('admin.apiUsage.clearChannel')"
                @click="channel = null"
              />
            </UBadge>
          </div>
        </template>
        <USkeleton v-if="overviewLoading && !overview" class="w-full h-72" />
        <AdminApiUsageChart v-else :series="overview?.series ?? []" />
      </UCard>

      <div class="grid grid-cols-1 lg:grid-cols-2 gap-4 shrink-0">
        <UCard class="shrink-0">
          <template #header>
            <div class="flex items-center justify-between gap-2">
              <h3 class="font-semibold">{{ $t('admin.apiUsage.byChannel') }}</h3>
              <UButton v-if="channel" size="xs" variant="ghost" @click="channel = null">{{ $t('admin.apiUsage.clearChannel') }}</UButton>
            </div>
          </template>
          <div v-if="overview?.channels.length" class="flex flex-col gap-1">
            <button
              v-for="c in overview.channels"
              :key="c.channel"
              type="button"
              class="text-left rounded-md px-2 py-1.5 hover:bg-elevated/60 cursor-pointer focus-visible:outline-2 focus-visible:outline-primary"
              :class="channel === c.channel ? 'bg-primary/10 ring-1 ring-primary/40' : ''"
              :aria-pressed="channel === c.channel"
              @click="toggleChannel(c.channel)"
            >
              <div class="flex items-baseline justify-between gap-3 text-sm">
                <span class="font-medium">{{ L.channelLabel(c.channel) }}</span>
                <span class="text-xs text-muted tabular-nums">
                  {{ L.number(c.hits) }}
                  · <span :class="c.errors > 0 ? 'text-warning' : ''">{{ $t('admin.apiUsage.errorsCount', { n: L.number(c.errors) }) }}</span>
                  · {{ L.ms(c.avgMs) }}
                </span>
              </div>
              <div class="mt-1 h-1.5 rounded-full bg-elevated overflow-hidden">
                <div class="h-full rounded-full bg-primary" :style="{ width: `${(c.hits / maxChannelHits) * 100}%` }" />
              </div>
            </button>
          </div>
          <p v-else class="text-sm text-muted">{{ overviewFailed ? $t('admin.apiUsage.loadFailed') : $t('common.noData') }}</p>
        </UCard>

        <UCard class="shrink-0">
          <template #header>
            <h3 class="font-semibold">{{ $t('admin.apiUsage.byStatus') }}</h3>
          </template>
          <div v-if="overview?.statuses.length" class="flex flex-col gap-2">
            <div v-for="s in overview.statuses" :key="s.status" class="flex items-center gap-3 text-sm">
              <UBadge :color="L.statusColor(s.status)" variant="subtle" size="sm" class="font-mono w-12 justify-center">{{ s.status }}</UBadge>
              <div class="flex-1 h-1.5 rounded-full bg-elevated overflow-hidden">
                <div
                  class="h-full rounded-full"
                  :class="{
                    'bg-error': s.status >= 500,
                    'bg-warning': s.status >= 400 && s.status < 500,
                    'bg-primary': s.status < 400,
                  }"
                  :style="{ width: `${(s.hits / maxStatusHits) * 100}%` }"
                />
              </div>
              <span class="text-xs text-muted tabular-nums w-20 text-right">{{ L.number(s.hits) }}</span>
            </div>
          </div>
          <p v-else class="text-sm text-muted">{{ overviewFailed ? $t('admin.apiUsage.loadFailed') : $t('common.noData') }}</p>
        </UCard>
      </div>

      <UTabs v-model="tab" :items="tabItems" :content="false" class="mt-2 shrink-0" />

      <div class="mt-2">
        <template v-if="tab === 'suspect'">
          <p class="text-sm text-muted mb-3">{{ $t('admin.apiUsage.suspect.description') }}</p>
          <AdminApiUsageActorsTable
            :actors="suspects"
            :thresholds="thresholds"
            :hours="hours"
            :loading="suspectsLoading"
            :failed="suspectsFailed"
            :empty-text="$t('admin.apiUsage.suspect.empty')"
            @select="selectedActor = $event"
          />
        </template>

        <template v-else-if="tab === 'callers'">
          <div class="flex flex-wrap items-center gap-2 mb-3">
            <UButton
              v-for="item in typeItems"
              :key="item.value"
              :variant="type === item.value ? 'solid' : 'soft'"
              :color="type === item.value ? 'primary' : 'neutral'"
              size="sm"
              @click="type = item.value as ApiUsageActorType | 'all'"
            >
              {{ item.label }}
            </UButton>
          </div>
          <AdminApiUsageActorsTable
            :actors="callers"
            :thresholds="thresholds"
            :hours="hours"
            :loading="callersLoading"
            :failed="callersFailed"
            :empty-text="$t('admin.apiUsage.callers.empty')"
            @select="selectedActor = $event"
          />
        </template>

        <AdminApiUsageRoutesTable
          v-else
          :routes="overview?.routes ?? []"
          :loading="overviewLoading"
          :failed="overviewFailed"
          filterable
        />
      </div>

      <AdminApiUsageCredentialDetail v-model:actor="selectedActor" :hours="hours" />
    </template>
  </UDashboardPanel>
</template>
