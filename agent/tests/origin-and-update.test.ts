/**
 * Origin allowlist and update checksum checks.
 *
 * Run: npx tsx --test tests/origin-and-update.test.ts
 */

import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { createHash } from 'node:crypto';
import { isOriginAllowed } from '../src/origin.js';
import { parseSha256Digest, sha256FromChecksums, sha256OfFile } from '../src/updater.js';

const DEFAULTS = ['https://app.storno.ro', 'https://localhost:3000', 'http://localhost:3000'];

describe('isOriginAllowed', () => {
  it('accepts the listed origins', () => {
    assert.equal(isOriginAllowed('https://app.storno.ro', DEFAULTS), true);
    assert.equal(isOriginAllowed('http://localhost:3000', DEFAULTS), true);
  });

  it('refuses a host that only starts with an allowed origin', () => {
    assert.equal(isOriginAllowed('https://app.storno.ro.example.net', DEFAULTS), false);
    assert.equal(isOriginAllowed('https://app.storno.rom', DEFAULTS), false);
    assert.equal(isOriginAllowed('http://localhost:30000', DEFAULTS), false);
    assert.equal(isOriginAllowed('https://app.storno.ro@example.net', DEFAULTS), false);
  });

  it('refuses another scheme, the null origin and junk', () => {
    assert.equal(isOriginAllowed('http://app.storno.ro', DEFAULTS), false);
    assert.equal(isOriginAllowed('null', DEFAULTS), false);
    assert.equal(isOriginAllowed('', DEFAULTS), false);
  });

  it('keeps self-hosted entries working: trailing slash, upper case, any port for a portless entry', () => {
    assert.equal(isOriginAllowed('https://facturi.example.ro', ['https://Facturi.example.ro/']), true);
    assert.equal(isOriginAllowed('https://facturi.example.ro:8443', ['https://facturi.example.ro']), true);
    assert.equal(isOriginAllowed('http://localhost:8901', ['http://localhost']), true);
    assert.equal(isOriginAllowed('http://localhost.example.net', ['http://localhost']), false);
  });
});

describe('update checksum', () => {
  const hash = 'a'.repeat(64);

  it('reads the GitHub asset digest', () => {
    assert.equal(parseSha256Digest(`sha256:${hash}`), hash);
    assert.equal(parseSha256Digest(`sha256:${hash.toUpperCase()}`), hash);
    assert.equal(parseSha256Digest('sha512:abc'), null);
    assert.equal(parseSha256Digest(undefined), null);
  });

  it('finds a file in sha256sum output by exact name', () => {
    const sums = `${'b'.repeat(64)}  storno-agent-macos-arm64.zip\n${hash}  storno-agent-macos-arm64\n${'c'.repeat(64)} *storno-agent-win-x64.exe\n`;
    assert.equal(sha256FromChecksums(sums, 'storno-agent-macos-arm64'), hash);
    assert.equal(sha256FromChecksums(sums, 'storno-agent-win-x64.exe'), 'c'.repeat(64));
    assert.equal(sha256FromChecksums(sums, 'storno-agent-linux-x64'), null);
  });

  it('hashes a downloaded file', async () => {
    const file = join(mkdtempSync(join(tmpdir(), 'agent-test-')), 'binary');
    writeFileSync(file, 'new agent binary');
    assert.equal(await sha256OfFile(file), createHash('sha256').update('new agent binary').digest('hex'));
  });
});
