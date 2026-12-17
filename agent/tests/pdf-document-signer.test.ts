/**
 * Signing documents from any producer, with a placed signature box.
 *
 * The CMS blob comes from a throwaway self-signed certificate made with openssl,
 * so no token is involved. Poppler's pdfsig checks the result when it is installed.
 *
 * Run: npx tsx --test tests/pdf-document-signer.test.ts
 */

import { describe, it, before, after } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { mkdtempSync, rmSync, writeFileSync, readFileSync } from 'node:fs';
import { join } from 'node:path';
import { tmpdir } from 'node:os';
import { PDFDocument, StandardFonts, degrees } from 'pdf-lib';
import { signPdfDocument, type CmsSigner } from '../src/signing/pdf-signer.js';
import { inspectPdf, preparePdf, normalizePlacement, resolvePageIndex, PdfPrepareError } from '../src/signing/pdf-prepare.js';
import type { AgentConfig } from '../src/config.js';

const config = {} as AgentConfig;
const hasOpenssl = spawnSync('openssl', ['version']).status === 0;
const hasPdfsig = spawnSync('pdfsig', ['-v']).status === 0;

let dir = '';
let signer: CmsSigner;

before(() => {
  dir = mkdtempSync(join(tmpdir(), 'storno-sign-test-'));
  if (!hasOpenssl) return;
  execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-days', '2', '-subj', '/CN=Exemplu Semnatar/O=EXEMPLU SRL',
    '-keyout', join(dir, 'key.pem'), '-out', join(dir, 'cert.pem')], { stdio: 'ignore' });
  let n = 0;
  signer = async (data) => {
    const input = join(dir, `data-${n++}.bin`);
    writeFileSync(input, data);
    return execFileSync('openssl', ['cms', '-sign', '-binary', '-md', 'sha256', '-outform', 'DER',
      '-signer', join(dir, 'cert.pem'), '-inkey', join(dir, 'key.pem'), '-in', input], { maxBuffer: 1 << 20 });
  };
});

after(() => {
  if (dir) rmSync(dir, { recursive: true, force: true });
});

async function makePdf(opts: { pages?: number; objectStreams?: boolean; rotate?: number; form?: boolean } = {}): Promise<Buffer> {
  const doc = await PDFDocument.create();
  const font = await doc.embedFont(StandardFonts.Helvetica);
  for (let i = 0; i < (opts.pages ?? 1); i++) {
    const page = doc.addPage([595, 842]);
    page.drawText(`Proces-verbal de receptie, pagina ${i + 1}`, { x: 60, y: 780, size: 14, font });
    page.drawText('Semnatura:', { x: 60, y: 120, size: 11, font });
    if (opts.rotate) page.setRotation(degrees(opts.rotate));
  }
  if (opts.form) {
    const field = doc.getForm().createTextField('observatii');
    field.addToPage(doc.getPage(0), { x: 60, y: 300, width: 200, height: 20 });
  }
  return Buffer.from(await doc.save({ useObjectStreams: opts.objectStreams ?? true }));
}

const bottomRight = { page: 'last' as const, x: 0.68, y: 0.86, width: 0.27, height: 0.095 };
const lines = ['Semnat digital de Exemplu Semnatar', 'Data: 01.02.2027 10:30', 'Certificat calificat'];

