<script setup lang="ts">
const props = withDefaults(defineProps<{
  syncEnabled: boolean
  lastSyncedAt: string | null
  /** `card` is the catalog widget, `header` the status pill with its popover. */
  variant?: 'card' | 'header'
  syncing?: boolean
  /** Whether the user may start a sync from here. */
  canSync?: boolean
  /** Message of a sync that failed in this session. */
  lastSyncError?: string | null
}>(), {
  variant: 'card',
  syncing: false,
  canSync: false,
  lastSyncError: null,
})

const emit = defineEmits<{
  sync: []
}>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const { formatRelative } = useDate()

// Re-evaluate the relative time every minute
const tick = ref(0)
let timer: ReturnType<typeof setInterval> | null = null
onMounted(() => { timer = setInterval(() => { tick.value++ }, 60_000) })
onUnmounted(() => { if (timer) clearInterval(timer) })

function formatDateFull(dateStr: string) {
  return new Date(dateStr).toLocaleDateString(intlLocale, {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  })
}

const relativeLabel = computed(() => {
  void tick.value
  if (!props.lastSyncedAt) return ''
  const text = formatRelative(props.lastSyncedAt)
  return text.charAt(0).toLocaleUpperCase(intlLocale) + text.slice(1)
})

const pillLabel = computed(() => {
  if (!props.syncEnabled) return $t('dashboard.header.inactive')
  if (props.syncing) return $t('dashboard.header.syncing')
  if (props.lastSyncError) return $t('dashboard.header.lastSyncFailed')
  return relativeLabel.value || $t('dashboard.header.neverSynced')
})

const dotClass = computed(() => {
  if (!props.syncEnabled) return 'bg-(--ui-text-dimmed)'
  if (props.lastSyncError) return 'bg-error'
  if (props.syncing) return 'bg-info animate-pulse'
  return 'bg-success'
})
</script>

<template>
  <!-- Header pill: dot, e-Factura, last sync; details and the sync action in a popover -->
  <UPopover v-if="variant === 'header'" :content="{ align: 'end', sideOffset: 6 }">
    <!-- In a header narrower than 900px only the dot stays; the tooltip and label carry the text -->
    <UTooltip :text="`${$t('dashboard.header.efactura')} · ${pillLabel}`">
      <button
        type="button"
        class="flex min-h-11 items-center gap-1.5 rounded-md px-2 text-xs whitespace-nowrap text-default transition-colors hover:bg-elevated focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary min-[760px]:min-h-8 @max-[900px]/nav:min-w-11 @max-[900px]/nav:justify-center"
        :aria-label="`${$t('dashboard.header.efacturaStatus')}: ${pillLabel}`"
      >
        <span class="size-2 shrink-0 rounded-full" :class="dotClass" aria-hidden="true" />
        <span class="@max-[900px]/nav:hidden" aria-hidden="true">{{ $t('dashboard.header.efactura') }}</span>
        <span class="text-dimmed @max-[900px]/nav:hidden" aria-hidden="true">·</span>
        <span class="tabular-nums @max-[900px]/nav:hidden" :class="lastSyncError ? 'text-error' : ''" aria-hidden="true">{{ pillLabel }}</span>
      </button>
    </UTooltip>

    <template #content>
      <div class="w-max max-w-[calc(100vw-2rem)] min-w-72 space-y-3 p-4">
        <p class="text-sm font-semibold text-highlighted">{{ $t('dashboard.header.efacturaStatus') }}</p>

        <dl class="space-y-2 text-[13px]">
          <div class="flex items-center justify-between gap-3">
            <dt class="text-muted">{{ $t('common.status') }}</dt>
            <dd>
              <UBadge :color="syncEnabled ? 'success' : 'neutral'" variant="subtle" size="sm">
                {{ syncEnabled ? $t('common.enabled') : $t('common.disabled') }}
              </UBadge>
            </dd>
          </div>
          <div class="flex items-center justify-between gap-6">
            <dt class="whitespace-nowrap text-muted">{{ $t('common.lastSynced') }}</dt>
            <dd class="whitespace-nowrap font-medium tabular-nums text-highlighted">
              {{ lastSyncedAt ? formatDateFull(lastSyncedAt) : $t('common.never') }}
            </dd>
          </div>
        </dl>

        <p v-if="lastSyncError" class="rounded-md bg-error/10 px-2.5 py-2 text-xs text-error">
          {{ lastSyncError }}
        </p>

        <div class="flex items-center gap-4 border-t border-default pt-3 whitespace-nowrap">
          <UButton
            v-if="canSync"
            size="sm"
            color="neutral"
            variant="outline"
            icon="i-lucide-refresh-cw"
            :loading="syncing"
            @click="emit('sync')"
          >
            {{ $t('dashboard.syncNow') }}
          </UButton>
          <UButton
            to="/efactura"
            size="sm"
            color="primary"
            variant="link"
            trailing-icon="i-lucide-arrow-right"
            class="ms-auto"
          >
            {{ $t('dashboard.header.openEfactura') }}
          </UButton>
        </div>
      </div>
    </template>
  </UPopover>

  <!-- Catalog widget -->
  <div v-else class="h-full rounded-lg border border-default bg-default p-4 min-[760px]:p-[18px]">
    <h3 class="mb-4 text-sm font-semibold text-highlighted">{{ $t('dashboard.widgets.syncStatus.name') }}</h3>
    <dl class="space-y-2.5 text-[13px]">
      <div class="flex items-center justify-between gap-3">
        <dt class="text-muted">{{ $t('common.status') }}</dt>
        <dd>
          <UBadge :color="syncEnabled ? 'success' : 'neutral'" variant="subtle" size="sm">
            {{ syncEnabled ? $t('common.enabled') : $t('common.disabled') }}
          </UBadge>
        </dd>
      </div>
      <div class="flex items-center justify-between gap-3 border-t border-default pt-2.5">
        <dt class="text-muted">{{ $t('common.lastSynced') }}</dt>
        <dd class="font-medium tabular-nums text-highlighted">
          <UTooltip v-if="lastSyncedAt" :text="formatDateFull(lastSyncedAt)">
            <span>{{ relativeLabel }}</span>
          </UTooltip>
          <span v-else>{{ $t('common.never') }}</span>
        </dd>
      </div>
    </dl>
  </div>
</template>
