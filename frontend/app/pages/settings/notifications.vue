<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('notificationPreferences.title') })
const { get, put, post } = useApi()

interface Preference {
  eventType: string
  emailEnabled: boolean
  inAppEnabled: boolean
  pushEnabled: boolean
  telegramEnabled: boolean
  whatsappEnabled: boolean
  smsEnabled: boolean
}

interface TelegramStatus {
  linked: boolean
  configured: boolean
}

const loading = ref(true)
const saving = ref(false)
const preferences = ref<Preference[]>([])
const telegramStatus = ref<TelegramStatus | null>(null)
const telegramLinking = ref(false)
const telegramUnlinking = ref(false)

const authStore = useAuthStore()
const { patch } = useApi()
const respectQuietHours = ref<boolean>(authStore.user?.respectQuietHours ?? true)
const quietHoursSaving = ref(false)

watch(() => authStore.user?.respectQuietHours, (v) => {
  if (typeof v === 'boolean') respectQuietHours.value = v
})

async function toggleQuietHours(value: boolean) {
  const previous = respectQuietHours.value
  respectQuietHours.value = value
  quietHoursSaving.value = true
  try {
    await patch('/v1/me', { respectQuietHours: value })
    if (authStore.user) authStore.user.respectQuietHours = value
    useToast().add({ title: $t('notificationPreferences.saveSuccess'), color: 'success' })
  }
  catch {
    respectQuietHours.value = previous
    useToast().add({ title: $t('notificationPreferences.saveError'), color: 'error' })
  }
  finally {
    quietHoursSaving.value = false
  }
}

const categories = [
  {
    key: 'invoices',
    label: $t('notificationPreferences.categories.invoices'),
    events: ['invoice.validated', 'invoice.rejected', 'invoice.due_soon', 'invoice.due_today', 'invoice.overdue'],
  },
  {
    key: 'proformas',
    label: $t('notificationPreferences.categories.proformas'),
    events: ['proforma.expiring_soon', 'proforma.expired'],
  },
  {
    key: 'sync',
    label: $t('notificationPreferences.categories.sync'),
    events: ['sync.error', 'efactura.new_documents'],
  },
  {
    key: 'spv',
    label: $t('notificationPreferences.categories.spv'),
    events: ['spv.document_received', 'spv.new_documents', 'spv.unpaid_balance'],
  },
  {
    key: 'tokens',
    label: $t('notificationPreferences.categories.tokens'),
    events: ['token.expiring_soon', 'token.refresh_failed', 'token.missing'],
  },
  {
    key: 'fiscal',
    label: $t('notificationPreferences.categories.fiscal'),
    events: ['fiscal.deadline', 'declaration.draft_ready', 'declaration.payment_due', 'declaration.accepted', 'declaration.rejected', 'declaration.retry_exhausted'],
  },
  {
    key: 'partners',
    label: $t('notificationPreferences.categories.partners'),
    events: ['partner.status_changed'],
  },
  {
    key: 'fleet',
    label: $t('notificationPreferences.categories.fleet'),
    events: ['expiry.due'],
  },
  {
    key: 'exports',
    label: $t('notificationPreferences.categories.exports'),
    events: ['export_ready'],
  },
  {
    key: 'reports',
    label: $t('notificationPreferences.categories.reports'),
    events: ['report.monthly_summary'],
  },
  {
    key: 'system',
    label: $t('notificationPreferences.categories.system'),
    events: ['backup_ready', 'restore_completed'],
  },
]

function getPreference(eventType: string, field: keyof Preference): boolean {
  const pref = preferences.value.find(p => p.eventType === eventType)
  return pref ? (pref[field] as boolean) : false
}

function setPreference(eventType: string, field: keyof Preference, value: boolean) {
  const pref = preferences.value.find(p => p.eventType === eventType)
  if (pref) {
    ;(pref as any)[field] = value
  }
}

