<template>
  <UModal v-model:open="open">
    <template #header>
      <h3 class="text-base font-semibold">{{ isEdit ? $t('clients.editClient') : $t('clients.addClient') }}</h3>
    </template>
    <template #body>
      <div class="space-y-4">
        <!-- Type chips -->
        <div class="flex gap-2">
          <button
            v-for="t in typeOptions"
            :key="t.value"
            type="button"
            class="px-4 py-2 rounded-full text-sm font-semibold border transition-colors cursor-pointer"
            :class="form.type === t.value
              ? 'bg-primary/10 border-primary text-primary'
              : 'bg-(--ui-bg-elevated) border-(--ui-border) text-(--ui-text-muted) hover:border-(--ui-text-muted)'"
            @click="form.type = t.value"
          >
            {{ t.label }}
          </button>
        </div>

        <!-- CUI / CNP + Name -->
        <div v-if="form.type === 'company'" class="relative">
          <!-- Click-outside overlay to close registry dropdown -->
          <div
            v-if="registryDropdownOpen && !isEdit"
            class="fixed inset-0 z-[199]"
            @click="registryDropdownOpen = false"
          />
          <div class="grid grid-cols-2 gap-4">
            <UFormField :label="$t('clients.cui')" :error="cifError">
              <UInput
                v-model="form.cui"
                :class="{ 'anaf-highlight': anafPopulatedFields.has('cui') }"
                :placeholder="isEdit ? 'ex: 12345678' : $t('clients.cuiSearchPlaceholder')"
                icon="i-lucide-search"
                :loading="registryLoading"
                @input="!isEdit && onCuiInput()"
                @blur="onCuiBlur"
              />
            </UFormField>
            <UFormField :label="$t('invoices.receiverName')" required>
              <UInput v-model="form.name" :class="{ 'anaf-highlight': anafPopulatedFields.has('name') }" :placeholder="$t('invoices.receiverNamePlaceholder')" icon="i-lucide-building-2" />
            </UFormField>
          </div>
          <!-- Registry search dropdown -->
          <div
            v-if="registryDropdownOpen && !isEdit && form.country === 'RO' && registryResults.length > 0"
            class="absolute left-0 right-0 top-full z-[200] mt-1 max-h-48 overflow-y-auto rounded-md border border-(--ui-border) bg-(--ui-bg) shadow-lg"
          >
            <button
              v-for="r in registryResults"
              :key="r.cod_unic"
              type="button"
              class="flex w-full items-start gap-3 px-3 py-2 text-left hover:bg-(--ui-bg-elevated) transition-colors"
              @mousedown.prevent="selectRegistryCompany(r)"
            >
              <span
                class="mt-0.5 size-2 shrink-0 rounded-full"
                :class="r.radiat ? 'bg-red-500' : 'bg-green-500'"
              />
              <div class="min-w-0 flex-1">
                <div class="truncate text-sm font-medium text-(--ui-text)">{{ r.denumire }}</div>
                <div class="truncate text-xs text-(--ui-text-muted)">
                  {{ r.cod_unic }}
                  <span v-if="r.localitate"> &middot; {{ r.localitate }}</span>
                </div>
              </div>
            </button>
          </div>
        </div>

        <!-- CNP + Name (individual type) -->
        <div v-else class="grid grid-cols-2 gap-4">
          <UFormField label="CNP" :error="cnpError">
            <UInput v-model="form.cnp" placeholder="ex: 1234567890123" icon="i-lucide-hash" @blur="validateCnp" />
          </UFormField>
          <UFormField :label="$t('invoices.receiverName')" required>
            <UInput v-model="form.name" :placeholder="$t('invoices.receiverNamePlaceholder')" icon="i-lucide-building-2" />
          </UFormField>
        </div>

        <!-- ANAF lookup button (company type with CUI, only for RO companies) -->
        <div v-if="form.type === 'company' && form.country === 'RO' && form.cui && form.cui.length >= 2 && !cifError" class="flex items-center gap-2">
          <UButton
            v-if="!anafSuccess"
            type="button"
            variant="soft"
            size="xs"
            icon="i-lucide-search-check"
            :loading="anafLookup"
            @click="lookupAnaf"
          >
            {{ $t('clients.lookupAnaf') }}
          </UButton>
          <span v-if="anafSuccess" class="text-xs text-(--ui-text-highlighted)">{{ $t('clients.anafLookupSuccess') }}</span>
          <span v-if="anafError" class="text-xs text-(--ui-error)">{{ $t('clients.anafLookupError') }}</span>
        </div>

        <!-- VIES status (foreign company with CUI — auto-validated) -->
        <div v-if="form.country !== 'RO' && form.cui && form.type === 'company'" class="flex items-center gap-2">
          <UButton
            v-if="viesLookupLoading"
            type="button"
            variant="soft"
            size="xs"
            icon="i-lucide-globe"
            :loading="true"
            disabled
          >
            {{ $t('clients.viesLookup') }}
          </UButton>
          <template v-else-if="viesResult !== null">
            <UBadge v-if="viesResult === true" color="success" variant="subtle" size="xs">{{ $t('clients.viesValid') }}</UBadge>
            <UBadge v-else color="error" variant="subtle" size="xs">{{ $t('clients.viesInvalid') }}</UBadge>
          </template>
          <UButton
            v-if="!viesLookupLoading && viesResult === null && !viesError"
            type="button"
            variant="soft"
            size="xs"
            icon="i-lucide-globe"
            @click="lookupVies"
          >
            {{ $t('clients.viesLookup') }}
          </UButton>
          <span v-if="viesError" class="text-xs text-(--ui-error)">{{ $t('clients.viesLookupError') }}</span>
        </div>

        <!-- Registrul Comertului (company only, required only for RO) -->
        <UFormField v-if="form.type === 'company'" :label="$t('clients.registrationNumber')" :required="form.country === 'RO'">
          <UInput v-model="form.registrationNumber" :class="{ 'anaf-highlight': anafPopulatedFields.has('registrationNumber') }" placeholder="ex: J40/14772/2007" icon="i-lucide-file-text" />
        </UFormField>

        <!-- Country -->
        <UFormField :label="$t('clients.country')" required>
          <USelectMenu
            v-model="form.country"
            :items="countryOptions"
            value-key="value"
            :placeholder="$t('clients.selectCountry')"
            :search-input="true"
            :ui="{ content: 'z-[200]' }"
          />
        </UFormField>

        <!-- County (only for Romania) -->
        <UFormField v-if="form.country === 'RO'" :label="$t('clients.county')" required>
          <USelectMenu
            v-model="form.county"
            :class="{ 'anaf-highlight': anafPopulatedFields.has('county') }"
            :items="countyOptions"
            value-key="value"
            :placeholder="$t('clients.selectCounty')"
            :search-input="true"
            :ui="{ content: 'z-[200]' }"
          />
        </UFormField>

        <!-- City (searchable dropdown when RO + county selected, plain input otherwise) -->
        <div class="grid grid-cols-2 gap-4">
          <UFormField :label="$t('clients.city')" required>
            <USelectMenu
              v-if="form.country === 'RO' && form.county"
              v-model="form.city"
              :class="{ 'anaf-highlight': anafPopulatedFields.has('city') }"
              :items="cityOptions"
              value-key="value"
              :placeholder="$t('clients.selectCity')"
              :search-input="true"
              :ignore-filter="true"
              :ui="{ content: 'z-[200]' }"
              @update:search-term="onCitySearch"
            />
            <UInput v-else v-model="form.city" :class="{ 'anaf-highlight': anafPopulatedFields.has('city') }" />
          </UFormField>
          <UFormField :label="$t('clients.address')" required>
            <UInput v-model="form.address" :class="{ 'anaf-highlight': anafPopulatedFields.has('address') }" />
          </UFormField>
        </div>

        <!-- Contact (optional) -->
        <div class="grid grid-cols-2 gap-4">
          <UFormField :label="$t('common.email')">
            <UInput v-model="form.email" type="email" />
          </UFormField>
          <UFormField :label="$t('common.phone')">
            <UInput v-model="form.phone" />
          </UFormField>
        </div>

        <!-- VAT Payer (company only) -->
        <div v-if="form.type === 'company'" class="flex items-center justify-between" :class="{ 'anaf-highlight rounded-lg px-2 py-1': anafPopulatedFields.has('isVatPayer') }">
          <span class="text-sm font-medium text-(--ui-text)">{{ $t('clients.isVatPayer') }}</span>
          <USwitch v-model="form.isVatPayer" />
        </div>

        <!-- Partner rules -->
        <div class="grid grid-cols-2 gap-4">
          <UFormField :label="$t('partners.rules.status')" :help="$t('partners.rules.statusHint')">
            <USelectMenu v-model="form.status" :items="statusOptions" value-key="value" class="w-full" />
          </UFormField>
          <UFormField :label="$t('partners.rules.creditLimit')" :help="$t('partners.rules.creditLimitHint')">
            <UInput v-model="form.creditLimit" type="number" min="0" step="0.01" icon="i-lucide-gauge" />
          </UFormField>
        </div>
        <div v-if="form.type === 'company'" class="flex items-center justify-between gap-4">
          <div>
            <span class="text-sm font-medium text-(--ui-text)">{{ $t('partners.rules.affiliated') }}</span>
            <p class="text-xs text-(--ui-text-muted)">{{ $t('partners.rules.affiliatedHint') }}</p>
          </div>
          <USwitch v-model="form.affiliated" />
        </div>
        <div class="flex items-center justify-between gap-4">
          <div>
            <span class="text-sm font-medium text-(--ui-text)">{{ $t('clients.overdueRemindersDisabled') }}</span>
            <p class="text-xs text-(--ui-text-muted)">{{ $t('clients.overdueRemindersDisabledHint') }}</p>
          </div>
          <USwitch v-model="form.overdueRemindersDisabled" />
        </div>

        <!-- ID Number / Currency -->
        <div class="grid grid-cols-2 gap-4">
          <UFormField :label="$t('clients.idNumber')">
            <UInput v-model="form.idNumber" icon="i-lucide-fingerprint" />
          </UFormField>
          <UFormField :label="$t('clients.currency')">
            <USelectMenu
              v-model="form.currency"
              :items="currencyOptions"
              value-key="value"
              :placeholder="$t('clients.currency')"
              :search-input="true"
            />
          </UFormField>
        </div>
      </div>
    </template>
    <template #footer>
      <div class="flex gap-2 justify-end">
        <UButton variant="ghost" type="button" @click="open = false">{{ $t('common.cancel') }}</UButton>
        <UButton :loading="saving" :disabled="!canSave" type="button" @click="onSave">{{ $t('common.save') }}</UButton>
      </div>
    </template>
  </UModal>
