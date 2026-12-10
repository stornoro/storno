<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar>
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div class="flex flex-col gap-4 sm:gap-6 p-4 sm:p-6 w-full lg:max-w-2xl mx-auto">
    <div>
      <UButton
        icon="i-lucide-arrow-left"
        variant="ghost"
        to="/companies"
        class="mb-4"
      >
        {{ $t('common.back') }}
      </UButton>
      <h1 class="text-2xl font-bold">{{ $t('companies.anafConnection') }}</h1>
    </div>

    <!-- Loading skeleton -->
    <div v-if="loadingStatus" class="space-y-6">
      <UCard variant="outline">
        <template #header>
          <div class="flex items-center justify-between">
            <USkeleton class="h-5 w-40" />
            <USkeleton class="h-5 w-20 rounded-full" />
          </div>
        </template>
        <div class="space-y-4">
          <USkeleton class="h-4 w-full" />
          <USkeleton class="h-4 w-3/4" />
        </div>
      </UCard>
    </div>

    <div v-else class="space-y-6">
      <!-- Agent Card -->
      <UCard variant="outline">
        <template #header>
          <div class="flex items-center justify-between">
            <h3 class="font-semibold">{{ $t('anaf.agentSection') }}</h3>
            <UBadge v-if="agentAvailable" color="success" variant="subtle">
              {{ $t('anaf.agentRunning', { version: agentVersion ?? '?' }) }}
            </UBadge>
            <UBadge v-else color="warning" variant="subtle">
              {{ $t('anaf.agentNotDetected') }}
            </UBadge>
          </div>
        </template>

        <!-- Agent update banner -->
        <div v-if="agentAvailable && agentUpdateAvailable" class="flex items-center gap-3 p-3 rounded-lg bg-warning/10 border border-warning/20">
          <UIcon name="i-lucide-download" class="text-warning shrink-0" />
          <p class="text-sm flex-1">
            {{ $t('anaf.agentUpdateAvailable', { current: agentVersion, latest: agentLatestVersion }) }}
          </p>
          <UButton
            :label="$t('anaf.agentUpdate')"
            size="xs"
            color="warning"
            :loading="agentUpdating"
            @click="onUpdateAgent"
          />
        </div>

        <!-- Agent not running -->
        <div v-if="!agentAvailable" class="space-y-4">
          <p class="text-sm text-(--ui-text-muted)">{{ $t('anaf.agentInstallHint') }}</p>
          <div class="flex flex-wrap items-center gap-2">
            <UButton
              icon="i-lucide-play"
              :loading="agentStarting"
              @click="onAutoStartAgent"
            >
              {{ agentStarting ? $t('anaf.agentStarting') : $t('anaf.agentAutoStart') }}
            </UButton>
            <UButton
              icon="i-lucide-download"
              variant="outline"
              :to="agentDownloadUrl"
              target="_blank"
            >
              {{ $t('anaf.agentDownload') }}
            </UButton>
            <UButton
              icon="i-lucide-refresh-cw"
              variant="outline"
              :loading="agentChecking"
              @click="onRecheckAgent"
            >
              {{ $t('anaf.agentRecheck') }}
            </UButton>
          </div>
        </div>

        <!-- Agent running — cert picker -->
        <div v-else class="space-y-4">
          <p class="text-sm text-(--ui-text-muted)">{{ $t('anaf.agentCertSelectDescription') }}</p>

          <div v-if="loadingAgentCerts" class="flex items-center gap-2 py-2">
            <UIcon name="i-lucide-loader-2" class="animate-spin h-4 w-4" />
            <span class="text-sm">{{ $t('common.loading') }}</span>
          </div>

          <div v-else-if="agentCerts.length === 0" class="py-2">
            <p class="text-sm text-(--ui-text-muted)">{{ $t('anaf.agentNoCertificates') }}</p>
          </div>

          <div v-else class="space-y-2">
            <label
              v-for="cert in agentCerts"
              :key="cert.id"
              class="flex items-center gap-3 p-3 rounded-lg border cursor-pointer hover:bg-(--ui-bg-elevated) transition-colors"
              :class="agentSelectedCertId === cert.id ? 'border-primary bg-(--ui-bg-elevated)' : 'border-(--ui-border)'"
            >
              <input v-model="agentSelectedCertId" type="radio" :value="cert.id" class="accent-primary" />
              <div class="min-w-0 flex-1">
                <div class="flex items-center gap-2 min-w-0">
                  <p class="text-sm font-medium truncate">{{ certDisplayName(cert) }}</p>
                  <UBadge v-if="cert.kind === 'cloud'" color="info" variant="subtle" size="xs" icon="i-lucide-cloud">{{ $t('anaf.agentCertCloud') }}</UBadge>
                  <UBadge v-else-if="cert.kind === 'software'" color="neutral" variant="subtle" size="xs" icon="i-lucide-monitor">{{ $t('anaf.agentCertSoftware') }}</UBadge>
                </div>
                <p class="text-xs text-(--ui-text-muted)">{{ certIssuerShort(cert) }}</p>
                <p v-if="certExpiry(cert)" class="text-xs text-(--ui-text-muted)">{{ certExpiry(cert) }}</p>
              </div>
            </label>
          </div>

          <!-- PIN input: remembered permanently by the agent (OS secure store), or for this browser session on older agents -->
          <UAlert
            v-if="agentSelectedCertId && selectedCertPinless"
            color="info"
            variant="subtle"
            :icon="selectedCert?.kind === 'cloud' ? 'i-lucide-cloud' : 'i-lucide-monitor'"
            :title="selectedCert?.kind === 'cloud' ? $t('anaf.agentCertCloudTitle') : $t('anaf.agentCertSoftwareTitle')"
            :description="selectedCert?.kind === 'cloud' ? $t('anaf.agentCertCloudHint', { provider: selectedCert?.provider || '' }) : $t('anaf.agentCertSoftwareHint')"
          />
          <div v-if="agentSelectedCertId && !selectedCertPinless" class="space-y-2">
            <div v-if="selectedCertPinStored" class="flex flex-wrap items-center gap-2">
              <UBadge color="success" variant="subtle" icon="i-lucide-key-round">
                {{ $t('anaf.agentPinStored', { store: agentSecretStore || '' }) }}
              </UBadge>
              <UButton size="xs" color="neutral" variant="ghost" icon="i-lucide-trash-2" :loading="pinForgetting" @click="forgetStoredPin">
                {{ $t('anaf.agentPinForget') }}
              </UButton>
            </div>
            <UInput
              v-model="agentPin"
              type="password"
              :placeholder="selectedCertPinStored ? $t('anaf.agentPinPlaceholderStored') : $t('anaf.agentPinPlaceholder')"
              class="max-w-56"
              autocomplete="off"
            />
            <p class="text-xs text-(--ui-text-muted)">
              {{ agentSecretStore ? $t('anaf.agentPinHint', { store: agentSecretStore }) : $t('anaf.agentPinHintSession') }}
            </p>
          </div>

          <UButton
            v-if="agentCerts.length > 0"
            icon="i-lucide-save"
            :disabled="!agentSelectedCertId"
            :loading="pinSaving"
            @click="saveAgentCertPreference"
          >
            {{ $t('anaf.agentSaveCert') }}
          </UButton>
        </div>
      </UCard>

      <!-- Unattended SPV monitor (agent scheduler) -->
      <UCard v-if="agentAvailable && agentCerts.length > 0" variant="outline">
        <template #header>
          <div class="flex items-center justify-between gap-3">
            <div class="flex items-center gap-2">
              <UIcon name="i-lucide-radar" class="h-5 w-5 text-primary" />
              <h3 class="font-semibold">{{ $t('anaf.monitorTitle') }}</h3>
            </div>
            <UBadge :color="monitorEntry?.enabled ? 'success' : 'neutral'" variant="subtle">
              {{ monitorEntry?.enabled ? $t('anaf.monitorActive') : $t('anaf.monitorInactive') }}
            </UBadge>
          </div>
        </template>

        <div class="space-y-4">
          <p class="text-sm text-(--ui-text-muted)">{{ $t('anaf.monitorDescription') }}</p>

          <template v-if="monitorEntry">
            <dl class="grid grid-cols-1 sm:grid-cols-2 gap-x-6 gap-y-2 text-sm">
              <div class="flex justify-between gap-3">
                <dt class="text-(--ui-text-muted)">{{ $t('anaf.monitorInterval') }}</dt>
                <dd>{{ $t('anaf.monitorEveryHours', { hours: monitorEntry.intervalHours }) }}</dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-(--ui-text-muted)">{{ $t('anaf.monitorSecretStore') }}</dt>
                <dd>{{ monitorEntry.secretStore }}</dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-(--ui-text-muted)">{{ $t('anaf.monitorLastRun') }}</dt>
                <dd>{{ monitorEntry.lastRunAt ? formatMonitorDate(monitorEntry.lastRunAt) : '—' }}</dd>
              </div>
              <div class="flex justify-between gap-3">
                <dt class="text-(--ui-text-muted)">{{ $t('anaf.monitorNextRun') }}</dt>
                <dd>{{ monitorEntry.running ? $t('anaf.monitorRunningNow') : (monitorEntry.nextRunAt ? formatMonitorDate(monitorEntry.nextRunAt) : '—') }}</dd>
              </div>
              <div v-if="monitorEntry.lastResult" class="flex justify-between gap-3 sm:col-span-2">
                <dt class="text-(--ui-text-muted)">{{ $t('anaf.monitorLastResult') }}</dt>
                <dd>{{ $t('anaf.monitorResultSummary', { listed: monitorEntry.lastResult.listed ?? 0, created: monitorEntry.lastResult.created ?? 0, downloaded: monitorEntry.lastResult.downloaded ?? 0, failed: monitorEntry.lastResult.failed ?? 0 }) }}</dd>
              </div>
            </dl>
            <UAlert
              v-if="monitorEntry.lastError"
              color="error"
              variant="subtle"
              icon="i-lucide-alert-triangle"
              :title="$t('anaf.monitorLastError')"
              :description="monitorEntry.lastError"
            />
            <UAlert
              v-if="!monitorEntry.hasPin || !monitorEntry.hasApiKey"
              color="warning"
              variant="subtle"
              icon="i-lucide-key-round"
              :description="$t('anaf.monitorSecretsMissing')"
            />
            <div class="flex flex-wrap gap-2">
              <UButton icon="i-lucide-refresh-cw" variant="outline" :loading="monitorRunning" @click="runMonitorNow">
                {{ $t('anaf.monitorRunNow') }}
              </UButton>
              <UButton icon="i-lucide-power-off" color="error" variant="ghost" :loading="monitorSaving" @click="disableMonitor">
                {{ $t('anaf.monitorDisable') }}
              </UButton>
            </div>
          </template>

          <template v-else>
            <div class="flex flex-wrap items-end gap-3">
              <UFormField :label="$t('anaf.monitorInterval')">
                <USelect v-model="monitorInterval" :items="monitorIntervalOptions" class="w-40" />
              </UFormField>
              <UButton
                icon="i-lucide-radar"
                :loading="monitorSaving"
                :disabled="!monitorCanEnable"
                @click="enableMonitor()"
              >
                {{ $t('anaf.monitorEnable') }}
              </UButton>
            </div>
            <p v-if="selectedCert?.kind === 'cloud'" class="text-xs text-(--ui-text-muted)">{{ $t('anaf.monitorCloudUnsupported') }}</p>
            <p v-else-if="!monitorCanEnable" class="text-xs text-(--ui-text-muted)">{{ $t('anaf.monitorNeedsCertAndPin') }}</p>
            <p class="text-xs text-(--ui-text-muted)">{{ $t('anaf.monitorSecurityNote') }}</p>
          </template>
        </div>
      </UCard>

      <SharedStepUpMfaModal v-model:open="showMonitorMfa" @verified="onMonitorMfaVerified" />

      <!-- Aggregate Status Card -->
      <UCard variant="outline">
        <template #header>
          <div class="flex items-center justify-between">
            <h3 class="font-semibold">{{ $t('companies.connectionStatus') }}</h3>
            <UBadge
              :color="statusData?.connected ? 'success' : 'error'"
              variant="subtle"
            >
              {{ statusData?.connected ? $t('companies.connected') : $t('companies.disconnected') }}
            </UBadge>
          </div>
        </template>

        <div class="space-y-2">
          <div class="flex items-center justify-between">
            <span class="text-sm text-(--ui-text-muted)">{{ $t('anaf.tokenCount') }}</span>
            <span class="text-sm font-medium">{{ statusData?.tokenCount ?? 0 }}</span>
          </div>
          <div v-if="statusData?.nearestExpiry" class="flex items-center justify-between">
            <span class="text-sm text-(--ui-text-muted)">{{ $t('anaf.nearestExpiry') }}</span>
            <span class="text-sm font-medium">{{ formatDateShort(statusData.nearestExpiry) }}</span>
          </div>
          <div v-if="statusData?.hasExpiredTokens" class="flex items-center gap-2 pt-1">
            <UIcon name="i-lucide-alert-triangle" class="h-4 w-4 text-(--ui-warning)" />
            <span class="text-xs text-(--ui-warning)">{{ $t('anaf.hasExpiredTokens') }}</span>
          </div>
        </div>
      </UCard>

      <!-- Token List -->
      <UCard v-if="tokens.length > 0" variant="outline">
        <template #header>
          <h3 class="font-semibold">{{ $t('anaf.myTokens') }}</h3>
        </template>

        <UTable :data="tokens" :columns="tokenColumns">
          <template #label-cell="{ row }">
            <span class="font-medium">{{ row.original.label || $t('anaf.untitledToken') }}</span>
          </template>

          <template #expiresAt-cell="{ row }">
            <div class="flex items-center gap-2">
              <UBadge
                :color="row.original.isExpired ? 'error' : 'success'"
                variant="subtle"
                size="sm"
              >
                {{ row.original.isExpired ? $t('common.invalid') : $t('common.valid') }}
              </UBadge>
              <span v-if="row.original.expiresAt" class="text-sm text-(--ui-text-muted)">
                {{ formatDateShort(row.original.expiresAt) }}
              </span>
            </div>
          </template>

          <template #validatedCifs-cell="{ row }">
            <div class="flex flex-wrap gap-1">
              <UBadge
                v-for="cif in row.original.validatedCifs"
                :key="cif"
                variant="subtle"
                color="neutral"
                size="sm"
              >
                {{ cif }}
              </UBadge>
              <span v-if="!row.original.validatedCifs?.length" class="text-sm text-(--ui-text-muted)">-</span>
            </div>
          </template>

          <template #actions-cell="{ row }">
            <div class="flex items-center gap-1">
              <UButton
                icon="i-lucide-shield-check"
                variant="ghost"
                size="xs"
                :loading="validatingCifTokenId === row.original.id"
                @click="openValidateCif(row.original)"
              />
              <UButton
                icon="i-lucide-trash-2"
                variant="ghost"
                color="error"
                size="xs"
                @click="openDeleteToken(row.original)"
              />
            </div>
          </template>
        </UTable>
      </UCard>

      <!-- Add Token -->
      <UCard variant="outline">
        <template #header>
          <h3 class="font-semibold">{{ $t('anaf.addToken') }}</h3>
        </template>

        <UTabs :items="tabs" class="w-full">
          <template #accountant>
            <div class="space-y-4 pt-4">
              <p class="text-sm text-(--ui-text-muted)">
                {{ $t('anaf.accountantDescription') }}
              </p>

              <UFormField :label="$t('anaf.labelFieldName')">
                <UInput
                  v-model="tokenLabel"
                  :placeholder="$t('anaf.labelPlaceholder')"
                  class="w-full"
                />
              </UFormField>

              <UFormField :label="$t('anaf.tokenLabel')" :error="tokenError">
                <UTextarea
                  v-model="manualToken"
                  :placeholder="$t('anaf.tokenPlaceholder')"
                  :rows="4"
                  class="w-full font-mono text-xs"
                />
              </UFormField>

              <UButton
                icon="i-lucide-check-circle"
                :loading="savingToken"
                :disabled="!manualToken.trim() || !!tokenError"
                @click="saveManualToken"
              >
                {{ savingToken ? $t('anaf.validatingToken') : $t('anaf.saveToken') }}
              </UButton>
            </div>
          </template>

          <template #device>
            <div class="space-y-4 pt-4">
              <p class="text-sm text-(--ui-text-muted)">
                {{ $t('anaf.deviceDescription') }}
              </p>

              <div class="bg-(--ui-bg-elevated) rounded-lg p-4 space-y-2">
                <p class="text-sm font-medium">{{ $t('anaf.deviceSteps') }}</p>
                <ol class="text-sm text-(--ui-text-muted) list-decimal list-inside space-y-1">
                  <li>{{ $t('companies.anafStep1') }}</li>
                  <li>{{ $t('companies.anafStep2') }}</li>
                  <li>{{ $t('companies.anafStep3') }}</li>
                  <li>{{ $t('companies.anafStep4') }}</li>
                </ol>
              </div>

              <div class="flex items-center gap-3">
                <UButton
                  icon="i-lucide-external-link"
                  :loading="waitingForAuth"
                  @click="connectWithDevice"
                >
                  {{ $t('anaf.connectWithDevice') }}
                </UButton>

                <UBadge v-if="waitingForAuth" color="warning" variant="subtle">
                  <UIcon name="i-lucide-loader-2" class="animate-spin h-3 w-3 mr-1" />
                  {{ $t('anaf.waitingForAuth') }}
                </UBadge>
              </div>
            </div>
          </template>

          <template #link>
            <div class="space-y-4 pt-4">
              <p class="text-sm text-(--ui-text-muted)">
                {{ $t('anaf.linkDescription') }}
              </p>

              <UButton
                v-if="!linkUrl"
                icon="i-lucide-link"
                :loading="generatingLink"
                @click="generateLink"
              >
                {{ $t('anaf.generateLink') }}
              </UButton>

              <div v-if="linkUrl" class="space-y-3">
                <div class="flex items-center gap-2">
                  <UInput
                    :model-value="linkUrl"
                    readonly
                    class="flex-1 font-mono text-xs"
                  />
                  <UButton
                    icon="i-lucide-copy"
                    variant="outline"
                    @click="copyLinkUrl"
                  />
                </div>

                <p class="text-xs text-(--ui-text-muted)">{{ $t('anaf.linkExpires') }}</p>

                <UBadge color="warning" variant="subtle">
                  <UIcon name="i-lucide-loader-2" class="animate-spin h-3 w-3 mr-1" />
                  {{ $t('anaf.linkWaiting') }}
                </UBadge>
              </div>
            </div>
          </template>
        </UTabs>
      </UCard>
    </div>

    <!-- Delete Token Modal -->
    <SharedConfirmModal
      v-model:open="deleteTokenModalOpen"
      :title="$t('anaf.confirmDeleteToken')"
      :description="$t('anaf.deleteTokenConfirmDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      @confirm="confirmDeleteToken"
    />

    <!-- Validate CIF Modal -->
    <UModal v-model:open="cifPromptModalOpen">
      <template #header>
        <h3 class="font-semibold">{{ $t('anaf.cifValidateTitle') }}</h3>
      </template>
      <template #body>
        <div class="space-y-4">
          <p class="text-sm text-(--ui-text-muted)">{{ $t('anaf.cifValidateDescription') }}</p>
          <UFormField :label="$t('anaf.selectCompany')">
            <USelectMenu
              v-model="selectedCifForValidation"
              :items="companyOptions"
              value-key="value"
              class="w-full"
              :placeholder="$t('anaf.selectCompany')"
            />
          </UFormField>
        </div>
      </template>
      <template #footer>
        <div class="flex justify-end gap-2">
          <UButton variant="ghost" @click="cifPromptModalOpen = false">
            {{ $t('common.cancel') }}
          </UButton>
          <UButton :loading="!!validatingCifTokenId" :disabled="!selectedCifForValidation" @click="confirmValidateCif">
            {{ $t('common.confirm') }}
          </UButton>
        </div>
      </template>
    </UModal>

    <!-- Upgrade modal for plan limit -->
    <SharedUpgradeModal
      v-model:open="showUpgrade"
      :feature="$t('plan.maxCompanies').toLowerCase()"
      :current-limit="maxCompanies"
    />
      </div>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
