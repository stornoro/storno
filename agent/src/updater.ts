import { createWriteStream, createReadStream, renameSync, chmodSync, unlinkSync, readFileSync, existsSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { get as httpsGet } from 'node:https';
import { pipeline } from 'node:stream/promises';
import { Readable } from 'node:stream';
import { spawn, execFileSync } from 'node:child_process';
import { join } from 'node:path';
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
function clearQuarantine(appDir: string): void {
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

function downloadFile(url: string, dest: string): Promise<void> {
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