</template>

<script setup lang="ts">
import type { Client } from '~/types'
import type { RegistryCompany } from '~/composables/useRegistrySearch'

const props = defineProps<{
  client?: Client | null
  prefill?: Record<string, any> | null
}>()

const open = defineModel<boolean>('open', { default: false })

const emit = defineEmits<{
  saved: [client: Client]
}>()

const isEdit = computed(() => !!props.client)

const { t: $t } = useI18n()
const clientStore = useClientStore()
const { get } = useApi()
const { fetchDefaults, countryOptions, countyOptions, currencyOptions } = useInvoiceDefaults()
const { results: registryResults, loading: registryLoading, onRegistrySearch, clear: clearRegistry } = useRegistrySearch()

const cityOptions = ref<{ label: string, value: string }[]>([])
const citySearchTimeout = ref<ReturnType<typeof setTimeout>>()

const skipCityReset = ref(false)

const saving = ref(false)
const anafLookup = ref(false)
const anafSuccess = ref(false)
const anafError = ref(false)
const viesLookupLoading = ref(false)
const viesResult = ref<boolean | null>(null)
const viesError = ref(false)
const cifError = ref('')
const cnpError = ref('')
const registryDropdownOpen = ref(false)
const selectingCui = ref<string | null>(null)
const anafPopulatedFields = ref<Set<string>>(new Set())

