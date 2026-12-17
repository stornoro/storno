<script setup lang="ts">
/**
 * Header pill for the signing agent that runs on the user's computer: whether it
 * answers, its version, and the two things one does about it (start it, update it).
 *
 * Shown only in a browser that has reached the agent before. Asking the local
 * address from every browser would put a failed request, and in some browsers a
 * local-network prompt, in front of people who never installed the agent.
 */
const AGENT_SEEN_KEY = 'storno:agent:seen'
const DOWNLOAD_URL = 'https://get.storno.ro/agent'

const { t: $t } = useI18n()
const toast = useToast()
const {
  agentAvailable,
  agentVersion,
  agentUpdateAvailable,
  agentLatestVersion,
  checkAgent,
  tryAutoStart,
  triggerAgentUpdate,
} = useAnafAgent()

const known = ref(false)
const checked = ref(false)
const starting = ref(false)
const updating = ref(false)

async function refresh() {
  if (starting.value || updating.value) return
  await checkAgent()
  checked.value = true
}

let timer: ReturnType<typeof setInterval> | null = null
function onVisible() {
  if (document.visibilityState === 'visible') refresh()
}

onMounted(() => {
  try { known.value = localStorage.getItem(AGENT_SEEN_KEY) === '1' } catch { known.value = false }
  if (!known.value) return
  refresh()
  timer = setInterval(refresh, 60_000)
  document.addEventListener('visibilitychange', onVisible)
})
onUnmounted(() => {
  if (timer) clearInterval(timer)
  if (import.meta.client) document.removeEventListener('visibilitychange', onVisible)
})

async function start() {
  starting.value = true
  try {
    const ok = await tryAutoStart()
    if (!ok) toast.add({ title: $t('dashboard.header.agent.startFailed'), description: $t('dashboard.header.agent.startFailedHint'), color: 'warning' })
  } finally {
    starting.value = false
    checked.value = true
  }
}

async function update() {
  updating.value = true
  try {
    const target = agentLatestVersion.value
    const result = await triggerAgentUpdate()
    if (!result.success) {
      toast.add({ title: $t('dashboard.header.agent.updateFailed'), description: result.message, color: 'error' })
      return
    }
    // The agent replaces itself and restarts: wait for the new version to answer.
    const deadline = Date.now() + 45_000
    while (Date.now() < deadline) {
      await new Promise(r => setTimeout(r, 2000))
      if (await checkAgent() && (!target || agentVersion.value === target)) break
    }
    if (agentAvailable.value && !agentUpdateAvailable.value) {
      toast.add({ title: $t('dashboard.header.agent.updated', { version: agentVersion.value ?? '' }), color: 'success' })
    }
  } finally {
    updating.value = false
  }
}

const state = computed<'checking' | 'starting' | 'updating' | 'off' | 'update' | 'on'>(() => {
  if (starting.value) return 'starting'
  if (updating.value) return 'updating'
  if (!checked.value) return 'checking'
  if (!agentAvailable.value) return 'off'
  return agentUpdateAvailable.value ? 'update' : 'on'
})

const pillLabel = computed(() => $t(`dashboard.header.agent.state.${state.value}`))

const dotClass = computed(() => ({
  checking: 'bg-(--ui-text-dimmed) animate-pulse',
  starting: 'bg-info animate-pulse',
  updating: 'bg-info animate-pulse',
  off: 'bg-(--ui-text-dimmed)',
  update: 'bg-warning',
  on: 'bg-success',
}[state.value]))
</script>

<template>
  <UPopover v-if="known" :content="{ align: 'end', sideOffset: 6 }">
    <!-- Same shape as the e-Factura pill next to it: in a narrow header only the dot stays -->
    <UTooltip :text="`${$t('dashboard.header.agent.name')} · ${pillLabel}`">
      <button
        type="button"
        class="flex min-h-11 items-center gap-1.5 rounded-md px-2 text-xs whitespace-nowrap text-default transition-colors hover:bg-elevated focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary min-[760px]:min-h-8 @max-[900px]/nav:min-w-11 @max-[900px]/nav:justify-center"
        :aria-label="`${$t('dashboard.header.agent.title')}: ${pillLabel}`"
      >
        <span class="size-2 shrink-0 rounded-full" :class="dotClass" aria-hidden="true" />
        <span class="@max-[1100px]/nav:hidden" aria-hidden="true">{{ $t('dashboard.header.agent.name') }}</span>
        <span class="text-dimmed @max-[1100px]/nav:hidden" aria-hidden="true">·</span>
        <span class="@max-[1100px]/nav:hidden" aria-hidden="true">{{ pillLabel }}</span>
      </button>
    </UTooltip>

    <template #content>
      <div class="w-max max-w-[calc(100vw-2rem)] min-w-72 space-y-3 p-4">
        <p class="text-sm font-semibold text-highlighted">{{ $t('dashboard.header.agent.title') }}</p>

        <dl class="space-y-2 text-[13px]">
          <div class="flex items-center justify-between gap-3">
            <dt class="text-muted">{{ $t('common.status') }}</dt>
            <dd>
              <UBadge :color="agentAvailable ? 'success' : 'neutral'" variant="subtle" size="sm">
                {{ agentAvailable ? $t('dashboard.header.agent.running') : $t('dashboard.header.agent.stopped') }}
              </UBadge>
            </dd>
          </div>
          <div v-if="agentAvailable && agentVersion" class="flex items-center justify-between gap-6">
            <dt class="whitespace-nowrap text-muted">{{ $t('dashboard.header.agent.version') }}</dt>
            <dd class="whitespace-nowrap font-medium tabular-nums text-highlighted">{{ agentVersion }}</dd>
          </div>
          <div v-if="agentAvailable && agentUpdateAvailable && agentLatestVersion" class="flex items-center justify-between gap-6">
            <dt class="whitespace-nowrap text-muted">{{ $t('dashboard.header.agent.latest') }}</dt>
            <dd class="whitespace-nowrap font-medium tabular-nums text-warning">{{ agentLatestVersion }}</dd>
          </div>
        </dl>

        <p v-if="!agentAvailable && checked" class="max-w-72 text-xs text-muted">
          {{ $t('dashboard.header.agent.stoppedHint') }}
        </p>

        <UButton
          to="/settings/remote-signing"
          size="sm"
          color="neutral"
          variant="link"
          icon="i-lucide-smartphone"
          class="px-0"
        >
          {{ $t('remoteSigning.title') }}
        </UButton>

        <div class="flex items-center gap-4 border-t border-default pt-3 whitespace-nowrap">
          <UButton
            v-if="!agentAvailable"
            size="sm"
            color="neutral"
            variant="outline"
            icon="i-lucide-play"
            :loading="starting"
            @click="start"
          >
            {{ $t('dashboard.header.agent.start') }}
          </UButton>
          <UButton
            v-else-if="agentUpdateAvailable"
            size="sm"
            color="neutral"
            variant="outline"
            icon="i-lucide-download"
            :loading="updating"
            @click="update"
          >
            {{ $t('dashboard.header.agent.update') }}
          </UButton>
          <UButton
            :to="DOWNLOAD_URL"
            target="_blank"
            size="sm"
            color="primary"
            variant="link"
            trailing-icon="i-lucide-arrow-up-right"
            class="ms-auto"
          >
            {{ $t('dashboard.header.agent.download') }}
          </UButton>
        </div>
      </div>
    </template>
  </UPopover>
</template>
