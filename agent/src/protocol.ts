import { execFileSync, execSync } from 'node:child_process';
import { chmodSync, copyFileSync, existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { homedir } from 'node:os';
import { removeQuickAction } from './integration/macos-quick-action.js';

const SCHEME = 'storno-agent';

/** The entry in the file manager's right-click menu for PDF files. */
const SIGN_MENU_TITLE = 'Semnează cu Storno';

function currentDir(): string {
  // ESM (tsc output)
  try {
    if (import.meta.url) return dirname(fileURLToPath(import.meta.url));
  } catch { /* CJS bundle — fall through */ }
  // CJS bundle (esbuild) / pkg snapshot
  return __dirname;
}

function resolveIconsDir(): string {
  // Relative to this file (works for tsc, esbuild CJS, and pkg snapshot)
  const localDir = join(currentDir(), 'icons');
  if (existsSync(localDir)) return localDir;

  // Fallback: next to the executable (for bundled builds where icons/ is alongside the binary)
  const exeDir = join(dirname(process.execPath), 'icons');
  if (existsSync(exeDir)) return exeDir;

  throw new Error('Icons directory not found');
}

export interface BinaryCommand {
  /** true when running as a pkg-compiled standalone binary */
  isPkg: boolean;
  /** Absolute path to the binary (pkg) or script (node) */
  execPath: string;
}

/** Build the shell exec line: standalone binary or "node <script>" */
function execLine(cmd: BinaryCommand, args: string): string {
  return `${launchCommand(cmd)} ${args}`;
}

/** The quoted command that runs this agent, without arguments. */
export function launchCommand(cmd: BinaryCommand): string {
  if (cmd.isPkg) {
    return `"${cmd.execPath}"`;
  }
  return `"${process.execPath}" "${cmd.execPath}"`;
}

function registerMacOS(cmd: BinaryCommand): void {
  const appDir = join(homedir(), '.storno-agent', 'Storno Agent.app');
  const contentsDir = join(appDir, 'Contents');
  const macosDir = join(contentsDir, 'MacOS');
  const resourcesDir = join(contentsDir, 'Resources');

  mkdirSync(macosDir, { recursive: true });
  mkdirSync(resourcesDir, { recursive: true });

  // Copy .icns icon into Resources/
  copyFileSync(join(resolveIconsDir(), 'icon.icns'), join(resourcesDir, 'icon.icns'));

  writeFileSync(join(contentsDir, 'Info.plist'), `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
  <key>CFBundleIdentifier</key>
  <string>ro.storno.agent</string>
  <key>CFBundleName</key>
  <string>Storno Agent</string>
  <key>CFBundleExecutable</key>
  <string>storno-agent</string>
  <key>CFBundleIconFile</key>
  <string>icon</string>
  <key>CFBundleURLTypes</key>
  <array>
    <dict>
      <key>CFBundleURLName</key>
      <string>Storno Agent URL</string>
      <key>CFBundleURLSchemes</key>
      <array>
        <string>${SCHEME}</string>
      </array>
    </dict>
  </array>
</dict>
</plist>
`);

  writeFileSync(join(macosDir, 'storno-agent'), `#!/bin/sh\nexec ${execLine(cmd, 'start')}\n`);
  execSync(`chmod +x "${join(macosDir, 'storno-agent')}"`);

  // Register with LaunchServices
  const lsregister = '/System/Library/Frameworks/CoreServices.framework/Versions/A/Frameworks/LaunchServices.framework/Versions/A/Support/lsregister';
  // -f forces update of cached registration (icon, URL scheme, etc.)
  execSync(`"${lsregister}" -f "${appDir}"`);
}

function registerWindows(cmd: BinaryCommand): void {
  // Copy .ico to a stable location
  const iconDir = join(homedir(), '.storno-agent');
  mkdirSync(iconDir, { recursive: true });
  const iconPath = join(iconDir, 'icon.ico');
  copyFileSync(join(resolveIconsDir(), 'icon.ico'), iconPath);

  // Build the command value for the registry
  let commandValue: string;
  if (cmd.isPkg) {
    const escaped = cmd.execPath.replace(/\\/g, '\\\\');
    commandValue = `\\"${escaped}\\" start`;
  } else {
    const nodeEscaped = process.execPath.replace(/\\/g, '\\\\');
    const scriptEscaped = cmd.execPath.replace(/\\/g, '\\\\');
    commandValue = `\\"${nodeEscaped}\\" \\"${scriptEscaped}\\" start`;
  }

  const iconEscaped = iconPath.replace(/\\/g, '\\\\');
  const regCmds = [
    `reg add "HKCU\\Software\\Classes\\${SCHEME}" /ve /d "URL:Storno Agent" /f`,
    `reg add "HKCU\\Software\\Classes\\${SCHEME}" /v "URL Protocol" /d "" /f`,
    `reg add "HKCU\\Software\\Classes\\${SCHEME}\\DefaultIcon" /ve /d "${iconEscaped}" /f`,
    `reg add "HKCU\\Software\\Classes\\${SCHEME}\\shell\\open\\command" /ve /d "${commandValue}" /f`,
  ];
  for (const c of regCmds) {
    execSync(c);
  }

  // "Semnează cu Storno" on a right-click of PDF files. Explorer starts one process per selected
  // file; the agent gathers those calls into one batch (ui/routes.ts). Kept apart from the scheme
  // above: a failure here must not undo it.
  try {
    // Arguments go to reg.exe one by one, so paths with spaces and the diacritics in the title
    // need no shell quoting.
    const verb = 'HKCU\\Software\\Classes\\SystemFileAssociations\\.pdf\\shell\\StornoSign';
    const signCommand = `${launchCommand(cmd)} sign --quick --agent-only "%1"`;
    const reg = (...args: string[]) => execFileSync('reg', ['add', ...args, '/f'], { stdio: 'ignore', windowsHide: true });
    reg(verb, '/ve', '/d', SIGN_MENU_TITLE);
    reg(verb, '/v', 'Icon', '/d', iconPath);
    reg(verb, '/v', 'MultiSelectModel', '/d', 'Player');
    reg(`${verb}\\command`, '/ve', '/d', signCommand);
  } catch (err) {
    console.error('[integration] could not add the right-click entry:', (err as Error).message);
  }
}

function registerLinux(cmd: BinaryCommand): void {
  // Copy icon to standard location
  const iconDir = join(homedir(), '.local', 'share', 'icons', 'hicolor', '256x256', 'apps');
  mkdirSync(iconDir, { recursive: true });
  copyFileSync(join(resolveIconsDir(), 'icon.png'), join(iconDir, `${SCHEME}.png`));

  const appsDir = join(homedir(), '.local', 'share', 'applications');
  mkdirSync(appsDir, { recursive: true });

  const desktopFile = join(appsDir, `${SCHEME}.desktop`);
  writeFileSync(desktopFile, `[Desktop Entry]
Type=Application
Name=Storno Agent
Exec=${execLine(cmd, 'start')}
Icon=${SCHEME}
MimeType=x-scheme-handler/${SCHEME}
NoDisplay=true
`);

  execSync(`xdg-mime default ${SCHEME}.desktop x-scheme-handler/${SCHEME}`);

  // "Semnează cu Storno" for PDF files: in KDE Dolphin's right-click menu and under Scripts in
  // GNOME Files. No entry under "Open With": on a desktop with no PDF viewer chosen it could
  // become the default, and a double-click would sign. Best effort, each on its own.
  const parts = cmd.isPkg ? [cmd.execPath] : [process.execPath, cmd.execPath];
  // Desktop Entry rules: inside double quotes escape " ` $ and \, and a literal % is %%.
  const desktopExec = parts.map((p) => `"${p.replace(/(["`$\\])/g, '\\$1').replace(/%/g, '%%')}"`).join(' ');
  const shellExec = parts.map((p) => `'${p.replace(/'/g, `'\\''`)}'`).join(' ');
  const attempts: Array<() => void> = [
    () => {
      const dir = join(homedir(), '.local', 'share', 'kio', 'servicemenus');
      mkdirSync(dir, { recursive: true });
      const file = join(dir, `${SCHEME}-sign.desktop`);
      writeFileSync(file, `[Desktop Entry]
Type=Service
MimeType=application/pdf;
Actions=stornoSign
X-KDE-Priority=TopLevel

[Desktop Action stornoSign]
Name=${SIGN_MENU_TITLE}
Icon=${SCHEME}
Exec=${desktopExec} sign --quick %F
`);
      chmodSync(file, 0o755); // KDE runs a service menu only when the file is executable
    },
    () => {
      const dir = join(homedir(), '.local', 'share', 'nautilus', 'scripts');
      if (!existsSync(join(homedir(), '.local', 'share', 'nautilus'))) return; // no GNOME Files here
      mkdirSync(dir, { recursive: true });
      const file = join(dir, SIGN_MENU_TITLE);
      writeFileSync(file, `#!/bin/sh\n${shellExec} sign --quick "$@" >/dev/null 2>&1 &\n`);
      chmodSync(file, 0o755);
    },
  ];
  for (const attempt of attempts) {
    try { attempt(); } catch (err) { console.error('[integration] right-click entry:', (err as Error).message); }
  }
}

export function registerProtocol(cmd: BinaryCommand): void {
  const platform = process.platform;

  if (platform === 'darwin') {
    // Earlier builds installed an Automator workflow for the right-click entry. The service
    // of the menu bar helper replaces it, so the old one goes, or the menu would show two.
    try { removeQuickAction(); } catch { /* nothing to remove */ }
    registerMacOS(cmd);
  } else if (platform === 'win32') {
    registerWindows(cmd);
  } else if (platform === 'linux') {
    registerLinux(cmd);
  }
}
