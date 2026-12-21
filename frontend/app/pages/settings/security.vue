<script setup lang="ts">
import { z } from 'zod'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const { formatDate } = useDate()
useHead({ title: $t('settings.nav.security') })
const authStore = useAuthStore()
const passkeyComposable = usePasskey()
const mfa = useMfa()
const toast = useToast()

const loading = ref(false)
const deleteModalOpen = ref(false)
const deletePassword = ref('')
const deleting = ref(false)
const deleteStepUpOpen = ref(false)
const passwordStepUpOpen = ref(false)
const passwordVerificationToken = ref<string | null>(null)

const userHasPassword = computed(() => authStore.user?.hasPassword !== false)
const passwordLocked = computed(() => authStore.user?.passwordLocked === true)
const registeringPasskey = ref(false)
const passkeys = ref<any[]>([])
const deletePasskeyModalOpen = ref(false)
const passkeyToDelete = ref<string | null>(null)
const passkeyNameModalOpen = ref(false)

const passkeySupported = computed(() => passkeyComposable.isSupported.value)

// MFA state
const mfaSetupModalOpen = ref(false)
const mfaBackupCodesModalOpen = ref(false)
const mfaBackupCodes = ref<string[]>([])
const mfaStatus = ref<{ totpEnabled: boolean; backupCodesRemaining: number; passkeysCount: number } | null>(null)
const mfaDisablePassword = ref('')
const mfaDisableModalOpen = ref(false)
const mfaDisabling = ref(false)
const mfaRegenerateModalOpen = ref(false)
const mfaRegeneratePassword = ref('')
const mfaRegenerating = ref(false)

// A password typed for one confirmation must not wait in the next one.
watch(deleteModalOpen, (open) => { if (!open) deletePassword.value = '' })
watch(mfaDisableModalOpen, (open) => { if (!open) mfaDisablePassword.value = '' })
watch(mfaRegenerateModalOpen, (open) => { if (!open) mfaRegeneratePassword.value = '' })

const schema = computed(() => z.object({
  currentPassword: z.string().optional(),
  newPassword: z.string().min(8, $t('validation.passwordMin')).optional().or(z.literal('')),
}))

const formState = reactive({
  currentPassword: '',
  newPassword: '',
})

const canChangePassword = computed(() =>
  !!formState.newPassword && (!userHasPassword.value || !!formState.currentPassword),
)

async function fetchPasskeys() {
  try {
    passkeys.value = await passkeyComposable.listPasskeys()
  }
  catch {
    passkeys.value = []
  }
}

function onRegisterPasskey() {
  passkeyNameModalOpen.value = true
}

async function confirmRegisterPasskey(name: string) {
  passkeyNameModalOpen.value = false
  registeringPasskey.value = true
  try {
    await passkeyComposable.register(name || undefined)
    toast.add({ title: $t('settings.passkeys.registerSuccess'), color: 'success' })
    await fetchPasskeys()
  }
  catch (e: any) {
    toast.add({ title: $t('settings.passkeys.registerError'), description: translateApiError(e.message), color: 'error' })
  }
  finally {
    registeringPasskey.value = false
  }
}

function onDeletePasskey(id: string) {
  passkeyToDelete.value = id
  deletePasskeyModalOpen.value = true
}

async function confirmDeletePasskey() {
  if (!passkeyToDelete.value) return
  try {
    await passkeyComposable.deletePasskey(passkeyToDelete.value)
    deletePasskeyModalOpen.value = false
    passkeyToDelete.value = null
    toast.add({ title: $t('settings.passkeys.deleteSuccess'), color: 'success' })
    await fetchPasskeys()
  }
  catch {
    toast.add({ title: $t('settings.passkeys.deleteError'), color: 'error' })
  }
}

