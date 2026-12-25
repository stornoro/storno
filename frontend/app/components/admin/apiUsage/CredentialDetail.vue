<script setup lang="ts">
import type { ApiUsageActor, ApiUsageCredentialDetail } from '~/composables/useAdminApiUsage'

const props = defineProps<{ hours: number }>()
const selected = defineModel<ApiUsageActor | null>('actor', { required: true })

const { t: $t } = useI18n()
const L = useAdminApiUsageLabels()

const detail = ref<ApiUsageCredentialDetail | null>(null)
const loading = ref(false)
const failed = ref(false)
let requestId = 0

const open = computed({
  get: () => !!selected.value,
  set: (v: boolean) => { if (!v) selected.value = null },
})

// The list row shows the header while the detail loads.
const actor = computed(() => detail.value?.actor ?? selected.value)

async function load() {
  const current = selected.value
  if (!current) return
  const req = ++requestId
  loading.value = true
  failed.value = false
  try {
    const { get } = useApi()
    const data = await get<ApiUsageCredentialDetail>(`/v1/admin/api-usage/actors/${current.type}/${encodeURIComponent(current.id)}`, { hours: props.hours })
    if (req === requestId) detail.value = data
  } catch {
    if (req === requestId) {
      detail.value = null
      failed.value = true
    }
  } finally {
    if (req === requestId) loading.value = false
  }
}

watch(() => selected.value ? `${selected.value.type}:${selected.value.id}` : null, (id) => {
  detail.value = null
  if (id) load()
})
watch(() => props.hours, () => { if (selected.value) load() })

const stats = computed(() => {
  const a = actor.value
  if (!a) return []
  return [
    { key: 'hits', label: $t('admin.apiUsage.cols.requests'), value: L.number(a.hits), tone: 'neutral' },
    { key: 'errors', label: $t('admin.apiUsage.cols.errors'), value: L.number(a.clientErrors + a.serverErrors), tone: a.serverErrors > 0 ? 'error' : a.clientErrors > 0 ? 'warning' : 'neutral' },
    { key: 'denied', label: $t('admin.apiUsage.cols.denied'), value: L.number(a.denied), tone: a.denied > 0 ? 'error' : 'neutral' },
    { key: 'throttled', label: $t('admin.apiUsage.cols.throttled'), value: L.number(a.throttled), tone: a.throttled > 0 ? 'warning' : 'neutral' },
    { key: 'avgMs', label: $t('admin.apiUsage.cols.avgMs'), value: L.ms(a.avgMs), tone: 'neutral' },
    { key: 'peak', label: $t('admin.apiUsage.cols.peak'), value: L.number(a.peakHourHits), tone: 'neutral' },
  ]
})
</script>

<template>
  <USlideover v-model:open="open" :ui="{ content: 'sm:max-w-3xl' }">
    <template #header>
      <div class="flex items-start justify-between gap-3 w-full">
        <div v-if="actor" class="min-w-0">
          <h3 class="text-lg font-semibold truncate">
            <span v-if="L.actorIsDeleted(actor)" class="italic text-muted">{{ L.actorName(actor) }}</span>
            <template v-else>{{ L.actorName(actor) }}</template>
            <UBadge v-if="actor.revoked" color="neutral" variant="subtle" size="sm" class="ml-2 align-middle">{{ $t('admin.apiUsage.revoked') }}</UBadge>
          </h3>
          <p class="text-sm text-muted">
            {{ L.typeLabel(actor.type) }}
            <template v-if="actor.detail">· <span class="font-mono select-text">{{ actor.detail }}</span></template>
            · {{ L.periodLabel(hours) }}
          </p>
          <p class="text-sm text-muted">
            <NuxtLink v-if="actor.organization" :to="`/admin/organizations/${actor.organization.id}`" class="text-primary hover:underline">{{ actor.organization.name }}</NuxtLink>
            <template v-if="actor.organization && actor.user"> · </template>
            <NuxtLink v-if="actor.user" :to="`/admin/users/${actor.user.id}`" class="text-primary hover:underline select-text">{{ actor.user.email }}</NuxtLink>
          </p>
          <div v-if="actor.flags.length" class="flex flex-wrap gap-1 mt-2">
            <UBadge v-for="flag in actor.flags" :key="flag" :color="L.flagColor(flag)" variant="subtle" size="sm">{{ L.flagLabel(flag) }}</UBadge>
          </div>
        </div>
        <div class="flex items-center gap-1 shrink-0">
          <UButton icon="i-lucide-refresh-cw" variant="ghost" size="sm" :loading="loading" :aria-label="$t('common.refresh')" @click="load" />
          <UButton icon="i-lucide-x" variant="ghost" size="sm" :aria-label="$t('common.close')" @click="open = false" />
        </div>
      </div>
    </template>

    <template #body>
      <p v-if="failed" class="text-sm text-error">{{ $t('admin.apiUsage.loadFailed') }}</p>

      <div v-if="loading && !detail" class="flex justify-center py-12">
        <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl" />
      </div>

      <div v-else-if="detail" class="flex flex-col gap-6">
        <div class="grid grid-cols-2 sm:grid-cols-3 gap-2">
          <div v-for="s in stats" :key="s.key" class="rounded-md border border-default px-3 py-2">
            <div
              class="text-xl font-semibold tabular-nums"
              :class="s.tone === 'error' ? 'text-error' : s.tone === 'warning' ? 'text-warning' : 'text-highlighted'"
            >{{ s.value }}</div>
            <div class="text-xs text-muted">{{ s.label }}</div>
          </div>
        </div>

        <div class="text-xs text-muted">
          {{ $t('admin.apiUsage.cols.lastSeen') }}: <span :title="L.dateTime(detail.actor.lastSeenAt)">{{ L.relative(detail.actor.lastSeenAt) }}</span>
          <template v-if="detail.actor.lastIp"> · {{ $t('admin.apiUsage.cols.lastIp') }}: <span class="font-mono select-text">{{ detail.actor.lastIp }}</span></template>
        </div>

        <div>
          <h4 class="font-semibold mb-2">{{ $t('admin.apiUsage.chart.title') }}</h4>
          <AdminApiUsageChart :series="detail.series" height-class="h-56" />
        </div>

        <div>
          <h4 class="font-semibold mb-2">{{ $t('admin.apiUsage.tabs.routes') }}</h4>
          <AdminApiUsageRoutesTable :routes="detail.routes" filterable />
        </div>
      </div>
    </template>
  </USlideover>
</template>
