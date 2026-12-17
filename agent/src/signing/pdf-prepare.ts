/**
 * Prepare any PDF for a detached CMS signature, with the signature box placed
 * where the user chose.
 *
 * pdf-signer.ts has its own preparer for the PDFs Storno and DUKIntegrator
 * produce (classic cross-reference tables, read with regular expressions).
 * Documents that users bring from elsewhere use cross-reference streams,
 * compressed object streams, rotated pages and indirect /Annots arrays, so this
 * module reads the file with a real parser (pdf-lib) and then appends one
 * incremental update. The original bytes are never rewritten, which keeps any
 * signature already in the document valid.
 */

import { randomBytes } from 'node:crypto';
import {
  PDFDocument, PDFName, PDFDict, PDFArray, PDFRef, PDFHexString, PDFNumber,
  type PDFObject, type PDFPage,
} from 'pdf-lib';

export const SIGNATURE_PLACEHOLDER_LENGTH = 16384; // bytes kept for the CMS blob

/**
 * Where the signature box goes. x, y, width and height are fractions (0..1) of
 * the page as the reader sees it (after /Rotate, inside the CropBox), measured
 * from the top-left corner, the way a preview on screen measures them.
 */
export interface SignaturePlacement {
  /** 1-based page number, or the first / last page of whatever document is signed. */
  page: number | 'first' | 'last';
  x: number;
  y: number;
  width: number;
  height: number;
}

export interface VisibleSignature {
  lines: string[];
  placement: SignaturePlacement;
}

export interface PrepareOptions {
  visible?: VisibleSignature;
  signerName?: string;
  reason?: string;
  signingTime?: Date;
}

export interface PreparedPdf {
  preparedPdf: Buffer;
  byteRange: [number, number, number, number];
  /** Offset of the first hex digit of /Contents. */
  placeholderOffset: number;
}

export interface PdfPageInfo {
  /** Size in points as displayed (rotation applied). */
  width: number;
  height: number;
  rotation: number;
}

export interface PdfInfo {
  pageCount: number;
  pages: PdfPageInfo[];
  /** The document already carries at least one signature. */
  signed: boolean;
}

export class PdfPrepareError extends Error {
  constructor(public code: 'not-pdf' | 'encrypted' | 'unreadable' | 'no-pages', message: string) {
    super(message);
  }
}

async function load(pdf: Buffer): Promise<PDFDocument> {
  if (pdf.subarray(0, 1024).indexOf('%PDF-') === -1) {
    throw new PdfPrepareError('not-pdf', 'Fișierul nu este un document PDF.');
  }
  try {
    return await PDFDocument.load(pdf, { updateMetadata: false });
  } catch (err) {
    const msg = (err as Error).message ?? '';
    if (/encrypted/i.test(msg)) {
      throw new PdfPrepareError('encrypted', 'Documentul este protejat cu parolă sau criptat. Salvează o copie fără protecție și semneaz-o pe aceea.');
    }
    throw new PdfPrepareError('unreadable', `Documentul PDF nu poate fi citit: ${msg.split('\n')[0]}`);
  }
}

function rotationOf(page: PDFPage): number {
  return (((page.getRotation().angle % 360) + 360) % 360);
}

function pageInfo(page: PDFPage): PdfPageInfo {
  const box = page.getCropBox();
  const rotation = rotationOf(page);
  const sideways = rotation === 90 || rotation === 270;
  return { width: sideways ? box.height : box.width, height: sideways ? box.width : box.height, rotation };
}

export async function inspectPdf(pdf: Buffer): Promise<PdfInfo> {
  const doc = await load(pdf);
  const pages = doc.getPages().map(pageInfo);
  return { pageCount: pages.length, pages, signed: pdf.includes('/ByteRange') };
}

export function resolvePageIndex(page: SignaturePlacement['page'], pageCount: number): number {
  if (page === 'first') return 0;
  if (page === 'last') return pageCount - 1;
  return Math.min(Math.max(Math.trunc(page) || 1, 1), pageCount) - 1;
}

const clamp01 = (n: number) => Math.min(Math.max(Number.isFinite(n) ? n : 0, 0), 1);

/** Keep the box on the page and at a size that can hold text. */
export function normalizePlacement(p: SignaturePlacement): SignaturePlacement {
  const width = Math.min(Math.max(clamp01(p.width), 0.08), 1);
  const height = Math.min(Math.max(clamp01(p.height), 0.03), 1);
  const r4 = (n: number) => Math.round(n * 10000) / 10000;
  return {
    page: p.page,
    width: r4(width),
    height: r4(height),
    x: r4(Math.min(clamp01(p.x), 1 - width)),
    y: r4(Math.min(clamp01(p.y), 1 - height)),
  };
}

