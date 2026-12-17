/**
 * Static files of the placement panel: our page (sign.html, sign.css, sign.js)
 * and the two pdf.js files it loads.
 *
 * In the packaged binary they sit in a `ui` folder next to the bundle (see the
 * `bundle` script and `pkg.assets`). When running from source, the page comes
 * from src/ui or dist/ui and pdf.js from node_modules.
 */

import { existsSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

function currentDir(): string {
  try {
    if (import.meta.url) return dirname(fileURLToPath(import.meta.url));
  } catch { /* CJS bundle: fall through */ }
  return __dirname;
}

const TYPES: Record<string, string> = {
  'sign.html': 'text/html; charset=utf-8',
  'sign.css': 'text/css; charset=utf-8',
  'sign.js': 'text/javascript; charset=utf-8',
  'pdf.min.mjs': 'text/javascript; charset=utf-8',
  'pdf.worker.min.mjs': 'text/javascript; charset=utf-8',
};

function candidates(name: string): string[] {
  const here = currentDir();
  const list = [
    join(here, 'ui', name),                          // bundle: build/agent.cjs + build/ui, and the pkg snapshot
    join(here, name),                                // tsc output: dist/ui/assets.js next to dist/ui/sign.html
    join(dirname(process.execPath), 'ui', name),     // files shipped beside the executable
    join(here, '..', '..', 'src', 'ui', name),       // tsx from the repo: src/ui
  ];
  if (name.startsWith('pdf.')) {
    list.push(join(here, '..', '..', 'node_modules', 'pdfjs-dist', 'legacy', 'build', name));
  }
  return list;
}

const cache = new Map<string, Buffer>();

/** An allowed asset by its bare file name, or null. Unknown names never touch the disk. */
export function readUiAsset(name: string): { body: Buffer; type: string } | null {
  const type = TYPES[name];
  if (!type) return null;
  const hit = cache.get(name);
  if (hit) return { body: hit, type };
  for (const file of candidates(name)) {
    if (!existsSync(file)) continue;
    const body = readFileSync(file);
    // Our own page is re-read on every request when running from source, so edits show up at once.
    if (name.startsWith('pdf.') || (process as { pkg?: unknown }).pkg) cache.set(name, body);
    return { body, type };
  }
  return null;
}

export function uiAssetsAvailable(): boolean {
  return Object.keys(TYPES).every((n) => readUiAsset(n) !== null);
}