async function onSubmit() {
  // Social-only user trying to set a password: require step-up MFA first
  if (!userHasPassword.value && formState.newPassword && !passwordVerificationToken.value) {
    passwordStepUpOpen.value = true
    return
  }

  const { patch } = useApi()
  loading.value = true
  try {
    const payload: any = {}

    if (userHasPassword.value && formState.currentPassword && formState.newPassword) {
      payload.currentPassword = formState.currentPassword
      payload.newPassword = formState.newPassword
    } else if (!userHasPassword.value && formState.newPassword && passwordVerificationToken.value) {
      payload.newPassword = formState.newPassword
      payload.verificationToken = passwordVerificationToken.value
    }

    const saved = await patch<{ token?: string, refresh_token?: string }>('/v1/me', payload)
    // A password change ends every session and answers with a new pair for this one.
    if (saved?.token) {
      authStore.token = saved.token
      if (saved.refresh_token) authStore.refreshToken = saved.refresh_token
    }

    if (authStore.user && payload.newPassword) {
      authStore.user.hasPassword = true
    }

    formState.currentPassword = ''
    formState.newPassword = ''
    passwordVerificationToken.value = null

    toast.add({ title: $t('settings.profile.updateSuccess'), color: 'success' })
  }
  catch (error: any) {
    toast.add({ title: error?.data?.error ? translateApiError(error.data.error) : $t('settings.profile.updateError'), color: 'error' })
  }
  finally {
    loading.value = false
  }
}

function onPasswordStepUpVerified(token: string) {
  passwordStepUpOpen.value = false
  passwordVerificationToken.value = token
  // Now re-trigger submit with the verification token
  onSubmit()
}

async function onDeleteAccount() {
  if (userHasPassword.value) {
    if (!deletePassword.value) return
    deleting.value = true
    try {
      await authStore.deleteAccount({ password: deletePassword.value })
      toast.add({ title: $t('settings.deleteAccount.success'), color: 'success' })
    }
    catch (error: any) {
      toast.add({ title: error?.data?.error ? translateApiError(error.data.error) : $t('settings.deleteAccount.error'), color: 'error' })
    }
    finally {
      deleting.value = false
      deletePassword.value = ''
      deleteModalOpen.value = false
    }
  } else {
    // Social-only user: show step-up MFA
    deleteModalOpen.value = false
    deleteStepUpOpen.value = true
  }
}

async function onDeleteAccountVerified(verificationToken: string) {
  deleteStepUpOpen.value = false
  deleting.value = true
  try {
    await authStore.deleteAccount({ verificationToken })
    toast.add({ title: $t('settings.deleteAccount.success'), color: 'success' })
  }
  catch (error: any) {
    toast.add({ title: error?.data?.error ? translateApiError(error.data.error) : $t('settings.deleteAccount.error'), color: 'error' })
  }
  finally {
    deleting.value = false
  }
}

async function fetchMfaStatus() {
  try {
    mfaStatus.value = await mfa.getStatus()
  }
  catch {
    mfaStatus.value = null
  }
}

function onMfaEnabled(codes: string[]) {
  mfaBackupCodes.value = codes
  fetchMfaStatus()
  if (authStore.user) authStore.user.mfaEnabled = true
}

async function onMfaDisable() {
  if (!mfaDisablePassword.value) return
  mfaDisabling.value = true
  try {
    await mfa.disableTotp(mfaDisablePassword.value)
    mfaDisableModalOpen.value = false
    mfaDisablePassword.value = ''
    toast.add({ title: $t('settings.mfa.disableSuccess'), color: 'success' })
    fetchMfaStatus()
    if (authStore.user) authStore.user.mfaEnabled = false
  }
  catch (error: any) {
    toast.add({ title: error?.data?.error ? translateApiError(error.data.error) : $t('settings.mfa.disableError'), color: 'error' })
  }
  finally {
    mfaDisabling.value = false
  }
}

async function onRegenerateBackupCodes() {
  if (!mfaRegeneratePassword.value) return
  mfaRegenerating.value = true
  try {
    const result = await mfa.regenerateBackupCodes(mfaRegeneratePassword.value)
    mfaBackupCodes.value = result.backupCodes
    mfaRegenerateModalOpen.value = false
    mfaRegeneratePassword.value = ''
    mfaBackupCodesModalOpen.value = true
    toast.add({ title: $t('settings.mfa.regenerateSuccess'), color: 'success' })
    fetchMfaStatus()
  }
  catch (error: any) {
    toast.add({ title: error?.data?.error ? translateApiError(error.data.error) : $t('settings.mfa.regenerateError'), color: 'error' })
  }
  finally {
    mfaRegenerating.value = false
  }
}

onMounted(() => {
  if (passkeySupported.value) {
    fetchPasskeys()
  }
  fetchMfaStatus()
})
</script>

