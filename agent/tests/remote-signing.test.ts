/**
 * Remote signing: what the agent accepts and refuses, whatever the backend sends.
 * The backend and the token are stand-ins; the envelope and the hashing are real.
 */

import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { generateKeyPair, open, seal, SealedError } from '../src/remote/sealed.js';
import { applyPinOutcome, MAX_WRONG_PINS, pinEnforcedFor, processRequest, type RemoteDeps, type RemoteRequest, type RemoteState } from '../src/remote/remote-signing.js';
import type { Certificate } from '../src/certificates/macos.js';

const sha = (b: Buffer) => createHash('sha256').update(b).digest('hex');
const keys = generateKeyPair();
const token: Certificate = { id: 'AA11', subject: 'CN=Exemplu Semnatar', issuer: 'CN=Exemplu CA', notAfter: null, source: 'pkcs11', kind: 'token' };
const pdfA = Buffer.from('%PDF-1.7 contract');
const pdfB = Buffer.from('%PDF-1.7 anexa');
const NOW = Date.parse('2027-02-01T10:00:00Z');
const rest = { v: 1 as const, requestId: 'r', exp: 1, certificateId: 'AA11', visible: false, placement: null };

function request(over: Partial<RemoteRequest> = {}, sealedOver: Partial<Parameters<typeof seal>[0]> = {}, key = keys.publicKey): RemoteRequest {
  const documents = over.documents ?? [
    { id: 'd1', name: 'contract.pdf', sha256: sha(pdfA), size: pdfA.length },
    { id: 'd2', name: 'anexa.pdf', sha256: sha(pdfB), size: pdfB.length },
  ];
  return {
    id: 'req-1', certificateId: 'aa11', placement: null, visible: false,
    expiresAt: new Date(NOW + 120_000).toISOString(),
    documents,
    sealed: seal({ v: 1, requestId: 'req-1', pin: '4321', hashes: documents.map((d) => d.sha256), exp: Math.floor((NOW + 120_000) / 1000), certificateId: 'AA11', visible: false, placement: null, ...sealedOver }, key),
    ...over,
  };
}

function deps(over: Partial<RemoteDeps> = {}): RemoteDeps & { signedWith: string[]; uploaded: string[] } {
  const signedWith: string[] = [];
  const uploaded: string[] = [];
  return {
    secretKey: keys.secretKey,
    certificates: [token],
    now: () => NOW,
    download: async (doc) => (doc.id === 'd1' ? pdfA : pdfB),
    upload: async (doc) => { uploaded.push(doc.id); },
    sign: async (pdf, _cert, pin) => { signedWith.push(pin); return Buffer.concat([pdf, Buffer.from(' signed')]); },
    signedWith, uploaded,
    ...over,
  };
}

describe('the sealed PIN envelope', () => {
  it('opens only with the key it was sealed to', () => {
    const sealed = seal({ ...rest, pin: '1234', hashes: ['a'.repeat(64)] }, keys.publicKey);
    assert.equal(open(sealed, keys.secretKey).pin, '1234');
    assert.throws(() => open(sealed, generateKeyPair().secretKey), SealedError);
  });

  it('refuses an altered or malformed envelope', () => {
    const sealed = Buffer.from(seal({ ...rest, pin: '1234', hashes: [] }, keys.publicKey), 'base64');
    sealed[sealed.length - 1] ^= 1;
    assert.throws(() => open(sealed.toString('base64'), keys.secretKey), SealedError);
    assert.throws(() => open('AAAA', keys.secretKey), /too short/);
    const badHash = seal({ ...rest, pin: '1234', hashes: ['xyz'] }, keys.publicKey);
    assert.throws(() => open(badHash, keys.secretKey), /malformed/);
  });

  it('never repeats: the same message seals to different bytes', () => {
    const p = { v: 1 as const, requestId: 'r', pin: '1234', hashes: [], exp: 1 };
    assert.notEqual(seal(p, keys.publicKey), seal(p, keys.publicKey));
  });
});

