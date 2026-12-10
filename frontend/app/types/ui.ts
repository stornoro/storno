// Semantic colors accepted by Nuxt UI components such as UBadge.
export type BadgeColor = 'primary' | 'secondary' | 'success' | 'info' | 'warning' | 'error' | 'neutral'

// Item of a USelectMenu whose model starts as null (nothing selected). Nuxt UI derives the
// accepted model type from the item values, so null has to be part of them.
export interface SelectOption {
  label: string
  value: string | null
  suffix?: string | undefined
}
