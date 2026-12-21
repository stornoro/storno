<script setup lang="ts">
import type { EmailTemplate } from '~/types'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
useHead({ title: $t('emailTemplates.title') })
const { can } = usePermissions()
const store = useEmailTemplateStore()
const companyStore = useCompanyStore()
const toast = useToast()

const loading = computed(() => store.loading)
const templates = computed(() => store.items)

const modalOpen = ref(false)
const saving = ref(false)
const editingTemplate = ref<EmailTemplate | null>(null)
const form = ref({ name: '', subject: '', body: '', isDefault: false })

// Refs for cursor-position insertion
const subjectInputRef = ref<InstanceType<typeof HTMLInputElement> | null>(null)
const bodyEditorRef = ref<InstanceType<typeof HTMLElement> | null>(null)
const activeField = ref<'subject' | 'body'>('body')

// Category tabs
const categoryTabs = [
  { label: $t('emailTemplates.categoryInvoice'), value: 'invoice' },
  { label: $t('emailTemplates.categoryDeliveryNote'), value: 'delivery_note' },
  { label: $t('emailTemplates.categoryReceipt'), value: 'receipt' },
]
const activeCategory = ref('invoice')

const columns = [
  { accessorKey: 'name', header: $t('emailTemplates.name') },
  { accessorKey: 'subject', header: $t('emailTemplates.subject') },
  { accessorKey: 'isDefault', header: $t('emailTemplates.isDefault') },
  { id: 'actions', header: $t('common.actions') },
]

function openCreate() {
  editingTemplate.value = null
  form.value = { name: '', subject: '', body: '', isDefault: false }
  activeField.value = 'body'
  modalOpen.value = true
}

function openEdit(template: EmailTemplate) {
  editingTemplate.value = template
  form.value = {
    name: template.name,
    subject: template.subject,
    body: template.body,
    isDefault: template.isDefault,
  }
  activeField.value = 'body'
  modalOpen.value = true
}