async function fetchPreferences() {
  loading.value = true
  try {
    const res = await get<{ data: Preference[] }>('/v1/notification-preferences')
    preferences.value = res.data
    snapshot.value = JSON.stringify(res.data)
  }
  catch {
    useToast().add({ title: $t('error.generic'), color: 'error' })
  }
  finally {
    loading.value = false
  }
}

const channels = [
  { field: 'emailEnabled', label: $t('notificationPreferences.email') },
  { field: 'inAppEnabled', label: $t('notificationPreferences.inApp') },
  { field: 'pushEnabled', label: $t('notificationPreferences.push') },
  { field: 'telegramEnabled', label: $t('notificationPreferences.telegram') },
  { field: 'whatsappEnabled', label: $t('notificationPreferences.whatsapp') },
  { field: 'smsEnabled', label: $t('notificationPreferences.sms') },
] as const

// The save bar compares against what the server last returned.
const snapshot = ref('[]')
const dirty = computed(() => JSON.stringify(preferences.value) !== snapshot.value)

function discard() {
  preferences.value = JSON.parse(snapshot.value)
}

const allEventTypes = categories.flatMap(c => c.events)

function columnState(field: keyof Preference): boolean | 'indeterminate' {
  const values = allEventTypes
    .map(e => preferences.value.find(p => p.eventType === e))
    .filter((p): p is Preference => !!p)
    .map(p => p[field] as boolean)
  if (!values.length || values.every(v => !v)) return false
  return values.every(v => v) ? true : 'indeterminate'
}

function toggleColumn(field: keyof Preference, value: boolean | 'indeterminate') {
  for (const eventType of allEventTypes) setPreference(eventType, field, value === true)
}

async function savePreferences() {
  saving.value = true
  try {
    const res = await put<{ data: Preference[] }>('/v1/notification-preferences', {
      preferences: preferences.value,
    })
    preferences.value = res.data
    snapshot.value = JSON.stringify(res.data)
    useToast().add({ title: $t('notificationPreferences.saveSuccess'), color: 'success' })
  }
  catch {
    useToast().add({ title: $t('notificationPreferences.saveError'), color: 'error' })
  }
  finally {
    saving.value = false
  }
}

async function fetchTelegramStatus() {
  try {
    telegramStatus.value = await get<TelegramStatus>('/v1/telegram/status')
  }
  catch {
    telegramStatus.value = null
  }
}

async function linkTelegram() {
  telegramLinking.value = true
  try {
    const res = await post<{ url: string }>('/v1/telegram/link', {})
    window.open(res.url, '_blank')
  }
  catch {
    useToast().add({ title: $t('error.generic'), color: 'error' })
  }
  finally {
    telegramLinking.value = false
  }
}

async function unlinkTelegram() {
  telegramUnlinking.value = true
  try {
    await post('/v1/telegram/unlink', {})
    if (telegramStatus.value) {
      telegramStatus.value.linked = false
    }
    useToast().add({ title: $t('notificationPreferences.unlinkTelegram'), color: 'success' })
  }
  catch {
    useToast().add({ title: $t('error.generic'), color: 'error' })
  }
  finally {
    telegramUnlinking.value = false
  }
}

onMounted(() => {
  fetchPreferences()
  fetchTelegramStatus()
})
</script>

