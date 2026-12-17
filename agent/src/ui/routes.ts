/**
 * HTTP routes of the placement panel, all under /ui/.
 *
 *   POST /ui/sessions                    local programs only (IPC token): {paths} -> {id, url}
 *   POST /ui/quick-sign                  local programs only (IPC token): sign with the saved preference,
 *                                        or answer with a panel URL when something must be chosen first
 *   GET  /ui/sign/<sid>                  the page
 *   GET  /ui/assets/<file>               page assets and pdf.js
 *   GET  /ui/sessions/<sid>              files, saved preference, certificates
 *   GET  /ui/sessions/<sid>/files/<i>    the PDF, for the preview
 *   POST /ui/sessions/<sid>/sign         sign one file of the session
 *   POST /ui/sessions/<sid>/preferences  remember certificate and placement
 *   POST /ui/sessions/<sid>/reveal       show a signed copy in the file manager
 *
 * These routes are answered before the web app's CORS rules and have their own:
 * a browser request must come from the agent's own page. See sessions.ts for
 * why creating a session needs the IPC token.
 */

import type { IncomingMessage, ServerResponse } from 'node:http';
import { execFile } from 'node:child_process';
import { createReadStream, existsSync, statSync } from 'node:fs';
import { platform } from 'node:os';
import { dirname } from 'node:path';
import { loadConfig, type AgentConfig } from '../config.js';
import { getCachedCertificates, freshCertificates } from '../certificates/cache.js';
import { certificateKind } from '../certificates/discovery.js';
import { isPinlessKind } from '../certificates/kinds.js';
import { getStoredPin, hasStoredPin } from '../pin-store.js';
import { BOX, loadPreferences, savePreferences, sanitizePreferences } from '../signing/preferences.js';
import { normalizePlacement, type SignaturePlacement } from '../signing/pdf-prepare.js';
import { collectFiles, outputPathFor, signFiles, signatureLines, type SignFilesOptions } from '../signing/sign-files.js';
import { TLS_HOSTNAME } from '../tls.js';
import { readUiAsset } from './assets.js';
import { notify } from './notify.js';
import { closeSession, createSession, folderOf, getSession, ipcTokenMatches, MAX_SESSION_FILES, type SignSession } from './sessions.js';

const MAX_JSON_BYTES = 256 * 1024;

const PAGE_HEADERS = {
  'Content-Security-Policy': "default-src 'self'; img-src 'self' data: blob:; style-src 'self' 'unsafe-inline'; worker-src 'self' blob:; connect-src 'self'; frame-ancestors 'none'; base-uri 'none'; form-action 'none'",
  'X-Content-Type-Options': 'nosniff',
  'Referrer-Policy': 'no-referrer',
  'Cache-Control': 'no-store',
};

