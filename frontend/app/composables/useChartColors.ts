export function useChartColors() {
  const colorMode = useColorMode()

  const isDark = computed(() => colorMode.value === 'dark')

  const textColor = computed(() => isDark.value ? '#E5E7EB' : '#374151')
  const mutedColor = computed(() => isDark.value ? '#9CA3AF' : '#6B7280')
  const gridColor = computed(() => isDark.value ? '#374151' : '#E5E7EB')
  const bgColor = computed(() => isDark.value ? '#1F2937' : '#FFFFFF')
  const borderColor = computed(() => isDark.value ? '#4B5563' : '#E5E7EB')

  const chartColors = {
    incoming: 'oklch(62.3% 0.214 259.815)',
    outgoing: 'oklch(72.3% 0.219 149.579)',
    primary: 'oklch(62.3% 0.214 259.815)',
    success: 'oklch(72.3% 0.219 149.579)',
    warning: 'oklch(79.5% 0.184 86.047)',
    error: 'oklch(63.7% 0.237 25.331)',
    info: 'oklch(62.3% 0.214 259.815)',
    neutral: 'oklch(70.4% 0.04 256.788)',
  }

  const defaultChartOptions = computed(() => ({
    responsive: true,
    maintainAspectRatio: false,
    plugins: {
      legend: {
        labels: {
          color: textColor.value,
          usePointStyle: true,
          pointStyle: 'circle' as const,
          padding: 16,
          font: { size: 12 },
        },
      },
      tooltip: {
        backgroundColor: bgColor.value,
        titleColor: textColor.value,
        bodyColor: textColor.value,
        borderColor: borderColor.value,
        borderWidth: 1,
      },
    },
    scales: {
      x: {
        ticks: { color: mutedColor.value },
        grid: { color: gridColor.value },
      },
      y: {
        ticks: { color: mutedColor.value },
        grid: { color: gridColor.value },
      },
    },
  }))

  // Theme colours resolved to RGB at runtime, so charts follow the primary and
  // neutral colours the user picked and both colour modes. Canvas gradients and
  // chart.js hover colours need plain RGB, not oklch() or var().
  const appConfig = useAppConfig()
  const palette = ref<ChartPalette>(FALLBACK_PALETTE)
  const paletteKey = ref(0)

  function refreshPalette() {
    if (!import.meta.client) return
    const next = {} as ChartPalette
    for (const [name, cssVar] of Object.entries(PALETTE_VARS) as [ChartTone, string][]) {
      next[name] = resolveRgb(cssVar) ?? FALLBACK_PALETTE[name]
    }
    palette.value = next
    paletteKey.value++
  }

  onMounted(refreshPalette)
  watch(
    () => [colorMode.value, appConfig.ui?.colors?.primary, appConfig.ui?.colors?.neutral],
    () => nextTick(refreshPalette),
  )

  const rgba = (tone: ChartTone, alpha = 1) => {
    const [r, g, b] = palette.value[tone]
    return `rgba(${r}, ${g}, ${b}, ${alpha})`
  }

  return {
    palette,
    paletteKey,
    rgba,
    colorMode,
    isDark,
    textColor,
    mutedColor,
    gridColor,
    bgColor,
    borderColor,
    chartColors,
    defaultChartOptions,
  }
}

export type ChartTone =
  | 'primary' | 'success' | 'warning' | 'error' | 'info'
  | 'neutral' | 'text' | 'muted' | 'border' | 'bg'

export type ChartPalette = Record<ChartTone, [number, number, number]>

const PALETTE_VARS: Record<ChartTone, string> = {
  primary: '--ui-primary',
  success: '--ui-success',
  warning: '--ui-warning',
  error: '--ui-error',
  info: '--ui-info',
  neutral: '--ui-text-dimmed',
  text: '--ui-text-highlighted',
  muted: '--ui-text-muted',
  border: '--ui-border-accented',
  bg: '--ui-bg',
}

const FALLBACK_PALETTE: ChartPalette = {
  primary: [59, 130, 246],
  success: [34, 197, 94],
  warning: [234, 179, 8],
  error: [239, 68, 68],
  info: [59, 130, 246],
  neutral: [161, 161, 170],
  text: [24, 24, 27],
  muted: [113, 113, 122],
  border: [212, 212, 216],
  bg: [255, 255, 255],
}

let probe: CanvasRenderingContext2D | null = null

/** Reads a CSS variable holding a colour and returns it as sRGB. */
function resolveRgb(cssVar: string): [number, number, number] | null {
  const value = getComputedStyle(document.documentElement).getPropertyValue(cssVar).trim()
  if (!value) return null
  if (!probe) {
    const canvas = document.createElement('canvas')
    canvas.width = canvas.height = 1
    probe = canvas.getContext('2d', { willReadFrequently: true })
  }
  if (!probe) return null
  // An unsupported colour leaves fillStyle on the marker, which is then rejected.
  probe.fillStyle = '#010203'
  probe.fillStyle = value
  if (probe.fillStyle === '#010203' && value !== '#010203') return null
  probe.clearRect(0, 0, 1, 1)
  probe.fillRect(0, 0, 1, 1)
  const [r, g, b] = probe.getImageData(0, 0, 1, 1).data
  return [r ?? 0, g ?? 0, b ?? 0]
}
