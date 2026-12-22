<template>
  <div class="flex min-h-screen flex-col bg-muted">
    <!-- Loading -->
    <div v-if="loading" class="flex flex-1 flex-col items-center justify-center gap-4 py-16">
      <UIcon name="i-lucide-loader-2" class="size-8 animate-spin text-primary" />
      <p class="text-sm text-muted">{{ $t('common.loading') }}</p>
    </div>

    <!-- Invalid or expired link -->
    <div v-else-if="error || !invoice" class="flex flex-1 items-center justify-center p-6">
      <div class="flex max-w-md flex-col items-center gap-3 rounded-lg border border-default bg-default p-8 text-center">
        <span class="flex size-12 items-center justify-center rounded-full bg-elevated text-muted">
          <UIcon name="i-lucide-unlink" class="size-6" />
        </span>
        <h1 class="text-lg font-semibold text-highlighted">{{ $t('share.invalidTitle') }}</h1>
        <p class="text-sm text-muted">{{ $t('share.invalidDescription') }}</p>
      </div>
    </div>

    <template v-else>
      <header class="flex h-14 shrink-0 items-center justify-between gap-3 border-b border-default bg-default px-4 sm:px-8">
        <div class="flex min-w-0 items-center gap-2.5">
          <span class="flex size-8 shrink-0 items-center justify-center rounded-lg bg-primary/10 text-xs font-bold text-primary">
            {{ initials }}
          </span>
          <span class="truncate font-semibold text-highlighted">{{ invoice.companyName || invoice.senderName }}</span>
        </div>
        <span class="flex shrink-0 items-center gap-1.5 text-xs text-muted">
          <UIcon name="i-lucide-lock" class="size-3.5" />
          <span class="sm:hidden">{{ $t('share.secureLink') }}</span>
          <span class="hidden sm:inline">{{ $t('share.secureLinkUntil', { date: formatDate(invoice.expiresAt) }) }}</span>
        </span>
      </header>

      <main
        class="mx-auto grid w-full max-w-6xl flex-1 grid-cols-1 items-start gap-4 p-4 sm:gap-7 sm:p-8 lg:grid-cols-[minmax(0,1fr)_380px]"
      >
        <!-- Summary and payment -->
        <aside class="flex flex-col gap-4 rounded-lg border border-default bg-default p-5 lg:sticky lg:top-6 lg:order-2">
          <div>
            <p class="text-xs font-semibold uppercase tracking-wide text-muted">{{ $t('share.invoice') }}</p>
            <p class="font-mono text-lg font-bold text-highlighted">{{ invoice.invoiceNumber }}</p>
          </div>

          <!-- Paid -->
          <div
            v-if="paid"
            class="flex flex-col items-center gap-2 rounded-lg border border-success/30 bg-success/10 px-4 py-5 text-center"
          >
            <span class="flex size-11 items-center justify-center rounded-full bg-success text-inverted">
              <UIcon name="i-lucide-check" class="size-5" />
            </span>
            <p class="text-base font-semibold text-highlighted">{{ $t('share.paidTitle') }}</p>
            <p class="text-sm tabular-nums text-default">
              {{ $t('share.paidOn', { amount: money(invoice.total), currency: invoice.currency, date: formatDate(invoice.paidAt) }) }}
            </p>
            <p v-if="invoice.successMessage" class="text-sm text-muted">{{ invoice.successMessage }}</p>
          </div>

          <template v-else>
            <div>
              <div class="flex flex-wrap items-center justify-between gap-2">
                <span class="text-xs font-semibold uppercase tracking-wide text-muted">
                  {{ partlyPaid ? $t('share.remaining') : $t('share.toPay') }}
                </span>
                <UBadge v-if="partlyPaid" color="warning" variant="subtle">{{ $t('share.partlyPaid') }}</UBadge>
                <UBadge v-else-if="dueBadge" :color="dueBadge.color" variant="subtle" :icon="dueBadge.icon">
                  {{ dueBadge.label }}
                </UBadge>
              </div>
              <p class="mt-0.5 text-3xl font-extrabold tracking-tight tabular-nums text-highlighted">
                {{ money(invoice.amountDue) }}
                <span class="text-base font-semibold text-muted">{{ invoice.currency }}</span>
              </p>
              <template v-if="partlyPaid">
                <div
                  class="mt-2 h-1.5 overflow-hidden rounded-full bg-elevated"
                  role="progressbar"
                  :aria-valuenow="paidPercent"
                  aria-valuemin="0"
                  aria-valuemax="100"
                >
                  <div class="h-full bg-success" :style="{ width: paidPercent + '%' }" />
                </div>
                <div class="mt-1.5 flex justify-between gap-2 text-xs tabular-nums text-muted">
                  <span>{{ $t('share.paidSoFar', { amount: money(invoice.amountPaid), currency: invoice.currency }) }}</span>
                  <span>{{ $t('share.ofTotal', { amount: money(invoice.total), currency: invoice.currency }) }}</span>
                </div>
              </template>
            </div>

            <UAlert
              v-if="confirming"
              color="info"
              variant="subtle"
              icon="i-lucide-loader-2"
              :ui="{ icon: 'animate-spin' }"
              :title="$t('share.confirming')"
            />
            <UAlert
              v-else-if="paymentError"
              color="error"
              variant="subtle"
              icon="i-lucide-x-circle"
              :title="$t('share.paymentFailedRetry')"
            />
            <UAlert
              v-else-if="route.query.payment === 'canceled'"
              color="warning"
              variant="subtle"
              icon="i-lucide-alert-triangle"
              :title="$t('share.paymentCanceled')"
            />

            <template v-if="payable">
              <div v-if="invoice.allowPartialPayments" class="flex flex-col gap-2">
                <span class="text-sm font-medium text-default">{{ $t('share.howMuch') }}</span>
                <div class="grid grid-cols-2 gap-2">
                  <UButton
                    block
                    :color="customAmount ? 'neutral' : 'primary'"
                    :variant="customAmount ? 'outline' : 'subtle'"
                    @click="setCustomAmount(false)"
                  >
                    {{ partlyPaid ? $t('share.payRest') : $t('share.payFull') }}
                  </UButton>
                  <UButton
                    block
                    :color="customAmount ? 'primary' : 'neutral'"
                    :variant="customAmount ? 'subtle' : 'outline'"
                    @click="setCustomAmount(true)"
                  >
                    {{ $t('share.payOther') }}
                  </UButton>
                </div>
                <UFormField
                  v-if="customAmount"
                  :error="amountInvalid ? $t('share.amountRange', { min: money('0.01'), max: money(invoice.amountDue), currency: invoice.currency }) : undefined"
                >
                  <UInput
                    v-model="partialAmount"
                    inputmode="decimal"
                    size="lg"
                    class="w-full"
                    :aria-label="$t('share.partialPaymentLabel')"
                    :placeholder="invoice.amountDue"
                    autofocus
                  >
                    <template #trailing>
                      <span class="text-sm font-medium text-muted">{{ invoice.currency }}</span>
                    </template>
                  </UInput>
                  <template v-if="!amountInvalid" #help>
                    {{ $t('share.amountRange', { min: money('0.01'), max: money(invoice.amountDue), currency: invoice.currency }) }}
                  </template>
                </UFormField>
              </div>

              <div class="hidden flex-col gap-2 lg:flex">
                <UButton
                  block
                  size="xl"
                  icon="i-lucide-credit-card"
                  :loading="paymentLoading"
                  :disabled="amountInvalid"
                  @click="onPay"
                >
                  {{ payLabel }}
                </UButton>
                <p class="text-center text-xs text-muted">
                  <UIcon name="i-lucide-lock" class="mr-1 inline-block size-3.5 align-[-2px]" />
                  {{ $t('share.stripeNote') }}
                </p>
              </div>
            </template>
            <UAlert
              v-else-if="!confirming"
              color="neutral"
              variant="subtle"
              icon="i-lucide-info"
              :title="$t('share.noOnlinePayment')"
            />
          </template>

          <dl class="divide-y divide-default border-t border-default text-sm">
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-muted">{{ $t('share.from') }}</dt>
              <dd class="text-right font-medium text-highlighted">
                {{ invoice.senderName }}
                <span class="block text-xs font-normal text-muted">{{ invoice.senderCif }}</span>
              </dd>
            </div>
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-muted">{{ $t('share.to') }}</dt>
              <dd class="text-right font-medium text-highlighted">
                {{ invoice.receiverName }}
                <span class="block text-xs font-normal text-muted">{{ invoice.receiverCif }}</span>
              </dd>
            </div>
            <div class="flex justify-between gap-4 py-2.5">
              <dt class="text-muted">{{ $t('share.issuedOn') }}</dt>
              <dd class="font-medium tabular-nums text-highlighted">{{ formatDate(invoice.issueDate) }}</dd>
            </div>
            <div v-if="invoice.dueDate" class="flex justify-between gap-4 py-2.5">
              <dt class="text-muted">{{ $t('share.dueOn') }}</dt>
              <dd class="font-medium tabular-nums text-highlighted">{{ formatDate(invoice.dueDate) }}</dd>
            </div>
            <div v-if="paid || partlyPaid" class="flex justify-between gap-4 py-2.5">
              <dt class="text-muted">{{ $t('share.total') }}</dt>
              <dd class="font-medium tabular-nums text-highlighted">{{ money(invoice.total) }} {{ invoice.currency }}</dd>
            </div>
          </dl>

          <div v-if="invoice.hasPdf || invoice.hasXml" class="grid gap-2" :class="invoice.hasPdf && invoice.hasXml ? 'grid-cols-2' : 'grid-cols-1'">
            <UButton
              v-if="invoice.hasPdf"
              block
              color="neutral"
              variant="outline"
              icon="i-lucide-download"
              :href="pdfUrl"
              target="_blank"
            >
              {{ $t('share.downloadPdf') }}
            </UButton>
            <UButton
              v-if="invoice.hasXml"
              block
              color="neutral"
              variant="outline"
              icon="i-lucide-file-code"
              :href="xmlUrl"
              target="_blank"
            >
              {{ $t('share.downloadXml') }}
            </UButton>
          </div>
        </aside>

        <!-- Document -->
        <section v-if="invoice.hasPdf" class="overflow-hidden rounded-lg border border-default bg-default lg:order-1">
          <div class="flex h-11 items-center justify-between gap-2 border-b border-default px-3">
            <span class="flex min-w-0 items-center gap-2 text-sm font-medium text-highlighted">
              <UIcon name="i-lucide-file-text" class="size-4 shrink-0 text-muted" />
              <span class="truncate">{{ $t('share.fileName', { number: invoice.invoiceNumber }) }}</span>
            </span>
            <UButton
              color="neutral"
              variant="ghost"
              size="sm"
              icon="i-lucide-external-link"
              :href="pdfUrl"
              target="_blank"
            >
              {{ $t('share.openPdf') }}
            </UButton>
          </div>
          <iframe v-if="frameSrc" :src="frameSrc" :title="$t('share.viewPdf')" class="block h-[60vh] w-full border-0 lg:h-[calc(100vh-11rem)] lg:min-h-160" />
          <div v-else class="flex h-[60vh] items-center justify-center lg:h-[calc(100vh-11rem)] lg:min-h-160">
            <UIcon name="i-lucide-loader-circle" class="size-6 animate-spin text-muted" />
          </div>
        </section>
      </main>

      <footer class="px-4 pt-2 text-center text-xs text-muted" :class="payable ? 'pb-32 lg:pb-7' : 'pb-7'">
        {{ $t('share.poweredBy') }}
      </footer>

      <!-- Pay bar on small screens -->
      <div
        v-if="payable"
        class="fixed inset-x-0 bottom-0 z-10 flex flex-col gap-2 border-t border-default bg-default px-4 pt-3 pb-[max(0.75rem,env(safe-area-inset-bottom))] lg:hidden"
      >
        <UButton
          block
          size="xl"
          icon="i-lucide-credit-card"
          :loading="paymentLoading"
          :disabled="amountInvalid"
          @click="onPay"
        >
          {{ payLabel }}
        </UButton>
        <p class="text-center text-xs text-muted">
          <UIcon name="i-lucide-lock" class="mr-1 inline-block size-3.5 align-[-2px]" />
          {{ $t('share.stripeNote') }}
        </p>
      </div>
    </template>
  </div>