import type { SelectOption } from '~/types/ui'
import type { AnafToken, AnafStatus, AgentCertificate, AgentMonitorEntry } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const route = useRoute()
const companyStore = useCompanyStore()
const authStore = useAuthStore()
const config = useRuntimeConfig()
const toast = useToast()
const { agentAvailable, agentVersion, agentChecking, agentUpdateAvailable, agentLatestVersion, checkAgent, listCertificates, tryAutoStart, triggerAgentUpdate, getPreferredCertId, setPreferredCertId, getSavedPin, savePin, clearPin, agentSecretStore, storePinOnAgent, forgetPinOnAgent, certDisplayName, certIssuerShort, certExpiry, getMonitorStatus, enrollMonitor, unenrollMonitor, runMonitor, isPinlessCert } = useAnafAgent()
const { describeAgentError } = useAgentError()
const agentUpdating = ref(false)

const uuid = computed(() => route.params.uuid as string)

const loadingStatus = ref(true)
const savingToken = ref(false)
const waitingForAuth = ref(false)
const manualToken = ref('')
const tokenLabel = ref('')
const validatingCifTokenId = ref<string | null>(null)
const deleteTokenModalOpen = ref(false)
const tokenToDelete = ref<AnafToken | null>(null)
const cifPromptModalOpen = ref(false)
const cifTokenToValidate = ref<AnafToken | null>(null)
const selectedCifForValidation = ref<string | null>(null)
const showUpgrade = ref(false)
const linkToken = ref<string | null>(null)
const linkUrl = ref<string | null>(null)
const generatingLink = ref(false)