async function onSave() {
  saving.value = true
  if (editingTemplate.value) {
    const ok = await store.updateTemplate(editingTemplate.value.id, form.value)
    if (ok) {
      toast.add({ title: $t('emailTemplates.updateSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  else {
    const result = await store.createTemplate({ ...form.value, category: activeCategory.value })
    if (result) {
      toast.add({ title: $t('emailTemplates.createSuccess'), color: 'success' })
      modalOpen.value = false
    }
    else if (store.error) {
      toast.add({ title: store.error, color: 'error' })
    }
  }
  saving.value = false
}

const deleteModalOpen = ref(false)
const deletingTemplate = ref<EmailTemplate | null>(null)
const deleting = ref(false)

function openDelete(template: EmailTemplate) {
  deletingTemplate.value = template
  deleteModalOpen.value = true
}

async function onDelete() {
  if (!deletingTemplate.value) return
  deleting.value = true
  const ok = await store.deleteTemplate(deletingTemplate.value.id)
  if (ok) {
    toast.add({ title: $t('emailTemplates.deleteSuccess'), color: 'success' })
    deleteModalOpen.value = false
  }
  else if (store.error) {
    toast.add({ title: store.error, color: 'error' })
  }
  deleting.value = false
}

function insertVariable(variable: string) {
  if (activeField.value === 'subject') {
    // Insert into subject at cursor position
    const el = subjectInputRef.value
    const input = el instanceof HTMLInputElement ? el : (el as any)?.$el?.querySelector('input')
    if (input) {
      const start = input.selectionStart ?? form.value.subject.length
      const text = form.value.subject
      form.value.subject = text.slice(0, start) + variable + text.slice(start)
      nextTick(() => {
        input.focus()
        input.selectionStart = input.selectionEnd = start + variable.length
      })
    }
    else {
      form.value.subject += variable
    }
  }
  else {
    // Insert into body at cursor position via MarkdownEditor
    const editor = bodyEditorRef.value as any
    if (editor?.insertAtCursor) {
      editor.insertAtCursor(variable)
    }
    else {
      form.value.body += variable
    }
  }
}

watch(activeCategory, (category) => {
  store.fetchTemplates(category)
})

watch(() => companyStore.currentCompanyId, () => store.fetchTemplates(activeCategory.value))

onMounted(() => {
  store.fetchTemplates(activeCategory.value)
})
</script>

<template>
  <div>
    <SettingsPageHeader :description="$t('settings.emailTemplatesDescription')">
      <UButton
        v-if="can(P.EMAIL_TEMPLATE_MANAGE)"
        :label="$t('emailTemplates.addTemplate')"
        icon="i-lucide-plus"
        @click="openCreate"
      />
    </SettingsPageHeader>

    <UTabs
      v-model="activeCategory"
      :items="categoryTabs"
      :content="false"
      variant="link"
      class="mb-4"
    />

    <SettingsTableCard>
      <UTable
        v-if="!(!loading && templates.length === 0)"
        :data="templates"
        :columns="columns"
        :loading="loading"
        :ui="settingsTableUi"
      >
        <template #isDefault-cell="{ row }">
          <UBadge v-if="row.original.isDefault" color="success" variant="subtle" size="sm">
            {{ $t('emailTemplates.isDefault') }}
          </UBadge>
        </template>
        <template #actions-cell="{ row }">
          <div v-if="can(P.EMAIL_TEMPLATE_MANAGE)" class="flex justify-end gap-1">
            <UButton icon="i-lucide-pencil" variant="ghost" color="neutral" size="xs" :aria-label="$t('common.edit')" @click="openEdit(row.original)" />
            <UButton icon="i-lucide-trash-2" variant="ghost" color="error" size="xs" :aria-label="$t('common.delete')" @click="openDelete(row.original)" />
          </div>
        </template>
      </UTable>

      <UEmpty v-if="!loading && templates.length === 0" icon="i-lucide-mail" :title="$t('emailTemplates.noTemplates')" class="py-12" />
    </SettingsTableCard>

    <SharedConfirmModal
      v-model:open="deleteModalOpen"
      :title="$t('emailTemplates.deleteTemplate')"
      :description="$t('emailTemplates.deleteTemplateDescription')"
      icon="i-lucide-trash-2"
      color="error"
      :confirm-label="$t('common.delete')"
      :loading="deleting"
      @confirm="onDelete"
    />

    <SettingsFormSlideover
      v-model:open="modalOpen"
      wide
      :title="editingTemplate ? $t('emailTemplates.editTemplate') : $t('emailTemplates.addTemplate')"
      :loading="saving"
      @submit="onSave"
    >
      <div class="flex flex-col gap-5">
        <UFormField :label="$t('emailTemplates.name')">
          <UInput v-model="form.name" :placeholder="$t('emailTemplates.namePlaceholder')" size="xl" class="w-full" />
        </UFormField>

        <UFormField :label="$t('emailTemplates.subject')">
          <UInput
            ref="subjectInputRef"
            v-model="form.subject"
            size="xl"
            class="w-full"
            :placeholder="$t('emailTemplates.subjectPlaceholder')"
            @focus="activeField = 'subject'"
          />
        </UFormField>

        <UFormField :label="$t('emailTemplates.body')" class="flex-1">
          <SharedMarkdownEditor
            ref="bodyEditorRef"
            v-model="form.body"
            :rows="14"
            @focus="activeField = 'body'"
          />
        </UFormField>

        <div v-if="store.availableVariables.length > 0" class="space-y-2">
          <div class="flex items-center gap-2">
            <UIcon name="i-lucide-braces" class="size-4 text-muted" />
            <span class="text-xs font-medium text-muted uppercase tracking-wide">{{ $t('emailTemplates.variables') }}</span>
            <span class="text-xs text-dimmed">&mdash; {{ $t('emailTemplates.variablesClickHint') }}</span>
          </div>
          <div class="flex flex-wrap gap-1.5">
            <button
              v-for="v in store.availableVariables"
              :key="v"
              type="button"
              class="inline-flex cursor-pointer items-center gap-1 rounded-md border border-default bg-elevated px-2 py-1 font-mono text-xs text-muted transition-colors hover:text-default hover:bg-elevated/80"
              @click="insertVariable(v)"
            >
              {{ v }}
            </button>
          </div>
        </div>

        <SettingsCard rows>
          <SettingsRow :title="$t('emailTemplates.isDefault')">
            <USwitch v-model="form.isDefault" />
          </SettingsRow>
        </SettingsCard>
      </div>
    </SettingsFormSlideover>
  </div>
</template>