describe('a remote request', () => {
  it('signs every confirmed document with the PIN from the envelope', async () => {
    const d = deps();
    const result = await processRequest(request(), d);
    assert.equal(result.state, 'signed');
    assert.deepEqual(result.documents.map((x) => x.outcome), ['signed', 'signed']);
    assert.deepEqual(d.signedWith, ['4321', '4321']);
    assert.deepEqual(d.uploaded, ['d1', 'd2']);
    assert.equal(result.documents[0].sha256, sha(Buffer.concat([pdfA, Buffer.from(' signed')])));
  });

  it('is void after its deadline, and so is an old confirmation', async () => {
    const d = deps();
    assert.equal((await processRequest(request({ expiresAt: new Date(NOW - 1).toISOString() }), d)).failure, 'expired');
    assert.equal((await processRequest(request({}, { exp: Math.floor(NOW / 1000) - 5 }), d)).failure, 'expired');
    assert.deepEqual(d.signedWith, []);
  });

  it('refuses a PIN entered for another request or sealed to another agent', async () => {
    const d = deps();
    assert.equal((await processRequest(request({}, { requestId: 'req-9' }), d)).failure, 'mismatch');
    assert.equal((await processRequest(request({}, {}, generateKeyPair().publicKey), d)).failure, 'envelope');
    assert.deepEqual(d.signedWith, []);
  });

  it('refuses a document that was not confirmed on the device', async () => {
    const d = deps();
    // The relay adds a third document to the list.
    const extra = request();
    extra.documents.push({ id: 'd3', name: 'altceva.pdf', sha256: 'c'.repeat(64), size: 10 });
    const result = await processRequest(extra, d);
    assert.equal(result.failure, 'mismatch');
    assert.deepEqual(result.documents.map((x) => x.outcome), ['skipped', 'skipped', 'skipped']);
    assert.deepEqual(d.signedWith, []);
  });

  it('refuses bytes that differ from the confirmed hash, before the token is touched', async () => {
    const d = deps({ download: async () => Buffer.from('%PDF-1.7 alt document') });
    const result = await processRequest(request(), d);
    assert.equal(result.failure, 'mismatch');
    assert.deepEqual(result.documents.map((x) => x.outcome), ['failed', 'skipped']);
    assert.deepEqual(d.signedWith, []);
  });

  it('needs the certificate present, and one that signs with a PIN', async () => {
    assert.equal((await processRequest(request(), deps({ certificates: [] }))).failure, 'certificate-missing');
    const cloud = { ...token, kind: 'cloud' as const };
    assert.equal((await processRequest(request(), deps({ certificates: [cloud] }))).failure, 'certificate-unsupported');
  });

  it('stops at a wrong PIN: one attempt, the rest untouched', async () => {
    let attempts = 0;
    const d = deps({ sign: async () => { attempts++; throw new Error('CKR_PIN_INCORRECT'); } });
    const result = await processRequest(request(), d);
    assert.equal(result.failure, 'wrong-pin');
    assert.equal(attempts, 1);
    assert.deepEqual(result.documents.map((x) => x.outcome), ['failed', 'skipped']);
  });

  it('takes the certificate and the placement from under the seal, not from the server', async () => {
    const other: Certificate = { ...token, id: 'BB22' };
    const d = deps({ certificates: [token, other] });
    // The relay asks for another certificate than the one the person chose.
    assert.equal((await processRequest(request({ certificateId: 'bb22' }), d)).failure, 'mismatch');
    assert.deepEqual(d.signedWith, []);

    const placements: unknown[] = [];
    const sealedBox = { page: 1, x: 0.1, y: 0.1, width: 0.3, height: 0.1 };
    const seen = deps({ sign: async (pdf, _c, _p, o) => { placements.push(o.placement); return pdf; } });
    // The relay sends its own box and flips "visible"; the sealed values win.
    await processRequest(request({ visible: false, placement: { page: 1, x: 0, y: 0, width: 1, height: 1 } as never }, { visible: true, placement: sealedBox }), seen);
    assert.deepEqual(placements, [sealedBox, sealedBox]);
    const hidden = deps({ sign: async (pdf, _c, _p, o) => { placements.push(o.placement); return pdf; } });
    await processRequest(request({ visible: true, placement: sealedBox as never }), hidden);
    assert.deepEqual(placements.slice(2), [null, null]);
  });

  it('refuses a certificate whose signer cannot hand the PIN to the key', async () => {
    const d = deps({ pinEnforced: () => false });
    assert.equal((await processRequest(request(), d)).failure, 'certificate-unsupported');
    assert.deepEqual(d.signedWith, []);
    const late = await processRequest(request(), deps({ sign: async () => { throw new Error('PIN_NOT_APPLIED: no'); } }));
    assert.equal(late.failure, 'certificate-unsupported');
  });

  it('on macOS offers only PKCS#11 certificates, never Keychain ones', () => {
    assert.equal(pinEnforcedFor({ source: 'keychain', kind: 'token' }, 'darwin'), false);
    assert.equal(pinEnforcedFor({ source: 'pkcs11', kind: 'token' }, 'darwin'), true);
    assert.equal(pinEnforcedFor({ source: 'windows-store', kind: 'token' } as never, 'win32'), true);
    assert.equal(pinEnforcedFor({ source: 'windows-store', kind: 'software' } as never, 'win32'), false);
  });

  it('stops when the deadline passes between two documents', async () => {
    let t = NOW;
    const d = deps({ now: () => t, sign: async (pdf) => { t = NOW + 200_000; return pdf; } });
    const result = await processRequest(request(), d);
    assert.equal(result.failure, 'expired');
    assert.deepEqual(result.documents.map((x) => x.outcome), ['signed', 'failed']);
  });

  it('refuses a document larger than the limit, whatever size the server announced', async () => {
    const big = Buffer.alloc(20 * 1024 * 1024 + 1, 0x20);
    const d = deps({ download: async () => big });
    const result = await processRequest(request({ documents: [{ id: 'd1', name: 'mare.pdf', sha256: sha(big), size: 10 }] }), d);
    assert.equal(result.failure, 'too-large');
    assert.deepEqual(d.signedWith, []);
  });

  it('refuses a PIN that is not plain printable text', () => {
    for (const pin of ['$(calc) x', 'ab', 'a\"b`c d', 'p\u0131n1234', 'x'.repeat(65)]) {
      assert.throws(() => open(seal({ ...rest, pin, hashes: [] }, keys.publicKey), keys.secretKey), SealedError, pin);
    }
    assert.equal(open(seal({ ...rest, pin: 'a$b"c`d;1', hashes: [] }, keys.publicKey), keys.secretKey).pin, 'a$b"c`d;1');
  });

  it('reports a failed download or upload without signing the rest', async () => {
    const down = await processRequest(request(), deps({ download: async () => { throw new Error('HTTP 500'); } }));
    assert.equal(down.failure, 'download');
    const up = await processRequest(request(), deps({ upload: async () => { throw new Error('HTTP 500'); } }));
    assert.equal(up.failure, 'upload');
    assert.deepEqual(up.documents.map((x) => x.outcome), ['failed', 'skipped']);
  });
});

