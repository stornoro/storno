<script setup lang="ts">
// Title block of a Settings page. With no props it takes the title and the description from
// the Settings menu entry of the current route, so a page and its menu label cannot drift.
const props = defineProps<{ title?: string, description?: string }>()

const { t: $t } = useI18n()
const { current } = useSettingsNav()

const heading = computed(() => props.title ?? current.value?.item.label ?? $t('nav.settings'))
const lead = computed(() => props.description ?? current.value?.item.description)
</script>

<template>
  <header class="mb-6">
    <nav class="mb-1.5 flex items-center gap-1.5 text-xs text-muted" :aria-label="$t('settings.nav.breadcrumb')">
      <NuxtLink to="/settings" class="hover:text-highlighted">{{ $t('nav.settings') }}</NuxtLink>
      <template v-if="current">
        <span aria-hidden="true">/</span>
        <span>{{ current.group.label }}</span>
      </template>
    </nav>
    <div class="flex flex-wrap items-start justify-between gap-x-6 gap-y-3">
      <div class="min-w-0">
        <h1 class="text-[22px] leading-8 font-bold tracking-tight text-highlighted">{{ heading }}</h1>
        <p v-if="lead" class="mt-0.5 text-sm text-muted">{{ lead }}</p>
      </div>
      <div v-if="$slots.default" class="flex flex-wrap items-center gap-2">
        <slot />
      </div>
    </div>
  </header>
</template>
