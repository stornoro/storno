<template>
  <UDashboardPanel>
    <template #header>
      <UDashboardNavbar :title="$t('products.title')">
        <template #leading>
          <UDashboardSidebarCollapse />
        </template>
      </UDashboardNavbar>
    </template>

    <template #body>
      <div v-if="product" class="mx-auto w-full max-w-6xl space-y-6">
        <!-- Identity and actions -->
        <div class="flex flex-wrap items-center gap-4">
          <UButton icon="i-lucide-arrow-left" variant="ghost" color="neutral" to="/products" :aria-label="$t('products.page.back')" />
          <div
            class="flex size-12 shrink-0 items-center justify-center rounded-lg text-white"
            :class="tileColor ? '' : 'bg-inverted'"
            :style="tileColor ? { backgroundColor: tileColor } : undefined"
            aria-hidden="true"
          >
            <UIcon :name="product.isService ? 'i-lucide-wrench' : 'i-lucide-package'" class="size-6" />
          </div>
          <div class="min-w-0 flex-1 basis-64 space-y-1.5">
            <h1 class="text-2xl font-bold leading-tight text-highlighted break-words">{{ product.name }}</h1>
            <div class="flex flex-wrap items-center gap-2 text-sm text-muted">
              <span v-if="product.code" class="font-mono text-toned">{{ product.code }}</span>
              <UBadge color="neutral" variant="subtle" size="sm">{{ product.isService ? $t('products.isService') : $t('products.isGoods') }}</UBadge>
              <UBadge :color="product.isActive ? 'success' : 'warning'" variant="subtle" size="sm">
                {{ product.isActive ? $t('products.page.active') : $t('products.page.inactive') }}
              </UBadge>
              <UBadge color="info" variant="subtle" size="sm">{{ $t(`products.usageOptions.${product.usage}`, product.usage) }}</UBadge>
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <UButton
              v-if="can(P.PRODUCT_EDIT)"
              icon="i-lucide-pencil"
              color="neutral"
              variant="outline"
              :label="$t('common.edit')"
              :to="`/products?edit=${product.id}`"
            />
            <UButton
              v-if="canInvoiceIt"
              icon="i-lucide-file-plus"
              :label="$t('products.page.newInvoice')"
              :to="`/invoices?create=true&productId=${product.id}`"
            />
            <UDropdownMenu v-if="menuItems.length" :items="menuItems">
              <UButton icon="i-lucide-ellipsis" color="neutral" variant="outline" :aria-label="$t('products.page.more')" />
            </UDropdownMenu>
          </div>
        </div>

        <div class="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]">
          <div class="min-w-0 space-y-6">
            <InsightsSkeleton v-if="canSeeInvoices && insightsLoading" />

            <!-- No invoice line is linked yet: show the line the product will produce -->
            <section v-else-if="insights && !hasLines" class="rounded-lg border border-default bg-default p-6 space-y-4">
              <div class="space-y-1">
                <h2 class="text-xl font-bold text-highlighted">{{ $t('products.page.ready') }}</h2>
                <p class="max-w-xl text-sm text-muted">{{ $t('products.page.readyText') }}</p>
              </div>
              <div class="overflow-x-auto rounded-lg border border-default">
                <table class="w-full min-w-[32rem] text-sm">
                  <thead class="bg-muted text-xs text-muted">
                    <tr>
                      <th scope="col" class="px-3 py-2 text-left font-medium">{{ $t('products.name') }}</th>
                      <th scope="col" class="px-3 py-2 text-left font-medium">{{ $t('products.page.unit') }}</th>
                      <th scope="col" class="px-3 py-2 text-right font-medium">{{ $t('products.page.columns.price') }}</th>
                      <th scope="col" class="px-3 py-2 text-right font-medium">{{ $t('products.page.vat', { rate: vatRateText }) }}</th>
                      <th scope="col" class="px-3 py-2 text-right font-medium">{{ $t('products.page.withVat') }}</th>
                    </tr>
                  </thead>
                  <tbody>
                    <tr>
                      <td class="px-3 py-3 font-medium text-highlighted">{{ product.description || product.name }}</td>
                      <td class="px-3 py-3">{{ product.unitOfMeasure }}</td>
                      <td class="px-3 py-3 text-right">{{ money(product.defaultPrice, product.currency) }}</td>
                      <td class="px-3 py-3 text-right">{{ money(vatAmount, product.currency) }}</td>
                      <td class="px-3 py-3 text-right font-semibold text-highlighted">{{ money(priceWithVat, product.currency) }}</td>
                    </tr>
                  </tbody>
                </table>
              </div>
              <UButton
                v-if="canInvoiceIt"
                icon="i-lucide-file-plus"
                :label="$t('products.page.newInvoice')"
                :to="`/invoices?create=true&productId=${product.id}`"
              />
            </section>

            <template v-else-if="insights && side">
              <!-- Activity: the first thing the page answers -->
              <section class="rounded-lg border border-default bg-default p-6 space-y-5">
                <div class="flex flex-wrap items-center justify-between gap-3">
                  <p class="text-sm text-muted">{{ $t('products.page.period') }}</p>
                  <UTabs v-if="hasBoth" v-model="direction" :items="directionTabs" :content="false" size="xs" />
                </div>

                <div>
                  <p class="text-sm text-muted">{{ isSales ? $t('products.page.netSales') : $t('products.page.netPurchases') }}</p>
                  <p class="mt-1 text-4xl font-bold leading-none tabular-nums text-highlighted break-words">{{ money(side.net, insights.currency) }}</p>
                </div>

                <dl class="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-cols-4">
                  <div>
                    <dt class="text-sm text-muted">{{ $t('products.page.quantity') }}</dt>
                    <dd class="mt-0.5 text-lg font-semibold tabular-nums text-highlighted">{{ quantityText }}</dd>
                  </div>
                  <div>
                    <dt class="text-sm text-muted">{{ isSales ? $t('products.page.clients') : $t('products.page.suppliers') }}</dt>
                    <dd class="mt-0.5 text-lg font-semibold tabular-nums text-highlighted">{{ side.partyCount }}</dd>
                  </div>
                  <div>
                    <dt class="text-sm text-muted">{{ isSales ? $t('products.page.averagePrice') : $t('products.page.averagePricePurchases') }}</dt>
                    <dd class="mt-0.5 text-lg font-semibold tabular-nums text-highlighted">
                      {{ side.averageUnitPrice ? money(side.averageUnitPrice.amount, side.averageUnitPrice.currency) : '-' }}
                    </dd>
                  </div>
                  <div>
                    <dt class="text-sm text-muted">{{ $t('products.page.lastInvoice') }}</dt>
                    <dd class="mt-0.5 text-lg font-semibold tabular-nums text-highlighted">{{ side.lastInvoiceDate ? date(side.lastInvoiceDate) : '-' }}</dd>
                  </div>
                </dl>

                <p v-if="!side.invoiceCount" class="text-sm text-muted">{{ $t('products.page.nothingInPeriod') }}</p>
                <div v-else class="space-y-2">
                  <h2 class="text-sm font-semibold text-highlighted">{{ isSales ? $t('products.page.monthlySales') : $t('products.page.monthlyPurchases') }}</h2>
                  <InsightsChart
                    type="bar"
                    :labels="side.monthly.map(m => monthShort(m.month))"
                    :values="side.monthly.map(m => Number(m.net))"
                    :highlight="side.monthly.length - 1"
                    :format="(v: number) => money(v, insights!.currency)"
                  />
                </div>
                <p class="text-xs text-muted">{{ $t('products.page.linkedOnly') }}</p>
              </section>

              <!-- Who is behind the figure -->
              <section v-if="side.parties.length" class="rounded-lg border border-default bg-default p-6 space-y-4">
                <h2 class="font-semibold text-highlighted">{{ isSales ? $t('products.page.whoBuys') : $t('products.page.whoSells') }}</h2>
                <ul class="space-y-3">
                  <li v-for="party in side.parties" :key="party.id ?? party.name ?? ''" class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-sm">
                    <NuxtLink
                      v-if="party.id"
                      :to="`/${isSales ? 'clients' : 'suppliers'}/${party.id}`"
                      class="min-w-0 flex-1 basis-44 truncate font-medium text-highlighted hover:underline"
                    >{{ party.name || $t('products.page.unnamedParty') }}</NuxtLink>
                    <span v-else class="min-w-0 flex-1 basis-44 truncate font-medium text-highlighted">{{ party.name || $t('products.page.unnamedParty') }}</span>
                    <span class="h-2.5 flex-[2] basis-40 rounded-full bg-elevated" aria-hidden="true">
                      <span class="block h-2.5 rounded-full bg-primary" :style="{ width: barWidth(party.net) }" />
                    </span>
                    <span class="w-40 shrink-0 text-right tabular-nums text-highlighted">
                      {{ money(party.net, insights.currency) }}
                      <span class="text-xs text-muted">&middot; {{ $t('products.page.invoiceCount', party.invoiceCount) }}</span>
                    </span>
                  </li>
                </ul>
                <p v-if="side.otherParties.count" class="text-sm text-muted">
                  {{ $t('products.page.otherParties', { count: side.otherParties.count, amount: money(side.otherParties.net, insights.currency) }, side.otherParties.count) }}
                </p>
              </section>
            </template>

            <!-- The lines that explain the figures -->
            <section v-if="canSeeInvoices && hasLines" class="rounded-lg border border-default bg-default">
              <div class="flex flex-wrap items-center justify-between gap-3 px-6 py-4">
                <h2 class="font-semibold text-highlighted">
                  {{ $t('products.page.lines') }}
                  <span v-if="lines" class="font-normal text-muted">&middot; {{ $t('products.page.documents', lines.documents) }}</span>
                </h2>
                <UInput v-model="search" icon="i-lucide-search" :placeholder="$t('products.page.searchPlaceholder')" class="w-full sm:w-64" />
              </div>
              <UTable
                v-if="lines?.data.length"
                :data="lines.data"
                :columns="lineColumns"
                :loading="linesLoading"
                class="border-t border-default cursor-pointer"
                @select="onLineClick"
              >
                <template #issueDate-cell="{ row }">{{ row.original.issueDate ? date(row.original.issueDate) : '-' }}</template>
                <template #number-cell="{ row }">
                  <span class="font-medium text-primary">{{ row.original.number || '-' }}</span>
                  <UBadge v-if="Number(row.original.lineTotal) < 0" color="warning" variant="subtle" size="sm" class="ml-1.5">{{ $t('products.page.correction') }}</UBadge>
                </template>
                <template #partyName-cell="{ row }">{{ row.original.partyName || '-' }}</template>
                <template #description-cell="{ row }">
                  <span class="block max-w-64 truncate text-muted" :title="row.original.description">{{ row.original.description }}</span>
                </template>
                <template #quantity-cell="{ row }">
                  <span class="tabular-nums">{{ number(row.original.quantity, 2) }} {{ row.original.unit }}</span>
                </template>
                <template #unitPrice-cell="{ row }">
                  <span class="tabular-nums">{{ money(row.original.unitPrice, row.original.currency) }}</span>
                </template>
                <template #lineTotal-cell="{ row }">
                  <span class="font-semibold tabular-nums" :class="Number(row.original.lineTotal) < 0 ? 'text-warning' : 'text-highlighted'">
                    {{ money(row.original.lineTotal, row.original.currency) }}
                  </span>
                </template>
              </UTable>
              <p v-else-if="lines" class="border-t border-default px-6 py-8 text-center text-sm text-muted">{{ $t('products.page.noLines') }}</p>
              <div v-else class="space-y-2 border-t border-default p-6">
                <USkeleton class="h-6 w-full" />
                <USkeleton class="h-6 w-2/3" />
              </div>
              <div v-if="lines && lines.total > linesLimit" class="flex flex-wrap items-center justify-between gap-3 border-t border-default px-6 py-4">
                <span class="text-sm text-muted">{{ $t('common.showing') }} {{ lines.data.length }} {{ $t('common.of') }} {{ lines.total }}</span>
                <UPagination v-model:page="linesPage" :total="lines.total" :items-per-page="linesLimit" />
              </div>
            </section>
          </div>

          <aside class="space-y-6">
            <!-- What the product puts on the next document -->
            <section class="rounded-lg border border-default bg-default p-5 space-y-3">
              <h2 class="text-sm font-semibold text-highlighted">{{ $t('products.page.nextDocument') }}</h2>
              <p class="flex flex-wrap items-baseline gap-x-1.5 tabular-nums">
                <span class="text-3xl font-bold text-highlighted">{{ money(product.defaultPrice, product.currency) }}</span>
                <span class="text-sm text-muted">/ {{ product.unitOfMeasure }}</span>
              </p>
              <dl class="space-y-2 border-t border-default pt-3 text-sm tabular-nums">
                <div class="flex justify-between gap-3">
                  <dt class="text-muted">{{ $t('products.page.vat', { rate: vatRateText }) }} &middot; {{ product.vatCategoryCode }}</dt>
                  <dd>{{ money(vatAmount, product.currency) }}</dd>
                </div>
                <div v-if="Number(product.sgrAmount) > 0" class="flex justify-between gap-3">
                  <dt class="text-muted">{{ $t('products.page.sgr') }}</dt>
                  <dd>{{ money(product.sgrAmount, 'RON') }}</dd>
                </div>
                <div class="flex justify-between gap-3 font-semibold text-highlighted">
                  <dt>{{ $t('products.page.withVat') }}</dt>
                  <dd>{{ money(priceWithVat, product.currency) }}</dd>
                </div>
              </dl>
              <p class="text-xs text-muted">{{ priceNote }}</p>
            </section>

            <section v-if="usage" class="rounded-lg border border-default bg-default p-5 space-y-2">
              <h2 class="text-sm font-semibold text-highlighted">{{ $t('products.page.usedIn') }}</h2>
              <dl class="divide-y divide-default text-sm">
                <div v-for="row in usageRows" :key="row.label" class="flex justify-between gap-3 py-2.5">
                  <dt>{{ row.label }}</dt>
                  <dd class="font-semibold tabular-nums text-highlighted">{{ row.count }}</dd>
                </div>
              </dl>
            </section>

            <!-- The invoice line texts grouped under this product -->
            <section v-if="aliases.length > 1" class="rounded-lg border border-default bg-default p-5 space-y-3">
              <div>
                <h2 class="text-sm font-semibold text-highlighted">{{ $t('products.page.aliases.title') }}</h2>
                <p class="mt-1 text-xs text-muted">{{ $t('products.page.aliases.hint') }}</p>
              </div>
              <ul class="divide-y divide-default text-sm">
                <li v-for="alias in aliases" :key="alias.id" class="flex items-start justify-between gap-3 py-2.5">
                  <div class="min-w-0">
                    <p class="break-words">{{ alias.name }}</p>
                    <p class="text-xs text-muted tabular-nums">
                      {{ $t('products.page.aliases.lines', { count: alias.lineCount }, alias.lineCount) }} &middot; {{ $t('products.page.aliases.lastSeen', { date: date(alias.lastSeenAt) }) }}
                    </p>
                  </div>
                  <UButton
                    v-if="canEdit"
                    size="xs"
                    variant="ghost"
                    color="neutral"
                    icon="i-lucide-split"
                    :label="$t('products.page.aliases.split')"
                    @click="askSplit(alias)"
                  />
                </li>
              </ul>
            </section>

            <section class="rounded-lg border border-default bg-default p-5 space-y-3">
              <h2 class="text-sm font-semibold text-highlighted">{{ $t('products.page.sheet') }}</h2>
              <dl class="grid grid-cols-[6.5rem_minmax(0,1fr)] gap-x-3 gap-y-2.5 text-sm">
                <template v-if="product.category">
                  <dt class="text-muted">{{ $t('products.category') }}</dt>
                  <dd class="flex items-center gap-1.5">
                    <span v-if="product.category.color" class="size-2.5 shrink-0 rounded-sm" :style="{ backgroundColor: product.category.color }" aria-hidden="true" />
                    {{ product.category.name }}
                  </dd>
                </template>
                <dt class="text-muted">{{ $t('products.page.unit') }}</dt>
                <dd>{{ product.unitOfMeasure }}</dd>
                <template v-if="product.ncCode">
                  <dt class="text-muted">{{ $t('products.ncCode') }}</dt>
                  <dd class="font-mono">{{ product.ncCode }}</dd>
                </template>
                <template v-if="product.cpvCode">
                  <dt class="text-muted">{{ $t('products.cpvCode') }}</dt>
                  <dd class="font-mono">{{ product.cpvCode }}</dd>
                </template>
                <template v-if="product.description">
                  <dt class="text-muted">{{ $t('products.description2') }}</dt>
                  <dd class="whitespace-pre-wrap break-words">{{ product.description }}</dd>
                </template>
                <dt class="text-muted">{{ $t('common.source') }}</dt>
                <dd>
                  {{ $t(`common.sources.${product.source}`, product.source) }}
                  <template v-if="product.lastSyncedAt"> &middot; {{ date(product.lastSyncedAt) }}</template>
                </dd>
              </dl>
            </section>
          </aside>
        </div>
      </div>

      <UEmpty
        v-else-if="loadFailed"
        icon="i-lucide-package-x"
        :title="$t('products.loadError')"
        :actions="[{ label: $t('products.page.back'), to: '/products', icon: 'i-lucide-arrow-left' }]"
        class="py-20"
      />

      <div v-else class="mx-auto w-full max-w-6xl space-y-6">
        <USkeleton class="h-12 w-80" />
        <USkeleton class="h-64 w-full" />
      </div>

      <UModal v-model:open="splitOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('products.page.aliases.confirmTitle') }}</h3>
        </template>
        <template #body>
          <p v-if="splitTarget" class="text-sm">{{ $t('products.page.aliases.confirmText', { name: splitTarget.name }) }}</p>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton variant="ghost" :label="$t('common.cancel')" @click="splitOpen = false" />
            <UButton :label="$t('products.page.aliases.confirm')" :loading="splitting" @click="confirmSplit" />
          </div>
        </template>
      </UModal>

      <UModal v-model:open="deleteOpen">
        <template #header>
          <h3 class="text-lg font-semibold">{{ $t('products.deleteConfirm') }}</h3>
        </template>
        <template #body>
          <div v-if="product" class="space-y-3">
            <p class="text-sm">{{ $t('products.deleteWarning', { name: product.name }) }}</p>
            <p class="text-sm text-muted">{{ usage?.total ? $t('products.deleteImpact') : $t('products.notUsedAnywhere') }}</p>
          </div>
        </template>
        <template #footer>
          <div class="flex justify-end gap-2">
            <UButton variant="ghost" :label="$t('common.cancel')" @click="deleteOpen = false" />
            <UButton color="error" :label="$t('common.delete')" :loading="deleting" @click="confirmDelete" />
          </div>
        </template>
      </UModal>
    </template>
  </UDashboardPanel>
