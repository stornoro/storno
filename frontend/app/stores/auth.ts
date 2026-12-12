import { defineStore } from 'pinia'
import type { User } from '~/types'

/**
 * Click identifiers the attribution plugin stored as first-party cookies, sent
 * with the registration so the backend can report the sign-up to Meta's
 * Conversions API. Empty on the server and when no ad click preceded the visit.
 * `consent` is the visitor's answer to the cookie banner: without it the
 * backend does not report the sign-up to Meta.
 */
function readAttribution(): { consent?: boolean; fbc?: string; fbp?: string; fbclid?: string; source_url?: string; utm?: Record<string, string>; first_touch?: Record<string, string>; oauth_client?: string } {
  if (typeof document === 'undefined') return {}
  const cookies = Object.fromEntries(document.cookie.split('; ').filter(Boolean).map((c) => {
    const i = c.indexOf('=')
    return [c.slice(0, i), decodeURIComponent(c.slice(i + 1))]
  }))
  let utm: Record<string, string> | undefined
  try { utm = cookies.storno_utm ? JSON.parse(cookies.storno_utm) : undefined } catch { utm = undefined }
  let firstTouch: Record<string, string> | undefined
  try { firstTouch = cookies.storno_ft ? JSON.parse(cookies.storno_ft) : undefined } catch { firstTouch = undefined }
  const fbclid = new URLSearchParams(window.location.search).get('fbclid') ?? undefined
  return {
    consent: cookies.cookie_consent === 'accepted',
    fbc: cookies._fbc,
    fbp: cookies._fbp,
    fbclid,
    source_url: utm?.landing ?? window.location.href.split('?')[0],
    utm,
    first_touch: firstTouch,
    oauth_client: cookies.storno_oauth,
  }
}