// Agent state
const agentCerts = ref<AgentCertificate[]>([])
const loadingAgentCerts = ref(false)
const agentSelectedCertId = ref<string | null>(null)
const agentStarting = ref(false)
const agentPin = ref('')
const pinSaving = ref(false)
const pinForgetting = ref(false)
const selectedCert = computed(() => agentCerts.value.find(c => c.id === agentSelectedCertId.value) ?? null)
/** The agent keeps the PIN of the selected certificate in the OS secure store: no PIN needed in the browser. */
const selectedCertPinStored = computed(() => !!selectedCert.value?.pinStored)
/** Cloud (vendor approval) or software certificate: there is no PIN at all. */
const selectedCertPinless = computed(() => !!selectedCert.value && isPinlessCert(selectedCert.value))
/** Monitoring runs unattended: a token with a PIN, or a software certificate; never a cloud certificate. */
const monitorCanEnable = computed(() => {
  const cert = selectedCert.value
  if (!cert) return false
  if (cert.kind === 'cloud') return false
  if (cert.kind === 'software') return true
  return !!agentPin.value || selectedCertPinStored.value
})

const agentDownloadUrl = 'https://get.storno.ro/agent'

async function onUpdateAgent() {
  agentUpdating.value = true
  try {
    const result = await triggerAgentUpdate()
    if (result.success) {
      toast.add({ title: $t('anaf.agentUpdateStarted'), color: 'success' })
      // Wait for restart, then re-check
      await new Promise(r => setTimeout(r, 3000))
      await checkAgent()
    } else {
      toast.add({ title: result.message, color: 'error' })
    }
  } finally {
    agentUpdating.value = false
  }
}

