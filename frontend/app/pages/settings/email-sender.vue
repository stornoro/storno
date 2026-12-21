<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('emailSender.title') })

const { get, put, del, post } = useApi()
const toast = useToast()

interface MailerData {
  id: string
  enabled: boolean
  host: string
  port: number
  encryption: 'none' | 'tls' | 'ssl'
  username: string | null
  fromAddress: string
  fromName: string | null
  hasPassword: boolean
  lastTestedAt: string | null
}

const entitled = ref(false)
const loading = ref(true)
const saving = ref(false)
const testing = ref(false)
const hasConfig = ref(false)
const hasPassword = ref(false)
const lastTestedAt = ref<string | null>(null)

const form = reactive({
  enabled: false,
  host: '',
  port: 587,
  encryption: 'tls' as 'none' | 'tls' | 'ssl',
  username: '' as string,
  password: '' as string,
  fromAddress: '',
  fromName: '' as string,
})

const encryptionOptions = [
  { label: 'STARTTLS (587)', value: 'tls' },
  { label: 'SSL/TLS (465)', value: 'ssl' },
  { label: $t('emailSender.encryptionNone'), value: 'none' },
]

const snapshot = ref('')
const dirty = computed(() => !loading.value && entitled.value && JSON.stringify(form) !== snapshot.value)

function discard() {
  Object.assign(form, JSON.parse(snapshot.value))
}

async function load() {
  loading.value = true
  try {
    const res = await get<{ entitled: boolean, data: MailerData | null }>('/v1/mailer-config')
    entitled.value = res.entitled
    const d = res.data
    hasConfig.value = !!d
    if (d) {
      form.enabled = d.enabled
      form.host = d.host
      form.port = d.port
      form.encryption = d.encryption
      form.username = d.username ?? ''
      form.fromAddress = d.fromAddress
      form.fromName = d.fromName ?? ''
      hasPassword.value = d.hasPassword
      lastTestedAt.value = d.lastTestedAt
    }
    snapshot.value = JSON.stringify(form)
  }
  catch {
    toast.add({ title: $t('common.error'), color: 'error' })
  }
  finally {
    loading.value = false
  }
}

function payload() {
  const body: Record<string, unknown> = {
    enabled: form.enabled,
    host: form.host,
    port: form.port,
    encryption: form.encryption,
    username: form.username,
    fromAddress: form.fromAddress,
    fromName: form.fromName,
  }
  if (form.password) body.password = form.password
  return body
}

async function save() {
  saving.value = true
  try {
    await put('/v1/mailer-config', payload())
    form.password = ''
    await load()
    toast.add({ title: $t('emailSender.saved'), color: 'success' })
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('common.error'), color: 'error' })
  }
  finally {
    saving.value = false
  }
}

async function test() {
  testing.value = true
  try {
    const res = await post<{ success: boolean, message?: string, error?: string }>('/v1/mailer-config/test', payload())
    if (res.success) {
      toast.add({ title: res.message ?? $t('emailSender.testOk'), color: 'success' })
      await load()
    }
    else {
      toast.add({ title: res.error ?? $t('emailSender.testFailed'), color: 'error' })
    }
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('emailSender.testFailed'), color: 'error' })
  }
  finally {
    testing.value = false
  }
}

const deleteOpen = ref(false)
const deleting = ref(false)

async function remove() {
  deleting.value = true
  try {
    await del('/v1/mailer-config')
    hasConfig.value = false
    Object.assign(form, { enabled: false, host: '', port: 587, encryption: 'tls', username: '', password: '', fromAddress: '', fromName: '' })
    hasPassword.value = false
    lastTestedAt.value = null
    snapshot.value = JSON.stringify(form)
    deleteOpen.value = false
    toast.add({ title: $t('emailSender.deleted'), color: 'success' })
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('common.error'), color: 'error' })
  }
  finally {
    deleting.value = false
  }
}

onMounted(load)
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('emailSender.description')">
      <UButton
        v-if="hasConfig"
        color="error"
        variant="outline"
        icon="i-lucide-trash-2"
        :label="$t('common.delete')"
        @click="deleteOpen = true"
      />
    </SettingsPageHeader>

    <SettingsCard v-if="!loading && !entitled">
      <div class="flex items-start gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-elevated text-muted">
          <UIcon name="i-lucide-lock" class="size-5" />
        </span>
        <div>
          <p class="text-sm font-semibold text-highlighted">{{ $t('emailSender.businessOnly') }}</p>
          <p class="text-sm text-muted">{{ $t('emailSender.businessOnlyHint') }}</p>
          <UButton class="mt-3" to="/settings/billing" :label="$t('emailSender.upgradeCta')" />
        </div>
      </div>
    </SettingsCard>

    <template v-else-if="!loading">
      <SettingsSection :title="$t('emailSender.sectionSender')" :description="$t('emailSender.sectionSenderHint')">
        <SettingsCard rows>
          <SettingsRow :title="$t('emailSender.enabled')" :description="$t('emailSender.enabledHint')">
            <USwitch v-model="form.enabled" />
          </SettingsRow>
        </SettingsCard>
        <SettingsCard>
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <UFormField :label="$t('emailSender.fromAddress')" :description="$t('emailSender.fromAddressHint')">
              <UInput v-model="form.fromAddress" type="email" placeholder="facturi@example.com" size="xl" class="w-full" />
            </UFormField>
            <UFormField :label="$t('emailSender.fromName')">
              <UInput v-model="form.fromName" size="xl" class="w-full" />
            </UFormField>
          </div>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection :title="$t('emailSender.sectionSmtp')" :description="$t('emailSender.sectionSmtpHint')">
        <SettingsCard>
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <UFormField :label="$t('emailSender.host')">
              <UInput v-model="form.host" placeholder="smtp.example.com" size="xl" class="w-full" />
            </UFormField>
            <UFormField :label="$t('emailSender.port')">
              <UInput v-model.number="form.port" type="number" size="xl" class="w-full" />
            </UFormField>
          </div>
          <UFormField :label="$t('emailSender.encryption')">
            <USelect v-model="form.encryption" :items="encryptionOptions" size="xl" class="w-full sm:w-64" />
          </UFormField>
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <UFormField :label="$t('emailSender.username')">
              <UInput v-model="form.username" autocomplete="off" size="xl" class="w-full" />
            </UFormField>
            <UFormField :label="$t('emailSender.password')" :description="hasPassword ? $t('emailSender.passwordSet') : undefined">
              <UInput v-model="form.password" type="password" autocomplete="new-password" :placeholder="hasPassword ? '••••••••' : ''" size="xl" class="w-full" />
            </UFormField>
          </div>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection :title="$t('emailSender.sectionTest')" :description="$t('emailSender.sectionTestHint')">
        <SettingsCard rows>
          <SettingsRow
            :title="$t('emailSender.lastTested')"
            :description="lastTestedAt ? new Date(lastTestedAt).toLocaleString() : $t('emailSender.neverTested')"
            icon="i-lucide-mail-check"
          >
            <UButton
              :loading="testing"
              color="neutral"
              variant="outline"
              icon="i-lucide-send"
              :label="$t('emailSender.sendTest')"
              @click="test"
            />
          </SettingsRow>
        </SettingsCard>
      </SettingsSection>

      <SettingsSaveBar :dirty="dirty" :loading="saving" @save="save" @discard="discard" />
    </template>

    <SharedConfirmModal
      v-model:open="deleteOpen"
      :title="$t('emailSender.deleteTitle')"
      :description="$t('emailSender.deleteDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deleting"
      @confirm="remove"
    />
  </div>
</template>