const typeOptions = computed(() => [
  { label: $t('clients.typeCompany'), value: 'company' },
  { label: $t('clients.typeIndividual'), value: 'individual' },
])

const form = reactive({
  type: 'company',
  name: '',
  cui: '',
  cnp: '',
  country: 'RO',
  county: undefined as string | undefined,
  city: '',
  address: '',
  email: '',
  phone: '',
  vatCode: null as string | null,
  isVatPayer: false,
  registrationNumber: '',
  idNumber: '',
  currency: undefined as string | undefined,
  status: 'active' as 'active' | 'warning' | 'blocked',
  creditLimit: '' as string,
  affiliated: false,
  overdueRemindersDisabled: false,
})

const statusOptions = computed(() => [
  { label: $t('partners.rules.statuses.active'), value: 'active' },
  { label: $t('partners.rules.statuses.warning'), value: 'warning' },
  { label: $t('partners.rules.statuses.blocked'), value: 'blocked' },
])

// Fetch defaults to populate country/county options
fetchDefaults()

// Populate form when client prop changes (edit mode)
watch(() => props.client, (c) => {
  if (c) {
    populateForm(c)
  }
}, { immediate: true })

// Populate form when prefill prop changes (registry → create mode)
watch(() => props.prefill, (p) => {
  if (p) {
    populateFromPrefill(p)
  }
}, { immediate: true })

