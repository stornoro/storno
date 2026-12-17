import * as pdfjsLib from '/ui/assets/pdf.min.mjs';

pdfjsLib.GlobalWorkerOptions.workerSrc = '/ui/assets/pdf.worker.min.mjs';

const $ = (id) => document.getElementById(id);

const sid = decodeURIComponent(location.pathname.split('/').filter(Boolean).pop() || '');
const base = `/ui/sessions/${encodeURIComponent(sid)}`;

const EXPIRED_TEXT = 'Sesiunea a expirat. Închide această pagină și pornește din nou semnarea din Storno Agent.';
const NO_PREVIEW_TEXT = 'Nu pot afișa acest document. Îl poți semna în continuare cu poziția aleasă.';
const OFFLINE_TEXT = 'Nu pot contacta agentul. Verifică dacă rulează.';

const QUICK = [
  { label: 'Dreapta jos', h: 'right', v: 'bottom' },
  { label: 'Centru jos', h: 'center', v: 'bottom' },
  { label: 'Stânga jos', h: 'left', v: 'bottom' },
  { label: 'Dreapta sus', h: 'right', v: 'top' },
  { label: 'Centru sus', h: 'center', v: 'top' },
  { label: 'Stânga sus', h: 'left', v: 'top' },
];

// Words that usually sit right above the place where someone signs.
const SIGNATURE_TERMS = [
  'semnatura', 'semnat de', 'l.s.', 'stampila', 'reprezentant legal', 'administrator',
  'beneficiar', 'prestator', 'furnizor', 'cumparator', 'director',
];

const els = {};
for (const id of [
  'fatal', 'prevBtn', 'nextBtn', 'lastBtn', 'pageLabel', 'stage', 'page', 'pageMsg', 'sigbox', 'sigboxText',
  'moveNote', 'moveNoteText', 'moveNoteBtn', 'placementInfo', 'form', 'subtitle', 'hint', 'filesSection',
  'fileList', 'suggestion', 'suggestionText', 'suggestionBtn', 'controls', 'quick', 'noBox', 'certLoading',
  'certEmpty', 'reloadBtn', 'certPick', 'certSelect', 'certSelectLabel', 'certText', 'certMeta', 'pinBlock',
  'pin', 'pinToggle', 'pinNote', 'remember', 'pinAlert', 'progress', 'progressCount', 'progressName',
  'progressBar', 'progressCounters', 'status', 'mainBtn', 'summary', 'summaryTitle', 'summaryLists',
  'revealBtn', 'retryBtn', 'summaryNote', 'revealMsg',
]) els[id] = $(id);

// Everything the screen shows comes from this object. pdf.js handles live outside it.
const state = {
  files: [],
  suffix: '-semnat',
  outputDir: null,
  confirmed: false,
  certs: [],
  certsLoading: true,
  box: { width: 0.27, height: 0.095, marginX: 0.05, marginY: 0.04 },
  // x and y are fractions of the page from the top-left corner. page is "first", "last" or a 1-based number.
  placement: { page: 'last', x: 0.68, y: 0.865 },
  visible: true,
  touched: false,
  prefCertId: null,
  certId: '',
  pin: '',
  showPin: false,
  preview: { index: 0, status: 'loading', pages: 0, page: 1 },
  suggestion: null,
  results: new Map(),
  run: { active: false, done: false, total: 0, position: 0, current: -1, counts: { signed: 0, skipped: 0, failed: 0 } },
  pinError: '',
  fatal: '',
  expired: false,
};

let pdfTask = null;
let pdfDoc = null;
let renderTask = null;
let renderSeq = 0;
let openSeq = 0;
let pollTimer = null;
let drag = null;
let lastStageWidth = 0;
let resizeTimer = null;

/* ---------- small helpers ---------- */

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined) node.textContent = text;
  return node;
}

const clamp = (v, lo, hi) => Math.min(hi, Math.max(lo, v));
const round4 = (v) => Math.round(v * 10000) / 10000;
const plural = (n, one, many) => (n === 1 ? one : many);

function formatSize(bytes) {
  const mb = (Number(bytes) || 0) / 1048576;
  // Small files would all read "0,0 MB".
  if (mb < 0.1) return `${Math.max(1, Math.round((Number(bytes) || 0) / 1024))} KB`;
  return `${mb.toLocaleString('ro-RO', { minimumFractionDigits: 1, maximumFractionDigits: 1 })} MB`;
}

