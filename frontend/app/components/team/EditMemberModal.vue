<template>
  <SettingsFormSlideover
    v-model:open="open"
    :title="member ? getFullName(member) : $t('settings.teamManagement.editMember')"
    :description="member?.user.email"
    :loading="saving"
    @submit="onSave"
  >
    <template v-if="member">
      <UFormField :label="$t('settings.role')">
        <USelectMenu v-model="form.role" :items="roleOptions" value-key="value" size="xl" class="w-full" />
      </UFormField>

      <SettingsCard rows>
        <SettingsRow :title="$t('settings.teamManagement.activeStatus')" :description="$t('settings.teamManagement.activeHelp')">
          <USwitch v-model="form.isActive" />
        </SettingsRow>
      </SettingsCard>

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
          size="xl"
          class="w-full"
          :search-input="{ placeholder: $t('common.search') + '...' }"
          :placeholder="noCompanyLeft ? $t('settings.teamManagement.noCompanies') : $t('settings.teamManagement.allCompanies')"
        />
      </UFormField>

      <SettingsCard rows>
        <SettingsRow
          :title="$t('settings.teamManagement.customPermissions')"
          :description="$t('settings.teamManagement.customPermissionsHelp')"
        >
          <USwitch v-model="form.useCustomPermissions" />
        </SettingsRow>
      </SettingsCard>

      <SettingsScopePicker
        v-if="permissionsRef"
        v-model="form.customPermissions"
        :categories="permissionCategories"
        :disabled="!form.useCustomPermissions"
        :marked="roleDefaultPerms"
        :marked-label="$t('settings.role')"
      />
    </template>
  </SettingsFormSlideover>
</template>

<script setup lang="ts">
import type { TeamMember } from '~/types'

const props = defineProps<{
  member: TeamMember | null
}>()

const open = defineModel<boolean>('open', { default: false })

const emit = defineEmits<{
  updated: []
}>()

const { t: $t } = useI18n()
const toast = useToast()
const teamStore = useTeamStore()
const companyStore = useCompanyStore()

const saving = ref(false)

const form = ref({
  role: 'accountant',
  isActive: true,
  allowedCompanies: [] as string[],
  useCustomPermissions: false,
  customPermissions: [] as string[],
})

const permissionsRef = computed(() => teamStore.permissionsReference)

const roleOptions = [
  { label: $t('settings.roles.owner'), value: 'owner' },
  { label: $t('settings.roles.admin'), value: 'admin' },
  { label: $t('settings.roles.accountant'), value: 'accountant' },
  { label: $t('settings.roles.employee'), value: 'employee' },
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

const roleDefaultPerms = computed(() => {
  if (!permissionsRef.value) return []
  return permissionsRef.value.roleDefaults[form.value.role] ?? []
})

function getFullName(member: TeamMember): string {
  const name = [member.user.firstName, member.user.lastName].filter(Boolean).join(' ')
  return name || member.user.email
}

function getCategoryLabel(category: string): string {
  const key = `settings.teamManagement.permissionCategories.${category}` as any
  const translated = $t(key)
  return translated !== key ? translated : category
}

const permissionCategories = computed(() =>
  Object.entries(permissionsRef.value?.permissions ?? {}).map(([key, perms]) => ({
    key,
    label: getCategoryLabel(key),
    items: perms.map(value => ({ value })),
  })),
)

// A member limited to companies that were all deleted has no company left.
const noCompanyLeft = computed(() => !!props.member?.companyAccessRestricted && form.value.allowedCompanies.length === 0)

function sameCompanies(a: string[], b: string[]): boolean {
  return a.length === b.length && [...a].sort().join() === [...b].sort().join()
}

watch(open, (isOpen) => {
  if (isOpen && props.member) {
    form.value = {
      role: props.member.role,
      isActive: props.member.isActive,
      allowedCompanies: props.member.allowedCompanies.map(c => c.id),
      useCustomPermissions: props.member.hasCustomPermissions,
      customPermissions: props.member.hasCustomPermissions
        ? [...props.member.permissions]
        : [...(teamStore.permissionsReference?.roleDefaults[props.member.role] ?? [])],
    }
    if (!teamStore.permissionsReference) {
      teamStore.fetchPermissionsReference()
    }
  }
})

// When toggling custom permissions off, reset to role defaults
watch(() => form.value.useCustomPermissions, (useCustom) => {
  if (!useCustom) {
    form.value.customPermissions = [...roleDefaultPerms.value]
  }
})

// When role changes and custom permissions is off, update to new role defaults
watch(() => form.value.role, () => {
  if (!form.value.useCustomPermissions) {
    form.value.customPermissions = [...roleDefaultPerms.value]
  }
})

async function onSave() {
  if (!props.member) return

  saving.value = true
  const data: Record<string, any> = {
    role: form.value.role,
    isActive: form.value.isActive,
  }

  // Sent only when changed: an empty list means every company, so re-sending the empty
  // list of a member whose companies were deleted would open all of them.
  if (showCompanyRestriction.value && !sameCompanies(form.value.allowedCompanies, props.member.allowedCompanies.map(c => c.id))) {
    data.allowedCompanies = form.value.allowedCompanies
  }

  if (form.value.useCustomPermissions) {
    data.permissions = form.value.customPermissions
  }
  else {
    data.permissions = null
  }

  const ok = await teamStore.updateMember(props.member.id, data)
  saving.value = false

  if (ok) {
    emit('updated')
  }
  else if (teamStore.error) {
    toast.add({ title: teamStore.error, color: 'error' })
  }
}
</script>
