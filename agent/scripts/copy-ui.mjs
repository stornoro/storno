#!/usr/bin/env node
// Copies the placement panel (src/ui/sign.*) and the two pdf.js files it loads
// into the folder given as the first argument (dist/ui or build/ui).
import { copyFileSync, mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = join(dirname(fileURLToPath(import.meta.url)), '..');
const out = join(root, process.argv[2] ?? 'dist/ui');
mkdirSync(out, { recursive: true });
for (const name of ['sign.html', 'sign.css', 'sign.js']) copyFileSync(join(root, 'src', 'ui', name), join(out, name));
for (const name of ['pdf.min.mjs', 'pdf.worker.min.mjs']) copyFileSync(join(root, 'node_modules', 'pdfjs-dist', 'legacy', 'build', name), join(out, name));
console.log(`ui assets copied to ${out}`);
