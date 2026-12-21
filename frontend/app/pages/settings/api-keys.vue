<script setup lang="ts">
import type { BadgeColor } from '~/types/ui'
import type { ApiKey, ApiKeyScope } from '~/types'

definePageMeta({ middleware: ['auth', 'permissions'] })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('apiKeys.title') })
const { can } = usePermissions()
const store = useApiKeyStore()
const toast = useToast()

const loading = computed(() => store.loading)
const keys = computed(() => store.items)

const modalOpen = ref(false)
const secretOpen = ref(false)
const saving = ref(false)
const editingKey = ref<ApiKey | null>(null)
const createdToken = ref<string | null>(null)

const rotatingKey = ref<ApiKey | null>(null)
const showMfaModal = ref(false)
const pendingMfaAction = ref<'create' | 'rotate' | null>(null)

const form = ref({
  name: '',
  scopes: [] as string[],
  expiryOption: '90days' as string,
  customExpiryDate: '',
})

// Group scopes by category for the picker
const scopeCategories = computed(() => {
  const grouped: Record<string, ApiKeyScope[]> = {}
  for (const scope of store.availableScopes) {
    const list = grouped[scope.category] ?? (grouped[scope.category] = [])
    list.push(scope)
  }
  return Object.entries(grouped).map(([key, scopes]) => ({
    key,
    label: getCategoryLabel(key),
    items: scopes.map(s => ({ value: s.value })),
  }))
})

function getCategoryLabel(category: string): string {
  const key = `apiKeys.scopeCategories.${category}` as any
  const translated = $t(key)
  return translated !== key ? translated : category
}

function getExpiresAtFromOption(option: string, customDate: string): string | null {
  const now = new Date()
  switch (option) {
    case '30days':
      return new Date(now.getTime() + 30 * 24 * 60 * 60 * 1000).toISOString()
    case '90days':
      return new Date(now.getTime() + 90 * 24 * 60 * 60 * 1000).toISOString()
    case '1year':
      return new Date(now.getTime() + 365 * 24 * 60 * 60 * 1000).toISOString()
    case 'custom':
      return customDate ? new Date(customDate).toISOString() : null
    default:
      return null
  }
}

function getStatusColor(key: ApiKey): BadgeColor {
  if (key.revokedAt) return 'error'
  if (key.expireAt && new Date(key.expireAt) < new Date()) return 'warning'
  return 'success'
}

function getStatusLabel(key: ApiKey): string {
  if (key.revokedAt) return $t('apiKeys.revoked')
  if (key.expireAt && new Date(key.expireAt) < new Date()) return $t('apiKeys.expired')
  return $t('apiKeys.active')
}

function formatDate(date: string | null): string {
  if (!date) return $t('apiKeys.never')
  return new Date(date).toLocaleDateString(intlLocale, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  })
}

const columns = [
  { accessorKey: 'name', header: $t('apiKeys.name') },
  { accessorKey: 'tokenPrefix', header: $t('apiKeys.tokenPrefix') },
  { id: 'scopes', header: $t('apiKeys.scopes') },
  { id: 'lastUsedAt', header: $t('apiKeys.lastUsedAt') },
  { id: 'expireAt', header: $t('apiKeys.expiresAt') },
  { id: 'status', header: $t('apiKeys.status') },
  { id: 'actions', header: $t('common.actions') },
]

const expiryOptions = [
  { label: $t('apiKeys.expiryOptions.30days'), value: '30days' },
  { label: $t('apiKeys.expiryOptions.90days'), value: '90days' },
  { label: $t('apiKeys.expiryOptions.1year'), value: '1year' },
  { label: $t('apiKeys.expiryOptions.custom'), value: 'custom' },
  { label: $t('apiKeys.expiryOptions.never'), value: 'never' },
]

const canSave = computed(() => {
  if (!form.value.name.trim()) return false
  if (form.value.scopes.length === 0) return false
  if (form.value.expiryOption === 'custom' && !form.value.customExpiryDate) return false
  return true
})

function openCreate() {
  editingKey.value = null
  createdToken.value = null
  form.value = { name: '', scopes: [], expiryOption: '90days', customExpiryDate: '' }
  modalOpen.value = true
}

function openEdit(key: ApiKey) {
  editingKey.value = key
  createdToken.value = null
  form.value = {
    name: key.name,
    scopes: [...key.scopes],
    expiryOption: 'never',
    customExpiryDate: '',
  }
  modalOpen.value = true
}

