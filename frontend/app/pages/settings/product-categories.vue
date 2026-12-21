<script setup lang="ts">
import type { ProductCategory } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('productCategories.title') })
const { can } = usePermissions()
const store = useProductCategoriesStore()
const companyStore = useCompanyStore()
const toast = useToast()

const loading = computed(() => store.loading)
const items = computed(() => store.items)

const columns = [
  { accessorKey: 'name', header: $t('productCategories.name') },
  { accessorKey: 'sortOrder', header: $t('productCategories.sortOrder') },
  { accessorKey: 'color', header: $t('productCategories.color') },
  { id: 'actions', header: $t('common.actions') },
]

const modalOpen = ref(false)
const saving = ref(false)
const editing = ref<ProductCategory | null>(null)
const form = ref<{ name: string, color: string | null, sortOrder: number }>({
  name: '',
  color: null,
  sortOrder: 0,
})

const deleteModalOpen = ref(false)
const deleting = ref<ProductCategory | null>(null)
const deletingBusy = ref(false)

// Suggested swatch palette — same as POS fallback so newly-created categories
// blend visually with the existing product cards if no color is picked.
const palette = [
  '#1e40af', '#0284c7', '#16a34a', '#d97706',
  '#dc2626', '#7c3aed', '#0891b2', '#db2777',
  '#475569', '#84cc16', '#f59e0b', '#ec4899',
]

function openCreate() {
  editing.value = null
  form.value = {
    name: '',
    color: null,
    sortOrder: items.value.length, // append by default
  }
  modalOpen.value = true
}

function openEdit(item: ProductCategory) {
  editing.value = item
  form.value = {
    name: item.name,
    color: item.color,
    sortOrder: item.sortOrder,
  }
  modalOpen.value = true
}

async function onSave() {
  saving.value = true
  if (editing.value) {
    const ok = await store.updateCategory(editing.value.id, {
      name: form.value.name,
      color: form.value.color,
      sortOrder: form.value.sortOrder,
    })
    if (ok) {
      toast.add({ title: $t('productCategories.updateSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  else {
    const result = await store.createCategory({
      name: form.value.name,
      color: form.value.color,
      sortOrder: form.value.sortOrder,
    })
    if (result) {
      toast.add({ title: $t('productCategories.createSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  saving.value = false
}

function openDelete(item: ProductCategory) {
  deleting.value = item
  deleteModalOpen.value = true
}

async function onDelete() {
  if (!deleting.value) return
  deletingBusy.value = true
  const ok = await store.deleteCategory(deleting.value.id)
  if (ok) {
    toast.add({ title: $t('productCategories.deleteSuccess'), color: 'success' })
    deleteModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  deletingBusy.value = false
}

watch(() => companyStore.currentCompanyId, () => store.fetchCategories())

onMounted(() => {
  store.fetchCategories()
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('productCategories.description')">
      <UButton
        v-if="can(P.PRODUCT_EDIT)"
        :label="$t('productCategories.add')"
        icon="i-lucide-plus"
        @click="openCreate()"
      />
    </SettingsPageHeader>

    <SettingsTableCard>
      <UTable
        v-if="!(!loading && items.length === 0)"
        :data="items"
        :columns="columns"
        :loading="loading"
        :ui="settingsTableUi"
      >
        <template #name-cell="{ row }">
          <div class="flex items-center gap-2.5">
            <span
              class="size-3 shrink-0 rounded-full border border-default"
              :style="{ backgroundColor: row.original.color || 'transparent' }"
            />
            <span class="text-sm font-medium text-highlighted">{{ row.original.name }}</span>
          </div>
        </template>
        <template #color-cell="{ row }">
          <span v-if="row.original.color" class="font-mono text-xs text-muted">{{ row.original.color }}</span>
          <span v-else class="text-muted">-</span>
        </template>
        <template #actions-cell="{ row }">
          <div v-if="can(P.PRODUCT_EDIT)" class="flex justify-end gap-1">
            <UButton icon="i-lucide-pencil" variant="ghost" color="neutral" size="xs" :aria-label="$t('common.edit')" @click="openEdit(row.original)" />
            <UButton icon="i-lucide-trash-2" variant="ghost" color="error" size="xs" :aria-label="$t('common.delete')" @click="openDelete(row.original)" />
          </div>
        </template>
      </UTable>

      <UEmpty
        v-if="!loading && items.length === 0"
        icon="i-lucide-tags"
        :title="$t('productCategories.noCategories')"
        :description="$t('productCategories.noCategoriesHint')"
        class="py-12"
      />
    </SettingsTableCard>

    <SettingsFormSlideover
      v-model:open="modalOpen"
      :title="editing ? $t('productCategories.edit') : $t('productCategories.add')"
      :loading="saving"
      :disabled="!form.name.trim()"
      @submit="onSave"
    >
      <div class="space-y-5">
        <UFormField :label="$t('productCategories.name')" required>
          <UInput v-model="form.name" :placeholder="$t('productCategories.namePlaceholder')" size="xl" class="w-full" />
        </UFormField>

        <UFormField :label="$t('productCategories.color')">
          <div class="space-y-3">
            <div class="flex items-center gap-2">
              <UInput v-model="form.color" placeholder="#1e40af" size="xl" class="flex-1 font-mono" />
              <UButton
                v-if="form.color"
                icon="i-lucide-x"
                size="xs"
                variant="ghost"
                color="neutral"
                :aria-label="$t('common.clear')"
                @click="form.color = null"
              />
            </div>
            <div class="flex flex-wrap gap-2">
              <button
                v-for="hex in palette"
                :key="hex"
                type="button"
                class="size-7 rounded-full border-2 transition"
                :class="form.color === hex ? 'border-default scale-110' : 'border-transparent hover:scale-110'"
                :style="{ backgroundColor: hex }"
                :aria-label="hex"
                @click="form.color = hex"
              />
            </div>
          </div>
        </UFormField>

        <UFormField :label="$t('productCategories.sortOrder')">
          <UInput v-model.number="form.sortOrder" type="number" :min="0" size="xl" class="w-full" />
        </UFormField>
      </div>
    </SettingsFormSlideover>

    <SharedConfirmModal
      v-model:open="deleteModalOpen"
      :title="$t('productCategories.deleteTitle')"
      :description="deleting ? $t('productCategories.deleteDescription', { name: deleting.name }) : ''"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deletingBusy"
      @confirm="onDelete"
    />
  </div>
</template>
