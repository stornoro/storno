// Platform admin pages. Use after 'auth': definePageMeta({ middleware: ['auth', 'admin'] }).
export default defineNuxtRouteMiddleware(async () => {
  const authStore = useAuthStore()

  if (!authStore.user && authStore.isAuthenticated) {
    await authStore.fetchUser()
  }

  if (!authStore.user) {
    // The server could not load the user (backend down); the client runs this again on hydration.
    if (import.meta.server) {
      return
    }
    return navigateTo('/')
  }

  if (!authStore.isSuperAdmin) {
    return navigateTo('/')
  }
})