describe('the wrong-PIN lock', () => {
  const base: RemoteState = { enabled: true, agentId: 'a', apiBase: 'https://api.storno.ro', companyId: null, organizationId: null, apiTokenId: null, publicKey: 'k', wrongPins: 0, pinFailures: {}, lockedAt: null, handled: [], lastSeenAt: null, lastError: null, lastSignedAt: null };
  const wrong = { state: 'failed' as const, failure: 'wrong-pin' as const, documents: [{ id: 'd1', outcome: 'failed' as const }] };
  const good = { state: 'signed' as const, documents: [{ id: 'd1', outcome: 'signed' as const }] };

  it('locks before the token would block', () => {
    assert.equal(MAX_WRONG_PINS, 2);
    const first = applyPinOutcome(base, wrong, 'aa11');
    assert.equal(first.locked, false);
    assert.equal(first.state.wrongPins, 1);
    const second = applyPinOutcome(first.state, wrong, 'AA11');
    assert.equal(second.locked, true);
    assert.ok(second.state.lockedAt);
  });

  it('a signature clears the count of its own certificate only', () => {
    const one = applyPinOutcome(base, wrong, 'AA11').state;
    assert.equal(applyPinOutcome(one, good, 'AA11').state.wrongPins, 0);
    assert.equal(applyPinOutcome(one, { state: 'failed', failure: 'download', documents: [] }, 'AA11').state.wrongPins, 1);
    // Another token signing in between does not hide the wrong PIN on this one.
    const other = applyPinOutcome(one, good, 'BB22').state;
    assert.equal(other.pinFailures.AA11, 1);
    assert.equal(applyPinOutcome(other, wrong, 'AA11').locked, true);
  });

  it('counts a signer failure it cannot read as a wrong PIN', () => {
    const unclear = { state: 'failed' as const, failure: 'signing' as const, documents: [{ id: 'd1', outcome: 'failed' as const }] };
    const first = applyPinOutcome(base, unclear, 'AA11');
    assert.equal(first.locked, false);
    assert.equal(applyPinOutcome(first.state, unclear, 'AA11').locked, true);
  });
});
