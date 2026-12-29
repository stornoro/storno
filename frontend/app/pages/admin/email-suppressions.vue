<script setup lang="ts">
definePageMeta({ middleware: ['auth', 'admin'] })

interface Suppression {
  id: string
  email: string
  reason: 'hard_bounce' | 'manual'
  detail: string | null
  emailLogId: string | null
  createdAt: string
}

const { t: $t } = useI18n()
const D = useAdminDates()
const toast = useToast()

const rows = ref<Suppression[]>([])
const loading = ref(true)
const loadError = ref('')
const search = ref('')
const page = ref(1)
const total = ref(0)
const limit = ref(PAGINATION.DEFAULT_LIMIT)

const addOpen = ref(false)
const adding = ref(false)
const addForm = reactive({ email: '', detail: '' })

const removeTarget = ref<Suppression | null>(null)
const removing = ref(false)
const removeOpen = computed({
  get: () => !!removeTarget.value,
  set: (v: boolean) => { if (!v) removeTarget.value = null },
})

const columns = [
  { accessorKey: 'email', header: $t('admin.emailSuppressions.email') },
  { accessorKey: 'reason', header: $t('admin.emailSuppressions.reason') },
  { accessorKey: 'detail', header: $t('admin.emailSuppressions.detail') },
  { accessorKey: 'createdAt', header: $t('admin.emailSuppressions.date') },
  { accessorKey: 'actions', header: '' },
]

function reasonLabel(reason: Suppression['reason']): string {
  return reason === 'hard_bounce' ? $t('admin.emailSuppressions.reasonHardBounce') : $t('admin.emailSuppressions.reasonManual')
}

async function fetchRows() {
  loading.value = true
  loadError.value = ''
  try {
    const { get } = useApi()
    const params: Record<string, any> = { page: page.value, limit: limit.value }
    if (search.value) params.search = search.value
    const data = await get<{ data: Suppression[], total: number }>('/v1/admin/email-suppressions', params)
    rows.value = data.data
    total.value = data.total
  }
  catch (e) {
    rows.value = []
    total.value = 0
    loadError.value = adminApiError(e, $t('admin.emailSuppressions.loadFailed'))
  }
  finally {
    loading.value = false
  }
}

async function add() {
  if (!addForm.email.trim()) return
  adding.value = true
  try {
    const { apiFetch } = useApi()
    // 201 for a new row, 200 when the address was already listed.
    let status = 201
    await apiFetch('/v1/admin/email-suppressions', {
      method: 'POST',
      body: { email: addForm.email.trim(), ...(addForm.detail.trim() ? { detail: addForm.detail.trim() } : {}) },
      onResponse: ({ response }) => { status = response.status },
    })
    toast.add({ title: status === 200 ? $t('admin.emailSuppressions.exists') : $t('admin.emailSuppressions.added'), color: 'success' })
    addOpen.value = false
    addForm.email = ''
    addForm.detail = ''
    await fetchRows()
  }
  catch (e) {
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  }
  finally {
    adding.value = false
  }
}

async function remove() {
  if (!removeTarget.value) return
  removing.value = true
  try {
    const { del } = useApi()
    await del(`/v1/admin/email-suppressions/${removeTarget.value.id}`)
    toast.add({ title: $t('admin.emailSuppressions.removed'), color: 'success' })
    removeTarget.value = null
    // Do not stay on a page the removal emptied.
    if (rows.value.length === 1 && page.value > 1) page.value--
    else await fetchRows()
  }
  catch (e) {
    toast.add({ title: adminApiError(e, $t('error.generic')), color: 'error' })
  }
  finally {
    removing.value = false
  }
}

const onSearchInput = useDebounceFn(() => {
  if (page.value !== 1) page.value = 1
  else fetchRows()
}, 300)

watch(page, () => fetchRows())

onMounted(() => fetchRows())
</script>