function formatDate(iso) {
  const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(iso || ''));
  return m ? `${m[3]}.${m[2]}.${m[1]}` : '';
}

function locked() {
  return state.run.active || state.run.done || state.expired || Boolean(state.fatal);
}

/* ---------- page rule: first / last / number ---------- */

// One placement serves files with different page counts, so the page is stored
// relative to the file it was chosen on.
function encodePage(n, pages) {
  if (pages <= 1 || n === pages) return 'last';
  if (n === 1) return 'first';
  return n;
}

function resolvePage(page, pages) {
  if (!pages) return null;
  if (page === 'first') return 1;
  if (page === 'last') return pages;
  return clamp(Number(page) || pages, 1, pages);
}

function shownBoxPage() {
  return resolvePage(state.placement.page, state.preview.pages);
}

function describePlacement() {
  const p = state.placement.page;
  if (!state.visible) return 'Semnătura se adaugă fără casetă vizibilă.';
  if (p === 'last') return 'Semnătura apare pe ultima pagină a fiecărui document.';
  if (p === 'first') return 'Semnătura apare pe prima pagină a fiecărui document.';
  return `Semnătura apare pe pagina ${p}. Documentele mai scurte o primesc pe ultima pagină.`;
}

/* ---------- network ---------- */

async function api(method, url, body) {
  let res;
  try {
    res = await fetch(url, {
      method,
      headers: method === 'POST' ? { 'Content-Type': 'application/json', 'X-Storno-Agent': '1' } : undefined,
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch {
    return { ok: false, status: 0, data: null };
  }
  let data = null;
  try { data = await res.json(); } catch { /* an empty or non-JSON body is fine */ }
  if (res.status === 404) expire();
  return { ok: res.ok, status: res.status, data };
}

function expire() {
  if (state.expired) return;
  state.expired = true;
  state.fatal = EXPIRED_TEXT;
  clearTimeout(pollTimer);
  renderAll();
}

/* ---------- session ---------- */

function applySession(data, first) {
  state.files = (data.files || []).map((f) => ({
    index: f.index, name: String(f.name ?? ''), size: f.size, folder: f.folder, pages: 0,
    ...(first ? {} : state.files.find((o) => o.index === f.index) || {}),
  }));
  state.certs = data.certificates || [];
  state.certsLoading = Boolean(data.certificatesLoading);
  if (data.box) state.box = { ...state.box, ...data.box };

  if (first) {
    const prefs = data.preferences || {};
    state.suffix = prefs.suffix || state.suffix;
    state.outputDir = prefs.outputDir || null;
    state.confirmed = Boolean(prefs.confirmed);
    state.visible = prefs.visible !== false;
    state.prefCertId = prefs.certificateId || null;
    const pl = prefs.placement || {};
    const page = pl.page === 'first' || pl.page === 'last' || Number.isInteger(pl.page) ? pl.page : 'last';
    state.placement = {
      page,
      x: clamp(Number(pl.x) || 0, 0, 1 - state.box.width),
      y: clamp(Number(pl.y) || 0, 0, 1 - state.box.height),
    };
  }
  ensureCert();
}

// Keep the user's pick when it is still on the list, otherwise fall back to the saved one or the only one.
function ensureCert() {
  if (state.certs.some((c) => c.id === state.certId)) return;
  if (state.certs.length === 1) state.certId = state.certs[0].id;
  else if (state.certs.some((c) => c.id === state.prefCertId)) state.certId = state.prefCertId;
  else state.certId = '';
}

async function refreshSession() {
  clearTimeout(pollTimer);
  const r = await api('GET', base);
  if (state.expired) return;
  if (r.ok && r.data) {
    applySession(r.data, false);
    renderAll();
  }
  if (!r.ok || state.certsLoading) pollTimer = setTimeout(refreshSession, 2000);
}

function currentCert() {
  return state.certs.find((c) => c.id === state.certId) || null;
}

function needsPin(cert = currentCert()) {
  return Boolean(cert) && cert.kind === 'token' && cert.pinStored === false;
}

/* ---------- preview: loading a file ---------- */

async function openFile(index) {
  const mine = ++openSeq;
  state.preview = { index, status: 'loading', pages: 0, page: 1 };
  state.suggestion = null;
  renderAll();

  if (pdfTask) { pdfTask.destroy(); pdfTask = null; pdfDoc = null; }
  if (renderTask) { renderTask.cancel(); renderTask = null; }
  renderSeq++;
  els.page.querySelector('canvas')?.remove();

  try {
    const task = pdfjsLib.getDocument({ url: `${base}/files/${index}` });
    pdfTask = task;
    const doc = await task.promise;
    if (mine !== openSeq) { task.destroy(); return; }
    pdfDoc = doc;
    const file = state.files.find((f) => f.index === index);
    if (file) file.pages = doc.numPages;
    state.preview = { index, status: 'ready', pages: doc.numPages, page: shownBoxPage0(doc.numPages) };
  } catch (err) {
    if (mine !== openSeq) return;
    if (err && err.status === 404) { expire(); return; }
    state.preview = { index, status: 'error', pages: 0, page: 1 };
  }
  renderAll();
  if (state.preview.status === 'ready') {
    renderPage();
    findSuggestion(pdfDoc, mine);
  }
}

// Start on the page where the signature will land, so the box is visible at once.
function shownBoxPage0(pages) {
  return resolvePage(state.placement.page, pages) || 1;
}

async function renderPage() {
  const doc = pdfDoc;
  if (!doc) return;
  const mine = ++renderSeq;
  if (renderTask) { renderTask.cancel(); renderTask = null; }
  try {
    const page = await doc.getPage(state.preview.page);
    if (mine !== renderSeq) return;
    const natural = page.getViewport({ scale: 1 });
    els.page.style.aspectRatio = `${natural.width} / ${natural.height}`;
    els.page.style.setProperty('--page-ratio', String(natural.width / natural.height));
    const cssWidth = els.page.clientWidth;
    if (!cssWidth) return;
    const ratio = Math.min(window.devicePixelRatio || 1, 3);
    const viewport = page.getViewport({ scale: (cssWidth / natural.width) * ratio });
    // A fresh canvas per render: a cancelled task may still hold the old one.
    const canvas = document.createElement('canvas');
    canvas.width = Math.floor(viewport.width);
    canvas.height = Math.floor(viewport.height);
    const task = page.render({ canvasContext: canvas.getContext('2d'), viewport });
    renderTask = task;
    await task.promise;
    if (mine !== renderSeq) return;
    els.page.querySelector('canvas')?.remove();
    els.page.prepend(canvas);
    els.pageMsg.textContent = '';
    layoutBox();
  } catch (err) {
    if (mine !== renderSeq || (err && err.name === 'RenderingCancelledException')) return;
    if (err && err.status === 404) { expire(); return; }
    state.preview.status = 'error';
    renderAll();
  }
}

/* ---------- suggestion ---------- */

const fold = (s) => s.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();

async function findSuggestion(doc, mine) {
  const pages = doc.numPages;
  const order = pages > 1 ? [pages, 1] : [1];
  try {
    for (const num of order) {
      const page = await doc.getPage(num);
      const viewport = page.getViewport({ scale: 1 });
      const content = await page.getTextContent();
      let best = null;
      for (const item of content.items) {
        if (typeof item.str !== 'string' || !item.str.trim() || !item.transform) continue;
        const text = fold(item.str);
        if (!SIGNATURE_TERMS.some((t) => text.includes(t))) continue;
        const [px, py] = viewport.convertToViewportPoint(item.transform[4], item.transform[5]);
        if (!best || py > best.py) best = { px, py, width: item.width || 0 };
      }
      if (mine !== openSeq) return;
      if (best) {
        state.suggestion = suggestionFor(best, viewport, num);
        renderSuggestion();
        return;
      }
    }
  } catch {
    // A page without readable text just gets no suggestion.
  }
}

function suggestionFor(hit, viewport, pageNum) {
  const { width: w, height: h, marginY } = state.box;
  const gap = 0.01;
  const left = hit.px / viewport.width;
  let x = left;
  let y = hit.py / viewport.height + gap;
  if (y + h > 1 - marginY) {
    // No room below. Width is only reliable on upright pages, so rotated ones use the left edge.
    const textEnd = viewport.rotation % 360 === 0 ? (hit.px + hit.width) / viewport.width : left;
    x = textEnd + gap;
    y = hit.py / viewport.height - h / 2;
  }
  return { page: pageNum, x: clamp(x, 0, 1 - w), y: clamp(y, 0, 1 - h) };
}

/* ---------- placement ---------- */

function placeAt(x, y, pageNum = state.preview.page) {
  if (locked() || state.preview.status !== 'ready') return;
  state.placement = {
    page: encodePage(pageNum, state.preview.pages),
    x: clamp(x, 0, 1 - state.box.width),
    y: clamp(y, 0, 1 - state.box.height),
  };
  state.touched = true;
  renderPlacement();
}

function applyQuick(q) {
  const { width, height, marginX, marginY } = state.box;
  const x = q.h === 'left' ? marginX : q.h === 'center' ? (1 - width) / 2 : 1 - marginX - width;
  const y = q.v === 'top' ? marginY : 1 - marginY - height;
  placeAt(x, y);
}

function quickSpot(q) {
  const { width, height, marginX, marginY } = state.box;
  return {
    x: q.h === 'left' ? marginX : q.h === 'center' ? (1 - width) / 2 : 1 - marginX - width,
    y: q.v === 'top' ? marginY : 1 - marginY - height,
  };
}

function goToPage(n) {
  if (!state.preview.pages) return;
  state.preview.page = clamp(n, 1, state.preview.pages);
  renderPlacement();
  renderNav();
  renderPage();
}

/* ---------- rendering ---------- */

function renderAll() {
  renderFatal();
  renderHeader();
  renderFiles();
  renderNav();
  renderPlacement();
  renderSuggestion();
  renderCert();
  renderRun();
  renderMain();
  renderPreviewMessage();
}

function renderFatal() {
  els.fatal.hidden = !state.fatal;
  els.fatal.textContent = state.fatal;
  els.controls.disabled = locked();
  els.page.style.pointerEvents = locked() ? 'none' : '';
}

function renderHeader() {
  const n = state.files.length;
  els.subtitle.textContent = n === 1 ? state.files[0].name : `${n} ${plural(n, 'document', 'documente')}`;
  els.hint.hidden = state.confirmed;
}

function outcomeText(result) {
  if (result === 'working') return 'se semnează…';
  if (result.outcome === 'signed') return 'semnat';
  if (result.outcome === 'skipped') return result.message ? `sărit: ${result.message}` : 'sărit';
  return result.message ? `eșuat: ${result.message}` : 'eșuat';
}

function renderFiles() {
  els.filesSection.hidden = state.files.length < 2;
  if (state.files.length < 2) return;
  const hadFocus = els.fileList.contains(document.activeElement);
  const focusedIndex = hadFocus ? document.activeElement.dataset.index : null;
  els.fileList.replaceChildren();
  for (const file of state.files) {
    const li = el('li');
    const btn = el('button', 'file');
    btn.type = 'button';
    btn.dataset.index = String(file.index);
    btn.disabled = state.expired;
    if (file.index === state.preview.index) btn.setAttribute('aria-current', 'true');
    btn.append(el('span', 'file-name', file.name));
    const pages = file.pages ? ` · ${file.pages} ${plural(file.pages, 'pagină', 'pagini')}` : '';
    btn.append(el('span', 'file-meta', `${formatSize(file.size)}${pages}`));
    const result = state.run.active && state.run.current === file.index ? 'working' : state.results.get(file.index);
    if (result) {
      const kind = result === 'working' ? 'working' : result.outcome;
      btn.append(el('span', `file-outcome outcome-${kind}`, outcomeText(result)));
    }
    li.append(btn);
    els.fileList.append(li);
  }
  if (focusedIndex !== null) els.fileList.querySelector(`[data-index="${focusedIndex}"]`)?.focus();
}

function renderNav() {
  const { page, pages, status } = state.preview;
  const ready = status === 'ready';
  els.pageLabel.textContent = ready ? `Pagina ${page} din ${pages}` : '';
  els.prevBtn.disabled = !ready || page <= 1;
  els.nextBtn.disabled = !ready || page >= pages;
  els.lastBtn.disabled = !ready || page >= pages;
}

function renderPreviewMessage() {
  const { status } = state.preview;
  if (status === 'loading') els.pageMsg.textContent = 'Se încarcă documentul…';
  else if (status === 'error') {
    els.pageMsg.textContent = NO_PREVIEW_TEXT;
    els.page.querySelector('canvas')?.remove();
  }
}

function renderPlacement() {
  const { page, pages, status } = state.preview;
  const boxPage = shownBoxPage();
  const onThisPage = status === 'ready' && state.visible && boxPage === page;
  const { x, y } = state.placement;

  els.sigbox.hidden = !onThisPage;
  els.sigbox.classList.toggle('is-pending', !state.confirmed && !state.touched);
  els.sigbox.style.left = `${x * 100}%`;
  els.sigbox.style.top = `${y * 100}%`;
  els.sigbox.style.width = `${state.box.width * 100}%`;
  els.sigbox.style.height = `${state.box.height * 100}%`;
  els.sigbox.setAttribute('aria-label',
    `Caseta semnăturii, pagina ${boxPage || page}, la ${Math.round(x * 100)}% de la stânga și ${Math.round(y * 100)}% de sus. Folosește săgețile ca s-o muți.`);
  els.sigboxText.replaceChildren();
  const cert = currentCert();
  const lines = cert && Array.isArray(cert.lines) && cert.lines.length ? cert.lines : ['Semnătură digitală'];
  const wrapped = wrapLines(lines.map(String), els.page.clientWidth * state.box.width, els.page.clientHeight * state.box.height);
  for (const line of wrapped) els.sigboxText.append(el('div', '', line));
  layoutBox();

  const showNote = status === 'ready' && state.visible && boxPage !== null && boxPage !== page;
  els.moveNote.hidden = !showNote;
  if (showNote) els.moveNoteText.textContent = `Semnătura este pe pagina ${boxPage}.`;

  els.placementInfo.textContent = pages || status === 'error' ? describePlacement() : '';

  els.noBox.checked = !state.visible;
  renderQuick(onThisPage);
}

function renderQuick(onThisPage) {
  if (!els.quick.children.length) {
    for (const q of QUICK) {
      const btn = el('button', 'btn', q.label);
      btn.type = 'button';
      btn.addEventListener('click', () => applyQuick(q));
      els.quick.append(btn);
    }
  }
  QUICK.forEach((q, i) => {
    const btn = els.quick.children[i];
    const spot = quickSpot(q);
    const active = onThisPage
      && Math.abs(spot.x - state.placement.x) < 0.002 && Math.abs(spot.y - state.placement.y) < 0.002;
    btn.setAttribute('aria-pressed', String(active));
    btn.disabled = !state.visible || state.preview.status !== 'ready';
  });
}

// Same rule as wrapSignatureLines in src/signing/pdf-prepare.ts: while the width
// limits the type size, split the longest line at the space nearest its middle.
function wrapLines(lines, w, h) {
  let text = lines.map((l) => l.trim()).filter(Boolean).slice(0, 5);
  if (!(w > 0 && h > 0)) return text;
  // 11 pt on a 595 pt wide page, in preview pixels: text already at the largest size is left alone.
  const cap = (11 * els.page.clientWidth) / 595;
  const sizeOf = (t) => Math.min(cap, h / (t.length * 1.22), w / (Math.max(...t.map((l) => l.length), 1) * 0.56));
  while (text.length < 6) {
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

// Type size follows the box the way the signed PDF does it: the largest size at
// which every line fits both the height and the width (0.56 = average glyph
// width of the PDF font, as a share of its size).
function layoutBox() {
  if (els.sigbox.hidden) return;
  const boxHeight = els.page.clientHeight * state.box.height;
  const boxWidth = els.page.clientWidth * state.box.width;
  const rows = [...els.sigboxText.children];
  const lines = rows.length || 1;
  const longest = Math.max(1, ...rows.map((r) => r.textContent.length));
  const byHeight = boxHeight / (lines * 1.3 + 0.7);
  const byWidth = (boxWidth * 0.92) / (longest * 0.56);
  els.sigboxText.style.fontSize = `${clamp(Math.min(byHeight, byWidth), 3, 13)}px`;
}

function renderSuggestion() {
  const s = state.suggestion;
  els.suggestion.hidden = !s || locked();
  if (s) els.suggestionText.textContent = `Am găsit un loc pentru semnătură pe pagina ${s.page}.`;
}

function certLabel(c, withExpiry) {
  const parts = [c.name];
  if (c.organization) parts.push(c.organization);
  const date = formatDate(c.expires);
  if (withExpiry && date) parts.push(`expiră la ${date}`);
  return parts.join(', ');
}

function renderCert() {
  const certs = state.certs;
  const loading = state.certsLoading;
  els.certLoading.hidden = !loading;
  els.certEmpty.hidden = loading || certs.length > 0;
  els.certPick.hidden = certs.length === 0;

  if (certs.length) {
    const multiple = certs.length > 1;
    els.certSelect.hidden = !multiple;
    els.certSelectLabel.hidden = !multiple;
    els.certText.hidden = multiple;
    const key = certs.map((c) => c.id).join('|');
    if (els.certSelect.dataset.key !== key) {
      els.certSelect.dataset.key = key;
      els.certSelect.replaceChildren();
      const placeholder = el('option', '', 'Alege certificatul');
      placeholder.value = '';
      els.certSelect.append(placeholder);
      for (const c of certs) {
        const opt = el('option', '', certLabel(c, false));
        opt.value = c.id;
        els.certSelect.append(opt);
      }
    }
    els.certSelect.value = state.certId;
    els.certSelect.classList.toggle('is-pending', !state.certId);
    const cert = currentCert();
    if (!multiple) els.certText.textContent = certLabel(certs[0], true);
    const date = cert && formatDate(cert.expires);
    els.certMeta.textContent = multiple && cert && date ? `Expiră la ${date}.` : '';
  }

  const cert = currentCert();
  const pinNeeded = needsPin(cert);
  els.pinBlock.hidden = !pinNeeded;
  els.pin.type = state.showPin ? 'text' : 'password';
  els.pinToggle.textContent = state.showPin ? 'Ascunde' : 'Arată';
  els.pinToggle.setAttribute('aria-pressed', String(state.showPin));
  if (els.pin.value !== state.pin) els.pin.value = state.pin;
  const note = cert && cert.kind === 'cloud'
    ? 'Vei confirma fiecare semnătură în aplicația furnizorului.'
    : cert && cert.kind === 'token' && cert.pinStored ? 'PIN-ul este reținut pe acest calculator.' : '';
  els.pinNote.hidden = !note;
  els.pinNote.textContent = note;
}

function renderRun() {
  const run = state.run;
  els.progress.hidden = !run.active;
  if (run.active) {
    const file = state.files.find((f) => f.index === run.current);
    els.progressCount.textContent = `${run.position} din ${run.total}`;
    els.progressName.textContent = file ? file.name : '';
    els.progressBar.max = run.total || 1;
    els.progressBar.value = Math.max(0, run.position - 1);
    const c = run.counts;
    els.progressCounters.textContent = `semnate ${c.signed}, sărite ${c.skipped}, eșuate ${c.failed}`;
  }
  els.pinAlert.hidden = !state.pinError;
  els.pinAlert.textContent = state.pinError;
  els.summary.hidden = !run.done;
}

function blockedReason() {
  if (state.preview.status === 'loading') return 'Se încarcă documentul…';
  if (state.certsLoading && !state.certs.length) return 'Se citesc certificatele de pe token…';
  if (!currentCert()) return 'Alege certificatul.';
  if (needsPin() && !state.pin) return 'Introdu PIN-ul tokenului.';
  return '';
}

function renderMain() {
  const n = state.files.length;
  els.mainBtn.textContent = n === 1 ? 'Semnează documentul' : `Semnează ${n} documente`;
  els.mainBtn.hidden = state.run.done;
  const reason = blockedReason();
  els.mainBtn.disabled = locked() || Boolean(reason) || n === 0;
  if (state.run.active) {
    els.status.textContent = 'Se semnează. Nu închide această pagină.';
    els.status.classList.remove('is-warn');
  } else if (state.run.done || state.fatal) {
    els.status.textContent = '';
  } else {
    els.status.textContent = reason || 'Gata de semnare.';
    els.status.classList.toggle('is-warn', Boolean(reason));
  }
}

/* ---------- signing ---------- */

function buildPlacement() {
  return {
    page: state.placement.page,
    x: round4(state.placement.x),
    y: round4(state.placement.y),
    width: state.box.width,
    height: state.box.height,
  };
}

async function runBatch(indexes, overwrite) {
  if (locked() || !indexes.length) return;
  const cert = currentCert();
  if (!cert) return;

  // Frozen now so a late edit cannot change what half the batch gets.
  const snapshot = { certificateId: cert.id, visible: state.visible, placement: buildPlacement() };
  const pin = needsPin(cert) ? state.pin : undefined;

  state.pinError = '';
  els.revealMsg.hidden = true;
  state.run = { active: true, done: false, total: indexes.length, position: 0, current: -1, counts: { signed: 0, skipped: 0, failed: 0 } };
  if (!overwrite) state.results.clear();
  renderAll();

  if (els.remember.checked && !overwrite) await api('POST', `${base}/preferences`, snapshot);

  let stopped = false;
  for (const [pos, index] of indexes.entries()) {
    if (state.expired) { stopped = true; break; }
    state.run.position = pos + 1;
    state.run.current = index;
    renderRun();
    renderFiles();

    const body = { index, ...snapshot, overwrite };
    if (pin !== undefined) body.pin = pin;
    const res = await api('POST', `${base}/sign`, body);
    if (state.expired) { stopped = true; break; }
    const data = res.data || {};

    // Three wrong PINs lock the token, so nothing else may be sent after one.
    if (data.pinError === true) {
      state.pin = '';
      state.pinError = data.message || data.error || 'PIN incorect. Verifică PIN-ul înainte să încerci din nou.';
      state.results.set(index, { outcome: 'failed', message: 'PIN incorect', outputName: null });
      state.run.counts.failed++;
      stopped = true;
      break;
    }

    let result;
    if (res.ok && (data.outcome === 'signed' || data.outcome === 'skipped' || data.outcome === 'failed')) {
      result = { outcome: data.outcome, message: data.message || null, outputName: data.outputName || null };
    } else {
      result = { outcome: 'failed', message: data.error || (res.status === 0 ? OFFLINE_TEXT : 'Semnarea a eșuat.'), outputName: null };
    }
    state.results.set(index, result);
    state.run.counts[result.outcome]++;
    renderFiles();
    renderRun();
  }

  state.run.active = false;
  state.run.current = -1;
  state.run.done = !stopped;
  if (state.run.done) buildSummary();
  renderAll();
  if (state.pinError) {
    els.pin.focus();
    els.pinAlert.scrollIntoView({ block: 'nearest' });
  } else if (state.run.done) {
    els.summary.scrollIntoView({ block: 'nearest' });
  }
}

function buildSummary() {
  const all = state.files.map((f) => ({ file: f, result: state.results.get(f.index) }));
  const signed = all.filter((x) => x.result && x.result.outcome === 'signed');
  const failed = all.filter((x) => x.result && x.result.outcome === 'failed');
  const skipped = all.filter((x) => x.result && x.result.outcome === 'skipped');
  const total = state.files.length;

  els.summaryTitle.textContent = `Am semnat ${signed.length} din ${total} ${plural(total, 'document', 'documente')}.`;
  els.summaryLists.replaceChildren();
  const addList = (title, items) => {
    if (!items.length) return;
    els.summaryLists.append(el('h3', '', title));
    const ul = el('ul');
    for (const { file, result } of items) {
      ul.append(el('li', '', result.message ? `${file.name}: ${result.message}` : file.name));
    }
    els.summaryLists.append(ul);
  };
  addList('Nu s-au putut semna', failed);
  addList('Sărite', skipped);

  els.revealBtn.hidden = signed.length === 0;
  els.revealBtn.dataset.index = signed.length ? String(signed[0].file.index) : '';
  els.retryBtn.hidden = skipped.length === 0;
  els.retryBtn.dataset.indexes = skipped.map((x) => x.file.index).join(',');
  els.summaryNote.textContent = state.outputDir
    ? `Copiile semnate sunt în ${state.outputDir}.`
    : `Copiile semnate sunt lângă originale, cu numele terminat în ${state.suffix}.`;
}

async function reveal() {
  const index = Number(els.revealBtn.dataset.index);
  const res = await api('POST', `${base}/reveal`, { index });
  els.revealMsg.hidden = res.ok;
  if (!res.ok) els.revealMsg.textContent = (res.data && res.data.error) || 'Nu pot deschide folderul.';
}

/* ---------- events ---------- */

function onDragStart(e) {
  if (locked() || (e.button !== undefined && e.button !== 0)) return;
  const box = els.sigbox.getBoundingClientRect();
  drag = { id: e.pointerId, dx: e.clientX - box.left, dy: e.clientY - box.top };
  els.sigbox.setPointerCapture(e.pointerId);
  els.sigbox.classList.add('is-dragging');
  els.sigbox.focus();
  e.preventDefault();
}

function onDragMove(e) {
  if (!drag || e.pointerId !== drag.id) return;
  const page = els.page.getBoundingClientRect();
  placeAt((e.clientX - drag.dx - page.left) / page.width, (e.clientY - drag.dy - page.top) / page.height);
}

function onDragEnd(e) {
  if (!drag || e.pointerId !== drag.id) return;
  drag = null;
  els.sigbox.classList.remove('is-dragging');
}

function onPageClick(e) {
  if (els.sigbox.contains(e.target) || !state.visible) return;
  const page = els.page.getBoundingClientRect();
  const fx = (e.clientX - page.left) / page.width;
  const fy = (e.clientY - page.top) / page.height;
  placeAt(fx - state.box.width / 2, fy - state.box.height / 2);
}

function onBoxKey(e) {
  const dirs = { ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1] };
  const dir = dirs[e.key];
  if (!dir) return;
  e.preventDefault();
  const step = e.shiftKey ? 0.05 : 0.005;
  placeAt(state.placement.x + dir[0] * step, state.placement.y + dir[1] * step);
}

function bind() {
  els.prevBtn.addEventListener('click', () => goToPage(state.preview.page - 1));
  els.nextBtn.addEventListener('click', () => goToPage(state.preview.page + 1));
  els.lastBtn.addEventListener('click', () => goToPage(state.preview.pages));
  els.moveNoteBtn.addEventListener('click', () => goToPage(shownBoxPage() || 1));

  els.page.addEventListener('click', onPageClick);
  els.sigbox.addEventListener('pointerdown', onDragStart);
  els.sigbox.addEventListener('pointermove', onDragMove);
  els.sigbox.addEventListener('pointerup', onDragEnd);
  els.sigbox.addEventListener('pointercancel', onDragEnd);
  els.sigbox.addEventListener('keydown', onBoxKey);

  els.fileList.addEventListener('click', (e) => {
    const btn = e.target.closest('button[data-index]');
    if (!btn) return;
    const index = Number(btn.dataset.index);
    if (index !== state.preview.index) openFile(index);
  });

  els.suggestionBtn.addEventListener('click', () => {
    const s = state.suggestion;
    if (!s) return;
    state.preview.page = s.page;
    placeAt(s.x, s.y, s.page);
    renderNav();
    renderPage();
  });

  els.noBox.addEventListener('change', () => {
    state.visible = !els.noBox.checked;
    renderPlacement();
  });

  els.certSelect.addEventListener('change', () => {
    state.certId = els.certSelect.value;
    state.pinError = '';
    renderAll();
  });
  els.pin.addEventListener('input', () => {
    state.pin = els.pin.value;
    state.pinError = '';
    renderRun();
    renderMain();
  });
  els.pinToggle.addEventListener('click', () => {
    state.showPin = !state.showPin;
    renderCert();
  });
  els.reloadBtn.addEventListener('click', () => {
    state.certsLoading = true;
    renderAll();
    refreshSession();
  });

  els.form.addEventListener('submit', (e) => {
    e.preventDefault();
    if (!els.mainBtn.disabled) runBatch(state.files.map((f) => f.index), false);
  });
  els.revealBtn.addEventListener('click', reveal);
  els.retryBtn.addEventListener('click', () => {
    const indexes = els.retryBtn.dataset.indexes.split(',').filter(Boolean).map(Number);
    state.run.done = false;
    runBatch(indexes, true);
  });

  // Re-render the page only when its width changes, not on every scroll-driven resize event.
  new ResizeObserver(() => {
    // The page width also follows the window height (see .page in the stylesheet).
    const width = els.stage.clientWidth * 10000 + window.innerHeight;
    layoutBox();
    if (width === lastStageWidth) return;
    lastStageWidth = width;
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(renderPage, 150);
  }).observe(els.stage);
}

/* ---------- start ---------- */

async function init() {
  bind();
  renderAll();
  const res = await api('GET', base);
  if (state.expired) return;
  if (!res.ok || !res.data) {
    state.fatal = (res.data && res.data.error) || 'Nu pot încărca sesiunea de semnare.';
    renderAll();
    return;
  }
  applySession(res.data, true);
  renderAll();
  if (state.certsLoading) pollTimer = setTimeout(refreshSession, 2000);
  if (state.files.length) openFile(state.files[0].index);
}

init();
