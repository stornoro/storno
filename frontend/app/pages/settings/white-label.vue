<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('whiteLabel.title') })

const { apiFetch, get, put, post } = useApi()
const authStore = useAuthStore()
const toast = useToast()

interface DnsRecord { name: string, type: string, value: string }
interface WhiteLabelData {
  id: string
  enabled: boolean
  appName: string | null
  logoUrl: string | null
  primaryColor: string | null
  removeBranding: boolean
  customDomain: string | null
  customDomainVerified: boolean
  dnsRecord: DnsRecord | null
}

const entitled = ref(false)
const loading = ref(true)
const saving = ref(false)
const uploadingLogo = ref(false)
const logoObjectUrl = ref<string | null>(null)

const enabled = ref(false)
const appName = ref<string | null>(null)
const primaryColor = ref<string | null>(null)
const removeBranding = ref(false)
const hasLogo = ref(false)
const customDomain = ref<string>('')
const domainVerified = ref(false)
const dnsRecord = ref<DnsRecord | null>(null)
const verifying = ref(false)

const snapshot = ref('')
const formState = () => JSON.stringify({
  enabled: enabled.value,
  appName: appName.value,
  primaryColor: primaryColor.value,
  removeBranding: removeBranding.value,
  customDomain: customDomain.value,
})
const dirty = computed(() => !loading.value && entitled.value && formState() !== snapshot.value)

function discard() {
  const d = JSON.parse(snapshot.value)
  enabled.value = d.enabled
  appName.value = d.appName
  primaryColor.value = d.primaryColor
  removeBranding.value = d.removeBranding
  customDomain.value = d.customDomain
}

async function load() {
  loading.value = true
  try {
    const res = await get<{ entitled: boolean, data: WhiteLabelData | null }>('/v1/white-label-config')
    entitled.value = res.entitled
    const d = res.data
    enabled.value = d?.enabled ?? false
    appName.value = d?.appName ?? null
    primaryColor.value = d?.primaryColor ?? null
    removeBranding.value = d?.removeBranding ?? false
    hasLogo.value = !!d?.logoUrl
    customDomain.value = d?.customDomain ?? ''
    domainVerified.value = d?.customDomainVerified ?? false
    dnsRecord.value = d?.dnsRecord ?? null
    snapshot.value = formState()
    if (d?.logoUrl) await loadLogoPreview()
  }
  catch {
    toast.add({ title: $t('common.error'), color: 'error' })
  }
  finally {
    loading.value = false
  }
}

async function loadLogoPreview() {
  try {
    const blob = await apiFetch<Blob>('/v1/white-label/logo', { responseType: 'blob' })
    if (logoObjectUrl.value) URL.revokeObjectURL(logoObjectUrl.value)
    logoObjectUrl.value = URL.createObjectURL(blob)
  }
  catch {
    logoObjectUrl.value = null
  }
}

async function save() {
  saving.value = true
  try {
    const res = await put<{ data: WhiteLabelData }>('/v1/white-label-config', {
      enabled: enabled.value,
      appName: appName.value,
      primaryColor: primaryColor.value,
      removeBranding: removeBranding.value,
      customDomain: customDomain.value || null,
    })
    domainVerified.value = res.data?.customDomainVerified ?? false
    dnsRecord.value = res.data?.dnsRecord ?? null
    snapshot.value = formState()
    await authStore.fetchUser()
    toast.add({ title: $t('whiteLabel.saved'), color: 'success' })
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('common.error'), color: 'error' })
  }
  finally {
    saving.value = false
  }
}

async function onLogoChange(event: Event) {
  const file = (event.target as HTMLInputElement).files?.[0]
  if (!file) return
  uploadingLogo.value = true
  try {
    const formData = new FormData()
    formData.append('logo', file)
    await apiFetch('/v1/white-label-config/logo', { method: 'POST', body: formData })
    hasLogo.value = true
    await loadLogoPreview()
    await authStore.fetchUser()
    toast.add({ title: $t('whiteLabel.logoUploaded'), color: 'success' })
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('common.error'), color: 'error' })
  }
  finally {
    uploadingLogo.value = false
  }
}

async function removeLogo() {
  try {
    await apiFetch('/v1/white-label-config/logo', { method: 'DELETE' })
    hasLogo.value = false
    if (logoObjectUrl.value) {
      URL.revokeObjectURL(logoObjectUrl.value)
      logoObjectUrl.value = null
    }
    await authStore.fetchUser()
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('common.error'), color: 'error' })
  }
}

async function verifyDomain() {
  verifying.value = true
  try {
    const res = await post<{ success: boolean, error?: string, data?: WhiteLabelData }>('/v1/white-label-config/domain/verify', {})
    if (res.success) {
      domainVerified.value = true
      dnsRecord.value = null
      toast.add({ title: $t('whiteLabel.domainVerified'), color: 'success' })
      await authStore.fetchUser()
    }
    else {
      toast.add({ title: res.error ?? $t('whiteLabel.domainNotVerified'), color: 'error' })
    }
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error ?? $t('common.error'), color: 'error' })
  }
  finally {
    verifying.value = false
  }
}

async function copyDns() {
  if (dnsRecord.value) {
    await navigator.clipboard?.writeText(dnsRecord.value.value)
    toast.add({ title: $t('common.copied'), color: 'success' })
  }
}

