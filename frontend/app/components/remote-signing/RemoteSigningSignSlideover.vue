<script setup lang="ts">
/**
 * Signing from a device that is not the computer with the token: choose PDFs,
 * the computer and the certificate, type the PIN, then follow the request until
 * the computer has signed it.
 *
 * The PIN lives only in `pin` while the person types it. It is sealed to the
 * agent's key in this browser and cleared before the upload starts, so it is
 * never in a store, a log or an error report.
 */
import type { RemoteSignDocument, RemoteSignRequest, RemoteSigningAgent } from '~/types'
import type { RemoteSigningFailure } from '~/stores/remoteSigning'
import { buildRemoteSealedPayload, seal, sha256Hex } from '~/utils/remoteSigning'

const open = defineModel<boolean>('open', { default: false })

const { t: $t } = useI18n()
const toast = useToast()
const store = useRemoteSigningStore()
const { certDisplayName } = useAnafAgent()
const { formatDate } = useDate()

type Step = 'choose' | 'confirm' | 'progress'
const step = ref<Step>('choose')

const files = ref<File[]>([])
const fileErrors = ref<string[]>([])
const fileInput = ref<HTMLInputElement | null>(null)
const agentId = ref<string | undefined>(undefined)
const certificateId = ref<string | undefined>(undefined)
const visibility = ref<'saved' | 'none'>('saved')
const pin = ref('')
const sending = ref(false)
const sendError = ref<string | null>(null)

const current = ref<RemoteSignRequest | null>(null)
const cancelling = ref(false)
const downloadingId = ref<string | null>(null)

const maxMb = computed(() => Math.round(store.maxFileBytes / 1024 / 1024))

const agentItems = computed(() => store.agents.map(a => ({ label: a.name, value: a.id })))
const selectedAgent = computed<RemoteSigningAgent | null>(() => store.agents.find(a => a.id === agentId.value) ?? null)
const certificateItems = computed(() => (selectedAgent.value?.certificates ?? []).map(c => ({
  label: certificateLabel(c),
  value: c.id,
})))
const selectedCertificate = computed(() => selectedAgent.value?.certificates.find(c => c.id === certificateId.value) ?? null)

const visibilityItems = computed(() => [
  { label: $t('remoteSigning.sign.visibleSaved'), value: 'saved' },
  { label: $t('remoteSigning.sign.invisible'), value: 'none' },
])

function certificateLabel(c: { subject: string, issuer: string, notAfter: string | null }): string {
  const name = certDisplayName({ subject: c.subject, issuer: c.issuer } as any)
  return c.notAfter ? `${name} (${$t('remoteSigning.agents.expires', { date: formatDate(c.notAfter) })})` : name
}

function isUsable(a: RemoteSigningAgent): boolean {
  return a.online && !a.locked && a.certificates.length > 0
}

/** Why the chosen computer cannot sign now; the backend would refuse with the same reasons. */
const blockedReason = computed<string | null>(() => {
  const a = selectedAgent.value
  if (!a) return null
  if (a.locked) return $t('remoteSigning.sign.blocked.locked', { name: a.name })
  if (!a.online) return $t('remoteSigning.sign.blocked.offline', { name: a.name })
  if (a.certificates.length === 0) return $t('remoteSigning.sign.blocked.noCertificate', { name: a.name })
  return null
})

const canContinue = computed(() => files.value.length > 0 && !!selectedAgent.value && !!selectedCertificate.value && !blockedReason.value)
const canSubmit = computed(() => canContinue.value && pin.value.length > 0 && !sending.value)

watch(agentId, () => {
  const certs = selectedAgent.value?.certificates ?? []
  if (!certs.some(c => c.id === certificateId.value)) certificateId.value = certs[0]?.id
})

function reset() {
  stopPolling()
  step.value = 'choose'
  files.value = []
  fileErrors.value = []
  pin.value = ''
  sendError.value = null
  current.value = null
  visibility.value = 'saved'
  const preferred = store.agents.find(isUsable) ?? store.agents[0]
  agentId.value = preferred?.id
  certificateId.value = preferred?.certificates[0]?.id
}

