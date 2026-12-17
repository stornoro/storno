/**
 * Signing sessions for the placement panel, and the secret that lets only local
 * programs open one.
 *
 * The panel is a web page served by the agent. It must read PDF files from the
 * user's disk and write signed copies, and no website may be able to ask for
 * that. Two things guard it:
 *
 * 1. A session is created only by a caller that knows the IPC token, a random
 *    value in ~/.storno-agent/ipc-token (mode 600). The command line and the
 *    menu read that file; a web page cannot. Requests that carry an Origin
 *    header (any browser) are refused outright on that route.
 * 2. Everything the page does afterwards goes through an unguessable session
 *    id, which names a fixed list of files. The page never sends a path.
 */

import { randomBytes, timingSafeEqual } from 'node:crypto';
import { chmodSync, existsSync, mkdirSync, readFileSync, statSync, writeFileSync } from 'node:fs';
import { basename, dirname, join } from 'node:path';
import { getConfigDir } from '../config.js';

const SESSION_TTL_MS = 60 * 60 * 1000;
const MAX_SESSIONS = 20;
export const MAX_SESSION_FILES = 500;

export interface SessionFile {
  path: string;
  name: string;
  size: number;
  /** Path of the signed copy once this file was signed in the session. */
  output: string | null;
}

export interface SignSession {
  id: string;
  files: SessionFile[];
  createdAt: number;
  /** One signing at a time per session: the token handles one operation at a time. */
  busy: boolean;
}

const sessions = new Map<string, SignSession>();

function prune(): void {
  const now = Date.now();
  for (const [id, s] of sessions) if (now - s.createdAt > SESSION_TTL_MS) sessions.delete(id);
  while (sessions.size >= MAX_SESSIONS) {
    const oldest = [...sessions.values()].sort((a, b) => a.createdAt - b.createdAt)[0];
    sessions.delete(oldest.id);
  }
}

export function createSession(paths: string[]): SignSession {
  prune();
  // A file can vanish between the selection and this moment: it is left out, not an error.
  const files: SessionFile[] = paths.slice(0, MAX_SESSION_FILES).flatMap((path) => {
    try { return [{ path, name: basename(path), size: statSync(path).size, output: null }]; } catch { return []; }
  });
  const session: SignSession = { id: randomBytes(24).toString('hex'), files, createdAt: Date.now(), busy: false };
  sessions.set(session.id, session);
  return session;
}

export function getSession(id: string): SignSession | null {
  const s = sessions.get(id);
  if (!s) return null;
  if (Date.now() - s.createdAt > SESSION_TTL_MS) {
    sessions.delete(id);
    return null;
  }
  return s;
}

export function closeSession(id: string): void {
  sessions.delete(id);
}

export function folderOf(file: SessionFile): string {
  return dirname(file.path);
}

function tokenFile(): string {
  return join(getConfigDir(), 'ipc-token');
}

/** Create a fresh IPC token. Called when the server starts, so a token from an earlier run stops working. */
export function rotateIpcToken(): string {
  const token = randomBytes(32).toString('hex');
  mkdirSync(getConfigDir(), { recursive: true });
  writeFileSync(tokenFile(), token, { mode: 0o600 });
  try { chmodSync(tokenFile(), 0o600); } catch { /* Windows: the profile folder's ACL applies */ }
  return token;
}

export function readIpcToken(): string | null {
  try {
    if (!existsSync(tokenFile())) return null;
    const token = readFileSync(tokenFile(), 'utf-8').trim();
    return token.length >= 32 ? token : null;
  } catch {
    return null;
  }
}

export function ipcTokenMatches(given: string | undefined): boolean {
  const expected = readIpcToken();
  if (!expected || !given) return false;
  const a = Buffer.from(given);
  const b = Buffer.from(expected);
  return a.length === b.length && timingSafeEqual(a, b);
}
