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
const { groups: settingsGroups } = useSettingsNav()
const open = ref(false)

// Primary navigation links, one array per sidebar section:
// [main, documents, anaf, records, management, system]
const links = computed(() => {
  const close = () => { open.value = false }

  const main = [
    {
      label: $t('nav.dashboard'),
      icon: 'i-lucide-layout-dashboard',
      to: '/dashboard',
      onSelect: close,
    },
  ].filter(visibleForCompany)

  const documents = [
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
  ].filter(truthy).filter(visibleForCompany)

  const anaf = [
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
  ].filter(truthy).filter(visibleForCompany)

  const records = [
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

  // Company administration: companies, reports, settings, data, integrations
  const management = [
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
      onSelect: close,
    },
  ].filter(truthy).filter(visibleForCompany)

  const system = authStore.isSuperAdmin ? [{
    label: $t('nav.admin'),
    icon: 'i-lucide-shield',
    to: '/admin',
    type: 'trigger' as const,
    defaultOpen: true,
    children: [
      { label: $t('admin.title'), to: '/admin', exact: true, onSelect: close },
      { label: $t('admin.health.title'), to: '/admin/health', onSelect: close },
      { label: $t('admin.apiUsage.title'), to: '/admin/api-usage', onSelect: close },
      { label: $t('admin.users'), to: '/admin/users', onSelect: close },
      { label: $t('admin.activity.title'), to: '/admin/activity', onSelect: close },
      { label: $t('admin.organizations'), to: '/admin/organizations', onSelect: close },
      { label: $t('admin.revenue'), to: '/admin/revenue', onSelect: close },
      { label: $t('admin.auditLogs'), to: '/admin/audit-logs', onSelect: close },
      { label: $t('admin.emailLogs'), to: '/admin/email-logs', onSelect: close },
      { label: $t('admin.emailSuppressionsNav'), to: '/admin/email-suppressions', onSelect: close },
      { label: $t('admin.lifecycleEmailsNav'), to: '/admin/email-log', onSelect: close },
      { label: $t('admin.telemetry'), to: '/admin/telemetry', onSelect: close },
      { label: $t('admin.versionGate.title'), to: '/admin/version-gate', onSelect: close },
    ],
  }] : []

  return [main, documents, anaf, records, management, system]
})

// Sidebar sections with their captions. Empty sections are dropped so a
// caption never sits above nothing.
const navSections = computed(() => {
  const [main = [], documents = [], anaf = [], records = [], management = [], system = []] = links.value
  return [
    { key: 'main', label: '', items: main },
    { key: 'documents', label: $t('nav.groups.documents'), items: documents },
    { key: 'anaf', label: $t('nav.groups.anaf'), items: anaf },
    { key: 'records', label: $t('nav.groups.records'), items: records },
    { key: 'management', label: $t('nav.groups.management'), items: management },
    { key: 'system', label: $t('nav.groups.system'), items: system },
  ].filter(section => section.items.length > 0)
})

function navUi(collapsed: boolean | undefined) {
  return {
    root: 'gap-0',
    link: [
      'min-h-8 max-[760px]:min-h-11 gap-2.5 py-1.5 text-[13px] before:rounded-md',
      'data-active:font-semibold data-active:before:bg-primary/10 dark:data-active:before:bg-primary/15',
      collapsed ? 'min-h-9 justify-center px-0' : 'px-2.5',
    ].join(' '),
    linkLeadingIcon: 'size-[17px]',
    linkTrailingIcon: 'size-4',
    childList: 'ms-[18px] [&_[data-slot=link]]:text-xs',
  }
}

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

const bottomLinks = computed(() => [{
  label: $t('nav.apiDocs'),
  icon: 'i-lucide-book-open',
  to: 'https://docs.storno.ro',
}, {
  label: $t('nav.help'),
  icon: 'i-lucide-life-buoy',
  to: 'https://storno.ro/contact',
}])

// Search groups for Cmd+K modal: matching records first, then the pages
const { searchTerm: globalSearchTerm, loading: globalSearchLoading, groups: recordGroups } = useGlobalSearch()

const searchGroups = computed(() => [...recordGroups.value, {
  id: 'navigation',
  label: $t('globalSearch.groups.pages'),
  items: links.value.flat().map(item => ({
    ...item,
    kbds: navKbds[item.to as string],
  })),
}, {
  // Settings pages have no sidebar entries of their own, so the palette lists them here.
  id: 'settings',
  label: $t('nav.settings'),
  items: settingsGroups.value.flatMap(group => group.items.map(item => ({
    label: item.label,
    suffix: group.label,
    icon: item.icon,
    to: item.to,
  }))),
}])
</script>

