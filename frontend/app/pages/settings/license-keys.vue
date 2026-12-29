<script setup lang="ts">
import type { LicenseJwt, LicenseKey } from '~/types'

definePageMeta({ middleware: ['auth', 'permissions'] })

const { t: $t } = useI18n()
useHead({ title: $t('licenseKeys.title') })
const { can } = usePermissions()
const store = useLicenseKeyStore()
const toast = useToast()

const loading = computed(() => store.loading)
const keys = computed(() => store.items)

const slideoverOpen = ref(false)
const secretOpen = ref(false)
const saving = ref(false)
const createdKey = ref<string | null>(null)
// The JWT shown in the secret modal, after a create or a fetch for an existing key.
const issuedJwt = ref<LicenseJwt | null>(null)
// Set when the key was created but the server could not sign a JWT for it.
const jwtError = ref<string | null>(null)
const jwtLoadingId = ref<string | null>(null)
const instanceName = ref('')
const expandedViolations = ref<string | null>(null)

function getStatusColor(key: LicenseKey): 'success' | 'error' | 'warning' {
  if (!key.active) return 'error'
  if (key.lastValidatedAt) {
    const hoursSince = (Date.now() - new Date(key.lastValidatedAt).getTime()) / (1000 * 60 * 60)
    if (hoursSince > 48) return 'warning'
  }
  return 'success'
}

function getStatusLabel(key: LicenseKey): string {
  if (!key.active) return $t('licenseKeys.revoked')
  if (key.lastValidatedAt) {
    const hoursSince = (Date.now() - new Date(key.lastValidatedAt).getTime()) / (1000 * 60 * 60)
    if (hoursSince > 48) return $t('licenseKeys.stale')
  }
  return $t('licenseKeys.active')
}

const { formatRelative, formatDate } = useDate()

function formatRelativeDate(date: string | null): string {
  if (!date) return $t('licenseKeys.never')
  return formatRelative(date)
}

function formatMetrics(key: LicenseKey): string {
  if (!key.instanceMetrics) return '-'
  const m = key.instanceMetrics
  return `${m.orgCount} ${$t('licenseKeys.orgs')}, ${m.userCount} ${$t('licenseKeys.users')}, ${m.companyCount} ${$t('licenseKeys.companies')}, ${m.invoicesThisMonth} ${$t('licenseKeys.invoices')}`
}

function toggleViolations(id: string) {
  expandedViolations.value = expandedViolations.value === id ? null : id
}

const columns = [
  { accessorKey: 'instanceName', header: $t('licenseKeys.instanceName') },
  { accessorKey: 'licenseKey', header: $t('licenseKeys.key') },
  { id: 'status', header: $t('licenseKeys.status') },
  { id: 'lastValidated', header: $t('licenseKeys.lastValidated') },
  { id: 'metrics', header: $t('licenseKeys.metrics') },
  { id: 'violations', header: $t('licenseKeys.violations') },
  { id: 'actions', header: $t('common.actions') },
]

function openCreate() {
  createdKey.value = null
  issuedJwt.value = null
  jwtError.value = null
  instanceName.value = ''
  slideoverOpen.value = true
}

