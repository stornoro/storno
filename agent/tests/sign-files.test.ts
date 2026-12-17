/**
 * Bulk signing of local files, the saved preference and the `sign` command's options.
 * The CMS blob is a stand-in: the files' structure is what these tests look at.
 *
 * Run: npx tsx --test tests/sign-files.test.ts
 */

import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, rmSync, writeFileSync, readFileSync, existsSync, mkdirSync, readdirSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { PDFDocument } from 'pdf-lib';
import { collectFiles, outputPathFor, signFiles, signatureLines, isPinError } from '../src/signing/sign-files.js';
import { quickPlacement, sanitizePreferences, DEFAULT_PREFERENCES, BOX } from '../src/signing/preferences.js';
import { parseSignArgs, effectivePreferences } from '../src/cli/sign.js';
import type { AgentConfig } from '../src/config.js';

const config = {} as AgentConfig;
const fakeSigner = async () => Buffer.from('3003020100', 'hex');
let dir = '';

async function pdfBytes(): Promise<Buffer> {
  const doc = await PDFDocument.create();
  doc.addPage([595, 842]);
  return Buffer.from(await doc.save());
}

before(async () => {
  dir = mkdtempSync(join(tmpdir(), 'storno-signfiles-'));
  const pdf = await pdfBytes();
  for (const name of ['contract.pdf', 'pv receptie.PDF', 'anexa.pdf']) writeFileSync(join(dir, name), pdf);
  writeFileSync(join(dir, 'note.txt'), 'not a pdf');
  writeFileSync(join(dir, 'fals.pdf'), 'this is not a pdf at all');
  writeFileSync(join(dir, 'vechi-semnat.pdf'), pdf);
  mkdirSync(join(dir, 'sub'));
  writeFileSync(join(dir, 'sub', 'adanc.pdf'), pdf);
});

after(() => { if (dir) rmSync(dir, { recursive: true, force: true }); });

const base = () => ({
  certificateId: 'test', config, placement: quickPlacement('bottom-right'), lines: ['Semnat digital de Exemplu'],
  suffix: '-semnat', outputDir: null as string | null, signer: fakeSigner,
});

describe('collectFiles', () => {
  it('lists the PDFs directly in a folder, without signed copies, other types or subfolders', () => {
    const { files, missing } = collectFiles([dir], '-semnat');
    assert.deepEqual(files.map((f) => f.slice(dir.length + 1)), ['anexa.pdf', 'contract.pdf', 'fals.pdf', 'pv receptie.PDF']);
    assert.deepEqual(missing, []);
  });

  it('keeps a file named explicitly, reports missing paths, drops duplicates', () => {
    const signedCopy = join(dir, 'vechi-semnat.pdf');
    const { files, missing } = collectFiles([signedCopy, signedCopy, join(dir, 'lipsa.pdf')], '-semnat');
    assert.deepEqual(files, [signedCopy]);
    assert.deepEqual(missing, [join(dir, 'lipsa.pdf')]);
  });
});

describe('outputPathFor', () => {
  it('puts the suffix before the extension, next to the original or in the chosen folder', () => {
    assert.equal(outputPathFor('/a/b/contract.pdf', '-semnat', null), '/a/b/contract-semnat.pdf');
    assert.equal(outputPathFor('/a/b/PV.PDF', '-semnat', '/out'), '/out/PV-semnat.PDF');
  });
});

describe('signFiles', () => {
  it('writes signed copies, leaves originals untouched, reports a bad file and goes on', async () => {
    const original = readFileSync(join(dir, 'contract.pdf'));
    const { files } = collectFiles([dir], '-semnat');
    const seen: string[] = [];
    const summary = await signFiles(files, { ...base(), onProgress: (done, total, r) => seen.push(`${done}/${total} ${r.outcome}`) });
    assert.equal(summary.signed, 3);
    assert.equal(summary.failed, 1);
    assert.equal(summary.aborted, null);
    assert.deepEqual(seen, ['1/4 signed', '2/4 signed', '3/4 failed', '4/4 signed']);
    assert.match(summary.results[2].message!, /PDF/);
    assert.ok(readFileSync(join(dir, 'contract.pdf')).equals(original));
    const signed = readFileSync(join(dir, 'contract-semnat.pdf'));
    assert.ok(signed.subarray(0, original.length).equals(original));
    assert.ok(signed.includes('/adbe.pkcs7.detached'));
    assert.equal(readdirSync(dir).filter((f) => f.endsWith('.partial')).length, 0);
  });

  it('skips files that already have a signed copy, unless told to overwrite', async () => {
    const file = join(dir, 'anexa.pdf');
    const again = await signFiles([file], base());
    assert.equal(again.skipped, 1);
    assert.equal(again.signed, 0);
    const forced = await signFiles([file], { ...base(), overwrite: true });
    assert.equal(forced.signed, 1);
  });

  it('refuses to write over the original', async () => {
    const summary = await signFiles([join(dir, 'contract.pdf')], { ...base(), suffix: '' });
    assert.equal(summary.failed, 1);
    assert.match(summary.results[0].message!, /original/);
  });

  it('writes into the output folder when one is set', async () => {
    const out = join(dir, 'semnate');
    const summary = await signFiles([join(dir, 'sub', 'adanc.pdf')], { ...base(), outputDir: out });
    assert.equal(summary.signed, 1);
    assert.ok(existsSync(join(out, 'adanc-semnat.pdf')));
  });

  it('stops the batch at a PIN error and leaves the rest untouched', async () => {
    const files = [join(dir, 'sub', 'adanc.pdf'), join(dir, 'contract.pdf'), join(dir, 'anexa.pdf')];
    let calls = 0;
    const summary = await signFiles(files, { ...base(), overwrite: true, signer: async () => { calls++; throw new Error('PIN verification failed'); } });
    assert.equal(calls, 1);
    assert.equal(summary.aborted, 'pin');
    assert.equal(summary.failed, 1);
    assert.deepEqual(summary.remaining, files.slice(1));
    assert.ok(!existsSync(join(dir, 'sub', 'adanc-semnat.pdf')));
  });

  it('stops when cancelled', async () => {
    const summary = await signFiles([join(dir, 'contract.pdf')], { ...base(), cancelled: () => true });
    assert.equal(summary.aborted, 'cancelled');
    assert.equal(summary.results.length, 0);
  });

  it('signs without a box when the placement is null', async () => {
    const summary = await signFiles([join(dir, 'contract.pdf')], { ...base(), placement: null, suffix: '-invizibil' });
    assert.equal(summary.signed, 1);
    assert.ok(!readFileSync(join(dir, 'contract-invizibil.pdf')).includes('/Subtype /Form'));
  });
});

