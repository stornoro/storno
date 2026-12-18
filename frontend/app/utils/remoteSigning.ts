/**
 * Sealing the PIN for remote signing, kept free of Vue and Nuxt so it can be
 * unit tested on its own.
 *
 * The backend only relays the request, so the PIN has to be unreadable to it:
 * the browser seals it with NaCl box to the public key of the agent on the
 * person's computer. The wire format matches `agent/src/remote/sealed.ts`:
 * base64 of sender public key (32) | nonce (24) | box.
 */
import nacl from 'tweetnacl'

export interface RemoteSealedPayload {
  v: 1
  /** The same UUID sent as `id` with the request; the agent refuses an envelope made for another request. */
  requestId: string
  pin: string
  /** Lowercase hex SHA-256 of each uploaded file, in upload order. */
  hashes: string[]
  /**
   * The choices below are also sent as form fields, but the agent takes them from
   * here: under the seal the relaying server cannot switch certificate or move
   * the signature.
   */
  certificateId: string
  visible: boolean
  /** Null: the position saved on the computer. */
  placement: Record<string, unknown> | null
  /** Unix seconds after which the agent refuses the envelope. */
  exp: number
}

/** The agent refuses any other PIN, so it is checked here before anything is sealed or sent. */
export const REMOTE_PIN_PATTERN = /^[\x21-\x7e]{4,64}$/

export function isValidRemotePin(pin: string): boolean {
  return REMOTE_PIN_PATTERN.test(pin)
}

export function bytesToBase64(bytes: Uint8Array): string {
  let binary = ''
  // Chunked so a large array never blows the argument limit of String.fromCharCode.
  for (let i = 0; i < bytes.length; i += 0x8000) {
    binary += String.fromCharCode(...bytes.subarray(i, i + 0x8000))
  }
  return btoa(binary)
}

export function base64ToBytes(base64: string): Uint8Array {
  const binary = atob(base64)
  const out = new Uint8Array(binary.length)
  for (let i = 0; i < binary.length; i++) out[i] = binary.charCodeAt(i)
  return out
}

/** Seals the payload to the agent's Curve25519 public key with a one-time sender key. */
export function seal(payload: RemoteSealedPayload, publicKeyBase64: string): string {
  let recipient: Uint8Array
  try {
    recipient = base64ToBytes(publicKeyBase64)
  }
  catch {
    throw new Error('The agent public key is not valid base64.')
  }
  if (recipient.length !== nacl.box.publicKeyLength) {
    throw new Error('The agent public key must be 32 bytes.')
  }
  const sender = nacl.box.keyPair()
  const nonce = nacl.randomBytes(nacl.box.nonceLength)
  const message = new TextEncoder().encode(JSON.stringify(payload))
  const box = nacl.box(message, nonce, recipient, sender.secretKey)
  const out = new Uint8Array(sender.publicKey.length + nonce.length + box.length)
  out.set(sender.publicKey, 0)
  out.set(nonce, sender.publicKey.length)
  out.set(box, sender.publicKey.length + nonce.length)
  return bytesToBase64(out)
}

/** Lowercase hex SHA-256, the form the agent compares against the downloaded files. */
export async function sha256Hex(bytes: ArrayBuffer | Uint8Array): Promise<string> {
  const view = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes)
  const digest = await crypto.subtle.digest('SHA-256', view as Uint8Array<ArrayBuffer>)
  return Array.from(new Uint8Array(digest), b => b.toString(16).padStart(2, '0')).join('')
}

/**
 * Short form of an agent key for a person to compare by eye between two screens:
 * SHA-256 of the 32 raw key bytes, first 8 bytes, uppercase hex in groups of four
 * ("3F9A 02BC 77D1 E840"). The phone checks it against the computer's settings page,
 * so a key substituted by the server is caught before a PIN is sealed to it.
 */
export async function fingerprint(publicKeyBase64: string): Promise<string> {
  const raw = base64ToBytes(publicKeyBase64)
  if (raw.length !== nacl.box.publicKeyLength) throw new Error('The agent public key must be 32 bytes.')
  const digest = new Uint8Array(await crypto.subtle.digest('SHA-256', raw as Uint8Array<ArrayBuffer>))
  const hex = Array.from(digest.subarray(0, 8), b => b.toString(16).padStart(2, '0')).join('').toUpperCase()
  return hex.match(/.{4}/g)!.join(' ')
}

/** The payload for one request. `ttlSeconds` follows the backend's `ttlSeconds` so both deadlines agree. */
export function buildRemoteSealedPayload(input: {
  requestId: string
  pin: string
  hashes: string[]
  certificateId: string
  visible: boolean
  placement?: Record<string, unknown> | null
  ttlSeconds?: number
  nowMs?: number
}): RemoteSealedPayload {
  const { requestId, pin, hashes, certificateId, visible, placement = null, ttlSeconds = 180, nowMs = Date.now() } = input
  return { v: 1, requestId, pin, hashes, certificateId, visible, placement, exp: Math.floor(nowMs / 1000) + ttlSeconds }
}
