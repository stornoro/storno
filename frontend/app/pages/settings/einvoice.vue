<script setup lang="ts">
import type { SelectOption } from '~/types/ui'
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('einvoiceConfig.title') })
const store = useEInvoiceConfigStore()
const companyStore = useCompanyStore()
const toast = useToast()

const companyId = computed(() => companyStore.currentCompanyId)
const companyCountry = computed(() => companyStore.currentCompany?.country || '')

const loading = computed(() => store.loading)
const configs = computed(() => store.configs)
const providers = computed(() => store.providers)

const editing = ref(false)
const saving = ref(false)
const testing = ref(false)
const testResult = ref<{ success: boolean, error?: string } | null>(null)
const deleteConfirmOpen = ref(false)
const deleteProvider = ref<string | null>(null)
const deleting = ref(false)

// Form state
const form = ref({
  provider: null as string | null,
  enabled: true,
  // XRechnung / Factur-X
  clientId: '',
  clientSecret: '',
  // SDI
  sdiMode: 'intermediary' as 'direct' | 'intermediary',
  certPassword: '',
  apiEndpoint: '',
  apiKey: '',
  // KSeF
  authToken: '',
  nip: '',
  // Factur-X
  siret: '',
})

const editingExisting = ref(false)

const providerFields: Record<string, { key: string, label: string, type: string }[]> = {
  xrechnung: [
    { key: 'clientId', label: 'einvoiceConfig.fields.clientId', type: 'text' },
    { key: 'clientSecret', label: 'einvoiceConfig.fields.clientSecret', type: 'password' },
  ],
  ksef: [
    { key: 'authToken', label: 'einvoiceConfig.fields.authToken', type: 'password' },
    { key: 'nip', label: 'einvoiceConfig.fields.nip', type: 'text' },
  ],
  facturx: [
    { key: 'clientId', label: 'einvoiceConfig.fields.clientId', type: 'text' },
    { key: 'clientSecret', label: 'einvoiceConfig.fields.clientSecret', type: 'password' },
    { key: 'siret', label: 'einvoiceConfig.fields.siret', type: 'text' },
  ],
}

const providerOptions = computed<SelectOption[]>(() =>
  providers.value.map(p => ({
    label: p.label,
    value: p.value,
    suffix: p.country === companyCountry.value ? $t('einvoiceConfig.recommended') : undefined,
  })),
)

const isAnaf = computed(() => form.value.provider === 'anaf')

const currentFields = computed(() => {
  if (!form.value.provider || isAnaf.value) return []
  if (form.value.provider === 'sdi') return [] // Handled separately
  return providerFields[form.value.provider] || []
})

const canSave = computed(() => {
  if (!form.value.provider || isAnaf.value) return false
  if (form.value.provider === 'sdi') {
    if (form.value.sdiMode === 'direct') {
      return editingExisting.value || !!form.value.certPassword.trim()
    }
    return (editingExisting.value || !!form.value.apiKey.trim()) && !!form.value.apiEndpoint.trim()
  }
  const fields = providerFields[form.value.provider] || []
  return fields.every(f => {
    if (f.type === 'password' && editingExisting.value) return true // OK to leave empty
    return !!(form.value as any)[f.key]?.trim()
  })
})

function getProviderLabel(providerValue: string): string {
  return providers.value.find(p => p.value === providerValue)?.label || providerValue
}

function startAdd() {
  form.value = {
    provider: null, enabled: true,
    clientId: '', clientSecret: '',
    sdiMode: 'intermediary', certPassword: '', apiEndpoint: '', apiKey: '',
    authToken: '', nip: '', siret: '',
  }
  editingExisting.value = false
  testResult.value = null
  editing.value = true
}

function startEdit(cfg: any) {
  form.value = {
    provider: cfg.provider,
    enabled: cfg.enabled,
    clientId: '', clientSecret: '',
    sdiMode: cfg.maskedConfig?.apiEndpoint ? 'intermediary' : 'direct',
    certPassword: '', apiEndpoint: '', apiKey: '',
    authToken: '', nip: '', siret: '',
  }
  editingExisting.value = true
  testResult.value = null
  editing.value = true
}

function cancelEdit() {
  editing.value = false
  testResult.value = null
}