// Unattended SPV monitor (agent scheduler)
const apiKeyStore = useApiKeyStore()
const monitorEntry = ref<AgentMonitorEntry | null>(null)
const monitorSaving = ref(false)
const monitorRunning = ref(false)
const monitorInterval = ref(6)
const showMonitorMfa = ref(false)
const monitorIntervalOptions = computed(() => [1, 3, 6, 12, 24].map(h => ({ label: $t('anaf.monitorEveryHours', { hours: h }), value: h })))
const monitorCompany = computed(() => companyStore.companies.find(c => c.id === uuid.value) ?? null)

function formatMonitorDate(iso: string): string {
  return new Date(iso).toLocaleString(intlLocale, { dateStyle: 'medium', timeStyle: 'short' })
}

async function loadMonitorStatus() {
  try {
    const entries = await getMonitorStatus()
    monitorEntry.value = entries.find(e => e.companyId === uuid.value) ?? null
  } catch {
    monitorEntry.value = null
  }
}

async function enableMonitor(verificationToken?: string) {
  const company = monitorCompany.value
  if (!company || !agentSelectedCertId.value || !monitorCanEnable.value) return
  monitorSaving.value = true
  try {
    const key = await apiKeyStore.createApiKey({
      name: `Storno Agent - ${company.name}`,
      scopes: ['declaration.view', 'declaration.submit'],
    }, verificationToken)
    if (!key) {
      if (apiKeyStore.error?.includes('mfa_required')) {
        showMonitorMfa.value = true
        return
      }
      toast.add({ title: apiKeyStore.error || $t('anaf.monitorEnableFailed'), color: 'error' })
      return
    }
    if (!key.token) {
      toast.add({ title: $t('anaf.monitorEnableFailed'), color: 'error' })
      return
    }
    try {
      monitorEntry.value = await enrollMonitor({
        companyId: uuid.value,
        organizationId: authStore.organization?.id ?? null,
        cif: String(company.cif),
        name: company.name,
        certificateId: agentSelectedCertId.value,
        // Empty when the agent already remembers the PIN of this certificate (it copies it for the monitor)
        pin: agentPin.value || undefined,
        apiKey: key.token,
        apiTokenId: key.id,
        apiBase: useApiBase().replace(/\/api$/, ''),
        intervalHours: monitorInterval.value,
      })
      setPreferredCertId(uuid.value, agentSelectedCertId.value)
      toast.add({ title: $t('anaf.monitorEnabled'), color: 'success' })
    } catch (err: any) {
      // The agent refused: do not leave an orphan key behind.
      await apiKeyStore.revokeApiKey(key.id)
      toast.add({ title: $t('anaf.monitorEnableFailed'), description: describeAgentError(err).description, color: 'error' })
    }
  } finally {
    monitorSaving.value = false
  }
}

