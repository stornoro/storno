import { createWriteStream, createReadStream, renameSync, chmodSync, unlinkSync, readFileSync, existsSync, mkdtempSync, rmSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { get as httpsGet } from 'node:https';
import { pipeline } from 'node:stream/promises';
import { Readable } from 'node:stream';
import { spawn, spawnSync, execFileSync } from 'node:child_process';
import { dirname, join } from 'node:path';
import { homedir } from 'node:os';

const REPO = 'stornoro/storno';
const RELEASE_TAG_PREFIX = 'agent-v';

export interface UpdateInfo {
  updateAvailable: boolean;
  currentVersion: string;
  latestVersion: string | null;
  downloadUrl: string | null;
  /** SHA-256 of the release asset, as GitHub recorded it at upload. */
  sha256?: string | null;
  /** The release's SHA256SUMS asset, read when GitHub reports no digest for the binary. */
  checksumsUrl?: string | null;
}

const CHECKSUMS_ASSET = 'SHA256SUMS';

/** Cached update info — refreshed every 30 minutes. */
let cachedUpdate: UpdateInfo | null = null;
let lastCheck = 0;
const CHECK_INTERVAL = 30 * 60 * 1000; // 30 min

function binaryAssetName(): string {
  const platform = process.platform;
  const arch = process.arch;

  if (platform === 'win32') return 'storno-agent-win-x64.exe';
  if (platform === 'linux') return 'storno-agent-linux-x64';
  if (platform === 'darwin' && arch === 'arm64') return 'storno-agent-macos-arm64';
  if (platform === 'darwin') return 'storno-agent-macos-x64';

  return 'storno-agent-linux-x64'; // fallback
}

async function fetchLatestRelease(): Promise<{ version: string; downloadUrl: string; sha256: string | null; checksumsUrl: string | null } | null> {
  try {
    const res = await fetch(`https://api.github.com/repos/${REPO}/releases?per_page=10`, {
      headers: { 'User-Agent': 'storno-agent', Accept: 'application/vnd.github+json' },
      signal: AbortSignal.timeout(10_000),
    });

    if (!res.ok) return null;

    const releases = await res.json() as Array<{
      tag_name: string;
      assets: Array<{ name: string; browser_download_url: string; digest?: string | null }>;
    }>;

    // Find latest agent release
    const agentRelease = releases.find(r => r.tag_name.startsWith(RELEASE_TAG_PREFIX));
    if (!agentRelease) return null;

    const version = agentRelease.tag_name.replace(RELEASE_TAG_PREFIX, '');
    const assetName = binaryAssetName();
    const asset = agentRelease.assets.find(a => a.name === assetName);

    return {
      version,
      downloadUrl: asset?.browser_download_url ?? null as any,
      sha256: parseSha256Digest(asset?.digest),
      checksumsUrl: agentRelease.assets.find(a => a.name === CHECKSUMS_ASSET)?.browser_download_url ?? null,
    };
  } catch {
    return null;
  }
}

/** The Apple team that signed a bundle, or null for an ad hoc or unsigned one. */
export function signingTeam(path: string): string | null {
  try {
    const out = spawnSync('codesign', ['-dv', path], { encoding: 'utf-8' });
    const team = /^TeamIdentifier=(.+)$/m.exec(`${out.stderr}\n${out.stdout}`)?.[1]?.trim();
    return team && team !== 'not set' ? team : null;
  } catch {
    return null;
  }
}

export function appArchiveName(arch: string = process.arch): string {
  return `storno-agent-macos-${arch === 'arm64' ? 'arm64' : 'x64'}.zip`;
}

/**
 * Replace the app bundle at `appDir` with the one published for `version`.
 *
 * The archive is installed only when it matches the published SHA-256, holds that version, has
 * an intact signature, and, when the running app is signed by an Apple team, is signed by the
 * same team. The old bundle is put back when the swap fails halfway.
 */
export async function replaceAppBundle(
  appDir: string,
  version: string,
  source: { find: typeof findReleaseAsset; download: typeof downloadFile } = { find: findReleaseAsset, download: downloadFile },
): Promise<{ done: boolean; noArchive?: boolean; message: string }> {
  const asset = await source.find(version, appArchiveName());
  if (!asset) return { done: false, noArchive: true, message: 'the release has no app archive with a checksum' };

  let work: string;
  try {
    // Next to the app, so the swap is a rename on one volume.
    work = mkdtempSync(join(dirname(appDir), '.storno-update-'));
  } catch (err) {
    return { done: false, message: `cannot write next to the app (${(err as Error).message}). Download the new version from the site.` };
  }
  const backup = join(work, 'previous.app');
  try {
    const zip = join(work, 'app.zip');
    await source.download(asset.downloadUrl, zip);
    const actual = await sha256OfFile(zip);
    if (actual !== asset.sha256) throw new Error(`checksum mismatch (expected ${asset.sha256}, got ${actual})`);

    execFileSync('/usr/bin/ditto', ['-x', '-k', zip, join(work, 'new')], { stdio: 'ignore' });
    const fresh = join(work, 'new', 'Storno Agent.app');
    const plist = readFileSync(join(fresh, 'Contents', 'Info.plist'), 'utf-8');
    const found = /<key>CFBundleShortVersionString<\/key>\s*<string>([^<]+)<\/string>/.exec(plist)?.[1];
    if (found !== version) throw new Error(`the archive holds version ${found ?? 'unknown'}, not ${version}`);
    execFileSync('codesign', ['--verify', '--deep', '--strict', fresh], { stdio: 'ignore' });
    const team = signingTeam(appDir);
    if (team && signingTeam(fresh) !== team) throw new Error('the new app is not signed by the same developer');

    renameSync(appDir, backup);
    try {
      renameSync(fresh, appDir);
    } catch (err) {
      renameSync(backup, appDir);
      throw err;
    }
    clearQuarantine(appDir);
    return { done: true, message: `app replaced with ${version}` };
  } catch (err) {
    return { done: false, message: (err as Error).message };
  } finally {
    try { rmSync(work, { recursive: true, force: true }); } catch { /* leftovers next to the app are harmless */ }
  }
}

/**
 * One file of the release of a given version, with the hash to check it against: the digest
 * GitHub recorded at upload, or the entry in the release's SHA256SUMS file. Null when the
 * release, the file or its hash is missing, so nothing unverified is ever installed.
 */
export async function findReleaseAsset(version: string, assetName: string): Promise<{ downloadUrl: string; sha256: string } | null> {
  try {
    const res = await fetch(`https://api.github.com/repos/${REPO}/releases/tags/${RELEASE_TAG_PREFIX}${encodeURIComponent(version)}`, {
      headers: { 'User-Agent': 'storno-agent', Accept: 'application/vnd.github+json' },
      signal: AbortSignal.timeout(10_000),
    });
    if (!res.ok) return null;
    const release = await res.json() as { assets: Array<{ name: string; browser_download_url: string; digest?: string | null }> };
    const asset = release.assets.find((a) => a.name === assetName);
    if (!asset) return null;

    let sha256 = parseSha256Digest(asset.digest);
    if (!sha256) {
      const sums = release.assets.find((a) => a.name === CHECKSUMS_ASSET);
      if (!sums) return null;
      const list = await fetch(sums.browser_download_url, { headers: { 'User-Agent': 'storno-agent' }, signal: AbortSignal.timeout(10_000) });
      if (!list.ok) return null;
      sha256 = sha256FromChecksums(await list.text(), assetName);
    }
    return sha256 ? { downloadUrl: asset.browser_download_url, sha256: sha256.toLowerCase() } : null;
  } catch {
    return null;
  }
}

/** "sha256:<64 hex>" from the GitHub API, or null for anything else. */
export function parseSha256Digest(digest: string | null | undefined): string | null {
  const match = /^sha256:([0-9a-f]{64})$/i.exec(digest ?? '');
  return match ? match[1].toLowerCase() : null;
}

/** The hash listed for a file in `sha256sum` output ("<hash>  <name>" per line). */
export function sha256FromChecksums(checksums: string, fileName: string): string | null {
  for (const line of checksums.split('\n')) {
    const match = /^([0-9a-f]{64})\s+\*?(.+)$/i.exec(line.trim());
    if (match && match[2] === fileName) return match[1].toLowerCase();
  }
  return null;
}

export function sha256OfFile(path: string): Promise<string> {
  return new Promise((resolve, reject) => {
    const hash = createHash('sha256');
    createReadStream(path)
      .on('data', chunk => hash.update(chunk))
      .on('error', reject)
      .on('end', () => resolve(hash.digest('hex')));
  });
}

async function expectedSha256(info: UpdateInfo): Promise<string | null> {
  if (info.sha256) return info.sha256;
  if (!info.checksumsUrl) return null;

  const res = await fetch(info.checksumsUrl, {
    headers: { 'User-Agent': 'storno-agent' },
    signal: AbortSignal.timeout(10_000),
  });
  if (!res.ok) return null;

  return sha256FromChecksums(await res.text(), binaryAssetName());
}

function compareVersions(a: string, b: string): number {
  const pa = a.split('.').map(Number);
  const pb = b.split('.').map(Number);
  for (let i = 0; i < 3; i++) {
    const diff = (pa[i] ?? 0) - (pb[i] ?? 0);
    if (diff !== 0) return diff;
  }
  return 0;
}

export async function checkForUpdate(currentVersion: string): Promise<UpdateInfo> {
  const now = Date.now();
  if (cachedUpdate && (now - lastCheck) < CHECK_INTERVAL) {
    return cachedUpdate;
  }

  const latest = await fetchLatestRelease();
  const info: UpdateInfo = {
    updateAvailable: false,
    currentVersion,
    latestVersion: latest?.version ?? null,
    downloadUrl: latest?.downloadUrl ?? null,
    sha256: latest?.sha256 ?? null,
    checksumsUrl: latest?.checksumsUrl ?? null,
  };

  if (latest && compareVersions(latest.version, currentVersion) > 0) {
    info.updateAvailable = true;
  }

  cachedUpdate = info;
  lastCheck = now;
  return info;
}

/**
 * Where the agent binary really lives.
 *
 * macOS runs a quarantined app that was never moved with Finder from a
 * randomised, read-only copy (App Translocation, under /private/var/folders/…/
 * AppTranslocation/…). process.execPath then points into that copy and any
 * write next to it fails with EROFS. The update has to go to the original
 * bundle: the launcher written by `storno-agent register` knows its path, and
 * otherwise the usual install locations are searched for the same bundle name.
 */
export function resolveInstalledBinary(): string {
  const exec = process.execPath;
  if (process.platform !== 'darwin' || !exec.includes('/AppTranslocation/')) return exec;

  const bundle = exec.match(/\/([^/]+\.app)\/Contents\/MacOS\/([^/]+)$/);
  const candidates: string[] = [];

  try {
    const launcher = join(homedir(), '.storno-agent', 'Storno Agent.app', 'Contents', 'MacOS', 'storno-agent');
    // Release launchers read `exec "<bundle binary>" start`; a dev launcher
    // (`exec "node" "dist/index.js" start`) names no binary to replace.
    const m = readFileSync(launcher, 'utf-8').match(/^exec "([^"]+)" start\s*$/m);
    if (m) candidates.push(m[1]);
  } catch { /* not registered */ }

  if (bundle) {
    for (const dir of ['/Applications', join(homedir(), 'Applications'), join(homedir(), 'Downloads'), join(homedir(), 'Desktop')]) {
      candidates.push(join(dir, bundle[1], 'Contents', 'MacOS', bundle[2]));
    }
  }

  for (const c of candidates) {
    if (!c.includes('/AppTranslocation/') && existsSync(c)) return c;
  }
  throw new Error('The agent is running from a temporary read-only copy made by macOS and the original "Storno Agent.app" could not be found. Move the app to Applications, start it from there and try again.');
}

