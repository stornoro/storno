<script setup lang="ts">
import { readConsent, stornoParentDomain, writeConsent } from '~/utils/marketingConsent'

const { t, locale } = useI18n()
const visible = ref(false)
const policyUrl = computed(() => locale.value === 'ro' ? 'https://storno.ro/cookies' : `https://storno.ro/${locale.value}/cookies`)

// Only on Storno's own domains: self-hosted and white-label installs set no
// marketing cookies, so there is nothing to ask.
onMounted(() => {
  if (stornoParentDomain(window.location.hostname) && !readConsent()) visible.value = true
})

function choose(value: 'accepted' | 'declined') {
  writeConsent(value)
  visible.value = false
}
</script>

<template>
  <Transition
    enter-active-class="transition duration-300 ease-out"
    enter-from-class="translate-y-full opacity-0"
    enter-to-class="translate-y-0 opacity-100"
    leave-active-class="transition duration-200 ease-in"
    leave-from-class="translate-y-0 opacity-100"
    leave-to-class="translate-y-full opacity-0"
  >
    <div
      v-if="visible"
      role="dialog"
      aria-live="polite"
      :aria-label="t('cookieBanner.title')"
      class="fixed inset-x-0 bottom-0 z-50 px-4 pb-4 sm:px-6 sm:pb-6"
    >
      <div class="mx-auto max-w-4xl rounded-xl border border-default bg-default/95 backdrop-blur shadow-lg p-4 sm:p-5 flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
        <div class="text-sm text-default leading-relaxed">
          <p class="font-medium mb-1">{{ t('cookieBanner.title') }}</p>
          <p class="text-muted">
            {{ t('cookieBanner.message') }}
            <a :href="policyUrl" target="_blank" rel="noopener" class="underline hover:text-default">{{ t('cookieBanner.learnMore') }}</a>
          </p>
        </div>
        <div class="flex gap-2 shrink-0">
          <UButton color="neutral" variant="ghost" size="sm" @click="choose('declined')">
            {{ t('cookieBanner.decline') }}
          </UButton>
          <UButton color="primary" size="sm" @click="choose('accepted')">
            {{ t('cookieBanner.accept') }}
          </UButton>
        </div>
      </div>
    </div>
  </Transition>
</template>
