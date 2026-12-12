/**
 * Paid-social attribution, browser side.
 *
 * Ads land on storno.ro or app.storno.ro with `?fbclid=...`. Meta's
 * Conversions API wants that click echoed back as `_fbc` (fb.1.<ms>.<fbclid>)
 * plus a browser id `_fbp`, so we store both as first-party cookies on the
 * parent domain. The app reads them at registration and the backend reports
 * the sign-up server-side, only with consent. No third-party script is loaded.
 *
 * Nothing is stored on the device before the visitor accepts cookies. Until
 * then the click, the UTM tags and the first page are held in memory only, so
 * an ad click still counts when the visitor accepts later in the same visit.
 * Declining, or leaving without a choice, drops them. Off Storno's own domains
 * (self-hosted, white-label) the plugin does nothing.
 */
import { readConsent, stornoParentDomain } from '~/utils/marketingConsent'

interface PendingTouch {
  fbc?: string
  utm?: Record<string, string>
  firstTouch?: Record<string, string>
}

export default defineNuxtPlugin(() => {
  if (typeof window === 'undefined') return

  const host = window.location.hostname
  const domain = stornoParentDomain(host)
  if (!domain) return

  const ninetyDays = 60 * 60 * 24 * 90
  const secure = window.location.protocol === 'https:' ? '; Secure' : ''
  const readCookie = (name: string) => {
    const match = document.cookie.split('; ').find(part => part.startsWith(`${name}=`))
    return match ? decodeURIComponent(match.slice(name.length + 1)) : null
  }
  const setCookie = (name: string, value: string) => {
    document.cookie = `${name}=${encodeURIComponent(value)}; Max-Age=${ninetyDays}; Path=/; SameSite=Lax${secure}; Domain=${domain}`
  }

  // What this page view contributes, collected whatever the consent state.
  const touch: PendingTouch = {}
  const params = new URLSearchParams(window.location.search)

  const fbclid = params.get('fbclid')
  if (fbclid && /^[A-Za-z0-9_-]{1,512}$/.test(fbclid)) {
    touch.fbc = `fb.1.${Date.now()}.${fbclid}`
  }

  const found: Record<string, string> = {}
  for (const key of ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term']) {
    const value = params.get(key)
    if (value && value.length <= 200) found[key] = value
  }
  if (Object.keys(found).length > 0) {
    touch.utm = { ...found, landing: window.location.origin + window.location.pathname }
  }

  // First touch: the outside page that sent the visitor and the first page
  // they opened. Sign-ups with no ad click otherwise all show app.storno.ro as
  // referrer, so search, partner sites and guides look alike.
  const first: Record<string, string> = { landing: (window.location.origin + window.location.pathname).slice(0, 200) }
  try {
    const ref = document.referrer ? new URL(document.referrer) : null
    if (ref && ref.hostname !== domain && !ref.hostname.endsWith('.' + domain)) {
      first.referrer = (ref.origin + ref.pathname).slice(0, 200)
    }
  }
  catch {
    // malformed referrer: keep the landing page only
  }
  touch.firstTouch = first

  function persist() {
    if (touch.fbc) setCookie('_fbc', touch.fbc)
    if (!readCookie('_fbp')) setCookie('_fbp', `fb.1.${Date.now()}.${Math.floor(Math.random() * 1e10)}`)
    if (touch.utm) setCookie('storno_utm', JSON.stringify(touch.utm))
    if (!readCookie('storno_ft') && touch.firstTouch) setCookie('storno_ft', JSON.stringify(touch.firstTouch))
  }

  const consent = readConsent()
  if (consent === 'accepted') {
    persist()
    return
  }
  if (consent === 'declined') return

  const onChoice = (event: Event) => {
    if ((event as CustomEvent).detail === 'accepted') persist()
    window.removeEventListener('storno:consent', onChoice)
  }
  window.addEventListener('storno:consent', onChoice)
})
