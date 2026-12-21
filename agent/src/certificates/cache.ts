/**
 * Background certificate discovery cache.
 *
 * discoverCertificates() shells out to pkcs11-tool, and some vendor
 * middleware (Longmai) takes ~12s to initialise. The frontend gives
 * /certificates 5s, so the server answers from this cache and refreshes it
 * off the request path: once at boot, then every 60s, asynchronously.
 */

import type { AgentConfig } from '../config.js';
import type { Certificate } from './macos.js';
import { discoverCertificatesAsync } from './discovery.js';
import { onWake } from '../utils/wake-watch.js';

const REFRESH_MS = 60_000;

let certificates: Certificate[] = [];
let refreshedAt: string | null = null;
let running = false;

export function getCachedCertificates(): { certificates: Certificate[]; refreshedAt: string | null } {
  return { certificates, refreshedAt };
}

async function refresh(config: AgentConfig): Promise<void> {
  if (running) return;
  running = true;
  try {
    certificates = await discoverCertificatesAsync(config);
    refreshedAt = new Date().toISOString();
  } catch (err) {
    console.error('[certificates] discovery failed:', (err as Error).message);
  } finally {
    running = false;
  }
}

/**
 * The list after a discovery that ends from now on, for a caller that did not find its
 * certificate in the cached list: the agent has just started and has not read the token yet,
 * or the token was plugged in since the last pass. Gives up after `timeoutMs` and returns
 * whatever is cached.
 */
export async function freshCertificates(config: AgentConfig, timeoutMs: number): Promise<Certificate[]> {
  const before = refreshedAt;
  const deadline = Date.now() + timeoutMs;
  if (!running) void refresh(config);
  while (refreshedAt === before && Date.now() < deadline) {
    await new Promise((resolve) => setTimeout(resolve, 150));
    // A pass that was already running when we came in has ended: its result counts.
    if (!running && refreshedAt === before) break;
  }
  return certificates;
}

export function startCertificateCache(config: AgentConfig): void {
  void refresh(config);
  setInterval(() => { void refresh(config); }, REFRESH_MS).unref();
  // The token is re-enumerated on wake: the list from before sleep may name one that is gone.
  onWake(() => { void refresh(config); });
}