</template>

<script setup lang="ts">
import type { Product } from '~/types'
import type { ProductAlias } from '~/stores/products'
import type { ProductInsights, ProductLinesPage } from '~/composables/useInsights'

definePageMeta({ middleware: 'auth' })

const { t: $t } = useI18n()
const route = useRoute()
const toast = useToast()
const { can } = usePermissions()
const store = useProductStore()
const api = useInsights()
const { money, number, date, monthShort } = useInsightsFormat()

const id = String(route.params.uuid)
const product = ref<Product | null>(null)
const loadFailed = ref(false)
const usage = ref<{ invoices: number, proformaInvoices: number, recurringInvoices: number, total: number } | null>(null)

// The figures come from invoices, so they need the right to see invoices.
const canSeeInvoices = computed(() => can(P.INVOICE_VIEW))
const { data: insights, loading: insightsLoading, load: loadInsights } = useInsightsResource<ProductInsights>(() => api.product(id))

const direction = ref<'outgoing' | 'incoming'>('outgoing')
const isSales = computed(() => direction.value === 'outgoing')
const side = computed(() => insights.value ? (isSales.value ? insights.value.sales : insights.value.purchases) : null)
const hasBoth = computed(() => !!insights.value && insights.value.sales.allTimeInvoiceCount > 0 && insights.value.purchases.allTimeInvoiceCount > 0)
const hasLines = computed(() => !!insights.value && insights.value.sales.allTimeInvoiceCount + insights.value.purchases.allTimeInvoiceCount > 0)

