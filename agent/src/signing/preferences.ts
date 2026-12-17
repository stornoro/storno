/**
 * How this user signs documents on this computer: which certificate, where the
 * signature box goes, how the signed copy is named. Chosen once (in the
 * placement panel or with `storno-agent sign --save`), then every bulk signing
 * from the menu, a right-click or the command line uses it without asking.
 *
 * Stored in ~/.storno-agent/signing.json. No secret lives here: the PIN stays
 * in the OS secret store (pin-store.ts).
 */

import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { join } from 'node:path';
import { getConfigDir } from '../config.js';
import { normalizePlacement, type SignaturePlacement } from './pdf-prepare.js';

export type QuickPosition = 'bottom-right' | 'bottom-center' | 'bottom-left' | 'top-right' | 'top-center' | 'top-left';

export const QUICK_POSITIONS: QuickPosition[] = ['bottom-right', 'bottom-center', 'bottom-left', 'top-right', 'top-center', 'top-left'];

/** Size of the box as a share of the page, and its distance from the page edges. */
export const BOX = { width: 0.27, height: 0.095, marginX: 0.05, marginY: 0.04 };

export function quickPlacement(position: QuickPosition, page: SignaturePlacement['page'] = 'last'): SignaturePlacement {
  const [vertical, horizontal] = position.split('-') as ['bottom' | 'top', 'right' | 'center' | 'left'];
  const x = horizontal === 'left' ? BOX.marginX : horizontal === 'center' ? (1 - BOX.width) / 2 : 1 - BOX.marginX - BOX.width;
  const y = vertical === 'top' ? BOX.marginY : 1 - BOX.marginY - BOX.height;
  return normalizePlacement({ page, x, y, width: BOX.width, height: BOX.height });
}

export interface SigningPreferences {
  /** Certificate to sign with. Null: use the only one found, or ask. */
  certificateId: string | null;
  /** False signs without a visible box. */
  visible: boolean;
  placement: SignaturePlacement;
  /** Added to the file name of the signed copy, before ".pdf". */
  suffix: string;
  /** Folder for the signed copies. Null: next to each original. */
  outputDir: string | null;
  /** Set once the user has confirmed a placement; until then the panel opens first. */
  confirmed: boolean;
}

export const DEFAULT_PREFERENCES: SigningPreferences = {
  certificateId: null,
  visible: true,
  placement: quickPlacement('bottom-right', 'last'),
  suffix: '-semnat',
  outputDir: null,
  confirmed: false,
};

function file(): string {
  return join(getConfigDir(), 'signing.json');
}

function validPage(page: unknown): SignaturePlacement['page'] {
  if (page === 'first' || page === 'last') return page;
  const n = Number(page);
  return Number.isInteger(n) && n >= 1 ? n : 'last';
}

/** Accept only well-formed values; anything else falls back to the default. */
export function sanitizePreferences(raw: unknown): SigningPreferences {
  const r = (raw && typeof raw === 'object' ? raw : {}) as Record<string, unknown>;
  const p = (r.placement && typeof r.placement === 'object' ? r.placement : {}) as Record<string, unknown>;
  const d = DEFAULT_PREFERENCES;
  const num = (v: unknown, fallback: number) => (typeof v === 'number' && Number.isFinite(v) ? v : fallback);
  const suffix = typeof r.suffix === 'string' && /^[\w .()-]{1,40}$/.test(r.suffix) ? r.suffix : d.suffix;
  return {
    certificateId: typeof r.certificateId === 'string' && r.certificateId.trim() ? r.certificateId.trim() : null,
    visible: r.visible !== false,
    placement: normalizePlacement({
      page: validPage(p.page),
      x: num(p.x, d.placement.x),
      y: num(p.y, d.placement.y),
      width: num(p.width, d.placement.width),
      height: num(p.height, d.placement.height),
    }),
    suffix,
    outputDir: typeof r.outputDir === 'string' && r.outputDir.trim() ? r.outputDir : null,
    confirmed: r.confirmed === true,
  };
}

export function loadPreferences(): SigningPreferences {
  try {
    if (!existsSync(file())) return { ...DEFAULT_PREFERENCES };
    return sanitizePreferences(JSON.parse(readFileSync(file(), 'utf-8')));
  } catch {
    return { ...DEFAULT_PREFERENCES };
  }
}

export function savePreferences(next: Partial<SigningPreferences>): SigningPreferences {
  const merged = sanitizePreferences({ ...loadPreferences(), ...next });
  mkdirSync(getConfigDir(), { recursive: true });
  writeFileSync(file(), JSON.stringify(merged, null, 2) + '\n', 'utf-8');
  return merged;
}