/**
 * Map the on-screen box to the page's own (unrotated) coordinate system.
 * Returns the widget /Rect and the size of the box as the reader sees it.
 */
function placeOnPage(page: PDFPage, placement: SignaturePlacement): { rect: [number, number, number, number]; viewWidth: number; viewHeight: number; rotation: number } {
  const p = normalizePlacement(placement);
  const box = page.getCropBox();
  const x0 = box.x, y0 = box.y, W = box.width, H = box.height;
  const x1 = x0 + W, y1 = y0 + H;
  const rotation = rotationOf(page);
  // (u, v): fractions from the top-left corner of the displayed page
  const map = (u: number, v: number): [number, number] => {
    switch (rotation) {
      case 90: return [x0 + v * W, y0 + u * H];
      case 180: return [x1 - u * W, y0 + v * H];
      case 270: return [x1 - v * W, y1 - u * H];
      default: return [x0 + u * W, y1 - v * H];
    }
  };
  const [ax, ay] = map(p.x, p.y);
  const [bx, by] = map(p.x + p.width, p.y + p.height);
  const sideways = rotation === 90 || rotation === 270;
  const round = (n: number) => Math.round(n * 100) / 100;
  return {
    rect: [round(Math.min(ax, bx)), round(Math.min(ay, by)), round(Math.max(ax, bx)), round(Math.max(ay, by))],
    viewWidth: round(p.width * (sideways ? H : W)),
    viewHeight: round(p.height * (sideways ? W : H)),
    rotation,
  };
}

/**
 * Text for the standard Helvetica font with WinAnsi encoding. That encoding has
 * â and î but not ă, ș, ț, so only those three lose their diacritics.
 */
function winAnsi(text: string): string {
  const flat = text
    .replace(/[ăĂ]/g, (c) => (c === 'ă' ? 'a' : 'A'))
    .replace(/[șşȘŞ]/g, (c) => (c === 'ș' || c === 'ş' ? 's' : 'S'))
    .replace(/[țţȚŢ]/g, (c) => (c === 'ț' || c === 'ţ' ? 't' : 'T'));
  let out = '';
  for (const ch of flat) {
    const code = ch.codePointAt(0)!;
    if (ch === '\\' || ch === '(' || ch === ')') out += `\\${ch}`;
    else if (code >= 0x20 && code <= 0x7e) out += ch;
    else if (code >= 0xa0 && code <= 0xff) out += `\\${code.toString(8)}`;
    else if (code > 0xff) out += ch.normalize('NFD').replace(/[^\x20-\x7e]/g, '') || '?';
  }
  return out;
}

// Average glyph width of Helvetica, as a share of the font size. Wide enough
// that Romanian names in capitals do not spill out of the box.
const AVG_GLYPH = 0.56;

const MAX_LINES = 6;
const MAX_FONT_SIZE = 11;

/**
 * Break long lines so the text can be set larger. A name followed by a company
 * on one line would otherwise shrink everything to fit the width. While the
 * width is what limits the type size, the longest line is split at the space
 * nearest its middle; a split that does not allow a larger size is dropped.
 * `w` and `h` only matter as a proportion. The panel's preview (src/ui/sign.js)
 * repeats this rule, keep the two alike.
 */
export function wrapSignatureLines(lines: string[], w: number, h: number): string[] {
  let text = lines.map((l) => l.trim()).filter(Boolean).slice(0, 5);
  // Capped like the type size itself: text that is already at the largest size is left alone.
  const sizeOf = (t: string[]) => Math.min(MAX_FONT_SIZE, h / (t.length * 1.22), w / (Math.max(...t.map((l) => l.length), 1) * AVG_GLYPH));
  while (text.length < MAX_LINES) {
    const i = text.reduce((best, l, k) => (l.length > text[best].length ? k : best), 0);
    const line = text[i];
    const mid = line.length / 2;
    let cut = -1;
    for (let k = 1; k < line.length - 1; k++) {
      if (line[k] === ' ' && (cut < 0 || Math.abs(k - mid) < Math.abs(cut - mid))) cut = k;
    }
    if (cut < 0) break;
    const next = [...text.slice(0, i), line.slice(0, cut), line.slice(cut + 1), ...text.slice(i + 1)];
    if (sizeOf(next) <= sizeOf(text) * 1.05) break;
    text = next;
  }
  return text;
}