const directionTabs = computed(() => [
  { label: $t('products.page.sales'), value: 'outgoing' },
  { label: $t('products.page.purchases'), value: 'incoming' },
])

useHead({ title: computed(() => product.value?.name ?? $t('products.title')) })

// ── Header ───────────────────────────────────────────────────────────
const tileColor = computed(() => product.value?.color || product.value?.category?.color || null)

const canInvoiceIt = computed(() =>
  !!product.value?.isActive && ['sales', 'both'].includes(product.value.usage) && can(P.INVOICE_CREATE))

const canEdit = computed(() => can(P.PRODUCT_EDIT))
const aliases = ref<ProductAlias[]>([])
const splitOpen = ref(false)
const splitTarget = ref<ProductAlias | null>(null)
const splitting = ref(false)

function askSplit(alias: ProductAlias) {
  splitTarget.value = alias
  splitOpen.value = true
}

async function confirmSplit() {
  if (!splitTarget.value) return
  splitting.value = true
  const created = await store.splitAlias(id, splitTarget.value.id)
  splitting.value = false
  if (!created) {
    toast.add({ title: $t('products.page.aliases.failed'), description: store.error ?? undefined, color: 'error' })
    return
  }
  splitOpen.value = false
  toast.add({ title: $t('products.page.aliases.done'), color: 'success' })
  await navigateTo(`/products/${created.id}`)
}

