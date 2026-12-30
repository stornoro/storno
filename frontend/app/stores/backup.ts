import { defineStore } from 'pinia'

interface BackupJob {
  id: string
  type: 'backup' | 'restore'
  status: 'pending' | 'processing' | 'completed' | 'failed'
  progress: number
  currentStep: string | null
  filename: string | null
  fileSize: number | null
  metadata: Record<string, number> | null
  errorMessage: string | null
  completedAt: string | null
  createdAt: string
}

interface BackupProgress {
  event: string
  jobId: string
  progress: number
  step?: string
  error?: string
  filename?: string
  fileSize?: number
  entityCounts?: Record<string, number>
}

/** How often a pending job is asked about when no realtime event arrives. */
const POLL_INTERVAL_MS = 4000
/** Polling gives up after this many failed status calls in a row. */
const POLL_MAX_FAILURES = 5
/**
 * After this long with no change (status, progress, step), polling slows down instead of stopping.
 * Backup and restore run in the queue worker: a job can wait behind others, and a restore shows
 * no stored progress until its transaction ends. The server marks a job with no change for three
 * hours as failed, which ends the polling.
 */
const POLL_STALL_MS = 10 * 60 * 1000
const POLL_SLOW_INTERVAL_MS = 30 * 1000

function isActive(job: BackupJob | null): boolean {
  return !!job && (job.status === 'pending' || job.status === 'processing')
}

