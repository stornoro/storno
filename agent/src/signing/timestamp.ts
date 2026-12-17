/**
 * A trusted timestamp on a CMS signature (RFC 3161), the step from a plain
 * signature to one whose signing time does not depend on the signer's clock.
 *
 * The platform signers (macOS `security cms`, openssl, PowerShell) return a
 * finished CMS blob. This module hashes its signature value, asks a
 * time-stamping authority for a token over that hash and adds the token to the
 * signer's unsigned attributes (id-aa-signatureTimeStampToken). Only the hash
 * leaves the computer, never the document.
 *
 * The blob is patched in place with a small DER reader. A blob it does not
 * understand (indefinite lengths, several signers, attributes already there)
 * is left untouched: a signature without a timestamp is still a signature.
 */

import { createHash, randomBytes } from 'node:crypto';

const OID_SIGNED_DATA = '2a864886f70d010702';
const OID_SHA256 = '608648016503040201';
const OID_TST_INFO = '2a864886f70d0109100104'; // 1.2.840.113549.1.9.16.1.4
const OID_TIMESTAMP_TOKEN = '2a864886f70d010910020e'; // 1.2.840.113549.1.9.16.2.14

export class TimestampError extends Error {}

interface Node {
  tag: number;
  /** Offset of the tag byte. */
  start: number;
  /** Offset of the first content byte. */
  content: number;
  /** Offset just past the last content byte. */
  end: number;
}

function readNode(buf: Buffer, at: number): Node {
  if (at + 2 > buf.length) throw new TimestampError('truncated DER');
  const tag = buf[at];
  if ((tag & 0x1f) === 0x1f) throw new TimestampError('multi-byte tag');
  let length = buf[at + 1];
  let content = at + 2;
  if (length === 0x80) throw new TimestampError('indefinite length');
  if (length > 0x80) {
    const count = length & 0x7f;
    if (count > 4 || content + count > buf.length) throw new TimestampError('bad length');
    length = 0;
    for (let i = 0; i < count; i++) length = length * 256 + buf[content + i];
    content += count;
  }
  if (content + length > buf.length) throw new TimestampError('truncated DER');
  return { tag, start: at, content, end: content + length };
}

function children(buf: Buffer, parent: Node): Node[] {
  const list: Node[] = [];
  for (let at = parent.content; at < parent.end;) {
    const node = readNode(buf, at);
    list.push(node);
    at = node.end;
  }
  return list;
}

export function derLength(length: number): Buffer {
  if (length < 0x80) return Buffer.from([length]);
  const bytes: number[] = [];
  for (let n = length; n > 0; n = Math.floor(n / 256)) bytes.unshift(n % 256);
  return Buffer.from([0x80 | bytes.length, ...bytes]);
}

export function der(tag: number, ...content: Buffer[]): Buffer {
  const body = Buffer.concat(content);
  return Buffer.concat([Buffer.from([tag]), derLength(body.length), body]);
}

const oid = (hex: string) => der(0x06, Buffer.from(hex, 'hex'));

/** The one SignerInfo of a CMS SignedData blob, with the chain of nodes that contain it. */
function locateSigner(cms: Buffer): { path: Node[]; signer: Node; signature: Node; hasUnsigned: boolean } {
  const contentInfo = readNode(cms, 0);
  const [type, explicit] = children(cms, contentInfo);
  if (!type || !explicit || cms.subarray(type.content, type.end).toString('hex') !== OID_SIGNED_DATA) {
    throw new TimestampError('not a CMS SignedData');
  }
  const signedData = readNode(cms, explicit.content);
  const parts = children(cms, signedData);
  const signerInfos = parts[parts.length - 1];
  if (!signerInfos || signerInfos.tag !== 0x31) throw new TimestampError('no signerInfos');
  const signers = children(cms, signerInfos);
  if (signers.length !== 1) throw new TimestampError(`${signers.length} signers`);
  const fields = children(cms, signers[0]);
  // SignerInfo: version, sid, digestAlgorithm, [0] signedAttrs?, signatureAlgorithm, signature, [1] unsignedAttrs?
  const signature = fields.find((f) => f.tag === 0x04);
  if (!signature) throw new TimestampError('no signature value');
  return {
    path: [contentInfo, explicit, signedData, signerInfos, signers[0]],
    signer: signers[0],
    signature,
    hasUnsigned: fields.some((f) => f.tag === 0xa1),
  };
}

/** The bytes a signature timestamp covers: the signature value of the signer. */
export function signatureValue(cms: Buffer): Buffer {
  const { signature } = locateSigner(cms);
  return cms.subarray(signature.content, signature.end);
}

/** A TimeStampReq for a SHA-256 hash, asking the authority to include its certificate. */
export function timestampRequest(hash: Buffer, nonce: Buffer = newNonce()): Buffer {
  const positiveNonce = nonce;
  return der(0x30,
    der(0x02, Buffer.from([1])),
    der(0x30, der(0x30, oid(OID_SHA256), der(0x05)), der(0x04, hash)),
    der(0x02, positiveNonce),
    der(0x01, Buffer.from([0xff])),
  );
}