function onMonitorMfaVerified(verificationToken: string) {
  showMonitorMfa.value = false
  enableMonitor(verificationToken)
}

async function disableMonitor() {
  monitorSaving.value = true
  try {
    const result = await unenrollMonitor(uuid.value)
    if (result.apiTokenId) await apiKeyStore.revokeApiKey(result.apiTokenId)
    monitorEntry.value = null
    toast.add({ title: $t('anaf.monitorDisabled'), color: 'success' })
  } catch (err: any) {
    toast.add({ title: $t('anaf.monitorDisableFailed'), description: describeAgentError(err).description, color: 'error' })
  } finally {
    monitorSaving.value = false
  }
}

async function runMonitorNow() {
  monitorRunning.value = true
  try {
    const result = await runMonitor(uuid.value)
    if (result.entry) monitorEntry.value = result.entry
    if (result.error) {
      toast.add({ title: $t('anaf.monitorRunFailed'), description: result.error, color: 'error' })
    } else {
      toast.add({ title: $t('anaf.monitorRunDone'), color: 'success' })
    }
  } catch (err: any) {
    toast.add({ title: $t('anaf.monitorRunFailed'), description: describeAgentError(err).description, color: 'error' })
  } finally {
    monitorRunning.value = false
  }
}

async function loadAgentCerts() {
  loadingAgentCerts.value = true
  try {
    agentCerts.value = await listCertificates()
    // Pre-select saved preference and restore PIN
    const saved = getPreferredCertId(uuid.value)
    if (saved && agentCerts.value.some(c => c.id === saved)) {
      agentSelectedCertId.value = saved
      const savedPinVal = getSavedPin(saved)
      if (savedPinVal) agentPin.value = savedPinVal
    }
  } catch {
    agentCerts.value = []
  } finally {
    loadingAgentCerts.value = false
  }
}

