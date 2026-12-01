<script setup lang="ts">
import { useElementSize } from '@vueuse/core'
import type { VsNormalReport } from '~/composables/useInsights'

const props = defineProps<{
  type: 'supplier' | 'client'
  /** YYYY-MM. Without it the card carries its own month stepper. */
  month?: string
}>()

const { t: $t } = useI18n()
const insights = useInsights()
const { signedPercent, percent, monthLong } = useInsightsFormat()
const intlLocale = useIntlLocale()
const NuxtLink = resolveComponent('NuxtLink')

// Whole amounts: the card compares sizes, and cents only crowd the boxes.
const money = (value: string | number, currency: string) =>
  new Intl.NumberFormat(intlLocale, { style: 'currency', currency, maximumFractionDigits: 0 }).format(Number(value))
const signedMoney = (value: number, currency: string) =>
  new Intl.NumberFormat(intlLocale, { style: 'currency', currency, maximumFractionDigits: 0, signDisplay: 'exceptZero' }).format(value)

const pad = (n: number) => String(n).padStart(2, '0')
const today = new Date()
const currentMonth = `${today.getFullYear()}-${pad(today.getMonth() + 1)}`

const ownMonth = ref(currentMonth)
const month = computed(() => props.month ?? ownMonth.value)

function shift(delta: number) {
  const [year, m] = ownMonth.value.split('-').map(Number)
  const d = new Date(year ?? today.getFullYear(), (m ?? 1) - 1 + delta, 1)
  ownMonth.value = `${d.getFullYear()}-${pad(d.getMonth() + 1)}`
}

const { data, loading, load } = useInsightsResource<VsNormalReport>(() => insights.vsNormal(props.type, month.value))
watch([() => props.type, month], load, { immediate: true })

// For suppliers a rise is money going out, so it reads as bad. For clients it is the other way round.
const riseIsGood = computed(() => props.type === 'client')

type Tone = 'good' | 'bad' | 'usual' | 'new' | 'rest'

function toneOf(change: number | null, isNew: boolean): { tone: Tone, strength: number } {
  if (isNew || change === null) return { tone: 'new', strength: 0 }
  const size = Math.abs(change)
  if (size < 15) return { tone: 'usual', strength: 0 }
  const strength = size < 50 ? 28 : size < 100 ? 50 : 72
  return { tone: (change > 0) === riseIsGood.value ? 'good' : 'bad', strength }
}

function fill(tone: Tone, strength: number): string {
  if (tone === 'good') return `color-mix(in oklab, var(--ui-success) ${strength}%, var(--ui-bg))`
  if (tone === 'bad') return `color-mix(in oklab, var(--ui-error) ${strength}%, var(--ui-bg))`
  if (tone === 'new') return 'color-mix(in oklab, var(--ui-primary) 22%, var(--ui-bg))'
  return 'var(--ui-bg-elevated)'
}

const partyName = (name: string) => name || $t('insights.vsNormal.noName')
const partyLink = (id: string | null) => id ? `/${props.type === 'client' ? 'clients' : 'suppliers'}/${id}` : undefined

interface Box {
  key: string
  name: string
  value: number
  amount: string
  change: string
  detail: string
  to?: string
  background: string
  x: number
  y: number
  w: number
  h: number
}

const MAX_BOXES = 14

