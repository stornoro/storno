<script setup lang="ts">
const { t: $t } = useI18n()

const { isShortcutsModalOpen } = useDashboard()

function truthy<T>(value: T): value is Exclude<T, false | null | undefined | 0 | ''> {
  return !!value
}

const authStore = useAuthStore()
const companyStore = useCompanyStore()
const { can } = usePermissions()
const { logoSrc, appName } = useWhiteLabel()
const { isModuleEnabled, MODULE_KEYS } = useModules()
const { visibleForCompany } = useIndividual()
const open = ref(false)

// Primary navigation links (array-of-arrays for grouped display)
const links = computed(() => {
  const close = () => { open.value = false }

  // Group 1: Documents — daily work
  const group1 = [
    {
      label: $t('nav.dashboard'),
      icon: 'i-lucide-layout-dashboard',
      to: '/dashboard',
      onSelect: close,
    },
    can(P.INVOICE_VIEW) && {
      label: $t('nav.invoices'),
      icon: 'i-lucide-file-text',
      to: '/invoices',
      onSelect: close,
    },
    can(P.RECURRING_INVOICE_VIEW) && isModuleEnabled(MODULE_KEYS.RECURRING_INVOICES) && {
      label: $t('nav.recurringInvoices'),
      icon: 'i-lucide-repeat',
      to: '/recurring-invoices',
      onSelect: close,
    },
    can(P.INVOICE_VIEW) && isModuleEnabled(MODULE_KEYS.PROFORMA_INVOICES) && {
      label: $t('nav.proformaInvoices'),
      icon: 'i-lucide-file-check',
      to: '/proforma-invoices',
      onSelect: close,
    },
    can(P.INVOICE_VIEW) && isModuleEnabled(MODULE_KEYS.DELIVERY_NOTES) && {
      label: $t('nav.deliveryNotes'),
      icon: 'i-lucide-package-check',
      to: '/delivery-notes',
      onSelect: close,
    },
    can(P.INVOICE_VIEW) && isModuleEnabled(MODULE_KEYS.RECEIPTS) && {
      label: $t('nav.receipts'),
      icon: 'i-lucide-receipt',
      to: '/receipts',
      onSelect: close,
    },
    can(P.EFACTURA_VIEW) && isModuleEnabled(MODULE_KEYS.EFACTURA) && {
      label: $t('nav.efactura'),
      icon: 'i-lucide-cloud-download',
      to: '/efactura',
      onSelect: close,
    },
    can(P.DECLARATION_VIEW) && {
      label: $t('nav.declarations'),
      icon: 'i-lucide-file-badge',
      to: '/declarations',
      onSelect: close,
    },
    can(P.DECLARATION_VIEW) && {
      label: $t('nav.fiscalCalendar'),
      icon: 'i-lucide-calendar-days',
      to: '/fiscal-calendar',
      onSelect: close,
    },
    can(P.DECLARATION_VIEW) && {
      label: $t('nav.spv'),
      icon: 'i-lucide-inbox',
      to: '/spv',
      onSelect: close,
    },
    can(P.DECLARATION_VIEW) && {
      label: $t('nav.dosare'),
      icon: 'i-lucide-folder-kanban',
      to: '/dosare',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && {
      label: $t('nav.vehicles'),
      icon: 'i-lucide-car',
      to: '/vehicles',
      onSelect: close,
    },
    can(P.CLIENT_VIEW) && {
      label: $t('nav.clients'),
      icon: 'i-lucide-users',
      to: '/clients',
      onSelect: close,
    },
    can(P.PRODUCT_VIEW) && {
      label: $t('nav.products'),
      icon: 'i-lucide-package',
      to: '/products',
      onSelect: close,
    },
    can(P.CLIENT_VIEW) && {
      label: $t('nav.suppliers'),
      icon: 'i-lucide-truck',
      to: '/suppliers',
      onSelect: close,
    },
  ].filter(truthy).filter(visibleForCompany)

  // Settings children
  const settingsChildren = [
    {
      label: $t('settings.profile.title'),
      to: '/settings/profile',
      exact: true,
      onSelect: close,
    },
    {
      label: $t('authorizedApps.title'),
      to: '/settings/authorized-apps',
      onSelect: close,
    },
    {
      label: $t('settings.organization'),
      to: '/settings/organization',
      onSelect: close,
    },
    can(P.ORG_MANAGE_MEMBERS) && {
      label: $t('settings.team'),
      to: '/settings/team',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && {
      label: $t('bankAccounts.title'),
      to: '/settings/bank-accounts',
      onSelect: close,
    },
    can(P.SERIES_VIEW) && {
      label: $t('documentSeries.title'),
      to: '/settings/document-series',
      onSelect: close,
    },
    can(P.PRODUCT_VIEW) && {
      label: $t('productCategories.title'),
      to: '/settings/product-categories',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && {
      label: $t('vatRates.title'),
      to: '/settings/vat-rates',
      onSelect: close,
    },
    can(P.EMAIL_TEMPLATE_VIEW) && {
      label: $t('emailTemplates.title'),
      to: '/settings/email-templates',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && {
      label: $t('pdfTemplates.title'),
      to: '/settings/pdf-templates',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && authStore.plan?.features?.whiteLabel && {
      label: $t('whiteLabel.title'),
      to: '/settings/white-label',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && authStore.plan?.features?.whiteLabel && {
      label: $t('emailSender.title'),
      to: '/settings/email-sender',
      onSelect: close,
    },
    can(P.COMPANY_EDIT) && {
      label: $t('settings.modules.title'),
      to: '/settings/modules',
      onSelect: close,
    },
  ].filter(truthy)

  // Data children
  const dataChildren = [
    can(P.IMPORT_MANAGE) && {
      label: $t('importExport.title'),
      to: '/settings/import-export',
      onSelect: close,
    },
    can(P.BORDEROU_VIEW) && {
      label: $t('borderou.title'),
      to: '/settings/borderou',
      onSelect: close,
    },
    can(P.SETTINGS_VIEW) && {
      label: $t('bankStatement.title'),
      to: '/settings/extrase-bancare',
      onSelect: close,
    },
    can(P.BACKUP_MANAGE) && {
      label: $t('backup.title'),
      to: '/settings/backup',
      onSelect: close,
    },
  ].filter(truthy)

  // Integrations children
  const integrationsChildren = [
    {
      label: $t('settings.notifications'),
      to: '/settings/notifications',
      onSelect: close,
    },
    can(P.WEBHOOK_VIEW) && {
      label: $t('webhooks.title'),
      to: '/settings/webhooks',
      onSelect: close,
    },
    can(P.API_KEY_VIEW) && {
      label: $t('apiKeys.title'),
      to: '/settings/api-keys',
      onSelect: close,
    },
    can(P.OAUTH2_APP_VIEW) && {
      label: $t('oauth2.title'),
      to: '/settings/oauth-apps',
      onSelect: close,
    },
    can(P.ORG_MANAGE_BILLING) && !authStore.isSelfHosted && {
      label: $t('settings.billingPage.title'),
      to: '/settings/billing',
      onSelect: close,
    },
    can(P.ORG_MANAGE_BILLING) && !authStore.isSelfHosted && {
      label: $t('settings.billingPage.stripeConnect'),
      to: '/settings/payments',
      onSelect: close,
    },
    can(P.ORG_MANAGE_BILLING) && {
      label: $t('licenseKeys.title'),
      to: '/settings/license-keys',
      onSelect: close,
    },
  ].filter(truthy).filter(visibleForCompany)

  // Group 2: Management — reports, settings, data, integrations
  const group2 = [
    can(P.COMPANY_VIEW) && {
      label: $t('nav.companies'),
      icon: 'i-lucide-building-2',
      to: '/companies',
      onSelect: close,
    },
    can(P.REPORT_VIEW) && isModuleEnabled(MODULE_KEYS.REPORTS) && {
      label: $t('nav.reports'),
      icon: 'i-lucide-bar-chart-3',
      to: '/reports',
      type: 'trigger' as const,
      children: [
        { label: $t('reports.salesAnalysis.title'), to: '/reports/sales', onSelect: close },
        { label: $t('reports.vatReportTitle'), to: '/reports/vat', onSelect: close },
        { label: $t('reports.balanceAnalysis.title'), to: '/reports/balances', onSelect: close },
        { label: $t('reports.expensesTitle'), to: '/reports/expenses', onSelect: close },
        ...(isModuleEnabled(MODULE_KEYS.CASH_REGISTER) ? [{ label: $t('reports.cashRegister.title'), to: '/reports/cash-register', onSelect: close }] : []),
      ],
    },
    {
      label: $t('nav.settings'),
      icon: 'i-lucide-settings',
      to: '/settings',
      type: 'trigger' as const,
      children: settingsChildren,
    },
    dataChildren.length > 0 && {
      label: $t('settings.sections.data'),
      icon: 'i-lucide-database',
      to: '/settings/import-export',
      type: 'trigger' as const,
      children: dataChildren,
    },
    integrationsChildren.length > 1 && {
      label: $t('settings.sections.integrations'),
      icon: 'i-lucide-plug',
      to: '/settings/notifications',
      type: 'trigger' as const,
      children: integrationsChildren,
    },
  ].filter(truthy).filter(visibleForCompany)

  const group3 = authStore.isSuperAdmin ? [{
    label: $t('nav.admin'),
    icon: 'i-lucide-shield',
    to: '/admin',
    type: 'trigger' as const,
    defaultOpen: true,
    children: [
      { label: $t('admin.title'), to: '/admin', exact: true, onSelect: close },
      { label: $t('admin.health.title'), to: '/admin/health', onSelect: close },
      { label: $t('admin.users'), to: '/admin/users', onSelect: close },
      { label: $t('admin.activity.title'), to: '/admin/activity', onSelect: close },
      { label: $t('admin.organizations'), to: '/admin/organizations', onSelect: close },
      { label: $t('admin.revenue'), to: '/admin/revenue', onSelect: close },
      { label: $t('admin.auditLogs'), to: '/admin/audit-logs', onSelect: close },
      { label: $t('admin.emailLogs'), to: '/admin/email-logs', onSelect: close },
      { label: $t('admin.lifecycleEmailsNav'), to: '/admin/email-log', onSelect: close },
      { label: $t('admin.telemetry'), to: '/admin/telemetry', onSelect: close },
      { label: $t('admin.versionGate.title'), to: '/admin/version-gate', onSelect: close },
    ],
  }] : []

  return [group1, group2, group3]
})

// Shortcut keys for nav items (used in Cmd+K search)
const navKbds: Record<string, string[]> = {
  '/dashboard': ['G', 'H'],
  '/invoices': ['G', 'I'],
  '/proforma-invoices': ['G', 'O'],
  '/delivery-notes': ['G', 'A'],
  '/receipts': ['G', 'B'],
  '/recurring-invoices': ['G', 'T'],
  '/clients': ['G', 'C'],
  '/products': ['G', 'P'],
  '/suppliers': ['G', 'F'],
  '/efactura': ['G', 'E'],
  '/settings': ['G', 'S'],
  '/reports': ['G', 'R'],
}

const bottomLinks = [{
  label: 'API Docs',
  icon: 'i-lucide-book-open',
  slot: 'api-docs' as const,
  to: 'https://docs.storno.ro',
  target: '_blank',
}, {
  label: 'Help & Support',
  icon: 'i-lucide-life-buoy',
  to: 'https://storno.ro/contact',
  target: '_blank',
}]

// Search groups for Cmd+K modal: matching records first, then the pages
const { searchTerm: globalSearchTerm, loading: globalSearchLoading, groups: recordGroups } = useGlobalSearch()

const searchGroups = computed(() => [...recordGroups.value, {
  id: 'navigation',
  label: $t('globalSearch.groups.pages'),
  items: links.value.flat().map(item => ({
    ...item,
    kbds: navKbds[item.to as string],
  })),
}])
</script>

<template>
  <UDashboardGroup unit="rem">
    <UDashboardSidebar
      id="default"
      v-model:open="open"
      collapsible
      resizable
      class="bg-elevated/25"
      :ui="{ footer: 'lg:border-t lg:border-default' }"
    >
      <template #header="{ collapsed }">
        <ClientOnly>
          <CompanySelector :collapsed="collapsed" />
        </ClientOnly>
      </template>

      <template #default="{ collapsed }">
        <UDashboardSearchButton :collapsed="collapsed" class="bg-transparent ring-default" />

        <UNavigationMenu
          :collapsed="collapsed"
          :items="links[0]"
          orientation="vertical"
          tooltip
          popover
          highlight
        />

        <UNavigationMenu
          :collapsed="collapsed"
          :items="links[1]"
          orientation="vertical"
          tooltip
          popover
          highlight
        />

        <UNavigationMenu
          v-if="links[2]?.length"
          :collapsed="collapsed"
          :items="links[2]"
          orientation="vertical"
          tooltip
          popover
          highlight
        />

        <div class="mt-auto" />

        <SidebarPlanBadge :collapsed="collapsed" />

        <UNavigationMenu
          :collapsed="collapsed"
          :items="bottomLinks"
          orientation="vertical"
          tooltip
        >
          <template #api-docs-leading>
            <img :src="logoSrc" :alt="appName" class="h-4 w-auto shrink-0" />
          </template>
        </UNavigationMenu>
      </template>

      <template #footer="{ collapsed }">
        <div class="flex items-center min-w-0" :class="collapsed ? 'justify-center' : 'gap-1'">
          <UTooltip :text="$t('shortcuts.title')" :kbds="['?']">
            <UButton
              icon="i-lucide-keyboard"
              color="neutral"
              variant="ghost"
              square
              @click="isShortcutsModalOpen = true"
            />
          </UTooltip>
          <AppNotificationBell />
          <ClientOnly>
            <AppUserMenu :collapsed="collapsed" class="flex-1 min-w-0" />
          </ClientOnly>
        </div>
      </template>
    </UDashboardSidebar>

    <UDashboardSearch
      v-model:search-term="globalSearchTerm"
      :groups="searchGroups"
      :loading="globalSearchLoading"
      :placeholder="$t('globalSearch.placeholder')"
    />

    <div :key="companyStore.currentCompanyId || ''" class="min-h-svh min-w-0 flex-1 flex flex-col">
      <AppImpersonationBanner />
      <div class="contents">
        <slot />
      </div>
    </div>

    <NotificationsSlideover />
    <KeyboardShortcutsModal />
  </UDashboardGroup>
</template>
