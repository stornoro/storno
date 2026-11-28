<template>
  <UCard :ui="{ body: 'space-y-4' }">
    <USkeleton class="h-4 w-32 rounded" />
    <USkeleton class="h-32 w-full rounded-lg" />
    <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
      <USkeleton v-for="i in 3" :key="i" class="h-16 rounded-lg" />
    </div>
    <USkeleton class="h-40 w-full rounded-lg" />
  </UCard>
</template>