const deleteOpen = ref(false)
const deleting = ref(false)

const menuItems = computed(() => {
  const items = []
  if (product.value && can(P.PRODUCT_EDIT)) {
    items.push({
      label: product.value.isActive ? $t('products.page.deactivate') : $t('products.page.activate'),
      icon: product.value.isActive ? 'i-lucide-archive' : 'i-lucide-archive-restore',
      onSelect: toggleActive,
    })
  }
  if (can(P.PRODUCT_DELETE)) {
    items.push({ label: $t('common.delete'), icon: 'i-lucide-trash-2', color: 'error' as const, onSelect: () => { deleteOpen.value = true } })
  }
  return items
})

async function toggleActive() {
  if (!product.value) return
  const next = !product.value.isActive
  if (await store.updateProduct(id, { isActive: next })) {
    product.value = { ...product.value, isActive: next }
    toast.add({ title: next ? $t('products.page.activated') : $t('products.page.deactivated'), color: 'success' })
  }
  else {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
  }
}

async function confirmDelete() {
  deleting.value = true
  const ok = await store.deleteProduct(id)
  deleting.value = false
  if (ok) {
    toast.add({ title: $t('products.deleteSuccess'), color: 'success' })
    navigateTo('/products')
  }
  else {
    toast.add({ title: store.error || $t('common.error'), color: 'error' })
  }
}

