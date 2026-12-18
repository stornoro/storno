/**
 * The envelope a phone or another browser uses to hand the PIN to this agent.
 *
 * The agent owns a Curve25519 key pair; the public half is registered with the
 * Storno account when remote signing is switched on. A client seals a small
 * JSON message to that key with a one-time key of its own (NaCl box), so the
 * server that relays it can neither read the PIN nor alter the message.
 *
 * Wire format, base64: sender public key (32) | nonce (24) | box.
 */

import nacl from 'tweetnacl';

export interface SealedPayload {
  v: 1;
  /** The request this PIN was entered for. */
  requestId: string;
  pin: string;
  /** SHA-256 (hex) of every document the person agreed to sign. */
  hashes: string[];
  /** The certificate the person chose. */
  certificateId: string;
  /** Whether the signature is drawn on the page, and where. Null: the position saved on the computer. */
  visible: boolean;
  placement: Record<string, unknown> | null;
  /** Unix seconds after which the envelope is void. */
  exp: number;
}

export class SealedError extends Error {}

const PIN_PATTERN = /^[\x21-\x7e]{4,64}$/;

export function generateKeyPair(): { publicKey: string; secretKey: string } {
  const pair = nacl.box.keyPair();
  return { publicKey: Buffer.from(pair.publicKey).toString('base64'), secretKey: Buffer.from(pair.secretKey).toString('base64') };
}

/** What a client does. Here for tests and as the reference for the web and mobile code. */
export function seal(payload: SealedPayload, recipientPublicKey: string): string {
  const sender = nacl.box.keyPair();
  const nonce = nacl.randomBytes(nacl.box.nonceLength);
  const box = nacl.box(Buffer.from(JSON.stringify(payload), 'utf-8'), nonce, Buffer.from(recipientPublicKey, 'base64'), sender.secretKey);
  return Buffer.concat([sender.publicKey, nonce, box]).toString('base64');
}

export function open(sealed: string, secretKey: string): SealedPayload {
  const raw = Buffer.from(sealed, 'base64');
  const head = nacl.box.publicKeyLength + nacl.box.nonceLength;
  if (raw.length <= head + nacl.box.overheadLength) throw new SealedError('envelope too short');
  const plain = nacl.box.open(raw.subarray(head), raw.subarray(nacl.box.publicKeyLength, head), raw.subarray(0, nacl.box.publicKeyLength), Buffer.from(secretKey, 'base64'));
  if (!plain) throw new SealedError('envelope not for this agent, or altered on the way');
  let payload: SealedPayload;
  try { payload = JSON.parse(Buffer.from(plain).toString('utf-8')) as SealedPayload; } catch { throw new SealedError('envelope content unreadable'); }
  if (payload?.v !== 1 || typeof payload.requestId !== 'string' || typeof payload.pin !== 'string'
    || !Array.isArray(payload.hashes) || !payload.hashes.every((h) => typeof h === 'string' && /^[a-f0-9]{64}$/.test(h))
    || typeof payload.exp !== 'number' || typeof payload.certificateId !== 'string' || typeof payload.visible !== 'boolean'
    || (payload.placement !== null && (typeof payload.placement !== 'object' || Array.isArray(payload.placement)))) {
    throw new SealedError('envelope content malformed');
  }
  // Printable ASCII only. Every signer is given the PIN as data, never as code; this is the
  // second lock on that door.
  if (!PIN_PATTERN.test(payload.pin)) throw new SealedError('PIN has characters or a length no token accepts');
  return payload;
}