/** Strip the quarantine flag so the next launch runs the app in place instead of a translocated copy. */
export function clearQuarantine(appDir: string): void {
  try { execFileSync('xattr', ['-dr', 'com.apple.quarantine', appDir], { stdio: 'ignore' }); } catch { /* best effort */ }
}

/**
 * Download the latest binary from GitHub, replace the current one, and restart.
 */
export async function applyUpdate(currentVersion: string): Promise<{ success: boolean; message: string }> {
  const info = await checkForUpdate(currentVersion);

  if (!info.updateAvailable || !info.downloadUrl) {
    return { success: false, message: 'No update available.' };
  }

  let binaryPath: string;
  try {
    binaryPath = resolveInstalledBinary();
  } catch (err) {
    return { success: false, message: `Update failed: ${(err as Error).message}` };
  }

  // Inside an app bundle on macOS the whole app is replaced, not the binary alone: the release
  // app is signed and notarized as one piece, and it carries the menu bar helper.
  const appDir = process.platform === 'darwin' ? binaryPath.match(/^(.*\.app)\/Contents\/MacOS\/[^/]+$/)?.[1] : undefined;
  if (appDir && info.latestVersion) {
    const swapped = await replaceAppBundle(appDir, info.latestVersion);
    if (swapped.done) {
      const child = spawn(binaryPath, process.argv.slice(1), { detached: true, stdio: 'ignore' });
      child.unref();
      setTimeout(() => process.exit(0), 500);
      return { success: true, message: `Updated to v${info.latestVersion}. Restarting...` };
    }
    // A release without the app archive falls back to the binary. Any other failure stops here.
    if (!swapped.noArchive) return { success: false, message: `Update failed: ${swapped.message}` };
  }

  const tempPath = binaryPath + '.update';
  const backupPath = binaryPath + '.backup';

  try {
    // The agent holds certificate PINs, so a binary is installed only when it matches the hash
    // published with the release. No published hash means no update.
    const expected = await expectedSha256(info);
    if (!expected) {
      return { success: false, message: 'Update failed: the release publishes no checksum for this binary.' };
    }

    // Download the new binary, following redirects
    await downloadFile(info.downloadUrl, tempPath);

    const actual = await sha256OfFile(tempPath);
    if (actual !== expected) {
      throw new Error(`checksum mismatch (expected ${expected}, got ${actual})`);
    }

    // Swap binaries
    try { unlinkSync(backupPath); } catch { /* may not exist */ }
    renameSync(binaryPath, backupPath);
    renameSync(tempPath, binaryPath);

    // Ensure executable permission on unix
    if (process.platform !== 'win32') {
      chmodSync(binaryPath, 0o755);
    }

    // Re-seal the .app bundle so its signature covers the new binary
    // (release bundles are ad-hoc signed; a stale seal reads as "damaged").
    if (process.platform === 'darwin') {
      const appDir = binaryPath.match(/^(.*\.app)\/Contents\/MacOS\//)?.[1];
      if (appDir) {
        try { execFileSync('codesign', ['--force', '--deep', '--sign', '-', appDir], { stdio: 'ignore' }); } catch { /* best effort */ }
        clearQuarantine(appDir);
      }
    }

    // Restart: spawn the new binary and exit
    const child = spawn(binaryPath, process.argv.slice(1), {
      detached: true,
      stdio: 'ignore',
    });
    child.unref();

    // Give the new process a moment to start, then exit
    setTimeout(() => process.exit(0), 500);

    return { success: true, message: `Updated to v${info.latestVersion}. Restarting...` };
  } catch (err) {
    // Rollback
    try {
      unlinkSync(tempPath);
    } catch { /* cleanup */ }
    try {
      renameSync(backupPath, binaryPath);
    } catch { /* may not exist */ }

    return { success: false, message: `Update failed: ${(err as Error).message}` };
  }
}

export function downloadFile(url: string, dest: string): Promise<void> {
  return new Promise((resolve, reject) => {
    const doRequest = (requestUrl: string, redirects = 0) => {
      if (redirects > 5) {
        reject(new Error('Too many redirects'));
        return;
      }

      if (new URL(requestUrl).protocol !== 'https:') {
        reject(new Error('Refusing a download over plain HTTP'));
        return;
      }

      httpsGet(requestUrl, { headers: { 'User-Agent': 'storno-agent' } }, (res: any) => {
        // Follow redirects (GitHub releases redirect to S3)
        if (res.statusCode >= 300 && res.statusCode < 400 && res.headers.location) {
          doRequest(res.headers.location, redirects + 1);
          return;
        }

        if (res.statusCode !== 200) {
          reject(new Error(`Download failed: HTTP ${res.statusCode}`));
          return;
        }

        const file = createWriteStream(dest);
        pipeline(Readable.from(res), file).then(resolve).catch(reject);
      }).on('error', reject);
    };

    doRequest(url);
  });
}
