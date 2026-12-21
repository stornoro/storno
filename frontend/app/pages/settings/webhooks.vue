<script setup lang="ts">
import type { BadgeColor } from '~/types/ui'
import type { WebhookEndpoint, WebhookDelivery } from '~/types'

definePageMeta({ middleware: ['auth', 'permissions'] })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
useHead({ title: $t('webhooks.title') })
const { can } = usePermissions()
const store = useWebhookStore()
const companyStore = useCompanyStore()
const toast = useToast()

const loading = computed(() => store.loading)
const webhooks = computed(() => store.items)

const modalOpen = ref(false)
const saving = ref(false)
const editingWebhook = ref<WebhookEndpoint | null>(null)
const form = ref({ url: '', description: '', events: [] as string[], isActive: true })

// Secret shown once after create or regenerate
const revealedSecret = ref<string | null>(null)
const secretOpen = ref(false)

// Test
const testing = ref<string | null>(null)

// Delivery log
const deliveryModalOpen = ref(false)
const deliveryWebhookId = ref<string | null>(null)
const deliveries = ref<WebhookDelivery[]>([])
const deliveryMeta = ref({ page: 1, limit: 20, total: 0 })
const deliveryLoading = ref(false)

// Detail delivery
const detailModalOpen = ref(false)
const detailDelivery = ref<WebhookDelivery | null>(null)

const columns = [
  { accessorKey: 'url', header: $t('webhooks.url') },
  { accessorKey: 'events', header: $t('webhooks.events') },
  { accessorKey: 'isActive', header: $t('webhooks.status') },
  { id: 'actions', header: $t('common.actions') },
]

const deliveryColumns = [
  { accessorKey: 'eventType', header: $t('webhooks.eventType') },
  { accessorKey: 'status', header: $t('webhooks.status') },
  { accessorKey: 'responseStatusCode', header: $t('webhooks.httpCode') },
  { accessorKey: 'durationMs', header: $t('webhooks.duration') },
  { accessorKey: 'attempt', header: $t('webhooks.attempt') },
  { accessorKey: 'triggeredAt', header: $t('webhooks.triggeredAt') },
  { id: 'actions', header: '' },
]

const eventOptions = computed(() =>
  store.availableEvents.map(e => ({
    label: e.description,
    value: e.event,
    category: e.category,
  })),
)

function openCreate() {
  editingWebhook.value = null
  revealedSecret.value = null
  form.value = { url: '', description: '', events: [], isActive: true }
  modalOpen.value = true
}

function openEdit(webhook: WebhookEndpoint) {
  editingWebhook.value = webhook
  revealedSecret.value = null
  form.value = {
    url: webhook.url,
    description: webhook.description || '',
    events: [...webhook.events],
    isActive: webhook.isActive,
  }
  modalOpen.value = true
}