async function saveAgentCertPreference() {
  const certId = agentSelectedCertId.value
  if (!certId) return
  setPreferredCertId(uuid.value, certId)
  if (!agentPin.value) {
    toast.add({ title: $t('anaf.agentCertSaved'), color: 'success' })
    return
  }
  // The agent checks the PIN on the token and keeps it in the OS secure store
  // (Keychain / DPAPI / libsecret). Older agents have no /pin route: keep the
  // sessionStorage behaviour for them (cleared when the browser closes).
  pinSaving.value = true
  try {
    const r = await storePinOnAgent(certId, agentPin.value)
    if (r.stored) {
      clearPin(certId)
      agentPin.value = ''
      const cert = agentCerts.value.find(c => c.id === certId)
      if (cert) cert.pinStored = true
      toast.add({ title: $t('anaf.agentPinSaved', { store: r.store || agentSecretStore.value || '' }), color: 'success' })
    } else if (r.unsupported) {
      savePin(certId, agentPin.value)
      toast.add({ title: $t('anaf.agentCertSaved'), description: $t('anaf.agentPinHintSession'), color: 'success' })
    } else {
      toast.add({ title: $t('anaf.agentPinSaveFailed'), description: describeAgentError(new Error(r.error || '')).description || r.error, color: 'error' })
    }
  } catch (err: any) {
    toast.add({ title: $t('anaf.agentPinSaveFailed'), description: describeAgentError(err).description, color: 'error' })
  } finally {
    pinSaving.value = false
  }
}

