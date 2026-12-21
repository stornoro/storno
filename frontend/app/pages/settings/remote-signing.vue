<script setup lang="ts">
import type { LocalRemoteStatus, RemoteSignDocument, RemoteSignRequest, RemoteSigningAgent } from '~/types'
import type { RemoteSigningFailure } from '~/stores/remoteSigning'
import { fingerprint } from '~/utils/remoteSigning'

definePageMeta({ middleware: 'auth' })

const AGENT_SEEN_KEY = 'storno:agent:seen'
const DOWNLOAD_URL = 'https://get.storno.ro/agent'

const { t: $t } = useI18n()
useHead({ title: $t('remoteSigning.title') })
const toast = useToast()
const store = useRemoteSigningStore()
const authStore = useAuthStore()
const companyStore = useCompanyStore()
const { formatDate, formatDateTime } = useDate()
const { describeAgentError } = useAgentError()
const {
  agentVersion,
  agentLatestVersion,
  checkAgent,
  triggerAgentUpdate,
  getRemoteStatus,
  prepareRemote,
  enableRemote,
  unlockRemote,
  disableRemote,
  certDisplayName,
} = useAnafAgent()

// ── This computer (the local agent) ────────────────────────────────

/**
 * `unknown` until the person asks: a browser that never reached the agent would
 * otherwise send a request to a local address on every visit, which some
 * browsers answer with a local-network permission prompt.
 */
type LocalState = 'unknown' | 'checking' | 'absent' | 'outdated' | 'ready'
const localState = ref<LocalState>('unknown')
const remote = ref<LocalRemoteStatus | null>(null)
const enabling = ref(false)
const unlocking = ref(false)
const disabling = ref(false)
const updating = ref(false)
const showMfa = ref(false)
const disableOpen = ref(false)

async function checkLocal() {
  localState.value = 'checking'
  if (!await checkAgent()) {
    remote.value = null
    localState.value = 'absent'
    return
  }
  try {
    const status = await getRemoteStatus()
    remote.value = status
    localState.value = status ? 'ready' : 'outdated'
  }
  catch {
    remote.value = null
    localState.value = 'absent'
  }
}

async function updateAgent() {
  updating.value = true
  try {
    const target = agentLatestVersion.value
    const result = await triggerAgentUpdate()
    if (!result.success) {
      toast.add({ title: $t('remoteSigning.thisComputer.updateFailed'), description: result.message, color: 'error' })
      return
    }
    // The agent replaces itself and restarts; wait for the new one before asking again.
    const deadline = Date.now() + 45_000
    while (Date.now() < deadline) {
      await new Promise(r => setTimeout(r, 2000))
      if (await checkAgent() && (!target || agentVersion.value === target)) break
    }
    await checkLocal()
  }
  finally {
    updating.value = false
  }
}

/** Remote signing is on here, but for an agent id this account does not list. */
const enabledForOtherAccount = computed(() =>
  !!remote.value?.enabled && store.loaded && !store.loadFailed
  && !!remote.value.agentId && !store.agents.some(a => a.id === remote.value!.agentId),
)

/** The code a phone compares against before its first signature with this computer, from the local agent's own key. */
const localFingerprint = ref('')
watch(() => remote.value?.publicKey, async (key) => {
  if (!key) {
    localFingerprint.value = ''
    return
  }
  try {
    localFingerprint.value = await fingerprint(key)
  }
  catch {
    localFingerprint.value = ''
  }
}, { immediate: true })