<template>
  <div>
    <SettingsPageHeader />

    <!-- Sign-in settings managed by the administrator -->
    <UAlert
      v-if="passwordLocked"
      class="mb-6"
      color="neutral"
      variant="subtle"
      icon="i-lucide-lock"
      :title="$t('settings.profile.signInLocked')"
    />

    <div>
    <!-- Password -->
    <SettingsSection
      v-if="!passwordLocked"
      :title="$t('settings.profile.changePassword')"
      :description="$t('settings.profile.changePasswordDesc')"
    >
      <UForm :schema="schema" :state="formState" @submit="onSubmit">
        <SettingsCard>
          <div class="grid gap-4 sm:grid-cols-2">
            <UFormField v-if="userHasPassword" name="currentPassword" :label="$t('settings.profile.currentPassword')">
              <UInput
                v-model="formState.currentPassword"
                type="password"
                class="w-full"
                autocomplete="current-password"
              />
            </UFormField>
            <UFormField name="newPassword" :label="$t('settings.profile.newPassword')">
              <UInput
                v-model="formState.newPassword"
                type="password"
                class="w-full"
                autocomplete="new-password"
              />
            </UFormField>
          </div>
          <p v-if="!userHasPassword" class="text-xs text-muted">
            {{ $t('settings.profile.setPasswordHint') }}
          </p>
          <div>
            <UButton
              type="submit"
              color="neutral"
              variant="outline"
              :loading="loading"
              :disabled="!canChangePassword"
              :label="$t('settings.profile.changePassword')"
            />
          </div>
        </SettingsCard>
      </UForm>
    </SettingsSection>

    <!-- Passkeys -->
    <SettingsSection
      v-if="passkeySupported && !passwordLocked"
      :title="$t('settings.passkeys.title')"
      :description="$t('settings.securityPage.passkeysDescription')"
    >
      <SettingsCard rows>
        <SettingsRow
          v-for="pk in passkeys"
          :key="pk.id"
          :title="pk.name || $t('settings.passkeys.unnamed')"
          :description="`${$t('settings.passkeys.registered')}: ${formatDate(pk.createdAt)}${pk.lastUsedAt ? ` · ${$t('settings.passkeys.lastUsed')}: ${formatDate(pk.lastUsedAt)}` : ''}`"
        >
          <UButton
            icon="i-lucide-trash-2"
            variant="ghost"
            color="error"
            size="xs"
            :aria-label="$t('common.delete')"
            @click="onDeletePasskey(pk.id)"
          />
        </SettingsRow>
        <div v-if="!passkeys.length" class="px-4 py-6 text-center text-sm text-muted">
          {{ $t('settings.passkeys.empty') }}
        </div>
        <div class="bg-muted/60 px-4 py-3">
          <UButton
            :label="$t('settings.passkeys.add')"
            color="neutral"
            variant="outline"
            icon="i-lucide-plus"
            :loading="registeringPasskey"
            @click="onRegisterPasskey"
          />
        </div>
      </SettingsCard>
    </SettingsSection>

    <!-- Two-factor authentication -->
    <SettingsSection
      v-if="!passwordLocked"
      :title="$t('settings.mfa.title')"
      :description="$t('settings.mfa.description')"
    >
      <SettingsCard rows>
        <SettingsRow
          :title="$t('settings.securityPage.status')"
          :description="mfaStatus?.totpEnabled ? $t('settings.securityPage.statusOn') : $t('settings.securityPage.statusOff')"
        >
          <template v-if="mfaStatus" #badge>
            <UBadge :color="mfaStatus.totpEnabled ? 'success' : 'neutral'" variant="subtle" size="sm">
              {{ mfaStatus.totpEnabled ? $t('settings.mfa.enabled') : $t('settings.mfa.disabled') }}
            </UBadge>
          </template>
          <UButton
            v-if="mfaStatus && !mfaStatus.totpEnabled"
            :label="$t('settings.mfa.enable')"
            icon="i-lucide-shield-check"
            @click="mfaSetupModalOpen = true"
          />
          <UButton
            v-else-if="mfaStatus"
            :label="$t('settings.mfa.disable')"
            color="error"
            variant="soft"
            icon="i-lucide-shield-off"
            @click="mfaDisableModalOpen = true"
          />
        </SettingsRow>
        <SettingsRow
          v-if="mfaStatus?.totpEnabled"
          :title="$t('settings.mfa.backupCodes')"
          :description="$t('settings.mfa.backupCodesRemaining', { count: mfaStatus.backupCodesRemaining })"
        >
          <UButton
            :label="$t('settings.mfa.regenerate')"
            variant="outline"
            color="neutral"
            icon="i-lucide-refresh-cw"
            @click="mfaRegenerateModalOpen = true"
          />
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>

    <!-- Authorized apps -->
    <SettingsSection
      :title="$t('settings.securityPage.appsTitle')"
      :description="$t('settings.securityPage.appsDescription')"
    >
      <SettingsCard rows>
        <SettingsRow
          icon="i-lucide-layout-grid"
          :title="$t('authorizedApps.title')"
          :description="$t('settings.nav.descriptions.authorizedApps')"
        >
          <UButton
            to="/settings/authorized-apps"
            color="neutral"
            variant="outline"
            trailing-icon="i-lucide-chevron-right"
            :label="$t('settings.securityPage.viewApps')"
          />
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>

    <!-- Delete account -->
    <SettingsSection
      :title="$t('settings.deleteAccount.title')"
      :description="$t('settings.securityPage.deleteSectionDescription')"
    >
      <SettingsCard rows tone="danger">
        <SettingsRow
          :title="$t('settings.deleteAccount.title')"
          :description="$t('settings.deleteAccount.description')"
        >
          <UButton
            color="error"
            variant="soft"
            icon="i-lucide-trash-2"
            :label="$t('settings.deleteAccount.title')"
            @click="deleteModalOpen = true"
          />
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>
    </div>

    <SharedConfirmModal
      v-model:open="deleteModalOpen"
      :title="$t('settings.deleteAccount.title')"
      :description="$t('settings.deleteAccount.description')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('settings.deleteAccount.confirm')"
      :loading="deleting"
      :confirm-disabled="userHasPassword && !deletePassword"
      @confirm="onDeleteAccount"
    >
      <UFormField v-if="userHasPassword" :label="$t('settings.deleteAccount.passwordLabel')">
        <UInput
          v-model="deletePassword"
          type="password"
          class="w-full"
          :placeholder="$t('settings.deleteAccount.passwordPlaceholder')"
          autocomplete="current-password"
        />
      </UFormField>
    </SharedConfirmModal>

    <!-- Step-up MFA for social-only account deletion -->
    <SharedStepUpMfaModal v-model:open="deleteStepUpOpen" @verified="onDeleteAccountVerified" />

    <!-- Step-up MFA for social-only password setting -->
    <SharedStepUpMfaModal v-model:open="passwordStepUpOpen" @verified="onPasswordStepUpVerified" />

    <SharedConfirmModal
      v-model:open="deletePasskeyModalOpen"
      :title="$t('settings.passkeys.deleteConfirm')"
      :description="$t('settings.passkeys.deleteConfirmDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      @confirm="confirmDeletePasskey"
    />

    <SharedPromptModal
      v-model:open="passkeyNameModalOpen"
      :title="$t('settings.passkeys.namePromptTitle')"
      :description="$t('settings.passkeys.namePromptDescription')"
      :label="$t('common.name')"
      placeholder="ex: MacBook Pro, iPhone"
      @confirm="confirmRegisterPasskey"
    />

    <SettingsMfaSetupModal
      v-model:open="mfaSetupModalOpen"
      @enabled="onMfaEnabled"
    />

    <SettingsBackupCodesModal
      v-model:open="mfaBackupCodesModalOpen"
      :codes="mfaBackupCodes"
    />

    <SharedConfirmModal
      v-model:open="mfaDisableModalOpen"
      :title="$t('settings.mfa.disable')"
      :description="$t('settings.mfa.disableConfirm')"
      icon="i-lucide-shield-off"
      color="error"
      :confirm-label="$t('settings.mfa.disable')"
      :loading="mfaDisabling"
      :confirm-disabled="!mfaDisablePassword"
      @confirm="onMfaDisable"
    >
      <UFormField :label="$t('auth.password')">
        <UInput
          v-model="mfaDisablePassword"
          type="password"
          class="w-full"
          autocomplete="current-password"
        />
      </UFormField>
    </SharedConfirmModal>

    <SharedConfirmModal
      v-model:open="mfaRegenerateModalOpen"
      :title="$t('settings.mfa.regenerate')"
      :description="$t('settings.mfa.regenerateConfirm')"
      icon="i-lucide-refresh-cw"
      :confirm-label="$t('settings.mfa.regenerate')"
      :loading="mfaRegenerating"
      :confirm-disabled="!mfaRegeneratePassword"
      @confirm="onRegenerateBackupCodes"
    >
      <UFormField :label="$t('auth.password')">
        <UInput
          v-model="mfaRegeneratePassword"
          type="password"
          class="w-full"
          autocomplete="current-password"
        />
      </UFormField>
    </SharedConfirmModal>
  </div>
</template>