// Reset form when modal closes in create mode
watch(open, (isOpen) => {
  if (isOpen && props.client) {
    populateForm(props.client)
  }
  if (!isOpen && !props.client) {
    resetForm()
  }
})

function populateForm(c: Client) {
  skipCityReset.value = true
  form.type = c.type || 'company'
  form.name = c.name || ''
  form.cui = c.cui || ''
  form.cnp = c.cnp || ''
  form.country = c.country || 'RO'
  form.county = c.county || undefined
  form.city = c.city || ''
  form.address = c.address || ''
  form.email = c.email || ''
  form.phone = c.phone || ''
  form.vatCode = c.vatCode || null
  form.isVatPayer = c.isVatPayer ?? false
  form.registrationNumber = c.registrationNumber || ''
  form.idNumber = c.idNumber || ''
  form.currency = c.currency || undefined
  form.status = c.status || 'active'
  form.creditLimit = c.creditLimit != null ? String(c.creditLimit) : ''
  form.affiliated = c.affiliated ?? false
  form.overdueRemindersDisabled = c.overdueRemindersDisabled ?? false
  cifError.value = ''
  cnpError.value = ''
  anafSuccess.value = false
  anafError.value = false
  // Load cities for the county if editing
  if (c.county && c.country === 'RO') {
    fetchCities(c.county)
  }
}

function populateFromPrefill(p: Record<string, any>) {
  skipCityReset.value = true
  form.type = p.type || 'company'
  form.name = p.name || ''
  form.cui = p.cui || ''
  form.cnp = p.cnp || ''
  form.country = p.country || 'RO'
  form.county = p.county || undefined
  form.city = p.city || ''
  form.address = p.address || ''
  form.email = p.email || ''
  form.phone = p.phone || ''
  form.vatCode = p.vatCode || null
  form.isVatPayer = p.isVatPayer ?? false
  form.registrationNumber = p.registrationNumber || ''
  form.idNumber = p.idNumber || ''
  form.currency = p.currency || undefined
  form.status = p.status || 'active'
  form.creditLimit = p.creditLimit != null ? String(p.creditLimit) : ''
  form.affiliated = p.affiliated ?? false
  form.overdueRemindersDisabled = p.overdueRemindersDisabled ?? false
  cifError.value = ''
  cnpError.value = ''
  anafSuccess.value = false
  anafError.value = false
  if (p.county && (p.country || 'RO') === 'RO') {
    fetchCities(p.county)
  }
}

// Close registry dropdown, reset lookups, and re-validate when country changes
watch(() => form.country, () => {
  registryDropdownOpen.value = false
  clearRegistry()
  anafSuccess.value = false
  anafError.value = false
  viesResult.value = null
  viesError.value = false
  if (form.cui) validateCif()
})

// Fetch cities when county changes
watch(() => form.county, (newCounty) => {
  if (skipCityReset.value) {
    skipCityReset.value = false
  } else {
    form.city = ''
  }
  cityOptions.value = []
  if (newCounty && form.country === 'RO') {
    fetchCities(newCounty)
  }
})

async function fetchCities(county: string, search = '') {
  try {
    const res = await get<{ data: { label: string, value: string }[] }>('/v1/company-registry/cities', { county, q: search })
    cityOptions.value = res?.data ?? []
  } catch {
    cityOptions.value = []
  }
}

function onCitySearch(term: string) {
  clearTimeout(citySearchTimeout.value)
  if (!form.county) return
  citySearchTimeout.value = setTimeout(() => {
    fetchCities(form.county!, term)
  }, 300)
}

const canSave = computed(() => {
  if (!form.name) return false
  if (!form.country) return false
  if (form.country === 'RO' && !form.county) return false
  if (!form.city) return false
  if (!form.address) return false
  if (form.type === 'company' && form.country === 'RO' && !form.registrationNumber) return false
  if (form.type === 'company' && form.cui && cifError.value) return false
  if (form.type === 'individual' && form.cnp && cnpError.value) return false
  return true
})

function validateCif() {
  if (!form.cui) {
    cifError.value = ''
    return
  }
  // Only validate RO CUI format (digits only) when country is Romania
  if (form.country === 'RO') {
    const cleaned = form.cui.replace(/^RO/i, '').trim()
    if (!/^\d{1,10}$/.test(cleaned)) {
      cifError.value = $t('clients.invalidCif')
    } else {
      cifError.value = ''
    }
  } else {
    cifError.value = ''
  }
}