watch(open, (isOpen) => {
  if (isOpen) {
    reset()
  }
  else {
    pin.value = ''
    stopPolling()
  }
})

// ── Files ──────────────────────────────────────────────────────────

function pickFiles() {
  fileInput.value?.click()
}

function onFilesPicked(event: Event) {
  const input = event.target as HTMLInputElement
  addFiles(Array.from(input.files ?? []))
  // Lets the same file be picked again after it was removed.
  input.value = ''
}

function addFiles(picked: File[]) {
  const errors: string[] = []
  const next = [...files.value]
  for (const file of picked) {
    const isPdf = file.type === 'application/pdf' || file.name.toLowerCase().endsWith('.pdf')
    if (!isPdf) {
      errors.push($t('remoteSigning.sign.notPdf', { name: file.name }))
      continue
    }
    if (file.size > store.maxFileBytes) {
      errors.push($t('remoteSigning.sign.tooLarge', { name: file.name, size: maxMb.value }))
      continue
    }
    if (next.length >= store.maxDocuments) {
      errors.push($t('remoteSigning.sign.tooMany', { max: store.maxDocuments }))
      break
    }
    next.push(file)
  }
  files.value = next
  fileErrors.value = errors
}

function removeFile(index: number) {
  files.value = files.value.filter((_, i) => i !== index)
  fileErrors.value = []
}

function formatSize(bytes: number): string {
  if (bytes < 1024 * 1024) return `${Math.max(1, Math.round(bytes / 1024))} KB`
  return `${(bytes / 1024 / 1024).toFixed(1)} MB`
}

// ── Sending ────────────────────────────────────────────────────────

function goConfirm() {
  if (!canContinue.value) return
  sendError.value = null
  step.value = 'confirm'
}

function goBack() {
  pin.value = ''
  sendError.value = null
  step.value = 'choose'
}

function errorText(failure: RemoteSigningFailure): string {
  const code = failure.code ?? (failure.status === 404 ? 'NOT_FOUND' : null)
  const key = code ? `remoteSigning.sign.errors.${code}` : null
  if (key) {
    const text = $t(key)
    if (text !== key) return text
  }
  return $t('remoteSigning.sign.errors.generic')
}

async function submit() {
  const agent = selectedAgent.value
  const certificate = selectedCertificate.value
  if (!canSubmit.value || !agent || !certificate) return
  sending.value = true
  sendError.value = null

  const requestId = crypto.randomUUID()
  let sealed: string
  let bodies: ArrayBuffer[]
  try {
    // The hashes must come from the exact bytes uploaded, so the same buffers go in the form.
    bodies = await Promise.all(files.value.map(f => f.arrayBuffer()))
    const hashes = await Promise.all(bodies.map(b => sha256Hex(b)))
    sealed = seal(buildRemoteSealedPayload(requestId, pin.value, hashes, store.ttlSeconds), agent.publicKey)
  }
  catch {
    pin.value = ''
    sendError.value = $t('remoteSigning.sign.sealFailed')
    sending.value = false
    return
  }
  // Sealed now: the clear PIN is not needed for anything else.
  pin.value = ''

  const form = new FormData()
  form.append('id', requestId)
  form.append('agentId', agent.id)
  form.append('certificateId', certificate.id)
  form.append('sealed', sealed)
  form.append('visible', visibility.value === 'none' ? '0' : '1')
  bodies.forEach((body, i) => {
    form.append('files[]', new Blob([body], { type: 'application/pdf' }), files.value[i]!.name)
  })

  try {
    current.value = await store.createRequest(form)
    step.value = 'progress'
    startPolling()
  }
  catch (err) {
    const failure = err as RemoteSigningFailure
    sendError.value = errorText(failure)
    // The computer's state changed under us: show the fresh state in the selector.
    if (['AGENT_LOCKED', 'AGENT_OFFLINE', 'CERTIFICATE_UNAVAILABLE'].includes(failure.code ?? '') || failure.status === 404) {
      store.fetchAgents()
    }
  }
  finally {
    sending.value = false
  }
}