<template>
  <UDashboardGroup unit="rem">
    <UDashboardSidebar
      id="default"
      v-model:open="open"
      collapsible
      resizable
      class="bg-default"
      :ui="{
        header: 'h-14 px-3 sm:px-3',
        body: 'gap-0 p-0 sm:px-0 overflow-hidden',
        footer: 'flex-col items-stretch gap-0 border-t border-default px-3 py-2 sm:px-3',
      }"
    >
      <template #header="{ collapsed }">
        <div class="flex min-w-0 flex-1 items-center gap-2" :class="collapsed ? 'justify-center' : 'ps-1.5'">
          <NuxtLink
            to="/dashboard"
            class="flex min-w-0 items-center gap-2 rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary"
            :aria-label="appName"
          >
            <img :src="logoSrc" alt="" class="h-[22px] w-auto max-w-10 shrink-0 object-contain">
            <span v-if="!collapsed" class="truncate text-lg font-semibold tracking-tight text-highlighted">{{ appName }}</span>
          </NuxtLink>
        </div>
      </template>

      <template #default="{ collapsed }">
        <div class="flex shrink-0 flex-col gap-3 pb-2" :class="collapsed ? 'px-2' : 'px-3'">
          <ClientOnly>
            <CompanySelector :collapsed="collapsed" />
          </ClientOnly>

          <UDashboardSearchButton
            :collapsed="collapsed"
            :label="$t('nav.search')"
            tooltip
            class="ring-default bg-default"
            :class="collapsed && 'justify-center'"
          />
        </div>

        <nav
          class="min-h-0 flex-1 overflow-y-auto pb-3 [scrollbar-width:thin]"
          :class="collapsed ? 'px-2' : 'px-2.5'"
          :aria-label="$t('nav.mainNavigation')"
        >
          <!-- The menu depends on permissions that the server render does not have. Rendered
               on the server it came out shorter, and hydration left links with another entry's
               address and active state. -->
          <ClientOnly>
          <template v-for="section in navSections" :key="section.key">
            <p
              v-if="section.label && !collapsed"
              class="px-2.5 pt-[18px] pb-1.5 text-[10px] font-semibold uppercase tracking-[0.06em] text-muted"
            >
              {{ section.label }}
            </p>
            <div v-else-if="section.label" class="mx-2 my-2 h-px bg-border" aria-hidden="true" />

            <UNavigationMenu
              :collapsed="collapsed"
              :items="section.items"
              orientation="vertical"
              tooltip
              popover
              highlight
              :ui="navUi(collapsed)"
            />
          </template>
          </ClientOnly>
        </nav>
      </template>

      <template #footer="{ collapsed }">
        <SidebarPlanBadge :collapsed="collapsed" class="mb-0.5" :class="collapsed && 'flex justify-center'" />

        <div class="flex" :class="collapsed ? 'flex-col items-center' : 'items-center gap-1'">
          <template v-for="link in bottomLinks" :key="link.to">
            <UTooltip v-if="collapsed" :text="link.label" :content="{ side: 'right' }">
              <UButton
                :icon="link.icon"
                :to="link.to"
                target="_blank"
                :aria-label="link.label"
                color="neutral"
                variant="ghost"
                size="sm"
                square
              />
            </UTooltip>
            <UButton
              v-else
              :icon="link.icon"
              :label="link.label"
              :to="link.to"
              target="_blank"
              color="neutral"
              variant="ghost"
              size="xs"
              class="text-muted hover:text-highlighted"
            />
          </template>
        </div>

        <div
          class="mt-1.5 flex min-w-0 border-t border-default pt-2"
          :class="collapsed ? 'flex-col items-center gap-1' : 'items-center gap-1'"
        >
          <UTooltip :text="$t('shortcuts.title')" :kbds="['?']">
            <UButton
              icon="i-lucide-keyboard"
              color="neutral"
              variant="ghost"
              square
              :aria-label="$t('shortcuts.title')"
              @click="isShortcutsModalOpen = true"
            />
          </UTooltip>
          <AppNotificationBell />
          <ClientOnly>
            <AppUserMenu :collapsed="collapsed" :class="!collapsed && 'flex-1 min-w-0'" />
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