async function enable(verificationToken?: string) {
  enabling.value = true
  try {
    let prepared: { publicKey: string, name: string, platform: string }
    try {
      prepared = await prepareRemote()
    }
    catch (err) {
      toast.add({ title: $t('remoteSigning.thisComputer.enableFailed'), description: describeAgentError(err).description, color: 'error' })
      return
    }

    let registered: Awaited<ReturnType<typeof store.registerAgent>>
    try {
      registered = await store.registerAgent(prepared, verificationToken)
    }
    catch (err) {
      const failure = err as RemoteSigningFailure
      if (failure.code === 'mfa_required') {
        showMfa.value = true
        return
      }
      const description = failure.code === 'PLAN_LIMIT' ? $t('remoteSigning.thisComputer.enablePlanLimit') : (failure.message ?? undefined)
      toast.add({ title: $t('remoteSigning.thisComputer.enableFailed'), description, color: 'error' })
      return
    }

    try {
      remote.value = await enableRemote({
        agentId: registered.agent.id,
        apiBase: useApiBase().replace(/\/api$/, ''),
        apiKey: registered.apiKey,
        apiTokenId: registered.apiTokenId,
        companyId: companyStore.currentCompanyId ?? null,
        organizationId: authStore.organization?.id ?? null,
      })
    }
    catch (err) {
      // The agent refused the key: do not leave a registered computer that can never answer.
      await store.removeAgent(registered.agent.id)
      toast.add({ title: $t('remoteSigning.thisComputer.enableFailed'), description: describeAgentError(err).description, color: 'error' })
      return
    }

    toast.add({ title: $t('remoteSigning.thisComputer.enabled'), color: 'success' })
    await store.fetchAgents()
    // The agent reports itself online on its first poll, a few seconds after switching on.
    setTimeout(() => store.fetchAgents(), 5000)
  }
  finally {
    enabling.value = false
  }
}

function onMfaVerified(verificationToken: string) {
  showMfa.value = false
  enable(verificationToken)
}

async function unlock() {
  unlocking.value = true
  try {
    remote.value = await unlockRemote()
    toast.add({ title: $t('remoteSigning.thisComputer.unlocked'), color: 'success' })
    setTimeout(() => store.fetchAgents(), 5000)
  }
  catch (err) {
    toast.add({ title: $t('remoteSigning.thisComputer.unlockFailed'), description: describeAgentError(err).description, color: 'error' })
  }
  finally {
    unlocking.value = false
  }
}

async function disable() {
  disabling.value = true
  try {
    let result: { agentId: string | null }
    try {
      result = await disableRemote()
    }
    catch (err) {
      toast.add({ title: $t('remoteSigning.thisComputer.disableFailed'), description: describeAgentError(err).description, color: 'error' })
      return
    }
    disableOpen.value = false
    const removed = result.agentId ? await store.removeAgent(result.agentId) : true
    if (removed) toast.add({ title: $t('remoteSigning.thisComputer.disabled'), color: 'success' })
    else toast.add({ title: $t('remoteSigning.thisComputer.disabled'), description: $t('remoteSigning.thisComputer.disableAccountFailed'), color: 'warning' })
    try {
      remote.value = await getRemoteStatus()
    }
    catch {
      remote.value = null
    }
    await store.fetchAgents()
  }
  finally {
    disabling.value = false
  }
}

// ── My computers ───────────────────────────────────────────────────

const disconnectTarget = ref<RemoteSigningAgent | null>(null)
const disconnectOpen = ref(false)
const disconnecting = ref(false)

function askDisconnect(agent: RemoteSigningAgent) {
  disconnectTarget.value = agent
  disconnectOpen.value = true
}

async function disconnect() {
  const agent = disconnectTarget.value
  if (!agent) return
  disconnecting.value = true
  const ok = await store.removeAgent(agent.id)
  disconnecting.value = false
  if (!ok) {
    toast.add({ title: $t('remoteSigning.agents.disconnectFailed'), color: 'error' })
    return
  }
  disconnectOpen.value = false
  toast.add({ title: $t('remoteSigning.agents.disconnected'), color: 'success' })
  // The agent learns it was disconnected on its next poll and switches itself off.
  if (remote.value?.agentId === agent.id) setTimeout(() => checkLocal(), 5000)
}

function platformLabel(platform: string): string {
  const key = `remoteSigning.agents.platform.${platform}`
  const text = $t(key)
  return text !== key ? text : platform
}

function certName(c: { subject: string, issuer: string }): string {
  return certDisplayName({ subject: c.subject, issuer: c.issuer } as any)
}

// ── Recent requests ────────────────────────────────────────────────

const downloadingId = ref<string | null>(null)

function stateColor(state: RemoteSignRequest['state']) {
  switch (state) {
    case 'signed': return 'success' as const
    case 'failed': return 'error' as const
    case 'expired': return 'warning' as const
    case 'pending':
    case 'claimed': return 'info' as const
    default: return 'neutral' as const
  }
}

