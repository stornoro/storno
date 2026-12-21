<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('settings.modules.title') })
const companyStore = useCompanyStore()
const toast = useToast()
const { MODULE_KEYS } = useModules()

const saving = ref(false)

const allModules = [
  { key: MODULE_KEYS.DELIVERY_NOTES, label: $t('nav.deliveryNotes'), icon: 'i-lucide-package-check' },
  { key: MODULE_KEYS.RECEIPTS, label: $t('nav.receipts'), icon: 'i-lucide-receipt' },
  { key: MODULE_KEYS.PROFORMA_INVOICES, label: $t('nav.proformaInvoices'), icon: 'i-lucide-file-check' },
  { key: MODULE_KEYS.RECURRING_INVOICES, label: $t('nav.recurringInvoices'), icon: 'i-lucide-repeat' },
  { key: MODULE_KEYS.REPORTS, label: $t('nav.reports'), icon: 'i-lucide-bar-chart-3' },
  { key: MODULE_KEYS.CASH_REGISTER, label: $t('reports.cashRegister.title'), icon: 'i-lucide-coins' },
  { key: MODULE_KEYS.EFACTURA, label: $t('nav.efactura'), icon: 'i-lucide-cloud-download' },
  { key: MODULE_KEYS.SPV_MESSAGES, label: $t('nav.spvMessages'), icon: 'i-lucide-mail' },
  { key: MODULE_KEYS.POS, label: $t('settings.modules.pos'), icon: 'i-lucide-shopping-cart', description: $t('settings.modules.posDescription') },
]

const toggles = ref<Record<string, boolean>>({})
const snapshot = ref('')
const dirty = computed(() => JSON.stringify(toggles.value) !== snapshot.value)

function loadToggles() {
  const enabled = companyStore.currentCompany?.enabledModules
  for (const mod of allModules) {
    toggles.value[mod.key] = isModuleEnabledIn(enabled, mod.key)
  }
  snapshot.value = JSON.stringify(toggles.value)
}

loadToggles()

watch(() => companyStore.currentCompany?.enabledModules, () => {
  loadToggles()
})

async function onSave() {
  const companyId = companyStore.currentCompanyId
  if (!companyId) return

  saving.value = true

  // Always send the full effective list. The server stores null when it equals
  // the default set, so turning a module on or off never drops the others.
  const enabledModules = allModules.filter(m => toggles.value[m.key]).map(m => m.key)

  const result = await companyStore.updateCompany(companyId, { enabledModules } as any)
  if (result) {
    snapshot.value = JSON.stringify(toggles.value)
    toast.add({ title: $t('common.saved'), color: 'success' })
  }
  else {
    toast.add({ title: companyStore.error || $t('common.error'), color: 'error' })
  }

  saving.value = false
}
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('settings.modules.description')" />

    <SettingsCard rows>
      <SettingsRow
        v-for="mod in allModules"
        :key="mod.key"
        :title="mod.label"
        :description="mod.description"
        :icon="mod.icon"
      >
        <USwitch v-model="toggles[mod.key]" size="sm" />
      </SettingsRow>
    </SettingsCard>

    <SettingsSaveBar :dirty="dirty" :loading="saving" @save="onSave" @discard="loadToggles" />
  </div>
</template>
