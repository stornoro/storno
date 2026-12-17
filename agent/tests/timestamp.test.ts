/**
 * The trusted timestamp added to a CMS signature. No network: the token is a
 * stand-in, and openssl reads the patched blob back.
 */

import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { createHash } from 'node:crypto';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { attachTimestamp, der, derLength, newNonce, signatureValue, timestampRequest, timestampToken, TimestampError } from '../src/signing/timestamp.js';

const hasOpenssl = spawnSync('openssl', ['version']).status === 0;
let dir = '';
let cms: Buffer;
const data = Buffer.from('un document de proba');

before(() => {
  dir = mkdtempSync(join(tmpdir(), 'storno-ts-test-'));
  if (!hasOpenssl) return;
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=Exemplu Semnatar/O=EXEMPLU SRL',
    '-keyout', join(dir, 'key.pem'), '-out', join(dir, 'cert.pem')], { stdio: 'ignore' });
  writeFileSync(join(dir, 'data.bin'), data);
  cms = execFileSync('openssl', ['cms', '-sign', '-binary', '-md', 'sha256', '-outform', 'DER',
    '-signer', join(dir, 'cert.pem'), '-inkey', join(dir, 'key.pem'), '-in', join(dir, 'data.bin')], { maxBuffer: 1 << 20 });
});

after(() => { if (dir) rmSync(dir, { recursive: true, force: true }); });

describe('DER helpers', () => {
  it('encodes short and long lengths', () => {
    assert.deepEqual([...derLength(5)], [5]);
    assert.deepEqual([...derLength(200)], [0x81, 200]);
    assert.deepEqual([...derLength(70000)], [0x83, 0x01, 0x11, 0x70]);
    assert.equal(der(0x04, Buffer.alloc(300)).length, 304);
  });
});

/** A TimeStampToken shaped like a real one, without a signature: enough for the checks made on receipt. */
function fakeToken(hash: Buffer, nonce?: Buffer): Buffer {
  const oid = (hex: string) => der(0x06, Buffer.from(hex, 'hex'));
  const tstInfo = der(0x30,
    der(0x02, Buffer.from([1])),
    oid('2a0304'),
    der(0x30, der(0x30, oid('608648016503040201'), der(0x05)), der(0x04, hash)),
    der(0x02, Buffer.from([0x2a])),
    der(0x18, Buffer.from('20270201103000Z')),
    ...(nonce ? [der(0x02, nonce)] : []),
  );
  const signedData = der(0x30,
    der(0x02, Buffer.from([3])),
    der(0x31),
    der(0x30, oid('2a864886f70d0109100104'), der(0xa0, der(0x04, tstInfo))),
    der(0x31),
  );
  return der(0x30, oid('2a864886f70d010702'), der(0xa0, signedData));
}
const granted = (token: Buffer) => der(0x30, der(0x30, der(0x02, Buffer.from([0]))), token);

describe('timestamp request and answer', () => {
  it('builds a request over a SHA-256 hash with a positive nonce', () => {
    const hash = createHash('sha256').update('x').digest();
    const nonce = newNonce();
    assert.ok(nonce[0] > 0 && nonce[0] < 0x80);
    const req = timestampRequest(hash, nonce);
    assert.equal(req[0], 0x30);
    assert.ok(req.includes(hash));
    assert.ok(req.includes(Buffer.concat([Buffer.from([0x02, 0x08]), nonce])));
    assert.ok(req.subarray(-3).equals(Buffer.from('0101ff', 'hex'))); // certReq TRUE
  });

  it('takes the token of a granted answer that is over our hash and carries our nonce', () => {
    const hash = createHash('sha256').update('x').digest();
    const nonce = newNonce();
    const token = fakeToken(hash, nonce);
    assert.ok(timestampToken(granted(token), hash, nonce).equals(token));
  });

  it('refuses a rejection, another hash, another nonce and a malformed token', () => {
    const hash = createHash('sha256').update('x').digest();
    const nonce = newNonce();
    const rejected = der(0x30, der(0x30, der(0x02, Buffer.from([2]))));
    assert.throws(() => timestampToken(rejected, hash, nonce), /refused/);
    assert.throws(() => timestampToken(granted(fakeToken(Buffer.alloc(32, 7), nonce)), hash, nonce), /not over this signature/);
    assert.throws(() => timestampToken(granted(fakeToken(hash, newNonce())), hash, nonce), /does not answer this request/);
    assert.throws(() => timestampToken(granted(fakeToken(hash)), hash, nonce), /does not answer this request/);
    // Our hash somewhere inside is not enough: the structure has to be a token.
    assert.throws(() => timestampToken(granted(der(0x30, der(0x04, hash))), hash, nonce), /malformed/);
  });
});

describe('attaching the token', { skip: !hasOpenssl }, () => {
  it('finds the signature value of the signer', () => {
    assert.equal(signatureValue(cms).length, 256); // RSA 2048
  });

  it('adds the token as an unsigned attribute and leaves the signature verifiable', () => {
    const token = der(0x30, der(0x06, Buffer.from('2a864886f70d010702', 'hex')), der(0xa0, der(0x30, der(0x04, Buffer.alloc(900, 1)))));
    const stamped = attachTimestamp(cms, token);
    assert.ok(stamped.length > cms.length + token.length);
    assert.ok(stamped.includes(token));

    const file = join(dir, 'stamped.der');
    writeFileSync(file, stamped);
    const printed = spawnSync('openssl', ['cms', '-cmsout', '-print', '-inform', 'DER', '-in', file], { encoding: 'utf-8' });
    assert.equal(printed.status, 0, printed.stderr);
    assert.match(printed.stdout, /unsignedAttrs:[\s\S]*id-smime-aa-timeStampToken/);
    const verify = spawnSync('openssl', ['cms', '-verify', '-binary', '-noverify', '-inform', 'DER', '-in', file,
      '-content', join(dir, 'data.bin'), '-out', join(dir, 'out.bin')], { encoding: 'utf-8' });
    assert.equal(verify.status, 0, verify.stderr);
  });

  it('refuses a second token and a blob that is not CMS', () => {
    const token = der(0x30, der(0x04, Buffer.alloc(8)));
    assert.throws(() => attachTimestamp(attachTimestamp(cms, token), token), /already has unsigned attributes/);
    assert.throws(() => attachTimestamp(Buffer.from('3003020101', 'hex'), token), TimestampError);
  });
});
