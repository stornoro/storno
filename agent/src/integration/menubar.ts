/**
 * Starts the macOS menu bar helper (src/menubar/main.swift) next to the agent,
 * so a running agent is visible and offers "Semnează documente…".
 *
 * The helper is a separate small binary because the agent is a Node program
 * with no access to AppKit. It quits by itself when the agent's process ends.
 * A missing helper is not an error: the agent works as before, without an icon.
 */

import { execFile, spawn, type ChildProcess } from 'node:child_process';
import type { Writable } from 'node:stream';
import { existsSync } from 'node:fs';
import { homedir } from 'node:os';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import type { BinaryCommand } from '../protocol.js';
import { HELPER_APP, ensureMenuBarHelper } from './menubar-install.js';
import { startTray } from './tray.js';

function currentDir(): string {
  try {
    if (import.meta.url) return dirname(fileURLToPath(import.meta.url));
  } catch { /* CJS bundle: fall through */ }
  return __dirname;
}


/** The helper's app bundle, or null when it was not built (any system but macOS, or no swiftc). */
export function findMenuBarApp(): string | null {
  const here = currentDir();
  const candidates = [
    join(dirname(process.execPath), '..', 'Helpers', HELPER_APP), // inside Storno Agent.app/Contents
    join(here, '..', '..', 'build', HELPER_APP),                   // from source: src/integration or dist/integration
    join(here, HELPER_APP),                                        // next to build/agent.cjs
    join(homedir(), '.storno-agent', 'Helpers', HELPER_APP),       // fetched for a bare binary (menubar-install.ts)
  ];
  return candidates.find((c) => existsSync(join(c, 'Contents', 'MacOS', 'storno-agent-menu'))) ?? null;
}

const LSREGISTER = '/System/Library/Frameworks/CoreServices.framework/Frameworks/LaunchServices.framework/Support/lsregister';

/**
 * Tell macOS about the helper app, so Finder lists its service ("Semnează cu
 * Storno" on a right-click of PDF files). An app outside /Applications is not
 * scanned for services on its own.
 */
function registerHelperApp(app: string): void {
  execFile(LSREGISTER, ['-f', app], () => {
    execFile('/System/Library/CoreServices/pbs', ['-update'], () => {});
  });
}

/** Arguments that tell the helper how to run this agent's command line. */
export function menuBarArgs(cmd: BinaryCommand, version: string, pid = process.pid): string[] {
  const exec = cmd.isPkg ? ['--exec', cmd.execPath] : ['--exec', process.execPath, '--exec-arg', cmd.execPath];
  return ['--pid', String(pid), '--version', version, ...exec];
}

let helperInput: Writable | null = null;
let helperProcess: ChildProcess | null = null;

/**
 * Hand a notification to the menu bar helper, which posts it as Storno Agent,
 * with the app's icon. A notification sent through osascript carries the Script
 * Editor icon instead. Returns false when no helper is running, so the caller
 * can fall back.
 */
export function notifyViaMenuBar(title: string, message: string): boolean {
  if (!helperInput || helperInput.destroyed) return false;
  try {
    return helperInput.write(`${JSON.stringify({ notify: { title, message } })}\n`) !== undefined;
  } catch {
    return false;
  }
}

export function startMenuBar(cmd: BinaryCommand, version: string): boolean {
  if (process.platform !== 'darwin' || process.env.STORNO_AGENT_NO_MENUBAR === '1') return false;
  const app = findMenuBarApp();
  if (!app) return false;
  const helper = join(app, 'Contents', 'MacOS', 'storno-agent-menu');
  registerHelperApp(app);
  try {
    // In the packaged agent every child gets PKG_EXECPATH in its environment (pkg adds it on
    // spawn, it cannot be removed here). The helper drops it before it runs the agent again.
    // stdin stays open as a one-way line to the helper: it posts our notifications (see notifyViaMenuBar).
    const child = spawn(helper, menuBarArgs(cmd, version), { stdio: ['pipe', 'ignore', 'ignore'] });
    child.on('error', (err) => console.error('[menubar] helper failed to start:', err.message));
    child.on('exit', () => { if (helperInput === child.stdin) helperInput = null; });
    child.stdin?.on('error', () => { helperInput = null; });
    helperInput = child.stdin;
    helperProcess = child;
    child.unref();
    console.log('Menu bar: icon shown (Semnează documente…)');
    return true;
  } catch (err) {
    console.error('[menubar] helper failed to start:', (err as Error).message);
    return false;
  }
}

/**
 * Start the menu bar, then make sure the helper is the one of this version: after a
 * self-update it is missing or old. When a new helper had to be fetched, the menu
 * bar is started again with it.
 */
export function startMenuBarAndKeepCurrent(cmd: BinaryCommand, version: string): void {
  if (process.platform !== 'darwin') { startTray(cmd, version); return; }
  startMenuBar(cmd, version);
  if (process.env.STORNO_AGENT_NO_MENUBAR === '1') return;
  void ensureMenuBarHelper(version).then((installed) => {
    if (!installed) return;
    try { helperProcess?.kill(); } catch { /* already gone */ }
    helperProcess = null;
    helperInput = null;
    startMenuBar(cmd, version);
  }).catch(() => {});
}