<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('admin.emailSuppressions.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
    <UPageHeader :title="$t('admin.emailSuppressions.title')" :description="$t('admin.emailSuppressions.description')" />

    <UDashboardToolbar class="mb-4">
      <template #left>
        <UButton icon="i-lucide-arrow-left" variant="ghost" to="/admin" />
      </template>
      <template #right>
        <UInput v-model="search" :placeholder="$t('common.search')" icon="i-lucide-search" class="w-64" @update:model-value="onSearchInput" />
        <UButton icon="i-lucide-plus" :label="$t('admin.emailSuppressions.add')" @click="addOpen = true" />
      </template>
    </UDashboardToolbar>

    <UTable :data="rows" :columns="columns" :loading="loading">
      <template #email-cell="{ row }">
        <span class="text-sm select-text">{{ row.original.email }}</span>
      </template>

      <template #reason-cell="{ row }">
        <UBadge :color="row.original.reason === 'hard_bounce' ? 'warning' : 'neutral'" variant="subtle" size="sm">
          {{ reasonLabel(row.original.reason) }}
        </UBadge>
      </template>

      <template #detail-cell="{ row }">
        <span class="text-sm text-muted truncate max-w-80 inline-block" :title="row.original.detail ?? undefined">{{ row.original.detail || '-' }}</span>
      </template>

      <template #createdAt-cell="{ row }">
        <span class="text-sm text-muted">{{ D.dateTime(row.original.createdAt) }}</span>
      </template>

      <template #actions-cell="{ row }">
        <UButton
          icon="i-lucide-trash-2"
          variant="ghost"
          color="error"
          size="sm"
          :aria-label="$t('admin.emailSuppressions.remove')"
          @click="removeTarget = row.original"
        />
      </template>
    </UTable>

    <div v-if="!loading && !rows.length" class="text-center py-8 text-muted">
      {{ loadError || $t('common.noData') }}
    </div>

    <div class="flex items-center justify-between gap-3 border-t border-default pt-4 mt-auto">
      <span class="text-sm text-muted">
        {{ $t('common.showing') }} {{ rows.length }} {{ $t('common.of') }} {{ total }}
      </span>
      <UPagination v-model:page="page" :total="total" :items-per-page="limit" />
    </div>

    <UModal v-model:open="addOpen">
      <template #header>
        <h3 class="font-semibold">{{ $t('admin.emailSuppressions.add') }}</h3>
      </template>
      <template #body>
        <form id="suppression-form" class="space-y-3" @submit.prevent="add">
          <UFormField :label="$t('admin.emailSuppressions.email')" required>
            <UInput v-model="addForm.email" type="email" required placeholder="email@example.com" class="w-full" />
          </UFormField>
          <UFormField :label="$t('admin.emailSuppressions.detail')">
            <UInput v-model="addForm.detail" class="w-full" />
          </UFormField>
        </form>
      </template>
      <template #footer>
        <div class="flex justify-end gap-2">
          <UButton variant="outline" @click="addOpen = false">{{ $t('common.cancel') }}</UButton>
          <UButton type="submit" form="suppression-form" :loading="adding" :disabled="!addForm.email.trim()">
            {{ $t('admin.emailSuppressions.add') }}
          </UButton>
        </div>
      </template>
    </UModal>

    <UModal v-model:open="removeOpen">
      <template #header>
        <h3 class="font-semibold">{{ $t('admin.emailSuppressions.remove') }}</h3>
      </template>
      <template #body>
        <p class="text-sm">{{ $t('admin.emailSuppressions.removeConfirm', { email: removeTarget?.email ?? '' }) }}</p>
      </template>
      <template #footer>
        <div class="flex justify-end gap-2">
          <UButton variant="outline" @click="removeTarget = null">{{ $t('common.cancel') }}</UButton>
          <UButton color="error" :loading="removing" @click="remove">{{ $t('admin.emailSuppressions.remove') }}</UButton>
        </div>
      </template>
    </UModal>
    </template>
  </UDashboardPanel>
</template>
