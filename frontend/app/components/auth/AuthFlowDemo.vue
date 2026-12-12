<script setup lang="ts">
// Sample sync log on the sign-in page that plays the e-Factura flow: an invoice is issued, goes to
// SPV and comes back validated, then a supplier invoice arrives. Sample data only, never live.
type Status = 'issued' | 'sent_to_provider' | 'validated' | 'synced'
interface Row { key: number, number: string, partner: string, total: number, incoming: boolean, status: Status, fresh: boolean }

const { t: $t } = useI18n()
const intlLocale = useIntlLocale()

const VISIBLE = 3
const STEP_MS = 1500

const outgoing = [
  { partner: 'Client Demo SRL', total: 2380 },
  { partner: 'Atelier Exemplu SRL', total: 1190 },
  { partner: 'Magazin Exemplu SRL', total: 714 },
  { partner: 'Studio Demo SRL', total: 4165 },
]
const incoming = [
  { partner: 'Furnizor Exemplu SA', total: 6530.15 },
  { partner: 'Energie Demo SA', total: 1248.9 },
  { partner: 'Telecom Exemplu SA', total: 89.25 },
]

let key = 0
let invoiceNo = 411
let supplierNo = 1184

const rows = ref<Row[]>([
  { key: ++key, number: 'STR 0411', partner: 'Magazin Exemplu SRL', total: 714, incoming: false, status: 'validated', fresh: false },
  { key: ++key, number: 'FCT 2026-1183', partner: 'Furnizor Exemplu SA', total: 6530.15, incoming: true, status: 'synced', fresh: false },
  { key: ++key, number: 'STR 0410', partner: 'Client Demo SRL', total: 2380, incoming: false, status: 'validated', fresh: false },
])
const sending = computed(() => rows.value.some(r => r.status === 'sent_to_provider'))

function push(row: Omit<Row, 'key' | 'fresh'>) {
  rows.value = [{ ...row, key: ++key, fresh: true }, ...rows.value.map(r => ({ ...r, fresh: false }))].slice(0, VISIBLE)
}

function setTopStatus(status: Status) {
  const top = rows.value[0]
  if (top) rows.value = [{ ...top, status }, ...rows.value.slice(1)]
}

// One loop: issue, send, validate, pause, receive a supplier invoice, pause.
const script: Array<() => void> = [
  () => {
    const sample = outgoing[invoiceNo % outgoing.length]!
    push({ number: `STR ${String(++invoiceNo).padStart(4, '0')}`, partner: sample.partner, total: sample.total, incoming: false, status: 'issued' })
  },
  () => setTopStatus('sent_to_provider'),
  () => {},
  () => setTopStatus('validated'),
  () => {},
  () => {
    const sample = incoming[supplierNo % incoming.length]!
    push({ number: `FCT 2026-${++supplierNo}`, partner: sample.partner, total: sample.total, incoming: true, status: 'synced' })
  },
  () => {},
  () => {},
]

let step = 0
let timer: ReturnType<typeof setInterval> | null = null

function tick() {
  if (document.hidden) return
  script[step % script.length]!()
  step++
}

onMounted(() => {
  if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) return
  timer = setInterval(tick, STEP_MS)
})
onBeforeUnmount(() => {
  if (timer) clearInterval(timer)
})

const statusColor: Record<Status, 'neutral' | 'warning' | 'success' | 'info'> = {
  issued: 'neutral',
  sent_to_provider: 'warning',
  validated: 'success',
  synced: 'info',
}

function tileClass(row: Row) {
  if (row.status === 'sent_to_provider') return 'bg-warning/10 text-warning'
  if (row.status === 'issued') return 'bg-elevated text-muted'
  return row.incoming ? 'bg-info/10 text-info' : 'bg-success/10 text-success'
}

function tileIcon(row: Row) {
  if (row.status === 'sent_to_provider') return 'i-lucide-loader-circle'
  if (row.status === 'issued') return 'i-lucide-file-text'
  return row.incoming ? 'i-lucide-arrow-down-left' : 'i-lucide-check'
}

function formatMoney(amount: number): string {
  return new Intl.NumberFormat(intlLocale, { style: 'currency', currency: 'RON' }).format(amount)
}
</script>

<template>
  <div class="rounded-xl border border-default bg-default shadow-xl shadow-black/5 dark:shadow-black/40 overflow-hidden" aria-hidden="true">
    <div class="flex items-center justify-between gap-3 px-4 py-3">
      <span class="text-sm font-semibold text-highlighted">{{ $t('efactura.syncLog') }}</span>
      <span class="flex items-center gap-2 text-xs" :class="sending ? 'text-warning' : 'text-success'">
        <span
          class="size-2 rounded-full ring-4 transition-colors duration-300"
          :class="sending ? 'bg-warning ring-warning/20 animate-pulse' : 'bg-success ring-success/20'"
        />
        {{ sending ? $t('documentStatus.sent_to_provider') : $t('efactura.anafStats.operational') }}
      </span>
    </div>

    <TransitionGroup tag="div" name="flow" class="relative">
      <div
        v-for="row in rows"
        :key="row.key"
        class="flex items-center gap-3 border-t border-default px-4 py-2.5 transition-colors duration-700"
        :class="row.fresh ? 'bg-primary/5' : 'bg-default'"
      >
        <div class="size-7 shrink-0 rounded-md flex items-center justify-center transition-colors duration-300" :class="tileClass(row)">
          <UIcon :name="tileIcon(row)" class="size-3.5" :class="row.status === 'sent_to_provider' ? 'animate-spin' : ''" />
        </div>
        <div class="flex-1 min-w-0">
          <div class="flex items-center gap-2">
            <span class="text-sm font-semibold text-highlighted">{{ row.number }}</span>
            <Transition name="badge" mode="out-in">
              <UBadge :key="row.status" :color="statusColor[row.status]" variant="subtle" size="sm" class="rounded-full">
                {{ $t(`documentStatus.${row.status}`) }}
              </UBadge>
            </Transition>
          </div>
          <div class="text-xs text-muted truncate">{{ row.partner }}</div>
        </div>
        <div class="shrink-0 text-sm font-semibold text-highlighted tabular-nums">{{ formatMoney(row.total) }}</div>
      </div>
    </TransitionGroup>
  </div>
</template>

<style scoped>
.flow-move,
.flow-enter-active {
  transition: transform 0.5s cubic-bezier(0.2, 0.8, 0.2, 1), opacity 0.5s ease;
}
.flow-leave-active {
  transition: opacity 0.3s ease;
  position: absolute;
  inset-inline: 0;
}
.flow-enter-from {
  opacity: 0;
  transform: translateY(-12px);
}
.flow-leave-to {
  opacity: 0;
}
.badge-enter-active,
.badge-leave-active {
  transition: opacity 0.2s ease, transform 0.2s ease;
}
.badge-enter-from {
  opacity: 0;
  transform: scale(0.92);
}
.badge-leave-to {
  opacity: 0;
}
</style>