function failureText(r: RemoteSignRequest): string | null {
  if (r.state !== 'failed') return null
  const key = `remoteSigning.sign.failure.${r.failure ?? 'unknown'}`
  const text = $t(key)
  return text !== key ? text : $t('remoteSigning.sign.failure.unknown')
}

function agentName(id: string): string | null {
  return store.agents.find(a => a.id === id)?.name ?? null
}

async function download(r: RemoteSignRequest, doc: RemoteSignDocument) {
  downloadingId.value = doc.id
  const ok = await store.downloadDocument(r.id, doc)
  downloadingId.value = null
  if (!ok) toast.add({ title: $t('remoteSigning.requests.downloadFailed'), color: 'error' })
}

// ── Signing from this browser ──────────────────────────────────────

const signOpen = ref(false)
watch(signOpen, (isOpen) => {
  if (!isOpen) store.fetchRequests()
})

// The status band of this computer: one tone, icon and text per state of the state machine.
type Tone = 'neutral' | 'success' | 'warning' | 'error'
const band = computed<{ tone: Tone, icon: string, title: string, hint: string, spin?: boolean }>(() => {
  const t = (k: string) => $t(`remoteSigning.thisComputer.${k}`)
  if (!store.available) return { tone: 'warning', icon: 'i-lucide-power', title: t('onTitle'), hint: t('planEndedHint') }
  switch (localState.value) {
    case 'unknown': return { tone: 'neutral', icon: 'i-lucide-monitor', title: t('title'), hint: t('notCheckedHint') }
    case 'checking': return { tone: 'neutral', icon: 'i-lucide-loader-circle', title: t('title'), hint: t('checking'), spin: true }
    case 'absent': return { tone: 'neutral', icon: 'i-lucide-monitor-off', title: t('absentTitle'), hint: t('absentHint') }
    case 'outdated': return { tone: 'warning', icon: 'i-lucide-circle-arrow-up', title: t('outdatedTitle'), hint: t('outdatedHint') }
  }
  if (!remote.value?.enabled) return { tone: 'neutral', icon: 'i-lucide-power-off', title: t('offTitle'), hint: t('description') }
  if (remote.value.locked) return { tone: 'error', icon: 'i-lucide-lock', title: t('lockedTitle'), hint: t('lockedHint') }
  return { tone: 'success', icon: 'i-lucide-shield-check', title: t('onTitle'), hint: t('onHint') }
})

const bandClass: Record<Tone, string> = {
  neutral: 'border-default bg-elevated/50',
  success: 'border-success/30 bg-success/5',
  warning: 'border-warning/30 bg-warning/5',
  error: 'border-error/30 bg-error/5',
}
const bandTile: Record<Tone, string> = {
  neutral: 'bg-elevated text-muted',
  success: 'bg-success/10 text-success',
  warning: 'bg-warning/10 text-warning',
  error: 'bg-error/10 text-error',
}

const requestColumns = [
  { accessorKey: 'state', header: $t('remoteSigning.requests.colStatus') },
  { id: 'documents', header: $t('remoteSigning.requests.colDocuments') },
  { accessorKey: 'createdAt', header: $t('remoteSigning.requests.colDate') },
]

// ── Loading ────────────────────────────────────────────────────────

let refreshTimer: ReturnType<typeof setInterval> | null = null

onMounted(async () => {
  await store.fetchAgents()
  // Also on the free plan: someone who was downgraded must still be able to switch this computer off.
  let seen = false
  try { seen = localStorage.getItem(AGENT_SEEN_KEY) === '1' } catch { seen = false }
  if (seen) checkLocal()
  if (!store.available) return
  store.fetchRequests()
  // `online` turns false about 20 seconds after a computer stops answering; keep the list close to that.
  refreshTimer = setInterval(() => {
    if (document.visibilityState === 'visible' && !signOpen.value) store.fetchAgents()
  }, 20_000)
})

