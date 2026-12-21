<script setup lang="ts">
import type { BadgeColor } from '~/types/ui'
import type { OAuth2Client, OAuth2ClientWithSecret, ApiKeyScope } from '~/types'

definePageMeta({ middleware: ['auth', 'permissions'] })

const { t: $t } = useI18n()
useHead({ title: $t('oauth2.title') })
const { can } = usePermissions()
const store = useOAuth2ClientStore()
const toast = useToast()
const { copy } = useClipboard()

const loading = computed(() => store.loading)
const clients = computed(() => store.items)

const modalOpen = ref(false)
const secretOpen = ref(false)
const saving = ref(false)
const editingClient = ref<OAuth2Client | null>(null)
const createdSecret = ref<string | null>(null)
const createdClientId = ref<string | null>(null)

const secretRows = computed(() => [
  ...(createdClientId.value ? [{ label: $t('oauth2.clientId'), value: createdClientId.value }] : []),
  ...(createdSecret.value ? [{ label: $t('oauth2.clientSecret'), value: createdSecret.value }] : []),
])

const form = ref({
  name: '',
  description: '',
  clientType: 'confidential' as 'confidential' | 'public',
  redirectUris: [''] as string[],
  scopes: [] as string[],
  websiteUrl: '',
  logoUrl: '',
})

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

function getStatusColor(client: OAuth2Client): BadgeColor {
  if (client.revokedAt) return 'error'
  if (!client.isActive) return 'warning'
  return 'success'
}

function getStatusLabel(client: OAuth2Client): string {
  if (client.revokedAt) return $t('oauth2.revoked')
  if (!client.isActive) return $t('oauth2.inactive')
  return $t('oauth2.active')
}

const columns = [
  { accessorKey: 'name', header: $t('oauth2.name') },
  { accessorKey: 'clientId', header: $t('oauth2.clientId') },
  { accessorKey: 'clientType', header: $t('oauth2.clientType') },
  { id: 'scopes', header: $t('oauth2.scopes') },
  { id: 'status', header: $t('oauth2.status') },
  { id: 'actions', header: $t('common.actions') },
]

const clientTypeOptions = [
  { label: $t('oauth2.confidential'), value: 'confidential' },
  { label: $t('oauth2.public'), value: 'public' },
]

const canSave = computed(() => {
  if (!form.value.name.trim()) return false
  if (form.value.scopes.length === 0) return false
  if (!form.value.redirectUris.some(u => u.trim())) return false
  return true
})

function openCreate() {
  editingClient.value = null
  createdSecret.value = null
  createdClientId.value = null
  form.value = {
    name: '',
    description: '',
    clientType: 'confidential',
    redirectUris: [''],
    scopes: [],
    websiteUrl: '',
    logoUrl: '',
  }
  modalOpen.value = true
}

function openEdit(client: OAuth2Client) {
  editingClient.value = client
  createdSecret.value = null
  createdClientId.value = null
  form.value = {
    name: client.name,
    description: client.description ?? '',
    clientType: client.clientType,
    redirectUris: client.redirectUris.length > 0 ? [...client.redirectUris] : [''],
    scopes: [...client.scopes],
    websiteUrl: client.websiteUrl ?? '',
    logoUrl: client.logoUrl ?? '',
  }
  modalOpen.value = true
}

function addRedirectUri() {
  form.value.redirectUris.push('')
}

function removeRedirectUri(index: number) {
  if (form.value.redirectUris.length > 1) {
    form.value.redirectUris.splice(index, 1)
  }
}

