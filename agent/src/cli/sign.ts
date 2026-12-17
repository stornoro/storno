/**
 * storno-agent sign <file.pdf|folder>...
 *
 * Signs local PDFs with the certificate on the token and writes "<name>-semnat.pdf"
 * next to each one. Runs in this process: it does not need the agent server, and
 * nothing leaves the computer.
 */

import { loadConfig } from '../config.js';
import { discoverCertificates, type Certificate } from '../certificates/discovery.js';
import { isPinlessKind } from '../certificates/kinds.js';
import { getStoredPin } from '../pin-store.js';
import { loadPreferences, savePreferences, quickPlacement, QUICK_POSITIONS, type QuickPosition, type SigningPreferences } from '../signing/preferences.js';
import { normalizePlacement, type SignaturePlacement } from '../signing/pdf-prepare.js';
import { collectFiles, outputPathFor, signFiles, signatureLines, type FileResult } from '../signing/sign-files.js';
import { basename } from 'node:path';
import { execFile } from 'node:child_process';
import { readIpcToken } from '../ui/sessions.js';
import { TLS_HOSTNAME } from '../tls.js';
import { notify } from '../ui/notify.js';

export const SIGN_USAGE = `Usage:
  storno-agent sign <file.pdf|folder>... [options]

  Signs each PDF with your certificate and writes "<name>-semnat.pdf" next to it.
  A folder stands for the PDFs directly inside it. The original is never changed.
  A file that already has a signed copy is skipped, so a stopped run can be repeated.

Where the signature box goes (default: your saved preference, else bottom-right of the last page):
  --position <p>     ${QUICK_POSITIONS.join(' | ')}
  --page <n>         first | last | page number
  --box x,y,w,h      exact box, as fractions of the page from its top-left corner (0.68,0.86,0.27,0.095)
  --invisible        sign without a visible box

Other options:
  --cert <id>        certificate to use (see: storno-agent certificates)
  --out-dir <dir>    write the signed copies into one folder
  --suffix <text>    ending of the signed copy's name (default: -semnat)
  --overwrite        replace existing signed copies instead of skipping
  --pin-stdin        read the PIN from standard input (first line)
  --save             remember certificate, position, suffix and folder as your preference
  --panel            open the placement panel in the browser for these files (the agent must be running)
  --quick            one click, as the right-click action does: the running agent signs with the saved
                     preference and shows a notification, or opens the panel when a choice is missing
  --dry-run          list what would be signed and where, sign nothing
  --show-preferences print the saved preference and exit

PIN: taken from --pin-stdin, else the STORNO_AGENT_PIN variable, else the PIN remembered
by the agent on this computer, else asked for here. Cloud certificates take no PIN.`;

interface Args {
  paths: string[];
  position?: QuickPosition;
  page?: SignaturePlacement['page'];
  box?: [number, number, number, number];
  invisible: boolean;
  cert?: string;
  outDir?: string;
  suffix?: string;
  overwrite: boolean;
  pinStdin: boolean;
  save: boolean;
  dryRun: boolean;
  panel: boolean;
  quick: boolean;
  /** With --quick: never sign in this process when the agent is not running. */
  agentOnly: boolean;
  showPreferences: boolean;
}

class UsageError extends Error {}

export function parseSignArgs(argv: string[]): Args {
  const a: Args = { paths: [], invisible: false, overwrite: false, pinStdin: false, save: false, dryRun: false, panel: false, quick: false, agentOnly: false, showPreferences: false };
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    const value = () => {
      const v = argv[++i];
      if (v === undefined) throw new UsageError(`${arg} needs a value`);
      return v;
    };
    switch (arg) {
      case '--position': {
        const v = value();
        if (!QUICK_POSITIONS.includes(v as QuickPosition)) throw new UsageError(`--position must be one of: ${QUICK_POSITIONS.join(', ')}`);
        a.position = v as QuickPosition;
        break;
      }
      case '--page': {
        const v = value();
        if (v === 'first' || v === 'last') a.page = v;
        else if (/^[1-9]\d*$/.test(v)) a.page = parseInt(v, 10);
        else throw new UsageError('--page must be first, last or a page number');
        break;
      }
      case '--box': {
        const parts = value().split(',').map(Number);
        if (parts.length !== 4 || parts.some((n) => !Number.isFinite(n) || n < 0 || n > 1)) throw new UsageError('--box needs four numbers between 0 and 1: x,y,w,h');
        a.box = parts as [number, number, number, number];
        break;
      }
      case '--invisible': a.invisible = true; break;
      case '--cert': a.cert = value(); break;
      case '--out-dir': a.outDir = value(); break;
      case '--suffix': a.suffix = value(); break;
      case '--overwrite': a.overwrite = true; break;
      case '--pin-stdin': a.pinStdin = true; break;
      case '--save': a.save = true; break;
      case '--dry-run': a.dryRun = true; break;
      case '--panel': a.panel = true; break;
      case '--quick': a.quick = true; break;
      case '--agent-only': a.agentOnly = true; break;
      case '--show-preferences': a.showPreferences = true; break;
      default:
        if (arg.startsWith('--')) throw new UsageError(`unknown option: ${arg}`);
        a.paths.push(arg);
    }
  }
  return a;
}

