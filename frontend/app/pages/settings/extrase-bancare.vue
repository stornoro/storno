<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

await navigateTo({ path: '/settings/collections', query: { tab: 'bank' } }, { replace: true })
</script>

<template>
  <div />
</template>