onMounted(load)
onBeforeUnmount(() => {
  if (logoObjectUrl.value) URL.revokeObjectURL(logoObjectUrl.value)
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('whiteLabel.description')" />

    <SettingsCard v-if="!loading && !entitled">
      <div class="flex items-start gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-elevated text-muted">
          <UIcon name="i-lucide-lock" class="size-5" />
        </span>
        <div>
          <p class="text-sm font-semibold text-highlighted">{{ $t('whiteLabel.businessOnly') }}</p>
          <p class="text-sm text-muted">{{ $t('whiteLabel.businessOnlyHint') }}</p>
          <UButton class="mt-3" to="/settings/billing" :label="$t('whiteLabel.upgradeCta')" />
        </div>
      </div>
    </SettingsCard>

    <template v-else-if="!loading">
      <SettingsSection :title="$t('whiteLabel.sectionBranding')" :description="$t('whiteLabel.sectionBrandingHint')">
        <SettingsCard rows>
          <SettingsRow :title="$t('whiteLabel.enabled')" :description="$t('whiteLabel.enabledHint')">
            <USwitch v-model="enabled" />
          </SettingsRow>
        </SettingsCard>

        <SettingsCard>
          <UFormField :label="$t('whiteLabel.appName')" :description="$t('whiteLabel.appNameHint')">
            <UInput v-model="appName" placeholder="Storno.ro" maxlength="100" size="xl" class="w-full" />
          </UFormField>

          <UFormField :label="$t('whiteLabel.primaryColor')" :description="$t('whiteLabel.primaryColorHint')">
            <div class="flex items-center gap-3">
              <input
                type="color"
                :value="primaryColor || '#2563eb'"
                class="h-9 w-12 cursor-pointer rounded border border-default bg-default"
                @input="primaryColor = ($event.target as HTMLInputElement).value"
              >
              <UInput v-model="primaryColor" placeholder="#2563eb" class="w-32 font-mono" />
              <UButton
                v-if="primaryColor"
                variant="ghost"
                color="neutral"
                icon="i-lucide-x"
                :aria-label="$t('common.delete')"
                @click="primaryColor = null"
              />
            </div>
          </UFormField>

          <UFormField :label="$t('whiteLabel.logo')" :description="$t('whiteLabel.logoHint')">
            <div class="flex flex-wrap items-center gap-4">
              <img
                v-if="logoObjectUrl"
                :src="logoObjectUrl"
                :alt="$t('whiteLabel.logo')"
                class="h-12 w-auto rounded bg-elevated p-1"
              >
              <label class="inline-flex">
                <input type="file" accept="image/png,image/jpeg,image/svg+xml" class="hidden" @change="onLogoChange">
                <UButton
                  as="span"
                  :loading="uploadingLogo"
                  icon="i-lucide-upload"
                  color="neutral"
                  variant="outline"
                  :label="hasLogo ? $t('whiteLabel.replaceLogo') : $t('whiteLabel.uploadLogo')"
                />
              </label>
              <UButton
                v-if="hasLogo"
                variant="ghost"
                color="error"
                icon="i-lucide-trash-2"
                :label="$t('common.delete')"
                @click="removeLogo"
              />
            </div>
          </UFormField>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection :title="$t('whiteLabel.sectionStorno')" :description="$t('whiteLabel.sectionStornoHint')">
        <SettingsCard rows>
          <SettingsRow :title="$t('whiteLabel.removeBranding')" :description="$t('whiteLabel.removeBrandingHint')">
            <USwitch v-model="removeBranding" />
          </SettingsRow>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection :title="$t('whiteLabel.sectionDomain')" :description="$t('whiteLabel.sectionDomainHint')">
        <SettingsCard>
          <UFormField :label="$t('whiteLabel.customDomain')" :description="$t('whiteLabel.customDomainHint')">
            <div class="flex flex-wrap items-center gap-3">
              <UInput v-model="customDomain" placeholder="facturi.example.com" size="xl" class="w-full font-mono sm:w-80" />
              <UBadge v-if="customDomain && domainVerified" color="success" variant="subtle" :label="$t('whiteLabel.domainVerified')" />
              <UBadge v-else-if="customDomain" color="warning" variant="subtle" :label="$t('whiteLabel.domainPending')" />
            </div>
          </UFormField>

          <div v-if="dnsRecord" class="space-y-3 rounded-lg border border-default bg-elevated p-4">
            <p class="text-sm text-muted">{{ $t('whiteLabel.dnsInstructions') }}</p>
            <div class="grid grid-cols-[auto_1fr] gap-x-4 gap-y-1 font-mono text-sm">
              <span class="text-muted">{{ $t('whiteLabel.dnsType') }}</span><span>{{ dnsRecord.type }}</span>
              <span class="text-muted">{{ $t('whiteLabel.dnsName') }}</span><span class="break-all">{{ dnsRecord.name }}</span>
              <span class="text-muted">{{ $t('whiteLabel.dnsValue') }}</span><span class="break-all">{{ dnsRecord.value }}</span>
            </div>
            <div class="flex gap-2">
              <UButton size="sm" color="neutral" variant="outline" icon="i-lucide-copy" :label="$t('common.copy')" @click="copyDns" />
              <UButton size="sm" :loading="verifying" icon="i-lucide-check" :label="$t('whiteLabel.verifyDomain')" @click="verifyDomain" />
            </div>
            <p class="text-xs text-muted">{{ $t('whiteLabel.dnsCnameNote') }}</p>
          </div>
        </SettingsCard>
      </SettingsSection>

      <SettingsSaveBar :dirty="dirty" :loading="saving" @save="save" @discard="discard" />
    </template>
  </div>
</template>