async function onSave() {
  saving.value = true
  if (editingWebhook.value) {
    const ok = await store.updateWebhook(editingWebhook.value.id, form.value)
    if (ok) {
      toast.add({ title: $t('webhooks.updateSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else {
      toast.add({ title: store.error || $t('webhooks.updateError'), color: 'error' })
    }
  }
  else {
    const result = await store.createWebhook(form.value)
    if (result) {
      revealedSecret.value = result.secret
      secretOpen.value = true
      modalOpen.value = false
      toast.add({ title: $t('webhooks.createSuccess'), color: 'success' })
    }
    else {
      toast.add({ title: store.error || $t('webhooks.createError'), color: 'error' })
    }
  }
  saving.value = false
}

const deleteModalOpen = ref(false)
const deletingWebhook = ref<WebhookEndpoint | null>(null)
const deleting = ref(false)

function openDelete(webhook: WebhookEndpoint) {
  deletingWebhook.value = webhook
  deleteModalOpen.value = true
}

async function onDelete() {
  if (!deletingWebhook.value) return
  deleting.value = true
  const ok = await store.deleteWebhook(deletingWebhook.value.id)
  if (ok) {
    toast.add({ title: $t('webhooks.deleteSuccess'), color: 'success' })
    deleteModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  deleting.value = false
}

async function onTest(webhook: WebhookEndpoint) {
  testing.value = webhook.id
  const result = await store.testWebhook(webhook.id)
  testing.value = null
  if (result) {
    if (result.success) {
      toast.add({ title: $t('webhooks.testSuccess', { status: result.statusCode, duration: result.durationMs }), color: 'success' })
    }
    else {
      toast.add({ title: $t('webhooks.testFailed', { error: result.error || `HTTP ${result.statusCode}` }), color: 'error' })
    }
  }
  else {
    toast.add({ title: $t('webhooks.testError'), color: 'error' })
  }
}

const regenerateModalOpen = ref(false)
const regeneratingWebhook = ref<WebhookEndpoint | null>(null)
const regenerating = ref(false)

function openRegenerateSecret(webhook: WebhookEndpoint) {
  regeneratingWebhook.value = webhook
  regenerateModalOpen.value = true
}

async function onRegenerateSecret() {
  if (!regeneratingWebhook.value) return
  regenerating.value = true
  const secret = await store.regenerateSecret(regeneratingWebhook.value.id)
  if (secret) {
    revealedSecret.value = secret
    secretOpen.value = true
    toast.add({ title: $t('webhooks.regenerateSuccess'), color: 'success' })
    regenerateModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  regenerating.value = false
}

async function openDeliveries(webhook: WebhookEndpoint) {
  deliveryWebhookId.value = webhook.id
  deliveryMeta.value.page = 1
  deliveryModalOpen.value = true
  await loadDeliveries()
}

async function loadDeliveries() {
  if (!deliveryWebhookId.value) return
  deliveryLoading.value = true
  const result = await store.fetchDeliveries(deliveryWebhookId.value, deliveryMeta.value.page, deliveryMeta.value.limit)
  if (result) {
    deliveries.value = result.data
    deliveryMeta.value = result.meta
  }
  deliveryLoading.value = false
}

async function openDeliveryDetail(delivery: WebhookDelivery) {
  if (!deliveryWebhookId.value) return
  const detail = await store.fetchDeliveryDetail(deliveryWebhookId.value, delivery.id)
  if (detail) {
    detailDelivery.value = detail
    detailModalOpen.value = true
  }
}

function statusColor(status: string): BadgeColor {
  const colors: Record<string, BadgeColor> = { success: 'success', failed: 'error', retrying: 'warning', pending: 'info' }
  return colors[status] || 'neutral'
}

function formatDate(date: string | null): string {
  if (!date) return '-'
  return new Date(date).toLocaleString(intlLocale)
}

const canSave = computed(() => {
  if (!form.value.url.trim()) return false
  if (form.value.events.length === 0) return false
  return true
})

watch(() => companyStore.currentCompanyId, () => {
  store.fetchWebhooks()
  store.fetchAvailableEvents()
})

onMounted(() => {
  store.fetchWebhooks()
  store.fetchAvailableEvents()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('webhooks.description')">
      <UButton
        v-if="can(P.WEBHOOK_MANAGE)"
        :label="$t('webhooks.addWebhook')"
        icon="i-lucide-plus"
        @click="openCreate"
      />
    </SettingsPageHeader>

    <SettingsTableCard>
      <UTable
        v-if="!(!loading && webhooks.length === 0)"
        :data="webhooks"
        :columns="columns"
        :loading="loading"
        :ui="settingsTableUi"
      >
        <template #url-cell="{ row }">
          <div class="max-w-xs truncate">
            <span class="font-mono text-sm">{{ row.original.url }}</span>
            <p v-if="row.original.description" class="truncate text-xs text-muted">{{ row.original.description }}</p>
          </div>
        </template>
        <template #events-cell="{ row }">
          <UBadge color="neutral" variant="subtle" size="sm">
            {{ row.original.events.length }} {{ $t('webhooks.events').toLowerCase() }}
          </UBadge>
        </template>
        <template #isActive-cell="{ row }">
          <UBadge :color="row.original.isActive ? 'success' : 'neutral'" variant="subtle" size="sm">
            {{ row.original.isActive ? $t('webhooks.active') : $t('webhooks.inactive') }}
          </UBadge>
        </template>
        <template #actions-cell="{ row }">
          <div v-if="can(P.WEBHOOK_MANAGE)" class="flex justify-end gap-1">
            <UButton
              icon="i-lucide-play"
              variant="ghost"
              color="neutral"
              size="xs"
              :loading="testing === row.original.id"
              :aria-label="$t('webhooks.test')"
              @click="onTest(row.original)"
            />
            <UButton
              icon="i-lucide-list"
              variant="ghost"
              color="neutral"
              size="xs"
              :aria-label="$t('webhooks.deliveryLog')"
              @click="openDeliveries(row.original)"
            />
            <UButton icon="i-lucide-pencil" variant="ghost" color="neutral" size="xs" :aria-label="$t('common.edit')" @click="openEdit(row.original)" />
            <UButton icon="i-lucide-trash-2" variant="ghost" size="xs" color="error" :aria-label="$t('common.delete')" @click="openDelete(row.original)" />
          </div>
        </template>
      </UTable>

      <UEmpty v-if="!loading && webhooks.length === 0" icon="i-lucide-webhook" :title="$t('webhooks.noWebhooks')" class="py-12" />
    </SettingsTableCard>

    <SharedConfirmModal
      v-model:open="deleteModalOpen"
      :title="$t('webhooks.deleteTitle')"
      :description="$t('webhooks.deleteDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deleting"
      @confirm="onDelete"
    />

    <SharedConfirmModal
      v-model:open="regenerateModalOpen"
      :title="$t('webhooks.regenerateTitle')"
      :description="$t('webhooks.regenerateDescription')"
      icon="i-lucide-refresh-cw"
      color="warning"
      :confirm-label="$t('webhooks.regenerateSecret')"
      :loading="regenerating"
      @confirm="onRegenerateSecret"
    />

    <SettingsSecretModal
      v-model:open="secretOpen"
      :title="$t('webhooks.secretLabel')"
      :secrets="revealedSecret ? [{ value: revealedSecret }] : []"
      :warning="$t('webhooks.secretWarning')"
    />

    <SettingsFormSlideover
      v-model:open="modalOpen"
      wide
      :title="editingWebhook ? $t('webhooks.editWebhook') : $t('webhooks.addWebhook')"
      :loading="saving"
      :disabled="!canSave"
      @submit="onSave"
    >
      <UFormField :label="$t('webhooks.url')">
        <UInput
          v-model="form.url"
          size="xl"
          class="w-full"
          placeholder="https://example.com/webhook"
        />
      </UFormField>

      <UFormField :label="$t('webhooks.descriptionLabel')">
        <UInput
          v-model="form.description"
          size="xl"
          class="w-full"
          :placeholder="$t('webhooks.descriptionPlaceholder')"
        />
      </UFormField>

      <UFormField :label="$t('webhooks.events')">
        <USelectMenu
          v-model="form.events"
          :items="eventOptions"
          value-key="value"
          multiple
          size="xl"
          class="w-full"
          :placeholder="$t('webhooks.selectEvents')"
        />
      </UFormField>

      <SettingsCard rows>
        <SettingsRow :title="$t('webhooks.active')" :description="$t('webhooks.activeHelp')">
          <USwitch v-model="form.isActive" />
        </SettingsRow>
        <SettingsRow v-if="editingWebhook" :title="$t('webhooks.secretLabel')">
          <UButton
            variant="outline"
            color="warning"
            size="sm"
            icon="i-lucide-refresh-cw"
            :label="$t('webhooks.regenerateSecret')"
            type="button"
            @click="openRegenerateSecret(editingWebhook!)"
          />
        </SettingsRow>
      </SettingsCard>
    </SettingsFormSlideover>

    <USlideover
      v-model:open="deliveryModalOpen"
      :title="$t('webhooks.deliveryLog')"
      :ui="{ content: 'sm:max-w-4xl' }"
    >
      <template #body>
        <SettingsTableCard>
          <UTable
        v-if="!(!deliveryLoading && deliveries.length === 0)"
            :data="deliveries"
            :columns="deliveryColumns"
            :loading="deliveryLoading"
            :ui="settingsTableUi"
          >
            <template #status-cell="{ row }">
              <UBadge :color="statusColor(row.original.status)" variant="subtle" size="sm">
                {{ $t(`webhooks.deliveryStatus.${row.original.status}`) }}
              </UBadge>
            </template>
            <template #durationMs-cell="{ row }">
              {{ row.original.durationMs ? `${row.original.durationMs}ms` : '-' }}
            </template>
            <template #triggeredAt-cell="{ row }">
              {{ formatDate(row.original.triggeredAt) }}
            </template>
            <template #actions-cell="{ row }">
              <div class="flex justify-end">
                <UButton icon="i-lucide-eye" variant="ghost" color="neutral" size="xs" :aria-label="$t('webhooks.deliveryDetail')" @click="openDeliveryDetail(row.original)" />
              </div>
            </template>
          </UTable>

          <UEmpty v-if="!deliveryLoading && deliveries.length === 0" icon="i-lucide-inbox" :title="$t('webhooks.noDeliveries')" class="py-8" />

          <template v-if="deliveryMeta.total > deliveryMeta.limit" #footer>
            <div class="flex w-full justify-center">
              <UPagination
                v-model:page="deliveryMeta.page"
                :total="deliveryMeta.total"
                :items-per-page="deliveryMeta.limit"
                @update:page="loadDeliveries"
              />
            </div>
          </template>
        </SettingsTableCard>
      </template>
    </USlideover>

    <UModal v-model:open="detailModalOpen" :ui="{ footer: 'bg-muted/60' }">
      <template #header>
        <div class="flex min-w-0 items-center gap-3">
          <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
            <UIcon name="i-lucide-webhook" class="size-5" />
          </span>
          <h3 class="truncate font-semibold text-highlighted">{{ $t('webhooks.deliveryDetail') }}</h3>
        </div>
      </template>
      <template #body>
        <div v-if="detailDelivery" class="space-y-3 text-sm">
          <div class="grid grid-cols-2 gap-2">
            <div><span class="font-medium">{{ $t('webhooks.eventType') }}:</span> {{ detailDelivery.eventType }}</div>
            <div>
              <span class="font-medium">{{ $t('webhooks.status') }}:</span>
              <UBadge :color="statusColor(detailDelivery.status)" variant="subtle" size="sm" class="ml-1">
                {{ $t(`webhooks.deliveryStatus.${detailDelivery.status}`) }}
              </UBadge>
            </div>
            <div><span class="font-medium">{{ $t('webhooks.httpCode') }}:</span> {{ detailDelivery.responseStatusCode ?? '-' }}</div>
            <div><span class="font-medium">{{ $t('webhooks.duration') }}:</span> {{ detailDelivery.durationMs ? `${detailDelivery.durationMs}ms` : '-' }}</div>
            <div><span class="font-medium">{{ $t('webhooks.attempt') }}:</span> {{ detailDelivery.attempt }}</div>
            <div><span class="font-medium">{{ $t('webhooks.triggeredAt') }}:</span> {{ formatDate(detailDelivery.triggeredAt) }}</div>
          </div>

          <div v-if="detailDelivery.errorMessage">
            <span class="font-medium text-error">{{ $t('webhooks.errorLabel') }}:</span>
            <p class="mt-1 rounded bg-elevated p-2 font-mono text-xs">{{ detailDelivery.errorMessage }}</p>
          </div>

          <div>
            <span class="font-medium">{{ $t('webhooks.payload') }}:</span>
            <pre class="mt-1 max-h-48 overflow-auto rounded bg-elevated p-2 text-xs">{{ JSON.stringify(detailDelivery.payload, null, 2) }}</pre>
          </div>

          <div v-if="detailDelivery.responseBody">
            <span class="font-medium">{{ $t('webhooks.responseBody') }}:</span>
            <pre class="mt-1 max-h-48 overflow-auto rounded bg-elevated p-2 text-xs">{{ detailDelivery.responseBody }}</pre>
          </div>
        </div>
      </template>
      <template #footer>
        <div class="flex w-full justify-end">
          <UButton color="neutral" variant="outline" @click="detailModalOpen = false">{{ $t('common.close') }}</UButton>
        </div>
      </template>
    </UModal>
  </div>
</template>
