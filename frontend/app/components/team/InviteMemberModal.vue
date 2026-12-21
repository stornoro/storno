<template>
  <UModal v-model:open="open" :ui="{ footer: 'bg-muted/60' }">
    <template #header>
      <div class="flex min-w-0 items-center gap-3">
        <span class="flex size-9 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-primary">
          <UIcon name="i-lucide-users" class="size-5" />
        </span>
        <div class="min-w-0">
          <h3 class="font-semibold text-highlighted">{{ $t('settings.inviteMember') }}</h3>
          <p class="text-[13px] text-muted">{{ $t('settings.invitations.inviteDescription') }}</p>
        </div>
      </div>
    </template>
    <template #body>
      <div class="space-y-4">
        <UFormField :label="$t('settings.invitations.emailLabel')">
          <UInput
            v-model="form.email"
            type="email"
            class="w-full"
            :placeholder="$t('settings.invitations.emailPlaceholder')"
          />
        </UFormField>
        <UFormField :label="$t('settings.invitations.roleLabel')">
          <div class="grid grid-cols-1 gap-2 sm:grid-cols-3" role="radiogroup" :aria-label="$t('settings.invitations.roleLabel')">
            <button
              v-for="option in roleOptions"
              :key="option.value"
              type="button"
              role="radio"
              :aria-checked="form.role === option.value"
              class="rounded-lg border bg-default px-3 py-2.5 text-left transition-colors hover:bg-elevated/50"
              :class="form.role === option.value ? 'border-primary ring-1 ring-primary' : 'border-default'"
              @click="form.role = option.value"
            >
              <div class="text-sm font-semibold text-highlighted">{{ option.label }}</div>
              <div class="text-xs text-muted">{{ option.description }}</div>
            </button>
          </div>
        </UFormField>
        <UFormField
          v-if="showCompanyRestriction"
          :label="$t('settings.teamManagement.selectCompanies')"
          :help="$t('settings.teamManagement.selectCompaniesHelp')"
        >
          <USelectMenu
            v-model="form.allowedCompanies"
            :items="companyOptions"
            value-key="value"
            multiple
            class="w-full"
            :search-input="{ placeholder: $t('common.search') + '...' }"
            :placeholder="$t('settings.teamManagement.allCompanies')"
          />
        </UFormField>
      </div>
      <p v-if="errorMessage" class="mt-3 text-sm text-error">{{ errorMessage }}</p>
    </template>
    <template #footer>
      <div class="flex w-full justify-end gap-2">
        <UButton variant="ghost" color="neutral" @click="open = false">{{ $t('common.cancel') }}</UButton>
        <UButton icon="i-lucide-send" :loading="saving" @click="onSubmit">{{ $t('settings.inviteMember') }}</UButton>
      </div>
    </template>
  </UModal>
</template>

<script setup lang="ts">
const open = defineModel<boolean>('open', { default: false })

const emit = defineEmits<{
  created: []
}>()

const { t: $t } = useI18n()
const teamStore = useTeamStore()
const companyStore = useCompanyStore()

const saving = ref(false)
const errorMessage = ref('')

const form = ref({
  email: '',
  role: 'accountant',
  allowedCompanies: [] as string[],
})

const roleOptions = [
  { label: $t('settings.roles.admin'), value: 'admin', description: $t('settings.teamManagement.roleDescriptions.admin') },
  { label: $t('settings.roles.accountant'), value: 'accountant', description: $t('settings.teamManagement.roleDescriptions.accountant') },
  { label: $t('settings.roles.employee'), value: 'employee', description: $t('settings.teamManagement.roleDescriptions.employee') },
]

const companyOptions = computed(() =>
  companyStore.companies.map(c => ({
    label: `${c.name} (${c.cif})`,
    value: c.id,
  })),
)

const showCompanyRestriction = computed(() =>
  form.value.role === 'accountant' || form.value.role === 'employee',
)

watch(open, (isOpen) => {
  if (isOpen) {
    form.value = { email: '', role: 'accountant', allowedCompanies: [] }
    errorMessage.value = ''
  }
})

async function onSubmit() {
  errorMessage.value = ''
  if (!form.value.email) {
    errorMessage.value = $t('validation.required')
    return
  }

  saving.value = true
  const payload: Record<string, any> = {
    email: form.value.email,
    role: form.value.role,
  }

  if (showCompanyRestriction.value && form.value.allowedCompanies.length > 0) {
    payload.allowedCompanies = form.value.allowedCompanies
  }

  const result = await teamStore.createInvitation(payload as any)
  saving.value = false

  if (result) {
    emit('created')
  }
  else {
    errorMessage.value = $t('settings.invitations.createError')
  }
}
</script>
