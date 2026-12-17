/**
 * Sign PDF files that live on this computer and write the signed copies next to
 * them (or into one folder). Shared by `storno-agent sign`, the placement panel
 * and the right-click action.
 *
 * The original file is never modified. A batch stops at the first PIN error, so
 * a wrong PIN is tried once, not once per file (three wrong tries lock a token).
 */

import { existsSync, mkdirSync, readFileSync, readdirSync, statSync, writeFileSync, renameSync } from 'node:fs';
import { basename, dirname, extname, join, resolve } from 'node:path';
import type { AgentConfig } from '../config.js';
import type { Certificate } from '../certificates/discovery.js';
import { signPdfDocument, type CmsSigner } from './pdf-signer.js';
import { PdfPrepareError, type SignaturePlacement } from './pdf-prepare.js';

export const MAX_FILE_BYTES = 40 * 1024 * 1024;

export type FileOutcome = 'signed' | 'skipped' | 'failed';

export interface FileResult {
  source: string;
  output: string | null;
  outcome: FileOutcome;
  /** Why it was skipped or failed, in words for the user. */
  message?: string;
}

export interface SignFilesOptions {
  certificateId: string;
  pin?: string;
  config: AgentConfig;
  /** Null signs without a visible box. */
  placement: SignaturePlacement | null;
  /** Lines of the visible box. */
  lines: string[];
  signerName?: string;
  suffix: string;
  outputDir: string | null;
  /** Replace an existing signed copy instead of skipping the file. */
  overwrite?: boolean;
  signer?: CmsSigner;
  onProgress?: (done: number, total: number, last: FileResult) => void;
  /** Checked before each file: return true to stop (Ctrl-C). */
  cancelled?: () => boolean;
}

export interface SignFilesSummary {
  results: FileResult[];
  signed: number;
  skipped: number;
  failed: number;
  /** The batch stopped early: PIN error or cancellation. Files after that were not touched. */
  aborted: null | 'pin' | 'cancelled';
  remaining: string[];
}

export function isPinError(message: string): boolean {
  return /PIN verification failed|Failed to set PIN|CKR_PIN_INCORRECT|CKR_PIN_LOCKED|PIN_REQUIRED/i.test(message);
}

/** Where the signed copy of a file goes. */
export function outputPathFor(source: string, suffix: string, outputDir: string | null): string {
  const ext = extname(source) || '.pdf';
  const name = basename(source, extname(source));
  return join(outputDir ? resolve(outputDir) : dirname(source), `${name}${suffix}${ext}`);
}

/**
 * Turn the paths the user gave into a list of PDF files. A folder stands for
 * the PDFs directly inside it. Copies that are already signed output (their
 * name ends in the suffix) are left out of a folder listing, so signing the
 * same folder twice does not sign the signed copies.
 */
export function collectFiles(paths: string[], suffix: string): { files: string[]; missing: string[] } {
  const files: string[] = [];
  const missing: string[] = [];
  const seen = new Set<string>();
  const add = (f: string) => { if (!seen.has(f)) { seen.add(f); files.push(f); } };
  for (const p of paths) {
    const full = resolve(p);
    if (!existsSync(full)) { missing.push(p); continue; }
    if (statSync(full).isDirectory()) {
      for (const entry of readdirSync(full).sort((a, b) => a.localeCompare(b))) {
        if (entry.startsWith('.') || extname(entry).toLowerCase() !== '.pdf') continue;
        if (basename(entry, extname(entry)).endsWith(suffix)) continue;
        const child = join(full, entry);
        if (statSync(child).isFile()) add(child);
      }
    } else {
      add(full);
    }
  }
  return { files, missing };
}

/** "Semnat digital de <name> (<org>)", the date, and who issued the certificate. */
export function signatureLines(cert: Pick<Certificate, 'subject' | 'issuer'> | undefined, signerName?: string, now = new Date()): { lines: string[]; name: string } {
  // subject is already a display string, e.g. "Ion Popescu (EXEMPLU CONSULT S.R.L.)"
  const subject = String(cert?.subject ?? '');
  const name = signerName || subject.replace(/\s*\(.*\)\s*$/, '').trim() || 'certificat calificat';
  const org = subject.match(/\(([^)]+)\)\s*$/)?.[1]?.trim();
  const issuer = String(cert?.issuer ?? '').trim();
  const two = (n: number) => String(n).padStart(2, '0');
  const stamp = `${two(now.getDate())}.${two(now.getMonth() + 1)}.${now.getFullYear()} ${two(now.getHours())}:${two(now.getMinutes())}`;
  return {
    name,
    lines: [
      `Semnat digital de ${name}${org ? ` (${org})` : ''}`,
      `Data: ${stamp}`,
      issuer ? `Certificat calificat emis de ${issuer}` : 'Certificat digital calificat',
    ],
  };
}

function explain(err: unknown): string {
  if (err instanceof PdfPrepareError) return err.message;
  const msg = (err as Error).message ?? String(err);
  if (isPinError(msg)) return 'PIN greșit sau lipsă. Semnarea s-a oprit ca să nu se blocheze certificatul.';
  return msg.split('\n')[0];
}

export async function signFiles(files: string[], options: SignFilesOptions): Promise<SignFilesSummary> {
  const results: FileResult[] = [];
  let aborted: SignFilesSummary['aborted'] = null;
  const record = (r: FileResult) => {
    results.push(r);
    options.onProgress?.(results.length, files.length, r);
  };

  for (const source of files) {
    if (options.cancelled?.()) { aborted = 'cancelled'; break; }
    const output = outputPathFor(source, options.suffix, options.outputDir);
    try {
      if (resolve(output) === resolve(source)) {
        record({ source, output: null, outcome: 'failed', message: 'Copia semnată ar suprascrie originalul. Alege un sufix sau alt dosar.' });
        continue;
      }
      if (existsSync(output) && !options.overwrite) {
        record({ source, output, outcome: 'skipped', message: 'Există deja o copie semnată.' });
        continue;
      }
      let timestampProblem: string | null = null;
      const size = statSync(source).size;
      if (size > MAX_FILE_BYTES) {
        record({ source, output: null, outcome: 'failed', message: 'Documentul depășește 40 MB.' });
        continue;
      }
      const signed = await signPdfDocument(readFileSync(source), options.certificateId, options.pin, options.config, {
        signer: options.signer,
        signerName: options.signerName,
        visible: options.placement ? { lines: options.lines, placement: options.placement } : undefined,
        onTimestamp: (t) => { if (!t.ok) timestampProblem = t.message ?? 'necunoscut'; },
      });
      mkdirSync(dirname(output), { recursive: true });
      // Write beside the target and rename, so a crash never leaves half a PDF under the final name.
      const partial = `${output}.partial`;
      writeFileSync(partial, signed);
      renameSync(partial, output);
      // Signed either way; without the timestamp that was asked for, say so.
      record(timestampProblem
        ? { source, output, outcome: 'signed', message: `Semnat fără marcă temporală: ${timestampProblem}` }
        : { source, output, outcome: 'signed' });
    } catch (err) {
      const raw = (err as Error).message ?? '';
      record({ source, output: null, outcome: 'failed', message: explain(err) });
      if (isPinError(raw)) { aborted = 'pin'; break; }
    }
  }

  const count = (o: FileOutcome) => results.filter((r) => r.outcome === o).length;
  return {
    results,
    signed: count('signed'),
    skipped: count('skipped'),
    failed: count('failed'),
    aborted,
    remaining: files.slice(results.length),
  };
}