/**
 * The TimeStampToken of a TimeStampResp, after checking that the authority granted the request
 * and that the token is the answer to it: over our hash, with our nonce. Whether the authority's
 * signature on the token is to be trusted is for whoever verifies the document.
 */
export function timestampToken(response: Buffer, expectedHash: Buffer, nonce?: Buffer): Buffer {
  const resp = readNode(response, 0);
  const [status, token] = children(response, resp);
  if (!status) throw new TimestampError('empty answer from the time-stamping authority');
  const code = children(response, status)[0];
  const value = code ? response[code.end - 1] : -1;
  if (value !== 0 && value !== 1) throw new TimestampError(`the time-stamping authority refused the request (status ${value})`);
  if (!token) throw new TimestampError('the time-stamping authority sent no token');

  // token = ContentInfo { signedData, [0] SignedData { version, digestAlgorithms,
  //   EncapsulatedContentInfo { id-ct-TSTInfo, [0] OCTET STRING { TSTInfo } }, ... } }
  const bad = () => new TimestampError('the token from the time-stamping authority is malformed');
  const [type, explicit] = children(response, token);
  if (!type || !explicit || response.subarray(type.content, type.end).toString('hex') !== OID_SIGNED_DATA) throw bad();
  const encap = children(response, readNode(response, explicit.content))[2];
  if (!encap || encap.tag !== 0x30) throw bad();
  const [contentType, wrapped] = children(response, encap);
  if (!contentType || !wrapped || response.subarray(contentType.content, contentType.end).toString('hex') !== OID_TST_INFO) throw bad();
  const octets = readNode(response, wrapped.content);
  if (octets.tag !== 0x04) throw bad();
  // TSTInfo { version, policy, messageImprint { algorithm, hash }, serial, genTime, ..., nonce? }
  const info = children(response, readNode(response, octets.content));
  const imprint = info[2] && info[2].tag === 0x30 ? children(response, info[2]) : [];
  const hash = imprint[1];
  if (!hash || hash.tag !== 0x04) throw bad();
  if (!response.subarray(hash.content, hash.end).equals(expectedHash)) throw new TimestampError('the token is not over this signature');
  if (nonce) {
    // After serial (3) and genTime (4), the only bare INTEGER left in TSTInfo is the nonce.
    const sent = info.slice(5).find((n) => n.tag === 0x02);
    if (!sent || !response.subarray(sent.content, sent.end).equals(nonce)) throw new TimestampError('the token does not answer this request');
  }
  return Buffer.from(response.subarray(token.start, token.end));
}

/** A nonce that is already a valid DER INTEGER body: positive, no redundant leading zero. */
export function newNonce(): Buffer {
  const nonce = randomBytes(8);
  nonce[0] = (nonce[0] & 0x7f) || 0x01;
  return nonce;
}

/** The CMS blob with the token added as the signer's only unsigned attribute. */
export function attachTimestamp(cms: Buffer, token: Buffer): Buffer {
  const { path, signer, hasUnsigned } = locateSigner(cms);
  if (hasUnsigned) throw new TimestampError('the signature already has unsigned attributes');
  const attribute = der(0x30, oid(OID_TIMESTAMP_TOKEN), der(0x31, token));
  // Rebuild from the signer outwards: each container gets its child's new bytes and a new length.
  let replaced = { start: signer.start, end: signer.end,
    bytes: der(cms[signer.start], cms.subarray(signer.content, signer.end), der(0xa1, attribute)) };
  for (let i = path.length - 2; i >= 0; i--) {
    const parent = path[i];
    replaced = {
      start: parent.start,
      end: parent.end,
      bytes: der(cms[parent.start], cms.subarray(parent.content, replaced.start), replaced.bytes, cms.subarray(replaced.end, parent.end)),
    };
  }
  return Buffer.concat([cms.subarray(0, replaced.start), replaced.bytes, cms.subarray(replaced.end)]);
}

/**
 * Ask `url` for a timestamp over the signature in `cms` and return the blob with
 * the token attached. Throws TimestampError when the authority cannot be reached,
 * refuses, or the blob is one this module does not handle.
 */
export async function addSignatureTimestamp(cms: Buffer, url: string, timeoutMs = 15_000): Promise<Buffer> {
  // Trailing zero padding is not part of the blob.
  const blob = cms.subarray(0, readNode(cms, 0).end);
  const hash = createHash('sha256').update(signatureValue(blob)).digest();
  const nonce = newNonce();
  let answer: Buffer;
  try {
    // One deadline for the whole exchange, the body included: a server that sends headers and
    // then stalls must end in the same fallback as one that never answers.
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'Content-Type': 'application/timestamp-query', Accept: 'application/timestamp-reply', 'User-Agent': 'storno-agent' },
      body: new Uint8Array(timestampRequest(hash, nonce)),
      signal: AbortSignal.timeout(timeoutMs),
    });
    if (!res.ok) throw new TimestampError(`the time-stamping authority answered HTTP ${res.status}`);
    answer = Buffer.from(await res.arrayBuffer());
  } catch (err) {
    if (err instanceof TimestampError) throw err;
    throw new TimestampError(`the time-stamping authority did not answer (${(err as Error).message})`);
  }
  const token = timestampToken(answer, hash, nonce);
  return attachTimestamp(blob, token);
}
