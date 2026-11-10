'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { createPairedArticleRuntime } = require('../src/paired-article-runtime');

function deferred() {
  let resolve;
  let reject;
  const promise = new Promise((success, failure) => { resolve = success; reject = failure; });
  return { promise, resolve, reject };
}

function fixture(overrides = {}) {
  const calls = [];
  const behavior = {};
  const settings = { siteUrl: 'https://synthetic.invalid', username: 'author', secretRef: 'synthetic-ref' };
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const context = { file: { path: 'synthetic.md' }, leaf: {} };
  let currentOwner = owner;
  let options;
  const identity = { site: { id: 'np-home-sha256:' + 'a'.repeat(64) }, ownerID: 23 };
  const runtime = createPairedArticleRuntime({
    ownerWindow: owner, isOwnerCurrent: candidate => candidate === currentOwner,
    getSettings: () => settings, getSelectionContext: () => context,
    getSecret: async reference => { calls.push(['secret', reference]); return 'SYNTHETIC_SECRET'; },
    createClient(value) {
      options = value;
      calls.push(['client']);
      return {
        async probe() { calls.push(['probe']); await behavior.probe?.(); return identity; },
        async listPosts({ page, perPage }) {
          calls.push(['list', page, perPage]);
          await behavior.list?.();
          return { page, perPage, totalPages: 2, total: 40,
            items: page === 2 ? [] : [{ id: 41, title: 'synthetic', status: 'draft', modified: '' },
              { id: 42, title: 'other synthetic', status: 'publish', modified: '' }] };
        },
        async checkPostChanges(post) { calls.push(['changes', post]); await behavior.changes?.(); },
        async getWork(post) {
          calls.push(['work', post]);
          await behavior.work?.();
          return { post, workState: 'unmanaged', revision: 0, workComparison: 'baseline-required',
            content: 'PRIVATE_REMOTE_BODY', secret: 'SYNTHETIC_SECRET' };
        },
      };
    },
    ...overrides,
  });
  return { runtime, calls, behavior, settings, owner, context, identity,
    replaceOwner: () => { currentOwner = {}; }, signal: () => options.signal };
}

test('article runtime has no eager secret or network and checks only an explicit current row without journal dependencies', async () => {
  const sample = fixture();
  assert.deepEqual(sample.calls, []);
  assert.equal(sample.runtime.select({ id: 41 }), false);
  assert.equal((await sample.runtime.checkSelected()).status, 'selection-required');
  assert.deepEqual(sample.calls, []);
  await sample.runtime.listPage();
  const row = sample.runtime.snapshot().items[0];
  assert.equal(sample.runtime.select({ ...row }), false);
  assert.equal(sample.runtime.select(row), true);
  assert.equal(sample.calls.some(call => call[0] === 'changes'), false);
  await sample.runtime.checkSelected();
  assert.equal(sample.runtime.snapshot().status, 'checked');
  assert.deepEqual(sample.calls.filter(call => ['changes', 'work'].includes(call[0])),
    [['changes', 41], ['work', 41]]);
  assert.equal(sample.runtime.snapshot().result.baseline, 'required');
  assert.equal(sample.runtime.snapshot().result.writeAuthorized, false);
  assert.doesNotMatch(JSON.stringify(sample.runtime.snapshot()), /PRIVATE_REMOTE_BODY|SYNTHETIC_SECRET/);
  assert.deepEqual(Object.keys(sample.runtime).sort(),
    ['checkSelected', 'dispose', 'invalidate', 'listPage', 'select', 'snapshot']);
});

test('article runtime paginates empty pages and retires old rows instead of inferring no articles', async () => {
  const { runtime, calls } = fixture();
  await runtime.listPage();
  const old = runtime.snapshot().items[0];
  await runtime.listPage(2);
  assert.equal(runtime.snapshot().items.length, 0);
  assert.equal(runtime.snapshot().totalPages, 2);
  assert.equal(runtime.select(old), false);
  assert.equal((await runtime.checkSelected()).status, 'selection-required');
  assert.deepEqual(calls.filter(call => call[0] === 'list'), [['list', 1, 20], ['list', 2, 20]]);
});

test('article runtime aborts old probes and rejects busy duplicate and late success after invalidation', async () => {
  const sample = fixture();
  const entered = deferred();
  const finish = deferred();
  sample.behavior.probe = () => { entered.resolve(); return finish.promise; };
  const pending = sample.runtime.listPage();
  await entered.promise;
  assert.equal((await sample.runtime.listPage()).status, 'busy');
  sample.runtime.invalidate();
  assert.equal(sample.signal().aborted, true);
  finish.resolve();
  assert.equal((await pending).status, 'stale');
  assert.equal(sample.runtime.snapshot().status, 'stale');
  assert.equal(sample.calls.some(call => call[0] === 'list'), false);
});

