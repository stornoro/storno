<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('settings.organization') })
const authStore = useAuthStore()
const companyStore = useCompanyStore()
const toast = useToast()
const { can } = usePermissions()

// ── Danger Zone ───────────────────────────────────────────────────
const deleteModalOpen = ref(false)
const resetModalOpen = ref(false)
const deleting = ref(false)
const resetting = ref(false)

const companyName = computed(() => companyStore.currentCompany?.name ?? '')

async function onDeleteCompany() {
  if (!companyStore.currentCompany) return
  deleting.value = true
  const success = await companyStore.deleteCompany(companyStore.currentCompany.id)
  deleting.value = false
  if (success) {
    deleteModalOpen.value = false
    toast.add({ title: $t('companies.deleteGracePeriod'), color: 'warning' })
    navigateTo('/companies')
  }
  else {
    toast.add({ title: companyStore.error ?? $t('settings.dangerZone.deleteCompany.error'), color: 'error' })
  }
}

async function onResetCompany() {
  if (!companyStore.currentCompany) return
  resetting.value = true
  const success = await companyStore.resetCompany(companyStore.currentCompany.id)
  resetting.value = false
  if (success) {
    resetModalOpen.value = false
    toast.add({ title: $t('settings.dangerZone.resetCompany.success'), color: 'success' })
  }
  else {
    toast.add({ title: companyStore.error ?? $t('settings.dangerZone.resetCompany.error'), color: 'error' })
  }
}

// Billing only exists on the hosted service and for people who manage it.
const upgradeTo = computed(() => !authStore.isSelfHosted && can(P.ORG_MANAGE_BILLING) ? '/settings/billing' : '/pricing')

const planBadgeColor = computed(() => {
  switch (authStore.effectivePlan) {
    case 'business': return 'success' as const
    case 'professional': return 'success' as const
    case 'starter': return 'info' as const
    case 'freemium': return 'neutral' as const
    case 'trial': return 'warning' as const
    default: return 'neutral' as const
  }
})

const planLabel = computed(() => {
  switch (authStore.effectivePlan) {
    case 'business': return $t('plan.business')
    case 'professional': return $t('plan.professional')
    case 'starter': return $t('plan.starter')
    case 'freemium': return $t('plan.freemium')
    case 'trial': return $t('plan.trial')
    default: return $t('plan.free')
  }
})

const syncIntervalLabel = computed(() => {
  const seconds = authStore.plan?.features?.syncIntervalSeconds
  if (!seconds) return ''
  if (seconds >= 86400) return $t('plan.syncDaily')
  if (seconds >= 3600) { const h = Math.round(seconds / 3600); return $t('plan.syncHours', { count: h }, h) }
  return $t('plan.syncMinutes', { minutes: Math.round(seconds / 60) })
})

const featureList = computed(() => {
  const features = authStore.plan?.features
  if (!features) return []

  return [
    {
      key: 'maxCompanies',
      label: $t('plan.maxCompanies'),
      enabled: true,
      value: features.maxCompanies >= 999999 ? $t('plan.unlimited') : String(features.maxCompanies),
    },
    {
      key: 'maxUsers',
      label: $t('plan.maxUsers'),
      enabled: true,
      value: features.maxUsersPerOrg >= 999999 ? $t('plan.unlimited') : String(features.maxUsersPerOrg),
    },
    {
      key: 'syncInterval',
      label: $t('plan.syncInterval'),
      enabled: true,
      value: syncIntervalLabel.value,
    },
    {
      key: 'maxInvoicesPerMonth',
      label: $t('plan.maxInvoicesPerMonth'),
      enabled: true,
      value: features.maxInvoicesPerMonth === 0 ? $t('plan.unlimited') : String(features.maxInvoicesPerMonth),
    },
    {
      key: 'pdfGeneration',
      label: $t('plan.pdfGeneration'),
      enabled: features.pdfGeneration,
    },
    {
      key: 'signatureVerification',
      label: $t('plan.signatureVerification'),
      enabled: features.signatureVerification,
    },
    {
      key: 'apiAccess',
      label: $t('plan.apiAccess'),
      enabled: features.apiAccess,
    },
    {
      key: 'realtimeNotifications',
      label: $t('plan.realtimeNotifications'),
      enabled: features.realtimeNotifications,
    },
  ]
})

