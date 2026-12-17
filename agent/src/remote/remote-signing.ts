/**
 * Remote signing: a document is signed on this computer at the request of the
 * same person on their phone or on another computer.
 *
 * The agent never listens for those requests. It asks the Storno backend every
 * few seconds whether one is waiting (the call doubles as "this computer is
 * awake, the token is plugged in"), signs, and sends the result back.
 *
 * Rules enforced here, whatever the backend says:
 * - Off until switched on from this computer. Switching on creates a key pair
 *   whose secret half stays in the OS secret store.
 * - The PIN comes with each request, sealed to that key by the device the person
 *   holds (remote/sealed.ts). The PIN remembered on this computer is never used.
 * - The sealed message names the request and the SHA-256 of every document.
 *   A document with another hash is not signed, so the relay cannot swap it.
 * - A request is void after its deadline and is taken at most once.
 * - A wrong PIN stops the request. Two wrong PINs in a row lock remote signing
 *   until it is unlocked from this computer, so a token that blocks after three
 *   attempts is never blocked from afar.
 */

import { createHash } from 'node:crypto';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { hostname } from 'node:os';
import { join } from 'node:path';
import { getConfigDir, type AgentConfig } from '../config.js';
import { getCachedCertificates } from '../certificates/cache.js';
import type { Certificate } from '../certificates/macos.js';
import { isPinlessKind } from '../certificates/kinds.js';
import { deleteSecret, getSecret, setSecret } from '../monitor/secrets.js';
import { loadPreferences } from '../signing/preferences.js';
import { signPdfDocument } from '../signing/pdf-signer.js';
import { isPinError, signatureLines } from '../signing/sign-files.js';
import type { SignaturePlacement } from '../signing/pdf-prepare.js';
import { notify } from '../ui/notify.js';
import { generateKeyPair, open, SealedError, type SealedPayload } from './sealed.js';

const FILE = () => join(getConfigDir(), 'remote.json');
const SECRET_KEY = 'remote:secretkey';
const API_KEY = 'remote:apikey';

/** Wrong PINs in a row after which remote signing locks itself. Tokens block at three. */
export const MAX_WRONG_PINS = 2;
export const MAX_REMOTE_FILE_BYTES = 40 * 1024 * 1024;

const POLL_MS = 3_000;
const POLL_LOCKED_MS = 30_000;
const POLL_MAX_BACKOFF_MS = 60_000;

const ALLOWED_API_HOSTS = [/^api\.storno\.ro$/, /^api\.storno\.test$/, /^localhost$/, /^127\.0\.0\.1$/, /\.storno\.ro$/];

export interface RemoteState {
  enabled: boolean;
  /** Id the backend gave this agent when it was registered. */
  agentId: string | null;
  apiBase: string | null;
  companyId: string | null;
  organizationId: string | null;
  /** The API token to revoke when remote signing is switched off. */
  apiTokenId: string | null;
  publicKey: string | null;
  wrongPins: number;
  lockedAt: string | null;
  lastSeenAt: string | null;
  lastError: string | null;
  lastSignedAt: string | null;
}

const EMPTY: RemoteState = {
  enabled: false, agentId: null, apiBase: null, companyId: null, organizationId: null, apiTokenId: null,
  publicKey: null, wrongPins: 0, lockedAt: null, lastSeenAt: null, lastError: null, lastSignedAt: null,
};

export function loadRemote(): RemoteState {
  try {
    if (!existsSync(FILE())) return { ...EMPTY };
    return { ...EMPTY, ...(JSON.parse(readFileSync(FILE(), 'utf-8')) as Partial<RemoteState>) };
  } catch {
    return { ...EMPTY };
  }
}

function saveRemote(state: RemoteState): void {
  mkdirSync(getConfigDir(), { recursive: true });
  writeFileSync(FILE(), JSON.stringify(state, null, 2) + '\n', { mode: 0o600 });
}

function update(patch: Partial<RemoteState>): RemoteState {
  const next = { ...loadRemote(), ...patch };
  saveRemote(next);
  return next;
}