function buildConfigPayload(): Record<string, any> {
  const provider = form.value.provider!
  const config: Record<string, any> = {}

  if (provider === 'xrechnung') {
    if (form.value.clientId) config.clientId = form.value.clientId
    if (form.value.clientSecret) config.clientSecret = form.value.clientSecret
  }
  else if (provider === 'sdi') {
    if (form.value.sdiMode === 'direct') {
      if (form.value.certPassword) config.certPassword = form.value.certPassword
    }
    else {
      if (form.value.apiEndpoint) config.apiEndpoint = form.value.apiEndpoint
      if (form.value.apiKey) config.apiKey = form.value.apiKey
    }
  }
  else if (provider === 'ksef') {
    if (form.value.authToken) config.authToken = form.value.authToken
    if (form.value.nip) config.nip = form.value.nip
  }
  else if (provider === 'facturx') {
    if (form.value.clientId) config.clientId = form.value.clientId
    if (form.value.clientSecret) config.clientSecret = form.value.clientSecret
    if (form.value.siret) config.siret = form.value.siret
  }

  return config
}

async function onTest() {
  if (!companyId.value) return
  testing.value = true
  testResult.value = null

  const config = buildConfigPayload()
  testResult.value = await store.testConnection(companyId.value, {
    provider: form.value.provider,
    config,
  })
  testing.value = false
}

async function onSave() {
  if (!companyId.value) return
  saving.value = true

  const config = buildConfigPayload()
  const ok = await store.saveConfig(companyId.value, {
    provider: form.value.provider,
    enabled: form.value.enabled,
    config,
  })

  if (ok) {
    toast.add({ title: $t('einvoiceConfig.saveSuccess'), color: 'success' })
    editing.value = false
  }
  else {
    toast.add({ title: $t('einvoiceConfig.saveError'), color: 'error' })
  }
  saving.value = false
}

function confirmDelete(provider: string) {
  deleteProvider.value = provider
  deleteConfirmOpen.value = true
}

async function onDelete() {
  if (!companyId.value || !deleteProvider.value) return
  deleting.value = true
  const ok = await store.deleteConfig(companyId.value, deleteProvider.value)
  if (ok) {
    toast.add({ title: $t('einvoiceConfig.deleteSuccess'), color: 'success' })
    deleteConfirmOpen.value = false
    deleteProvider.value = null
  }
  deleting.value = false
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '-'
  return new Date(dateStr).toLocaleString(intlLocale)
}

onMounted(() => {
  if (companyId.value) {
    store.fetchConfigs(companyId.value)
  }
  store.fetchProviders()
})