</template>

<script setup lang="ts">
definePageMeta({ layout: false })

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()
const route = useRoute()

const token = computed(() => route.params.token as string)
const loading = ref(true)
const error = ref(false)
const invoice = ref<any>(null)

const apiBase = useApiBase()
const fetchFn = useRequestFetch()
const pdfUrl = computed(() => `${apiBase}/v1/share/${token.value}/pdf`)
const xmlUrl = computed(() => `${apiBase}/v1/share/${token.value}/xml`)

// The API answers with X-Frame-Options, so a frame pointed at it stays empty when the app is on
// another origin. The file is fetched and shown from a blob URL instead.
const frameSrc = ref('')

async function loadPdf() {
  try {
    const res = await fetch(pdfUrl.value)
    if (!res.ok) throw new Error(String(res.status))
    const file = new Blob([await res.arrayBuffer()], { type: 'application/pdf' })
    frameSrc.value = URL.createObjectURL(file)
  }
  catch {
    frameSrc.value = pdfUrl.value
  }
}

onBeforeUnmount(() => {
  if (frameSrc.value.startsWith('blob:')) URL.revokeObjectURL(frameSrc.value)
})

const paymentLoading = ref(false)
const paymentError = ref(false)
const confirming = ref(false)
const customAmount = ref(false)
const partialAmount = ref('')