async function onCreate() {
  saving.value = true
  const result = await store.createLicenseKey(instanceName.value.trim() || undefined)
  if (result) {
    createdKey.value = result.licenseKey ?? null
    issuedJwt.value = await store.generateLicenseJwt(result.id)
    // Without a JWT the online key is the only way in, and the server shows it only now.
    jwtError.value = issuedJwt.value ? null : store.error
    slideoverOpen.value = false
    if (issuedJwt.value || createdKey.value) {
      secretOpen.value = true
    }
    else {
      toast.add({ title: $t('licenseKeys.createSuccess'), color: 'success' })
    }
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  saving.value = false
}

async function onShowJwt(key: LicenseKey) {
  jwtLoadingId.value = key.id
  const result = await store.generateLicenseJwt(key.id)
  jwtLoadingId.value = null
  if (!result) {
    toast.add({ title: store.error ?? $t('licenseKeys.jwtError'), color: 'error' })
    return
  }
  createdKey.value = null
  jwtError.value = null
  issuedJwt.value = result
  secretOpen.value = true
}

const secretRows = computed(() => {
  if (issuedJwt.value) return [{ label: $t('licenseKeys.jwtLabel'), value: issuedJwt.value.jwt }]
  if (createdKey.value) return [{ label: $t('licenseKeys.onlineKeyLabel'), value: createdKey.value }]
  return []
})

const secretTitle = computed(() => createdKey.value ? $t('licenseKeys.createSuccess') : $t('licenseKeys.jwtTitle'))

const secretDescription = computed(() => issuedJwt.value ? $t('licenseKeys.jwtDescription') : undefined)

const secretWarning = computed(() => {
  if (issuedJwt.value) return $t('licenseKeys.jwtWarning', { date: formatDate(issuedJwt.value.expiresAt) })
  return $t('licenseKeys.tokenWarning')
})

const revokeModalOpen = ref(false)
const revokingKey = ref<LicenseKey | null>(null)
const revoking = ref(false)

function openRevoke(key: LicenseKey) {
  revokingKey.value = key
  revokeModalOpen.value = true
}

async function onRevoke() {
  if (!revokingKey.value) return
  revoking.value = true
  const ok = await store.revokeLicenseKey(revokingKey.value.id)
  if (ok) {
    toast.add({ title: $t('licenseKeys.revokeSuccess'), color: 'success' })
    revokeModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  revoking.value = false
}

onMounted(() => {
  store.fetchLicenseKeys()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('licenseKeys.description')">
      <UButton
        v-if="can(P.ORG_MANAGE_BILLING)"
        :label="$t('licenseKeys.generateKey')"
        icon="i-lucide-plus"
        @click="openCreate"
      />
    </SettingsPageHeader>

    <UAlert
      color="info"
      variant="subtle"
      icon="i-lucide-info"
      class="mb-4"
      :title="$t('licenseKeys.howToTitle')"
      :description="$t('licenseKeys.howToDescription')"
    />

    <SettingsTableCard>
      <UTable
        v-if="!(!loading && keys.length === 0)"
        :data="keys"
        :columns="columns"
        :loading="loading"
        :ui="settingsTableUi"
      >
        <template #instanceName-cell="{ row }">
          <div>
            <span class="font-medium">{{ row.original.instanceName || '-' }}</span>
            <a
              v-if="row.original.instanceUrl"
              :href="row.original.instanceUrl"
              target="_blank"
              class="block text-xs text-muted hover:text-default truncate"
            >
              {{ row.original.instanceUrl }}
            </a>
          </div>
        </template>
        <template #licenseKey-cell="{ row }">
          <span class="font-mono text-sm">{{ row.original.licenseKey }}</span>
        </template>
        <template #status-cell="{ row }">
          <UBadge :color="getStatusColor(row.original)" variant="subtle" size="sm">
            {{ getStatusLabel(row.original) }}
          </UBadge>
        </template>
        <template #lastValidated-cell="{ row }">
          <span :title="row.original.lastValidatedAt ?? undefined">
            {{ formatRelativeDate(row.original.lastValidatedAt) }}
          </span>
        </template>
        <template #metrics-cell="{ row }">
          <span class="text-sm text-muted">{{ formatMetrics(row.original) }}</span>
        </template>
        <template #violations-cell="{ row }">
          <div>
            <UBadge
              :color="(row.original.lastViolations?.length ?? 0) > 0 ? 'error' : 'neutral'"
              variant="subtle"
              size="sm"
              class="cursor-pointer"
              @click="(row.original.lastViolations?.length ?? 0) > 0 && toggleViolations(row.original.id)"
            >
              {{ (row.original.lastViolations?.length ?? 0) > 0 ? row.original.lastViolations!.length : $t('licenseKeys.noViolations') }}
            </UBadge>
            <ul
              v-if="expandedViolations === row.original.id && row.original.lastViolations?.length"
              class="mt-1 text-xs text-error space-y-0.5"
            >
              <li v-for="(v, i) in row.original.lastViolations" :key="i">
                {{ v }}
              </li>
            </ul>
          </div>
        </template>
        <template #actions-cell="{ row }">
          <div class="flex justify-end gap-1">
            <UButton
              v-if="row.original.active && can(P.ORG_MANAGE_BILLING)"
              icon="i-lucide-file-key"
              variant="ghost"
              size="xs"
              color="neutral"
              :label="$t('licenseKeys.showJwt')"
              :loading="jwtLoadingId === row.original.id"
              @click="onShowJwt(row.original)"
            />
            <UButton
              v-if="row.original.active && can(P.ORG_MANAGE_BILLING)"
              icon="i-lucide-ban"
              variant="ghost"
              size="xs"
              color="error"
              :aria-label="$t('licenseKeys.revoke')"
              @click="openRevoke(row.original)"
            />
          </div>
        </template>
      </UTable>

      <UEmpty v-if="!loading && keys.length === 0" icon="i-lucide-key-round" :title="$t('licenseKeys.noKeys')" class="py-12" />
    </SettingsTableCard>

    <SharedConfirmModal
      v-model:open="revokeModalOpen"
      :title="$t('licenseKeys.revokeTitle')"
      :description="$t('licenseKeys.revokeDescription')"
      icon="i-lucide-ban"
      color="error"
      :confirm-label="$t('licenseKeys.revoke')"
      :loading="revoking"
      @confirm="onRevoke"
    />

    <SettingsFormSlideover
      v-model:open="slideoverOpen"
      :title="$t('licenseKeys.generateKey')"
      :submit-label="$t('licenseKeys.generateKey')"
      :loading="saving"
      @submit="onCreate"
    >
      <UFormField :label="$t('licenseKeys.instanceName')">
        <UInput
          v-model="instanceName"
          size="xl"
          class="w-full"
          :placeholder="$t('licenseKeys.instanceNamePlaceholder')"
        />
      </UFormField>
    </SettingsFormSlideover>

    <SettingsSecretModal
      v-model:open="secretOpen"
      :title="secretTitle"
      :description="secretDescription"
      :secrets="secretRows"
      :warning="secretWarning"
    >
      <UAlert
        v-if="jwtError"
        color="error"
        variant="subtle"
        icon="i-lucide-circle-alert"
        :title="$t('licenseKeys.jwtError')"
        :description="`${jwtError} ${$t('licenseKeys.jwtFallback')}`"
      />
      <div class="space-y-2 text-[13px] text-muted">
        <p class="font-semibold text-highlighted">{{ $t('licenseKeys.usageTitle') }}</p>
        <ol class="list-decimal space-y-2 pl-5">
          <li>
            {{ $t('licenseKeys.usageEnv') }}
            <code class="mt-1 block rounded bg-elevated px-2 py-1 font-mono text-xs">LICENSE_KEY=...</code>
          </li>
          <li>
            {{ $t('licenseKeys.usageRestart') }}
            <code class="mt-1 block rounded bg-elevated px-2 py-1 font-mono text-xs">docker compose up -d backend</code>
          </li>
          <li>
            {{ $t('licenseKeys.usageSync') }}
            <code class="mt-1 block break-all rounded bg-elevated px-2 py-1 font-mono text-xs">docker compose exec -T backend php bin/console app:license:sync</code>
          </li>
        </ol>
        <p>{{ issuedJwt ? $t('licenseKeys.usageJwtNote') : $t('licenseKeys.usageOnlineNote') }}</p>
      </div>
    </SettingsSecretModal>
  </div>
</template>