export const useAuthStore = defineStore('auth', () => {
  // ── State ──────────────────────────────────────────────────────────
  // Tokens are plain refs. Cookie sync is handled by plugins/auth-cookies.ts
  const token = ref<string | null>(null)
  const refreshToken = ref<string | null>(null)
  const user = ref<User | null>(null)
  const loading = ref(false)
  const error = ref<string | null>(null)

  // MFA state
  const mfaPending = ref(false)
  const mfaToken = ref<string | null>(null)
  const mfaMethods = ref<string[]>([])

  // Impersonation state
  const originalToken = ref<string | null>(null)

  // ── Getters ────────────────────────────────────────────────────────
  const isAuthenticated = computed(() => !!token.value)

  const fullName = computed(() => {
    if (!user.value) return ''
    const first = user.value.firstName ?? ''
    const last = user.value.lastName ?? ''
    return `${first} ${last}`.trim() || user.value.email
  })

  const initials = computed(() => {
    if (!user.value) return ''
    const first = user.value.firstName?.[0] ?? ''
    const last = user.value.lastName?.[0] ?? ''
    return (first + last).toUpperCase() || user.value.email.charAt(0).toUpperCase()
  })

  const organization = computed(() => user.value?.organization ?? null)
  const memberships = computed(() => user.value?.memberships ?? [])
  const hasMultipleOrgs = computed(() => memberships.value.length > 1)
  const plan = computed(() => user.value?.plan ?? null)
  const effectivePlan = computed(() => plan.value?.plan ?? 'free')
  const isTrial = computed(() => plan.value?.trialActive === true)
  const isStarter = computed(() => effectivePlan.value === 'starter')
  const isProfessional = computed(() => effectivePlan.value === 'professional' || effectivePlan.value === 'trial')
  const isFreemium = computed(() => effectivePlan.value === 'freemium')
  const isPaid = computed(() => effectivePlan.value !== 'free' && effectivePlan.value !== 'freemium')
  const isSelfHosted = computed(() => plan.value?.selfHosted === true)
  const isCommunityEdition = computed(() => plan.value?.communityEdition === true)
  const isOwner = computed(() => {
    const orgId = organization.value?.id
    if (!orgId) return false
    return memberships.value.some(m => m.organization.id === orgId && m.role === 'owner')
  })
  const isSuperAdmin = computed(() => user.value?.roles?.includes('ROLE_SUPER_ADMIN') ?? false)
  const permissions = computed(() => user.value?.permissions ?? [])
  const currentRole = computed(() => user.value?.currentRole ?? null)
  const isImpersonating = computed(() => originalToken.value !== null)
  const impersonator = computed(() => user.value?.impersonator ?? null)

  // ── Actions ────────────────────────────────────────────────────────
  async function login(email: string, password: string, turnstileToken?: string): Promise<boolean | 'mfa_required' | 'captcha_required'> {
    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()
    loading.value = true
    error.value = null

    try {
      const response = await fetchFn<{ token?: string; refresh_token?: string; mfa_required?: boolean; mfa_token?: string; mfa_methods?: string[] }>(
        '/auth',
        {
          baseURL: apiBase,
          method: 'POST',
          credentials: 'include',
          body: { email, password, turnstileToken },
        },
      )

      // Check if MFA is required
      if (response.mfa_required && response.mfa_token) {
        mfaPending.value = true
        mfaToken.value = response.mfa_token
        mfaMethods.value = response.mfa_methods ?? []
        return 'mfa_required'
      }

      token.value = response.token!
      if (response.refresh_token) {
        refreshToken.value = response.refresh_token
      }

      // Fetch user profile after login
      await fetchUser()

      return true
    }
    catch (err: any) {
      const raw = err?.data?.message ?? err?.data?.error ?? ''
      if (raw === 'captcha_required') {
        error.value = null
        return 'captcha_required'
      }
      error.value = raw ? translateApiError(raw) : 'Autentificarea a esuat.'
      return false
    }
    finally {
      loading.value = false
    }
  }

  async function register(payload: {
    email: string
    password: string
    firstName?: string
    lastName?: string
    organizationName?: string
    turnstileToken?: string
  }): Promise<boolean> {
    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()
    loading.value = true
    error.value = null

    try {
      await fetchFn('/auth/register', {
        baseURL: apiBase,
        method: 'POST',
        body: { ...payload, attribution: readAttribution() },
      })

      return true
    }
    catch (err: any) {
      const status = err?.statusCode ?? err?.status
      if (status === 409) {
        error.value = 'auth.emailAlreadyExists'
      } else if (status === 429) {
        error.value = 'auth.tooManyAttempts'
      } else {
        error.value = err?.data?.error ?? 'auth.registerError'
      }
      return false
    }
    finally {
      loading.value = false
    }
  }

  async function loginWithGoogle(credential: string): Promise<boolean | 'mfa_required'> {
    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()
    loading.value = true
    error.value = null

    try {
      const response = await fetchFn<{ token?: string; refresh_token?: string; mfa_required?: boolean; mfa_token?: string; mfa_methods?: string[] }>(
        '/auth/google',
        {
          baseURL: apiBase,
          method: 'POST',
          credentials: 'include',
          body: { credential, attribution: readAttribution() },
        },
      )

      // Check if MFA is required
      if (response.mfa_required && response.mfa_token) {
        mfaPending.value = true
        mfaToken.value = response.mfa_token
        mfaMethods.value = response.mfa_methods ?? []
        return 'mfa_required'
      }

      token.value = response.token!
      if (response.refresh_token) {
        refreshToken.value = response.refresh_token
      }

      await fetchUser()
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Autentificarea cu Google a esuat.'
      return false
    }
    finally {
      loading.value = false
    }
  }

  async function fetchUser(): Promise<boolean> {
    if (!token.value) return false

    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()

    try {
      const response = await fetchFn<User>('/v1/me', {
        baseURL: apiBase,
        credentials: 'include',
        headers: {
          Authorization: `Bearer ${token.value}`,
          Accept: 'application/json',
        },
      })

      user.value = response

      // Reconcile impersonation state with backend —
      // clears stale originalToken if the JWT has no impersonator claim
      if (!response.impersonating && originalToken.value) {
        originalToken.value = null
      }

      const { applyFromUser } = useThemePreferences()
      applyFromUser(response)
      useWhiteLabel().applyFromUser(response)
      return true
    }
    catch (err: any) {
      user.value = null
      // Only clear tokens on explicit 401 (invalid token).
      // Network errors / timeouts should NOT destroy the session.
      if (err?.response?.status === 401) {
        // Attempt token refresh before giving up
        try {
          const refreshResponse = await fetchFn<{ token: string; refresh_token?: string }>('/auth/refresh', {
            baseURL: apiBase,
            method: 'POST',
            credentials: 'include',
            body: refreshToken.value ? { refresh_token: refreshToken.value } : undefined,
          })
          if (refreshResponse.token) {
            token.value = refreshResponse.token
            if (refreshResponse.refresh_token) {
              refreshToken.value = refreshResponse.refresh_token
            }
            // Retry fetchUser with new token
            const retryResponse = await fetchFn<User>('/v1/me', {
              baseURL: apiBase,
              credentials: 'include',
              headers: {
                Authorization: `Bearer ${token.value}`,
                Accept: 'application/json',
              },
            })
            user.value = retryResponse
            if (!retryResponse.impersonating && originalToken.value) {
              originalToken.value = null
            }
            const { applyFromUser } = useThemePreferences()
            applyFromUser(retryResponse)
            useWhiteLabel().applyFromUser(retryResponse)
            return true
          }
        }
        catch {
          // Refresh failed — clear token
        }
        token.value = null
        return false
      }
      // For other errors (network, 500, etc.) keep the token — it may still be valid
      return false
    }
  }

  async function deleteAccount(opts: { password?: string; verificationToken?: string }): Promise<void> {
    const { del } = useApi()
    await del('/v1/me', opts)
    logout()
    navigateTo('/login')
  }

  async function completeMfaLogin(code: string, type: 'totp' | 'backup' | 'email_otp'): Promise<boolean> {
    if (!mfaToken.value) return false

    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()
    loading.value = true
    error.value = null

    try {
      const response = await fetchFn<{ token: string; refresh_token?: string }>(
        '/auth/mfa/verify',
        {
          baseURL: apiBase,
          method: 'POST',
          credentials: 'include',
          body: { mfaToken: mfaToken.value, code, type },
        },
      )

      token.value = response.token
      if (response.refresh_token) {
        refreshToken.value = response.refresh_token
      }
      mfaPending.value = false
      mfaToken.value = null
      mfaMethods.value = []

      await fetchUser()
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Codul este invalid.'
      return false
    }
    finally {
      loading.value = false
    }
  }

  async function completeMfaWithPasskey(credential: any): Promise<boolean> {
    if (!mfaToken.value) return false

    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()
    loading.value = true
    error.value = null

    try {
      const response = await fetchFn<{ token: string; refresh_token?: string }>(
        '/auth/mfa/verify',
        {
          baseURL: apiBase,
          method: 'POST',
          credentials: 'include',
          body: { mfaToken: mfaToken.value, type: 'passkey', credential },
        },
      )

      token.value = response.token
      if (response.refresh_token) {
        refreshToken.value = response.refresh_token
      }
      mfaPending.value = false
      mfaToken.value = null
      mfaMethods.value = []

      await fetchUser()
      return true
    }
    catch (err: any) {
      error.value = err?.data?.error ? translateApiError(err.data.error) : 'Verificarea cu cheie de acces a esuat.'
      return false
    }
    finally {
      loading.value = false
    }
  }

  function clearMfa() {
    mfaPending.value = false
    mfaToken.value = null
    mfaMethods.value = []
  }

  async function startImpersonation(userId: string): Promise<boolean> {
    const apiBase = useApiBase()
    const fetchFn = useRequestFetch()

    try {
      const response = await fetchFn<{ token: string; user: any }>(`/v1/admin/users/${userId}/impersonate`, {
        baseURL: apiBase,
        method: 'POST',
        headers: { Authorization: `Bearer ${token.value}` },
      })

      originalToken.value = token.value
      token.value = response.token
      await fetchUser()

      // Reset company store and re-fetch for the impersonated user
      const companyStore = useCompanyStore()
      companyStore.companies = []
      companyStore.currentCompanyId = null
      await companyStore.fetchCompanies()

      return true
    }
    catch {
      return false
    }
  }

  async function stopImpersonation() {
    if (!originalToken.value) return

    // Records the end of the session in the audit log. Called with the impersonation token
    // before it is dropped; a failure (expired token, network) must not keep the admin stuck.
    const impersonationToken = token.value
    if (impersonationToken) {
      try {
        await useRequestFetch()('/v1/admin/impersonation/stop', {
          baseURL: useApiBase(),
          method: 'POST',
          headers: { Authorization: `Bearer ${impersonationToken}` },
          timeout: 5000,
        })
      }
      catch {
        // ignored on purpose
      }
    }

    token.value = originalToken.value
    originalToken.value = null
    await fetchUser()

    // Reset company store and re-fetch for the admin user
    const companyStore = useCompanyStore()
    companyStore.companies = []
    companyStore.currentCompanyId = null
    await companyStore.fetchCompanies()

    navigateTo('/admin/users')
  }

  function logout() {
    user.value = null
    token.value = null
    refreshToken.value = null
    originalToken.value = null
    error.value = null
    clearMfa()
    const { reset } = useThemePreferences()
    reset()
    useWhiteLabel().reset()

    // Reset company store and all company-scoped stores
    // so stale data from the previous user is never shown
    const companyStore = useCompanyStore()
    companyStore.companies = []
    companyStore.deletedCompanies = []
    companyStore.currentCompanyId = null
    useDashboardStore().$reset()
    useInvoiceStore().$reset()
    useClientStore().$reset()
    useProductStore().$reset()
    useSyncStore().$reset()
    useSupplierStore().$reset()
    useBankAccountStore().$reset()
    useDocumentSeriesStore().$reset()
    useEFacturaMessageStore().$reset()
    useRecurringInvoiceStore().$reset()
    useProformaInvoiceStore().$reset()
  }

  return {
    // State
    user,
    token,
    refreshToken,
    loading,
    error,
    mfaPending,
    mfaToken,
    mfaMethods,
    originalToken,

    // Getters
    isAuthenticated,
    fullName,
    initials,
    organization,
    memberships,
    hasMultipleOrgs,
    plan,
    effectivePlan,
    isTrial,
    isStarter,
    isProfessional,
    isFreemium,
    isPaid,
    isSelfHosted,
    isCommunityEdition,
    isOwner,
    isSuperAdmin,
    permissions,
    currentRole,
    isImpersonating,
    impersonator,

    // Actions
    login,
    loginWithGoogle,
    register,
    fetchUser,
    deleteAccount,
    completeMfaLogin,
    completeMfaWithPasskey,
    clearMfa,
    startImpersonation,
    stopImpersonation,
    logout,
  }
})
