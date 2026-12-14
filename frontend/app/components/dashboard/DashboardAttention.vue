<script setup lang="ts">
import type { AttentionRow, AttentionTone } from '~/composables/useDashboardAttention'

const props = defineProps<{
  /** Refetches the dashboard stats with the selected period, for the retry action. */
  refetchStats?: () => void
}>()

const { t: $t } = useI18n()
const { rows, visibleRows, extraRows, loading, unavailable, asOf, retry } = useDashboardAttention({
  refetchStats: () => props.refetchStats?.(),
})

const expanded = ref(false)
const shownRows = computed<AttentionRow[]>(() => expanded.value ? rows.value : visibleRows.value)

const toneClass: Record<AttentionTone, string> = {
  error: 'text-error',
  warning: 'text-warning',
  info: 'text-info',
  neutral: 'text-muted',
}
</script>

<template>
  <section
    class="shrink-0 rounded-lg border border-default bg-default px-4 min-[760px]:px-[18px]"
    :aria-label="$t('dashboard.attention.title')"
    :aria-busy="loading"
  >
    <!-- Loading: header and one skeleton row -->
    <template v-if="loading">
      <div class="flex h-[45px] items-center gap-2">
        <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.attention.title') }}</h2>
      </div>
      <div class="flex min-h-[39px] items-center gap-3 border-t border-default">
        <USkeleton class="size-4 rounded" />
        <USkeleton class="h-3.5 flex-1 max-w-80" />
        <USkeleton class="ms-auto h-3.5 w-24" />
      </div>
    </template>

    <!-- Every source failed: the empty list would be a guess -->
    <div v-else-if="unavailable" class="flex min-h-[45px] flex-wrap items-center gap-x-3 gap-y-1 py-2">
      <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.attention.title') }}</h2>
      <p class="text-[13px] text-muted">{{ $t('dashboard.attention.unavailable') }}</p>
      <UButton
        class="ms-auto max-[759px]:min-h-11"
        color="neutral"
        variant="outline"
        size="sm"
        icon="i-lucide-rotate-cw"
        @click="retry"
      >
        {{ $t('dashboard.attention.retry') }}
      </UButton>
    </div>

    <!-- Nothing to do -->
    <div v-else-if="rows.length === 0" class="flex min-h-[45px] flex-wrap items-center gap-x-2.5 gap-y-1 py-2">
      <UIcon name="i-lucide-check" class="size-4 shrink-0 text-success" />
      <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.attention.nothing') }}</h2>
      <span class="ms-auto text-xs text-muted">{{ $t('dashboard.attention.nothingHint') }}</span>
    </div>

    <template v-else>
      <div class="flex h-[45px] items-center gap-2">
        <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.attention.title') }}</h2>
        <UBadge color="warning" variant="subtle" size="sm" class="tabular-nums">
          {{ $t('dashboard.attention.priorities', { count: rows.length }, rows.length) }}
        </UBadge>
        <span class="ms-auto text-xs text-muted">{{ $t('dashboard.attention.asOf', { date: asOf }) }}</span>
      </div>

      <ul>
        <li
          v-for="row in shownRows"
          :key="row.key"
          class="grid grid-cols-[17px_minmax(0,1fr)_auto] items-center gap-x-2 border-t border-default py-1.5 min-[760px]:flex min-[760px]:min-h-[39px] min-[760px]:gap-2.5 min-[760px]:py-0"
        >
          <UIcon
            :name="row.icon"
            class="size-4 shrink-0 max-[759px]:row-span-2"
            :class="toneClass[row.tone]"
          />
          <span class="min-w-0 text-[13px] leading-snug text-default min-[760px]:flex-1 min-[760px]:truncate">{{ row.text }}</span>
          <span
            v-if="row.amount || row.meta"
            class="col-start-2 text-[13px] font-semibold tabular-nums text-highlighted whitespace-nowrap min-[760px]:me-3"
          >
            <template v-if="row.amount">
              {{ row.amount.value }}
              <span class="text-[11px] font-normal text-muted">{{ row.amount.currency }}</span>
            </template>
            <template v-else>{{ row.meta }}</template>
          </span>
          <NuxtLink
            :to="row.to"
            class="col-start-3 row-span-2 row-start-1 inline-flex items-center justify-end gap-1 whitespace-nowrap rounded-md text-xs font-medium text-primary hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary max-[759px]:min-h-11 max-[759px]:min-w-11 min-[760px]:min-w-[90px]"
          >
            {{ row.action }}
            <UIcon name="i-lucide-arrow-right" class="size-3.5 shrink-0" />
          </NuxtLink>
        </li>
      </ul>

      <div v-if="extraRows.length" class="border-t border-default py-1.5">
        <UButton
          color="neutral"
          variant="link"
          size="xs"
          class="px-0 text-muted max-[759px]:min-h-11"
          :trailing-icon="expanded ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'"
          :aria-expanded="expanded"
          @click="expanded = !expanded"
        >
          {{ expanded ? $t('dashboard.attention.showLess') : $t('dashboard.attention.showAll', { count: rows.length }) }}
        </UButton>
      </div>
    </template>
  </section>
</template>
