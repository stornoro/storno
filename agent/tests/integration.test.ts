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