// ── Catalogue price ──────────────────────────────────────────────────
const vatRateText = computed(() => number(Number(product.value?.vatRate ?? 0), 2))
const vatAmount = computed(() => Number(product.value?.defaultPrice ?? 0) * Number(product.value?.vatRate ?? 0) / 100)
const priceWithVat = computed(() => Number(product.value?.defaultPrice ?? 0) + vatAmount.value)

const priceNote = computed(() => {
  const average = insights.value?.sales.averageUnitPrice
  if (!product.value || !average || average.currency !== product.value.currency) return $t('products.page.catalogPrice')
  if (Number(average.amount) === Number(product.value.defaultPrice)) return `${$t('products.page.catalogPrice')} ${$t('products.page.sameAsAverage')}`
  return `${$t('products.page.catalogPrice')} ${$t('products.page.averageIs', { price: money(average.amount, average.currency) })}`
})

// ── Activity ─────────────────────────────────────────────────────────
const quantityText = computed(() => {
  const list = side.value?.quantities ?? []
  const first = list[0]
  if (!first) return '-'
  const text = `${number(first.quantity, 2)} ${first.unit}`
  return list.length > 1 ? `${text} ${$t('products.page.moreUnits', { count: list.length - 1 })}` : text
})

function barWidth(net: string) {
  const top = Number(side.value?.parties[0]?.net ?? 0)
  return top > 0 ? `${Math.max(0, Math.round(Number(net) / top * 100))}%` : '0%'
}

