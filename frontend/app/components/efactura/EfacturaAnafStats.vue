<script setup lang="ts">
const { t: $t } = useI18n()
const intlLocale = useIntlLocale()

interface AnafStats {
  downtimeHours: number
  uptimeHours: number
  successRate: number | null
  totalSubmissions: number
  successfulSubmissions: number
  lastSuccessAt: string | null
  lastFailureAt: string | null
  lastFailureMessage: string | null
  nextRetryAt: string | null
}

const loading = ref(true)
const stats = ref<AnafStats | null>(null)

const status = computed(() => {
  if (!stats.value || stats.value.totalSubmissions === 0) return 'none'
  if (stats.value.downtimeHours === 0) return 'operational'
  if (stats.value.downtimeHours < 4) return 'partial'
  return 'major'
})

const statusConfig = computed(() => {
  const configs = {
    operational: {
      dot: 'bg-success ring-success/20',
      label: $t('efactura.anafStats.operational'),
    },
    partial: {
      dot: 'bg-warning ring-warning/20',
      label: $t('efactura.anafStats.partialOutage'),
    },
    major: {
      dot: 'bg-error ring-error/20',
      label: $t('efactura.anafStats.majorOutage'),
    },
    none: {
      dot: 'bg-(--ui-text-dimmed) ring-(--ui-border)',
      label: $t('efactura.anafStats.noData'),
    },
  }
  return configs[status.value]
})

const successRateColorClass = computed(() => {
  const rate = stats.value?.successRate ?? 0
  if (rate >= 95) return 'text-success'
  if (rate >= 80) return 'text-warning'
  return 'text-error'
})

// A failure older than the 72h window is history, not an alarm.
const hasRecentFailure = computed(() => {
  const at = stats.value?.lastFailureAt
  if (!at) return false
  return Date.now() - new Date(at).getTime() < 72 * 3600 * 1000
})

const uptimePercent = computed(() => {
  if (!stats.value) return 100
  const total = stats.value.uptimeHours + stats.value.downtimeHours
  if (total === 0) return 100
  return Math.round((stats.value.uptimeHours / total) * 100)
})

function timeAgo(dateStr: string | null): string {
  if (!dateStr) return '—'
  const date = new Date(dateStr)
  const now = new Date()
  const diffMs = now.getTime() - date.getTime()
  if (diffMs < 0) return '—'

  const minutes = Math.floor(diffMs / 60000)
  if (minutes < 1) return $t('efactura.anafStats.timeAgo', { time: '<1min' })
  if (minutes < 60) return $t('efactura.anafStats.timeAgo', { time: `${minutes}min` })

  const hours = Math.floor(minutes / 60)
  if (hours < 24) return $t('efactura.anafStats.timeAgo', { time: `${hours}h` })

  const days = Math.floor(hours / 24)
  return $t('efactura.anafStats.timeAgo', { time: `${days}z` })
}

function formatAbsoluteDate(dateStr: string | null): string {
  if (!dateStr) return ''
  return new Intl.DateTimeFormat(intlLocale, {
    dateStyle: 'medium',
    timeStyle: 'short',
  }).format(new Date(dateStr))
}

function formatRetryCountdown(dateStr: string | null): string {
  if (!dateStr) return ''
  const target = new Date(dateStr)
  const now = new Date()
  const diff = target.getTime() - now.getTime()
  if (diff <= 0) return ''
  const minutes = Math.ceil(diff / 60000)
  if (minutes < 60) return $t('efactura.anafStats.retryIn', { time: `${minutes}min` })
  const hours = Math.floor(minutes / 60)
  const rem = minutes % 60
  return $t('efactura.anafStats.retryIn', { time: rem > 0 ? `${hours}h ${rem}min` : `${hours}h` })
}

async function fetchStats() {
  const { get } = useApi()
  loading.value = true
  try {
    stats.value = await get<AnafStats>('/v1/anaf/stats')
  }
  catch {
    // silently fail
  }
  finally {
    loading.value = false
  }
}

onMounted(() => {
  fetchStats()
})
</script>