function assertApiBase(apiBase: string): string {
  let u: URL;
  try { u = new URL(apiBase); } catch { throw new Error('apiBase must be an absolute URL'); }
  const ok = ALLOWED_API_HOSTS.some((re) => re.test(u.hostname));
  if (!ok || (u.protocol !== 'https:' && !/^(localhost|127\.0\.0\.1|api\.storno\.test)$/.test(u.hostname))) {
    throw new Error(`apiBase host not allowed: ${u.hostname}`);
  }
  return `${u.protocol}//${u.host}${u.pathname.replace(/\/+$/, '')}`;
}

/** What the web app on this computer may know. Never the keys. */
export function remoteStatus(): Omit<RemoteState, 'apiTokenId'> & { name: string; platform: string; locked: boolean } {
  const { apiTokenId: _hidden, ...state } = loadRemote();
  return { ...state, name: hostname(), platform: process.platform, locked: state.lockedAt !== null };
}

/**
 * First step of switching on: make sure this agent has a key pair and return the
 * public half, for the web app to register with the account.
 */
export function prepareRemote(): { publicKey: string; name: string; platform: string } {
  const state = loadRemote();
  let publicKey = state.publicKey;
  if (!publicKey || !getSecret(SECRET_KEY)) {
    const pair = generateKeyPair();
    setSecret(SECRET_KEY, pair.secretKey);
    publicKey = pair.publicKey;
    update({ publicKey });
  }
  return { publicKey, name: hostname(), platform: process.platform };
}

export interface EnableInput {
  agentId: string;
  apiBase: string;
  apiKey: string;
  apiTokenId?: string | null;
  companyId?: string | null;
  organizationId?: string | null;
}

/** Second step: the account registered the key; keep the credentials and start asking for requests. */
export function enableRemote(input: EnableInput): ReturnType<typeof remoteStatus> {
  if (!input.agentId || !input.apiKey) throw new Error('agentId and apiKey are required');
  const state = loadRemote();
  if (!state.publicKey || !getSecret(SECRET_KEY)) throw new Error('Call prepare first: this agent has no key pair yet');
  const apiBase = assertApiBase(input.apiBase);
  setSecret(API_KEY, input.apiKey);
  update({
    enabled: true, agentId: input.agentId, apiBase,
    companyId: input.companyId ?? null, organizationId: input.organizationId ?? null, apiTokenId: input.apiTokenId ?? null,
    wrongPins: 0, lockedAt: null, lastError: null,
  });
  wake();
  return remoteStatus();
}

/** Switch off and forget the keys. Returns what the web app should revoke on the server. */
export function disableRemote(): { apiTokenId: string | null; agentId: string | null } {
  const state = loadRemote();
  deleteSecret(API_KEY);
  deleteSecret(SECRET_KEY);
  saveRemote({ ...EMPTY });
  return { apiTokenId: state.apiTokenId, agentId: state.agentId };
}

/** Lift the lock set after wrong PINs. Only reachable from this computer. */
export function unlockRemote(): ReturnType<typeof remoteStatus> {
  update({ wrongPins: 0, lockedAt: null, lastError: null });
  wake();
  return remoteStatus();
}

// ── The request as the backend hands it over ────────────────────────

export interface RemoteDocument {
  id: string;
  name: string;
  sha256: string;
  size: number;
}

export interface RemoteRequest {
  id: string;
  certificateId: string;
  sealed: string;
  /** Null: use the placement saved on this computer. */
  placement: SignaturePlacement | null;
  /** False: sign without a visible box. */
  visible: boolean;
  /** ISO time after which the request is void. */
  expiresAt: string;
  requestedBy?: string | null;
  documents: RemoteDocument[];
}

export type RemoteFailure =
  | 'expired' | 'envelope' | 'mismatch' | 'certificate-missing' | 'certificate-unsupported'
  | 'wrong-pin' | 'locked' | 'download' | 'too-large' | 'signing' | 'upload';

export interface RemoteResult {
  state: 'signed' | 'failed';
  failure?: RemoteFailure;
  message?: string;
  /** Remote signing locked itself as a result of this request. */
  locked?: boolean;
  documents: Array<{ id: string; outcome: 'signed' | 'failed' | 'skipped'; message?: string; sha256?: string }>;
}

