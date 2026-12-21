<script setup lang="ts">
import type { SelectOption } from '~/types/ui'
import type { StorageProvider } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('storageConfig.title') })
const store = useStorageConfigStore()
const toast = useToast()

const loading = computed(() => store.loading)
const config = computed(() => store.config)
const providers = computed(() => store.providers)

const editing = ref(false)
const saving = ref(false)
const testing = ref(false)
const testResult = ref<{ success: boolean, error?: string } | null>(null)
const deleteConfirmOpen = ref(false)
const deleting = ref(false)

const form = ref({
  provider: null as string | null,
  accessKeyId: '',
  secretAccessKey: '',
  accountId: '',
  bucket: '',
  region: '',
  endpoint: '',
  prefix: 'documents',
  forcePathStyle: false,
  isActive: true,
})

const providerOptions = computed<SelectOption[]>(() =>
  providers.value.map(p => ({ label: p.name, value: p.value })),
)

const selectedProvider = computed<StorageProvider | null>(() => {
  if (!form.value.provider) return null
  return providers.value.find(p => p.value === form.value.provider) ?? null
})

const providerFields = computed(() => {
  if (!selectedProvider.value) return []
  return selectedProvider.value.fields.filter(f => f.key !== 'bucket' && f.key !== 'region' && f.key !== 'endpoint')
})

const showRegion = computed(() => selectedProvider.value?.supportsRegion ?? false)
const showEndpoint = computed(() => selectedProvider.value?.supportsEndpoint ?? false)
const needsAccountId = computed(() =>
  selectedProvider.value?.fields.some(f => f.key === 'accountId') ?? false,
)

const canSave = computed(() => {
  if (!form.value.provider) return false
  if (!form.value.bucket.trim()) return false
  if (!config.value && (!form.value.accessKeyId.trim() || !form.value.secretAccessKey.trim())) return false
  if (needsAccountId.value && !form.value.accountId.trim()) return false
  if (showRegion.value && !form.value.region.trim() && form.value.provider !== 'minio') return false
  if (showEndpoint.value && !form.value.endpoint.trim()) return false
  return true
})

const providerName = computed(() => {
  if (!config.value) return ''
  const p = providers.value.find(p => p.value === config.value!.provider)
  return p?.name ?? config.value.provider
})

function startEdit() {
  if (config.value) {
    form.value = {
      provider: config.value.provider,
      accessKeyId: '',
      secretAccessKey: '',
      accountId: '',
      bucket: config.value.bucket,
      region: config.value.region ?? '',
      endpoint: config.value.endpoint ?? '',
      prefix: config.value.prefix ?? 'documents',
      forcePathStyle: config.value.forcePathStyle,
      isActive: config.value.isActive,
    }
  }
  else {
    form.value = {
      provider: null,
      accessKeyId: '',
      secretAccessKey: '',
      accountId: '',
      bucket: '',
      region: '',
      endpoint: '',
      prefix: 'documents',
      forcePathStyle: false,
      isActive: true,
    }
  }
  testResult.value = null
  editing.value = true
}

function cancelEdit() {
  editing.value = false
  testResult.value = null
}

async function onTest() {
  testing.value = true
  testResult.value = null

  const payload: Record<string, any> = {
    provider: form.value.provider,
    bucket: form.value.bucket,
    region: form.value.region || undefined,
    endpoint: form.value.endpoint || undefined,
    forcePathStyle: form.value.forcePathStyle,
  }
  if (form.value.accessKeyId) payload.accessKeyId = form.value.accessKeyId
  if (form.value.secretAccessKey) payload.secretAccessKey = form.value.secretAccessKey
  if (form.value.accountId) payload.accountId = form.value.accountId

  testResult.value = await store.testConnection(payload)
  testing.value = false
}

