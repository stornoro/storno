<script setup lang="ts">
definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('authorizedApps.title') })

const toast = useToast()
const { get, del } = useApi()
const { formatDateTime } = useDate()

interface AuthorizedApp {
  clientUuid: string
  name: string
  description: string | null
  logoUrl: string | null
  scopes: string[]
  lastActiveAt: string
}

const apps = ref<AuthorizedApp[]>([])
const loading = ref(true)
const revoking = ref<string | null>(null)
const appToRevoke = ref<AuthorizedApp | null>(null)
const revokeOpen = computed({
  get: () => appToRevoke.value !== null,
  set: (open) => { if (!open) appToRevoke.value = null },
})

async function loadApps() {
  loading.value = true
  try {
    const res = await get<{ data: AuthorizedApp[] }>('/v1/me/authorized-apps')
    apps.value = res.data ?? []
  } catch (e: any) {
    toast.add({ color: 'error', title: $t('common.error'), description: e?.data?.error ?? String(e) })
  } finally {
    loading.value = false
  }
}

async function revoke() {
  const app = appToRevoke.value
  if (!app) return

  revoking.value = app.clientUuid
  try {
    await del(`/v1/me/authorized-apps/${app.clientUuid}`)
    apps.value = apps.value.filter(a => a.clientUuid !== app.clientUuid)
    toast.add({ color: 'success', title: $t('authorizedApps.revokedTitle'), description: $t('authorizedApps.revokedMsg', { name: app.name }) })
  } catch (e: any) {
    toast.add({ color: 'error', title: $t('common.error'), description: e?.data?.error ?? String(e) })
  } finally {
    revoking.value = null
    appToRevoke.value = null
  }
}

onMounted(loadApps)
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('authorizedApps.description')" />

    <div v-if="loading" class="flex justify-center py-12">
      <UIcon name="i-lucide-loader-2" class="animate-spin text-2xl text-muted" />
    </div>

    <SettingsCard v-else-if="!apps.length">
      <UEmpty icon="i-lucide-shield-check" :title="$t('authorizedApps.empty')" class="py-8" />
    </SettingsCard>

    <SettingsCard v-else rows>
      <SettingsRow
        v-for="app in apps"
        :key="app.clientUuid"
        icon="i-lucide-puzzle"
        :title="app.name"
        :description="app.description ?? undefined"
      >
        <template v-if="app.logoUrl" #leading>
          <img :src="app.logoUrl" alt="" class="mt-0.5 size-5 shrink-0 rounded object-cover bg-elevated">
        </template>
        <template #description>
          <div v-if="app.scopes.length" class="mt-2 flex flex-wrap gap-1.5">
            <UBadge v-for="s in app.scopes" :key="s" color="neutral" variant="subtle" size="xs">{{ s }}</UBadge>
          </div>
          <p class="mt-2 text-xs text-muted">
            {{ $t('authorizedApps.lastActive', { date: formatDateTime(app.lastActiveAt) }) }}
          </p>
        </template>
        <UButton
          color="error"
          variant="soft"
          size="sm"
          icon="i-lucide-x"
          :loading="revoking === app.clientUuid"
          :label="$t('authorizedApps.revoke')"
          @click="appToRevoke = app"
        />
      </SettingsRow>
    </SettingsCard>

    <SharedConfirmModal
      v-model:open="revokeOpen"
      :title="$t('authorizedApps.revoke')"
      :description="appToRevoke ? $t('authorizedApps.confirmRevoke', { name: appToRevoke.name }) : ''"
      icon="i-lucide-x"
      color="error"
      :confirm-label="$t('authorizedApps.revoke')"
      :loading="!!revoking"
      @confirm="revoke"
    />
  </div>
</template>