/** What processRequest needs from the outside, so tests can stand in for the backend and the token. */
export interface RemoteDeps {
  secretKey: string;
  certificates: Certificate[];
  download(doc: RemoteDocument): Promise<Buffer>;
  upload(doc: RemoteDocument, signed: Buffer): Promise<void>;
  sign(pdf: Buffer, certificate: Certificate, pin: string, options: { placement: SignaturePlacement | null }): Promise<Buffer>;
  now?: () => number;
}

const sha256 = (data: Buffer) => createHash('sha256').update(data).digest('hex');

/**
 * Sign the documents of one request, or say why not. Pure of side effects on the
 * agent's own state: the caller counts wrong PINs and locks.
 */
export async function processRequest(request: RemoteRequest, deps: RemoteDeps): Promise<RemoteResult> {
  const now = (deps.now ?? Date.now)();
  const skipAll = (failure: RemoteFailure, message: string): RemoteResult => ({
    state: 'failed', failure, message, documents: request.documents.map((d) => ({ id: d.id, outcome: 'skipped' as const })),
  });

  const deadline = Date.parse(request.expiresAt);
  if (!Number.isFinite(deadline) || now > deadline) return skipAll('expired', 'Cererea a expirat înainte să ajungă la agent.');

  let payload: SealedPayload;
  try {
    payload = open(request.sealed, deps.secretKey);
  } catch (err) {
    return skipAll('envelope', err instanceof SealedError ? err.message : 'envelope unreadable');
  }
  if (payload.requestId !== request.id) return skipAll('mismatch', 'PIN-ul a fost introdus pentru altă cerere.');
  if (now > payload.exp * 1000) return skipAll('expired', 'Confirmarea cu PIN a expirat.');
  if (request.documents.length === 0) return skipAll('mismatch', 'Cererea nu are documente.');
  const agreed = new Set(payload.hashes.map((h) => h.toLowerCase()));
  if (request.documents.some((d) => !agreed.has(d.sha256.toLowerCase()))) {
    return skipAll('mismatch', 'Cererea conține un document care nu a fost confirmat pe dispozitivul tău.');
  }

  const certificate = deps.certificates.find((c) => c.id.toUpperCase() === request.certificateId.toUpperCase());
  if (!certificate) return skipAll('certificate-missing', 'Certificatul nu este disponibil. Verifică dacă tokenul e conectat la calculator.');
  // A certificate that signs without a PIN cannot be confirmed with one, and a cloud
  // certificate asks for approval in its vendor's app, which nobody is there to give.
  if (isPinlessKind(certificate.kind)) return skipAll('certificate-unsupported', 'Semnarea de la distanță cere un certificat cu PIN (token).');
  if (!payload.pin) return skipAll('envelope', 'Lipsește PIN-ul.');

  const placement = request.visible === false ? null : (request.placement ?? savedPlacement());
  const documents: RemoteResult['documents'] = [];
  let failure: RemoteFailure | undefined;
  let message: string | undefined;

  for (const doc of request.documents) {
    if (failure) { documents.push({ id: doc.id, outcome: 'skipped' }); continue; }
    try {
      if (doc.size > MAX_REMOTE_FILE_BYTES) throw Object.assign(new Error('Documentul depășește 40 MB.'), { failure: 'too-large' });
      let pdf: Buffer;
      try { pdf = await deps.download(doc); } catch (err) { throw Object.assign(new Error((err as Error).message), { failure: 'download' }); }
      // The hash is of the bytes about to be signed, not of what the backend says they are.
      if (sha256(pdf) !== doc.sha256.toLowerCase()) {
        throw Object.assign(new Error('Documentul primit nu este cel confirmat pe dispozitivul tău.'), { failure: 'mismatch' });
      }
      let signed: Buffer;
      try {
        signed = await deps.sign(pdf, certificate, payload.pin, { placement });
      } catch (err) {
        const raw = (err as Error).message ?? '';
        throw Object.assign(new Error(isPinError(raw) ? 'PIN greșit.' : raw.split('\n')[0]), { failure: isPinError(raw) ? 'wrong-pin' : 'signing' });
      }
      try { await deps.upload(doc, signed); } catch (err) { throw Object.assign(new Error((err as Error).message), { failure: 'upload' }); }
      documents.push({ id: doc.id, outcome: 'signed', sha256: sha256(signed) });
    } catch (err) {
      failure = ((err as { failure?: RemoteFailure }).failure) ?? 'signing';
      message = (err as Error).message;
      documents.push({ id: doc.id, outcome: 'failed', message });
    }
  }

  return failure ? { state: 'failed', failure, message, documents } : { state: 'signed', documents };
}