async function onSave() {
  saving.value = true

  const payload: Record<string, any> = {
    provider: form.value.provider,
    bucket: form.value.bucket,
    region: form.value.region || null,
    endpoint: form.value.endpoint || null,
    prefix: form.value.prefix || 'documents',
    forcePathStyle: form.value.forcePathStyle,
    isActive: form.value.isActive,
  }
  if (form.value.accessKeyId) payload.accessKeyId = form.value.accessKeyId
  if (form.value.secretAccessKey) payload.secretAccessKey = form.value.secretAccessKey
  if (form.value.accountId) payload.accountId = form.value.accountId

  const ok = await store.saveConfig(payload)
  if (ok) {
    toast.add({ title: $t('storageConfig.saveSuccess'), color: 'success' })
    editing.value = false
  }
  else {
    toast.add({ title: $t('storageConfig.saveError'), color: 'error' })
  }
  saving.value = false
}

async function onDelete() {
  deleting.value = true
  const ok = await store.deleteConfig()
  if (ok) {
    toast.add({ title: $t('storageConfig.deleteSuccess'), color: 'success' })
    deleteConfirmOpen.value = false
  }
  deleting.value = false
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '-'
  return new Date(dateStr).toLocaleString(intlLocale)
}

watch(() => form.value.provider, (newProvider) => {
  if (newProvider && !config.value) {
    const provider = providers.value.find(p => p.value === newProvider)
    if (provider) {
      form.value.forcePathStyle = provider.defaultForcePathStyle
    }
  }
})

