/**
 * A desktop notification, for work that runs with no window: signing started
 * from a right-click or from the menu bar. Best effort: a missing notifier is
 * not an error, the result is in the log either way.
 */

import { execFile } from 'node:child_process';
import { platform } from 'node:os';
import { notifyViaMenuBar } from '../integration/menubar.js';

export function notify(title: string, message: string): void {
  const os = platform();
  try {
    if (os === 'darwin') {
      // Through the menu bar helper the notification shows the Storno icon.
      if (notifyViaMenuBar(title, message)) return;
      // Text goes in as arguments, never spliced into the script.
      execFile('/usr/bin/osascript', ['-e', 'on run argv', '-e', 'display notification (item 2 of argv) with title (item 1 of argv)', '-e', 'end run', title, message], () => {});
    } else if (os === 'linux') {
      execFile('notify-send', ['--app-name=Storno Agent', title, message], () => {});
    } else if (os === 'win32') {
      // Title and message travel in the environment. PowerShell joins everything after -Command
      // into one script, so text passed as arguments would be run as code (a file or a person
      // can be named "$(...)").
      const script = '$t=$env:STORNO_NOTIFY_TITLE;$m=$env:STORNO_NOTIFY_MESSAGE;Add-Type -AssemblyName System.Windows.Forms;$n=New-Object System.Windows.Forms.NotifyIcon;$n.Icon=[System.Drawing.SystemIcons]::Information;$n.Visible=$true;$n.ShowBalloonTip(8000,$t,$m,[System.Windows.Forms.ToolTipIcon]::Info);Start-Sleep -Seconds 9;$n.Dispose()';
      execFile('powershell.exe', ['-NoProfile', '-NonInteractive', '-Command', script], {
        windowsHide: true,
        env: { ...process.env, STORNO_NOTIFY_TITLE: title, STORNO_NOTIFY_MESSAGE: message },
      }, () => {});
    }
  } catch {
    /* no notifier on this system */
  }
}
