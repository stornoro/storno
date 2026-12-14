<script setup lang="ts">
import { storeToRefs } from 'pinia'

const { t: $t } = useI18n()
const companyStore = useCompanyStore()
const syncStore = useSyncStore()
const dashboardStore = useDashboardStore()
const bankAccountStore = useBankAccountStore()
const importStore = useImportStore()

// Use storeToRefs for reliable reactivity tracking
const { hasCompanies, currentCompany } = storeToRefs(companyStore)
const { hasValidToken } = storeToRefs(syncStore)
const { lastSyncedAt, outgoingInvoices } = storeToRefs(dashboardStore)
const { items: bankItems } = storeToRefs(bankAccountStore)
const { history: importHistory } = storeToRefs(importStore)
const dosareStore = useDosareStore()
const isIndividual = computed(() => !!currentCompany.value?.isIndividual)
watch(isIndividual, (v) => { if (v) dosareStore.fetchDosare().catch(() => {}) }, { immediate: true })

// Allow user to dismiss permanently (use localStorage for persistence)
const DISMISS_KEY = 'onboarding_checklist_dismissed'
const dismissed = ref(false)

// Fetch data this component needs (don't rely solely on parent)
onMounted(async () => {
  dismissed.value = localStorage.getItem(DISMISS_KEY) === 'true'

  if (bankItems.value.length === 0) {
    bankAccountStore.fetchBankAccounts()
  }
  if (!syncStore.syncStatus) {
    syncStore.fetchStatus()
  }
  if (hasCompanies.value && importHistory.value.length === 0) {
    importStore.fetchHistory()
  }
})

const hasCompletedImport = computed(() =>
  importHistory.value.some(job => job.status === 'completed'),
)

const anafSettingsLink = computed(() => {
  const id = currentCompany.value?.id
  return id ? `/companies/${id}/anaf` : '/companies'
})

interface OnboardingStep {
  key: string
  label: string
  description: string
  time: string
  done: boolean
  to: string
  action?: string
  isInvoiceStep?: boolean
}

const allSteps = computed<OnboardingStep[]>(() => [
  {
    key: 'company',
    label: $t('dashboard.onboarding.addCompany'),
    description: $t('dashboard.onboarding.addCompanyDesc'),
    time: $t('dashboard.onboarding.addCompanyTime'),
    action: $t('dashboard.onboarding.addCompanyAction'),
    done: hasCompanies.value,
    to: '/companies',
  },
  {
    key: 'import',
    label: $t('dashboard.onboarding.importData'),
    description: $t('dashboard.onboarding.importDataDesc'),
    time: $t('dashboard.onboarding.importDataTime'),
    action: $t('dashboard.onboarding.importDataAction'),
    done: hasCompletedImport.value,
    to: '/settings/import-export?onboarding=1',
  },
  {
    key: 'anaf',
    label: $t('dashboard.onboarding.connectAnaf'),
    description: $t('dashboard.onboarding.connectAnafDesc'),
    time: $t('dashboard.onboarding.connectAnafTime'),
    action: $t('dashboard.onboarding.connectAnafAction'),
    done: hasValidToken.value,
    to: anafSettingsLink.value,
  },
  {
    key: 'bank',
    label: $t('dashboard.onboarding.addBankAccount'),
    description: $t('dashboard.onboarding.addBankAccountDesc'),
    time: $t('dashboard.onboarding.addBankAccountTime'),
    action: $t('dashboard.onboarding.addBankAccountAction'),
    done: bankItems.value.length > 0,
    to: '/settings/bank-accounts',
  },
  {
    key: 'sync',
    label: $t('dashboard.onboarding.syncInvoices'),
    description: $t('dashboard.onboarding.syncInvoicesDesc'),
    time: $t('dashboard.onboarding.syncInvoicesTime'),
    action: $t('dashboard.onboarding.syncInvoicesAction'),
    done: !!lastSyncedAt.value,
    to: '/efactura',
  },
  {
    key: 'invoice',
    label: $t('dashboard.onboarding.firstInvoice'),
    description: $t('dashboard.onboarding.firstInvoiceDesc'),
    time: $t('dashboard.onboarding.firstInvoiceTime'),
    done: (outgoingInvoices.value ?? 0) > 0,
    to: '/invoices?create=true',
    isInvoiceStep: true,
  },
  {
    key: 'dosar',
    label: $t('dashboard.onboarding.firstDosar'),
    description: $t('dashboard.onboarding.firstDosarDesc'),
    time: $t('dashboard.onboarding.firstDosarTime'),
    action: $t('dashboard.onboarding.firstDosarAction'),
    done: dosareStore.items.length > 0,
    to: '/dosare',
  },
])
// an individual person neither imports a ledger nor issues invoices: company, ANAF, first dosar, SPV sync
const steps = computed<OnboardingStep[]>(() => allSteps.value.filter(s => isIndividual.value
  ? ['company', 'anaf', 'dosar', 'sync'].includes(s.key)
  : s.key !== 'dosar'))

