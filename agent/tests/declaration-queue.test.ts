/**
 * Declaration queue of the SPV monitor, with the backend and the signer mocked.
 *
 * Run: npx tsx --test tests/declaration-queue.test.ts
 */

import { describe, it } from 'node:test';
import assert from 'node:assert/strict';
import {
  processDeclarationQueue,
  isC168InProcessing,
  isPinError,
  queueSkipReason,
  type DeclarationQueueDeps,
  type QueuedDeclaration,
  type AgentResultPayload,
} from '../src/monitor/spv-monitor.js';

const item = (id: string): QueuedDeclaration => ({ id, type: 'd112', year: 2026, month: 11, attempt: 0 });
const prepared = { pdfBase64: 'JVBERg==', anafUrl: 'https://decl.anaf.mfinante.gov.ro/x', uploadMode: 'multipart' as const };

function makeDeps(queue: QueuedDeclaration[], over: Partial<DeclarationQueueDeps> = {}) {
  const reports: Array<{ id: string; payload: AgentResultPayload }> = [];
  const deps: DeclarationQueueDeps = {
    fetchQueue: async () => queue,
    prepare: async () => prepared,
    submit: async () => ({ statusCode: 200, headers: {}, body: '<html>ok</html>' }),
    report: async (id, payload) => { reports.push({ id, payload }); },
    retry: (_label, fn) => fn(),
    log: () => {},
    ...over,
  };
  return { deps, reports };
}

describe('processDeclarationQueue', () => {
  it('posts statusCode and body after the upload', async () => {
    const { deps, reports } = makeDeps([item('a')]);
    const r = await processDeclarationQueue(deps);
    assert.deepEqual(reports, [{ id: 'a', payload: { statusCode: 200, body: '<html>ok</html>' } }]);
    assert.deepEqual([r.filed, r.failed, r.skipped], [1, 0, 0]);
  });

  it('posts an error with the PIN redacted when signing or upload fails', async () => {
    const { deps, reports } = makeDeps([item('a')], {
      submit: async () => { throw new Error("curl failed with pin-value=1234;object=x"); },
    });
    const r = await processDeclarationQueue(deps);
    assert.equal(reports.length, 1);
    const payload = reports[0].payload as { error: string };
    assert.ok(payload.error.includes('pin-value=<redacted>'));
    assert.ok(!payload.error.includes('1234'));
    assert.deepEqual([r.filed, r.failed, r.skipped], [0, 1, 0]);
  });

  it('skips on C168_IN_PROCESSING without posting anything', async () => {
    const { deps, reports } = makeDeps([item('a'), item('b')], {
      prepare: async (id) => {
        if (id === 'a') throw new Error('GET /declarations/a/prepare → HTTP 409 C168_IN_PROCESSING: busy');
        return prepared;
      },
    });
    const r = await processDeclarationQueue(deps);
    assert.deepEqual(reports.map((x) => x.id), ['b']);
    assert.deepEqual([r.filed, r.failed, r.skipped], [1, 0, 1]);
  });

  it('a failure on one declaration does not stop the others', async () => {
    let n = 0;
    const { deps, reports } = makeDeps([item('a'), item('b'), item('c')], {
      submit: async () => {
        if (++n === 1) throw new Error('ANAF portal did not show the upload form after the certificate login');
        return { statusCode: 200, headers: {}, body: 'ok' };
      },
    });
    const r = await processDeclarationQueue(deps);
    assert.equal(reports.length, 3);
    assert.deepEqual([r.filed, r.failed], [2, 1]);
  });

  it('counts a prepare failure as failed and posts nothing', async () => {
    const { deps, reports } = makeDeps([item('a')], { prepare: async () => { throw new Error('GET prepare → HTTP 500'); } });
    const r = await processDeclarationQueue(deps);
    assert.equal(reports.length, 0);
    assert.equal(r.failed, 1);
  });

  it('stops after a refused PIN so the token is not locked', async () => {
    const { deps, reports } = makeDeps([item('a'), item('b'), item('c')], {
      submit: async () => { throw new Error('PIN verification failed'); },
    });
    const r = await processDeclarationQueue(deps);
    assert.equal(reports.length, 1);
    assert.equal(r.pinFailed, true);
    assert.deepEqual([r.failed, r.skipped], [1, 2]);
  });

  it('does nothing for an empty queue', async () => {
    const { deps, reports } = makeDeps([]);
    const r = await processDeclarationQueue(deps);
    assert.equal(reports.length, 0);
    assert.deepEqual([r.filed, r.failed, r.skipped], [0, 0, 0]);
  });

  it('counts a failed report as failed', async () => {
    const { deps } = makeDeps([item('a')], { report: async () => { throw new Error('POST agent-result → HTTP 500'); } });
    const r = await processDeclarationQueue(deps);
    assert.deepEqual([r.filed, r.failed], [0, 1]);
  });
});

describe('queue error helpers', () => {
  it('recognises the C168 conflict only with both status and code', () => {
    assert.equal(isC168InProcessing('GET /x → HTTP 409 C168_IN_PROCESSING'), true);
    assert.equal(isC168InProcessing('GET /x → HTTP 409'), false);
    assert.equal(isC168InProcessing('GET /x → HTTP 500 C168_IN_PROCESSING'), false);
  });
  it('recognises PIN errors', () => {
    assert.equal(isPinError('Failed to set PIN'), true);
    assert.equal(isPinError('Connection reset by peer'), false);
  });
});

describe('queueSkipReason', () => {
  it('skips pinless cloud certificates, missing credentials and a refused PIN', () => {
    assert.equal(queueSkipReason({ pinless: true, hasApiKey: true, pin: '1' }), 'pinless');
    assert.equal(queueSkipReason({ pinless: false, hasApiKey: false, pin: '1' }), 'no-credentials');
    assert.equal(queueSkipReason({ pinless: false, hasApiKey: true }), 'no-credentials');
    assert.equal(queueSkipReason({ pinless: false, hasApiKey: true, pin: '1', refusedPin: '1' }), 'pin-refused');
    assert.equal(queueSkipReason({ pinless: false, hasApiKey: true, pin: '2', refusedPin: '1' }), null);
  });
});
