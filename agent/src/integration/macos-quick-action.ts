/**
 * The "Semnează cu Storno" entry in Finder's right-click menu (Quick Actions)
 * for PDF files.
 *
 * It is an Automator service workflow in ~/Library/Services with one "Run Shell
 * Script" step that passes the selected files to `storno-agent sign --quick`.
 * A workflow needs no code signing and no extension approval, unlike a Finder
 * Sync extension. It does need a status record to be shown, see enableInMenus. It is rewritten at every agent start, because the path of the
 * binary changes when the app is moved or updated.
 */

import { execFile, execFileSync } from 'node:child_process';
import { existsSync, mkdirSync, rmSync, writeFileSync } from 'node:fs';
import { homedir } from 'node:os';
import { join } from 'node:path';
import { randomUUID } from 'node:crypto';

export const QUICK_ACTION_NAME = 'Semnează cu Storno';

export function quickActionPath(): string {
  return join(homedir(), 'Library', 'Services', `${QUICK_ACTION_NAME}.workflow`);
}

const xml = (s: string) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');

/** Shell line that runs the agent; `launch` is the quoted command, e.g. `"/path/storno-agent"` or `"/path/node" "/path/index.js"`. */
export function quickActionScript(launch: string): string {
  // Finder gives Automator a minimal PATH; the absolute command needs none.
  return `${launch} sign --quick "$@" >/dev/null 2>&1 &\n`;
}

function infoPlist(): string {
  return `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>NSServices</key>
	<array>
		<dict>
			<key>NSBackgroundColorName</key>
			<string>background</string>
			<key>NSIconName</key>
			<string>NSActionTemplate</string>
			<key>NSMenuItem</key>
			<dict>
				<key>default</key>
				<string>${xml(QUICK_ACTION_NAME)}</string>
			</dict>
			<key>NSMessage</key>
			<string>runWorkflowAsService</string>
			<key>NSSendFileTypes</key>
			<array>
				<string>com.adobe.pdf</string>
			</array>
		</dict>
	</array>
</dict>
</plist>
`;
}

function documentWflow(script: string): string {
  return `<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
	<key>AMApplicationBuild</key>
	<string>523</string>
	<key>AMApplicationVersion</key>
	<string>2.10</string>
	<key>AMDocumentVersion</key>
	<string>2</string>
	<key>actions</key>
	<array>
		<dict>
			<key>action</key>
			<dict>
				<key>AMAccepts</key>
				<dict>
					<key>Container</key>
					<string>List</string>
					<key>Optional</key>
					<true/>
					<key>Types</key>
					<array>
						<string>com.apple.cocoa.string</string>
					</array>
				</dict>
				<key>AMActionVersion</key>
				<string>2.0.3</string>
				<key>AMApplication</key>
				<array>
					<string>Automator</string>
				</array>
				<key>AMParameterProperties</key>
				<dict>
					<key>COMMAND_STRING</key>
					<dict/>
					<key>CheckedForUserDefaultShell</key>
					<dict/>
					<key>inputMethod</key>
					<dict/>
					<key>shell</key>
					<dict/>
					<key>source</key>
					<dict/>
				</dict>
				<key>AMProvides</key>
				<dict>
					<key>Container</key>
					<string>List</string>
					<key>Types</key>
					<array>
						<string>com.apple.cocoa.string</string>
					</array>
				</dict>
				<key>ActionBundlePath</key>
				<string>/System/Library/Automator/Run Shell Script.action</string>
				<key>ActionName</key>
				<string>Run Shell Script</string>
				<key>ActionParameters</key>
				<dict>
					<key>COMMAND_STRING</key>
					<string>${xml(script)}</string>
					<key>CheckedForUserDefaultShell</key>
					<true/>
					<key>inputMethod</key>
					<integer>1</integer>
					<key>shell</key>
					<string>/bin/sh</string>
					<key>source</key>
					<string></string>
				</dict>
				<key>BundleIdentifier</key>
				<string>com.apple.RunShellScript</string>
				<key>CFBundleVersion</key>
				<string>2.0.3</string>
				<key>CanShowSelectedItemsWhenRun</key>
				<false/>
				<key>CanShowWhenRun</key>
				<true/>
				<key>Category</key>
				<array>
					<string>AMCategoryUtilities</string>
				</array>
				<key>Class Name</key>
				<string>RunShellScriptAction</string>
				<key>InputUUID</key>
				<string>${randomUUID().toUpperCase()}</string>
				<key>Keywords</key>
				<array>
					<string>Shell</string>
					<string>Script</string>
					<string>Command</string>
					<string>Run</string>
					<string>Unix</string>
				</array>
				<key>OutputUUID</key>
				<string>${randomUUID().toUpperCase()}</string>
				<key>UUID</key>
				<string>${randomUUID().toUpperCase()}</string>
				<key>UnlocalizedApplications</key>
				<array>
					<string>Automator</string>
				</array>
				<key>arguments</key>
				<dict>
					<key>0</key>
					<dict>
						<key>default value</key>
						<integer>0</integer>
						<key>name</key>
						<string>inputMethod</string>
						<key>required</key>
						<string>0</string>
						<key>type</key>
						<string>0</string>
						<key>uuid</key>
						<string>0</string>
					</dict>
					<key>1</key>
					<dict>
						<key>default value</key>
						<false/>
						<key>name</key>
						<string>CheckedForUserDefaultShell</string>
						<key>required</key>
						<string>0</string>
						<key>type</key>
						<string>0</string>
						<key>uuid</key>
						<string>1</string>
					</dict>
					<key>2</key>
					<dict>
						<key>default value</key>
						<string></string>
						<key>name</key>
						<string>source</string>
						<key>required</key>
						<string>0</string>
						<key>type</key>
						<string>0</string>
						<key>uuid</key>
						<string>2</string>
					</dict>
					<key>3</key>
					<dict>
						<key>default value</key>
						<string></string>
						<key>name</key>
						<string>COMMAND_STRING</string>
						<key>required</key>
						<string>0</string>
						<key>type</key>
						<string>0</string>
						<key>uuid</key>
						<string>3</string>
					</dict>
					<key>4</key>
					<dict>
						<key>default value</key>
						<string>/bin/sh</string>
						<key>name</key>
						<string>shell</string>
						<key>required</key>
						<string>0</string>
						<key>type</key>
						<string>0</string>
						<key>uuid</key>
						<string>4</string>
					</dict>
				</dict>
				<key>isViewVisible</key>
				<integer>1</integer>
				<key>location</key>
				<string>309.000000:305.000000</string>
				<key>nibPath</key>
				<string>/System/Library/Automator/Run Shell Script.action/Contents/Resources/Base.lproj/main.nib</string>
			</dict>
			<key>isViewVisible</key>
			<integer>1</integer>
		</dict>
	</array>
	<key>connectors</key>
	<dict/>
	<key>workflowMetaData</key>
	<dict>
		<key>applicationBundleID</key>
		<string>com.apple.finder</string>
		<key>applicationBundleIDsByPath</key>
		<dict>
			<key>/System/Library/CoreServices/Finder.app</key>
			<string>com.apple.finder</string>
		</dict>
		<key>applicationPath</key>
		<string>/System/Library/CoreServices/Finder.app</string>
		<key>applicationPaths</key>
		<array>
			<string>/System/Library/CoreServices/Finder.app</string>
		</array>
		<key>inputTypeIdentifier</key>
		<string>com.apple.Automator.fileSystemObject.PDF</string>
		<key>outputTypeIdentifier</key>
		<string>com.apple.Automator.nothing</string>
		<key>presentationMode</key>
		<integer>15</integer>
		<key>processesInput</key>
		<false/>
		<key>serviceApplicationBundleID</key>
		<string>com.apple.finder</string>
		<key>serviceApplicationPath</key>
		<string>/System/Library/CoreServices/Finder.app</string>
		<key>serviceInputTypeIdentifier</key>
		<string>com.apple.Automator.fileSystemObject.PDF</string>
		<key>serviceOutputTypeIdentifier</key>
		<string>com.apple.Automator.nothing</string>
		<key>serviceProcessesInput</key>
		<false/>
		<key>systemImageName</key>
		<string>NSActionTemplate</string>
		<key>useAutomaticInputType</key>
		<false/>
		<key>workflowTypeIdentifier</key>
		<string>com.apple.Automator.servicesMenu</string>
	</dict>
</dict>
</plist>
`;
}