/** Preference with this run's options applied on top. */
export function effectivePreferences(prefs: SigningPreferences, a: Args): SigningPreferences {
  let placement = prefs.placement;
  if (a.box) placement = { page: a.page ?? placement.page, x: a.box[0], y: a.box[1], width: a.box[2], height: a.box[3] };
  else if (a.position) placement = quickPlacement(a.position, a.page ?? placement.page);
  else if (a.page !== undefined) placement = { ...placement, page: a.page };
  return {
    ...prefs,
    certificateId: a.cert ?? prefs.certificateId,
    visible: a.invisible ? false : (a.position || a.box) ? true : prefs.visible,
    placement: normalizePlacement(placement),
    suffix: a.suffix ?? prefs.suffix,
    outputDir: a.outDir ?? prefs.outputDir,
  };
}

function describePlacement(p: SigningPreferences): string {
  if (!p.visible) return 'fara caseta vizibila';
  const pl = p.placement;
  const page = pl.page === 'last' ? 'ultima pagina' : pl.page === 'first' ? 'prima pagina' : `pagina ${pl.page}`;
  const quick = QUICK_POSITIONS.find((q) => {
    const c = quickPlacement(q);
    return Math.abs(c.x - pl.x) < 0.005 && Math.abs(c.y - pl.y) < 0.005;
  });
  return quick ? `${page}, ${quick}` : `${page}, x=${pl.x.toFixed(2)} y=${pl.y.toFixed(2)}`;
}

function readStdinLine(): Promise<string> {
  return new Promise((resolve) => {
    let data = '';
    process.stdin.setEncoding('utf-8');
    process.stdin.on('data', (c) => { data += c; });
    process.stdin.on('end', () => resolve(data.split(/\r?\n/)[0] ?? ''));
  });
}

/** Ask for the PIN on the terminal without echoing it. */
function promptPin(label: string): Promise<string> {
  return new Promise((resolve, reject) => {
    const stdin = process.stdin;
    process.stderr.write(label);
    stdin.setRawMode(true);
    stdin.resume();
    stdin.setEncoding('utf-8');
    let pin = '';
    const done = (fn: () => void) => {
      stdin.setRawMode(false);
      stdin.pause();
      stdin.removeListener('data', onData);
      process.stderr.write('\n');
      fn();
    };
    const onData = (chunk: string) => {
      for (const ch of chunk) {
        if (ch === '\r' || ch === '\n') return done(() => resolve(pin));
        if (ch === '\u0003') return done(() => reject(new Error('cancelled')));
        if (ch === '\u007f' || ch === '\b') pin = pin.slice(0, -1);
        else if (ch >= ' ') pin += ch;
      }
    };
    stdin.on('data', onData);
  });
}

function pickCertificate(certs: Certificate[], wanted: string | null): Certificate {
  if (certs.length === 0) {
    throw new Error('Nu am gasit niciun certificat. Conecteaza tokenul si verifica cu: storno-agent certificates');
  }
  if (wanted) {
    const hit = certs.find((c) => c.id.toUpperCase() === wanted.toUpperCase());
    if (!hit) throw new Error(`Certificatul ${wanted} nu este disponibil acum. Conecteaza tokenul sau alege altul cu --cert.`);
    return hit;
  }
  if (certs.length === 1) return certs[0];
  const list = certs.map((c) => `  ${c.id}  ${c.subject}`).join('\n');
  throw new Error(`Sunt mai multe certificate. Alege unul cu --cert <id> (si --save ca sa fie retinut):\n${list}`);
}