function savedPlacement(): SignaturePlacement | null {
  const prefs = loadPreferences();
  return prefs.visible ? prefs.placement : null;
}

/** Count a result against the wrong-PIN limit. Returns the new state and whether this result locked it. */
export function applyPinOutcome(state: RemoteState, result: RemoteResult, at = new Date()): { state: RemoteState; locked: boolean } {
  if (result.failure === 'wrong-pin') {
    const wrongPins = state.wrongPins + 1;
    const locked = wrongPins >= MAX_WRONG_PINS;
    return { state: { ...state, wrongPins, lockedAt: locked ? at.toISOString() : state.lockedAt }, locked };
  }
  // Any document signed proves the PIN was right.
  if (result.documents.some((d) => d.outcome === 'signed')) return { state: { ...state, wrongPins: 0 }, locked: false };
  return { state, locked: false };
}

// ── The loop ────────────────────────────────────────────────────────

let timer: NodeJS.Timeout | null = null;
let running = false;
let failures = 0;
let agentConfig: AgentConfig | null = null;
let agentVersion: string | null = null;

async function api(state: RemoteState, apiKey: string, method: string, path: string, body?: unknown | Buffer): Promise<Response> {
  const headers: Record<string, string> = {
    Accept: 'application/json',
    // API keys go raw in Authorization (no "Bearer"), see ApiKeyAuthenticator
    Authorization: apiKey,
    'User-Agent': 'storno-agent-remote',
  };
  if (state.companyId) headers['X-Company'] = state.companyId;
  if (state.organizationId) headers['X-Organization'] = state.organizationId;
  const binary = Buffer.isBuffer(body);
  if (body !== undefined) headers['Content-Type'] = binary ? 'application/pdf' : 'application/json';
  return fetch(`${state.apiBase}/api/v1/remote-signing/agent${path}`, {
    method,
    headers,
    body: body === undefined ? undefined : binary ? new Uint8Array(body as Buffer) : JSON.stringify(body),
    signal: AbortSignal.timeout(60_000),
  });
}

async function apiJson<T>(state: RemoteState, apiKey: string, method: string, path: string, body?: unknown): Promise<T> {
  const res = await api(state, apiKey, method, path, body);
  const text = await res.text();
  if (!res.ok) throw Object.assign(new Error(`${method} ${path} → HTTP ${res.status} ${text.slice(0, 200)}`), { status: res.status });
  return (text ? JSON.parse(text) : null) as T;
}

/** Certificates the phone may choose from: the ones that sign with a PIN. */
function offeredCertificates(): Array<Pick<Certificate, 'id' | 'subject' | 'issuer' | 'notAfter' | 'kind'>> {
  return getCachedCertificates().certificates
    .filter((c) => !isPinlessKind(c.kind))
    .map(({ id, subject, issuer, notAfter, kind }) => ({ id, subject, issuer, notAfter, kind }));
}