watch(companyId, (id) => {
  if (id) store.fetchConfigs(id)
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('einvoiceConfig.description')">
      <UButton v-if="configs.length > 0" :label="$t('einvoiceConfig.addProvider')" icon="i-lucide-plus" @click="startAdd" />
    </SettingsPageHeader>

    <SettingsCard v-if="configs.length > 0" rows>
      <SettingsRow v-for="cfg in configs" :key="cfg.provider" :title="getProviderLabel(cfg.provider)">
        <template #badge>
          <UBadge :color="cfg.enabled ? 'success' : 'neutral'" variant="subtle" size="sm">
            {{ cfg.enabled ? $t('einvoiceConfig.enabled') : $t('einvoiceConfig.disabled') }}
          </UBadge>
        </template>
        <template #description>
          <p v-if="Object.keys(cfg.maskedConfig || {}).length" class="break-all font-mono text-[13px] text-muted">
            <span v-for="(value, key, idx) in cfg.maskedConfig" :key="key">
              <span v-if="idx > 0" aria-hidden="true"> · </span>{{ key }}: {{ value }}
            </span>
          </p>
          <p class="text-xs text-muted">{{ $t('einvoiceConfig.lastUpdated') }}: {{ formatDate(cfg.updatedAt) }}</p>
        </template>
        <UButton icon="i-lucide-pencil" variant="ghost" color="neutral" size="xs" :aria-label="$t('common.edit')" @click="startEdit(cfg)" />
        <UButton icon="i-lucide-trash-2" variant="ghost" color="error" size="xs" :aria-label="$t('common.delete')" @click="confirmDelete(cfg.provider)" />
      </SettingsRow>
    </SettingsCard>

    <UEmpty v-else-if="!loading"
      icon="i-lucide-file-check"
      :title="$t('einvoiceConfig.noConfigs')"
      :description="$t('einvoiceConfig.noConfigsDescription')"
      class="py-12"
    >
      <template #actions>
        <UButton :label="$t('einvoiceConfig.addProvider')" icon="i-lucide-plus" @click="startAdd" />
      </template>
    </UEmpty>

    <SettingsFormSlideover
      v-model:open="editing"
      :title="editingExisting ? $t('einvoiceConfig.editTitle') : $t('einvoiceConfig.addProvider')"
      :loading="saving"
      :disabled="!canSave"
      @submit="onSave"
    >
      <UFormField :label="$t('einvoiceConfig.provider')">
        <USelectMenu
          v-model="form.provider"
          :items="providerOptions"
          value-key="value"
          :placeholder="$t('einvoiceConfig.selectProvider')"
          :disabled="editingExisting"
          size="xl"
          class="w-full"
        />
      </UFormField>

      <div v-if="isAnaf" class="rounded-lg bg-primary/10 p-4 text-primary">
        <div class="flex items-start gap-2">
          <UIcon name="i-lucide-info" class="mt-0.5 size-5 shrink-0" />
          <div>
            <p class="font-medium">{{ $t('einvoiceConfig.anafInfo') }}</p>
            <p class="mt-1 text-sm">{{ $t('einvoiceConfig.anafDescription') }}</p>
          </div>
        </div>
      </div>

      <template v-if="form.provider && !isAnaf">
        <UFormField v-if="form.provider === 'sdi'" :label="$t('einvoiceConfig.fields.sdiMode')">
          <USelectMenu
            v-model="form.sdiMode"
            :items="[
              { label: $t('einvoiceConfig.fields.sdiDirect'), value: 'direct' },
              { label: $t('einvoiceConfig.fields.sdiIntermediary'), value: 'intermediary' },
            ]"
            value-key="value"
            size="xl"
            class="w-full"
          />
        </UFormField>

        <template v-if="form.provider === 'sdi' && form.sdiMode === 'direct'">
          <UFormField :label="$t('einvoiceConfig.fields.certPassword')">
            <UInput
              v-model="form.certPassword"
              type="password"
              size="xl"
              class="w-full"
              :placeholder="editingExisting ? $t('einvoiceConfig.credentialsUnchanged') : ''"
            />
          </UFormField>
        </template>

        <template v-if="form.provider === 'sdi' && form.sdiMode === 'intermediary'">
          <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <UFormField :label="$t('einvoiceConfig.fields.apiEndpoint')">
              <UInput v-model="form.apiEndpoint" type="url" placeholder="https://api.provider.com" size="xl" class="w-full" />
            </UFormField>
            <UFormField :label="$t('einvoiceConfig.fields.apiKey')">
              <UInput
                v-model="form.apiKey"
                type="password"
                size="xl"
                class="w-full"
                :placeholder="editingExisting ? $t('einvoiceConfig.credentialsUnchanged') : ''"
              />
            </UFormField>
          </div>
        </template>

        <div v-if="form.provider !== 'sdi'" class="grid grid-cols-1 gap-4 sm:grid-cols-2">
          <UFormField v-for="field in currentFields" :key="field.key" :label="$t(field.label)">
            <UInput
              v-model="(form as any)[field.key]"
              :type="field.type"
              size="xl"
              class="w-full"
              :placeholder="field.type === 'password' && editingExisting ? $t('einvoiceConfig.credentialsUnchanged') : ''"
            />
          </UFormField>
        </div>

        <SettingsCard rows>
          <SettingsRow :title="$t('einvoiceConfig.enabledToggle')">
            <USwitch v-model="form.enabled" size="sm" />
          </SettingsRow>
        </SettingsCard>

        <div
          v-if="testResult"
          class="rounded-lg p-3 text-sm"
          :class="testResult.success ? 'bg-success/10 text-success' : 'bg-error/10 text-error'"
        >
          <div class="flex items-center gap-2">
            <UIcon :name="testResult.success ? 'i-lucide-check-circle' : 'i-lucide-x-circle'" class="size-4 shrink-0" />
            <span>{{ testResult.success ? $t('einvoiceConfig.testSuccess') : (testResult.error || $t('einvoiceConfig.testError')) }}</span>
          </div>
        </div>
      </template>

      <template #footer-start>
        <UButton
          v-if="!isAnaf"
          :label="$t('einvoiceConfig.testConnection')"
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
      :title="$t('einvoiceConfig.deleteConfirmTitle')"
      :description="$t('einvoiceConfig.deleteConfirm')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deleting"
      @confirm="onDelete"
    />
  </div>
</template>
