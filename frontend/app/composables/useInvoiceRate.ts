import type { MaybeRefOrGetter } from 'vue'

interface DatedRates {
  date: string
  rates: Record<string, number>
}

/**
 * The BNR rate the backend stores on a document with this currency and tax date: the last one
 * published before that day (GET /v1/exchange-rates?date=). `fixed` is a rate that is already
 * decided, from the saved document or from the invoice being reversed.
 */
export function useInvoiceRate(
  currency: MaybeRefOrGetter<string>,
  taxDate: MaybeRefOrGetter<string>,
  fixed: MaybeRefOrGetter<string | null | undefined> = null,
) {
  const { get } = useApi()
  const dated = ref<DatedRates | null>(null)

  const dateToLoad = computed(() => toValue(currency) === 'RON' ? '' : toValue(taxDate))
  watch(dateToLoad, async (date) => {
    dated.value = null
    if (!date) return
    try {
      const result = await get<DatedRates>('/v1/exchange-rates', { date })
      if (dateToLoad.value === date) dated.value = result
    }
    catch {
      // The rate is only informative here, the backend sets it when the invoice is issued
    }
  }, { immediate: true })

  const fixedRate = computed(() => Number(toValue(fixed)) || 0)
  const invoiceRate = computed(() => toValue(currency) === 'RON' ? 0 : fixedRate.value || dated.value?.rates[toValue(currency)] || 0)
  const invoiceRateLabel = computed(() => {
    if (!invoiceRate.value) return ''
    const text = `1 ${toValue(currency)} = ${invoiceRate.value.toFixed(4)} RON`
    return fixedRate.value ? text : `${text} (BNR ${dated.value?.date})`
  })

  return { invoiceRate, invoiceRateLabel }
}