/** The content stream of the signature box: a light panel with a border and the text lines. */
function appearanceStream(lines: string[], w: number, h: number): string {
  const pad = Math.min(6, Math.max(2, h * 0.08));
  const text = wrapSignatureLines(lines, w - 2 * pad, h - 2 * pad);
  const longest = Math.max(...text.map((l) => l.length), 1);
  const byHeight = (h - 2 * pad) / (text.length * 1.22);
  const byWidth = (w - 2 * pad) / (longest * AVG_GLYPH);
  const size = Math.round(Math.min(Math.max(Math.min(byHeight, byWidth), 3), MAX_FONT_SIZE) * 10) / 10;
  const leading = Math.round(size * 1.22 * 10) / 10;
  const blockHeight = leading * text.length;
  const firstBaseline = Math.round((h - (h - blockHeight) / 2 - size * 0.82) * 10) / 10;
  let s = `q 0.96 0.97 0.98 rg 0 0 ${w} ${h} re f 0.23 0.38 0.75 RG 0.75 w 0.375 0.375 ${w - 0.75} ${h - 0.75} re S Q\n`;
  if (text.length > 0) {
    s += `BT /F1 ${size} Tf 0.1 0.12 0.15 rg ${pad} ${firstBaseline} Td ${leading} TL `;
    s += text.map((l, i) => `${i > 0 ? 'T* ' : ''}(${winAnsi(l)}) Tj`).join(' ');
    s += ' ET\n';
  }
  return s;
}

function pdfDate(d: Date): string {
  const pad = (n: number) => String(n).padStart(2, '0');
  return `D:${d.getUTCFullYear()}${pad(d.getUTCMonth() + 1)}${pad(d.getUTCDate())}${pad(d.getUTCHours())}${pad(d.getUTCMinutes())}${pad(d.getUTCSeconds())}+00'00'`;
}

interface Update {
  ref: PDFRef;
  /** Everything between "N G obj\n" and "\nendobj". */
  body: Buffer;
}

function textBody(ref: PDFRef, obj: PDFObject | string): Update {
  return { ref, body: Buffer.from(typeof obj === 'string' ? obj : obj.toString(), 'latin1') };
}

/** Is the newest cross-reference section a stream (PDF 1.5+) or a classic table? */
function lastXref(pdf: Buffer): { offset: number; isStream: boolean; size: number } {
  const tail = pdf.subarray(Math.max(0, pdf.length - 2048)).toString('latin1');
  const matches = [...tail.matchAll(/startxref\s+(\d+)/g)];
  if (matches.length === 0) throw new PdfPrepareError('unreadable', 'Documentul PDF nu are startxref.');
  const offset = parseInt(matches[matches.length - 1][1], 10);
  const isStream = !/^\s*xref/.test(pdf.subarray(offset, offset + 40).toString('latin1'));
  // /Size of that section: in the stream's own dictionary, or in the trailer after a classic table.
  // The parser does not count object streams and cross-reference streams among its objects, so
  // this is the only reliable source for the next free object number.
  let dictAt = offset;
  if (!isStream) {
    const trailerAt = pdf.indexOf('trailer', offset);
    if (trailerAt !== -1) dictAt = trailerAt;
  }
  const size = pdf.subarray(dictAt, dictAt + 4096).toString('latin1').match(/\/Size\s+(\d+)/);
  return { offset, isStream, size: size ? parseInt(size[1], 10) : 0 };
}

