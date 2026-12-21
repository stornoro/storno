<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

await navigateTo({ path: '/settings/collections', query: { tab: 'marketplace' } }, { replace: true })
</script>

<template>
  <div />
</template>
