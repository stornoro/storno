/**
 * The placement panel's routes: who may open a session, what a page may reach.
 *
 * HOME points at a temporary folder before the agent modules load, so the IPC
 * token and signing.json of the real user are never touched.
 *
 * Run: npx tsx --test tests/ui-routes.test.ts
 */

import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { createServer, type Server } from 'node:http';
import { mkdtempSync, rmSync, writeFileSync, readFileSync, existsSync, statSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import type { AddressInfo } from 'node:net';
import { PDFDocument } from 'pdf-lib';

const home = mkdtempSync(join(tmpdir(), 'storno-ui-home-'));
process.env.HOME = home;
process.env.USERPROFILE = home;

const { handleUiRequest, ownOrigin, placementFrom } = await import('../src/ui/routes.js');
const { rotateIpcToken, readIpcToken } = await import('../src/ui/sessions.js');
const { loadConfig } = await import('../src/config.js');
const { loadPreferences, quickPlacement } = await import('../src/signing/preferences.js');

const config = loadConfig();
let server: Server;
let base = '';
let token = '';
let docs = '';
let sid = '';

const call = (path: string, init: RequestInit = {}) => fetch(base + path, init);
const post = (path: string, body: unknown, headers: Record<string, string> = {}) =>
  call(path, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Storno-Agent': '1', ...headers }, body: JSON.stringify(body) });

before(async () => {
  docs = mkdtempSync(join(tmpdir(), 'storno-ui-docs-'));
  const doc = await PDFDocument.create();
  doc.addPage([595, 842]);
  const pdf = Buffer.from(await doc.save());
  writeFileSync(join(docs, 'contract.pdf'), pdf);
  writeFileSync(join(docs, 'anexa.pdf'), pdf);
  writeFileSync(join(docs, 'note.txt'), 'x');

  token = rotateIpcToken();
  server = createServer((req, res) => {
    if (!handleUiRequest(req, res, config)) { res.writeHead(418); res.end('not ui'); }
  });
  await new Promise<void>((r) => server.listen(0, '127.0.0.1', r));
  base = `http://127.0.0.1:${(server.address() as AddressInfo).port}`;
});

after(() => {
  server?.close();
  rmSync(home, { recursive: true, force: true });
  rmSync(docs, { recursive: true, force: true });
});

describe('opening a session', () => {
  it('keeps the IPC token private to the user', () => {
    assert.equal(readIpcToken(), token);
    if (process.platform !== 'win32') assert.equal(statSync(join(home, '.storno-agent', 'ipc-token')).mode & 0o777, 0o600);
  });

  it('refuses callers without the token, with a wrong token, or with an Origin', async () => {
    const body = { paths: [docs] };
    assert.equal((await post('/ui/sessions', body)).status, 403);
    assert.equal((await post('/ui/sessions', body, { 'X-Storno-Ipc': 'f'.repeat(64) })).status, 403);
    assert.equal((await post('/ui/sessions', body, { 'X-Storno-Ipc': token, Origin: 'https://app.storno.ro' })).status, 403);
    assert.equal((await post('/ui/sessions', body, { 'X-Storno-Ipc': token, Origin: ownOrigin(config) })).status, 403);
  });

  it('opens a session for the PDFs of a folder', async () => {
    const res = await post('/ui/sessions', { paths: [docs] }, { 'X-Storno-Ipc': token });
    assert.equal(res.status, 200);
    const data = await res.json() as { id: string; url: string; files: number };
    assert.match(data.id, /^[a-f0-9]{48}$/);
    assert.equal(data.url, `${ownOrigin(config)}/ui/sign/${data.id}`);
    assert.equal(data.files, 2);
    sid = data.id;
  });

  it('answers 400 when there is nothing to sign', async () => {
    assert.equal((await post('/ui/sessions', { paths: [join(docs, 'note.txt')] }, { 'X-Storno-Ipc': token })).status, 400);
    assert.equal((await post('/ui/sessions', { paths: 'x' }, { 'X-Storno-Ipc': token })).status, 400);
  });

  it('gathers quick-sign calls that arrive together into one panel', async () => {
    // A file manager that starts one process per selected file sends one call per file.
    const quick = (file: string) => post('/ui/quick-sign', { paths: [join(docs, file)] }, { 'X-Storno-Ipc': token })
      .then((r) => r.json() as Promise<{ mode: string; url?: string; files?: number; reason?: string }>);
    const answers = await Promise.all([quick('contract.pdf'), quick('anexa.pdf')]);
    const panels = answers.filter((a) => a.mode === 'panel');
    assert.equal(panels.length, 1);
    assert.equal(panels[0].reason, 'no-preference');
    assert.equal(panels[0].files, 2);
    assert.equal(answers.filter((a) => a.mode === 'joined').length, 1);

    const id = panels[0].url!.split('/').pop()!;
    const session = await (await call(`/ui/sessions/${id}`)).json() as { files: Array<{ name: string }> };
    assert.deepEqual(session.files.map((f) => f.name).sort(), ['anexa.pdf', 'contract.pdf']);
  });

  it('keeps quick signing for programs on this computer', async () => {
    assert.equal((await post('/ui/quick-sign', { paths: [docs] })).status, 403);
    assert.equal((await post('/ui/quick-sign', { paths: [docs] }, { 'X-Storno-Ipc': token, Origin: 'https://example.com' })).status, 403);
  });
});

describe('what the page can reach', () => {
  it('serves the page with a strict content policy, for any well-formed session id', { skip: !existsSync(new URL('../src/ui/sign.html', import.meta.url)) && 'sign.html not built yet' }, async () => {
    const res = await call(`/ui/sign/${sid}`);
    assert.equal(res.status, 200);
    assert.match(res.headers.get('content-type')!, /text\/html/);
    const csp = res.headers.get('content-security-policy')!;
    assert.match(csp, /default-src 'self'/);
    assert.match(csp, /frame-ancestors 'none'/);
    assert.doesNotMatch(csp, /script-src[^;]*unsafe/);
    assert.equal((await call('/ui/sign/not-a-session')).status, 404);
  });

  it('serves pdf.js and nothing outside the asset list', async () => {
    const res = await call('/ui/assets/pdf.min.mjs');
    assert.equal(res.status, 200);
    assert.match(res.headers.get('content-type')!, /javascript/);
    for (const bad of ['/ui/assets/..%2f..%2fpackage.json', '/ui/assets/routes.ts', '/ui/assets/sign.html', '/ui/assets/']) {
      assert.equal((await call(bad)).status, 404, bad);
    }
  });

  it('describes the session without exposing anything but its files', async () => {
    const data = await (await call(`/ui/sessions/${sid}`)).json() as { files: Array<{ index: number; name: string; size: number; folder: string }>; preferences: { confirmed: boolean; suffix: string }; certificates: unknown[]; certificatesLoading: boolean; box: { width: number } };
    assert.deepEqual(data.files.map((f) => f.name), ['anexa.pdf', 'contract.pdf']);
    assert.equal(data.files[0].folder, docs);
    assert.equal(data.preferences.confirmed, false);
    assert.equal(data.preferences.suffix, '-semnat');
    assert.deepEqual(data.certificates, []);
    assert.equal(data.certificatesLoading, true); // no discovery ran in this test process
    assert.equal(data.box.width, 0.27);
  });

  it('returns the bytes of a session file and 404 past the list', async () => {
    const res = await call(`/ui/sessions/${sid}/files/1`);
    assert.equal(res.status, 200);
    assert.equal(res.headers.get('content-type'), 'application/pdf');
    assert.ok(Buffer.from(await res.arrayBuffer()).equals(readFileSync(join(docs, 'contract.pdf'))));
    assert.equal((await call(`/ui/sessions/${sid}/files/2`)).status, 404);
    assert.equal((await call(`/ui/sessions/${sid}/files/-1`)).status, 404);
  });

  it('refuses another site, even with a valid session id', async () => {
    assert.equal((await call(`/ui/sessions/${sid}`, { headers: { Origin: 'https://app.storno.ro' } })).status, 403);
    assert.equal((await call(`/ui/sessions/${sid}/files/0`, { headers: { 'Sec-Fetch-Site': 'cross-site' } })).status, 403);
    assert.equal((await post(`/ui/sessions/${sid}/sign`, { index: 0 }, { Origin: 'https://evil.example' })).status, 403);
    assert.equal((await call(`/ui/sessions/${sid}`, { headers: { Origin: ownOrigin(config), 'Sec-Fetch-Site': 'same-origin' } })).status, 200);
  });

  it('needs the agent header on every POST', async () => {
    const res = await call(`/ui/sessions/${sid}/preferences`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: '{}' });
    assert.equal(res.status, 403);
  });

  it('answers 404 for an unknown session', async () => {
    assert.equal((await call(`/ui/sessions/${'0'.repeat(48)}`)).status, 404);
  });

  it('does not sign with a certificate it cannot see', async () => {
    const res = await post(`/ui/sessions/${sid}/sign`, { index: 0, certificateId: 'ABCDEF', pin: '0000', placement: quickPlacement('bottom-left') });
    assert.equal(res.status, 400);
    assert.ok(!existsSync(join(docs, 'anexa-semnat.pdf')));
  });

  it('saves the chosen placement as the preference', async () => {
    const res = await post(`/ui/sessions/${sid}/preferences`, { certificateId: 'ABCDEF', visible: true, placement: { page: 'first', x: 0.05, y: 0.04, width: 0.27, height: 0.095 } });
    assert.equal(res.status, 200);
    const saved = loadPreferences();
    assert.equal(saved.confirmed, true);
    assert.equal(saved.certificateId, 'ABCDEF');
    assert.equal(saved.placement.page, 'first');
    assert.equal(saved.placement.x, 0.05);
    assert.ok(existsSync(join(home, '.storno-agent', 'signing.json')));
  });

  it('closes a session', async () => {
    assert.equal((await post(`/ui/sessions/${sid}/close`, {})).status, 200);
    assert.equal((await call(`/ui/sessions/${sid}`)).status, 404);
  });

  it('leaves other URLs to the main router', async () => {
    assert.equal((await call('/health')).status, 418);
  });
});

describe('placementFrom', () => {
  it('falls back to the saved placement on malformed input and clamps the rest', () => {
    const saved = quickPlacement('bottom-right');
    assert.deepEqual(placementFrom(null, saved), saved);
    assert.deepEqual(placementFrom('x', saved), saved);
    const p = placementFrom({ page: 2, x: 5, y: -1, width: 0.27, height: 0.095 }, saved);
    assert.equal(p.page, 2);
    assert.ok(p.x + p.width <= 1.0001);
    assert.equal(p.y, 0);
  });
});