<template>
  <!-- Loading skeleton -->
  <div v-if="loading" class="rounded-lg border border-default bg-default overflow-hidden">
    <div class="flex items-center justify-between px-4 py-3 border-b border-default">
      <USkeleton class="w-40 h-5" />
      <USkeleton class="w-16 h-4" />
    </div>
    <div class="grid grid-cols-1 sm:grid-cols-3 divide-y sm:divide-y-0 sm:divide-x divide-default">
      <div v-for="i in 3" :key="i" class="p-4 space-y-2">
        <USkeleton class="w-24 h-3" />
        <USkeleton class="w-20 h-6" />
        <USkeleton class="w-28 h-3" />
      </div>
    </div>
  </div>

  <div v-else class="rounded-lg border border-default bg-default overflow-hidden">
    <!-- Status header -->
    <div class="flex items-center justify-between gap-3 px-4 py-3 border-b border-default">
      <div class="flex items-center gap-2.5 min-w-0">
        <span class="size-2 shrink-0 rounded-full ring-4" :class="statusConfig.dot" />
        <span class="text-sm font-semibold text-highlighted truncate">{{ statusConfig.label }}</span>
      </div>
      <span class="text-xs text-muted shrink-0">{{ $t('efactura.anafStats.period') }}</span>
    </div>

    <!-- KPI cells -->
    <div
      v-if="stats && stats.totalSubmissions > 0"
      class="grid grid-cols-1 sm:grid-cols-3 divide-y sm:divide-y-0 sm:divide-x divide-default"
    >
      <!-- Success rate + uptime bar -->
      <div class="p-4 min-w-0">
        <div class="text-xs text-muted">{{ $t('efactura.anafStats.successRate') }}</div>
        <div class="mt-1.5 text-xl font-semibold tabular-nums" :class="successRateColorClass">
          {{ stats.successRate !== null ? `${stats.successRate}%` : '—' }}
        </div>
        <div class="mt-2 h-1 bg-elevated rounded-full overflow-hidden flex">
          <div class="h-full bg-success transition-all" :style="{ width: `${uptimePercent}%` }" />
          <div
            v-if="stats.downtimeHours > 0"
            class="h-full transition-all"
            :class="status === 'major' ? 'bg-error' : 'bg-warning'"
            :style="{ width: `${100 - uptimePercent}%` }"
          />
        </div>
        <div class="mt-1.5 flex justify-between gap-2 text-xs text-muted tabular-nums">
          <span>{{ stats.uptimeHours }}h {{ $t('efactura.anafStats.uptimeLabel') }}</span>
          <span v-if="stats.downtimeHours > 0">{{ stats.downtimeHours }}h {{ $t('efactura.anafStats.downtimeLabel') }}</span>
        </div>
      </div>

      <!-- Last success -->
      <div class="p-4 min-w-0">
        <div class="text-xs text-muted">{{ $t('efactura.anafStats.lastSuccess') }}</div>
        <div class="mt-1.5 text-xl font-semibold tabular-nums text-highlighted">
          {{ timeAgo(stats.lastSuccessAt) }}
        </div>
        <div v-if="stats.lastSuccessAt" class="mt-1 text-xs text-muted tabular-nums">
          {{ formatAbsoluteDate(stats.lastSuccessAt) }}
        </div>
      </div>

      <!-- Last failure -->
      <div class="p-4 min-w-0">
        <div class="text-xs text-muted">{{ $t('efactura.anafStats.lastFailure') }}</div>
        <div
          class="mt-1.5 text-xl font-semibold tabular-nums"
          :class="!stats.lastFailureAt ? 'text-muted' : hasRecentFailure ? 'text-error' : 'text-highlighted'"
        >
          {{ stats.lastFailureAt ? timeAgo(stats.lastFailureAt) : '—' }}
        </div>
        <div v-if="!stats.lastFailureAt" class="mt-1 text-xs text-success">
          {{ $t('efactura.anafStats.noFailures') }}
        </div>
        <div v-else-if="formatRetryCountdown(stats.nextRetryAt)" class="mt-1 text-xs text-warning">
          {{ formatRetryCountdown(stats.nextRetryAt) }}
        </div>
        <div v-else class="mt-1 text-xs text-muted tabular-nums">
          {{ formatAbsoluteDate(stats.lastFailureAt) }}
        </div>
      </div>
    </div>

    <!-- No data state -->
    <div v-else-if="stats" class="px-4 py-8 text-center">
      <p class="text-sm text-muted">{{ $t('efactura.anafStats.noData') }}</p>
    </div>
  </div>
</template>