const boxInputs = computed(() => {
  const report = data.value
  if (!report) return []
  const shown = report.parties.slice(0, MAX_BOXES)
  const hidden = report.parties.slice(MAX_BOXES).reduce((sum, p) => sum + Number(p.net), 0) + Number(report.othersNet)
  const rows = shown.map((p) => {
    const { tone, strength } = toneOf(p.changePercent, p.isNew)
    const name = partyName(p.name)
    const net = money(p.net, report.currency)
    return {
      key: p.id ?? 'no-partner',
      name,
      value: Number(p.net),
      amount: net,
      change: p.isNew || p.changePercent === null ? $t('insights.vsNormal.newPartner') : signedPercent(p.changePercent),
      detail: p.isNew || p.normal === null || p.changePercent === null
        ? $t('insights.vsNormal.detailNew', { name, net, months: report.windowMonths })
        : $t('insights.vsNormal.detail', {
            name,
            net,
            change: signedPercent(p.changePercent),
            normal: money(p.normal, report.currency),
            seen: p.monthsSeen,
            months: report.windowMonths,
          }),
      to: partyLink(p.id),
      background: fill(tone, strength),
    }
  })
  if (hidden > 0) {
    rows.push({
      key: 'others',
      name: $t('insights.vsNormal.others'),
      value: hidden,
      amount: money(hidden, report.currency),
      change: '',
      detail: `${$t('insights.vsNormal.others')}: ${money(hidden, report.currency)}`,
      to: undefined,
      background: fill('rest', 0),
    })
  }
  return rows.filter(r => r.value > 0).sort((a, b) => b.value - a.value)
})

const map = ref<HTMLElement | null>(null)
const { width, height } = useElementSize(map)

/**
 * Squarified treemap: fills the box row by row along its shorter side and
 * closes a row when one more item would make its boxes less square.
 */
function squarify<T extends { value: number }>(items: T[], boxW: number, boxH: number) {
  const total = items.reduce((sum, i) => sum + i.value, 0)
  if (total <= 0 || boxW <= 0 || boxH <= 0) return []
  const scale = (boxW * boxH) / total
  const rect = { x: 0, y: 0, w: boxW, h: boxH }
  const placed: (T & { x: number, y: number, w: number, h: number })[] = []
  let row: { item: T, area: number }[] = []

  const worst = (cells: { area: number }[], side: number) => {
    const sum = cells.reduce((s, c) => s + c.area, 0)
    const max = Math.max(...cells.map(c => c.area))
    const min = Math.min(...cells.map(c => c.area))
    return Math.max((side * side * max) / (sum * sum), (sum * sum) / (side * side * min))
  }

  const flush = () => {
    const sum = row.reduce((s, c) => s + c.area, 0)
    if (rect.w >= rect.h) {
      const colW = sum / rect.h
      let y = rect.y
      for (const cell of row) {
        const h = cell.area / colW
        placed.push({ ...cell.item, x: rect.x, y, w: colW, h })
        y += h
      }
      rect.x += colW
      rect.w -= colW
    }
    else {
      const rowH = sum / rect.w
      let x = rect.x
      for (const cell of row) {
        const w = cell.area / rowH
        placed.push({ ...cell.item, x, y: rect.y, w, h: rowH })
        x += w
      }
      rect.y += rowH
      rect.h -= rowH
    }
    row = []
  }

  for (const item of items) {
    const cell = { item, area: item.value * scale }
    const side = Math.min(rect.w, rect.h)
    if (row.length && worst([...row, cell], side) > worst(row, side)) flush()
    row.push(cell)
  }
  if (row.length) flush()
  return placed
}

const boxes = computed<Box[]>(() => squarify(boxInputs.value, width.value, height.value))

const hovered = ref<string | null>(null)
const hoveredDetail = computed(() => boxes.value.find(b => b.key === hovered.value)?.detail ?? null)

// Largest moves in money, partners that stopped invoicing included.
const changes = computed(() => {
  const report = data.value
  if (!report) return []
  const rows = [
    ...report.parties
      .filter(p => p.difference !== null && !p.isNew)
      .map(p => ({
        key: p.id ?? 'no-partner',
        name: partyName(p.name),
        to: partyLink(p.id),
        difference: Number(p.difference),
        note: p.changePercent === null ? '' : signedPercent(p.changePercent),
      })),
    ...report.missing.map(m => ({
      key: `missing-${m.id ?? 'no-partner'}`,
      name: partyName(m.name),
      to: partyLink(m.id),
      difference: -Number(m.normal),
      note: $t('insights.vsNormal.nothingThisMonth'),
    })),
  ]
    .filter(r => Math.abs(r.difference) >= 1)
    .sort((a, b) => Math.abs(b.difference) - Math.abs(a.difference))
    .slice(0, 6)
  const max = Math.max(...rows.map(r => Math.abs(r.difference)), 1)
  return rows.map(r => ({
    ...r,
    amount: signedMoney(r.difference, report.currency),
    width: Math.max(3, (Math.abs(r.difference) / max) * 100),
    good: (r.difference > 0) === riseIsGood.value,
  }))
})