function send(res: ServerResponse, status: number, body: unknown): void {
  const payload = JSON.stringify(body);
  res.writeHead(status, { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(payload), 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' });
  res.end(payload);
}

function readJson(req: IncomingMessage): Promise<Record<string, unknown>> {
  return new Promise((resolve, reject) => {
    const chunks: Buffer[] = [];
    let size = 0;
    req.on('data', (c: Buffer) => {
      size += c.length;
      if (size > MAX_JSON_BYTES) { reject(new Error('too large')); req.destroy(); return; }
      chunks.push(c);
    });
    req.on('end', () => {
      try {
        const parsed = JSON.parse(Buffer.concat(chunks).toString('utf-8') || '{}');
        resolve(parsed && typeof parsed === 'object' ? parsed : {});
      } catch (err) {
        reject(err as Error);
      }
    });
    req.on('error', reject);
  });
}

/** The agent's own origin, the only one a browser may call these routes from. */
export function ownOrigin(config: AgentConfig): string {
  return `https://${TLS_HOSTNAME}:${config.port}`;
}

/** Read the placement a page sent; anything malformed becomes the saved preference's value. */
export function placementFrom(raw: unknown, fallback: SignaturePlacement): SignaturePlacement {
  return sanitizePreferences({ placement: raw && typeof raw === 'object' ? raw : fallback }).placement;
}

function sessionView(session: SignSession) {
  const cache = getCachedCertificates();
  const two = (n: number) => String(n).padStart(2, '0');
  return {
    files: session.files.map((f, index) => ({ index, name: f.name, size: f.size, folder: folderOf(f) })),
    preferences: loadPreferences(),
    certificates: cache.certificates.map((c) => {
      const { lines, name } = signatureLines(c);
      const expires = c.notAfter ? new Date(c.notAfter) : null;
      return {
        id: c.id,
        name,
        organization: c.subject.match(/\(([^)]+)\)\s*$/)?.[1]?.trim() ?? null,
        issuer: c.issuer,
        kind: c.kind ?? 'token',
        pinStored: isPinlessKind(c.kind) ? false : hasStoredPin(c.id),
        expires: expires && !isNaN(expires.getTime()) ? `${expires.getFullYear()}-${two(expires.getMonth() + 1)}-${two(expires.getDate())}` : null,
        lines,
      };
    }),
    certificatesLoading: cache.refreshedAt === null,
    box: BOX,
  };
}

async function handleCreate(req: IncomingMessage, res: ServerResponse, config: AgentConfig): Promise<void> {
  // A browser always sends Origin on a cross-site POST; no local caller does.
  if (req.headers['origin'] || !ipcTokenMatches(req.headers['x-storno-ipc'] as string | undefined)) {
    send(res, 403, { error: 'Only programs on this computer can open a signing session' });
    return;
  }
  let body: Record<string, unknown>;
  try { body = await readJson(req); } catch { send(res, 400, { error: 'Invalid JSON' }); return; }
  const paths = Array.isArray(body.paths) ? body.paths.filter((p): p is string => typeof p === 'string' && p.length > 0) : [];
  const { files } = collectFiles(paths, loadPreferences().suffix);
  const pdfs = files.filter((f) => f.toLowerCase().endsWith('.pdf'));
  if (pdfs.length === 0) { send(res, 400, { error: 'Niciun fișier PDF de semnat.' }); return; }
  if (pdfs.length > MAX_SESSION_FILES) { send(res, 400, { error: `Prea multe documente (${pdfs.length}). Maximum ${MAX_SESSION_FILES} o dată.` }); return; }
  const session = createSession(pdfs);
  console.log(`[ui] signing session opened for ${pdfs.length} file(s)`);
  send(res, 200, { id: session.id, url: `${ownOrigin(config)}/ui/sign/${session.id}`, files: pdfs.length });
}

/** Why one-click signing cannot run yet, or null when it can. */
export function quickSignBlocker(prefs: { confirmed: boolean; certificateId: string | null }, certs: Array<{ id: string; kind?: string }>, hasPin: (id: string) => boolean): string | null {
  if (!prefs.confirmed) return 'no-preference';
  const cert = certs.find((c) => c.id.toUpperCase() === (prefs.certificateId ?? '').toUpperCase());
  if (!cert) return 'certificate-unavailable';
  if (!isPinlessKind(cert.kind as never) && !hasPin(cert.id)) return 'pin-not-stored';
  return null;
}

/**
 * The server keeps the configuration it read at start. The time-stamping authority can be set
 * from the command line while the agent runs, so it is read again for each signing.
 */
function withCurrentTimestampUrl(config: AgentConfig): AgentConfig {
  try { return { ...config, timestampUrl: loadConfig().timestampUrl ?? null }; } catch { return config; }
}

type QuickAnswer = { status: number; body: Record<string, unknown> };

/**
 * Requests that arrive together are one batch. Finder sends a selection in one
 * call, but Windows Explorer and some Linux file managers start one process per
 * selected file, so twenty files are twenty calls within a moment. Each call
 * waits here until no new one has come for GATHER_MS, then the whole selection
 * is decided once: one signing run or one panel, not twenty.
 */
const GATHER_MS = 350;
const GATHER_MAX_MS = 2500;
let gathering: { files: string[]; reveal: boolean; panel: boolean; waiters: Array<(a: QuickAnswer) => void>; timer: NodeJS.Timeout; since: number } | null = null;

/** Files waiting for the signing run in progress; a batch that arrives meanwhile is appended. */
let signQueue: string[] | null = null;

function joinBatch(files: string[], flags: { reveal: boolean; panel: boolean }, config: AgentConfig): Promise<QuickAnswer> {
  return new Promise((resolve) => {
    if (!gathering) {
      gathering = { files: [], reveal: false, panel: false, waiters: [], timer: setTimeout(() => {}, 0), since: Date.now() };
    }
    const g = gathering;
    for (const f of files) if (!g.files.includes(f)) g.files.push(f);
    g.reveal = g.reveal || flags.reveal;
    g.panel = g.panel || flags.panel;
    g.waiters.push(resolve);
    clearTimeout(g.timer);
    const wait = Date.now() - g.since >= GATHER_MAX_MS ? 0 : GATHER_MS;
    g.timer = setTimeout(() => {
      gathering = null;
      // A failure here must still answer every caller: an unanswered request hangs the command
      // line, and an unhandled rejection ends the agent.
      void decideBatch(g.files.filter((f) => existsSync(f)), g, config).catch((err): QuickAnswer => {
        console.error('[sign] quick sign failed:', (err as Error).message);
        return { status: 500, body: { error: 'Semnarea nu a pornit. Încearcă din nou.' } };
      }).then((first) => {
        // One caller acts on the answer (opens the panel); the others only need to know it was taken.
        g.waiters.forEach((w, k) => w(k === 0 ? first : { status: 200, body: { mode: 'joined', files: g.files.length } }));
      });
    }, wait);
  });
}

async function decideBatch(pdfs: string[], flags: { reveal: boolean; panel: boolean }, config: AgentConfig): Promise<QuickAnswer> {
  if (pdfs.length === 0) return { status: 400, body: { error: 'Documentele alese nu mai există.' } };
  if (pdfs.length > MAX_SESSION_FILES) {
    return { status: 400, body: { error: `Prea multe documente (${pdfs.length}). Maximum ${MAX_SESSION_FILES} o dată.` } };
  }
  const prefs = loadPreferences();
  let certs = getCachedCertificates().certificates;
  let blocker = flags.panel ? 'panel-requested' : quickSignBlocker(prefs, certs, hasStoredPin);
  if (blocker === 'certificate-unavailable') {
    // Right after the agent starts, or after the token is plugged in, the cached list is behind.
    // Reading a hardware token takes about ten seconds; the command line waits 30 for this answer.
    certs = await freshCertificates(config, 20_000);
    blocker = quickSignBlocker(prefs, certs, hasStoredPin);
  }
  if (blocker) {
    const session = createSession(pdfs);
    console.log(`[ui] quick sign needs the panel (${blocker}), ${pdfs.length} file(s)`);
    return { status: 200, body: { mode: 'panel', reason: blocker, url: `${ownOrigin(config)}/ui/sign/${session.id}`, files: pdfs.length } };
  }
  if (signQueue) {
    for (const f of pdfs) if (!signQueue.includes(f)) signQueue.push(f);
    return { status: 200, body: { mode: 'signing', files: pdfs.length, queued: true } };
  }
  const cert = certs.find((c) => c.id.toUpperCase() === prefs.certificateId!.toUpperCase())!;
  signQueue = [...pdfs];
  void runSignQueue(cert, prefs, flags.reveal, config);
  return { status: 200, body: { mode: 'signing', files: pdfs.length } };
}

async function runSignQueue(cert: { id: string; kind?: unknown; subject?: string; issuer?: string }, prefs: ReturnType<typeof loadPreferences>, revealFirst: boolean, config: AgentConfig): Promise<void> {
  const { lines, name } = signatureLines(cert as never);
  const total = { signed: 0, skipped: 0, failed: 0, remaining: 0 };
  let firstFailure: string | undefined;
  let firstSigned: string | undefined;
  let firstNote: string | undefined;
  try {
    if (signQueue!.length > 1) notify('Storno Agent', `Semnez ${signQueue!.length} documente…`);
    while (signQueue && signQueue.length > 0) {
      const batch = signQueue.splice(0, signQueue.length);
      const summary = await signFiles(batch, {
        certificateId: cert.id,
        pin: isPinlessKind(cert.kind as never) ? undefined : getStoredPin(cert.id) ?? undefined,
        config: withCurrentTimestampUrl(config),
        placement: prefs.visible ? prefs.placement : null,
        lines,
        signerName: name,
        suffix: prefs.suffix,
        outputDir: prefs.outputDir,
        onProgress: (done, all, r) => console.log(`[sign] ${done}/${all} ${r.outcome} ${r.source}${r.message ? `: ${r.message}` : ''}`),
      });
      total.signed += summary.signed;
      total.skipped += summary.skipped;
      total.failed += summary.failed;
      total.remaining += summary.remaining.length;
      firstFailure ??= summary.results.find((r) => r.outcome === 'failed')?.message;
      firstNote ??= summary.results.find((r) => r.outcome === 'signed' && r.message)?.message;
      firstSigned ??= summary.results.find((r) => r.outcome === 'signed')?.output ?? undefined;
      // A wrong PIN stopped the run: what came in meanwhile must not be tried with it either.
      if (summary.aborted) { total.remaining += signQueue?.length ?? 0; break; }
    }
    const parts = [`${total.signed} ${total.signed === 1 ? 'semnat' : 'semnate'}`];
    if (total.skipped) parts.push(`${total.skipped} aveau deja copie semnată`);
    if (total.failed) parts.push(`${total.failed} eșuate`);
    if (total.remaining) parts.push(`${total.remaining} neatinse`);
    notify(total.failed ? 'Storno Agent: semnare cu probleme' : 'Storno Agent: documente semnate',
      `${parts.join(', ')}.${firstFailure ? ` ${firstFailure}` : ''}${!firstFailure && firstNote ? ` ${firstNote}` : ''}`);
    if (firstSigned && revealFirst) reveal(firstSigned);
  } catch (err) {
    console.error('[sign] quick sign failed:', (err as Error).message);
    notify('Storno Agent: semnarea a eșuat', (err as Error).message.split('\n')[0]);
  } finally {
    signQueue = null;
  }
}

/**
 * One-click signing from a right-click or the menu: no window when the user
 * already chose a certificate and a position and the PIN is remembered.
 * Otherwise the answer carries the URL of the panel, for the caller to open.
 */
async function handleQuick(req: IncomingMessage, res: ServerResponse, config: AgentConfig): Promise<void> {
  if (req.headers['origin'] || !ipcTokenMatches(req.headers['x-storno-ipc'] as string | undefined)) {
    send(res, 403, { error: 'Only programs on this computer can start signing' });
    return;
  }
  let body: Record<string, unknown>;
  try { body = await readJson(req); } catch { send(res, 400, { error: 'Invalid JSON' }); return; }
  const paths = Array.isArray(body.paths) ? body.paths.filter((p): p is string => typeof p === 'string' && p.length > 0) : [];
  const pdfs = collectFiles(paths, loadPreferences().suffix).files.filter((f) => f.toLowerCase().endsWith('.pdf'));
  if (pdfs.length === 0) { send(res, 400, { error: 'Niciun fișier PDF de semnat.' }); return; }

  const answer = await joinBatch(pdfs, { reveal: body.reveal === true, panel: body.panel === true }, config);
  send(res, answer.status, answer.body);
}

async function handleSignOne(req: IncomingMessage, res: ServerResponse, session: SignSession, config: AgentConfig): Promise<void> {
  let body: Record<string, unknown>;
  try { body = await readJson(req); } catch { send(res, 400, { error: 'Cerere invalidă.' }); return; }
  const file = session.files[Number(body.index)];
  const certificateId = typeof body.certificateId === 'string' ? body.certificateId : '';
  if (!file || !certificateId) { send(res, 400, { error: 'Lipsește documentul sau certificatul.' }); return; }
  const cert = getCachedCertificates().certificates.find((c) => c.id.toUpperCase() === certificateId.toUpperCase());
  if (!cert) { send(res, 400, { error: 'Certificatul nu mai este disponibil. Verifică tokenul și reîncarcă pagina.' }); return; }

  // Never touch the token without a PIN.
  let pin: string | undefined;
  if (!isPinlessKind(certificateKind(cert.id, config))) {
    pin = (typeof body.pin === 'string' && body.pin) || getStoredPin(cert.id) || undefined;
    if (!pin) {
      send(res, 200, { outcome: 'failed', outputName: null, message: 'Lipsește PIN-ul tokenului.', pinError: true });
      return;
    }
  }
  if (session.busy) { send(res, 409, { error: 'Un alt document din această sesiune este în curs de semnare.' }); return; }

  const prefs = loadPreferences();
  const { lines, name } = signatureLines(cert);
  const options: SignFilesOptions = {
    certificateId: cert.id,
    pin,
    config: withCurrentTimestampUrl(config),
    placement: body.visible === false ? null : placementFrom(body.placement, prefs.placement),
    lines,
    signerName: name,
    suffix: prefs.suffix,
    outputDir: prefs.outputDir,
    overwrite: body.overwrite === true,
  };
  session.busy = true;
  try {
    const summary = await signFiles([file.path], options);
    const result = summary.results[0];
    if (result.outcome === 'signed') file.output = result.output;
    else if (result.outcome === 'skipped') file.output = outputPathFor(file.path, prefs.suffix, prefs.outputDir);
    console.log(`[ui] ${file.name}: ${result.outcome}${result.message ? ` (${result.message})` : ''}`);
    send(res, 200, {
      outcome: result.outcome,
      outputName: result.output ? result.output.split(/[\\/]/).pop() : null,
      message: result.message ?? null,
      ...(summary.aborted === 'pin' ? { pinError: true } : {}),
    });
  } finally {
    session.busy = false;
  }
}

async function handlePreferences(req: IncomingMessage, res: ServerResponse): Promise<void> {
  let body: Record<string, unknown>;
  try { body = await readJson(req); } catch { send(res, 400, { error: 'Cerere invalidă.' }); return; }
  const current = loadPreferences();
  savePreferences({
    certificateId: typeof body.certificateId === 'string' && body.certificateId ? body.certificateId : current.certificateId,
    visible: body.visible !== false,
    placement: normalizePlacement(placementFrom(body.placement, current.placement)),
    confirmed: true,
  });
  send(res, 200, { ok: true });
}

/** Show a file in Finder / Explorer / the default file manager. The path comes from the session, never from the page. */
function reveal(path: string): void {
  const os = platform();
  if (os === 'darwin') execFile('/usr/bin/open', ['-R', path], () => {});
  else if (os === 'win32') execFile('explorer.exe', [`/select,${path}`], () => {});
  else execFile('xdg-open', [dirname(path)], () => {});
}

async function handleReveal(req: IncomingMessage, res: ServerResponse, session: SignSession): Promise<void> {
  let body: Record<string, unknown>;
  try { body = await readJson(req); } catch { send(res, 400, { error: 'Cerere invalidă.' }); return; }
  const file = session.files[Number(body.index)];
  const target = file?.output && existsSync(file.output) ? file.output : file?.path;
  if (!target) { send(res, 400, { error: 'Documentul nu există.' }); return; }
  reveal(target);
  send(res, 200, { ok: true });
}

/**
 * Answer a /ui/ request. Returns false when the URL is not one of ours, so the
 * caller falls through to its own routes.
 */
export function handleUiRequest(req: IncomingMessage, res: ServerResponse, config: AgentConfig): boolean {
  const url = (req.url ?? '/').split('?')[0];
  if (!url.startsWith('/ui/')) return false;
  const method = req.method ?? 'GET';

  if (url === '/ui/sessions' && method === 'POST') {
    void handleCreate(req, res, config);
    return true;
  }
  if (url === '/ui/quick-sign' && method === 'POST') {
    void handleQuick(req, res, config);
    return true;
  }

  // Everything else is for the agent's own page. A browser request from any other site is refused.
  const origin = req.headers['origin'] as string | undefined;
  if (origin && origin !== ownOrigin(config)) {
    send(res, 403, { error: 'Origin not allowed' });
    return true;
  }
  if (req.headers['sec-fetch-site'] && !['same-origin', 'none'].includes(String(req.headers['sec-fetch-site']))) {
    send(res, 403, { error: 'Cross-site request refused' });
    return true;
  }

  const asset = url.match(/^\/ui\/assets\/([a-z.]+)$/);
  if (asset && method === 'GET') {
    const found = asset[1] === 'sign.html' ? null : readUiAsset(asset[1]);
    if (!found) { send(res, 404, { error: 'Not found' }); return true; }
    res.writeHead(200, { 'Content-Type': found.type, 'Content-Length': found.body.length, 'X-Content-Type-Options': 'nosniff', 'Cache-Control': 'no-cache' });
    res.end(found.body);
    return true;
  }

  const page = url.match(/^\/ui\/sign\/([a-f0-9]{48})$/);
  if (page && method === 'GET') {
    const html = readUiAsset('sign.html');
    if (!html) { send(res, 500, { error: 'The signing page is missing from this build' }); return true; }
    // The page is served even for an expired session: it shows the "expired" message itself.
    res.writeHead(200, { 'Content-Type': html.type, 'Content-Length': html.body.length, ...PAGE_HEADERS });
    res.end(html.body);
    return true;
  }

  const route = url.match(/^\/ui\/sessions\/([a-f0-9]{48})(?:\/(files|sign|preferences|reveal|close)(?:\/(\d+))?)?$/);
  if (!route) { send(res, 404, { error: 'Not found' }); return true; }
  const session = getSession(route[1]);
  if (!session) { send(res, 404, { error: 'Sesiunea a expirat.' }); return true; }
  const action = route[2];

  if (!action && method === 'GET') {
    send(res, 200, sessionView(session));
  } else if (action === 'files' && method === 'GET' && route[3] !== undefined) {
    const file = session.files[Number(route[3])];
    if (!file || !existsSync(file.path)) { send(res, 404, { error: 'Documentul nu mai există pe disc.' }); return true; }
    res.writeHead(200, { 'Content-Type': 'application/pdf', 'Content-Length': statSync(file.path).size, 'Cache-Control': 'no-store', 'X-Content-Type-Options': 'nosniff' });
    createReadStream(file.path).pipe(res);
  } else if (method === 'POST' && req.headers['x-storno-agent'] !== '1') {
    send(res, 403, { error: 'Missing X-Storno-Agent header' });
  } else if (action === 'sign' && method === 'POST') {
    void handleSignOne(req, res, session, config).catch((err) => send(res, 500, { error: (err as Error).message }));
  } else if (action === 'preferences' && method === 'POST') {
    void handlePreferences(req, res);
  } else if (action === 'reveal' && method === 'POST') {
    void handleReveal(req, res, session);
  } else if (action === 'close' && method === 'POST') {
    closeSession(session.id);
    send(res, 200, { ok: true });
  } else {
    send(res, 404, { error: 'Not found' });
  }
  return true;
}
