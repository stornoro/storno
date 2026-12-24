<script setup lang="ts">
import type { ApiUsageActor, ApiUsageThresholds } from '~/composables/useAdminApiUsage'

defineProps<{
  actors: ApiUsageActor[]
  thresholds: ApiUsageThresholds | null
  hours: number
  loading?: boolean
  failed?: boolean
  emptyText: string
}>()

const emit = defineEmits<{ select: [actor: ApiUsageActor] }>()

const { t: $t } = useI18n()
const L = useAdminApiUsageLabels()

const right = { th: 'text-right', td: 'text-right' }

const columns = [
  { id: 'caller', header: $t('admin.apiUsage.cols.caller') },
  { id: 'type', header: $t('admin.apiUsage.cols.type') },
  { id: 'organization', header: $t('admin.apiUsage.cols.organization') },
  { id: 'hits', header: $t('admin.apiUsage.cols.requests'), meta: { class: right } },
  { id: 'errors', header: $t('admin.apiUsage.cols.errors'), meta: { class: right } },
  { id: 'denied', header: $t('admin.apiUsage.cols.denied'), meta: { class: right } },
  { id: 'throttled', header: $t('admin.apiUsage.cols.throttled'), meta: { class: right } },
  { id: 'avgMs', header: $t('admin.apiUsage.cols.avgMs'), meta: { class: right } },
  { id: 'peak', header: $t('admin.apiUsage.cols.peak'), meta: { class: right } },
  { id: 'lastSeen', header: $t('admin.apiUsage.cols.lastSeen') },
  { id: 'lastIp', header: $t('admin.apiUsage.cols.lastIp') },
]

function shortId(id: string): string {
  return id.length > 8 ? id.slice(0, 8) : id
}
</script>

<template>
  <UTable :data="actors" :columns="columns" :loading="loading" :ui="{ td: 'align-top' }">
    <template #caller-cell="{ row }">
      <div class="min-w-48 max-w-xs whitespace-normal wrap-anywhere">
        <component
          :is="isCredentialActor(row.original) ? 'button' : 'span'"
          v-bind="isCredentialActor(row.original) ? { type: 'button' } : {}"
          class="text-left"
          :class="isCredentialActor(row.original) ? 'text-primary hover:underline cursor-pointer' : ''"
          @click="isCredentialActor(row.original) && emit('select', row.original)"
        >
          <span v-if="L.actorIsDeleted(row.original)" class="italic text-muted">
            {{ L.actorName(row.original) }} <span class="font-mono not-italic text-xs" :title="row.original.id">{{ shortId(row.original.id) }}</span>
          </span>
          <span v-else class="font-medium select-text">{{ L.actorName(row.original) }}</span>
        </component>
        <UBadge v-if="row.original.revoked" color="neutral" variant="subtle" size="sm" class="ml-1">{{ $t('admin.apiUsage.revoked') }}</UBadge>
        <div v-if="row.original.detail" class="text-xs text-muted font-mono select-text">{{ row.original.detail }}</div>
        <div v-if="row.original.flags.length" class="flex flex-wrap gap-1 mt-1">
          <UTooltip v-for="flag in row.original.flags" :key="flag" :text="L.flagHint(flag, thresholds, hours)">
            <UBadge :color="L.flagColor(flag)" variant="subtle" size="sm">{{ L.flagLabel(flag) }}</UBadge>
          </UTooltip>
        </div>
      </div>
    </template>

    <template #type-cell="{ row }">
      <UBadge color="neutral" variant="outline" size="sm">{{ L.typeLabel(row.original.type) }}</UBadge>
    </template>

    <template #organization-cell="{ row }">
      <div class="min-w-32 whitespace-normal">
        <NuxtLink
          v-if="row.original.organization"
          :to="`/admin/organizations/${row.original.organization.id}`"
          class="text-primary hover:underline"
        >{{ row.original.organization.name }}</NuxtLink>
        <span v-else class="text-muted">-</span>
        <div v-if="row.original.user" class="text-xs">
          <NuxtLink :to="`/admin/users/${row.original.user.id}`" class="text-muted hover:underline select-text">{{ row.original.user.email }}</NuxtLink>
        </div>
      </div>
    </template>

    <template #hits-cell="{ row }"><span class="tabular-nums">{{ L.number(row.original.hits) }}</span></template>
    <template #errors-cell="{ row }">
      <span
        class="tabular-nums"
        :class="row.original.serverErrors > 0 ? 'text-error' : row.original.clientErrors > 0 ? 'text-warning' : 'text-muted'"
        :title="$t('admin.apiUsage.routes.errorsTitle', { client: L.number(row.original.clientErrors), server: L.number(row.original.serverErrors) })"
      >{{ L.number(row.original.clientErrors + row.original.serverErrors) }}</span>
    </template>
    <template #denied-cell="{ row }">
      <span class="tabular-nums" :class="row.original.denied > 0 ? 'text-error' : 'text-muted'">{{ L.number(row.original.denied) }}</span>
    </template>
    <template #throttled-cell="{ row }">
      <span class="tabular-nums" :class="row.original.throttled > 0 ? 'text-warning' : 'text-muted'">{{ L.number(row.original.throttled) }}</span>
    </template>
    <template #avgMs-cell="{ row }"><span class="tabular-nums text-muted whitespace-nowrap">{{ L.ms(row.original.avgMs) }}</span></template>
    <template #peak-cell="{ row }"><span class="tabular-nums text-muted">{{ L.number(row.original.peakHourHits) }}</span></template>
    <template #lastSeen-cell="{ row }">
      <span class="text-sm text-muted whitespace-nowrap" :title="L.dateTime(row.original.lastSeenAt)">{{ L.relative(row.original.lastSeenAt) }}</span>
    </template>
    <template #lastIp-cell="{ row }"><span class="font-mono text-xs text-muted select-text">{{ row.original.lastIp || '-' }}</span></template>

    <template #empty>
      <div class="py-8 text-center text-sm" :class="failed ? 'text-error' : 'text-muted'">
        {{ failed ? $t('admin.apiUsage.loadFailed') : emptyText }}
      </div>
    </template>
  </UTable>
</template>