export const useBackupStore = defineStore('backup', () => {
  // ── State ──────────────────────────────────────────────────────────
  const history = ref<BackupJob[]>([])
  const currentJob = ref<BackupJob | null>(null)
  const loading = ref(false)
  const creating = ref(false)
  const uploading = ref(false)
  const error = ref<string | null>(null)

  // Centrifugo pushes progress and the end of a job, but a dropped socket or a blocked
  // websocket would leave the page waiting forever. While a job runs, its status is also polled.
  let pollTimer: ReturnType<typeof setTimeout> | null = null
  let pollFailures = 0
  // Bumped by $reset and stopPolling: an answer that arrives after either is dropped.
  let pollGeneration = 0
  // Only the backup page polls. It turns polling on when mounted and off when unmounted, so a
  // request still in flight at unmount cannot start it again.
  let pollingEnabled = false

  // ── Actions ────────────────────────────────────────────────────────
  async function createBackup(includeFiles: boolean = true): Promise<BackupJob | null> {
    const { post } = useApi()
    creating.value = true
    error.value = null
    try {
      const res = await post<{ job: BackupJob }>('/v1/backup', { includeFiles })
      currentJob.value = res.job
      startPolling()
      return res.job
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut crea backup-ul.'
      return null
    }
    finally {
      creating.value = false
    }
  }

  async function requestStatus(jobId: string): Promise<BackupJob | null> {
    const { get } = useApi()
    try {
      const res = await get<{ job: BackupJob }>(`/v1/backup/${jobId}/status`)
      return res.job
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca statusul.'
      return null
    }
  }

  // A restore writes its progress inside its transaction, so the stored progress can lag behind
  // what Centrifugo already showed. Never move the bar backwards.
  function applyStatus(job: BackupJob): void {
    const local = currentJob.value
    if (local && local.id === job.id && isActive(local) && isActive(job) && local.progress > job.progress) {
      job.progress = local.progress
      job.currentStep = local.currentStep
    }
    currentJob.value = job
  }

  async function fetchStatus(jobId: string): Promise<boolean> {
    const generation = pollGeneration
    const job = await requestStatus(jobId)
    if (!job || generation !== pollGeneration) return false
    applyStatus(job)
    return true
  }

  function cancelPolling(): void {
    pollGeneration++
    if (pollTimer) {
      clearTimeout(pollTimer)
      pollTimer = null
    }
  }

  /** Turns polling on (the backup page, when mounted) and follows a running job if there is one. */
  function enablePolling(): void {
    pollingEnabled = true
    startPolling()
  }

  /** Turns polling off (the backup page, when unmounted) and drops any answer still on its way. */
  function stopPolling(): void {
    pollingEnabled = false
    cancelPolling()
  }

  function startPolling(): void {
    if (!import.meta.client || !pollingEnabled || pollTimer || !isActive(currentJob.value)) return
    pollFailures = 0
    const generation = pollGeneration
    const signature = (job: BackupJob) => `${job.status}|${job.progress}|${job.currentStep ?? ''}`
    let lastSignature = signature(currentJob.value!)
    let lastChangeAt = Date.now()

    const tick = async () => {
      pollTimer = null
      const job = currentJob.value
      if (generation !== pollGeneration || !job || !isActive(job)) return

      const fresh = await requestStatus(job.id)
      // Reset, unmounted, another job on screen, or Centrifugo already reported the end: drop it.
      if (generation !== pollGeneration) return
      const current = currentJob.value
      if (!current || current.id !== job.id || !isActive(current)) return

      pollFailures = fresh ? 0 : pollFailures + 1
      if (fresh) {
        applyStatus(fresh)
      }
      const updated = currentJob.value!

      if (!isActive(updated)) {
        if (updated.status === 'failed' && updated.errorMessage) {
          error.value = updated.errorMessage
        }
        fetchHistory()
        return
      }

      if (signature(updated) !== lastSignature) {
        lastSignature = signature(updated)
        lastChangeAt = Date.now()
      }
      if (pollFailures < POLL_MAX_FAILURES) {
        const stalled = Date.now() - lastChangeAt >= POLL_STALL_MS
        pollTimer = setTimeout(tick, stalled ? POLL_SLOW_INTERVAL_MS : POLL_INTERVAL_MS)
      }
    }

    pollTimer = setTimeout(tick, POLL_INTERVAL_MS)
  }

  async function fetchHistory(): Promise<void> {
    const { get } = useApi()
    const generation = pollGeneration
    loading.value = true
    try {
      const res = await get<{ data: BackupJob[] }>('/v1/backup/history')
      // The company changed while the list was on its way.
      if (generation !== pollGeneration) return
      history.value = res.data
      // After a reload the running job is only known from the history: pick it up and follow it.
      if (!isActive(currentJob.value)) {
        const running = res.data.find(job => isActive(job))
        if (running) {
          currentJob.value = { ...running }
          startPolling()
        }
      }
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut incarca istoricul.'
    }
    finally {
      loading.value = false
    }
  }

  async function downloadBackup(jobId: string, filename?: string): Promise<void> {
    const { apiFetch } = useApi()
    try {
      const blob = await apiFetch<Blob>(`/v1/backup/${jobId}/download`, {
        method: 'GET',
        responseType: 'blob',
      })
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = filename ?? 'backup.zip'
      a.click()
      URL.revokeObjectURL(url)
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Nu s-a putut descarca backup-ul.'
    }
  }

  async function uploadRestore(file: File, purgeExisting: boolean = false): Promise<BackupJob | null> {
    const { apiFetch } = useApi()
    uploading.value = true
    error.value = null
    try {
      const formData = new FormData()
      formData.append('file', file)
      formData.append('purgeExisting', purgeExisting ? 'true' : 'false')

      const res = await apiFetch<{ job: BackupJob }>('/v1/backup/restore', {
        method: 'POST',
        body: formData,
      })
      currentJob.value = res.job
      startPolling()
      return res.job
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Restaurarea a esuat.'
      return null
    }
    finally {
      uploading.value = false
    }
  }

  function handleProgress(data: BackupProgress): void {
    if (currentJob.value && data.jobId === currentJob.value.id) {
      currentJob.value.progress = data.progress
      if (data.step) {
        currentJob.value.currentStep = data.step
      }
    }

    if (data.event === 'backup_completed' || data.event === 'restore_completed') {
      if (currentJob.value && data.jobId === currentJob.value.id) {
        currentJob.value.status = 'completed'
        currentJob.value.progress = 100
        currentJob.value.currentStep = null
        if (data.filename) currentJob.value.filename = data.filename
        if (data.fileSize) currentJob.value.fileSize = data.fileSize
      }
      fetchHistory()
    }

    if (data.event === 'backup_error') {
      if (currentJob.value && data.jobId === currentJob.value.id) {
        currentJob.value.status = 'failed'
        currentJob.value.currentStep = null
        error.value = data.error ?? 'Backup failed'
      }
    }
  }

  function $reset(): void {
    cancelPolling()
    history.value = []
    currentJob.value = null
    loading.value = false
    creating.value = false
    uploading.value = false
    error.value = null
  }

  return {
    // State
    history,
    currentJob,
    loading,
    creating,
    uploading,
    error,

    // Actions
    createBackup,
    fetchStatus,
    fetchHistory,
    downloadBackup,
    uploadRestore,
    handleProgress,
    enablePolling,
    stopPolling,
    $reset,
  }
})
