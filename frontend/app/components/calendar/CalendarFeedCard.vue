<script setup lang="ts">
/**
 * The member's calendar subscription: a secret iCalendar link with the expiries (vehicles,
 * contracts, certificates) and the fiscal deadlines, for Apple Calendar, Google Calendar or Outlook.
 */
interface CalendarFeed {
  enabled: boolean
  url?: string
  webcalUrl?: string
  googleCalendarUrl?: string
  outlookUrl?: string
  includeExpiries?: boolean
  includeFiscal?: boolean
  canSeeExpiries: boolean
  canSeeFiscal: boolean
  createdAt?: string
  lastFetchedAt?: string | null
}

withDefaults(defineProps<{
  /** Adds the title row. Off inside the modal, whose header already carries the title. */
  showHeader?: boolean
}>(), { showHeader: false })

const { t: $t } = useI18n()
const { get, post, patch, del } = useApi()
const { copy } = useClipboard()
const toast = useToast()
const intlLocale = useIntlLocale()

const feed = ref<CalendarFeed | null>(null)
const loading = ref(true)
const busy = ref(false)

async function load() {
  loading.value = true
  try {
    feed.value = await get<CalendarFeed>('/v1/calendar-feed')
  }
  catch {
    feed.value = null
  }
  finally {
    loading.value = false
  }
}
onMounted(load)

async function run(action: () => Promise<CalendarFeed>, success?: string) {
  busy.value = true
  try {
    feed.value = await action()
    if (success) toast.add({ title: success, color: 'success' })
  }
  catch (e: any) {
    toast.add({ title: e?.data?.error ?? $t('common.error'), color: 'error' })
  }
  finally {
    busy.value = false
  }
}

const enable = () => run(() => post<CalendarFeed>('/v1/calendar-feed'), $t('calendarFeed.enabled'))
const setOption = (key: 'includeExpiries' | 'includeFiscal', value: boolean) => run(() => patch<CalendarFeed>('/v1/calendar-feed', { [key]: value }))
const regenerateOpen = ref(false)
const disableOpen = ref(false)

function regenerate() {
  regenerateOpen.value = false
  run(() => post<CalendarFeed>('/v1/calendar-feed', { regenerate: true }), $t('calendarFeed.regenerated'))
}
function disable() {
  disableOpen.value = false
  run(async () => {
    await del('/v1/calendar-feed')
    return { enabled: false, canSeeExpiries: feed.value?.canSeeExpiries ?? false, canSeeFiscal: feed.value?.canSeeFiscal ?? false }
  }, $t('calendarFeed.disabled'))
}

const lastFetched = computed(() => feed.value?.lastFetchedAt
  ? new Date(feed.value.lastFetchedAt).toLocaleString(intlLocale, { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' })
  : null)
</script>

<template>
  <!-- Rows only: the parent wraps them in a SettingsCard with rows. -->
  <div v-if="loading" class="space-y-2 px-4 py-3.5">
    <USkeleton class="h-5 w-2/3" />
    <USkeleton class="h-9 w-full" />
  </div>

  <div v-else-if="!feed" class="px-4 py-3.5 text-sm text-muted">
    {{ $t('common.error') }}
  </div>

  <template v-else>
    <SettingsRow
      v-if="showHeader || !feed.enabled"
      icon="i-lucide-calendar-plus"
      :title="$t('calendarFeed.title')"
      :description="feed.enabled ? $t('calendarFeed.description') : $t('calendarFeed.intro')"
    >
      <template v-if="feed.enabled" #badge>
        <UBadge color="success" variant="subtle" size="sm">{{ $t('calendarFeed.statusOn') }}</UBadge>
      </template>
      <UButton v-if="!feed.enabled" icon="i-lucide-calendar-plus" :loading="busy" @click="enable">
        {{ $t('calendarFeed.enable') }}
      </UButton>
    </SettingsRow>

    <template v-if="feed.enabled">
      <SettingsRow :title="$t('calendarFeed.addTo')">
        <div class="flex flex-wrap justify-end gap-2">
          <UButton :to="feed.webcalUrl" external icon="i-simple-icons-apple" color="neutral" variant="outline" size="sm">
            {{ $t('calendarFeed.apple') }}
          </UButton>
          <UButton :to="feed.googleCalendarUrl" external target="_blank" icon="i-simple-icons-googlecalendar" color="neutral" variant="outline" size="sm">
            Google Calendar
          </UButton>
          <UButton :to="feed.outlookUrl" external target="_blank" icon="i-simple-icons-microsoftoutlook" color="neutral" variant="outline" size="sm">
            Outlook
          </UButton>
        </div>
      </SettingsRow>

      <div class="px-4 py-3.5">
        <UFormField :label="$t('calendarFeed.link')" :help="$t('calendarFeed.linkHelp')">
          <div class="flex gap-2">
            <UInput :model-value="feed.url" readonly class="flex-1 font-mono text-xs" @focus="($event.target as HTMLInputElement).select()" />
            <UButton icon="i-lucide-copy" color="neutral" variant="outline" :aria-label="$t('calendarFeed.copy')" @click="copy(feed.url!)" />
          </div>
        </UFormField>
      </div>

      <SettingsRow :title="$t('calendarFeed.includeExpiries')">
        <USwitch :model-value="feed.includeExpiries" :disabled="busy || !feed.canSeeExpiries" @update:model-value="setOption('includeExpiries', $event)" />
      </SettingsRow>
      <SettingsRow :title="$t('calendarFeed.includeFiscal')">
        <USwitch :model-value="feed.includeFiscal" :disabled="busy || !feed.canSeeFiscal" @update:model-value="setOption('includeFiscal', $event)" />
      </SettingsRow>

      <div class="flex flex-wrap items-center justify-between gap-3 px-4 py-3.5">
        <p class="min-w-0 flex-1 text-[13px] text-muted">
          {{ $t('calendarFeed.refreshNote') }}
          <template v-if="lastFetched"> {{ $t('calendarFeed.lastFetched', { date: lastFetched }) }}</template>
        </p>
        <div class="flex gap-2">
          <UButton icon="i-lucide-refresh-cw" color="neutral" variant="outline" size="sm" :loading="busy" @click="regenerateOpen = true">
            {{ $t('calendarFeed.regenerate') }}
          </UButton>
          <UButton icon="i-lucide-calendar-x" color="error" variant="soft" size="sm" :loading="busy" @click="disableOpen = true">
            {{ $t('calendarFeed.disable') }}
          </UButton>
        </div>
      </div>
    </template>
  </template>

  <SharedConfirmModal
    v-model:open="regenerateOpen"
    :title="$t('calendarFeed.regenerate')"
    :description="$t('calendarFeed.confirmRegenerate')"
    icon="i-lucide-refresh-cw"
    color="warning"
    :confirm-label="$t('calendarFeed.regenerate')"
    :loading="busy"
    @confirm="regenerate"
  />
  <SharedConfirmModal
    v-model:open="disableOpen"
    :title="$t('calendarFeed.disable')"
    :description="$t('calendarFeed.confirmDisable')"
    icon="i-lucide-calendar-x"
    color="error"
    :confirm-label="$t('calendarFeed.disable')"
    :loading="busy"
    @confirm="disable"
  />
</template>