const usageRows = computed(() => usage.value
  ? [
      { label: $t('products.page.usedInvoices'), count: usage.value.invoices },
      { label: $t('products.page.usedRecurring'), count: usage.value.recurringInvoices },
      { label: $t('products.page.usedProformas'), count: usage.value.proformaInvoices },
    ]
  : [])

// ── Invoice lines ────────────────────────────────────────────────────
const lines = ref<ProductLinesPage | null>(null)
const linesLoading = ref(false)
const linesPage = ref(1)
const linesLimit = 10
const search = ref('')
const debouncedSearch = refDebounced(search, 300)

const lineColumns = computed(() => [
  { accessorKey: 'issueDate', header: $t('products.page.columns.date') },
  { accessorKey: 'number', header: $t('products.page.columns.document') },
  { accessorKey: 'partyName', header: hasBoth.value ? $t('products.page.columns.party') : (isSales.value ? $t('products.page.columns.client') : $t('products.page.columns.supplier')) },
  { accessorKey: 'description', header: $t('products.page.columns.description') },
  { accessorKey: 'quantity', header: $t('products.page.columns.quantity') },
  { accessorKey: 'unitPrice', header: $t('products.page.columns.price') },
  { accessorKey: 'lineTotal', header: $t('products.page.columns.net') },
])