export async function preparePdf(pdf: Buffer, options: PrepareOptions = {}): Promise<PreparedPdf> {
  const doc = await load(pdf);
  const ctx = doc.context;
  const pages = doc.getPages();
  if (pages.length === 0) throw new PdfPrepareError('no-pages', 'Documentul PDF nu are nicio pagină.');

  const rootRef = ctx.trailerInfo.Root as PDFRef | undefined;
  if (!(rootRef instanceof PDFRef)) throw new PdfPrepareError('unreadable', 'Documentul PDF nu are catalog.');
  const catalog = ctx.lookup(rootRef, PDFDict);

  const xref = lastXref(pdf);
  let nextNumber = Math.max(ctx.largestObjectNumber + 1, xref.size);
  const newRef = () => PDFRef.of(nextNumber++, 0);
  const updates: Update[] = [];
  const name = (n: string) => PDFName.of(n);

  // 1. The signature value, with room for the CMS blob
  const sigRef = newRef();
  const placeholderHex = '0'.repeat(SIGNATURE_PLACEHOLDER_LENGTH * 2);
  const sigParts = [
    '<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /adbe.pkcs7.detached',
    '/ByteRange [0 0000000000 0000000000 0000000000]',
    `/Contents <${placeholderHex}>`,
    `/M (${pdfDate(options.signingTime ?? new Date())})`,
  ];
  if (options.signerName) sigParts.push(`/Name ${PDFHexString.fromText(options.signerName).toString()}`);
  sigParts.push(`/Reason ${PDFHexString.fromText(options.reason ?? 'Semnatura electronica').toString()}`, '>>');
  updates.push(textBody(sigRef, sigParts.join('\n')));

  // 2. The field and its widget, on the chosen page
  const pageIndex = resolvePageIndex(options.visible?.placement.page ?? 'first', pages.length);
  const page = pages[pageIndex];
  const fieldRef = newRef();
  let rect: [number, number, number, number] = [0, 0, 0, 0];
  let appearance = '';
  if (options.visible) {
    const placed = placeOnPage(page, options.visible.placement);
    rect = placed.rect;
    const w = placed.viewWidth;
    const h = placed.viewHeight;
    const fontRef = newRef();
    const apRef = newRef();
    updates.push(textBody(fontRef, '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'));
    const content = Buffer.from(appearanceStream(options.visible.lines, w, h), 'latin1');
    // On a rotated page the box content is turned the other way, so the text reads upright on screen.
    const matrix = placed.rotation === 90 ? ' /Matrix [0 1 -1 0 0 0]'
      : placed.rotation === 180 ? ' /Matrix [-1 0 0 -1 0 0]'
      : placed.rotation === 270 ? ' /Matrix [0 -1 1 0 0 0]' : '';
    const head = `<< /Type /XObject /Subtype /Form /FormType 1 /BBox [0 0 ${w} ${h}]${matrix} /Resources << /Font << /F1 ${fontRef.objectNumber} 0 R >> >> /Length ${content.length} >>\nstream\n`;
    updates.push({ ref: apRef, body: Buffer.concat([Buffer.from(head, 'latin1'), content, Buffer.from('endstream', 'latin1')]) });
    appearance = ` /AP << /N ${apRef.objectNumber} 0 R >> /DA (/F1 8 Tf 0 g)`;
  }
  const fieldName = `Semnatura_${randomBytes(4).toString('hex')}`;
  updates.push(textBody(fieldRef,
    `<< /Type /Annot /Subtype /Widget /FT /Sig /T (${fieldName}) /V ${sigRef.objectNumber} 0 R /F 132 /Rect [${rect.join(' ')}] /P ${page.ref.objectNumber} ${page.ref.generationNumber} R${appearance} >>`));

  // 3. AcroForm: add the field, set SigFlags (SignaturesExist | AppendOnly)
  const withField = (arr: PDFArray | undefined): PDFArray => {
    const next = arr ? arr.clone(ctx) : ctx.obj([]);
    next.push(fieldRef);
    return next;
  };
  const patchForm = (form: PDFDict): PDFDict => {
    const next = form.clone(ctx);
    const fields = form.get(name('Fields'));
    if (fields instanceof PDFRef) {
      updates.push(textBody(fields, withField(ctx.lookupMaybe(fields, PDFArray))));
    } else {
      next.set(name('Fields'), withField(fields instanceof PDFArray ? fields : undefined));
    }
    next.set(name('SigFlags'), PDFNumber.of(3));
    return next;
  };
  const acro = catalog.get(name('AcroForm'));
  if (acro instanceof PDFRef) {
    updates.push(textBody(acro, patchForm(ctx.lookup(acro, PDFDict))));
  } else {
    const nextCatalog = catalog.clone(ctx);
    if (acro instanceof PDFDict) {
      nextCatalog.set(name('AcroForm'), patchForm(acro));
    } else {
      const formRef = newRef();
      updates.push(textBody(formRef, `<< /Fields [${fieldRef.objectNumber} 0 R] /SigFlags 3 >>`));
      nextCatalog.set(name('AcroForm'), formRef);
    }
    updates.push(textBody(rootRef, nextCatalog));
  }

  // 4. The page's /Annots
  const annots = page.node.get(name('Annots'));
  if (annots instanceof PDFRef) {
    updates.push(textBody(annots, withField(ctx.lookupMaybe(annots, PDFArray))));
  } else {
    const nextPage = page.node.clone(ctx);
    nextPage.set(name('Annots'), withField(annots instanceof PDFArray ? annots : undefined));
    updates.push(textBody(page.ref, nextPage));
  }

  // 5. Serialise the incremental update
  const chunks: Buffer[] = [pdf, Buffer.from('\n', 'latin1')];
  let length = pdf.length + 1;
  const offsets: Array<{ num: number; gen: number; offset: number }> = [];
  for (const u of updates) {
    offsets.push({ num: u.ref.objectNumber, gen: u.ref.generationNumber, offset: length });
    const obj = Buffer.concat([Buffer.from(`${u.ref.objectNumber} ${u.ref.generationNumber} obj\n`, 'latin1'), u.body, Buffer.from('\nendobj\n', 'latin1')]);
    chunks.push(obj);
    length += obj.length;
  }

  const trailerKeys = [`/Root ${rootRef.objectNumber} ${rootRef.generationNumber} R`];
  const info = ctx.trailerInfo.Info;
  if (info instanceof PDFRef) trailerKeys.push(`/Info ${info.objectNumber} ${info.generationNumber} R`);
  const id = ctx.trailerInfo.ID;
  if (id) trailerKeys.push(`/ID ${id.toString()}`);
  trailerKeys.push(`/Prev ${xref.offset}`);

  const xrefOffset = length;
  if (xref.isStream) {
    // A file that uses cross-reference streams must be updated with one too.
    const xrefRef = newRef();
    offsets.push({ num: xrefRef.objectNumber, gen: 0, offset: xrefOffset });
    offsets.sort((a, b) => a.num - b.num);
    const index: number[] = [];
    const rows: Buffer[] = [];
    for (let i = 0; i < offsets.length; i++) {
      if (i === 0 || offsets[i].num !== offsets[i - 1].num + 1) index.push(offsets[i].num, 0);
      index[index.length - 1]++;
      const row = Buffer.alloc(7);
      row.writeUInt8(1, 0);
      row.writeUInt32BE(offsets[i].offset, 1);
      row.writeUInt16BE(offsets[i].gen, 5);
      rows.push(row);
    }
    const data = Buffer.concat(rows);
    const head = `${xrefRef.objectNumber} 0 obj\n<< /Type /XRef /Size ${nextNumber} /W [1 4 2] /Index [${index.join(' ')}] ${trailerKeys.join(' ')} /Length ${data.length} >>\nstream\n`;
    chunks.push(Buffer.from(head, 'latin1'), data, Buffer.from(`\nendstream\nendobj\nstartxref\n${xrefOffset}\n%%EOF\n`, 'latin1'));
  } else {
    offsets.sort((a, b) => a.num - b.num);
    let table = 'xref\n';
    let i = 0;
    while (i < offsets.length) {
      let j = i;
      while (j + 1 < offsets.length && offsets[j + 1].num === offsets[j].num + 1) j++;
      table += `${offsets[i].num} ${j - i + 1}\n`;
      for (let k = i; k <= j; k++) table += `${String(offsets[k].offset).padStart(10, '0')} ${String(offsets[k].gen).padStart(5, '0')} n \n`;
      i = j + 1;
    }
    table += `trailer\n<< /Size ${nextNumber} ${trailerKeys.join(' ')} >>\nstartxref\n${xrefOffset}\n%%EOF\n`;
    chunks.push(Buffer.from(table, 'latin1'));
  }

  const prepared = Buffer.concat(chunks);

  // 6. Fill in /ByteRange now that every offset is known
  const contentsKey = Buffer.from(`/Contents <${placeholderHex.slice(0, 16)}`, 'latin1');
  const contentsAt = prepared.indexOf(contentsKey, pdf.length);
  if (contentsAt === -1) throw new Error('Failed to locate /Contents placeholder');
  const valueStart = contentsAt + '/Contents '.length; // the "<"
  const valueEnd = valueStart + 1 + SIGNATURE_PLACEHOLDER_LENGTH * 2 + 1; // just past ">"
  const byteRange: [number, number, number, number] = [0, valueStart, valueEnd, prepared.length - valueEnd];
  const placeholder = '/ByteRange [0 0000000000 0000000000 0000000000]';
  const rangeAt = prepared.indexOf(Buffer.from(placeholder, 'latin1'), pdf.length);
  if (rangeAt === -1) throw new Error('Failed to locate /ByteRange placeholder');
  const filled = `/ByteRange [0 ${String(byteRange[1]).padStart(10, '0')} ${String(byteRange[2]).padStart(10, '0')} ${String(byteRange[3]).padStart(10, '0')}]`;
  prepared.write(filled.padEnd(placeholder.length, ' '), rangeAt, 'latin1');

  return { preparedPdf: prepared, byteRange, placeholderOffset: valueStart + 1 };
}