/** Number of signatures pdfsig finds, all of which must validate. */
function validSignatures(pdf: Buffer): number {
  const file = join(dir, `out-${Math.random().toString(16).slice(2)}.pdf`);
  writeFileSync(file, pdf);
  // pdfinfo reads the page tree strictly: it fails when the update damaged an existing object
  const info = spawnSync('pdfinfo', [file], { encoding: 'utf-8' });
  assert.match(info.stdout, /^Pages:\s+[1-9]/m, `pdfinfo cannot read the signed file:\n${info.stderr}`);
  const out = spawnSync('pdfsig', ['-nocert', file], { encoding: 'utf-8' }).stdout;
  const total = (out.match(/^Signature #\d+:/gm) ?? []).length;
  const valid = (out.match(/Signature Validation: Signature is Valid\./g) ?? []).length;
  assert.equal(valid, total, `pdfsig found an invalid signature:\n${out}`);
  return total;
}

describe('placement helpers', () => {
  it('resolves first, last and out-of-range pages', () => {
    assert.equal(resolvePageIndex('first', 5), 0);
    assert.equal(resolvePageIndex('last', 5), 4);
    assert.equal(resolvePageIndex(3, 5), 2);
    assert.equal(resolvePageIndex(99, 5), 4);
    assert.equal(resolvePageIndex(0, 5), 0);
  });

  it('keeps the box on the page', () => {
    const p = normalizePlacement({ page: 1, x: 0.95, y: 1.4, width: 0.27, height: 0.095 });
    assert.ok(p.x + p.width <= 1.0001);
    assert.ok(p.y + p.height <= 1.0001);
    assert.ok(normalizePlacement({ page: 1, x: 0, y: 0, width: 0, height: 0 }).width >= 0.08);
  });
});

describe('inspectPdf', () => {
  it('reports pages as displayed, rotation applied', async () => {
    const info = await inspectPdf(await makePdf({ pages: 2, rotate: 90 }));
    assert.equal(info.pageCount, 2);
    assert.equal(info.pages[0].rotation, 90);
    assert.equal(Math.round(info.pages[0].width), 842);
    assert.equal(Math.round(info.pages[0].height), 595);
    assert.equal(info.signed, false);
  });

  it('rejects a file that is not a PDF', async () => {
    await assert.rejects(inspectPdf(Buffer.from('PK\x03\x04 not a pdf')), (e: unknown) => e instanceof PdfPrepareError && e.code === 'not-pdf');
  });
});

describe('preparePdf', () => {
  it('appends to the original bytes and never rewrites them', async () => {
    const pdf = await makePdf();
    const { preparedPdf, byteRange } = await preparePdf(pdf, { visible: { lines, placement: bottomRight } });
    assert.ok(preparedPdf.subarray(0, pdf.length).equals(pdf));
    assert.equal(byteRange[0], 0);
    assert.equal(byteRange[2] + byteRange[3], preparedPdf.length);
    assert.equal(preparedPdf[byteRange[1]], 0x3c); // "<"
    assert.equal(preparedPdf[byteRange[2] - 1], 0x3e); // ">"
  });

  it('updates a cross-reference stream file with a cross-reference stream', async () => {
    const { preparedPdf } = await preparePdf(await makePdf({ objectStreams: true }));
    const tail = preparedPdf.subarray(preparedPdf.length - 600).toString('latin1');
    assert.match(tail, /\/Type \/XRef/);
    assert.doesNotMatch(tail, /\btrailer\b/);
  });

  it('updates a classic file with a classic table', async () => {
    const { preparedPdf } = await preparePdf(await makePdf({ objectStreams: false }));
    assert.match(preparedPdf.subarray(preparedPdf.length - 400).toString('latin1'), /xref\n[\s\S]*trailer/);
  });

  it('turns the box on a rotated page', async () => {
    const { preparedPdf } = await preparePdf(await makePdf({ rotate: 90 }), { visible: { lines, placement: bottomRight } });
    assert.match(preparedPdf.toString('latin1'), /\/Matrix \[0 1 -1 0 0 0\]/);
  });

  it('keeps â and î, flattens ă ș ț', async () => {
    const { preparedPdf } = await preparePdf(await makePdf(), { visible: { lines: ['În fața mâinii știți'], placement: bottomRight } });
    assert.ok(preparedPdf.toString('latin1').includes('(\\316n fata m\\342inii stiti) Tj'));
  });
});

describe('signPdfDocument', { skip: !hasOpenssl && 'openssl not installed' }, () => {
  const cases: Array<[string, Parameters<typeof makePdf>[0]]> = [
    ['classic cross-reference table', { objectStreams: false }],
    ['cross-reference and object streams', { objectStreams: true, pages: 3 }],
    ['page rotated 90', { rotate: 90 }],
    ['page rotated 270', { rotate: 270, objectStreams: false }],
    ['existing form with fields', { form: true }],
  ];
  for (const [label, opts] of cases) {
    it(`signs a document with ${label}`, async () => {
      const pdf = await makePdf(opts);
      const signed = await signPdfDocument(pdf, 'test', undefined, config, { signer, signerName: 'Exemplu Semnatar', visible: { lines, placement: bottomRight } });
      // still loads, and the page count did not change
      const info = await inspectPdf(signed);
      assert.equal(info.pageCount, opts?.pages ?? 1);
      assert.equal(info.signed, true);
      if (hasPdfsig) assert.equal(validSignatures(signed), 1);
    });
  }

  it('signs without a visible box', async () => {
    const signed = await signPdfDocument(await makePdf(), 'test', undefined, config, { signer });
    if (hasPdfsig) assert.equal(validSignatures(signed), 1);
  });

  it('adds a second signature and leaves the first one valid', async () => {
    const once = await signPdfDocument(await makePdf({ pages: 2 }), 'test', undefined, config, { signer, visible: { lines, placement: bottomRight } });
    const twice = await signPdfDocument(once, 'test', undefined, config, { signer, visible: { lines, placement: { ...bottomRight, x: 0.05 } } });
    assert.ok(twice.subarray(0, once.length).equals(once));
    if (hasPdfsig) assert.equal(validSignatures(twice), 2);
  });

  it('writes the files used for the visual check', { skip: !process.env.KEEP_SIGNED && 'set KEEP_SIGNED=<dir> to keep the signed PDFs' }, async () => {
    const out = process.env.KEEP_SIGNED!;
    for (const [name, opts] of [['upright', {}], ['rot90', { rotate: 90 }], ['rot180', { rotate: 180 }], ['rot270', { rotate: 270 }]] as const) {
      const signed = await signPdfDocument(await makePdf(opts), 'test', undefined, config, { signer, visible: { lines: ['Semnat digital de Ștefan Țăranu-Mâțu', 'Data: 01.02.2027 10:30', 'Certificat calificat emis de Exemplu CA'], placement: bottomRight } });
      writeFileSync(join(out, `${name}.pdf`), signed);
    }
    assert.ok(readFileSync(join(out, 'upright.pdf')).length > 0);
  });
});

it('long signature lines are wrapped so the text can be larger', async () => {
  const { wrapSignatureLines } = await import('../src/signing/pdf-prepare.js');
  const lines = ['Semnat digital de Ana-Maria Exemplu (EXEMPLU CONSULTING SERVICES S.R.L.)', 'Data: 17.12.2026 19:25', 'Certificat calificat emis de Exemplu QCA G3'];
  const wrapped = wrapSignatureLines(lines, 150, 70);
  assert.ok(wrapped.length > lines.length && wrapped.length <= 6);
  assert.equal(wrapped.join(' '), lines.join(' '));
  assert.ok(Math.max(...wrapped.map((l) => l.length)) < lines[0].length);
  // Short lines in a wide box stay as they are.
  assert.deepEqual(wrapSignatureLines(['Semnat de Ana', 'Data: 17.12.2026'], 300, 40), ['Semnat de Ana', 'Data: 17.12.2026']);
});