async function onSave() {
  saving.value = true
  const redirectUris = form.value.redirectUris.filter(u => u.trim())

  if (editingClient.value) {
    const ok = await store.updateClient(editingClient.value.id, {
      name: form.value.name,
      description: form.value.description || null,
      redirectUris,
      scopes: form.value.scopes,
      websiteUrl: form.value.websiteUrl || null,
      logoUrl: form.value.logoUrl || null,
    })
    if (ok) {
      toast.add({ title: $t('oauth2.updateSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  else {
    const result = await store.createClient({
      name: form.value.name,
      description: form.value.description || null,
      clientType: form.value.clientType,
      redirectUris,
      scopes: form.value.scopes,
      websiteUrl: form.value.websiteUrl || null,
      logoUrl: form.value.logoUrl || null,
    })
    if (result) {
      createdSecret.value = (result as OAuth2ClientWithSecret).clientSecret ?? null
      createdClientId.value = result.clientId
      modalOpen.value = false
      if (createdSecret.value) {
        secretOpen.value = true
      }
      else {
        toast.add({ title: $t('oauth2.createSuccess'), color: 'success' })
      }
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  saving.value = false
}

const revokeModalOpen = ref(false)
const revokingClient = ref<OAuth2Client | null>(null)
const revoking = ref(false)

function openRevoke(client: OAuth2Client) {
  revokingClient.value = client
  revokeModalOpen.value = true
}

async function onRevoke() {
  if (!revokingClient.value) return
  revoking.value = true
  const ok = await store.revokeClient(revokingClient.value.id)
  if (ok) {
    toast.add({ title: $t('oauth2.revokeSuccess'), color: 'success' })
    revokeModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  revoking.value = false
}

const rotateModalOpen = ref(false)
const rotateTargetClient = ref<OAuth2Client | null>(null)
const rotating = ref(false)

function openRotate(client: OAuth2Client) {
  rotateTargetClient.value = client
  rotateModalOpen.value = true
}

async function onRotate() {
  if (!rotateTargetClient.value) return
  rotating.value = true
  const result = await store.rotateSecret(rotateTargetClient.value.id)
  rotating.value = false
  if (result) {
    createdSecret.value = (result as OAuth2ClientWithSecret).clientSecret ?? null
    createdClientId.value = null
    rotateModalOpen.value = false
    if (createdSecret.value) {
      secretOpen.value = true
    }
    toast.add({ title: $t('oauth2.rotateSuccess'), color: 'success' })
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
}

onMounted(() => {
  store.fetchClients()
  store.fetchAvailableScopes()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('oauth2.description')">
      <UButton
        v-if="can(P.OAUTH2_APP_MANAGE)"
        :label="$t('oauth2.createApp')"
        icon="i-lucide-plus"
        @click="openCreate"
      />
    </SettingsPageHeader>

    <SettingsTableCard>
      <UTable
        v-if="!(!loading && clients.length === 0)"
        :data="clients"
        :columns="columns"
        :loading="loading"
        :ui="settingsTableUi"
      >
        <template #clientId-cell="{ row }">
          <div class="flex items-center gap-1">
            <span class="font-mono text-xs">{{ row.original.clientId.substring(0, 20) }}...</span>
            <UButton
              icon="i-lucide-copy"
              variant="ghost"
              color="neutral"
              size="xs"
              :aria-label="$t('common.copy')"
              @click="copy(row.original.clientId); toast.add({ title: $t('oauth2.clientIdCopied'), color: 'success' })"
            />
          </div>
        </template>
        <template #clientType-cell="{ row }">
          <UBadge variant="subtle" size="sm" :color="row.original.clientType === 'confidential' ? 'primary' : 'neutral'">
            {{ row.original.clientType === 'confidential' ? $t('oauth2.confidential') : $t('oauth2.public') }}
          </UBadge>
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
        <template #status-cell="{ row }">
          <UBadge :color="getStatusColor(row.original)" variant="subtle" size="sm">
            {{ getStatusLabel(row.original) }}
          </UBadge>
        </template>
        <template #actions-cell="{ row }">
          <div v-if="can(P.OAUTH2_APP_MANAGE)" class="flex justify-end gap-1">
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
              v-if="!row.original.revokedAt && row.original.clientType === 'confidential'"
              icon="i-lucide-refresh-cw"
              variant="ghost"
              color="neutral"
              size="xs"
              :aria-label="$t('oauth2.rotateSecret')"
              @click="openRotate(row.original)"
            />
            <UButton
              v-if="!row.original.revokedAt"
              icon="i-lucide-trash-2"
              variant="ghost"
              size="xs"
              color="error"
              :aria-label="$t('oauth2.revokeTitle')"
              @click="openRevoke(row.original)"
            />
          </div>
        </template>
      </UTable>

      <UEmpty v-if="!loading && clients.length === 0" icon="i-lucide-app-window" :title="$t('oauth2.noApps')" class="py-12" />
    </SettingsTableCard>

    <SharedConfirmModal
      v-model:open="revokeModalOpen"
      :title="$t('oauth2.revokeTitle')"
      :description="$t('oauth2.revokeDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('oauth2.revokeTitle')"
      :loading="revoking"
      @confirm="onRevoke"
    />

    <SharedConfirmModal
      v-model:open="rotateModalOpen"
      :title="$t('oauth2.rotateTitle')"
      :description="$t('oauth2.rotateDescription')"
      icon="i-lucide-refresh-cw"
      color="warning"
      :confirm-label="$t('oauth2.rotateSecret')"
      :loading="rotating"
      @confirm="onRotate"
    />

    <SettingsSecretModal
      v-model:open="secretOpen"
      :title="$t('oauth2.createSuccess')"
      :secrets="secretRows"
      :warning="$t('oauth2.secretWarning')"
    />

    <SettingsFormSlideover
      v-model:open="modalOpen"
      :title="editingClient ? $t('oauth2.editApp') : $t('oauth2.createApp')"
      :loading="saving"
      :disabled="!canSave"
      @submit="onSave"
    >
      <UFormField :label="$t('oauth2.name')">
        <UInput
          v-model="form.name"
          size="xl"
          class="w-full"
          :placeholder="$t('oauth2.name')"
        />
      </UFormField>

      <UFormField :label="$t('oauth2.appDescription')">
        <UTextarea
          v-model="form.description"
          size="xl"
          class="w-full"
          :rows="2"
        />
      </UFormField>

      <UFormField v-if="!editingClient" :label="$t('oauth2.clientType')">
        <USelectMenu
          v-model="form.clientType"
          :items="clientTypeOptions"
          value-key="value"
          size="xl"
          class="w-full"
        />
      </UFormField>

      <UFormField :label="$t('oauth2.websiteUrl')">
        <UInput
          v-model="form.websiteUrl"
          size="xl"
          class="w-full"
          placeholder="https://example.com"
        />
      </UFormField>

      <UFormField :label="$t('oauth2.redirectUris')">
        <div class="space-y-2">
          <div v-for="(uri, index) in form.redirectUris" :key="index" class="flex items-center gap-2">
            <UInput
              v-model="form.redirectUris[index]"
              size="xl"
              class="flex-1"
              placeholder="https://app.example.com/callback"
            />
            <UButton
              v-if="form.redirectUris.length > 1"
              icon="i-lucide-x"
              variant="ghost"
              size="xs"
              color="error"
              :aria-label="$t('common.delete')"
              @click="removeRedirectUri(index)"
            />
          </div>
          <UButton
            icon="i-lucide-plus"
            variant="ghost"
            color="neutral"
            size="xs"
            :label="$t('oauth2.addRedirectUri')"
            @click="addRedirectUri"
          />
        </div>
      </UFormField>

      <UFormField :label="$t('oauth2.scopes')">
        <SettingsScopePicker v-model="form.scopes" :categories="scopeCategories" />
      </UFormField>
    </SettingsFormSlideover>
  </div>
</template>
