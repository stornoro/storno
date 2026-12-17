import { test } from 'node:test';
import assert from 'node:assert/strict';
import { mkdtempSync, readFileSync, existsSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { quickActionScript, installQuickAction, removeQuickAction, QUICK_ACTION_NAME } from '../src/integration/macos-quick-action.js';
import { menuBarArgs } from '../src/integration/menubar.js';
import { launchCommand } from '../src/protocol.js';

test('quick action script hands every selected file to sign --quick, in the background', () => {
  const script = quickActionScript('"/Applications/Storno Agent.app/Contents/MacOS/storno-agent"');
  assert.match(script, /^"\/Applications\/Storno Agent\.app\/Contents\/MacOS\/storno-agent" sign --quick "\$@" /);
  assert.match(script, /&\s*$/);
});

test('quick action bundle is written with the command escaped for XML', () => {
  const dir = mkdtempSync(join(tmpdir(), 'storno-qa-'));
  try {
    const target = join(dir, `${QUICK_ACTION_NAME}.workflow`);
    const written = installQuickAction('"/opt/a&b/agent"', target);
    assert.equal(written, target);
    const wflow = readFileSync(join(target, 'Contents', 'document.wflow'), 'utf-8');
    assert.ok(wflow.includes('"/opt/a&amp;b/agent" sign --quick "$@"'));
    const info = readFileSync(join(target, 'Contents', 'Info.plist'), 'utf-8');
    assert.ok(info.includes(QUICK_ACTION_NAME));
    // Offered for PDF files only.
    assert.ok(info.includes('com.adobe.pdf'));
    removeQuickAction(target);
    assert.equal(existsSync(target), false);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('launch command: the packaged binary runs alone, a source checkout runs through node', () => {
  assert.equal(launchCommand({ execPath: '/x/storno-agent', isPkg: true }), '"/x/storno-agent"');
  assert.equal(launchCommand({ execPath: '/x/dist/index.js', isPkg: false }), `"${process.execPath}" "/x/dist/index.js"`);
});

test('menu bar helper is told how to run the agent and which process to follow', () => {
  assert.deepEqual(menuBarArgs({ execPath: '/x/storno-agent', isPkg: true }, '1.2.3', 42),
    ['--pid', '42', '--version', '1.2.3', '--exec', '/x/storno-agent']);
  assert.deepEqual(menuBarArgs({ execPath: '/x/dist/index.js', isPkg: false }, '1.2.3', 42),
    ['--pid', '42', '--version', '1.2.3', '--exec', process.execPath, '--exec-arg', '/x/dist/index.js']);
});

test('the helper goes inside the app bundle, or in the home folder for a bare binary', async () => {
  const { helperHome, helperAssetName, helperVersion } = await import('../src/integration/menubar-install.js');
  assert.equal(helperHome('/Applications/Storno Agent.app/Contents/MacOS/storno-agent', '/Users/ana'),
    '/Applications/Storno Agent.app/Contents/Helpers');
  assert.equal(helperHome('/Users/ana/bin/storno-agent-macos-arm64', '/Users/ana'), '/Users/ana/.storno-agent/Helpers');
  assert.equal(helperAssetName('arm64'), 'storno-agent-menu-macos-arm64.zip');
  assert.equal(helperAssetName('x64'), 'storno-agent-menu-macos-x64.zip');

  const dir = mkdtempSync(join(tmpdir(), 'storno-helper-'));
  try {
    assert.equal(helperVersion(join(dir, 'Missing.app')), null);
    const { mkdirSync, writeFileSync } = await import('node:fs');
    mkdirSync(join(dir, 'H.app', 'Contents'), { recursive: true });
    writeFileSync(join(dir, 'H.app', 'Contents', 'Info.plist'), '<plist><dict>\n<key>CFBundleShortVersionString</key>\n    <string>1.10.1</string>\n</dict></plist>');
    assert.equal(helperVersion(join(dir, 'H.app')), '1.10.1');
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('installs the helper of its version, and only when the checksum matches', { skip: process.platform !== 'darwin' }, async () => {
  const { installHelper, helperVersion, HELPER_APP } = await import('../src/integration/menubar-install.js');
  const { createHash } = await import('node:crypto');
  const { mkdirSync, writeFileSync, readFileSync, copyFileSync, existsSync } = await import('node:fs');
  const { execFileSync } = await import('node:child_process');
  const dir = mkdtempSync(join(tmpdir(), 'storno-helper-install-'));
  try {
    // A stand-in helper app, zipped the way the release does it.
    const makeZip = (version: string) => {
      const app = join(dir, `src-${version}`, HELPER_APP);
      mkdirSync(join(app, 'Contents'), { recursive: true });
      writeFileSync(join(app, 'Contents', 'Info.plist'),
        `<plist><dict><key>CFBundleShortVersionString</key><string>${version}</string></dict></plist>`);
      const zip = join(dir, `helper-${version}.zip`);
      execFileSync('/usr/bin/ditto', ['-c', '-k', '--keepParent', app, zip]);
      return { zip, sha256: createHash('sha256').update(readFileSync(zip)).digest('hex') };
    };
    const source = (zip: string, sha256: string | null) => ({
      find: async () => (sha256 ? { downloadUrl: 'https://example.invalid/helper.zip', sha256 } : null),
      download: async (_url: string, dest: string) => { copyFileSync(zip, dest); },
    });
    const home = join(dir, 'Helpers');
    const app = join(home, HELPER_APP);
    const v1 = makeZip('1.10.1');

    assert.equal(await installHelper('1.10.1', home, source(v1.zip, null)), false, 'a release without the helper');
    assert.equal(await installHelper('1.10.1', home, source(v1.zip, '0'.repeat(64))), false, 'a wrong checksum');
    assert.equal(existsSync(app), false);

    assert.equal(await installHelper('1.10.1', home, source(v1.zip, v1.sha256)), true);
    assert.equal(helperVersion(app), '1.10.1');
    assert.equal(await installHelper('1.10.1', home, source(v1.zip, v1.sha256)), false, 'already current');

    // A newer agent replaces the helper; a zip holding another version than asked is refused.
    const v2 = makeZip('1.10.2');
    assert.equal(await installHelper('1.10.3', home, source(v2.zip, v2.sha256)), false);
    assert.equal(helperVersion(app), '1.10.1');
    assert.equal(await installHelper('1.10.2', home, source(v2.zip, v2.sha256)), true);
    assert.equal(helperVersion(app), '1.10.2');
    assert.equal(existsSync(`${app}.old`), false);
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});

test('the tray scripts carry the menu and run the agent the way it was started', async () => {
  const { windowsTrayScript, linuxTrayScript, trayArgs } = await import('../src/integration/tray.js');
  for (const script of [windowsTrayScript(), linuxTrayScript()]) {
    for (const label of ['Semnează documente…', 'Alege poziția semnăturii…', 'Oprește agentul']) assert.ok(script.includes(label), label);
    assert.ok(script.includes('--quick') && script.includes('--panel'));
    assert.ok(script.includes('PKG_EXECPATH'), 'the child must not inherit the pkg mark');
    assert.ok(!script.includes('${'), 'an unfilled placeholder');
  }
  assert.deepEqual(trayArgs({ isPkg: true, execPath: '/opt/storno-agent' } as never, '1.10.1', '/i.png', 42),
    ['42', '1.10.1', '/i.png', '/opt/storno-agent']);
  assert.deepEqual(trayArgs({ isPkg: false, execPath: '/src/agent.cjs' } as never, '1.10.1', '/i.png', 42),
    ['42', '1.10.1', '/i.png', process.execPath, '/src/agent.cjs']);
});

test('the self-update replaces the whole app, and only with a verified archive', { skip: process.platform !== 'darwin' }, async () => {
  const { replaceAppBundle } = await import('../src/updater.js');
  const { createHash } = await import('node:crypto');
  const { mkdirSync, writeFileSync, readFileSync, copyFileSync, existsSync, readdirSync } = await import('node:fs');
  const { execFileSync } = await import('node:child_process');
  const dir = mkdtempSync(join(tmpdir(), 'storno-app-update-'));
  try {
    const makeApp = (root: string, version: string, sign = true) => {
      const app = join(root, 'Storno Agent.app');
      mkdirSync(join(app, 'Contents', 'MacOS'), { recursive: true });
      writeFileSync(join(app, 'Contents', 'Info.plist'), `<?xml version="1.0" encoding="UTF-8"?>
<plist version="1.0"><dict><key>CFBundleIdentifier</key><string>ro.example.agent</string><key>CFBundleExecutable</key><string>storno-agent</string><key>CFBundleShortVersionString</key><string>${version}</string></dict></plist>`);
      copyFileSync('/usr/bin/true', join(app, 'Contents', 'MacOS', 'storno-agent'));
      if (sign) execFileSync('codesign', ['--force', '--deep', '--sign', '-', app], { stdio: 'ignore' });
      return app;
    };
    const archive = (version: string, sign = true) => {
      const app = makeApp(join(dir, `src-${version}-${sign}`), version, sign);
      const zip = join(dir, `app-${version}-${sign}.zip`);
      execFileSync('/usr/bin/ditto', ['-c', '-k', '--keepParent', app, zip]);
      return { zip, sha256: createHash('sha256').update(readFileSync(zip)).digest('hex') };
    };
    const source = (zip: string, sha256: string | null) => ({
      find: async () => (sha256 ? { downloadUrl: 'https://example.invalid/app.zip', sha256 } : null),
      download: async (_url: string, dest: string) => { copyFileSync(zip, dest); },
    });
    const installed = makeApp(join(dir, 'installed'), '1.10.1');
    const versionOf = () => /<string>(\d+\.\d+\.\d+)<\/string>/.exec(readFileSync(join(installed, 'Contents', 'Info.plist'), 'utf-8'))?.[1];
    const good = archive('1.10.2');

    const none = await replaceAppBundle(installed, '1.10.2', source(good.zip, null));
    assert.equal(none.done, false);
    assert.equal(none.noArchive, true);

    assert.match((await replaceAppBundle(installed, '1.10.2', source(good.zip, 'f'.repeat(64)))).message, /checksum mismatch/);
    assert.match((await replaceAppBundle(installed, '1.10.3', source(good.zip, good.sha256))).message, /holds version 1\.10\.2/);
    const tampered = archive('1.10.2', false);
    assert.equal((await replaceAppBundle(installed, '1.10.2', source(tampered.zip, tampered.sha256))).done, false, 'an unsigned app');
    assert.equal(versionOf(), '1.10.1');

    assert.equal((await replaceAppBundle(installed, '1.10.2', source(good.zip, good.sha256))).done, true);
    assert.equal(versionOf(), '1.10.2');
    assert.deepEqual(readdirSync(join(dir, 'installed')), ['Storno Agent.app'], 'nothing left next to the app');
    assert.ok(existsSync(join(installed, 'Contents', 'MacOS', 'storno-agent')));
  } finally {
    rmSync(dir, { recursive: true, force: true });
  }
});
