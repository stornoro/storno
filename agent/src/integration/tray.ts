/**
 * The tray icon on Windows and Linux, the counterpart of the macOS menu bar
 * helper: shows that the agent runs and offers the same menu (sign documents,
 * choose the position, log, Storno, stop).
 *
 * No compiled helper: a script for what the system already has. Windows runs it
 * with Windows PowerShell (NotifyIcon from Windows Forms), Linux with python3
 * and the AppIndicator bindings of the desktop, when they are installed. The
 * script watches the agent's process and leaves with it. Everything here is
 * best effort: without a tray the agent works as before.
 */

import { spawn } from 'node:child_process';
import { existsSync, mkdirSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import type { BinaryCommand } from '../protocol.js';

const MENU = {
  sign: 'Semnează documente…',
  place: 'Alege poziția semnăturii…',
  log: 'Deschide jurnalul',
  storno: 'Deschide Storno',
  stop: 'Oprește agentul',
  pick: 'Alege documentele PDF',
};

/** Windows PowerShell script. Arguments: agent pid, version, icon path, then the command that runs the agent. */
export function windowsTrayScript(): string {
  return `param([int]$AgentPid, [string]$Version, [string]$Icon, [string]$Exe, [string]$ExeArg = '')
Add-Type -AssemblyName System.Windows.Forms
Add-Type -AssemblyName System.Drawing
# The agent is a packaged Node program. A child that inherits this variable runs as plain Node.
Remove-Item Env:PKG_EXECPATH -ErrorAction SilentlyContinue

function Run-Agent([string[]]$Arguments) {
  $all = @()
  if ($ExeArg -ne '') { $all += $ExeArg }
  $all += $Arguments
  $quoted = $all | ForEach-Object { '"' + $_ + '"' }
  Start-Process -FilePath $Exe -ArgumentList $quoted -WindowStyle Hidden
}

function Pick-And-Sign([string]$Mode) {
  $dialog = New-Object System.Windows.Forms.OpenFileDialog
  $dialog.Title = '${MENU.pick}'
  $dialog.Filter = 'PDF (*.pdf)|*.pdf'
  $dialog.Multiselect = $true
  if ($dialog.ShowDialog() -eq [System.Windows.Forms.DialogResult]::OK -and $dialog.FileNames.Count -gt 0) {
    Run-Agent (@('sign', $Mode) + $dialog.FileNames)
  }
  $dialog.Dispose()
}

$tray = New-Object System.Windows.Forms.NotifyIcon
if (Test-Path -LiteralPath $Icon) { $tray.Icon = New-Object System.Drawing.Icon($Icon) } else { $tray.Icon = [System.Drawing.SystemIcons]::Application }
$tray.Text = "Storno Agent $Version"
$menu = New-Object System.Windows.Forms.ContextMenuStrip
$title = $menu.Items.Add("Storno Agent $Version rulează")
$title.Enabled = $false
[void]$menu.Items.Add('-')
$menu.Items.Add('${MENU.sign}').add_Click({ Pick-And-Sign '--quick' })
$menu.Items.Add('${MENU.place}').add_Click({ Pick-And-Sign '--panel' })
[void]$menu.Items.Add('-')
$menu.Items.Add('${MENU.log}').add_Click({
  $log = Join-Path $env:USERPROFILE '.storno-agent\\agent.log'
  if (Test-Path -LiteralPath $log) { Start-Process notepad.exe -ArgumentList ('"' + $log + '"') }
})
$menu.Items.Add('${MENU.storno}').add_Click({ Start-Process 'https://app.storno.ro' })
[void]$menu.Items.Add('-')
$menu.Items.Add('${MENU.stop}').add_Click({
  Stop-Process -Id $AgentPid -ErrorAction SilentlyContinue
  $tray.Visible = $false
  [System.Windows.Forms.Application]::Exit()
})
$tray.ContextMenuStrip = $menu
$tray.Visible = $true

# Leave with the agent.
$watch = New-Object System.Windows.Forms.Timer
$watch.Interval = 3000
$watch.add_Tick({
  if (-not (Get-Process -Id $AgentPid -ErrorAction SilentlyContinue)) {
    $tray.Visible = $false
    [System.Windows.Forms.Application]::Exit()
  }
})
$watch.Start()
[System.Windows.Forms.Application]::Run()
$tray.Dispose()
`;
}

/** python3 script for Linux. Arguments: agent pid, version, icon path, then the command that runs the agent. */
export function linuxTrayScript(): string {
  return `#!/usr/bin/env python3
import os, signal, subprocess, sys
import gi
gi.require_version('Gtk', '3.0')
try:
    gi.require_version('AyatanaAppIndicator3', '0.1')
    from gi.repository import AyatanaAppIndicator3 as AppIndicator
except (ValueError, ImportError):
    gi.require_version('AppIndicator3', '0.1')
    from gi.repository import AppIndicator3 as AppIndicator
from gi.repository import GLib, Gtk

agent_pid, version, icon, command = int(sys.argv[1]), sys.argv[2], sys.argv[3], sys.argv[4:]

def run_agent(args):
    env = dict(os.environ)
    # The agent is a packaged Node program. A child that inherits this variable runs as plain Node.
    env.pop('PKG_EXECPATH', None)
    subprocess.Popen(command + args, env=env, stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

def pick_and_sign(mode):
    dialog = Gtk.FileChooserNative.new('${MENU.pick}', None, Gtk.FileChooserAction.OPEN, None, None)
    dialog.set_select_multiple(True)
    pdf = Gtk.FileFilter()
    pdf.set_name('PDF')
    pdf.add_pattern('*.pdf')
    pdf.add_pattern('*.PDF')
    dialog.add_filter(pdf)
    if dialog.run() == Gtk.ResponseType.ACCEPT:
        files = dialog.get_filenames()
        if files:
            run_agent(['sign', mode] + files)
    dialog.destroy()

def open_path(target):
    subprocess.Popen(['xdg-open', target], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)

def stop_agent(_item):
    try:
        os.kill(agent_pid, signal.SIGTERM)
    except OSError:
        pass
    Gtk.main_quit()

def agent_alive():
    try:
        os.kill(agent_pid, 0)
        return True
    except ProcessLookupError:
        Gtk.main_quit()
        return False
    except OSError:
        return True

menu = Gtk.Menu()
def add(label, handler=None):
    item = Gtk.MenuItem(label=label)
    if handler:
        item.connect('activate', handler)
    else:
        item.set_sensitive(False)
    menu.append(item)

add('Storno Agent %s rulează' % version)
menu.append(Gtk.SeparatorMenuItem())
add('${MENU.sign}', lambda _i: pick_and_sign('--quick'))
add('${MENU.place}', lambda _i: pick_and_sign('--panel'))
menu.append(Gtk.SeparatorMenuItem())
add('${MENU.log}', lambda _i: open_path(os.path.expanduser('~/.storno-agent/agent.log')))
add('${MENU.storno}', lambda _i: open_path('https://app.storno.ro'))
menu.append(Gtk.SeparatorMenuItem())
add('${MENU.stop}', stop_agent)
menu.show_all()

indicator = AppIndicator.Indicator.new('storno-agent', icon, AppIndicator.IndicatorCategory.APPLICATION_STATUS)
indicator.set_status(AppIndicator.IndicatorStatus.ACTIVE)
indicator.set_title('Storno Agent')
indicator.set_menu(menu)
GLib.timeout_add_seconds(3, agent_alive)
Gtk.main()
`;
}

/** The arguments both scripts take after their own path. */
export function trayArgs(cmd: BinaryCommand, version: string, icon: string, pid = process.pid): string[] {
  const command = cmd.isPkg ? [cmd.execPath] : [process.execPath, cmd.execPath];
  return [String(pid), version, icon, ...command];
}

/** Start the tray icon for this agent process. Returns false when this system has none to offer. */
export function startTray(cmd: BinaryCommand, version: string): boolean {
  if (process.env.STORNO_AGENT_NO_MENUBAR === '1') return false;
  if (process.platform !== 'win32' && process.platform !== 'linux') return false;
  try {
    const dir = join(homedir(), '.storno-agent');
    mkdirSync(dir, { recursive: true });
    const env = { ...process.env };
    delete env.PKG_EXECPATH;

    if (process.platform === 'win32') {
      const script = join(dir, 'tray.ps1');
      // With the byte order mark, or Windows PowerShell reads the diacritics as ANSI.
      writeFileSync(script, `\ufeff${windowsTrayScript()}`, 'utf-8');
      const child = spawn('powershell.exe', ['-NoProfile', '-NoLogo', '-STA', '-ExecutionPolicy', 'Bypass', '-WindowStyle', 'Hidden',
        '-File', script, ...trayArgs(cmd, version, join(dir, 'icon.ico'))], { stdio: 'ignore', windowsHide: true, env });
      child.on('error', () => {});
      child.unref();
      return true;
    }

    // A tray needs a desktop session.
    if (!process.env.DISPLAY && !process.env.WAYLAND_DISPLAY) return false;
    const script = join(dir, 'tray.py');
    writeFileSync(script, linuxTrayScript(), { encoding: 'utf-8', mode: 0o700 });
    const png = join(homedir(), '.local', 'share', 'icons', 'hicolor', '256x256', 'apps', 'storno-agent.png');
    // Without python3 or the indicator bindings the script ends at once, and there is no tray.
    const child = spawn('python3', [script, ...trayArgs(cmd, version, existsSync(png) ? png : 'storno-agent')], { stdio: 'ignore', env });
    child.on('error', () => {});
    child.unref();
    return true;
  } catch {
    return false;
  }
}