const completedCount = computed(() => steps.value.filter(s => s.done).length)
const allDone = computed(() => completedCount.value === steps.value.length)
// The first unfinished step is the one the card asks for
const nextStep = computed(() => steps.value.find(s => !s.done) ?? null)
const stepsOpen = ref(false)

const progressPercent = computed(() =>
  steps.value.length > 0
    ? Math.round((completedCount.value / steps.value.length) * 100)
    : 0,
)

function dismiss() {
  dismissed.value = true
  localStorage.setItem(DISMISS_KEY, 'true')
}

// ── FirstInvoiceWizard modal ───────────────────────────────────────
const wizardOpen = ref(false)

function openWizard() {
  wizardOpen.value = true
}

function onInvoiceCreated() {
  // Refresh dashboard stats so the "first invoice" step becomes done
  dashboardStore.fetchStats({})
}
</script>

<template>
  <ClientOnly>
    <!-- All done: one line until dismissed -->
    <section
      v-if="allDone && !dismissed"
      class="flex shrink-0 items-center gap-3 rounded-lg border border-default bg-default px-4 py-3.5 min-[760px]:px-[18px]"
    >
      <UIcon name="i-lucide-circle-check" class="size-5 shrink-0 text-success" />
      <div class="min-w-0 flex-1">
        <p class="text-sm font-semibold text-highlighted">{{ $t('onboarding.completed') }}</p>
        <p class="mt-0.5 text-xs text-muted">{{ $t('onboarding.completedDescription') }}</p>
      </div>
      <UButton
        icon="i-lucide-x"
        color="neutral"
        variant="ghost"
        size="sm"
        class="max-[759px]:min-h-11 max-[759px]:min-w-11"
        :aria-label="$t('dashboard.onboarding.dismissLabel')"
        @click="dismiss"
      />
    </section>

    <!-- In progress: count, bar, the next step and the full list behind a toggle -->
    <section
      v-else-if="!allDone && !dismissed"
      class="shrink-0 rounded-lg border border-default bg-default px-4 py-3.5 min-[760px]:px-[18px]"
      :aria-label="$t('dashboard.onboarding.title')"
    >
      <div class="flex items-center gap-2.5">
        <h2 class="text-sm font-semibold text-highlighted">{{ $t('dashboard.onboarding.title') }}</h2>
        <span class="flex-1 text-xs tabular-nums text-muted">
          {{ $t('dashboard.onboarding.progressShort', { completed: completedCount, total: steps.length }) }}
        </span>
        <UButton
          icon="i-lucide-x"
          color="neutral"
          variant="ghost"
          size="sm"
          class="max-[759px]:min-h-11 max-[759px]:min-w-11"
          :aria-label="$t('dashboard.onboarding.dismissLabel')"
          @click="dismiss"
        />
      </div>

      <div
        class="my-3 h-[3px] overflow-hidden rounded-full bg-elevated"
        role="progressbar"
        :aria-label="$t('dashboard.onboarding.progressLabel')"
        :aria-valuenow="completedCount"
        aria-valuemin="0"
        :aria-valuemax="steps.length"
      >
        <span class="block h-full bg-primary transition-[width]" :style="{ width: `${progressPercent}%` }" />
      </div>

      <div v-if="nextStep" class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2">
        <p class="min-w-0 text-[13px] leading-relaxed text-highlighted">{{ nextStep.label }}</p>
        <div class="ms-auto flex flex-wrap items-center gap-2">
          <template v-if="nextStep.isInvoiceStep">
            <UButton
              size="sm"
              color="neutral"
              variant="outline"
              icon="i-lucide-wand-sparkles"
              class="max-[759px]:min-h-11"
              @click="openWizard"
            >
              {{ $t('dashboard.onboarding.stepByStepGuide') }}
            </UButton>
            <UButton
              :to="nextStep.to"
              size="sm"
              color="neutral"
              variant="ghost"
              icon="i-lucide-pencil"
              class="max-[759px]:min-h-11"
            >
              {{ $t('dashboard.onboarding.createManually') }}
            </UButton>
          </template>
          <UButton
            v-else
            :to="nextStep.to"
            size="sm"
            color="neutral"
            variant="outline"
            trailing-icon="i-lucide-arrow-right"
            class="max-[759px]:min-h-11"
          >
            {{ nextStep.action }}
          </UButton>
        </div>
      </div>

      <UCollapsible v-model:open="stepsOpen" class="mt-2">
        <UButton
          color="neutral"
          variant="link"
          size="xs"
          class="px-0 text-muted max-[759px]:min-h-11"
          :trailing-icon="stepsOpen ? 'i-lucide-chevron-up' : 'i-lucide-chevron-down'"
        >
          {{ stepsOpen ? $t('dashboard.onboarding.hideAllSteps') : $t('dashboard.onboarding.showAllSteps') }}
        </UButton>

        <template #content>
          <ol class="mt-1 divide-y divide-default border-t border-default">
            <li v-for="step in steps" :key="step.key" class="flex items-start gap-2.5 py-2">
              <UIcon
                :name="step.done ? 'i-lucide-circle-check' : 'i-lucide-circle'"
                class="mt-0.5 size-4 shrink-0"
                :class="step.done ? 'text-success' : 'text-dimmed'"
              />
              <div class="min-w-0 flex-1">
                <div class="flex flex-wrap items-baseline gap-x-2">
                  <NuxtLink
                    v-if="!step.done && !step.isInvoiceStep"
                    :to="step.to"
                    class="text-[13px] text-highlighted hover:text-primary focus-visible:outline-2 focus-visible:outline-primary"
                  >
                    {{ step.label }}
                  </NuxtLink>
                  <span v-else class="text-[13px]" :class="step.done ? 'text-muted line-through' : 'text-highlighted'">
                    {{ step.label }}
                  </span>
                  <span v-if="!step.done" class="text-xs text-dimmed">{{ step.time }}</span>
                </div>
                <p v-if="!step.done" class="mt-0.5 text-xs leading-relaxed text-muted">{{ step.description }}</p>
                <div v-if="!step.done && step.isInvoiceStep" class="mt-1.5 flex flex-wrap items-center gap-2">
                  <UButton size="xs" color="neutral" variant="outline" icon="i-lucide-wand-sparkles" class="max-[759px]:min-h-11" @click="openWizard">
                    {{ $t('dashboard.onboarding.stepByStepGuide') }}
                  </UButton>
                  <UButton :to="step.to" size="xs" color="neutral" variant="ghost" icon="i-lucide-pencil" class="max-[759px]:min-h-11">
                    {{ $t('dashboard.onboarding.createManually') }}
                  </UButton>
                </div>
              </div>
            </li>
          </ol>
        </template>
      </UCollapsible>
    </section>

    <!-- First Invoice Wizard modal -->
    <OnboardingFirstInvoiceWizard
      v-model:open="wizardOpen"
      @invoice-created="onInvoiceCreated"
    />
  </ClientOnly>
</template>