function setCustomAmount(value: boolean) {
  customAmount.value = value
}

const paid = computed(() => !!invoice.value?.paidAt)
const amountDue = computed(() => Number(invoice.value?.amountDue ?? 0))
const partlyPaid = computed(() => !paid.value && Number(invoice.value?.amountPaid ?? 0) > 0)
const payable = computed(() => !!invoice.value?.paymentEnabled && !paid.value && amountDue.value > 0)

const paidPercent = computed(() => {
  const total = Number(invoice.value?.total ?? 0)
  if (total <= 0) return 0
  return Math.min(100, Math.max(0, Math.round((Number(invoice.value?.amountPaid ?? 0) / total) * 100)))
})

const initials = computed(() => {
  const name = String(invoice.value?.companyName || invoice.value?.senderName || '')
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map(part => part[0]!.toUpperCase()).join('')
})

// A custom amount is sent only when the payer chose one; otherwise the server charges all that is due.
const chosenAmount = computed(() => {
  if (!invoice.value?.allowPartialPayments || !customAmount.value) return null
  return Number(String(partialAmount.value).trim().replace(',', '.'))
})
const amountInvalid = computed(() => {
  if (chosenAmount.value === null) return false
  if (String(partialAmount.value ?? '').trim() === '') return true
  return !(chosenAmount.value >= 0.01 && chosenAmount.value <= amountDue.value)
})
const payLabel = computed(() => $t('share.payAmount', {
  amount: money(chosenAmount.value !== null && !amountInvalid.value ? chosenAmount.value : invoice.value?.amountDue),
  currency: invoice.value?.currency,
}))