/** Write the workflow and ask the system to reload its services list. `launch` as in quickActionScript. */
export function installQuickAction(launch: string, target = quickActionPath()): string {
  const contents = join(target, 'Contents');
  mkdirSync(contents, { recursive: true });
  writeFileSync(join(contents, 'Info.plist'), infoPlist());
  writeFileSync(join(contents, 'document.wflow'), documentWflow(quickActionScript(launch)));
  if (target === quickActionPath()) enableInMenus();
  // pbs caches the services menu; -update makes the new entry show up without a logout.
  execFile('/System/Library/CoreServices/pbs', ['-update'], () => {});
  return target;
}

/**
 * A workflow dropped into ~/Library/Services is listed by the system but shown
 * nowhere until it has a status record in the `pbs` preferences. Automator
 * writes that record when it saves a workflow, so an installer has to write it
 * too. An existing record is left alone: it may hold the user's own choice to
 * hide the entry.
 */
function enableInMenus(): void {
  const key = `(null) - ${QUICK_ACTION_NAME} - runWorkflowAsService`;
  try {
    let current = '';
    try {
      current = execFileSync('/usr/bin/defaults', ['read', 'pbs', 'NSServicesStatus'], { encoding: 'utf-8', stdio: ['ignore', 'pipe', 'ignore'] });
    } catch { /* no record of any service yet */ }
    // `defaults read` prints non-ASCII letters as \Uxxxx escapes.
    const printed = key.replace(/[^\x20-\x7e]/g, (ch) => `\\U${ch.charCodeAt(0).toString(16).padStart(4, '0')}`);
    if (current.includes(printed) || current.includes(key)) return;
    // The key goes in as a quoted plist string (it has spaces and brackets) and the value as
    // XML, so the flags are stored as booleans like Automator's own, not as the text "1".
    execFileSync('/usr/bin/defaults', ['write', 'pbs', 'NSServicesStatus', '-dict-add', `"${key}"`,
      '<dict><key>presentation_modes</key><dict><key>ContextMenu</key><true/><key>FinderPreview</key><true/>'
      + '<key>ServicesMenu</key><true/><key>TouchBar</key><false/></dict></dict>'], { stdio: 'ignore' });
  } catch (err) {
    console.error('[integration] could not switch the Finder action on:', (err as Error).message);
  }
}

export function removeQuickAction(target = quickActionPath()): boolean {
  if (!existsSync(target)) return false;
  rmSync(target, { recursive: true, force: true });
  execFile('/System/Library/CoreServices/pbs', ['-update'], () => {});
  return true;
}
