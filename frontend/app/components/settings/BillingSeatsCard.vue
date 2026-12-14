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
  <UPageCard variant="subtle">
    <div class="space-y-4">
      <div>
        <h3 class="font-semibold text-lg">{{ $t('settings.billingPage.seatsTitle') }}</h3>
        <p class="text-sm text-(--ui-text-muted) mt-0.5">{{ $t('settings.billingPage.seatsDescription') }}</p>
      </div>

      <dl class="grid grid-cols-2 sm:grid-cols-4 gap-4 text-sm">
        <div>
          <dt class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsIncluded') }}</dt>
          <dd class="text-xl font-semibold">{{ seats.included }}</dd>
        </div>
        <div>
          <dt class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsExtra') }}</dt>
          <dd class="text-xl font-semibold">{{ seats.extra }}</dd>
        </div>
        <div>
          <dt class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsTotal') }}</dt>
          <dd class="text-xl font-semibold">{{ seats.total }}</dd>
        </div>
        <div>
          <dt class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsUsed') }}</dt>
          <dd class="text-xl font-semibold">{{ seats.used }}</dd>
        </div>
      </dl>

      <p v-if="!seats.available" class="flex items-start gap-2 text-sm text-(--ui-text-muted)">
        <UIcon name="i-lucide-info" class="size-4 shrink-0 mt-0.5" />
        {{ $t('settings.billingPage.seatsUnavailable') }}
      </p>

      <template v-else>
        <USeparator />

        <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-4">
          <div class="space-y-2">
            <label for="extra-seats" class="text-sm font-medium">{{ $t('settings.billingPage.seatsExtraLabel') }}</label>
            <UInputNumber
              id="extra-seats"
              v-model="extraSeats"
              :min="minExtra"
              :max="maxExtra"
              :step="1"
              :disabled="saving"
              class="w-40"
            />
            <p v-if="atMinimum" class="text-xs text-(--ui-text-muted)">
              {{ $t('settings.billingPage.seatsMinHint', { min: minExtra, used: seats.used }) }}
            </p>
          </div>

          <div class="sm:text-right space-y-0.5">
            <p class="text-sm text-(--ui-text-muted)">{{ priceLine }}</p>
            <p class="font-semibold">{{ costLine(draft) }}</p>
          </div>
        </div>

        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
          <p class="text-xs text-(--ui-text-muted)">
            {{ $t('settings.billingPage.seatsChargeNote') }}
            {{ $t('settings.billingPage.seatsCreditNote') }}
          </p>
          <UButton
            color="primary"
            icon="i-lucide-users"
            class="shrink-0"
            :disabled="delta === 0"
            @click="confirmOpen = true"
          >
            {{ $t('settings.billingPage.seatsApply') }}
          </UButton>
        </div>
      </template>
    </div>

    <UModal v-model:open="confirmOpen">
      <template #content>
        <div class="p-6 space-y-5">
          <div class="flex items-start gap-3">
            <div class="size-10 rounded-full bg-primary/10 flex items-center justify-center shrink-0">
              <UIcon :name="isAdding ? 'i-lucide-user-plus' : 'i-lucide-user-minus'" class="size-5 text-primary" />
            </div>
            <div>
              <h3 class="text-lg font-semibold">
                {{ isAdding ? $t('settings.billingPage.seatsConfirmAddTitle') : $t('settings.billingPage.seatsConfirmRemoveTitle') }}
              </h3>
              <p class="text-sm text-(--ui-text-muted) mt-0.5">
                {{ $t(
                  isAdding ? 'settings.billingPage.seatsConfirmAddDescription' : 'settings.billingPage.seatsConfirmRemoveDescription',
                  { from: seats.total, to: newTotal },
                ) }}
              </p>
            </div>
          </div>

          <div class="rounded-lg bg-(--ui-bg-elevated) border border-(--ui-border) p-4 space-y-2">
            <div class="flex items-center justify-between text-sm">
              <span class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsExtra') }}</span>
              <span>{{ seats.extra }} → {{ draft }}</span>
            </div>
            <div class="flex items-center justify-between text-sm">
              <span class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsTotal') }}</span>
              <span>{{ seats.total }} → {{ newTotal }}</span>
            </div>
            <div class="flex items-center justify-between text-sm">
              <span class="text-(--ui-text-muted)">{{ $t('settings.billingPage.seatsNewCost') }}</span>
              <span class="font-medium">{{ formatPrice(unitPrice * draft) }} {{ isYearly ? $t('settings.billingPage.seatsPerYearShort') : $t('settings.billingPage.seatsPerMonthShort') }}</span>
            </div>
          </div>

          <p class="text-xs text-(--ui-text-muted)">
            {{ isAdding ? $t('settings.billingPage.seatsChargeNote') : $t('settings.billingPage.seatsCreditNote') }}
          </p>

          <div class="flex justify-end gap-2 pt-1">
            <UButton variant="ghost" :disabled="saving" @click="confirmOpen = false">
              {{ $t('common.cancel') }}
            </UButton>
            <UButton
              color="primary"
              :loading="saving"
              :icon="isAdding ? 'i-lucide-credit-card' : 'i-lucide-user-minus'"
              @click="onConfirm"
            >
              {{ isAdding ? $t('settings.billingPage.seatsConfirmAdd') : $t('settings.billingPage.seatsConfirmRemove') }}
            </UButton>
          </div>
        </div>
      </template>
    </UModal>
  </UPageCard>
</template>
