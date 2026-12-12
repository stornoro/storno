<template>
  <div class="min-h-screen flex bg-default">
    <!-- Brand panel (hidden on mobile) -->
    <div class="auth-brand hidden lg:flex lg:w-1/2 flex-col justify-between gap-10 border-r border-default bg-primary/5 dark:bg-primary/10 p-10 xl:p-12">
      <NuxtLink to="/" class="inline-flex items-center gap-3 self-start">
        <img src="/logo.png" alt="" class="h-8 w-auto">
        <span class="text-lg font-semibold tracking-tight text-highlighted">Storno.ro</span>
      </NuxtLink>

      <div class="max-w-lg space-y-7">
        <div class="space-y-3.5">
          <h1 class="text-4xl xl:text-5xl font-semibold tracking-tight leading-[1.1] text-highlighted">
            {{ $t('app.tagline') }}
          </h1>
          <p class="text-base leading-relaxed text-muted">{{ $t('auth.brandSubtitle') }}</p>
        </div>

        <AuthFlowDemo />
      </div>

      <ul class="flex flex-wrap gap-x-7 gap-y-3 text-sm text-toned">
        <li v-for="point in points" :key="point" class="flex items-center gap-2">
          <UIcon name="i-lucide-check" class="size-4 shrink-0 text-primary" />
          {{ point }}
        </li>
      </ul>
    </div>

    <!-- Form panel -->
    <div class="flex-1 flex items-center justify-center px-4 py-12">
      <div class="w-full max-w-[400px]">
        <!-- Mobile-only logo -->
        <div class="lg:hidden text-center mb-8">
          <NuxtLink to="/" class="inline-flex flex-col items-center gap-3">
            <img src="/logo.png" alt="Storno.ro" class="h-12 w-auto">
            <span class="text-2xl font-semibold tracking-tight text-highlighted">Storno.ro</span>
          </NuxtLink>
        </div>
        <slot />
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
const { t: $t } = useI18n()

const points = computed(() => [
  $t('auth.brandPointEfactura'),
  $t('landing.feature2Title'),
  $t('auth.brandPointPdf'),
])
</script>

<style scoped>
/* Fine grid over the brand tint. Drawn from the text colour, so it follows light and dark. */
.auth-brand {
  --auth-grid: color-mix(in oklab, var(--ui-text) 5%, transparent);
  background-image:
    linear-gradient(var(--auth-grid) 1px, transparent 1px),
    linear-gradient(90deg, var(--auth-grid) 1px, transparent 1px);
  background-size: 48px 48px;
}
</style>
