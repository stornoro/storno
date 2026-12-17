/**
 * Brings the macOS menu bar helper to users who did not download the app anew.
 *
 * The self-update replaces only the agent binary, while the menu bar icon and
 * Finder's "Semnează cu Storno" live in a helper app inside the bundle
 * (Contents/Helpers/Storno Agent Menu.app). After an update the helper is
 * therefore missing, or is the one of an older version. At start the agent
 * checks, and fetches the helper published with its own release when needed.
 *
 * The helper runs with the user's rights and starts signing, so it is held to
 * the same rule as an update of the agent: it is installed only when it matches
 * the SHA-256 published with the release.
 */

import { execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, renameSync, rmSync } from 'node:fs';
import { homedir, tmpdir } from 'node:os';
import { dirname, join } from 'node:path';
import { clearQuarantine, downloadFile, findReleaseAsset, resolveInstalledBinary, sha256OfFile } from '../updater.js';

export const HELPER_APP = 'Storno Agent Menu.app';

/** The version in a helper app's Info.plist, or null when the app is absent or unreadable. */
export function helperVersion(app: string): string | null {
  try {
    const plist = readFileSync(join(app, 'Contents', 'Info.plist'), 'utf-8');
    return /<key>CFBundleShortVersionString<\/key>\s*<string>([^<]+)<\/string>/.exec(plist)?.[1] ?? null;
  } catch {
    return null;
  }
}

/**
 * Where the helper belongs for a given agent binary: inside the app bundle when
 * the agent runs from one, otherwise in ~/.storno-agent (a bare binary that was
 * downloaded on its own).
 */
export function helperHome(agentBinary: string, home = homedir()): string {
  const bundle = /^(.*\.app)\/Contents\/MacOS\/[^/]+$/.exec(agentBinary)?.[1];
  return bundle ? join(bundle, 'Contents', 'Helpers') : join(home, '.storno-agent', 'Helpers');
}

export function helperAssetName(arch: string = process.arch): string {
  return `storno-agent-menu-macos-${arch === 'arm64' ? 'arm64' : 'x64'}.zip`;
}

/**
 * Install or replace the helper so it matches `version`. Returns true when a
 * helper was installed, false when nothing had to change or it could not be done
 * (no network, a release without the helper, a hash that does not match). The
 * agent works without the helper, so every failure here is quiet.
 */
export async function ensureMenuBarHelper(version: string): Promise<boolean> {
  if (process.platform !== 'darwin' || !(process as { pkg?: unknown }).pkg) return false;
  if (!/^\d+\.\d+\.\d+$/.test(version)) return false;

  let home: string;
  try {
    home = helperHome(resolveInstalledBinary());
  } catch {
    return false; // running from a read-only translocated copy with no original to write to
  }
  return installHelper(version, home);
}

/** The work of ensureMenuBarHelper for a given target folder. Separate so it can be run against a scratch folder. */
export async function installHelper(
  version: string,
  home: string,
  source: { find: typeof findReleaseAsset; download: typeof downloadFile } = { find: findReleaseAsset, download: downloadFile },
): Promise<boolean> {
  const app = join(home, HELPER_APP);
  if (helperVersion(app) === version) return false;

  const asset = await source.find(version, helperAssetName());
  if (!asset) return false;

  const work = mkdtempSync(join(tmpdir(), 'storno-helper-'));
  try {
    const zip = join(work, 'helper.zip');
    await source.download(asset.downloadUrl, zip);
    const actual = await sha256OfFile(zip);
    if (actual !== asset.sha256) {
      console.error(`[menubar] helper not installed: checksum mismatch (expected ${asset.sha256}, got ${actual})`);
      return false;
    }
    execFileSync('/usr/bin/ditto', ['-x', '-k', zip, join(work, 'out')], { stdio: 'ignore' });
    const fresh = join(work, 'out', HELPER_APP);
    if (helperVersion(fresh) !== version) return false;

    mkdirSync(home, { recursive: true });
    const old = `${app}.old`;
    rmSync(old, { recursive: true, force: true });
    if (existsSync(app)) renameSync(app, old);
    try {
      // ditto, not rename: the temporary folder may be on another volume.
      execFileSync('/usr/bin/ditto', [fresh, app], { stdio: 'ignore' });
    } catch (err) {
      rmSync(app, { recursive: true, force: true });
      if (existsSync(old)) renameSync(old, app);
      throw err;
    }
    rmSync(old, { recursive: true, force: true });

    // Inside a bundle the seal has to cover the new content, as after an update of the binary.
    const bundle = /^(.*\.app)\/Contents\/Helpers$/.exec(home)?.[1];
    if (bundle) {
      try { execFileSync('codesign', ['--force', '--deep', '--sign', '-', bundle], { stdio: 'ignore' }); } catch { /* best effort */ }
      clearQuarantine(bundle);
    } else {
      clearQuarantine(app);
    }
    console.log(`[menubar] helper ${version} installed in ${dirname(app)}`);
    return true;
  } catch (err) {
    console.error('[menubar] helper not installed:', (err as Error).message);
    return false;
  } finally {
    rmSync(work, { recursive: true, force: true });
  }
}