let linesTicket = 0
async function loadLines() {
  if (!canSeeInvoices.value) return
  const mine = ++linesTicket
  linesLoading.value = true
  try {
    const result = await api.productLines(id, {
      page: linesPage.value,
      limit: linesLimit,
      // With both directions present the table follows the switch above it.
      ...(hasBoth.value ? { direction: direction.value } : {}),
      ...(debouncedSearch.value.trim() ? { search: debouncedSearch.value.trim() } : {}),
    })
    if (mine === linesTicket) lines.value = result
  }
  catch {
    if (mine === linesTicket) lines.value = { data: [], total: 0, documents: 0, page: 1, limit: linesLimit }
  }
  finally {
    if (mine === linesTicket) linesLoading.value = false
  }
}

function onLineClick(_e: Event, row: any) {
  navigateTo(`/invoices/${row.original.invoiceId}`)
}

watch(linesPage, loadLines)
watch([direction, debouncedSearch], () => {
  if (linesPage.value === 1) loadLines()
  else linesPage.value = 1
})

onMounted(async () => {
  const { get } = useApi()
  try {
    product.value = await get<Product>(`/v1/products/${id}`)
  }
  catch {
    loadFailed.value = true
    return
  }

  get<typeof usage.value>(`/v1/products/${id}/usage`).then((u) => { usage.value = u }).catch(() => {})
  store.fetchAliases(id).then((list) => { aliases.value = list })

  if (!canSeeInvoices.value) {
    insightsLoading.value = false
    return
  }
  await loadInsights()
  // Open on the direction the product is really used in.
  if (insights.value && insights.value.purchases.allTimeInvoiceCount > insights.value.sales.allTimeInvoiceCount) {
    direction.value = 'incoming'
  }
  else {
    loadLines()
  }
})
</script>
