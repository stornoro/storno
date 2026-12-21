<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

type Tab = 'couriers' | 'bank' | 'marketplace'

const { t: $t } = useI18n()
const { can } = usePermissions()
const { isIndividual } = useIndividual()
const route = useRoute()
const router = useRouter()
useHead({ title: $t('settings.nav.collections') })

const sources = { couriers: 'borderou', bank: 'bank_statement', marketplace: 'marketplace' } as const

const tabs = computed(() => {
  const settings = can(P.SETTINGS_VIEW)
  return [
    { value: 'couriers', label: $t('settings.collections.tabCouriers'), icon: 'i-lucide-truck', show: can(P.BORDEROU_VIEW) && !isIndividual.value },
    { value: 'bank', label: $t('settings.collections.tabBank'), icon: 'i-lucide-landmark', show: settings },
    { value: 'marketplace', label: $t('settings.collections.tabMarketplace'), icon: 'i-lucide-store', show: settings },
  ].filter(t => t.show)
})

const activeTab = computed<Tab | null>({
  get: () => {
    const wanted = String(route.query.tab ?? '')
    return (tabs.value.find(t => t.value === wanted)?.value ?? tabs.value[0]?.value ?? null) as Tab | null
  },
  set: (val) => {
    router.replace({ query: { ...route.query, tab: val ?? undefined } })
  },
})
</script>

<template>
  <div>
    <SettingsPageHeader />

    <template v-if="activeTab">
      <UTabs
        v-model="activeTab"
        :items="tabs"
        variant="link"
        :content="false"
        class="mb-5"
      />
      <BorderouSourceWorkbench
        :key="activeTab"
        :source-type="sources[activeTab]"
      />
    </template>
    <UEmpty
      v-else
      icon="i-lucide-lock"
      :title="$t('settings.collections.noAccess')"
      class="py-12"
    />
  </div>
</template>