function validateCnp() {
  if (!form.cnp) {
    cnpError.value = ''
    return
  }
  if (!/^[1-9]\d{12}$/.test(form.cnp.trim())) {
    cnpError.value = $t('clients.invalidCnp')
  } else {
    cnpError.value = ''
  }
}

function onCuiBlur() {
  validateCif()
  // For non-RO companies, auto-trigger VIES lookup using CUI as VAT code
  if (form.country !== 'RO' && form.type === 'company' && form.cui && form.cui.trim().length >= 4) {
    form.vatCode = form.cui.trim()
    lookupVies()
  }
}

// EU VAT prefix → ISO country code mapping
const vatPrefixToCountry: Record<string, string> = {
  AT: 'AT', BE: 'BE', BG: 'BG', CY: 'CY', CZ: 'CZ', DE: 'DE', DK: 'DK',
  EE: 'EE', EL: 'GR', ES: 'ES', FI: 'FI', FR: 'FR', HR: 'HR', HU: 'HU',
  IE: 'IE', IT: 'IT', LT: 'LT', LU: 'LU', LV: 'LV', MT: 'MT', NL: 'NL',
  PL: 'PL', PT: 'PT', RO: 'RO', SE: 'SE', SI: 'SI', SK: 'SK',
}

function detectCountryFromCui() {
  const val = form.cui.trim().toUpperCase()
  if (val.length < 3) return
  const prefix = val.substring(0, 2)
  const country = vatPrefixToCountry[prefix]
  if (country && country !== form.country) {
    form.country = country
  }
}

function onCuiInput() {
  detectCountryFromCui()
  if (form.country !== 'RO') return
  const q = form.cui.trim()
  if (q.length >= 2) {
    registryDropdownOpen.value = true
    onRegistrySearch(q)
  } else {
    registryDropdownOpen.value = false
    clearRegistry()
  }
}

async function selectRegistryCompany(r: RegistryCompany) {
  selectingCui.value = r.cod_unic
  registryDropdownOpen.value = false
  clearRegistry()
  form.cui = r.cod_unic
  form.name = r.denumire
  if (r.cod_inmatriculare) {
    form.registrationNumber = r.cod_inmatriculare
  }
  await lookupAnaf()
  selectingCui.value = null
}

async function lookupAnaf() {
  if (!form.cui) return
  validateCif()
  if (cifError.value) return

  anafLookup.value = true
  anafSuccess.value = false
  anafError.value = false

  try {
    const res = await get<{ data: Record<string, any> }>('/v1/clients/anaf-lookup', { cui: form.cui })
    if (res?.data) {
      const d = res.data
      const populated = new Set<string>()
      if (d.name) { form.name = d.name; populated.add('name') }
      if (d.address) { form.address = d.address; populated.add('address') }
      if (d.city) { form.city = d.city; populated.add('city') }
      // Prevent the county watcher from clearing the city we just set
      if (d.county) { skipCityReset.value = true; form.county = d.county; populated.add('county') }
      if (d.vatCode !== undefined) { form.vatCode = d.vatCode || null }
      if (d.isVatPayer !== undefined) { form.isVatPayer = d.isVatPayer; populated.add('isVatPayer') }
      if (d.registrationNumber) { form.registrationNumber = d.registrationNumber; populated.add('registrationNumber') }
      // Update CUI to the clean version from ANAF
      if (d.cui) { form.cui = d.cui; populated.add('cui') }
      // Load cities for the county to match the ANAF city value
      if (d.county && form.country === 'RO') {
        await fetchCities(d.county)
      }
      anafPopulatedFields.value = populated
      anafSuccess.value = true
    }
  } catch {
    anafError.value = true
  } finally {
    anafLookup.value = false
  }
}

async function lookupVies() {
  const vatCode = form.vatCode || form.cui?.trim()
  if (!vatCode) return
  form.vatCode = vatCode
  viesLookupLoading.value = true
  viesResult.value = null
  viesError.value = false
  try {
    const res = await get<{ data: { valid: boolean, name: string | null, address: string | null } }>('/v1/clients/vies-lookup', { vatCode })
    const valid = res?.data?.valid ?? false
    viesResult.value = valid
    form.isVatPayer = valid
    // Auto-fill name if empty and VIES returned one
    if (valid && res?.data?.name && !form.name) {
      form.name = res.data.name
    }
  } catch {
    viesError.value = true
  } finally {
    viesLookupLoading.value = false
  }
}

