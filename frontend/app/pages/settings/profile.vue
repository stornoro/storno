<script setup lang="ts">
import { z } from 'zod'

definePageMeta({ middleware: 'auth' })

const { t: $t, locale, setLocale } = useI18n()
useHead({ title: $t('settings.profile.title') })
const authStore = useAuthStore()
const toast = useToast()

const languageOptions: { label: string, value: 'ro' | 'en' }[] = [
  { label: 'Romana', value: 'ro' },
  { label: 'English', value: 'en' },
]
const selectedLanguage = ref(locale.value)

async function onLanguageChange(value: 'ro' | 'en') {
  selectedLanguage.value = value
  await setLocale(value)
}

const loading = ref(false)
const form = useTemplateRef<{ submit: () => Promise<void> }>('form')

const schema = computed(() => z.object({
  firstName: z.string().min(2, $t('validation.nameMin')),
  lastName: z.string().min(2, $t('validation.nameMin')),
  phone: z.string().optional().or(z.literal('')),
  email: z.string().email($t('validation.emailInvalid')),
}))

const formState = reactive({
  firstName: authStore.user?.firstName || '',
  lastName: authStore.user?.lastName || '',
  phone: authStore.user?.phone || '',
  email: authStore.user?.email || '',
  timezone: authStore.user?.timezone || 'Europe/Bucharest',
})

const editable = () => JSON.stringify({
  firstName: formState.firstName,
  lastName: formState.lastName,
  phone: formState.phone,
  timezone: formState.timezone,
})
const snapshot = ref(editable())
const dirty = computed(() => editable() !== snapshot.value)

function discard() {
  const saved = JSON.parse(snapshot.value)
  Object.assign(formState, saved)
}

const timezoneOptions = (() => {
  // Use the runtime list when available; otherwise fall back to a curated short list.
  // Browsers since Chrome 76 / Safari 14 expose Intl.supportedValuesOf, so this is widely supported.
  try {
    // eslint-disable-next-line @typescript-eslint/no-explicit-any
    const fn = (Intl as any).supportedValuesOf as ((key: string) => string[]) | undefined
    const list = typeof fn === 'function' ? fn('timeZone') : []
    if (list?.length) return list.map(z => ({ label: z, value: z }))
  }
  catch { /* fall through */ }
  return [
    'Europe/Bucharest',
    'Europe/London',
    'Europe/Berlin',
    'Europe/Paris',
    'Europe/Madrid',
    'Europe/Rome',
    'Europe/Athens',
    'Europe/Istanbul',
    'UTC',
    'America/New_York',
    'America/Los_Angeles',
  ].map(z => ({ label: z, value: z }))
})()

async function onSubmit() {
  const { patch } = useApi()
  loading.value = true
  try {
    await patch('/v1/me', {
      firstName: formState.firstName,
      lastName: formState.lastName,
      phone: formState.phone || null,
      timezone: formState.timezone,
    })

    if (authStore.user) {
      authStore.user.firstName = formState.firstName
      authStore.user.lastName = formState.lastName
      authStore.user.phone = formState.phone || null
      authStore.user.timezone = formState.timezone
    }
    snapshot.value = editable()

    toast.add({ title: $t('settings.profile.updateSuccess'), color: 'success' })
  }
  catch (error: any) {
    toast.add({ title: error?.data?.error ? translateApiError(error.data.error) : $t('settings.profile.updateError'), color: 'error' })
  }
  finally {
    loading.value = false
  }
}

onMounted(() => {
  if (authStore.user) {
    formState.timezone = authStore.user.timezone || 'Europe/Bucharest'
    formState.firstName = authStore.user.firstName || ''
    formState.lastName = authStore.user.lastName || ''
    formState.phone = authStore.user.phone || ''
    formState.email = authStore.user.email
    snapshot.value = editable()
  }
})
</script>

<template>
  <div>
    <SettingsPageHeader />

    <UForm
      ref="form"
      :schema="schema"
      :state="formState"
      @submit="onSubmit"
    >
      <SettingsSection
        :title="$t('settings.profile.personalData')"
        :description="$t('settings.profile.personalDataDescription')"
      >
        <SettingsCard>
          <div class="grid gap-4 sm:grid-cols-2">
            <UFormField name="firstName" :label="$t('settings.profile.firstName')" required>
              <UInput v-model="formState.firstName" class="w-full" autocomplete="given-name" />
            </UFormField>
            <UFormField name="lastName" :label="$t('settings.profile.lastName')" required>
              <UInput v-model="formState.lastName" class="w-full" autocomplete="family-name" />
            </UFormField>
          </div>
          <UFormField name="email" :label="$t('settings.profile.email')">
            <UInput v-model="formState.email" type="email" class="w-full" disabled autocomplete="email" />
          </UFormField>
          <UFormField name="phone" :label="$t('settings.profile.phone')" :description="$t('settings.profile.phoneDescription')">
            <UInput v-model="formState.phone" type="tel" class="w-full" placeholder="+40 712 345 678" autocomplete="tel" />
          </UFormField>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection
        :title="$t('settings.profile.regionTitle')"
        :description="$t('settings.profile.regionDescription')"
      >
        <SettingsCard>
          <UFormField :label="$t('settings.language')">
            <USelect
              :model-value="selectedLanguage"
              :items="languageOptions"
              value-key="value"
              class="w-full"
              @update:model-value="onLanguageChange"
            />
          </UFormField>
          <UFormField :label="$t('settings.profile.timezone')" :description="$t('settings.profile.timezoneDescription')">
            <USelectMenu
              v-model="formState.timezone"
              :items="timezoneOptions"
              value-key="value"
              searchable
              class="w-full"
            />
          </UFormField>
        </SettingsCard>
      </SettingsSection>
    </UForm>

    <SettingsSection
      :title="$t('settings.nav.security')"
      :description="$t('settings.nav.descriptions.security')"
    >
      <SettingsCard rows>
        <SettingsRow
          icon="i-lucide-lock"
          :title="$t('settings.profile.securityRowTitle')"
          :description="$t('settings.profile.securityRowDescription')"
        >
          <template #badge>
            <UBadge :color="authStore.user?.mfaEnabled ? 'success' : 'warning'" variant="subtle" size="sm">
              {{ authStore.user?.mfaEnabled ? $t('settings.profile.twoFactorOn') : $t('settings.nav.mfaOff') }}
            </UBadge>
          </template>
          <UButton
            to="/settings/security"
            color="neutral"
            variant="outline"
            trailing-icon="i-lucide-chevron-right"
            :label="$t('settings.profile.openSecurity')"
          />
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>

    <SettingsSaveBar :dirty="dirty" :loading="loading" @save="form?.submit()" @discard="discard" />
  </div>
</template>