async function onSave() {
  if (editingKey.value) {
    // Update doesn't require MFA
    saving.value = true
    const ok = await store.updateApiKey(editingKey.value.id, {
      name: form.value.name,
      scopes: form.value.scopes,
    })
    if (ok) {
      toast.add({ title: $t('apiKeys.updateSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
    saving.value = false
  }
  else {
    // Create requires step-up MFA — check first
    try {
      const { post: apiPost } = useApi()
      const challengeResult = await apiPost<{ mfa_required: boolean }>('/v1/mfa/challenge', {})
      if (challengeResult.mfa_required) {
        pendingMfaAction.value = 'create'
        showMfaModal.value = true
        return
      }
    } catch {
      // No MFA configured, proceed
    }
    await doCreate()
  }
}

async function doCreate(verificationToken?: string) {
  saving.value = true
  const expiresAt = getExpiresAtFromOption(form.value.expiryOption, form.value.customExpiryDate)
  const result = await store.createApiKey({
    name: form.value.name,
    scopes: form.value.scopes,
    expiresAt,
  }, verificationToken)
  if (result) {
    createdToken.value = result.token ?? null
    modalOpen.value = false
    if (createdToken.value) {
      secretOpen.value = true
    }
    else {
      toast.add({ title: $t('apiKeys.createSuccess'), color: 'success' })
    }
  }
  else if (store.error) {
    if (store.error.includes('mfa_required')) {
      pendingMfaAction.value = 'create'
      showMfaModal.value = true
    } else {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  saving.value = false
}

const revokeModalOpen = ref(false)
const revokingKey = ref<ApiKey | null>(null)
const revoking = ref(false)

function openRevoke(key: ApiKey) {
  revokingKey.value = key
  revokeModalOpen.value = true
}

async function onRevoke() {
  if (!revokingKey.value) return
  revoking.value = true
  const ok = await store.revokeApiKey(revokingKey.value.id)
  if (ok) {
    toast.add({ title: $t('apiKeys.revokeSuccess'), color: 'success' })
    revokeModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  revoking.value = false
}

const rotateModalOpen = ref(false)
const rotateTargetKey = ref<ApiKey | null>(null)
const rotating = ref(false)

function openRotate(key: ApiKey) {
  rotateTargetKey.value = key
  rotateModalOpen.value = true
}

async function onRotate() {
  if (!rotateTargetKey.value) return
  // Check if step-up MFA is needed
  try {
    const { post: apiPost } = useApi()
    const challengeResult = await apiPost<{ mfa_required: boolean }>('/v1/mfa/challenge', {})
    if (challengeResult.mfa_required) {
      pendingMfaAction.value = 'rotate'
      showMfaModal.value = true
      return
    }
  } catch {
    // No MFA configured, proceed
  }
  await doRotate()
}

async function doRotate(verificationToken?: string) {
  if (!rotateTargetKey.value) return
  rotating.value = true
  rotatingKey.value = rotateTargetKey.value
  const result = await store.rotateApiKey(rotateTargetKey.value.id, verificationToken)
  rotatingKey.value = null
  rotating.value = false
  if (result) {
    createdToken.value = result.token ?? null
    rotateModalOpen.value = false
    if (createdToken.value) {
      secretOpen.value = true
    }
    toast.add({ title: $t('apiKeys.rotateSuccess'), color: 'success' })
  }
  else if (store.error) {
    if (store.error.includes('mfa_required')) {
      pendingMfaAction.value = 'rotate'
      showMfaModal.value = true
    } else {
      toast.add({ title: store.error, color: 'error' })
    }
  }
}

async function onMfaVerified(verificationToken: string) {
  if (pendingMfaAction.value === 'create') {
    await doCreate(verificationToken)
  } else if (pendingMfaAction.value === 'rotate') {
    await doRotate(verificationToken)
  }
  pendingMfaAction.value = null
}

onMounted(() => {
  store.fetchApiKeys()
  store.fetchAvailableScopes()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('settings.apiKeysDescription')">
      <UButton
        v-if="can(P.API_KEY_MANAGE)"
        :label="$t('apiKeys.createKey')"
        icon="i-lucide-plus"
        @click="openCreate"
      />
    </SettingsPageHeader>

    <SettingsTableCard>
      <UTable
        v-if="!(!loading && keys.length === 0)"
        :data="keys"
        :columns="columns"
        :loading="loading"
        :ui="settingsTableUi"
      >
        <template #tokenPrefix-cell="{ row }">
          <span class="font-mono text-sm">{{ row.original.tokenPrefix }}...</span>
        </template>
        <template #scopes-cell="{ row }">
          <div class="flex flex-wrap gap-1">
            <UBadge
              v-for="scope in row.original.scopes.slice(0, 3)"
              :key="scope"
              variant="subtle"
              size="sm"
            >
              {{ scope }}
            </UBadge>
            <UBadge
              v-if="row.original.scopes.length > 3"
              variant="subtle"
              color="neutral"
              size="sm"
            >
              +{{ row.original.scopes.length - 3 }}
            </UBadge>
          </div>
        </template>
        <template #lastUsedAt-cell="{ row }">
          {{ formatDate(row.original.lastUsedAt) }}
        </template>
        <template #expireAt-cell="{ row }">
          {{ row.original.expireAt ? formatDate(row.original.expireAt) : $t('apiKeys.noExpiry') }}
        </template>
        <template #status-cell="{ row }">
          <UBadge :color="getStatusColor(row.original)" variant="subtle" size="sm">
            {{ getStatusLabel(row.original) }}
          </UBadge>
        </template>
        <template #actions-cell="{ row }">
          <div v-if="can(P.API_KEY_MANAGE)" class="flex justify-end gap-1">
            <UButton
              v-if="!row.original.revokedAt"
              icon="i-lucide-pencil"
              variant="ghost"
              color="neutral"
              size="xs"
              :aria-label="$t('common.edit')"
              @click="openEdit(row.original)"
            />
            <UButton
              v-if="!row.original.revokedAt"
              icon="i-lucide-refresh-cw"
              variant="ghost"
              color="neutral"
              size="xs"
              :loading="rotatingKey?.id === row.original.id"
              :aria-label="$t('apiKeys.rotateKey')"
              @click="openRotate(row.original)"
            />
            <UButton
              v-if="!row.original.revokedAt"
              icon="i-lucide-trash-2"
              variant="ghost"
              size="xs"
              color="error"
              :aria-label="$t('apiKeys.revokeKey')"
              @click="openRevoke(row.original)"
            />
          </div>
        </template>
      </UTable>

      <UEmpty v-if="!loading && keys.length === 0" icon="i-lucide-key-round" :title="$t('apiKeys.noKeys')" class="py-12" />
    </SettingsTableCard>

    <SharedConfirmModal
      v-model:open="revokeModalOpen"
      :title="$t('apiKeys.revokeTitle')"
      :description="$t('apiKeys.revokeDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('apiKeys.revokeKey')"
      :loading="revoking"
      @confirm="onRevoke"
    />

    <SharedConfirmModal
      v-model:open="rotateModalOpen"
      :title="$t('apiKeys.rotateTitle')"
      :description="$t('apiKeys.rotateDescription')"
      icon="i-lucide-refresh-cw"
      color="warning"
      :confirm-label="$t('apiKeys.rotateKey')"
      :loading="rotating"
      @confirm="onRotate"
    />

    <SharedStepUpMfaModal v-model:open="showMfaModal" @verified="onMfaVerified" />

    <SettingsSecretModal
      v-model:open="secretOpen"
      :title="$t('apiKeys.createSuccess')"
      :secrets="createdToken ? [{ value: createdToken }] : []"
      :warning="$t('apiKeys.tokenWarning')"
    />

    <SettingsFormSlideover
      v-model:open="modalOpen"
      :title="editingKey ? $t('apiKeys.editKey') : $t('apiKeys.createKey')"
      :loading="saving"
      :disabled="!canSave"
      @submit="onSave"
    >
      <UFormField :label="$t('apiKeys.name')">
        <UInput
          v-model="form.name"
          size="xl"
          class="w-full"
          :placeholder="$t('apiKeys.name')"
        />
      </UFormField>

      <template v-if="!editingKey">
        <UFormField :label="$t('apiKeys.expiresAt')" :help="$t('apiKeys.expiryHelp')">
          <div class="flex flex-wrap gap-2">
            <UButton
              v-for="option in expiryOptions"
              :key="option.value"
              size="sm"
              type="button"
              color="neutral"
              :variant="form.expiryOption === option.value ? 'solid' : 'outline'"
              :aria-pressed="form.expiryOption === option.value"
              :label="option.label"
              @click="form.expiryOption = option.value"
            />
          </div>
        </UFormField>
        <UInput
          v-if="form.expiryOption === 'custom'"
          v-model="form.customExpiryDate"
          type="date"
          size="xl"
          class="w-full"
        />
        <UAlert
          v-if="form.expiryOption === 'never'"
          color="warning"
          variant="subtle"
          icon="i-lucide-triangle-alert"
          :description="$t('apiKeys.noExpiryWarning')"
        />
      </template>

      <UFormField :label="$t('apiKeys.selectScopes')">
        <SettingsScopePicker v-model="form.scopes" :categories="scopeCategories" />
      </UFormField>
    </SettingsFormSlideover>
  </div>
</template>