onUnmounted(() => {
  if (refreshTimer) clearInterval(refreshTimer)
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('remoteSigning.description')">
      <div v-if="store.available" class="flex flex-col items-start gap-1">
        <UButton
          :label="$t('remoteSigning.sign.open')"
          icon="i-lucide-signature"
          :disabled="store.agents.length === 0"
          @click="signOpen = true"
        />
        <p v-if="store.agents.length === 0" class="text-xs text-muted">{{ $t('remoteSigning.sign.needAgent') }}</p>
      </div>
    </SettingsPageHeader>

    <div v-if="!store.loaded" class="space-y-4">
      <USkeleton class="h-40 w-full rounded-lg" />
      <USkeleton class="h-32 w-full rounded-lg" />
    </div>

    <SettingsCard v-else-if="store.loadFailed && !store.available">
      <div class="flex items-center gap-3">
        <UIcon name="i-lucide-circle-x" class="size-5 shrink-0 text-error" />
        <p class="flex-1 text-sm">{{ $t('remoteSigning.loadFailed') }}</p>
        <UButton size="sm" color="neutral" variant="outline" :label="$t('remoteSigning.retry')" @click="store.fetchAgents()" />
      </div>
    </SettingsCard>

    <template v-else>
      <!-- Free plan: the upgrade prompt; below it only what lets a downgraded user switch off and disconnect -->
      <SettingsCard v-if="!store.available" class="mb-4">
        <div class="flex items-start gap-3">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-elevated text-muted">
            <UIcon name="i-lucide-lock" class="size-5" />
          </span>
          <div>
            <p class="text-sm font-semibold text-highlighted">{{ $t('remoteSigning.plan.title') }}</p>
            <p class="text-sm text-muted">{{ $t('remoteSigning.plan.hint') }}</p>
            <UButton class="mt-3" to="/settings/billing" :label="$t('remoteSigning.plan.cta')" />
          </div>
        </div>
      </SettingsCard>

      <div v-if="store.available || remote?.enabled" class="mb-7 space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg border px-4 py-3.5" :class="bandClass[band.tone]">
          <div class="flex min-w-0 max-w-xl items-start gap-3">
            <span class="flex size-9 shrink-0 items-center justify-center rounded-lg" :class="bandTile[band.tone]">
              <UIcon :name="band.icon" class="size-5" :class="{ 'animate-spin': band.spin }" />
            </span>
            <div class="min-w-0">
              <p class="text-sm font-semibold text-highlighted">{{ band.title }}</p>
              <p class="text-[13px] text-muted">{{ band.hint }}</p>
              <p v-if="store.available && localState === 'ready' && remote?.enabled && !remote.locked && remote.lastSignedAt" class="mt-0.5 text-xs text-muted">
                {{ $t('remoteSigning.thisComputer.lastSigned', { date: formatDateTime(remote.lastSignedAt) }) }}
              </p>
            </div>
          </div>

          <div class="flex flex-wrap gap-2">
            <template v-if="!store.available">
              <UButton color="error" variant="outline" :label="$t('remoteSigning.thisComputer.disable')" @click="disableOpen = true" />
            </template>
            <template v-else-if="localState === 'unknown'">
              <UButton icon="i-lucide-search" color="neutral" variant="outline" :label="$t('remoteSigning.thisComputer.check')" @click="checkLocal" />
            </template>
            <template v-else-if="localState === 'absent'">
              <UButton :to="DOWNLOAD_URL" target="_blank" icon="i-lucide-download" color="neutral" variant="outline" :label="$t('remoteSigning.thisComputer.download')" />
              <UButton icon="i-lucide-refresh-cw" color="neutral" variant="ghost" :label="$t('remoteSigning.thisComputer.check')" @click="checkLocal" />
            </template>
            <template v-else-if="localState === 'outdated'">
              <UButton icon="i-lucide-download" :loading="updating" :label="$t('remoteSigning.thisComputer.update')" @click="updateAgent" />
              <UButton :to="DOWNLOAD_URL" target="_blank" color="neutral" variant="ghost" trailing-icon="i-lucide-arrow-up-right" :label="$t('remoteSigning.thisComputer.download')" />
            </template>
            <template v-else-if="remote">
              <UButton v-if="!remote.enabled" icon="i-lucide-power" :loading="enabling" :label="$t('remoteSigning.thisComputer.enable')" @click="enable()" />
              <template v-else-if="remote.locked">
                <UButton icon="i-lucide-lock-open" :loading="unlocking" :label="$t('remoteSigning.thisComputer.unlock')" @click="unlock" />
                <UButton color="error" variant="ghost" :label="$t('remoteSigning.thisComputer.disable')" @click="disableOpen = true" />
              </template>
              <UButton v-else color="error" variant="outline" :label="$t('remoteSigning.thisComputer.disable')" @click="disableOpen = true" />
            </template>
          </div>
        </div>

        <template v-if="store.available && localState === 'ready' && remote">
          <!-- Off: say what switching on means before offering it -->
          <div v-if="!remote.enabled" class="space-y-2">
            <p class="text-sm font-medium text-highlighted">{{ $t('remoteSigning.thisComputer.meansTitle') }}</p>
            <ul class="list-disc space-y-1 ps-5 text-sm text-muted">
              <li>{{ $t('remoteSigning.thisComputer.means.plugged') }}</li>
              <li>{{ $t('remoteSigning.thisComputer.means.pin') }}</li>
              <li>{{ $t('remoteSigning.thisComputer.means.wrongPin') }}</li>
              <li>{{ $t('remoteSigning.thisComputer.means.audit') }}</li>
              <li>{{ $t('remoteSigning.thisComputer.means.off') }}</li>
            </ul>
          </div>

          <UAlert v-if="remote.enabled && !remote.locked && enabledForOtherAccount" color="neutral" variant="subtle" icon="i-lucide-info" :description="$t('remoteSigning.thisComputer.otherAccount')" />

          <div v-if="remote.enabled && localFingerprint" class="space-y-1">
            <p class="text-sm font-medium text-highlighted">{{ $t('remoteSigning.thisComputer.fingerprint') }}</p>
            <p class="w-fit select-all rounded-md border border-default bg-elevated px-3 py-1.5 font-mono text-base tracking-wider text-highlighted">{{ localFingerprint }}</p>
            <p class="text-xs text-muted">{{ $t('remoteSigning.thisComputer.fingerprintHint') }}</p>
          </div>

          <UAlert
            v-if="remote.lastError"
            color="warning"
            variant="subtle"
            icon="i-lucide-alert-triangle"
            :title="$t('remoteSigning.thisComputer.lastError')"
            :description="remote.lastError"
          />
        </template>
      </div>

      <SettingsSection
        v-if="store.available || store.agents.length > 0"
        :title="$t('remoteSigning.agents.title')"
        :description="$t('remoteSigning.agents.description')"
      >
        <SettingsCard v-if="store.agents.length === 0">
          <p class="text-sm text-muted">{{ $t('remoteSigning.agents.empty') }}</p>
        </SettingsCard>
        <SettingsCard v-else rows>
          <SettingsRow v-for="agent in store.agents" :key="agent.id" :title="agent.name" icon="i-lucide-monitor">
            <template #badge>
              <span class="text-xs font-normal text-muted">{{ platformLabel(agent.platform) }}<template v-if="agent.version"> · {{ $t('remoteSigning.agents.version', { version: agent.version }) }}</template></span>
              <UBadge v-if="remote?.agentId === agent.id" color="primary" variant="subtle" size="sm">{{ $t('remoteSigning.agents.thisComputer') }}</UBadge>
            </template>
            <template #description>
              <div class="mt-1.5 flex flex-wrap items-center gap-1.5">
                <UBadge :color="agent.online ? 'success' : 'neutral'" variant="subtle" size="sm">
                  {{ agent.online ? $t('remoteSigning.agents.online') : $t('remoteSigning.agents.offline') }}
                </UBadge>
                <UBadge :color="agent.tokenPresent ? 'success' : 'warning'" variant="subtle" size="sm">
                  {{ agent.tokenPresent ? $t('remoteSigning.agents.tokenPresent') : $t('remoteSigning.agents.tokenMissing') }}
                </UBadge>
                <UBadge v-if="agent.locked" color="error" variant="subtle" size="sm">{{ $t('remoteSigning.agents.locked') }}</UBadge>
                <span v-if="!agent.online" class="text-xs text-muted">
                  {{ agent.lastSeenAt ? $t('remoteSigning.agents.lastSeen', { date: formatDateTime(agent.lastSeenAt) }) : $t('remoteSigning.agents.neverSeen') }}
                </span>
              </div>
              <ul v-if="agent.certificates.length" class="mt-1.5 space-y-0.5 text-[13px] text-muted">
                <li v-for="cert in agent.certificates" :key="cert.id" class="flex items-center gap-1.5">
                  <UIcon name="i-lucide-badge-check" class="size-3.5 shrink-0" />
                  <span class="truncate">{{ certName(cert) }}</span>
                  <span v-if="cert.notAfter" class="shrink-0 text-xs">· {{ $t('remoteSigning.agents.expires', { date: formatDate(cert.notAfter) }) }}</span>
                </li>
              </ul>
              <p v-else class="mt-1.5 text-[13px] text-muted">{{ $t('remoteSigning.agents.noCertificates') }}</p>
            </template>
            <UButton
              icon="i-lucide-unplug"
              color="error"
              variant="ghost"
              size="xs"
              :label="$t('remoteSigning.agents.disconnect')"
              @click="askDisconnect(agent)"
            />
          </SettingsRow>
        </SettingsCard>
      </SettingsSection>

      <SettingsSection
        v-if="store.available"
        :title="$t('remoteSigning.requests.title')"
        :description="$t('remoteSigning.requests.description')"
      >
        <template #aside>
          <UButton
            class="mt-3"
            icon="i-lucide-refresh-cw"
            color="neutral"
            variant="outline"
            size="sm"
            :loading="store.requestsLoading"
            :label="$t('remoteSigning.refresh')"
            @click="store.fetchRequests()"
          />
        </template>

        <SettingsTableCard>
          <UTable
            v-if="store.requests.length"
            :data="store.requests"
            :columns="requestColumns"
            :ui="settingsTableUi"
          >
            <template #state-cell="{ row }">
              <UBadge :color="stateColor(row.original.state)" variant="subtle" size="sm">
                {{ $t(`remoteSigning.requests.state.${row.original.state}`) }}
              </UBadge>
              <p v-if="failureText(row.original)" class="mt-1 whitespace-normal text-xs text-error">{{ failureText(row.original) }}</p>
            </template>
            <template #documents-cell="{ row }">
              <p class="mb-1 text-sm text-highlighted">{{ $t('remoteSigning.requests.documents', { count: row.original.documents.length }, row.original.documents.length) }}</p>
              <ul class="space-y-1">
                <li v-for="doc in row.original.documents" :key="doc.id" class="flex items-center gap-2 text-sm">
                  <UIcon name="i-lucide-file-text" class="size-4 shrink-0 text-muted" />
                  <span class="min-w-0 flex-1 truncate">{{ doc.signedName || doc.name }}</span>
                  <UButton
                    v-if="row.original.state === 'signed' && doc.signed"
                    icon="i-lucide-download"
                    size="xs"
                    color="neutral"
                    variant="ghost"
                    :aria-label="$t('remoteSigning.requests.download')"
                    :loading="downloadingId === doc.id"
                    @click="download(row.original, doc)"
                  />
                </li>
              </ul>
            </template>
            <template #createdAt-cell="{ row }">
              <span class="text-sm text-default">{{ formatDateTime(row.original.createdAt) }}</span>
              <p v-if="agentName(row.original.agentId)" class="text-xs text-muted">{{ agentName(row.original.agentId) }}</p>
            </template>
          </UTable>
          <UEmpty v-else variant="naked" icon="i-lucide-signature" :title="$t('remoteSigning.requests.empty')" class="py-10" />
        </SettingsTableCard>
      </SettingsSection>
    </template>

    <RemoteSigningSignSlideover v-if="store.available" v-model:open="signOpen" :local-remote="remote" />

    <SharedStepUpMfaModal v-model:open="showMfa" @verified="onMfaVerified" />

    <SharedConfirmModal
      v-model:open="disableOpen"
      :title="$t('remoteSigning.thisComputer.disableTitle')"
      :description="$t('remoteSigning.thisComputer.disableDescription')"
      icon="i-lucide-power-off"
      color="error"
      :confirm-label="$t('remoteSigning.thisComputer.disableConfirm')"
      :loading="disabling"
      @confirm="disable"
    />

    <SharedConfirmModal
      v-model:open="disconnectOpen"
      :title="$t('remoteSigning.agents.disconnectTitle')"
      :description="$t('remoteSigning.agents.disconnectDescription', { name: disconnectTarget?.name ?? '' })"
      icon="i-lucide-unplug"
      color="error"
      :confirm-label="$t('remoteSigning.agents.disconnect')"
      :loading="disconnecting"
      @confirm="disconnect"
    />
  </div>
</template>