/** Progress on stderr: a bar on a terminal, one line per file otherwise. */
function progressReporter(total: number) {
  const tty = !!process.stderr.isTTY;
  const started = Date.now();
  const counts = { signed: 0, skipped: 0, failed: 0 };
  const clear = () => { if (tty) process.stderr.write('\r\x1b[2K'); };
  const bar = (done: number) => {
    if (!tty) return;
    const width = 24;
    const filled = Math.round((done / total) * width);
    const elapsed = (Date.now() - started) / 1000;
    const eta = done > 0 && done < total ? `, ramas ~${Math.ceil((elapsed / done) * (total - done))}s` : '';
    process.stderr.write(`\r\x1b[2K[${'#'.repeat(filled)}${'.'.repeat(width - filled)}] ${done}/${total}${eta}  semnate ${counts.signed}, sarite ${counts.skipped}, esuate ${counts.failed}`);
  };
  return {
    start: () => bar(0),
    step: (done: number, r: FileResult) => {
      counts[r.outcome]++;
      const name = basename(r.source);
      const line = r.outcome === 'signed' ? `semnat   ${name} -> ${basename(r.output!)}${r.message ? ` (${r.message})` : ''}`
        : r.outcome === 'skipped' ? `sarit    ${name}: ${r.message}`
        : `ESUAT    ${name}: ${r.message}`;
      if (tty) {
        // keep failures and skips on screen above the bar; successes only move the bar
        if (r.outcome !== 'signed') { clear(); process.stderr.write(`${line}\n`); }
        bar(done);
      } else {
        process.stderr.write(`[${done}/${total}] ${line}\n`);
      }
    },
    end: clear,
  };
}

function openInBrowser(url: string): void {
  const [cmd, cmdArgs] = process.platform === 'darwin' ? ['/usr/bin/open', [url]]
    : process.platform === 'win32' ? ['cmd', ['/c', 'start', '', url]]
    : ['xdg-open', [url]];
  execFile(cmd, cmdArgs as string[], () => {});
}

type AgentAnswer = { mode?: 'panel' | 'signing' | 'joined'; url?: string; error?: string; files?: number };

