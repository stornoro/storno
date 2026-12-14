<script setup lang="ts">
import type { DosarActionItem } from '~/types'

/** What the person has to do with ANAF: rejected filings, deadlines, expiring contracts, new answers. */
const { t: $t } = useI18n()
const store = useDosareStore()
const loading = ref(true)
const intlLocale = useIntlLocale()
function formatDate(d: string): string {
  return new Date(d).toLocaleDateString(intlLocale, { day: 'numeric', month: 'short' })
}

async function load() {
  loading.value = true
  try { await store.fetchActions() }
  catch { /* the store leaves actions empty, read below as a failure */ }
  finally { loading.value = false }
}

onMounted(load)

// fetchActions swallows errors and leaves actions null, which an empty list never does.
const failed = computed(() => !loading.value && !store.actions)
const todo = computed<DosarActionItem[]>(() => (store.actions?.todo ?? []).slice(0, 6))
const inProgress = computed(() => store.actions?.inProgress.length ?? 0)
const answers = computed(() => store.actions?.answers.length ?? 0)

const kindIcon: Record<DosarActionItem['kind'], string> = {
  dosar: 'i-lucide-folder',
  deadline: 'i-lucide-calendar',
  expiry: 'i-lucide-clock',
  declaration: 'i-lucide-file-text',
  request: 'i-lucide-send',
  document: 'i-lucide-inbox',
}
const severityTone: Record<DosarActionItem['severity'], string> = {
  critical: 'text-error',
  high: 'text-warning',
  normal: 'text-muted',
  low: 'text-muted',
}
</script>

<template>
  <UCard class="@container/card h-full" :ui="{ root: 'h-full', body: 'h-full p-4 sm:p-4 md:p-[18px] flex flex-col' }">
    <div class="mb-3 flex items-center justify-between gap-2.5">
      <h2 class="min-w-0 truncate text-sm font-semibold text-highlighted">{{ $t('dashboard.cards.titles.dosareActions') }}</h2>
      <UButton to="/dosare" variant="link" size="xs" trailing-icon="i-lucide-arrow-right" class="shrink-0 px-0 max-md:min-h-11" :aria-label="$t('common.viewAll')">
        <span class="@max-[260px]/card:sr-only">{{ $t('common.viewAll') }}</span>
      </UButton>
    </div>

    <div v-if="loading" class="space-y-3">
      <div v-for="i in 3" :key="i" class="flex gap-2.5">
        <USkeleton class="size-4 rounded" />
        <div class="flex-1 space-y-1.5">
          <USkeleton class="h-3.5 w-3/4 rounded" />
          <USkeleton class="h-2.5 w-1/3 rounded" />
        </div>
      </div>
      <span class="sr-only">{{ $t('dashboard.cards.loading') }}</span>
    </div>

    <div v-else-if="failed" class="flex flex-col items-start gap-3">
      <p class="text-sm text-error">{{ $t('dashboard.cards.loadError') }}</p>
      <UButton color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-refresh-cw" class="max-md:min-h-11" @click="load">
        {{ $t('dashboard.cards.retry') }}
      </UButton>
    </div>

    <template v-else>
      <p class="mb-3 text-[11px] tabular-nums text-muted">
        {{ $t('dashboard.widgets.dosareActions.inProgress', { count: inProgress }) }}
        · {{ $t('dashboard.widgets.dosareActions.answers', { count: answers }) }}
      </p>
      <ul v-if="todo.length">
        <li v-for="a in todo" :key="a.kind + a.id" class="border-t border-default">
          <NuxtLink
            :to="a.dosarId ? `/dosare/${a.dosarId}` : '/dosare'"
            class="-mx-1.5 flex items-start gap-2.5 rounded px-1.5 py-2.5 transition-colors hover:bg-elevated/60"
          >
            <UIcon :name="kindIcon[a.kind] ?? 'i-lucide-circle'" class="mt-0.5 size-4 shrink-0" :class="severityTone[a.severity] ?? 'text-muted'" />
            <span class="min-w-0">
              <span class="block truncate text-xs text-highlighted">{{ a.title }}</span>
              <span class="mt-1 block truncate text-[11px] text-muted">{{ [a.date ? formatDate(a.date) : null, a.subtitle].filter(Boolean).join(' · ') }}</span>
            </span>
          </NuxtLink>
        </li>
      </ul>
      <div v-else class="flex flex-col items-start gap-3 text-sm text-muted">
        <p>{{ $t('dashboard.cards.dosareEmpty') }}</p>
        <UButton to="/dosare" color="neutral" variant="outline" size="sm" trailing-icon="i-lucide-arrow-right" class="max-md:min-h-11">
          {{ $t('dashboard.cards.viewDosare') }}
        </UButton>
      </div>
    </template>
  </UCard>
</template>
