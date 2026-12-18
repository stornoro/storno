import { defineStore } from 'pinia'
import type { RemoteSigningAgent, RemoteSigningAgentsResponse, RemoteSignDocument, RemoteSignRequest } from '~/types'

/** A failed call, reduced to what the page needs to pick a text: the backend's `code` and its `error` sentence. */
export interface RemoteSigningFailure {
  status: number | null
  code: string | null
  message: string | null
}

function failureOf(err: any): RemoteSigningFailure {
  const data = err?.data ?? err?.response?._data
  return {
    status: err?.response?.status ?? err?.status ?? null,
    code: typeof data?.code === 'string' ? data.code : (data?.error === 'mfa_required' ? 'mfa_required' : null),
    message: typeof data?.error === 'string' ? data.error : null,
  }
}

export const useRemoteSigningStore = defineStore('remoteSigning', () => {
  const available = ref(false)
  const ttlSeconds = ref(180)
  const maxDocuments = ref(10)
  const maxFileBytes = ref(15 * 1024 * 1024)
  const maxTotalBytes = ref(20 * 1024 * 1024)
  const agents = ref<RemoteSigningAgent[]>([])
  const loading = ref(false)
  const loaded = ref(false)
  const loadFailed = ref(false)

  const requests = ref<RemoteSignRequest[]>([])
  const requestsLoading = ref(false)

  async function fetchAgents(): Promise<void> {
    const { get } = useApi()
    loading.value = true
    try {
      const res = await get<RemoteSigningAgentsResponse>('/v1/remote-signing/agents')
      available.value = res.available
      ttlSeconds.value = res.ttlSeconds
      maxDocuments.value = res.maxDocuments
      maxFileBytes.value = res.maxFileBytes
      // Older backends do not send it; keep the default rather than allow everything.
      if (typeof res.maxTotalBytes === 'number') maxTotalBytes.value = res.maxTotalBytes
      agents.value = res.data
      loadFailed.value = false
    }
    catch {
      loadFailed.value = true
    }
    finally {
      loading.value = false
      loaded.value = true
    }
  }

  async function registerAgent(body: { publicKey: string, name: string, platform: string }, verificationToken?: string): Promise<{ agent: RemoteSigningAgent, apiKey: string, apiTokenId: string | null }> {
    const { post } = useApi()
    try {
      return await post('/v1/remote-signing/agents', verificationToken ? { ...body, verification_token: verificationToken } : body)
    }
    catch (err) {
      throw failureOf(err)
    }
  }

  /** A 404 counts as done: the agent is already gone from the account. */
  async function removeAgent(id: string): Promise<boolean> {
    const { del } = useApi()
    try {
      await del(`/v1/remote-signing/agents/${id}`)
    }
    catch (err) {
      if (failureOf(err).status !== 404) return false
    }
    agents.value = agents.value.filter(a => a.id !== id)
    return true
  }

  async function fetchRequests(): Promise<void> {
    const { get } = useApi()
    requestsLoading.value = true
    try {
      const res = await get<{ data: RemoteSignRequest[] }>('/v1/remote-signing/requests')
      requests.value = res.data
    }
    catch {
      // The list is secondary on the page; keep what was shown before.
    }
    finally {
      requestsLoading.value = false
    }
  }

  function upsertRequest(request: RemoteSignRequest) {
    const idx = requests.value.findIndex(r => r.id === request.id)
    if (idx >= 0) requests.value.splice(idx, 1, request)
    else requests.value.unshift(request)
  }

  async function createRequest(form: FormData): Promise<RemoteSignRequest> {
    const { apiFetch } = useApi()
    try {
      const created = await apiFetch<RemoteSignRequest>('/v1/remote-signing/requests', { method: 'POST', body: form })
      upsertRequest(created)
      return created
    }
    catch (err) {
      throw failureOf(err)
    }
  }

  async function fetchRequest(id: string): Promise<RemoteSignRequest> {
    const { get } = useApi()
    const res = await get<RemoteSignRequest>(`/v1/remote-signing/requests/${id}`)
    upsertRequest(res)
    return res
  }

  async function cancelRequest(id: string): Promise<RemoteSignRequest> {
    const { post } = useApi()
    try {
      const res = await post<RemoteSignRequest>(`/v1/remote-signing/requests/${id}/cancel`)
      upsertRequest(res)
      return res
    }
    catch (err) {
      throw failureOf(err)
    }
  }

  /** Saves the signed PDF under `signedName`: ofetch does not expose Content-Disposition, so the name comes from the request. */
  async function downloadDocument(requestId: string, document: RemoteSignDocument): Promise<boolean> {
    const { apiFetch } = useApi()
    try {
      const blob = await apiFetch<Blob>(`/v1/remote-signing/requests/${requestId}/documents/${document.id}/download`, { responseType: 'blob' })
      const url = URL.createObjectURL(blob)
      const a = window.document.createElement('a')
      a.href = url
      a.download = document.signedName || document.name
      a.click()
      setTimeout(() => URL.revokeObjectURL(url), 1000)
      return true
    }
    catch {
      return false
    }
  }

  function $reset() {
    available.value = false
    agents.value = []
    requests.value = []
    loaded.value = false
    loadFailed.value = false
  }

  return {
    available, ttlSeconds, maxDocuments, maxFileBytes, maxTotalBytes, agents, loading, loaded, loadFailed,
    requests, requestsLoading,
    fetchAgents, registerAgent, removeAgent, fetchRequests, createRequest, fetchRequest, cancelRequest, downloadDocument, upsertRequest, $reset,
  }
})