function formatDate(date: string) {
  return new Date(date).toLocaleString(intlLocale, {
    year: 'numeric',
    month: 'long',
    day: 'numeric',
  })
}
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('settings.organizationDescription')" />

    <div>
    <SettingsSection
      :title="$t('settings.organization')"
      :description="$t('settings.organizationDetailsDescription')"
    >
      <SettingsCard rows>
        <SettingsRow :title="$t('settings.organizationName')">
          <span class="text-sm text-default">{{ authStore.organization?.name ?? '-' }}</span>
        </SettingsRow>
        <SettingsRow :title="$t('settings.createdAt')">
          <span class="text-sm text-default">{{ authStore.organization?.createdAt ? formatDate(authStore.organization.createdAt) : '-' }}</span>
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>

    <SettingsSection
      :title="$t('plan.title')"
      :description="$t('plan.sectionDescription')"
    >
      <SettingsCard rows>
        <ClientOnly>
          <SettingsRow :title="$t('plan.title')">
            <UBadge :color="planBadgeColor" variant="subtle" size="lg">
              {{ planLabel }}
            </UBadge>
            <UButton
              v-if="authStore.effectivePlan === 'free' || authStore.effectivePlan === 'starter'"
              :to="upgradeTo"
              :label="$t('plan.upgrade')"
              trailing-icon="i-lucide-arrow-up-right"
            />
          </SettingsRow>

          <div v-if="authStore.isTrial" class="flex items-start gap-3 bg-warning/10 px-4 py-3.5">
            <UIcon name="i-lucide-clock" class="mt-0.5 size-4 shrink-0 text-warning" />
            <div>
              <div class="text-sm font-semibold text-highlighted">
                {{ $t('plan.trialDaysLeft', { count: authStore.plan?.trialDaysLeft ?? 0 }, authStore.plan?.trialDaysLeft ?? 0) }}
              </div>
              <div class="text-[13px] text-muted">
                {{ $t('plan.trialEndsAt') }}: {{ authStore.plan?.trialEndsAt ? formatDate(authStore.plan.trialEndsAt) : '' }}
              </div>
            </div>
          </div>

          <SettingsRow
            v-for="feature in featureList"
            :key="feature.key"
            :icon="feature.enabled ? 'i-lucide-check' : 'i-lucide-x'"
            :title="feature.label"
          >
            <span v-if="feature.value" class="text-sm text-muted">{{ feature.value }}</span>
          </SettingsRow>

          <template #fallback>
            <div class="space-y-3 p-4">
              <USkeleton v-for="i in 8" :key="i" class="h-6 rounded" />
            </div>
          </template>
        </ClientOnly>
      </SettingsCard>
    </SettingsSection>

    <SettingsSection
      v-if="companyStore.currentCompany"
      :title="$t('settings.dangerZone.companyTitle')"
      :description="$t('settings.dangerZone.warning')"
    >
      <SettingsCard rows tone="danger">
        <SettingsRow
          icon="i-lucide-trash-2"
          :title="$t('settings.dangerZone.deleteCompany.title')"
          :description="$t('settings.dangerZone.deleteCompany.description')"
        >
          <UButton
            color="error"
            variant="soft"
            icon="i-lucide-trash-2"
            :label="$t('settings.dangerZone.deleteCompany.button')"
            @click="deleteModalOpen = true"
          />
        </SettingsRow>
        <SettingsRow
          icon="i-lucide-rotate-ccw"
          :title="$t('settings.dangerZone.resetCompany.title')"
          :description="$t('settings.dangerZone.resetCompany.description')"
        >
          <UButton
            color="error"
            variant="soft"
            icon="i-lucide-rotate-ccw"
            :label="$t('settings.dangerZone.resetCompany.button')"
            @click="resetModalOpen = true"
          />
        </SettingsRow>
      </SettingsCard>
    </SettingsSection>
    </div>

    <SharedConfirmModal
      v-model:open="deleteModalOpen"
      :title="$t('settings.dangerZone.deleteCompany.modalTitle')"
      :description="$t('settings.dangerZone.deleteCompany.modalDescription', { name: companyName })"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('settings.dangerZone.deleteCompany.button')"
      :require-text="companyName"
      :require-text-label="$t('settings.dangerZone.deleteCompany.confirmLabel')"
      :loading="deleting"
      @confirm="onDeleteCompany"
    />

    <SharedConfirmModal
      v-model:open="resetModalOpen"
      :title="$t('settings.dangerZone.resetCompany.modalTitle')"
      :description="$t('settings.dangerZone.resetCompany.modalDescription', { name: companyName })"
      icon="i-lucide-rotate-ccw"
      color="error"
      :confirm-label="$t('common.continue')"
      require-text="CONFIRM"
      :require-text-label="$t('settings.dangerZone.resetCompany.confirmLabel')"
      :loading="resetting"
      @confirm="onResetCompany"
    >
      <ul class="space-y-1.5 text-sm text-muted">
        <li class="flex items-start gap-2">
          <UIcon name="i-lucide-check" class="mt-0.5 size-4 shrink-0 text-success" />
          {{ $t('settings.dangerZone.resetCompany.bulletPoints.access') }}
        </li>
        <li class="flex items-start gap-2">
          <UIcon name="i-lucide-x" class="mt-0.5 size-4 shrink-0 text-error" />
          {{ $t('settings.dangerZone.resetCompany.bulletPoints.dataWipe') }}
        </li>
        <li class="flex items-start gap-2">
          <UIcon name="i-lucide-check" class="mt-0.5 size-4 shrink-0 text-success" />
          {{ $t('settings.dangerZone.resetCompany.bulletPoints.usersKept') }}
        </li>
        <li class="flex items-start gap-2">
          <UIcon name="i-lucide-rotate-ccw" class="mt-0.5 size-4 shrink-0 text-warning" />
          {{ $t('settings.dangerZone.resetCompany.bulletPoints.syncRestart') }}
        </li>
      </ul>
    </SharedConfirmModal>
  </div>
</template>
