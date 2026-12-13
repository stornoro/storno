<script setup lang="ts">
/**
 * Where an audited change came from, as the backend classifies it
 * (App\Service\Audit\AuditSource): web, mobile apps, MCP, OAuth app, API key,
 * Stripe app or system. The detail is the OAuth client or the API key name.
 */
const props = defineProps<{ source?: { kind: string; detail: string | null } | null }>()
const { t: $t } = useI18n()

const meta: Record<string, { icon: string; color: 'primary' | 'neutral' | 'info' | 'success' | 'warning' }> = {
  web: { icon: 'i-lucide-globe', color: 'neutral' },
  ios: { icon: 'i-lucide-smartphone', color: 'info' },
  android: { icon: 'i-lucide-smartphone', color: 'info' },
  mcp: { icon: 'i-lucide-bot', color: 'primary' },
  oauth: { icon: 'i-lucide-plug', color: 'success' },
  api_key: { icon: 'i-lucide-key-round', color: 'warning' },
  stripe_app: { icon: 'i-lucide-credit-card', color: 'success' },
  system: { icon: 'i-lucide-cog', color: 'neutral' },
  unknown: { icon: 'i-lucide-circle-help', color: 'neutral' },
}

const kind = computed(() => (props.source?.kind && meta[props.source.kind] ? props.source.kind : 'unknown'))
const label = computed(() => {
  const base = $t(`admin.auditSource.${kind.value}`)
  return props.source?.detail ? `${base} · ${props.source.detail}` : base
})
</script>

<template>
  <UBadge :color="meta[kind]!.color" variant="subtle" size="sm" :icon="meta[kind]!.icon" class="max-w-56">
    <span class="truncate">{{ label }}</span>
  </UBadge>
</template>