const dueBadge = computed<{ label: string, color: 'neutral' | 'warning' | 'error', icon: string } | null>(() => {
  if (!invoice.value?.dueDate) return null
  const due = new Date(`${invoice.value.dueDate}T00:00:00`)
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  const days = Math.round((due.getTime() - today.getTime()) / 86400000)
  if (days < 0) return { label: $t('share.overdueBy', { days: dayCount(-days) }), color: 'error', icon: 'i-lucide-alert-triangle' }
  if (days === 0) return { label: $t('share.dueToday'), color: 'warning', icon: 'i-lucide-clock' }
  return { label: $t('share.dueIn', { days: dayCount(days) }), color: 'neutral', icon: 'i-lucide-clock' }
})

// Romanian puts "de" before the noun from 20 up ("20 de zile", "5 zile").
function dayCount(n: number): string {
  if (n === 1) return $t('share.dayOne')
  const rest = n % 100
  return $t(rest === 0 || rest >= 20 ? 'share.daysMany' : 'share.daysFew', { n })
}

function money(value: string | number | null | undefined): string {
  const n = Number(value ?? 0)
  return new Intl.NumberFormat(intlLocale, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(Number.isFinite(n) ? n : 0)
}

async function onPay() {
  if (amountInvalid.value) return
  paymentLoading.value = true
  paymentError.value = false
  try {
    const body: Record<string, any> = {}
    if (chosenAmount.value !== null) {
      body.amount = chosenAmount.value.toFixed(2)
    }
    const data = await fetchFn<{ url: string }>(`/v1/share/${token.value}/pay`, {
      baseURL: apiBase,
      method: 'POST',
      body,
    })
    if (data.url) {
      window.location.href = data.url
    }
  }
  catch {
    paymentError.value = true
  }
  finally {
    paymentLoading.value = false
  }
}

function formatDate(dateStr: string | null): string {
  if (!dateStr) return '-'
  const d = new Date(dateStr)
  return d.toLocaleDateString(intlLocale, { day: '2-digit', month: '2-digit', year: 'numeric' })
}

async function fetchInvoice() {
  return await fetchFn<any>(`/v1/share/${token.value}`, { baseURL: apiBase })
}

onMounted(async () => {
  try {
    invoice.value = await fetchInvoice()
    if (invoice.value.hasPdf) loadPdf()

    // Back from Stripe: the webhook records the payment a moment later, so poll until the
    // amount due changes or the attempts run out.
    if (route.query.payment === 'success' && Number(invoice.value.amountDue) > 0) {
      const before = Number(invoice.value.amountDue)
      confirming.value = true
      let attempts = 0
      const poll = setInterval(async () => {
        attempts++
        try {
          const fresh = await fetchInvoice()
          invoice.value = fresh
          if (Number(fresh.amountDue) < before || attempts >= 5) {
            clearInterval(poll)
            confirming.value = false
          }
        }
        catch {
          clearInterval(poll)
          confirming.value = false
        }
      }, 2000)
    }
  }
  catch {
    error.value = true
  }
  finally {
    loading.value = false
  }
})
</script>