async function forgetStoredPin() {
  const certId = agentSelectedCertId.value
  if (!certId) return
  pinForgetting.value = true
  try {
    await forgetPinOnAgent(certId)
    const cert = agentCerts.value.find(c => c.id === certId)
    if (cert) cert.pinStored = false
    toast.add({ title: $t('anaf.agentPinForgotten'), color: 'success' })
  } finally {
    pinForgetting.value = false
  }
}

async function onRecheckAgent() {
  const running = await checkAgent()
  if (running) {
    await loadAgentCerts()
  }
}

async function onAutoStartAgent() {
  agentStarting.value = true
  try {
    const ok = await tryAutoStart()
    if (ok) {
      toast.add({ title: $t('anaf.agentStarted'), color: 'success' })
      await loadAgentCerts()
    } else {
      toast.add({ title: $t('anaf.agentStartFailed'), color: 'warning' })
    }
  } finally {
    agentStarting.value = false
  }
}

const maxCompanies = computed(() => {
  const max = authStore.plan?.features?.maxCompanies
  if (!max || max >= 999999) return undefined
  return max
})

const companyOptions = computed<SelectOption[]>(() => {
  const alreadyValidated = cifTokenToValidate.value?.validatedCifs ?? []
  return companyStore.companies
    .filter(c => !alreadyValidated.includes(c.cif))
    .map(c => ({
      label: `${c.cif} - ${c.name}`,
      value: String(c.cif),
    }))
})

const statusData = ref<AnafStatus | null>(null)
const tokens = ref<AnafToken[]>([])

const tabs = [
  { label: $t('anaf.tabAccountant'), slot: 'accountant' },
  { label: $t('anaf.tabDevice'), slot: 'device' },
  { label: $t('anaf.tabLink'), slot: 'link' },
]

const tokenColumns = [
  { accessorKey: 'label', header: $t('common.name') },
  { accessorKey: 'expiresAt', header: $t('common.status') },
  { accessorKey: 'validatedCifs', header: 'CIF-uri' },
  { accessorKey: 'actions', header: $t('common.actions') },
]

// ── Validation ─────────────────────────────────────────────────
const tokenError = computed(() => {
  if (!manualToken.value) return ''
  if (manualToken.value.trim().length < 10) return $t('anaf.tokenMinLength')
  return ''
})

// ── Date helpers ───────────────────────────────────────────────
function formatDateShort(date: string) {
  return new Date(date).toLocaleDateString(intlLocale, {
    year: 'numeric',
    month: 'short',
    day: 'numeric',
  })
}

// ── API calls ──────────────────────────────────────────────────
async function fetchData() {
  try {
    const { get } = useApi()
    const [status, tokenList, activeLinks] = await Promise.all([
      get<AnafStatus>('/v1/anaf/status'),
      get<{ data: AnafToken[] }>('/v1/anaf/tokens'),
      get<{ data: Array<{ linkToken: string; linkUrl: string; companyId: string | null; expiresAt: string }> }>('/v1/anaf/token-links'),
    ])
    statusData.value = status
    tokens.value = tokenList.data

    // Pre-populate link if one already exists for this company
    const existing = activeLinks.data.find(l => l.companyId === uuid.value) ?? activeLinks.data[0]
    if (existing && !linkUrl.value) {
      linkToken.value = existing.linkToken
      linkUrl.value = existing.linkUrl
    }
  }
  catch {
    // Not connected
  }
  finally {
    loadingStatus.value = false
  }
}

async function saveManualToken() {
  if (tokenError.value) return

  savingToken.value = true
  try {
    const { post } = useApi()
    await post('/v1/anaf/tokens', {
      token: manualToken.value.trim(),
      label: tokenLabel.value.trim() || null,
      companyId: uuid.value,
    })

    toast.add({
      title: $t('anaf.tokenSaved'),
      color: 'success',
    })

    manualToken.value = ''
    tokenLabel.value = ''
    await fetchData()
  }
  catch (err: any) {
    const errorMsg = err?.data?.error || $t('anaf.tokenSaveError')
    toast.add({
      title: errorMsg,
      color: 'error',
    })
  }
  finally {
    savingToken.value = false
  }
}

