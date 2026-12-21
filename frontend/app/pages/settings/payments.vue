<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'permissions'] })

const authStore = useAuthStore()
if (authStore.isSelfHosted) {
  navigateTo('/settings')
}

const { t: $t } = useI18n()
useHead({ title: $t('settings.billingPage.stripeConnect') })

const { get, post, patch, del } = useApi()
const toast = useToast()
const route = useRoute()

const loading = ref(true)
const connectStatus = ref<any>(null)
const onboarding = ref(false)
const stats = ref<any>(null)

const settings = reactive({
  paymentEnabledByDefault: true,
  allowPartialPayments: false,
  successMessage: '',
  notifyOnPayment: true,
})

let saveTimeout: ReturnType<typeof setTimeout> | null = null

function onSettingChange() {
  if (saveTimeout) clearTimeout(saveTimeout)
  saveTimeout = setTimeout(saveSettings, 500)
}

async function saveSettings() {
  try {
    await patch('/v1/stripe-connect/settings', {
      paymentEnabledByDefault: settings.paymentEnabledByDefault,
      allowPartialPayments: settings.allowPartialPayments,
      successMessage: settings.successMessage || null,
      notifyOnPayment: settings.notifyOnPayment,
    })
    toast.add({ title: $t('settings.billingPage.settingsSaved'), color: 'success' })
  }
  catch {
    toast.add({ title: $t('settings.billingPage.error'), color: 'error' })
  }
}

async function fetchStatus() {
  loading.value = true
  try {
    connectStatus.value = await get<any>('/v1/stripe-connect/status')
  }
  catch {
    connectStatus.value = null
  }
  finally {
    loading.value = false
  }
}

async function fetchStats() {
  try {
    stats.value = await get<any>('/v1/stripe-connect/stats')
  }
  catch {
    stats.value = null
  }
}

const statsColumns = [
  { accessorKey: 'paymentDate', header: $t('settings.billingPage.statsDate') },
  { accessorKey: 'amount', header: $t('settings.billingPage.statsAmount') },
  { accessorKey: 'currency', header: $t('settings.billingPage.statsCurrency') },
  { accessorKey: 'reference', header: $t('settings.billingPage.statsReference') },
]

async function onConnect() {
  onboarding.value = true
  try {
    const data = await post<{ url: string }>('/v1/stripe-connect/onboard')
    if (data.url) {
      window.location.href = data.url
    }
  }
  catch {
    toast.add({ title: $t('settings.billingPage.error'), color: 'error' })
  }
  finally {
    onboarding.value = false
  }
}

async function onDashboard() {
  try {
    const data = await post<{ url: string }>('/v1/stripe-connect/dashboard')
    if (data.url) {
      window.open(data.url, '_blank')
    }
  }
  catch {
    toast.add({ title: $t('settings.billingPage.error'), color: 'error' })
  }
}

const disconnectOpen = ref(false)
const disconnecting = ref(false)

async function onDisconnect() {
  disconnecting.value = true
  try {
    await del('/v1/stripe-connect')
    await fetchStatus()
    disconnectOpen.value = false
    toast.add({ title: $t('settings.billingPage.disconnect'), color: 'success' })
  }
  catch {
    toast.add({ title: $t('settings.billingPage.error'), color: 'error' })
  }
  finally {
    disconnecting.value = false
  }
}