async function tick(): Promise<void> {
  const state = loadRemote();
  if (!state.enabled || !state.agentId || !state.apiBase) return;
  const apiKey = getSecret(API_KEY);
  const secretKey = getSecret(SECRET_KEY);
  if (!apiKey || !secretKey) { update({ lastError: 'Cheile agentului lipsesc. Activează din nou semnarea de la distanță.' }); return; }

  const certificates = offeredCertificates();
  const answer = await apiJson<{ request: RemoteRequest | null }>(state, apiKey, 'POST', '/heartbeat', {
    agentId: state.agentId,
    version: agentVersion,
    platform: process.platform,
    name: hostname(),
    locked: state.lockedAt !== null,
    tokenPresent: certificates.length > 0,
    certificates,
  });
  update({ lastSeenAt: new Date().toISOString(), lastError: null });
  const request = answer?.request;
  if (!request) return;

  const who = request.requestedBy ? ` (${request.requestedBy})` : '';
  const count = request.documents.length;
  notify('Storno Agent: semnare de la distanță', `Cerere pentru ${count} ${count === 1 ? 'document' : 'documente'}${who}.`);
  console.log(`[remote] request ${request.id}: ${count} document(s)`);

  let result: RemoteResult;
  if (state.lockedAt) {
    result = { state: 'failed', failure: 'locked', message: 'Semnarea de la distanță e blocată după PIN-uri greșite. Deblocheaz-o de pe calculator.', documents: request.documents.map((d) => ({ id: d.id, outcome: 'skipped' })) };
  } else {
    const config = agentConfig!;
    result = await processRequest(request, {
      secretKey,
      certificates: getCachedCertificates().certificates,
      download: async (doc) => {
        const res = await api(state, apiKey, 'GET', `/requests/${request.id}/documents/${doc.id}`);
        if (!res.ok) throw new Error(`Descărcarea a eșuat (HTTP ${res.status}).`);
        return Buffer.from(await res.arrayBuffer());
      },
      upload: async (doc, signed) => {
        const res = await api(state, apiKey, 'POST', `/requests/${request.id}/documents/${doc.id}/signed`, signed);
        if (!res.ok) throw new Error(`Încărcarea documentului semnat a eșuat (HTTP ${res.status}).`);
      },
      sign: (pdf, certificate, pin, { placement }) => {
        const { lines, name } = signatureLines(certificate);
        // Without a time-stamping authority configured this is the plain signature; with one, the
        // timestamp is added as for a document signed at the computer.
        return signPdfDocument(pdf, certificate.id, pin, config, { signerName: name, visible: placement ? { lines, placement } : undefined });
      },
    });
  }

  const counted = applyPinOutcome(loadRemote(), result);
  saveRemote({ ...counted.state, lastSignedAt: result.state === 'signed' ? new Date().toISOString() : counted.state.lastSignedAt });
  if (counted.locked) result = { ...result, locked: true };

  try {
    await apiJson(state, apiKey, 'POST', `/requests/${request.id}/result`, result);
  } catch (err) {
    console.error('[remote] could not report the result:', (err as Error).message);
  }

  const signed = result.documents.filter((d) => d.outcome === 'signed').length;
  if (result.state === 'signed') notify('Storno Agent: semnat de la distanță', `${signed} ${signed === 1 ? 'document semnat' : 'documente semnate'}.`);
  else notify('Storno Agent: semnarea de la distanță a eșuat', `${result.message ?? result.failure ?? ''}${counted.locked ? ' Semnarea de la distanță a fost blocată.' : ''}`.trim());
  console.log(`[remote] request ${request.id}: ${result.state}${result.failure ? ` (${result.failure})` : ''}`);
}

function schedule(delay: number): void {
  if (timer) clearTimeout(timer);
  timer = setTimeout(() => { void loop(); }, delay);
  timer.unref?.();
}

async function loop(): Promise<void> {
  if (running) return;
  running = true;
  let delay = POLL_MS;
  try {
    await tick();
    failures = 0;
    const state = loadRemote();
    if (!state.enabled) { running = false; return; } // nothing to do until it is switched on
    if (state.lockedAt) delay = POLL_LOCKED_MS;
  } catch (err) {
    failures++;
    const status = (err as { status?: number }).status;
    // The account revoked this agent: stop asking.
    if (status === 401 || status === 403 || status === 404) {
      update({ enabled: false, lastError: 'Contul nu mai recunoaște acest agent. Activează din nou semnarea de la distanță.' });
      running = false;
      return;
    }
    update({ lastError: (err as Error).message.slice(0, 200) });
    delay = Math.min(POLL_MAX_BACKOFF_MS, POLL_MS * 2 ** Math.min(failures, 5));
  }
  running = false;
  schedule(delay);
}

/** Start asking now: after switching on or unlocking. */
function wake(): void {
  if (!agentConfig) return;
  failures = 0;
  schedule(200);
}

export function startRemoteSigning(config: AgentConfig, version: string | null = null): void {
  agentConfig = config;
  agentVersion = version;
  if (loadRemote().enabled) schedule(5_000);
}