// ── Progress ───────────────────────────────────────────────────────

const POLL_MS = 2000
let pollTimer: ReturnType<typeof setTimeout> | null = null
let clockTimer: ReturnType<typeof setInterval> | null = null
const now = ref(Date.now())

const isOpenState = computed(() => current.value?.state === 'pending' || current.value?.state === 'claimed')

function startPolling() {
  stopPolling()
  now.value = Date.now()
  clockTimer = setInterval(() => { now.value = Date.now() }, 1000)
  schedulePoll()
}

function schedulePoll() {
  pollTimer = setTimeout(poll, POLL_MS)
}

async function poll() {
  pollTimer = null
  const id = current.value?.id
  if (!id) return
  try {
    current.value = await store.fetchRequest(id)
  }
  catch {
    // A missed poll is retried on the next tick; the countdown keeps the person informed meanwhile.
  }
  if (isOpenState.value && open.value) schedulePoll()
  else stopPolling()
}

function stopPolling() {
  if (pollTimer) clearTimeout(pollTimer)
  if (clockTimer) clearInterval(clockTimer)
  pollTimer = null
  clockTimer = null
}

onBeforeUnmount(() => {
  pin.value = ''
  stopPolling()
})

const countdown = computed(() => {
  if (!current.value) return ''
  const left = Math.max(0, Math.round((new Date(current.value.expiresAt).getTime() - now.value) / 1000))
  return `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`
})

async function cancelCurrent() {
  if (!current.value) return
  cancelling.value = true
  try {
    current.value = await store.cancelRequest(current.value.id)
    toast.add({ title: $t('remoteSigning.sign.progress.cancelledToast'), color: 'success' })
  }
  catch (err) {
    const failure = err as RemoteSigningFailure
    toast.add({ title: failure.code === 'NOT_CANCELLABLE' ? $t('remoteSigning.sign.progress.cancelFailed') : $t('remoteSigning.sign.errors.generic'), color: 'warning' })
  }
  finally {
    cancelling.value = false
  }
}

const failureText = computed(() => {
  const f = current.value?.failure
  if (!f) return $t('remoteSigning.sign.failure.unknown')
  const key = `remoteSigning.sign.failure.${f}`
  const text = $t(key)
  return text !== key ? text : $t('remoteSigning.sign.failure.unknown')
})

/** The agent's own sentence adds detail, except where our text already says everything about the PIN. */
const agentMessage = computed(() => {
  const r = current.value
  if (!r?.message || r.failure === 'wrong-pin' || r.failure === 'locked') return null
  return r.message
})

async function download(doc: RemoteSignDocument) {
  if (!current.value) return
  downloadingId.value = doc.id
  const ok = await store.downloadDocument(current.value.id, doc)
  downloadingId.value = null
  if (!ok) toast.add({ title: $t('remoteSigning.requests.downloadFailed'), color: 'error' })
}

const progressView = computed(() => {
  switch (current.value?.state) {
    case 'pending': return { icon: 'i-lucide-hourglass', color: 'text-info', title: $t('remoteSigning.sign.progress.pending') }
    case 'claimed': return { icon: 'i-lucide-loader-circle', color: 'text-info animate-spin', title: $t('remoteSigning.sign.progress.claimed') }
    case 'signed': return { icon: 'i-lucide-circle-check', color: 'text-success', title: $t('remoteSigning.sign.progress.signed') }
    case 'expired': return { icon: 'i-lucide-timer-off', color: 'text-warning', title: $t('remoteSigning.sign.progress.expired') }
    case 'cancelled': return { icon: 'i-lucide-circle-slash', color: 'text-muted', title: $t('remoteSigning.sign.progress.cancelled') }
    default: return { icon: 'i-lucide-circle-x', color: 'text-error', title: $t('remoteSigning.sign.progress.failed') }
  }
})
</script>