test('article runtime settings owner leaf note selection and disposal invalidate in-flight changes before work', async () => {
  for (const invalidate of [
    sample => { sample.settings.secretRef = 'replacement'; },
    sample => sample.replaceOwner(),
    sample => { sample.context.leaf = {}; },
    sample => { sample.context.file.path = 'renamed.md'; },
    sample => sample.runtime.select(sample.runtime.snapshot().items[1]),
    sample => sample.runtime.dispose(),
    sample => sample.runtime.invalidate(),
  ]) {
    const sample = fixture();
    await sample.runtime.listPage();
    sample.runtime.select(sample.runtime.snapshot().items[0]);
    const entered = deferred();
    const finish = deferred();
    sample.behavior.changes = () => { entered.resolve(); return finish.promise; };
    const pending = sample.runtime.checkSelected();
    await entered.promise;
    invalidate(sample);
    finish.resolve();
    assert.equal((await pending).status, 'stale');
    assert.equal(sample.calls.filter(call => call[0] === 'changes').length, 1);
    assert.equal(sample.calls.some(call => call[0] === 'work'), false);
    assert.equal(sample.runtime.snapshot().result, null);
  }
});

test('article runtime late work and rejected list cannot replace invalidated state or carry sensitive errors', async () => {
  for (const target of ['work', 'list']) {
    const sample = fixture();
    if (target === 'work') {
      await sample.runtime.listPage();
      sample.runtime.select(sample.runtime.snapshot().items[0]);
    }
    const entered = deferred();
    const finish = deferred();
    sample.behavior[target] = () => { entered.resolve(); return finish.promise; };
    const pending = target === 'work' ? sample.runtime.checkSelected() : sample.runtime.listPage();
    await entered.promise;
    sample.runtime.invalidate();
    if (target === 'work') finish.resolve();
    else finish.reject(new Error('SECRET_PRIVATE_BODY_STACK'));
    assert.equal((await pending).status, 'stale');
    assert.equal(sample.runtime.snapshot().result, null);
    assert.doesNotMatch(JSON.stringify(sample.runtime.snapshot()), /SECRET_PRIVATE_BODY_STACK/);
  }
});

test('article runtime preserves fixed error classes without retry or writes', async () => {
  for (const [error, expected] of [
    [{ code: 'ARTICLE_READ_CHANGED' }, 'changed-during-read'],
    [{ code: 'INVALID_RESPONSE' }, 'invalid-response'],
    [{ code: 'PAIRED_PROTOCOL_UNSUPPORTED' }, 'incompatible'],
    [{ status: 403 }, 'permission-denied'],
    [{ status: 404 }, 'not-found'],
    [{ message: 'SECRET_PRIVATE_BODY_STACK' }, 'failed'],
  ]) {
    const sample = fixture();
    await sample.runtime.listPage();
    sample.runtime.select(sample.runtime.snapshot().items[0]);
    sample.behavior.changes = () => { throw error; };
    assert.equal((await sample.runtime.checkSelected()).status, expected);
    assert.equal(sample.signal().aborted, true);
    assert.equal(sample.calls.filter(call => call[0] === 'changes').length, 1);
    assert.equal(sample.calls.some(call => call[0] === 'work'), false);
    assert.doesNotMatch(JSON.stringify(sample.runtime.snapshot()), /SECRET_PRIVATE_BODY_STACK/);
  }
});

test('article runtime refuses unavailable settings and identity changes without changing recovery state', async () => {
  const sample = fixture();
  sample.settings.secretRef = '';
  assert.equal((await sample.runtime.listPage()).status, 'settings-missing');
  assert.deepEqual(sample.calls, []);
  sample.settings.secretRef = 'synthetic-ref';
  await sample.runtime.listPage();
  sample.runtime.select(sample.runtime.snapshot().items[0]);
  sample.identity.ownerID++;
  assert.equal((await sample.runtime.checkSelected()).status, 'identity-changed');
  assert.equal(sample.calls.some(call => call[0] === 'changes'), false);
  sample.owner.closed = true;
  assert.equal((await sample.runtime.listPage()).status, 'unavailable');
});

test('article runtime copies injected trust and refuses site drift without widening ordinary settings', async () => {
  const certificate = Buffer.from('SYNTHETIC_CA');
  let observed;
  const sample = fixture({
    trustedCa: { siteUrl: 'https://synthetic.invalid', certificate },
    createClient: options => {
      observed = options;
      return { probe: async () => ({ site: { id: 'site' }, ownerID: 23 }),
        listPosts: async () => ({ page: 1, totalPages: 0, total: 0, items: [] }) };
    },
  });
  certificate.fill(0);
  await sample.runtime.listPage();
  assert.equal(observed.trustedCa.toString(), 'SYNTHETIC_CA');
  sample.settings.siteUrl = 'https://other.invalid';
  sample.runtime.invalidate();
  observed = null;
  assert.equal((await sample.runtime.listPage()).status, 'unavailable');
  assert.equal(observed, null);
});