onMounted(async () => {
  await fetchStatus()
  // Handle return from Stripe onboarding
  if (route.query.status === 'complete') {
    await fetchStatus()
  }
  // Populate settings and fetch stats if onboarding complete
  if (connectStatus.value?.onboardingComplete) {
    const s = connectStatus.value.settings
    if (s) {
      settings.paymentEnabledByDefault = s.paymentEnabledByDefault
      settings.allowPartialPayments = s.allowPartialPayments
      settings.successMessage = s.successMessage ?? ''
      settings.notifyOnPayment = s.notifyOnPayment
    }
    await fetchStats()
  }
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('settings.billingPage.connectDescription')" />

    <div v-if="loading" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="size-8 animate-spin text-primary" />
    </div>

    <template v-else>
      <div
        v-if="!connectStatus?.connected"
        class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-default bg-elevated/50 px-4 py-3.5"
      >
        <div class="flex min-w-0 max-w-xl items-center gap-3">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-elevated text-muted">
            <UIcon name="i-lucide-credit-card" class="size-5" />
          </span>
          <div class="min-w-0">
            <p class="text-sm font-semibold text-highlighted">{{ $t('settings.billingPage.notConnected') }}</p>
            <p class="text-[13px] text-muted">{{ $t('settings.billingPage.connectIntro') }}</p>
          </div>
        </div>
        <UButton icon="i-lucide-link" :loading="onboarding" @click="onConnect">
          {{ $t('settings.billingPage.connect') }}
        </UButton>
      </div>

      <div
        v-else
        class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-success/30 bg-success/5 px-4 py-3.5"
      >
        <div class="flex min-w-0 items-center gap-3">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-success/10 text-success">
            <UIcon name="i-lucide-check-circle" class="size-5" />
          </span>
          <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-2 text-sm font-semibold text-highlighted">
              {{ $t('settings.billingPage.connected') }}
              <UBadge :color="connectStatus.onboardingComplete ? 'success' : 'warning'" variant="subtle" size="sm">
                {{ connectStatus.onboardingComplete ? $t('settings.billingPage.connected') : $t('settings.billingPage.onboardingPending') }}
              </UBadge>
            </div>
            <p class="truncate font-mono text-[13px] text-muted">{{ connectStatus.stripeAccountId }}</p>
            <div class="mt-1 flex flex-wrap gap-x-4 gap-y-1">
              <span class="inline-flex items-center gap-1.5 text-[13px] text-default">
                <UIcon
                  :name="connectStatus.chargesEnabled ? 'i-lucide-check-circle' : 'i-lucide-x-circle'"
                  class="size-4"
                  :class="connectStatus.chargesEnabled ? 'text-success' : 'text-muted'"
                />
                {{ $t('settings.billingPage.paymentsEnabled') }}
              </span>
              <span class="inline-flex items-center gap-1.5 text-[13px] text-default">
                <UIcon
                  :name="connectStatus.payoutsEnabled ? 'i-lucide-check-circle' : 'i-lucide-x-circle'"
                  class="size-4"
                  :class="connectStatus.payoutsEnabled ? 'text-success' : 'text-muted'"
                />
                {{ $t('settings.billingPage.payoutsEnabled') }}
              </span>
            </div>
          </div>
        </div>
        <div class="flex flex-wrap gap-2">
          <UButton v-if="!connectStatus.onboardingComplete" :loading="onboarding" @click="onConnect">
            {{ $t('settings.billingPage.continueOnboarding') }}
          </UButton>
          <UButton
            v-if="connectStatus.onboardingComplete"
            color="neutral"
            variant="outline"
            icon="i-lucide-external-link"
            @click="onDashboard"
          >
            {{ $t('settings.billingPage.stripeDashboard') }}
          </UButton>
          <UButton color="error" variant="outline" @click="disconnectOpen = true">
            {{ $t('settings.billingPage.disconnect') }}
          </UButton>
        </div>
      </div>

      <SettingsSection
        v-if="connectStatus?.onboardingComplete"
        class="mt-7 border-t-0"
        :title="$t('settings.billingPage.settingsTitle')"
        :description="$t('settings.billingPage.settingsDescription')"
      >
        <SettingsCard rows>
          <SettingsRow
            :title="$t('settings.billingPage.paymentEnabledByDefault')"
            :description="$t('settings.billingPage.paymentEnabledByDefaultDescription')"
          >
            <USwitch v-model="settings.paymentEnabledByDefault" @update:model-value="onSettingChange" />
          </SettingsRow>
          <SettingsRow
            :title="$t('settings.billingPage.allowPartialPayments')"
            :description="$t('settings.billingPage.allowPartialPaymentsDescription')"
          >
            <USwitch v-model="settings.allowPartialPayments" @update:model-value="onSettingChange" />
          </SettingsRow>
          <SettingsRow
            :title="$t('settings.billingPage.notifyOnPayment')"
            :description="$t('settings.billingPage.notifyOnPaymentDescription')"
          >
            <USwitch v-model="settings.notifyOnPayment" @update:model-value="onSettingChange" />
          </SettingsRow>
        </SettingsCard>

        <SettingsCard>
          <UFormField
            :label="$t('settings.billingPage.successMessage')"
            :description="$t('settings.billingPage.successMessageDescription')"
          >
            <UTextarea
              v-model="settings.successMessage"
              :placeholder="$t('settings.billingPage.successMessagePlaceholder')"
              :rows="2"
              size="xl"
              class="w-full"
              @update:model-value="onSettingChange"
            />
          </UFormField>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection
        v-if="connectStatus?.onboardingComplete && stats"
        :title="$t('settings.billingPage.statsTitle')"
      >
        <div class="grid grid-cols-2 gap-4">
          <SettingsCard class="text-center">
            <p class="text-2xl font-bold text-highlighted">{{ stats.totalCount }}</p>
            <p class="text-sm text-muted">{{ $t('settings.billingPage.statsTotalPayments') }}</p>
          </SettingsCard>
          <SettingsCard class="text-center">
            <p class="text-2xl font-bold text-highlighted">{{ stats.totalAmount }} RON</p>
            <p class="text-sm text-muted">{{ $t('settings.billingPage.statsTotalAmount') }}</p>
          </SettingsCard>
        </div>

        <SettingsTableCard>
          <UTable
            v-if="stats.recentPayments?.length"
            :data="stats.recentPayments"
            :columns="statsColumns"
            :ui="settingsTableUi"
          />
          <p v-else class="py-6 text-center text-sm text-muted">
            {{ $t('settings.billingPage.statsNoPayments') }}
          </p>
        </SettingsTableCard>
      </SettingsSection>
    </template>

    <SharedConfirmModal
      v-model:open="disconnectOpen"
      :title="$t('settings.billingPage.disconnectTitle')"
      :description="$t('settings.billingPage.disconnectDescription')"
      icon="i-lucide-unlink"
      color="error"
      :confirm-label="$t('settings.billingPage.disconnect')"
      :loading="disconnecting"
      @confirm="onDisconnect"
    />
  </div>
</template>