describe('signatureLines', () => {
  it('builds the box text from the certificate', () => {
    const { lines, name } = signatureLines({ subject: 'Ion Exemplu (EXEMPLU CONSULT S.R.L.)', issuer: 'Exemplu CA' }, undefined, new Date(2027, 1, 3, 9, 5));
    assert.equal(name, 'Ion Exemplu');
    assert.deepEqual(lines, ['Semnat digital de Ion Exemplu (EXEMPLU CONSULT S.R.L.)', 'Data: 03.02.2027 09:05', 'Certificat calificat emis de Exemplu CA']);
  });

  it('recognises PIN errors from every signer', () => {
    for (const m of ['PIN verification failed', 'Failed to set PIN on certificate', 'CKR_PIN_INCORRECT', 'PIN_REQUIRED: x']) assert.ok(isPinError(m));
    assert.ok(!isPinError('Documentul PDF nu poate fi citit'));
  });
});

describe('preferences', () => {
  it('places the quick positions inside the page margins', () => {
    const br = quickPlacement('bottom-right');
    assert.equal(br.page, 'last');
    assert.ok(Math.abs(br.x + BOX.width + BOX.marginX - 1) < 1e-9);
    assert.ok(Math.abs(br.y + BOX.height + BOX.marginY - 1) < 1e-9);
    assert.equal(quickPlacement('top-left', 2).x, BOX.marginX);
    assert.equal(quickPlacement('top-left', 2).page, 2);
    assert.ok(Math.abs(quickPlacement('bottom-center').x - (1 - BOX.width) / 2) < 1e-9);
  });

  it('falls back to defaults on a damaged file', () => {
    assert.deepEqual(sanitizePreferences(null), DEFAULT_PREFERENCES);
    const p = sanitizePreferences({ certificateId: '  ', visible: 'no', suffix: '../../x', placement: { page: -3, x: 'a', y: 9 }, confirmed: 'yes' });
    assert.equal(p.certificateId, null);
    assert.equal(p.suffix, '-semnat');
    assert.equal(p.placement.page, 'last');
    assert.equal(p.confirmed, false);
    assert.ok(p.placement.y + p.placement.height <= 1.0001);
  });
});

describe('sign command options', () => {
  it('applies this run\'s options over the saved preference', () => {
    const saved = sanitizePreferences({ certificateId: 'AAA', placement: quickPlacement('top-left', 'first'), confirmed: true });
    assert.deepEqual(effectivePreferences(saved, parseSignArgs(['a.pdf'])), saved);
    const run = effectivePreferences(saved, parseSignArgs(['a.pdf', '--position', 'bottom-center', '--cert', 'BBB', '--suffix', '_s', '--out-dir', '/tmp/x']));
    assert.equal(run.certificateId, 'BBB');
    assert.equal(run.placement.page, 'first');
    assert.ok(Math.abs(run.placement.x - (1 - BOX.width) / 2) < 1e-9);
    assert.equal(run.suffix, '_s');
    assert.equal(run.outputDir, '/tmp/x');
    assert.equal(effectivePreferences(saved, parseSignArgs(['--page', '3'])).placement.page, 3);
    assert.equal(effectivePreferences(saved, parseSignArgs(['--invisible'])).visible, false);
    const box = effectivePreferences(saved, parseSignArgs(['--box', '0.1,0.2,0.3,0.1'])).placement;
    assert.deepEqual([box.x, box.y, box.width, box.height], [0.1, 0.2, 0.3, 0.1]);
  });

  it('rejects malformed options', () => {
    for (const bad of [['--position', 'middle'], ['--page', '0'], ['--box', '1,2,3'], ['--box', '0.1,0.2,2,0.1'], ['--nope'], ['--cert']]) {
      assert.throws(() => parseSignArgs(bad), /./, bad.join(' '));
    }
  });
});
