<script setup lang="ts">
import type { SeatsInfo } from '~/stores/billing'

const props = defineProps<{ seats: SeatsInfo }>()

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const billingStore = useBillingStore()
const toast = useToast()

const confirmOpen = ref(false)
const saving = ref(false)

// Seats already taken by active members cannot be removed.
const minExtra = computed(() => Math.min(Math.max(0, props.seats.used - props.seats.included), props.seats.max))
const maxExtra = computed(() => Math.max(props.seats.max, minExtra.value))

const draft = ref(props.seats.extra)
watch(() => props.seats.extra, (value) => { draft.value = value })

function clamp(value: number | null | undefined): number {
  const n = Number.isFinite(value) ? Math.trunc(value as number) : props.seats.extra
  return Math.min(Math.max(n, minExtra.value), maxExtra.value)
}

const extraSeats = computed({
  get: () => draft.value,
  set: (value: number | null | undefined) => { draft.value = clamp(value) },
})

const delta = computed(() => draft.value - props.seats.extra)
const isAdding = computed(() => delta.value > 0)
const newTotal = computed(() => props.seats.included + draft.value)
const atMinimum = computed(() => minExtra.value > 0 && draft.value <= minExtra.value)

const isYearly = computed(() => props.seats.interval === 'year')
const unitPrice = computed(() => isYearly.value ? props.seats.unitYearlyPrice : props.seats.unitMonthlyPrice)

function formatPrice(amount: number): string {
  return new Intl.NumberFormat(intlLocale, {
    style: 'currency',
    currency: props.seats.currency.toUpperCase(),
    minimumFractionDigits: 0,
  }).format(amount / 100)
}

const priceLine = computed(() => $t(
  isYearly.value ? 'settings.billingPage.seatsPricePerYear' : 'settings.billingPage.seatsPricePerMonth',
  { price: formatPrice(unitPrice.value) },
))

function costLine(extra: number): string {
  return $t(
    isYearly.value ? 'settings.billingPage.seatsCostYear' : 'settings.billingPage.seatsCostMonth',
    { amount: formatPrice(unitPrice.value * extra) },
  )
}

async function onConfirm() {
  saving.value = true
  try {
    await billingStore.setExtraSeats(draft.value)
    confirmOpen.value = false
    toast.add({ title: $t('settings.billingPage.seatsUpdated'), color: 'success' })
  }
  catch {
    toast.add({ title: billingStore.error ?? $t('settings.billingPage.seatsError'), color: 'error' })
  }
  finally {
    saving.value = false
  }
}
</script>

<template>
  <SettingsCard>
    <div>
      <h3 class="text-[15px] font-semibold text-highlighted">{{ $t('settings.billingPage.seatsTitle') }}</h3>
      <p class="mt-0.5 text-sm text-muted">{{ $t('settings.billingPage.seatsDescription') }}</p>
    </div>

    <dl class="grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">
      <div v-for="stat in [
        { label: $t('settings.billingPage.seatsIncluded'), value: seats.included },
        { label: $t('settings.billingPage.seatsExtra'), value: seats.extra },
        { label: $t('settings.billingPage.seatsTotal'), value: seats.total },
        { label: $t('settings.billingPage.seatsUsed'), value: seats.used },
      ]" :key="stat.label" class="rounded-lg bg-elevated/50 px-3 py-2.5">
        <dt class="text-xs text-muted">{{ stat.label }}</dt>
        <dd class="text-xl font-semibold tabular-nums text-highlighted">{{ stat.value }}</dd>
      </div>
    </dl>

    <p v-if="!seats.available" class="flex items-start gap-2 text-sm text-muted">
      <UIcon name="i-lucide-info" class="mt-0.5 size-4 shrink-0" />
      {{ $t('settings.billingPage.seatsUnavailable') }}
    </p>

    <template v-else>
      <USeparator />

      <div class="flex flex-col justify-between gap-4 sm:flex-row sm:items-end">
        <div class="space-y-2">
          <label for="extra-seats" class="text-sm font-medium text-highlighted">{{ $t('settings.billingPage.seatsExtraLabel') }}</label>
          <UInputNumber
            id="extra-seats"
            v-model="extraSeats"
            :min="minExtra"
            :max="maxExtra"
            :step="1"
            :disabled="saving"
            class="w-40"
          />
          <p v-if="atMinimum" class="text-xs text-muted">
            {{ $t('settings.billingPage.seatsMinHint', { min: minExtra, used: seats.used }) }}
          </p>
        </div>

        <div class="space-y-0.5 sm:text-right">
          <p class="text-sm text-muted">{{ priceLine }}</p>
          <p class="font-semibold text-highlighted">{{ costLine(draft) }}</p>
        </div>
      </div>

      <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-center">
        <p class="text-xs text-muted">
          {{ $t('settings.billingPage.seatsChargeNote') }}
          {{ $t('settings.billingPage.seatsCreditNote') }}
        </p>
        <UButton
          icon="i-lucide-users"
          class="shrink-0"
          :disabled="delta === 0"
          @click="confirmOpen = true"
        >
          {{ $t('settings.billingPage.seatsApply') }}
        </UButton>
      </div>
    </template>

    <SharedConfirmModal
      v-model:open="confirmOpen"
      :title="isAdding ? $t('settings.billingPage.seatsConfirmAddTitle') : $t('settings.billingPage.seatsConfirmRemoveTitle')"
      :description="$t(
        isAdding ? 'settings.billingPage.seatsConfirmAddDescription' : 'settings.billingPage.seatsConfirmRemoveDescription',
        { from: seats.total, to: newTotal },
      )"
      :icon="isAdding ? 'i-lucide-user-plus' : 'i-lucide-user-minus'"
      color="primary"
      :confirm-label="isAdding ? $t('settings.billingPage.seatsConfirmAdd') : $t('settings.billingPage.seatsConfirmRemove')"
      :loading="saving"
      @confirm="onConfirm"
    >
      <div class="space-y-2 rounded-lg border border-default bg-elevated p-4">
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.seatsExtra') }}</span>
          <span class="text-default">{{ seats.extra }} → {{ draft }}</span>
        </div>
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.seatsTotal') }}</span>
          <span class="text-default">{{ seats.total }} → {{ newTotal }}</span>
        </div>
        <div class="flex items-center justify-between text-sm">
          <span class="text-muted">{{ $t('settings.billingPage.seatsNewCost') }}</span>
          <span class="font-medium text-highlighted">{{ formatPrice(unitPrice * draft) }} {{ isYearly ? $t('settings.billingPage.seatsPerYearShort') : $t('settings.billingPage.seatsPerMonthShort') }}</span>
        </div>
      </div>
      <p class="text-xs text-muted">
        {{ isAdding ? $t('settings.billingPage.seatsChargeNote') : $t('settings.billingPage.seatsCreditNote') }}
      </p>
    </SharedConfirmModal>
  </SettingsCard>
</template>
