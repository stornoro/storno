<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const authStore = useAuthStore()
const { groups } = useSettingsNav()

useHead({ title: $t('nav.settings') })

// Things worth fixing, read from what is already loaded. Each one links to its page.
const attention = computed(() => {
  const list: { text: string, to: string }[] = []
  if (authStore.user && authStore.user.mfaEnabled === false) {
    list.push({ text: $t('settings.nav.attention.mfa'), to: '/settings/security' })
  }
  return list
})
</script>

<template>
  <div class="max-w-6xl">
    <SettingsPageHeader :title="$t('nav.settings')" :description="$t('settings.nav.overviewDescription')" />

    <div
      v-if="attention.length"
      class="mb-5 flex items-start gap-2.5 rounded-lg border border-warning/30 bg-warning/10 px-3 py-2.5 text-sm"
      role="status"
    >
      <UIcon name="i-lucide-triangle-alert" class="mt-0.5 size-4 shrink-0 text-warning" />
      <ul class="space-y-0.5">
        <li v-for="item in attention" :key="item.to">
          <NuxtLink :to="item.to" class="font-medium text-highlighted hover:underline">{{ item.text }}</NuxtLink>
        </li>
      </ul>
    </div>

    <div class="grid items-start gap-4 md:grid-cols-2 xl:grid-cols-3">
      <section v-for="group in groups" :key="group.key" class="overflow-hidden rounded-lg border border-default bg-default">
        <header class="px-4 pt-3.5 pb-2.5">
          <h2 class="text-[15px] font-semibold text-highlighted">{{ group.label }}</h2>
          <p class="text-[13px] text-muted">{{ group.description }}</p>
        </header>
        <NuxtLink
          v-for="item in group.items"
          :key="item.key"
          :to="item.to"
          class="group flex items-center gap-3 border-t border-default px-4 py-2.5 hover:bg-elevated/60"
        >
          <UIcon :name="item.icon" class="size-4 shrink-0 text-muted" />
          <div class="min-w-0 flex-1">
            <div class="flex items-center gap-2 text-sm font-medium text-highlighted">
              {{ item.label }}
              <UBadge v-if="item.badge" :color="item.badge.color" variant="subtle" size="sm">{{ item.badge.label }}</UBadge>
            </div>
            <p class="truncate text-[13px] text-muted">{{ item.description }}</p>
          </div>
          <UIcon name="i-lucide-chevron-right" class="size-4 shrink-0 text-dimmed group-hover:text-muted" />
        </NuxtLink>
      </section>
    </div>
  </div>
</template>