onMounted(() => {
  store.fetchConfig()
  store.fetchProviders()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('storageConfig.description')" />

    <div
      v-if="config"
      class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-success/30 bg-success/5 px-4 py-3.5"
    >
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-success/10 text-success">
          <UIcon name="i-lucide-hard-drive" class="size-5" />
        </span>
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2 text-sm font-semibold text-highlighted">
            {{ providerName }}
            <UBadge :color="config.isActive ? 'success' : 'neutral'" variant="subtle" size="sm">
              {{ config.isActive ? $t('storageConfig.active') : $t('storageConfig.inactive') }}
            </UBadge>
          </div>
          <p class="truncate text-[13px] text-muted">
            <span class="font-mono">{{ config.bucket }}</span>
            <span aria-hidden="true"> · </span>{{ $t('storageConfig.lastTested') }}: {{ formatDate(config.lastTestedAt) }}
          </p>
        </div>
      </div>
      <div class="flex gap-2">
        <UButton :label="$t('common.edit')" color="neutral" variant="outline" icon="i-lucide-pencil" @click="startEdit" />
        <UButton :label="$t('common.delete')" color="error" variant="outline" icon="i-lucide-trash-2" @click="deleteConfirmOpen = true" />
      </div>
    </div>

    <UEmpty v-else-if="!loading"
      icon="i-lucide-hard-drive"
      :title="$t('storageConfig.noConfig')"
      :description="$t('storageConfig.noConfigDescription')"
      class="py-12"
    >
      <template #actions>
        <UButton :label="$t('storageConfig.configure')" icon="i-lucide-plus" @click="startEdit" />
      </template>
    </UEmpty>

    <SettingsSection
      v-if="config"
      class="mt-7 border-t-0"
      :title="$t('storageConfig.sectionDetails')"
      :description="$t('storageConfig.sectionDetailsHint')"
    >
      <SettingsCard rows>
        <SettingsRow :title="$t('storageConfig.provider')">
          <span class="text-sm text-default">{{ providerName }}</span>
        </SettingsRow>
        <SettingsRow :title="$t('storageConfig.bucket')">
          <span class="font-mono text-sm text-default">{{ config.bucket }}</span>
        </SettingsRow>
        <SettingsRow v-if="config.region" :title="$t('storageConfig.region')">
          <span class="font-mono text-sm text-default">{{ config.region }}</span>
        </SettingsRow>
        <SettingsRow v-if="config.endpoint" :title="$t('storageConfig.endpoint')">
          <span class="break-all font-mono text-sm text-default">{{ config.endpoint }}</span>
        </SettingsRow>
        <SettingsRow :title="$t('storageConfig.prefix')">
          <span class="font-mono text-sm text-default">{{ config.prefix || '-' }}</span>
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>

    <SettingsFormSlideover
      v-model:open="editing"
      :title="config ? $t('storageConfig.editTitle') : $t('storageConfig.configure')"
      :loading="saving"
      :disabled="!canSave"
      @submit="onSave"
    >
      <UFormField :label="$t('storageConfig.provider')">
        <USelectMenu
          v-model="form.provider"
          :items="providerOptions"
          value-key="value"
          :placeholder="$t('storageConfig.selectProvider')"
          size="xl"
          class="w-full"
        />
      </UFormField>

      <template v-if="form.provider">
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <UFormField :label="$t('storageConfig.accessKeyId')">
            <UInput
              v-model="form.accessKeyId"
              size="xl"
              class="w-full"
              :placeholder="config ? $t('storageConfig.credentialsUnchanged') : ''"
            />
          </UFormField>
          <UFormField :label="$t('storageConfig.secretAccessKey')">
            <UInput
              v-model="form.secretAccessKey"
              type="password"
              size="xl"
              class="w-full"
              :placeholder="config ? $t('storageConfig.credentialsUnchanged') : ''"
            />
          </UFormField>
        </div>

        <UFormField v-if="needsAccountId" :label="$t('storageConfig.accountId')">
          <UInput v-model="form.accountId" size="xl" class="w-full" />
        </UFormField>

        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <UFormField :label="$t('storageConfig.bucket')">
            <UInput v-model="form.bucket" size="xl" class="w-full" />
          </UFormField>
          <UFormField v-if="showRegion" :label="$t('storageConfig.region')">
            <UInput v-model="form.region" placeholder="us-east-1" size="xl" class="w-full" />
          </UFormField>
        </div>

        <UFormField v-if="showEndpoint" :label="$t('storageConfig.endpoint')">
          <UInput v-model="form.endpoint" placeholder="https://minio.example.com" size="xl" class="w-full" />
        </UFormField>

        <UFormField :label="$t('storageConfig.prefix')">
          <UInput v-model="form.prefix" placeholder="documents" size="xl" class="w-full" />
        </UFormField>

        <SettingsCard rows>
          <SettingsRow :title="$t('storageConfig.forcePathStyle')">
            <USwitch v-model="form.forcePathStyle" size="sm" />
          </SettingsRow>
          <SettingsRow :title="$t('storageConfig.activeToggle')">
            <USwitch v-model="form.isActive" size="sm" />
          </SettingsRow>
        </SettingsCard>

        <div
          v-if="testResult"
          class="rounded-lg p-3 text-sm"
          :class="testResult.success ? 'bg-success/10 text-success' : 'bg-error/10 text-error'"
        >
          <div class="flex items-center gap-2">
            <UIcon :name="testResult.success ? 'i-lucide-check-circle' : 'i-lucide-x-circle'" class="size-4 shrink-0" />
            <span>{{ testResult.success ? $t('storageConfig.testSuccess') : (testResult.error || $t('storageConfig.testError')) }}</span>
          </div>
        </div>

        <div class="rounded-lg bg-warning/10 p-3 text-sm text-warning">
          <div class="flex items-start gap-2">
            <UIcon name="i-lucide-info" class="mt-0.5 size-4 shrink-0" />
            <span>{{ $t('storageConfig.migrationWarning') }}</span>
          </div>
        </div>
      </template>

      <template #footer-start>
        <UButton
          :label="$t('storageConfig.testConnection')"
          color="neutral"
          variant="outline"
          :loading="testing"
          :disabled="!canSave"
          icon="i-lucide-plug"
          @click="onTest"
        />
      </template>
    </SettingsFormSlideover>

    <SharedConfirmModal
      v-model:open="deleteConfirmOpen"
      :title="$t('storageConfig.deleteConfirmTitle')"
      :description="$t('storageConfig.deleteConfirm')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deleting"
      @confirm="onDelete"
    />
  </div>
</template>