/** Call a local-only route of the running agent. The IPC token proves the call comes from this computer. */
async function askAgent(route: string, port: number, body: unknown): Promise<AgentAnswer | null> {
  const token = readIpcToken();
  if (!token) return null;
  try {
    const res = await fetch(`https://${TLS_HOSTNAME}:${port}${route}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Storno-Ipc': token },
      body: JSON.stringify(body),
      // Long enough for the agent to read the token first, when it has just started.
      signal: AbortSignal.timeout(30_000),
    });
    const data = await res.json() as AgentAnswer;
    return res.ok ? data : { error: data.error ?? `Agentul a raspuns ${res.status}.` };
  } catch {
    return null;
  }
}

const AGENT_DOWN = 'Storno Agent nu ruleaza. Porneste-l, apoi incearca din nou.';

/** Hand the files to the running agent and open its placement panel in the default browser. */
export async function openPanel(files: string[], port: number): Promise<number> {
  const answer = await askAgent('/ui/sessions', port, { paths: files });
  if (!answer || answer.error || !answer.url) {
    console.error(answer?.error ?? AGENT_DOWN);
    return 1;
  }
  openInBrowser(answer.url);
  console.error(`Am deschis panoul de semnare pentru ${files.length} ${files.length === 1 ? 'document' : 'documente'}.`);
  console.log(answer.url);
  return 0;
}

/**
 * One click: the running agent signs with the saved preference and reports with
 * a notification. When something still has to be chosen (no saved position, PIN
 * not remembered, token unplugged) it opens the panel instead.
 * Returns null when no agent is running, so the caller can sign in this process.
 */
export async function quickSign(files: string[], port: number): Promise<number | null> {
  const answer = await askAgent('/ui/quick-sign', port, { paths: files });
  if (!answer) return null;
  if (answer.error) {
    console.error(answer.error);
    notify('Storno Agent', answer.error);
    return 1;
  }
  if (answer.mode === 'panel' && answer.url) {
    openInBrowser(answer.url);
    console.error('Mai e ceva de ales: am deschis panoul de semnare.');
    return 0;
  }
  // Another call made at the same moment speaks for the whole selection (one process per file on Windows).
  if (answer.mode === 'joined') return 0;
  console.error(`Agentul semneaza ${files.length} ${files.length === 1 ? 'document' : 'documente'}. Rezultatul apare intr-o notificare.`);
  return 0;
}

export async function runSign(argv: string[]): Promise<number> {
  let args: Args;
  try {
    args = parseSignArgs(argv);
  } catch (err) {
    console.error(`${(err as Error).message}\n\n${SIGN_USAGE}`);
    return 2;
  }

  const prefs = effectivePreferences(loadPreferences(), args);

  if (args.showPreferences) {
    console.log(JSON.stringify(prefs, null, 2));
    return 0;
  }
  if (args.paths.length === 0) {
    console.error(SIGN_USAGE);
    return 2;
  }

  const { files, missing } = collectFiles(args.paths, prefs.suffix);
  for (const m of missing) console.error(`Nu exista: ${m}`);
  if (files.length === 0) {
    console.error('Niciun fisier PDF de semnat.');
    return 1;
  }

  if (args.dryRun) {
    console.error(`Simulare: ${files.length} ${files.length === 1 ? 'document' : 'documente'}, semnatura: ${describePlacement(prefs)}. Nu se semneaza nimic.`);
    for (const f of files) console.log(`${f} -> ${outputPathFor(f, prefs.suffix, prefs.outputDir)}`);
    return missing.length ? 1 : 0;
  }

  const config = loadConfig();
  if (args.panel) return openPanel(files, config.port);
  if (args.quick) {
    const handled = await quickSign(files, config.port);
    if (handled !== null) return handled;
    if (args.agentOnly) {
      // One process per selected file (Windows Explorer): each signing on its own would try the
      // PIN once per file, and three wrong attempts lock the token.
      const text = 'Storno Agent nu rulează. Pornește-l și încearcă din nou.';
      console.error(text);
      notify('Storno Agent', text);
      return 1;
    }
    console.error('Agentul nu ruleaza: semnez direct, cu preferinta salvata.');
  }

  let cert: Certificate;
  try {
    cert = pickCertificate(discoverCertificates(config), prefs.certificateId);
  } catch (err) {
    console.error((err as Error).message);
    return 1;
  }

  // Never touch the token without a PIN: a missing PIN is an error, not a silent attempt.
  let pin: string | undefined;
  if (!isPinlessKind(cert.kind)) {
    if (args.pinStdin) pin = await readStdinLine();
    else pin = process.env.STORNO_AGENT_PIN || getStoredPin(cert.id) || undefined;
    if (!pin && process.stdin.isTTY && process.stderr.isTTY) {
      try {
        pin = await promptPin(`PIN pentru ${cert.subject}: `);
      } catch {
        console.error('Anulat.');
        return 130;
      }
    }
    if (!pin) {
      console.error('Lipseste PIN-ul certificatului. Foloseste --pin-stdin, variabila STORNO_AGENT_PIN, sau retine PIN-ul in Storno (Companie, ANAF, Agent).');
      return 1;
    }
  }

  if (args.save) {
    savePreferences({ ...prefs, certificateId: cert.id, confirmed: true });
  }

  const { lines, name } = signatureLines(cert);
  console.error(`Semnez ${files.length} ${files.length === 1 ? 'document' : 'documente'} cu ${cert.subject}. Semnatura: ${describePlacement(prefs)}. Copii: "<nume>${prefs.suffix}.pdf"${prefs.outputDir ? ` in ${prefs.outputDir}` : ' langa original'}.${args.save ? ' Preferinta salvata.' : ''}`);

  let cancelled = false;
  const onSigint = () => {
    if (cancelled) process.exit(130);
    cancelled = true;
    process.stderr.write('\nOpresc dupa documentul curent... (Ctrl-C inca o data opreste imediat)\n');
  };
  process.on('SIGINT', onSigint);

  const progress = progressReporter(files.length);
  progress.start();
  const summary = await signFiles(files, {
    certificateId: cert.id,
    pin,
    config,
    placement: prefs.visible ? prefs.placement : null,
    lines,
    signerName: name,
    suffix: prefs.suffix,
    outputDir: prefs.outputDir,
    overwrite: args.overwrite,
    onProgress: (done, _total, last) => progress.step(done, last),
    cancelled: () => cancelled,
  });
  progress.end();
  process.removeListener('SIGINT', onSigint);

  console.error(`Gata: ${summary.signed} semnate, ${summary.skipped} sarite, ${summary.failed} esuate${summary.remaining.length ? `, ${summary.remaining.length} neatinse` : ''}.`);
  for (const r of summary.results) if (r.outcome === 'signed') console.log(r.output);

  if (summary.aborted === 'pin') {
    console.error('Oprit la eroarea de PIN. Verifica PIN-ul inainte de a incerca din nou: trei incercari gresite blocheaza tokenul.');
    return 1;
  }
  if (summary.aborted === 'cancelled') {
    console.error('Oprit la cerere. Ruleaza aceeasi comanda ca sa continui: documentele deja semnate sunt sarite.');
    return 130;
  }
  return summary.failed > 0 || missing.length > 0 ? 1 : 0;
}
