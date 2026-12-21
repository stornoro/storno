<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const route = useRoute()
const { groups } = useSettingsNav()

const query = ref('')

// The menu filtered by what was typed. A group stays when its name or one of its pages matches.
const filtered = computed(() => {
  const needle = query.value.trim().toLocaleLowerCase()
  if (!needle) return groups.value
  return groups.value
    .map(group => ({
      ...group,
      items: group.label.toLocaleLowerCase().includes(needle)
        ? group.items
        : group.items.filter(item => `${item.label} ${item.description}`.toLocaleLowerCase().includes(needle)),
    }))
    .filter(group => group.items.length > 0)
})

const isOverview = computed(() => route.path === '/settings')
const isActive = (to: string) => route.path === to || route.path.startsWith(`${to}/`)
</script>

<template>
  <UDashboardPanel id="settings" :ui="{ body: 'p-0 sm:p-0 gap-0 sm:gap-0' }">
    <template #header>
      <UDashboardNavbar :title="$t('nav.settings')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div class="flex min-h-full items-stretch">
        <aside class="hidden w-60 shrink-0 border-e border-default bg-default lg:block">
          <nav class="sticky top-0 max-h-[calc(100dvh-var(--ui-header-height))] overflow-y-auto px-3 pt-5 pb-8" :aria-label="$t('nav.settings')">
            <UInput
              v-model="query"
              icon="i-lucide-search"
              :placeholder="$t('settings.nav.search')"
              class="mb-2 w-full"
              size="sm"
            />
            <NuxtLink
              to="/settings"
              class="flex h-8 items-center gap-2.5 rounded-md px-2.5 text-[13px] font-medium text-default hover:bg-elevated"
              :class="isOverview ? 'bg-primary/10 font-semibold text-primary hover:bg-primary/10' : ''"
            >
              <UIcon name="i-lucide-layout-grid" class="size-4 shrink-0" />
              {{ $t('settings.nav.all') }}
            </NuxtLink>
            <div v-for="group in filtered" :key="group.key">
              <h2 class="mt-[18px] mb-1.5 px-2.5 text-[11px] font-bold tracking-wider text-muted uppercase">{{ group.label }}</h2>
              <NuxtLink
                v-for="item in group.items"
                :key="item.key"
                :to="item.to"
                class="flex h-8 items-center gap-2.5 rounded-md px-2.5 text-[13px] font-medium text-default hover:bg-elevated"
                :class="isActive(item.to) ? 'bg-primary/10 font-semibold text-primary hover:bg-primary/10' : ''"
                :aria-current="isActive(item.to) ? 'page' : undefined"
              >
                <UIcon :name="item.icon" class="size-4 shrink-0" />
                <span class="truncate">{{ item.label }}</span>
              </NuxtLink>
            </div>
            <p v-if="filtered.length === 0" class="px-2.5 pt-4 text-[13px] text-muted">{{ $t('settings.nav.noMatch') }}</p>
          </nav>
        </aside>

        <div class="min-w-0 flex-1 px-4 pt-5 pb-10 sm:px-6 lg:px-10 lg:pt-7">
          <UButton
            v-if="!isOverview"
            to="/settings"
            icon="i-lucide-arrow-left"
            variant="link"
            color="neutral"
            size="sm"
            class="mb-3 -ms-2.5 lg:hidden"
            :label="$t('settings.nav.all')"
          />
          <NuxtPage />
        </div>
      </div>
    </template>
  </UDashboardPanel>
</template>
