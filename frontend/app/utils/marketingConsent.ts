/**
 * Cookie consent shared by storno.ro and app.storno.ro.
 *
 * The choice lives in one `cookie_consent` cookie on the parent domain, so a
 * visitor who answered the banner on the site is not asked again in the app.
 * Marketing cookies (Meta) are only used on Storno's own domains: on a
 * self-hosted install or a white-label domain there is no banner and nothing
 * is set.
 */
export const CONSENT_COOKIE = 'cookie_consent'
export const MARKETING_COOKIES = ['_fbp', '_fbc', 'storno_utm', 'storno_ft'] as const

const OWN_DOMAINS = ['storno.ro', 'storno.test']

/** storno.ro for app.storno.ro, null on any host that is not ours. */
export function stornoParentDomain(hostname: string): string | null {
  return OWN_DOMAINS.find(domain => hostname === domain || hostname.endsWith(`.${domain}`)) ?? null
}

export function readConsent(): 'accepted' | 'declined' | null {
  if (typeof document === 'undefined') return null
  const match = document.cookie.split('; ').find(part => part.startsWith(`${CONSENT_COOKIE}=`))
  const value = match?.slice(CONSENT_COOKIE.length + 1)
  return value === 'accepted' || value === 'declined' ? value : null
}

export function writeConsent(value: 'accepted' | 'declined'): void {
  const domain = stornoParentDomain(window.location.hostname)
  const secure = window.location.protocol === 'https:' ? '; Secure' : ''
  // A host-only copy left by an older version would shadow the shared one.
  document.cookie = `${CONSENT_COOKIE}=; Max-Age=0; Path=/`
  document.cookie = `${CONSENT_COOKIE}=${value}; Max-Age=${60 * 60 * 24 * 365}; Path=/; SameSite=Lax${secure}${domain ? `; Domain=${domain}` : ''}`
  if (value === 'declined') {
    for (const name of MARKETING_COOKIES) {
      document.cookie = `${name}=; Max-Age=0; Path=/`
      if (domain) document.cookie = `${name}=; Max-Age=0; Path=/; Domain=${domain}`
    }
  }
  window.dispatchEvent(new CustomEvent('storno:consent', { detail: value }))
}
