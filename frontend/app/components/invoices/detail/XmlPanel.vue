<script setup lang="ts">
// The e-Factura XML with line numbers, next to its validation result and the ANAF signature check.
const props = defineProps<{
  xml: string | null
  /** The XML already formatted and highlighted, as HTML. */
  highlighted: string
  loading?: boolean
  copied?: boolean
  validating?: boolean
  validationResult: any | null
  /** The invoice has an ANAF response whose signature can be checked. */
  hasSignature?: boolean
  canDownloadSignature?: boolean
  signatureResult: { valid: boolean, message: string } | null
  verifying?: boolean
}>()

const emit = defineEmits<{ copy: [], download: [], downloadSignature: [], verify: [] }>()

const { t: $t } = useI18n()

// One number per line of the formatted text. The gutter and the code share a line height, so they stay in step.
const lineCount = computed(() => (props.highlighted ? props.highlighted.split('\n').length : 0))

const validationBadge = computed(() => {
  const r = props.validationResult
  if (!r) return null
  return r.valid && !r.errors.length
    ? { color: 'success' as const, icon: 'i-lucide-check', label: $t('invoices.validationPassed') }
    : { color: 'error' as const, icon: 'i-lucide-x', label: $t('invoices.validationFailed') }
})
</script>

<template>
  <div class="mt-4 grid grid-cols-1 items-start gap-6 xl:grid-cols-[minmax(0,1fr)_20rem]">
    <section class="overflow-hidden rounded-lg border border-default bg-default">
      <header class="flex flex-wrap items-center justify-between gap-3 border-b border-default px-4 py-3">
        <div class="flex flex-wrap items-center gap-2">
          <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.xml.title') }}</h3>
          <UBadge color="neutral" variant="subtle">UBL 2.1</UBadge>
        </div>
        <div v-if="xml" class="flex gap-2">
          <UButton :icon="copied ? 'i-lucide-check' : 'i-lucide-copy'" variant="outline" color="neutral" size="sm" @click="emit('copy')">
            {{ copied ? $t('invoices.xmlCopied') : $t('invoices.xmlCopy') }}
          </UButton>
          <UButton icon="i-lucide-download" variant="outline" color="neutral" size="sm" @click="emit('download')">
            {{ $t('invoices.downloadXml') }}
          </UButton>
        </div>
      </header>

      <div v-if="xml" class="flex max-h-[680px] overflow-auto bg-muted font-mono text-xs leading-[1.65]">
        <div class="sticky left-0 shrink-0 select-none border-r border-default bg-muted py-3 pl-3 pr-3 text-right tabular-nums text-dimmed" aria-hidden="true">
          <div v-for="n in lineCount" :key="n">{{ n }}</div>
        </div>
        <!-- eslint-disable-next-line vue/no-v-html -->
        <pre class="m-0 flex-1 py-3 pl-4 pr-4" v-html="highlighted" />
      </div>
      <div v-else-if="loading" class="py-10 text-center">
        <UIcon name="i-lucide-loader-2" class="mx-auto size-6 animate-spin text-muted" />
      </div>
      <div v-else class="py-10 text-center text-sm text-muted">{{ $t('invoices.noXml') }}</div>
    </section>

    <aside class="space-y-4">
      <section class="rounded-lg border border-default bg-default">
        <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
          <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.xml.validation') }}</h3>
          <UBadge v-if="validationBadge" :color="validationBadge.color" variant="subtle" :icon="validationBadge.icon">{{ validationBadge.label }}</UBadge>
        </header>
        <div v-if="validating && !validationResult" class="flex items-center gap-2 px-4 py-3 text-sm text-muted">
          <UIcon name="i-lucide-loader-2" class="size-4 animate-spin" />{{ $t('invoices.validating') }}
        </div>
        <dl v-else-if="validationResult" class="px-4 py-2 text-sm">
          <div class="flex justify-between gap-4 py-1.5">
            <dt class="text-muted">{{ $t('invoices.detail.xml.errors') }}</dt>
            <dd class="tabular-nums font-semibold" :class="validationResult.errors.length ? 'text-error' : 'text-highlighted'">{{ validationResult.errors.length }}</dd>
          </div>
          <div class="flex justify-between gap-4 py-1.5">
            <dt class="text-muted">{{ $t('invoices.detail.xml.warnings') }}</dt>
            <dd class="tabular-nums font-semibold" :class="validationResult.warnings.length ? 'text-warning' : 'text-highlighted'">{{ validationResult.warnings.length }}</dd>
          </div>
          <div v-if="!validationResult.schematronAvailable" class="py-1.5 text-xs text-warning">{{ $t('invoices.schematronUnavailable') }}</div>
        </dl>
        <p v-else class="px-4 py-3 text-sm text-muted">{{ $t('invoices.detail.xml.notValidated') }}</p>
      </section>

      <section v-if="hasSignature" class="rounded-lg border border-default bg-default">
        <header class="flex items-center justify-between gap-3 border-b border-default px-4 py-3">
          <h3 class="text-sm font-semibold text-highlighted">{{ $t('invoices.detail.signature') }}</h3>
          <UBadge v-if="signatureResult" :color="signatureResult.valid ? 'success' : 'error'" variant="subtle">
            {{ signatureResult.valid ? $t('invoices.signatureValid') : $t('invoices.signatureInvalid') }}
          </UBadge>
        </header>
        <div class="space-y-2.5 px-4 py-3">
          <p v-if="signatureResult?.message" class="text-sm text-muted">{{ signatureResult.message }}</p>
          <UButton icon="i-lucide-shield" variant="outline" color="neutral" size="sm" block :loading="verifying" @click="emit('verify')">
            {{ $t('invoices.verifySignature') }}
          </UButton>
          <UButton v-if="canDownloadSignature" icon="i-lucide-file-check" variant="outline" color="neutral" size="sm" block @click="emit('downloadSignature')">
            {{ $t('invoices.downloadSignature') }}
          </UButton>
        </div>
      </section>
    </aside>
  </div>
</template>
