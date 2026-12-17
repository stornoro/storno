import type { AgentCertificate, AnafProxyRequest, AnafProxyResponse, AgentMonitorEntry, LocalRemoteStatus } from '~/types'
import { AgentError, classifyAgentError } from './useAgentError'

const AGENT_BASE = 'https://agent.storno.ro:17394'

export function useAnafAgent() {
  const agentAvailable = ref(false)
  const agentVersion = ref<string | null>(null)
  const agentChecking = ref(false)
  const agentUpdateAvailable = ref(false)
  const agentLatestVersion = ref<string | null>(null)

  /** fetch() to the local agent; a connection failure becomes a typed error ("the agent is not running"), never a raw TypeError. */
  async function agentFetch(path: string, opts?: RequestInit): Promise<Response> {
    try {
      return await fetch(`${AGENT_BASE}${path}`, opts)
    } catch (err: any) {
      if (err?.name === 'AbortError' || err?.name === 'TimeoutError') {
        throw new AgentError('agent-timeout', `Storno Agent did not answer in time (${path})`, err?.message)
      }
      throw new AgentError('agent-offline', `Storno Agent is not reachable (${path})`, err?.message)
    }
  }

  /** The agent answered with an error: classify it (PIN, token, ANAF) so the UI can say what to do. */
  async function agentJson<T = any>(res: Response): Promise<T> {
    let data: any = null
    try { data = await res.json() } catch { data = null }
    if (!res.ok || (data && typeof data === 'object' && data.error && !('statusCode' in data) && !('results' in data))) {
      const message = String(data?.error ?? `Agent HTTP ${res.status}`)
      const details = typeof data?.details === 'string' ? data.details : undefined
      const code = classifyAgentError({ message: [message, details].filter(Boolean).join(' | ') })
      throw new AgentError(code === 'unknown' ? 'unknown' : code, details ? `${message}: ${details}` : message, details)
    }
    return data as T
  }

  async function checkAgent(): Promise<boolean> {
    if (!import.meta.client) return false
    agentChecking.value = true
    try {
      const res = await agentFetch('/health', {
        signal: AbortSignal.timeout(2000),
      })
      const data = await res.json()
      agentAvailable.value = data.status === 'ok'
      agentVersion.value = data.version ?? null
      agentUpdateAvailable.value = data.update?.available ?? false
      agentLatestVersion.value = data.update?.latest ?? null
      // Remembered per browser: the dashboard shows the agent's status only where it has answered before.
      if (agentAvailable.value) { try { localStorage.setItem('storno:agent:seen', '1') } catch { /* private mode */ } }
      return agentAvailable.value
    } catch {
      agentAvailable.value = false
      agentVersion.value = null
      agentUpdateAvailable.value = false
      agentLatestVersion.value = null
      return false
    } finally {
      agentChecking.value = false
    }
  }

  async function triggerAgentUpdate(): Promise<{ success: boolean; message: string }> {
    try {
      const res = await agentFetch('/update', {
        method: 'POST',
        headers: { 'X-Storno-Agent': '1' },
        signal: AbortSignal.timeout(60_000),
      })
      return await res.json()
    } catch (err) {
      return { success: false, message: (err as Error).message }
    }
  }

  /** Name of the OS secure store the agent keeps PINs in (null until an agent ≥ 1.7.8 answered). */
  const agentSecretStore = useState<string | null>('agent-secret-store', () => null)
  /** Certificates the agent has a remembered PIN for (filled by listCertificates / hasStoredPin). */
  const pinStoredIds = useState<string[]>('agent-pin-stored-ids', () => [])
  function markPinStored(certificateId: string, stored: boolean) {
    const rest = pinStoredIds.value.filter(id => id !== certificateId)
    pinStoredIds.value = stored ? [...rest, certificateId] : rest
  }
  /** Certificates that take no PIN (cloud: the vendor app approves; software: Windows guards the key), as reported by agent ≥ 1.8.0. */
  const pinlessIds = useState<string[]>('agent-pinless-ids', () => [])
  function isPinlessCertificate(certificateId: string): boolean {
    return pinlessIds.value.includes(certificateId)
  }
  function isPinlessCert(cert: Pick<AgentCertificate, 'kind'>): boolean {
    return cert.kind === 'cloud' || cert.kind === 'software'
  }

  async function listCertificates(): Promise<AgentCertificate[]> {
    const res = await agentFetch('/certificates', {
      signal: AbortSignal.timeout(5000),
    })
    const data = await res.json()
    if (typeof data.secretStore === 'string') agentSecretStore.value = data.secretStore
    const certs: AgentCertificate[] = data.certificates ?? []
    for (const c of certs) markPinStored(c.id, !!c.pinStored)
    pinlessIds.value = certs.filter(isPinlessCert).map(c => c.id)
    return certs
  }

  /** Every ANAF call with the certificate needs the token PIN: never fall back to "no PIN". */
  const PIN_REQUIRED_MESSAGE = 'PIN-ul certificatului lipseste. Introdu PIN-ul in Companie → ANAF → Agent si salveaza preferinta (este retinut pe acest calculator), apoi reia operatiunea.'
  /**
   * The PIN to send: the one given, the one kept for this browser session, or
   * `undefined` when the agent remembers it in the OS secure store and fills it
   * in itself. Throws when none of these exists.
   */
  async function requirePin(certificateId: string, pin?: string): Promise<string | undefined> {
    const value = pin || getSavedPin(certificateId)
    if (value) return value
    if (isPinlessCertificate(certificateId)) return undefined
    if (await hasStoredPin(certificateId)) return undefined
    // The list may not have been loaded in this tab yet: ask the agent what kind of certificate this is.
    try {
      await listCertificates()
      if (isPinlessCertificate(certificateId)) return undefined
    } catch {
      // agent offline: the caller's own request fails with a typed error
    }
    throw new Error(PIN_REQUIRED_MESSAGE)
  }

  /**
   * Can an operation with this certificate go ahead without asking for a PIN now?
   * Yes when the browser session holds it, when the agent remembers it in the OS
   * secure store, or when the certificate takes no PIN at all (cloud / software).
   * Pages must use this instead of getSavedPin() alone before opening a "no PIN" dialog.
   */
  async function pinAvailable(certificateId: string): Promise<boolean> {
    if (getSavedPin(certificateId)) return true
    if (isPinlessCertificate(certificateId)) return true
    if (await hasStoredPin(certificateId)) return true
    try {
      await listCertificates()
      return isPinlessCertificate(certificateId)
    } catch {
      return false
    }
  }

  /** Does the agent keep this certificate's PIN? Older agents (no /pin route) and an offline agent answer no. */
  async function hasStoredPin(certificateId: string): Promise<boolean> {
    if (pinStoredIds.value.includes(certificateId)) return true
    try {
      const res = await agentFetch(`/pin/${encodeURIComponent(certificateId)}`, { signal: AbortSignal.timeout(3000) })
      if (!res.ok) return false
      const data = await res.json()
      if (typeof data.store === 'string') agentSecretStore.value = data.store
      if (data.stored) {
        markPinStored(certificateId, true)
        return true
      }
    } catch {
      // agent offline: the caller's own request fails with a typed error
    }
    return false
  }

  /** Remember the PIN on this computer: the agent checks it on the token, then keeps it in the OS secure store. */
  async function storePinOnAgent(certificateId: string, pin: string): Promise<{ stored: boolean, store?: string, unsupported?: boolean, error?: string }> {
    const res = await agentFetch('/pin', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Storno-Agent': '1' },
      body: JSON.stringify({ certificateId, pin }),
      signal: AbortSignal.timeout(90_000), // PKCS#11 middleware can take ~15 s to log in
    })
    if (res.status === 404) return { stored: false, unsupported: true }
    let data: any = null
    try { data = await res.json() } catch { data = null }
    if (!res.ok || !data?.stored) return { stored: false, error: data?.error || `Agent HTTP ${res.status}` }
    if (typeof data.store === 'string') agentSecretStore.value = data.store
    markPinStored(certificateId, true)
    return { stored: true, store: data.store }
  }

  /** Delete the remembered PIN from the agent's secure store (and from this browser session). */
  async function forgetPinOnAgent(certificateId: string): Promise<boolean> {
    clearPin(certificateId)
    markPinStored(certificateId, false)
    try {
      const res = await agentFetch(`/pin/${encodeURIComponent(certificateId)}`, {
        method: 'DELETE',
        headers: { 'X-Storno-Agent': '1' },
        signal: AbortSignal.timeout(10_000),
      })
      return res.ok
    } catch {
      return false
    }
  }

  async function proxyToAnaf(req: AnafProxyRequest): Promise<AnafProxyResponse> {
    const payload = { ...req, pin: await requirePin(req.certificateId, req.pin) }

    const res = await agentFetch('/proxy', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Storno-Agent': '1',
      },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(130_000), // 120s for PIN + buffer
    })
    return await agentJson<AnafProxyResponse>(res)
  }

  /**
   * Batch multiple requests through the agent sequentially.
   * The first request authenticates (PIN/cert), subsequent reuse the session.
   * Avoids multiple PIN prompts for parallel downloads.
   */
  async function batchProxyToAnaf(requests: AnafProxyRequest[]): Promise<AnafProxyResponse[]> {
    if (requests.length === 0) return []

    const pin = await requirePin(requests[0]!.certificateId, requests[0]!.pin)
    const enriched = requests.map((req) => ({ ...req, pin: req.pin || pin }))

    const res = await agentFetch('/batch', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Storno-Agent': '1',
      },
      body: JSON.stringify({ requests: enriched }),
      signal: AbortSignal.timeout(enriched.length * 30_000 + 30_000),
    })
    const data = await agentJson<{ results?: any[] }>(res)
    return (data.results ?? []).map((r: any) => ({
      index: r.index,
      statusCode: r.statusCode,
      headers: r.headers,
      body: r.body,
      bodyEncoding: r.bodyEncoding,
    }))
  }

  async function signAndSubmit(req: {
    pdf: string
    certificateId: string
    pin?: string
    uploadUrl: string
    uploadHeaders: Record<string, string>
    uploadContentType?: string
    uploadMode?: 'raw' | 'multipart'
    uploadField?: string
    fileName?: string
    sessionUrl?: string
  }): Promise<AnafProxyResponse> {
    const payload = { ...req, pin: await requirePin(req.certificateId, req.pin) }

    const res = await agentFetch('/sign-and-submit', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'X-Storno-Agent': '1',
      },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(180_000), // 3 min: signing + upload + PIN
    })
    return await res.json()
  }

  async function submitViaAgent(declarationId: string, certificateId: string): Promise<any> {
    const { get, post } = useApi()

    // Step 1: Prepare — get unsigned PDF, ANAF token, URL
    const prepared = await get<{
      pdfBase64: string
      anafUrl: string
      anafToken: string
      declarationType: string
      cif: string
      uploadMode?: 'raw' | 'multipart'
      uploadField?: string
      fileName?: string
      sessionUrl?: string
    }>(`/v1/declarations/${declarationId}/prepare`)

    // Step 2: Sign PDF + upload to ANAF via agent (e-guvernare portal, multipart)
    const anafResponse = await signAndSubmit({
      pdf: prepared.pdfBase64,
      certificateId,
      uploadUrl: prepared.anafUrl,
      uploadHeaders: prepared.uploadMode === 'multipart' ? {} : { 'Authorization': `Bearer ${prepared.anafToken}` },
      uploadContentType: 'application/pdf',
      uploadMode: prepared.uploadMode,
      uploadField: prepared.uploadField,
      fileName: prepared.fileName,
      sessionUrl: prepared.sessionUrl,
    })

    // Check for agent-level errors
    if ((anafResponse as any).error) {
      throw new Error((anafResponse as any).error)
    }

    // Step 3: Send ANAF response back to server
    return await post(`/v1/declarations/${declarationId}/agent-result`, {
      statusCode: anafResponse.statusCode,
      headers: anafResponse.headers,
      body: anafResponse.body,
    })
  }

  interface PreparedItem {
    declarationId: string
    pdfBase64: string
    anafUrl: string
    anafToken: string
    declarationType: string
    cif: string
  }

  interface BulkSignedResult {
    declarationId: string
    statusCode: number
    headers: Record<string, string>
    body: string
    error?: string
  }

  type BulkPhase = 'preparing' | 'signing' | 'submitting'

  interface BulkProgress {
    phase: BulkPhase
    current: number
    total: number
  }

  interface BulkSubmitResult {
    processed: number
    errors: Array<{ declarationId: string; error: string }>
    /** Items that failed during signing — can be retried */
    retryableIds: string[]
  }

  async function bulkSubmitViaAgent(
    ids: string[],
    certificateId: string,
    onProgress?: (progress: BulkProgress) => void,
  ): Promise<BulkSubmitResult> {
    const { post } = useApi()

    // ── Phase 1: Prepare ──────────────────────────────────────────
    onProgress?.({ phase: 'preparing', current: 0, total: ids.length })

    const prepared = await post<{
      items: PreparedItem[]
      errors: Array<{ declarationId: string; error: string }>
    }>('/v1/declarations/batch-prepare', { ids })

    if (!prepared.items.length) {
      return { processed: 0, errors: prepared.errors, retryableIds: [] }
    }

    // ── Phase 2: Sign + Upload — one by one via /sign-and-submit for per-item progress ──
    const signed: BulkSignedResult[] = []
    const signErrors: Array<{ declarationId: string; error: string }> = []
    const retryableIds: string[] = []

    for (let i = 0; i < prepared.items.length; i++) {
      const item = prepared.items[i]
      if (!item) continue
      onProgress?.({ phase: 'signing', current: i + 1, total: prepared.items.length })

      try {
        const result = await signAndSubmit({
          pdf: item.pdfBase64,
          certificateId,
          uploadUrl: item.anafUrl,
          uploadHeaders: {
            'Authorization': `Bearer ${item.anafToken}`,
          },
          uploadContentType: 'application/pdf',
        })

        // Check for agent-level errors (PIN, signing)
        if ((result as any).error) {
          const error = (result as any).error
          signErrors.push({ declarationId: item.declarationId, error })
          retryableIds.push(item.declarationId)
          // PIN error — stop batch
          if ((result as any).pinError) break
          continue
        }

        signed.push({
          declarationId: item.declarationId,
          statusCode: result.statusCode,
          headers: result.headers,
          body: result.body,
        })
      } catch (err) {
        signErrors.push({ declarationId: item.declarationId, error: (err as Error).message })
        retryableIds.push(item.declarationId)
      }
    }

    if (!signed.length) {
      return { processed: 0, errors: [...prepared.errors, ...signErrors], retryableIds }
    }

    // ── Phase 3: Submit signed results to server ──────────────────
    onProgress?.({ phase: 'submitting', current: 0, total: signed.length })

    const batchResult = await post<{
      processed: number
      errors: Array<{ declarationId: string; error: string }>
    }>('/v1/declarations/batch-agent-result', { results: signed })

    return {
      processed: batchResult.processed,
      errors: [...prepared.errors, ...signErrors, ...batchResult.errors],
      retryableIds,
    }
  }

  async function checkStatusViaAgent(declarationId: string, certificateId: string): Promise<any> {
    const { get, post } = useApi()

    // Prepare for status check
    const prepared = await get<{
      anafUrl: string
      anafToken: string
      declarationType: string
      cif: string
    }>(`/v1/declarations/${declarationId}/prepare?operation=listMessages`)

    // Proxy through agent
    const anafResponse = await proxyToAnaf({
      url: prepared.anafUrl,
      method: 'GET',
      headers: {
        'Authorization': `Bearer ${prepared.anafToken}`,
      },
      body: '',
      certificateId,
    })

    return anafResponse
  }

  async function syncViaAgent(year: number, certificateId: string): Promise<{ created: number; updated: number }> {
    const { post } = useApi()

    // Step 1: Get ANAF URL + token for listaMesaje
    const prepared = await post<{
      anafUrl: string
      anafToken: string
      year: number
      cif: string
    }>('/v1/declarations/sync-prepare', { year })

    // Step 2: Proxy listaMesaje through agent
    const messagesResponse = await proxyToAnaf({
      url: prepared.anafUrl,
      method: 'GET',
      headers: { 'Authorization': `Bearer ${prepared.anafToken}` },
      body: '',
      certificateId,
    })

    // Step 3: Send ANAF response to backend for processing
    // Backend downloads recipisas server-side (descarcare only needs Bearer token, not mTLS)
    const result = await post<{
      stats: { created: number; updated: number }
    }>('/v1/declarations/sync-agent-result', {
      statusCode: messagesResponse.statusCode,
      body: messagesResponse.body,
      year,
    })

    return result.stats
  }

  /**
   * SPV inbox sync: list every ANAF message for the company (somatii,
   * decizii, notificari, recipise...) through the agent, let the backend
   * archive + classify them, then fetch the PDFs it still needs. Both the
   * listing and every download require the certificate (mTLS).
   */
  async function syncSpvViaAgent(
    certificateId: string,
    days = 60,
    onProgress?: (done: number, total: number) => void,
  ): Promise<{ created: number; skipped: number; received: number; downloaded: number; failed: number }> {
    const { post } = useApi()

    const prepared = await post<{ anafUrl: string; cif: string; days: number }>('/v1/spv/sync-prepare', { days })

    const listing = await proxyToAnaf({
      url: prepared.anafUrl,
      method: 'GET',
      headers: {},
      body: '',
      certificateId,
    })

    const result = await post<{
      stats: { created: number; skipped: number; received: number }
      documents: Array<{ documentId: string; anafUrl: string; messageType: string }>
    }>('/v1/spv/sync-agent-result', {
      statusCode: listing.statusCode,
      body: listing.body,
    })

    let downloaded = 0
    let failed = 0
    const docs = result.documents ?? []
    // The agent fetches a whole chunk in one curl process (token initialised once),
    // then the PDFs are uploaded to Storno a few at a time.
    const CHUNK = 25
    const UPLOAD_CONCURRENCY = 4
    for (let i = 0; i < docs.length; i += CHUNK) {
      const chunk = docs.slice(i, i + CHUNK)
      const responses = await batchProxyToAnaf(chunk.map(d => ({
        url: d.anafUrl,
        method: 'GET',
        headers: {},
        body: '',
        certificateId,
      })))
      const byIndex = new Map<number, AnafProxyResponse>()
      responses.forEach((r: any, idx: number) => byIndex.set(typeof r?.index === 'number' ? r.index : idx, r))
      let cursor = 0
      const worker = async () => {
        while (cursor < chunk.length) {
          const j = cursor++
          const res = byIndex.get(j)
          try {
            await post(`/v1/spv/documents/${chunk[j]!.documentId}/agent-document`, {
              statusCode: res?.statusCode ?? 502,
              body: res?.body ?? '',
              bodyEncoding: res?.bodyEncoding,
            })
            downloaded++
          } catch {
            failed++
          }
        }
      }
      await Promise.all(Array.from({ length: Math.min(UPLOAD_CONCURRENCY, chunk.length) }, worker))
      onProgress?.(Math.min(i + CHUNK, docs.length), docs.length)
    }

    return { ...result.stats, downloaded, failed }
  }

  async function refreshStatusesViaAgent(certificateId: string): Promise<{ accepted: number; rejected: number }> {
    const { post } = useApi()

    // Step 1: Get ANAF URL + token for listaMesaje
    const prepared = await post<{
      anafUrl: string
      anafToken: string
      cif: string
    }>('/v1/declarations/refresh-prepare')

    // Step 2: Proxy listaMesaje through agent
    const messagesResponse = await proxyToAnaf({
      url: prepared.anafUrl,
      method: 'GET',
      headers: { 'Authorization': `Bearer ${prepared.anafToken}` },
      body: '',
      certificateId,
    })

    // Step 3: Send ANAF response to backend for processing
    // Backend downloads recipisas server-side (descarcare only needs Bearer token, not mTLS)
    const result = await post<{
      stats: { accepted: number; rejected: number }
    }>('/v1/declarations/refresh-agent-result', {
      statusCode: messagesResponse.statusCode,
      body: messagesResponse.body,
    })

    return result.stats
  }

  function getPreferredCertId(companyId: string): string | null {
    if (!import.meta.client) return null
    return localStorage.getItem(`storno:agent:cert:${companyId}`)
  }

  function setPreferredCertId(companyId: string, certId: string) {
    if (!import.meta.client) return
    localStorage.setItem(`storno:agent:cert:${companyId}`, certId)
  }

  function getSavedPin(certId: string): string | null {
    if (!import.meta.client) return null
    return sessionStorage.getItem(`storno:agent:pin:${certId}`)
  }

  function savePin(certId: string, pin: string) {
    if (!import.meta.client) return
    if (pin) {
      sessionStorage.setItem(`storno:agent:pin:${certId}`, pin)
    } else {
      sessionStorage.removeItem(`storno:agent:pin:${certId}`)
    }
  }

  function clearPin(certId: string) {
    if (!import.meta.client) return
    sessionStorage.removeItem(`storno:agent:pin:${certId}`)
  }

  async function tryAutoStart(): Promise<boolean> {
    if (!import.meta.client) return false

    // Fire custom protocol to start the agent
    const a = document.createElement('a')
    a.href = 'storno-agent://start'
    a.style.display = 'none'
    document.body.appendChild(a)
    a.click()
    document.body.removeChild(a)

    // Poll /health for up to 15 seconds
    const deadline = Date.now() + 15_000
    while (Date.now() < deadline) {
      await new Promise(r => setTimeout(r, 1500))
      const ok = await checkAgent()
      if (ok) return true
    }
    return false
  }

  function certDisplayName(cert: AgentCertificate): string {
    const cn = cert.subject.match(/CN=([^,]+)/)?.[1] ?? cert.subject
    return cn.replace(/\b\w+/g, w => w.charAt(0).toUpperCase() + w.slice(1).toLowerCase())
  }

  function certIssuerShort(cert: AgentCertificate): string {
    return cert.issuer.match(/CN=([^,]+)/)?.[1] ?? cert.issuer
  }

  function certExpiry(cert: AgentCertificate): string | null {
    if (!cert.notAfter) return null
    const d = new Date(cert.notAfter)
    if (isNaN(d.getTime())) return null
    return `${d.getMonth() + 1}/${d.getDate()}/${d.getFullYear()}`
  }

  /**
   * Send a request ("solicitare") to ANAF SPV through the agent: Storno builds the
   * cerere URL, the agent GETs it with the certificate, Storno records id_solicitare.
   */
  async function requestSpvViaAgent(certificateId: string, type: string, params: Record<string, string>): Promise<any> {
    const { post } = useApi()
    const prepared = await post<{ requestId: string, channel: 'ws' | 'web', anafUrl: string | null, form: { cif: string, tipDocument: string, params: Record<string, string> } | null }>('/v1/spv/requests/prepare', { type, params })
    let res: AnafProxyResponse
    if (prepared.channel === 'web' && prepared.form) {
      // Types the web service does not implement: the agent fills the SPV website form with the certificate.
      const r = await agentFetch('/spv-web-request', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-Storno-Agent': '1' },
        body: JSON.stringify({ certificateId, pin: await requirePin(certificateId), cif: prepared.form.cif, tipDocument: prepared.form.tipDocument, params: prepared.form.params }),
        signal: AbortSignal.timeout(180_000),
      })
      const data = await r.json()
      if (data.error) throw new Error(data.error)
      res = data
    } else {
      res = await proxyToAnaf({ url: prepared.anafUrl!, method: 'GET', headers: {}, body: '', certificateId })
    }
    return await post(`/v1/spv/requests/${prepared.requestId}/agent-result`, { statusCode: res.statusCode, body: res.body })
  }

  // ── Unattended SPV monitor (PIN + API key stored by the agent in the OS secret store) ──
  async function getMonitorStatus(): Promise<AgentMonitorEntry[]> {
    const res = await agentFetch('/monitor', { signal: AbortSignal.timeout(5000) })
    if (!res.ok) return []
    const data = await res.json()
    return data.entries ?? []
  }

  async function enrollMonitor(input: {
    companyId: string
    organizationId?: string | null
    cif: string
    name?: string
    certificateId: string
    /** Optional when the agent already remembers the PIN of this certificate (agent ≥ 1.7.8). */
    pin?: string
    apiKey: string
    apiTokenId?: string | null
    apiBase: string
    intervalHours?: number
  }): Promise<AgentMonitorEntry> {
    const res = await agentFetch('/monitor', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Storno-Agent': '1' },
      body: JSON.stringify(input),
      signal: AbortSignal.timeout(15000),
    })
    const data = await res.json()
    if (!res.ok) throw new Error(data.error || 'Agent monitor enroll failed')
    return data.entry
  }

  async function unenrollMonitor(companyId: string): Promise<{ removed: boolean, apiTokenId: string | null }> {
    const res = await agentFetch(`/monitor/${companyId}`, {
      method: 'DELETE',
      headers: { 'X-Storno-Agent': '1' },
      signal: AbortSignal.timeout(10000),
    })
    const data = await res.json()
    if (!res.ok) throw new Error(data.error || 'Agent monitor unenroll failed')
    return { removed: !!data.removed, apiTokenId: data.apiTokenId ?? null }
  }

  async function runMonitor(companyId: string): Promise<{ entry: AgentMonitorEntry | null, error?: string }> {
    const res = await agentFetch(`/monitor/${companyId}/run`, {
      method: 'POST',
      headers: { 'X-Storno-Agent': '1' },
      signal: AbortSignal.timeout(10 * 60 * 1000),
    })
    const data = await res.json()
    return { entry: data.entry ?? null, error: res.ok ? undefined : (data.error || 'Sync failed') }
  }

  // ── Remote signing (agent ≥ 1.11.0). These routes answer only a browser on the computer that runs the agent. ──

  /** The agent's remote signing state, or null when the agent is older than 1.11.0 and has no such route. */
  async function getRemoteStatus(): Promise<LocalRemoteStatus | null> {
    const res = await agentFetch('/remote', { signal: AbortSignal.timeout(5000) })
    if (res.status === 404) return null
    return await agentJson<LocalRemoteStatus>(res)
  }

  async function remotePost<T>(path: string, body?: unknown): Promise<T> {
    const res = await agentFetch(path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Storno-Agent': '1' },
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: AbortSignal.timeout(15_000),
    })
    return await agentJson<T>(res)
  }

  function prepareRemote() {
    return remotePost<{ publicKey: string, name: string, platform: string }>('/remote/prepare')
  }

  function enableRemote(input: { agentId: string, apiBase: string, apiKey: string, apiTokenId: string | null, companyId: string | null, organizationId: string | null }) {
    return remotePost<LocalRemoteStatus>('/remote', input)
  }

  function unlockRemote() {
    return remotePost<LocalRemoteStatus>('/remote/unlock')
  }

  function disableRemote() {
    return remotePost<{ apiTokenId: string | null, agentId: string | null }>('/remote/disable')
  }

  return {
    agentAvailable,
    agentVersion,
    agentChecking,
    agentUpdateAvailable,
    agentLatestVersion,
    checkAgent,
    listCertificates,
    proxyToAnaf,
    batchProxyToAnaf,
    signAndSubmit,
    submitViaAgent,
    bulkSubmitViaAgent,
    checkStatusViaAgent,
    syncViaAgent,
    syncSpvViaAgent,
    requestSpvViaAgent,
    getMonitorStatus,
    enrollMonitor,
    unenrollMonitor,
    runMonitor,
    getRemoteStatus,
    prepareRemote,
    enableRemote,
    unlockRemote,
    disableRemote,
    refreshStatusesViaAgent,
    getPreferredCertId,
    setPreferredCertId,
    getSavedPin,
    savePin,
    clearPin,
    agentSecretStore,
    hasStoredPin,
    pinAvailable,
    isPinlessCertificate,
    isPinlessCert,
    storePinOnAgent,
    forgetPinOnAgent,
    tryAutoStart,
    triggerAgentUpdate,
    certDisplayName,
    certIssuerShort,
    certExpiry,
  }
}
