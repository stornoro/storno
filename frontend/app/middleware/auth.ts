export default defineNuxtRouteMiddleware(async (to) => {
  const authStore = useAuthStore()

  if (!authStore.isAuthenticated) {
    // A visitor sent by an OAuth app (the hosted MCP server, a partner) to sign in: remember
    // which one, so an account made on the way is attributed to it.
    if (to.path === '/oauth/authorize' && typeof to.query.client_id === 'string' && /^[A-Za-z0-9_-]{1,100}$/.test(to.query.client_id)) {
      useCookie('storno_oauth', { maxAge: 86400, path: '/', sameSite: 'lax' }).value = to.query.client_id
    }
    return navigateTo({ path: '/login', query: { redirect: to.fullPath } })
  }

  // Fetch user profile if not loaded yet (e.g. page refresh with saved token)
  if (!authStore.user) {
    await authStore.fetchUser()

    // If token was invalid (401), fetchUser already cleared the cookies
    if (!authStore.isAuthenticated) {
      return navigateTo({ path: '/login', query: { redirect: to.fullPath } })
    }

    // If user is still null but token exists (network error, backend down),
    // let the page render — client-side will retry
    if (!authStore.user && import.meta.server) {
      return
    }

    // On client, if user couldn't be fetched and token exists, don't block navigation
    if (!authStore.user) {
      return
    }
  }

  // Fetch companies if not loaded yet
  const companyStore = useCompanyStore()
  if (!companyStore.companies.length) {
    await companyStore.fetchCompanies()
  }

  // Fetch usage data in background (non-blocking) for upgrade nudges
  if (import.meta.client) {
    const usageStore = useUsageStore()
    usageStore.fetchUsage()
  }

  // Pages that work without a company — everything else requires one
  const companyFreePaths = [
    '/companies',
    '/admin',
    '/settings/profile',
    '/settings/security',
    '/settings/team',
    '/settings/billing',
    '/settings/api-keys',
    '/settings/notifications',
    '/settings/license-keys',
  ]
  const needsCompany = !companyFreePaths.some(p => to.path === p || to.path.startsWith(p + '/'))

  if (!companyStore.hasCompanies && needsCompany) {
    return navigateTo('/companies')
  }
})