async function onSave() {
  if (!canSave.value) return
  saving.value = true

  if (isEdit.value && props.client) {
    // Edit mode — PATCH
    const payload: Record<string, any> = {
      type: form.type,
      name: form.name,
      cui: form.type === 'company' ? (form.cui || null) : null,
      cnp: form.type === 'individual' ? (form.cnp || null) : null,
      country: form.country,
      county: form.county || null,
      city: form.city || null,
      address: form.address || null,
      email: form.email || null,
      phone: form.phone || null,
      vatCode: form.vatCode,
      isVatPayer: form.isVatPayer,
      registrationNumber: form.registrationNumber || null,
      idNumber: form.idNumber || null,
      currency: form.currency || null,
      ...rulesPayload(),
    }
    const client = await clientStore.updateClient(props.client.id, payload)
    saving.value = false
    if (client) {
      open.value = false
      emit('saved', client)
    }
    else {
      useToast().add({ title: clientStore.error || 'Eroare la salvare.', color: 'error' })
    }
    return
  }

  // Create mode — existing logic
  // If RO company with CUI, try ANAF-validated creation
  if (form.type === 'company' && form.country === 'RO' && form.cui) {
    const client = await clientStore.createClientFromRegistry(form.cui, form.name)
    if (client) {
      const existing = clientStore.lastCreateExisting
      // the registry path knows nothing about partner rules — apply them afterwards,
      // but never onto a client that was already there
      if (!existing && (form.status !== 'active' || form.creditLimit !== '' || form.affiliated)) {
        await clientStore.updateClient(client.id, rulesPayload())
      }
      if (existing) notifyExistingClient()
      saving.value = false
      open.value = false
      emit('saved', client)
      resetForm()
      return
    }
  }

  // Manual creation
  const client = await clientStore.createClient({
    type: form.type,
    name: form.name,
    cui: form.type === 'company' && form.cui ? form.cui : undefined,
    cnp: form.type === 'individual' && form.cnp ? form.cnp : undefined,
    country: form.country,
    county: form.county || undefined,
    city: form.city || undefined,
    address: form.address || undefined,
    email: form.email || undefined,
    phone: form.phone || undefined,
    vatCode: form.vatCode,
    isVatPayer: form.isVatPayer,
    registrationNumber: form.registrationNumber || undefined,
    idNumber: form.idNumber || undefined,
    currency: form.currency || undefined,
    ...rulesPayload(),
  })

  saving.value = false
  if (client) {
    if (clientStore.lastCreateExisting) notifyExistingClient()
    open.value = false
    emit('saved', client)
    resetForm()
  }
}

/**
 * The API keeps one client per CUI: a second create returns the first client and changes
 * nothing. Say so, or the form looks like it saved the address that was typed.
 */
function notifyExistingClient() {
  useToast().add({
    title: $t('clients.existingClientTitle'),
    description: $t('clients.existingClientDescription'),
    color: 'warning',
    icon: 'i-lucide-info',
    duration: 12000,
  })
}

function rulesPayload(): Record<string, any> {
  return {
    status: form.status,
    creditLimit: form.creditLimit === '' ? null : Number(form.creditLimit),
    affiliated: form.type === 'company' ? form.affiliated : false,
    overdueRemindersDisabled: form.overdueRemindersDisabled,
  }
}

function clearAnafHighlights() {
  anafPopulatedFields.value = new Set()
}

function resetForm() {
  form.type = 'company'
  form.name = ''
  form.cui = ''
  form.cnp = ''
  form.country = 'RO'
  form.county = undefined
  form.city = ''
  form.address = ''
  form.email = ''
  form.phone = ''
  form.vatCode = null
  form.isVatPayer = false
  form.registrationNumber = ''
  form.idNumber = ''
  form.currency = undefined
  form.status = 'active'
  form.creditLimit = ''
  form.affiliated = false
  form.overdueRemindersDisabled = false
  cifError.value = ''
  cnpError.value = ''
  anafSuccess.value = false
  anafError.value = false
  viesResult.value = null
  viesError.value = false
  cityOptions.value = []
  registryDropdownOpen.value = false
  selectingCui.value = null
  clearAnafHighlights()
  clearRegistry()
}
</script>

<style scoped>
.anaf-highlight {
  animation: anaf-flash 1.5s ease-out;
}

@keyframes anaf-flash {
  0% { box-shadow: 0 0 0 2px var(--ui-primary); }
  100% { box-shadow: none; }
}
</style>