const takeaway = computed(() => {
  const report = data.value
  if (!report) return ''
  const values = {
    total: money(report.total.net, report.currency),
    month: monthLong(report.month),
    normal: report.total.normal === null ? '' : money(report.total.normal, report.currency),
    percent: report.total.changePercent === null ? '' : percent(Math.abs(report.total.changePercent)),
  }
  if (report.total.normal === null || report.total.changePercent === null) return $t('insights.vsNormal.noNormal', values)
  if (Math.abs(report.total.changePercent) < 1) return $t('insights.vsNormal.same', values)
  return $t(report.total.changePercent > 0 ? 'insights.vsNormal.above' : 'insights.vsNormal.below', values)
})

const legend = computed(() => {
  const less: Tone = riseIsGood.value ? 'bad' : 'good'
  const more: Tone = riseIsGood.value ? 'good' : 'bad'
  return [
    { label: `${$t('insights.vsNormal.less')} −50%`, color: fill(less, 50) },
    { label: '−15%', color: fill(less, 28) },
    { label: $t('insights.vsNormal.usual'), color: fill('usual', 0) },
    { label: '+15%', color: fill(more, 28) },
    { label: '+50%', color: fill(more, 50) },
    { label: `+100% ${$t('insights.vsNormal.more')}`, color: fill(more, 72) },
    { label: $t('insights.vsNormal.newPartner'), color: fill('new', 0) },
  ]
})

const isEmpty = computed(() => !!data.value && data.value.parties.length === 0 && data.value.missing.length === 0)
</script>

