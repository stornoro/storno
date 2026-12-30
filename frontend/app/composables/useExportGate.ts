/**
 * Data export (CSV, accountant XML, invoice and e-Factura archives) comes with
 * Starter and up. The API refuses other plans with 402 PLAN_LIMIT; this lets the
 * export buttons open the upgrade modal instead of failing.
 */
export function useExportGate() {
  const authStore = useAuthStore()
  const upgradeOpen = ref(false)

  // While the plan is not loaded the API has the last word.
  const canExport = computed(() => authStore.plan?.features?.importExport !== false)

  /** True when the export may run; otherwise opens the upgrade modal. */
  function requireExport(): boolean {
    if (canExport.value) return true
    upgradeOpen.value = true
    return false
  }

  /** Opens the upgrade modal when a request was refused for the plan. */
  function handlePlanRefusal(err: any): boolean {
    const status = err?.response?.status ?? err?.statusCode ?? err?.status
    if (status !== 402) return false
    upgradeOpen.value = true
    return true
  }

  return { canExport, upgradeOpen, requireExport, handlePlanRefusal }
}
