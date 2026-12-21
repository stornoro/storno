export interface SettingsNavItem {
  key: string
  label: string
  description: string
  icon: string
  to: string
  /** Short state shown next to the label: a plan gate or something that needs attention. */
  badge?: { label: string, color: 'neutral' | 'warning' | 'primary' }
}

export interface SettingsNavGroup {
  key: string
  label: string
  description: string
  items: SettingsNavItem[]
}

type Entry = [key: string, icon: string, to: string, labelKey: string, visible?: boolean, badge?: SettingsNavItem['badge']]

/**
 * The one list of Settings pages. The menu inside Settings, the overview page and the
 * command palette all read it, so a page is added or gated in a single place.
 */
export function useSettingsNav() {
  const { t } = useI18n()
  const route = useRoute()
  const authStore = useAuthStore()
  const { can } = usePermissions()
  const { visibleForCompany } = useIndividual()

  const groups = computed<SettingsNavGroup[]>(() => {
    const billing = can(P.ORG_MANAGE_BILLING)
    const settings = can(P.SETTINGS_VIEW)
    const saas = !authStore.isSelfHosted
    const business = authStore.plan?.features?.whiteLabel
      ? undefined
      : { label: 'Business', color: 'neutral' as const }
    const mfaOff = authStore.user && authStore.user.mfaEnabled === false
      ? { label: t('settings.nav.mfaOff'), color: 'warning' as const }
      : undefined

    const tree: [string, Entry[]][] = [
      ['account', [
        ['profile', 'i-lucide-user', '/settings/profile', 'settings.profile.title'],
        ['security', 'i-lucide-lock', '/settings/security', 'settings.nav.security', true, mfaOff],
        ['notifications', 'i-lucide-bell', '/settings/notifications', 'settings.notifications'],
        ['authorizedApps', 'i-lucide-layout-grid', '/settings/authorized-apps', 'authorizedApps.title'],
      ]],
      ['organization', [
        ['organization', 'i-lucide-building', '/settings/organization', 'settings.nav.general'],
        ['team', 'i-lucide-users', '/settings/team', 'settings.team', can(P.ORG_MANAGE_MEMBERS)],
        ['billing', 'i-lucide-credit-card', '/settings/billing', 'settings.nav.subscription', billing && saas],
        ['licenseKeys', 'i-lucide-key-round', '/settings/license-keys', 'licenseKeys.title', billing],
      ]],
      ['company', [
        ['modules', 'i-lucide-toggle-right', '/settings/modules', 'settings.modules.title', can(P.COMPANY_EDIT)],
        ['bankAccounts', 'i-lucide-landmark', '/settings/bank-accounts', 'bankAccounts.title', settings],
        ['documentSeries', 'i-lucide-hash', '/settings/document-series', 'documentSeries.title', can(P.SERIES_VIEW)],
        ['vatRates', 'i-lucide-percent', '/settings/vat-rates', 'vatRates.title', settings],
        ['productCategories', 'i-lucide-tags', '/settings/product-categories', 'productCategories.title', can(P.PRODUCT_VIEW)],
      ]],
      ['documents', [
        ['pdfTemplates', 'i-lucide-file-text', '/settings/pdf-templates', 'pdfTemplates.title', settings],
        ['emailTemplates', 'i-lucide-mail', '/settings/email-templates', 'emailTemplates.title', can(P.EMAIL_TEMPLATE_VIEW)],
        ['emailSender', 'i-lucide-send', '/settings/email-sender', 'emailSender.title', settings, business],
        ['whiteLabel', 'i-lucide-palette', '/settings/white-label', 'whiteLabel.title', settings, business],
      ]],
      ['connections', [
        ['einvoice', 'i-lucide-file-check', '/settings/einvoice', 'einvoiceConfig.title', settings],
        ['payments', 'i-lucide-banknote', '/settings/payments', 'settings.nav.onlinePayments', billing && saas],
        ['remoteSigning', 'i-lucide-pen-tool', '/settings/remote-signing', 'remoteSigning.title'],
        ['storage', 'i-lucide-hard-drive', '/settings/storage', 'storageConfig.title', settings],
      ]],
      ['developers', [
        ['apiKeys', 'i-lucide-code', '/settings/api-keys', 'apiKeys.title', can(P.API_KEY_VIEW)],
        ['oauthApps', 'i-lucide-plug', '/settings/oauth-apps', 'oauth2.title', can(P.OAUTH2_APP_VIEW)],
        ['webhooks', 'i-lucide-webhook', '/settings/webhooks', 'webhooks.title', can(P.WEBHOOK_VIEW)],
      ]],
      ['data', [
        ['importExport', 'i-lucide-upload', '/settings/import-export', 'importExport.title', can(P.IMPORT_MANAGE)],
        ['collections', 'i-lucide-download', '/settings/collections', 'settings.nav.collections', can(P.BORDEROU_VIEW) || settings],
        ['backup', 'i-lucide-database', '/settings/backup', 'backup.title', can(P.BACKUP_MANAGE)],
      ]],
    ]

    return tree.map(([group, entries]) => ({
      key: group,
      label: t(`settings.nav.groups.${group}`),
      description: t(`settings.nav.groupDescriptions.${group}`),
      items: entries
        .filter(entry => entry[4] !== false)
        .map(([key, icon, to, labelKey, , badge]) => ({
          key, icon, to, badge,
          label: t(labelKey),
          description: t(`settings.nav.descriptions.${key}`),
        }))
        .filter(visibleForCompany),
    })).filter(group => group.items.length > 0)
  })

  const items = computed(() => groups.value.flatMap(group => group.items))

  /** The page being shown and its group, matched on the route path. */
  const current = computed(() => {
    for (const group of groups.value) {
      const item = group.items.find(i => route.path === i.to || route.path.startsWith(`${i.to}/`))
      if (item) return { group, item }
    }
    return null
  })

  return { groups, items, current }
}