<template>
  <UCard v-if="loading || data">
    <div class="flex flex-wrap items-start justify-between gap-3">
      <div class="min-w-0">
        <p class="text-xs font-medium uppercase tracking-wide text-(--ui-text-muted)">
          {{ $t(type === 'client' ? 'insights.vsNormal.titleClient' : 'insights.vsNormal.titleSupplier') }}
        </p>
        <USkeleton v-if="loading && !data" class="mt-2 h-5 w-80 max-w-full" />
        <p v-else class="mt-1 text-base font-semibold text-(--ui-text-highlighted)">{{ takeaway }}</p>
      </div>
      <div v-if="!props.month" class="flex shrink-0 items-center gap-1">
        <UButton
          icon="i-lucide-chevron-left"
          variant="outline"
          color="neutral"
          size="xs"
          :aria-label="$t('insights.vsNormal.previousMonth')"
          @click="shift(-1)"
        />
        <span class="min-w-32 text-center text-sm font-medium capitalize">{{ monthLong(month) }}</span>
        <UButton
          icon="i-lucide-chevron-right"
          variant="outline"
          color="neutral"
          size="xs"
          :disabled="month >= currentMonth"
          :aria-label="$t('insights.vsNormal.nextMonth')"
          @click="shift(1)"
        />
      </div>
    </div>

    <USkeleton v-if="loading && !data" class="mt-4 h-72 w-full" />
    <p v-else-if="isEmpty" class="mt-4 text-sm text-(--ui-text-muted)">
      {{ $t('insights.vsNormal.empty', { month: monthLong(month) }) }}
    </p>

    <div v-else-if="data" class="mt-4 grid grid-cols-1 gap-6 lg:grid-cols-5">
      <div class="min-w-0 lg:col-span-3">
        <div ref="map" class="relative h-72 w-full" @mouseleave="hovered = null">
          <component
            :is="box.to ? NuxtLink : 'div'"
            v-for="box in boxes"
            :key="box.key"
            :to="box.to"
            class="absolute block overflow-hidden rounded-[5px] p-px transition-opacity"
            :class="hovered && hovered !== box.key ? 'opacity-60' : ''"
            :style="{ left: `${box.x}px`, top: `${box.y}px`, width: `${box.w}px`, height: `${box.h}px` }"
            :aria-label="box.detail"
            @mouseenter="hovered = box.key"
            @focus="hovered = box.key"
            @blur="hovered = null"
          >
            <span class="flex h-full w-full flex-col justify-between rounded-[4px] px-2 py-1.5" :style="{ backgroundColor: box.background }">
              <template v-if="box.w > 64 && box.h > 26">
                <span class="truncate text-xs font-medium text-(--ui-text-highlighted)">{{ box.name }}</span>
                <span v-if="box.h > 46" class="flex items-baseline justify-between gap-2 text-xs tabular-nums text-(--ui-text)">
                  <span class="truncate">{{ box.amount }}</span>
                  <span v-if="box.w > 130" class="shrink-0 font-medium">{{ box.change }}</span>
                </span>
              </template>
            </span>
          </component>
        </div>

        <p class="mt-2 min-h-8 text-xs text-(--ui-text-muted)" aria-live="polite">
          {{ hoveredDetail ?? $t('insights.vsNormal.hoverHint') }}
        </p>

        <ul class="mt-1 flex flex-wrap gap-x-3 gap-y-1 text-[11px] text-(--ui-text-muted)">
          <li v-for="step in legend" :key="step.label" class="inline-flex items-center gap-1">
            <span class="size-3 rounded-[3px] ring-1 ring-(--ui-border)" :style="{ backgroundColor: step.color }" />
            {{ step.label }}
          </li>
        </ul>
      </div>

      <div class="min-w-0 lg:col-span-2">
        <p class="text-sm font-medium text-(--ui-text-highlighted)">{{ $t('insights.vsNormal.changesTitle') }}</p>
        <p v-if="!changes.length" class="mt-2 text-sm text-(--ui-text-muted)">{{ $t('insights.vsNormal.noChanges') }}</p>
        <ul v-else class="mt-2 space-y-2.5">
          <li v-for="row in changes" :key="row.key">
            <div class="flex items-baseline justify-between gap-3 text-sm">
              <NuxtLink v-if="row.to" :to="row.to" class="truncate text-(--ui-text) hover:underline">{{ row.name }}</NuxtLink>
              <span v-else class="truncate text-(--ui-text)">{{ row.name }}</span>
              <span class="shrink-0 font-medium tabular-nums" :class="row.good ? 'text-(--ui-success)' : 'text-(--ui-error)'">{{ row.amount }}</span>
            </div>
            <!-- Bars grow from the middle: left for less than usual, right for more. -->
            <div class="mt-1 flex items-center gap-2">
              <div class="relative h-1.5 flex-1">
                <span class="absolute inset-y-[-3px] left-1/2 w-px bg-(--ui-border-accented)" />
                <span
                  class="absolute inset-y-0 rounded-full"
                  :class="row.good ? 'bg-(--ui-success)' : 'bg-(--ui-error)'"
                  :style="row.difference < 0
                    ? { right: '50%', width: `${row.width / 2}%` }
                    : { left: '50%', width: `${row.width / 2}%` }"
                />
              </div>
              <span class="w-28 shrink-0 text-right text-xs tabular-nums text-(--ui-text-muted)">{{ row.note }}</span>
            </div>
          </li>
        </ul>
      </div>
    </div>

    <p v-if="data && !isEmpty" class="mt-4 text-xs text-(--ui-text-dimmed)">
      {{ $t('insights.vsNormal.caption', { months: data.windowMonths }) }}
    </p>
  </UCard>
</template>