<template>
  <USlideover v-model:open="open" :title="$t('remoteSigning.sign.title')" :ui="{ content: 'sm:max-w-lg' }">
    <template #body>
      <!-- Step 1: documents, computer, certificate, signature -->
      <div v-if="step === 'choose'" class="space-y-5">
        <UFormField :label="$t('remoteSigning.sign.files')" :description="$t('remoteSigning.sign.filesHint', { max: store.maxDocuments, size: maxMb })">
          <input ref="fileInput" type="file" accept="application/pdf,.pdf" multiple class="hidden" @change="onFilesPicked">
          <ul v-if="files.length" class="mb-2 divide-y divide-default rounded-md border border-default">
            <li v-for="(file, i) in files" :key="`${file.name}-${i}`" class="flex items-center gap-2 px-3 py-2 text-sm">
              <UIcon name="i-lucide-file-text" class="size-4 shrink-0 text-muted" />
              <span class="min-w-0 flex-1 truncate">{{ file.name }}</span>
              <span class="shrink-0 text-xs text-muted tabular-nums">{{ formatSize(file.size) }}</span>
              <UButton
                icon="i-lucide-x"
                variant="ghost"
                color="neutral"
                size="xs"
                :aria-label="$t('remoteSigning.sign.removeFile')"
                @click="removeFile(i)"
              />
            </li>
          </ul>
          <UButton
            v-if="files.length < store.maxDocuments"
            icon="i-lucide-file-plus"
            color="neutral"
            variant="outline"
            :label="files.length ? $t('remoteSigning.sign.addFiles') : $t('remoteSigning.sign.chooseFiles')"
            @click="pickFiles"
          />
          <ul v-if="fileErrors.length" class="mt-2 space-y-1 text-sm text-error">
            <li v-for="(e, i) in fileErrors" :key="i">{{ e }}</li>
          </ul>
        </UFormField>

        <UFormField v-if="store.agents.length > 1" :label="$t('remoteSigning.sign.computer')">
          <USelectMenu v-model="agentId" :items="agentItems" value-key="value" :search-input="false" class="w-full" />
        </UFormField>

        <UFormField v-if="(selectedAgent?.certificates.length ?? 0) > 1" :label="$t('remoteSigning.sign.certificate')">
          <USelectMenu v-model="certificateId" :items="certificateItems" value-key="value" :search-input="false" class="w-full" />
        </UFormField>

        <UFormField :label="$t('remoteSigning.sign.signature')">
          <URadioGroup v-model="visibility" :items="visibilityItems" />
        </UFormField>

        <UAlert
          v-if="blockedReason"
          color="warning"
          variant="subtle"
          icon="i-lucide-alert-triangle"
          :description="blockedReason"
        />
      </div>

      <!-- Step 2: review and PIN -->
      <div v-else-if="step === 'confirm'" class="space-y-5">
        <div class="space-y-2">
          <p class="text-sm font-medium text-highlighted">{{ $t('remoteSigning.sign.review') }}</p>
          <ul class="space-y-1 text-sm">
            <li v-for="(file, i) in files" :key="`${file.name}-${i}`" class="flex items-center gap-2">
              <UIcon name="i-lucide-file-text" class="size-4 shrink-0 text-muted" />
              <span class="min-w-0 break-all">{{ file.name }}</span>
            </li>
          </ul>
          <p class="text-sm text-muted">
            {{ $t('remoteSigning.sign.summary', { computer: selectedAgent?.name ?? '', certificate: selectedCertificate ? certificateLabel(selectedCertificate) : '' }) }}
            {{ visibility === 'none' ? $t('remoteSigning.sign.invisible') : $t('remoteSigning.sign.visibleSaved') }}.
          </p>
        </div>

        <form class="space-y-3" @submit.prevent="submit">
          <UFormField :label="$t('remoteSigning.sign.pin')" :description="$t('remoteSigning.sign.pinHint')">
            <UInput
              v-model="pin"
              type="password"
              autocomplete="off"
              name="remote-signing-pin"
              :disabled="sending"
              class="w-full"
              size="xl"
              autofocus
            />
          </UFormField>
          <UAlert color="warning" variant="subtle" icon="i-lucide-shield-alert" :description="$t('remoteSigning.sign.pinWarning')" />
          <UAlert v-if="blockedReason" color="warning" variant="subtle" icon="i-lucide-alert-triangle" :description="blockedReason" />
          <UAlert v-if="sendError" color="error" variant="subtle" icon="i-lucide-circle-x" :description="sendError" />
        </form>
      </div>

      <!-- Step 3: following the request -->
      <div v-else-if="current" class="space-y-5" aria-live="polite">
        <div class="flex items-start gap-3">
          <UIcon :name="progressView.icon" class="size-6 shrink-0" :class="progressView.color" />
          <div class="space-y-1">
            <p class="font-medium text-highlighted">{{ progressView.title }}</p>
            <p v-if="current.state === 'pending'" class="text-sm text-muted">
              {{ $t('remoteSigning.sign.progress.pendingHint', { time: countdown }) }}
            </p>
            <p v-else-if="current.state === 'claimed'" class="text-sm text-muted">{{ $t('remoteSigning.sign.progress.claimedHint') }}</p>
            <p v-else-if="current.state === 'expired'" class="text-sm text-muted">{{ $t('remoteSigning.sign.progress.expiredHint') }}</p>
            <template v-else-if="current.state === 'failed'">
              <p class="text-sm text-default">{{ failureText }}</p>
              <p v-if="agentMessage" class="text-sm text-muted">{{ agentMessage }}</p>
            </template>
          </div>
        </div>

        <ul class="divide-y divide-default rounded-md border border-default">
          <li v-for="doc in current.documents" :key="doc.id" class="flex items-center gap-2 px-3 py-2 text-sm">
            <UIcon name="i-lucide-file-text" class="size-4 shrink-0 text-muted" />
            <div class="min-w-0 flex-1">
              <p class="truncate">{{ doc.signedName || doc.name }}</p>
              <p v-if="doc.outcome === 'failed' && doc.message" class="text-xs text-error">{{ doc.message }}</p>
            </div>
            <UButton
              v-if="current.state === 'signed' && doc.signed"
              icon="i-lucide-download"
              size="xs"
              color="neutral"
              variant="outline"
              :label="$t('remoteSigning.requests.download')"
              :loading="downloadingId === doc.id"
              @click="download(doc)"
            />
            <UBadge v-else-if="current.state === 'signed' && !doc.signed" color="neutral" variant="subtle" size="sm">
              {{ $t('remoteSigning.sign.progress.documentFailed') }}
            </UBadge>
          </li>
        </ul>
      </div>
    </template>

    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <template v-if="step === 'choose'">
          <UButton variant="ghost" color="neutral" :label="$t('remoteSigning.cancel')" @click="open = false" />
          <UButton :label="$t('remoteSigning.continue')" :disabled="!canContinue" @click="goConfirm" />
        </template>
        <template v-else-if="step === 'confirm'">
          <UButton variant="ghost" color="neutral" :label="$t('remoteSigning.back')" :disabled="sending" @click="goBack" />
          <UButton icon="i-lucide-signature" :label="$t('remoteSigning.sign.submit')" :loading="sending" :disabled="!canSubmit" @click="submit" />
        </template>
        <template v-else>
          <UButton
            v-if="current?.state === 'pending'"
            color="error"
            variant="outline"
            :label="$t('remoteSigning.sign.progress.cancel')"
            :loading="cancelling"
            @click="cancelCurrent"
          />
          <UButton v-if="!isOpenState" variant="outline" color="neutral" :label="$t('remoteSigning.sign.progress.another')" @click="reset" />
          <UButton :label="$t('remoteSigning.close')" @click="open = false" />
        </template>
      </div>
    </template>
  </USlideover>
</template>