<template>
  <div>
    <SettingsPageHeader />

    <div>
    <SettingsSection
      :title="$t('notificationPreferences.channelsTitle')"
      :description="$t('notificationPreferences.channelsDescription')"
    >
      <SettingsCard rows>
        <SettingsRow
          v-if="telegramStatus !== null"
          icon="i-simple-icons-telegram"
          title="Telegram"
          :description="telegramStatus.configured ? $t('notificationPreferences.telegramDescription') : $t('notificationPreferences.telegramNotConfigured')"
        >
          <template v-if="telegramStatus.configured" #badge>
            <UBadge :color="telegramStatus.linked ? 'success' : 'neutral'" variant="subtle" size="sm">
              {{ telegramStatus.linked ? $t('notificationPreferences.statusLinked') : $t('notificationPreferences.statusNotLinked') }}
            </UBadge>
          </template>
          <template v-if="telegramStatus.configured">
            <UButton
              v-if="!telegramStatus.linked"
              :label="$t('notificationPreferences.linkTelegram')"
              icon="i-lucide-send"
              :loading="telegramLinking"
              @click="linkTelegram"
            />
            <UButton
              v-else
              :label="$t('notificationPreferences.unlinkTelegram')"
              color="neutral"
              variant="outline"
              icon="i-lucide-unlink"
              :loading="telegramUnlinking"
              @click="unlinkTelegram"
            />
          </template>
        </SettingsRow>

        <SettingsRow
          icon="i-lucide-moon"
          :title="$t('notificationPreferences.quietHours.title')"
          :description="$t('notificationPreferences.quietHours.description')"
        >
          <USwitch
            :model-value="respectQuietHours"
            :loading="quietHoursSaving"
            @update:model-value="toggleQuietHours"
          />
        </SettingsRow>

        <CalendarFeedCard show-header />
      </SettingsCard>
    </SettingsSection>

    <section class="border-t border-default pt-7">
      <h2 class="text-[15px] font-semibold text-highlighted">{{ $t('notificationPreferences.matrixTitle') }}</h2>
      <p class="mt-1 mb-4 text-sm text-muted">{{ $t('notificationPreferences.matrixDescription') }}</p>

      <div v-if="loading" class="flex justify-center py-12">
        <UIcon name="i-lucide-loader-2" class="size-6 animate-spin text-muted" />
      </div>

      <SettingsTableCard v-else>
        <div class="overflow-x-auto">
          <table class="w-full text-sm">
            <thead>
              <tr class="bg-elevated/50 text-xs font-semibold text-muted">
                <th scope="col" class="min-w-56 px-4 py-2.5 text-left">{{ $t('notificationPreferences.event') }}</th>
                <th v-for="channel in channels" :key="channel.field" scope="col" class="px-3 py-2.5 text-center">
                  <div class="flex flex-col items-center gap-1.5">
                    <span>{{ channel.label }}</span>
                    <UCheckbox
                      :model-value="columnState(channel.field)"
                      :aria-label="$t('notificationPreferences.toggleColumn', { channel: channel.label })"
                      @update:model-value="toggleColumn(channel.field, $event)"
                    />
                  </div>
                </th>
              </tr>
            </thead>
            <tbody>
              <template v-for="section in categories" :key="section.key">
                <tr class="border-t border-default bg-muted/60">
                  <th scope="colgroup" :colspan="channels.length + 1" class="px-4 py-2 text-left text-xs font-semibold uppercase tracking-wide text-muted">
                    {{ section.label }}
                  </th>
                </tr>
                <tr v-for="eventType in section.events" :key="eventType" class="border-t border-default">
                  <th scope="row" class="px-4 py-3 text-left font-normal text-default">
                    {{ $t(`notificationPreferences.events.${eventType}`) }}
                  </th>
                  <td v-for="channel in channels" :key="channel.field" class="px-3 py-3 text-center">
                    <div class="flex justify-center">
                      <UCheckbox
                        :model-value="getPreference(eventType, channel.field)"
                        :aria-label="`${$t(`notificationPreferences.events.${eventType}`)}: ${channel.label}`"
                        @update:model-value="setPreference(eventType, channel.field, $event === true)"
                      />
                    </div>
                  </td>
                </tr>
              </template>
            </tbody>
          </table>
        </div>
      </SettingsTableCard>
    </section>
    </div>

    <SettingsSaveBar :dirty="dirty" :loading="saving" @save="savePreferences" @discard="discard" />
  </div>
</template>