function openDeleteToken(token: AnafToken) {
  tokenToDelete.value = token
  deleteTokenModalOpen.value = true
}

async function confirmDeleteToken() {
  if (!tokenToDelete.value) return
  try {
    const { del } = useApi()
    await del(`/v1/anaf/tokens/${tokenToDelete.value.id}`)
    deleteTokenModalOpen.value = false
    tokenToDelete.value = null
    toast.add({ title: $t('anaf.tokenDeleted'), color: 'success' })
    await fetchData()
  }
  catch {
    toast.add({ title: $t('anaf.tokenDeleteError'), color: 'error' })
  }
}

function openValidateCif(token: AnafToken) {
  cifTokenToValidate.value = token
  selectedCifForValidation.value = null
  cifPromptModalOpen.value = true
}

async function confirmValidateCif() {
  if (!cifTokenToValidate.value || !selectedCifForValidation.value) return

  const cif = parseInt(selectedCifForValidation.value, 10)
  if (isNaN(cif)) return

  validatingCifTokenId.value = cifTokenToValidate.value.id
  try {
    const { post } = useApi()
    await post(`/v1/anaf/tokens/${cifTokenToValidate.value.id}/validate-cif`, { cif })
    cifPromptModalOpen.value = false
    cifTokenToValidate.value = null
    toast.add({ title: $t('anaf.cifValidated', { cif }), color: 'success' })
    await fetchData()
  }
  catch (err: any) {
    if (err?.data?.code === 'PLAN_LIMIT') {
      cifPromptModalOpen.value = false
      showUpgrade.value = true
    }
    else {
      toast.add({
        title: err?.data?.error || $t('anaf.cifValidationFailed'),
        color: 'error',
      })
    }
  }
  finally {
    validatingCifTokenId.value = null
  }
}

function connectWithDevice() {
  waitingForAuth.value = true

  const apiBase = config.public.apiBase as string
  const url = `${apiBase}/connect/anaf`
  const popup = window.open(url, '_blank', 'width=600,height=800')

  function onMessage(event: MessageEvent) {
    if (event.data?.type === 'anaf-token-saved') {
      waitingForAuth.value = false
      window.removeEventListener('message', onMessage)

      toast.add({
        title: $t('anaf.tokenSaved'),
        color: 'success',
      })

      fetchData()
    }
  }

  window.addEventListener('message', onMessage)

  const pollClosed = setInterval(() => {
    if (popup?.closed) {
      clearInterval(pollClosed)
      setTimeout(() => {
        if (waitingForAuth.value) {
          waitingForAuth.value = false
          window.removeEventListener('message', onMessage)
        }
      }, 500)
    }
  }, 1000)
}

// ── Link flow ──────────────────────────────────────────────────
async function generateLink() {
  generatingLink.value = true
  try {
    const { post } = useApi()
    const result = await post<{ linkToken: string; linkUrl: string; expiresAt: string }>('/v1/anaf/token-links', {
      companyId: uuid.value,
    })
    linkToken.value = result.linkToken
    linkUrl.value = result.linkUrl
  }
  catch (err: any) {
    toast.add({ title: err?.data?.error || $t('anaf.linkCreateError'), color: 'error' })
  }
  finally {
    generatingLink.value = false
  }
}

function copyLinkUrl() {
  if (!linkUrl.value) return
  navigator.clipboard.writeText(linkUrl.value)
  toast.add({ title: $t('anaf.linkCopied'), color: 'success' })
}

// WebSocket listener for link completion
const { subscribe: centrifugoSubscribe, unsubscribe: centrifugoUnsubscribe } = useCentrifugo()

watch(linkToken, (token) => {
  if (!token) return
  const userId = authStore.user?.id
  if (!userId) return

  const channel = `user:${userId}`
  centrifugoSubscribe(channel, (data: any) => {
    if (data.type === 'anaf.link_completed' && data.linkToken === token) {
      linkToken.value = null
      linkUrl.value = null
      toast.add({ title: $t('anaf.linkCompleted'), color: 'success' })
      fetchData()
    }
  })
})

onUnmounted(() => {
  const userId = authStore.user?.id
  if (userId) {
    centrifugoUnsubscribe(`user:${userId}`)
  }
})

// ── Init ───────────────────────────────────────────────────────
onMounted(async () => {
  if (!companyStore.companies.length) {
    await companyStore.fetchCompanies()
  }
  await fetchData()
  const running = await checkAgent()
  if (running) {
    await loadAgentCerts()
    await loadMonitorStatus()
  }
})
</script>
