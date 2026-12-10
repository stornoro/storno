export const MODULE_KEYS = {
  DELIVERY_NOTES: 'delivery_notes',
  RECEIPTS: 'receipts',
  PROFORMA_INVOICES: 'proforma_invoices',
  RECURRING_INVOICES: 'recurring_invoices',
  REPORTS: 'reports',
  CASH_REGISTER: 'cash_register',
  EFACTURA: 'efactura',
  SPV_MESSAGES: 'spv_messages',
  POS: 'pos',
} as const

/**
 * Modules that stay off until a company turns them on. A company with no
 * module list (null) has every module except these.
 */
export const OPT_IN_MODULES: readonly string[] = [MODULE_KEYS.POS]

/** The modules a company has when it never chose any. */
export const DEFAULT_MODULES: string[] = Object.values(MODULE_KEYS).filter(k => !OPT_IN_MODULES.includes(k))

export function isModuleEnabledIn(modules: readonly string[] | null | undefined, key: string): boolean {
  if (modules == null) return !OPT_IN_MODULES.includes(key)
  return modules.includes(key)
}

export function useModules() {
  const companyStore = useCompanyStore()

  function isModuleEnabled(key: string): boolean {
    return isModuleEnabledIn(companyStore.currentCompany?.enabledModules, key)
  }

  return { isModuleEnabled, MODULE_KEYS }
}
