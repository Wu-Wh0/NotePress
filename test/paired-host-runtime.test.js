'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { createPairedHostRuntime } = require('../src/paired-host-runtime');
const { createPairedJournal } = require('../src/paired-journal');

const SITE = 'np-home-sha256:' + 'a'.repeat(64);
const INTENT = { action: 'save-work', post: 41, operation_id: 'SIMULATED-original',
  request_hash: 'b'.repeat(64), note_id: 'c'.repeat(64), local_representation_hash: 'd'.repeat(64) };

function deferred() {
  let resolve;
  const promise = new Promise(accept => { resolve = accept; });
  return { promise, resolve };
}

async function fixture(context, overrides = {}) {
  const root = await fs.mkdtemp(path.join(process.env.WORDPRESS_TEST_SCRATCH || os.tmpdir(), 'paired-host-'));
  context.after(() => fs.rm(root, { recursive: true, force: true }));
  const directory = path.join(root, 'journal');
  const calls = [];
  let held = false;
  const locks = {
    async request(name, options, callback) {
      assert.equal(this, locks);
      calls.push(['lock', name, options]);
      if (held) return callback(null);
      held = true;
      try { return await callback({ name }); }
      finally { held = false; }
    },
  };
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' }, navigator: { locks } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const state = { settings: { siteUrl: 'https://synthetic.invalid', username: 'test-author', secretRef: 'test-ref' } };
  const response = { schema: 'np-work-result-v1', action: INTENT.action, site: SITE, actor: 7,
    post: INTENT.post, operation_id: INTENT.operation_id, request_hash: INTENT.request_hash,
    content: 'SIMULATED-BODY-NEVER-RETURN-OR-PERSIST' };
  const client = {
    async probe() { calls.push(['probe']); return { site: { id: SITE }, ownerID: 7 }; },
    async getOperation(...args) { calls.push(['get', ...args]); return response; },
    async getCreationResult() { throw new Error('wrong creation route'); },
  };
  let clientOptions;
  const runtime = createPairedHostRuntime({
    ownerWindow: owner, isOwnerCurrent: observed => observed === owner,
    getSettings: () => state.settings, getSecret: () => 'SIMULATED-SECRET',
    getDirectory: async () => directory,
    createClient: options => { clientOptions = options; return client; },
    ...overrides,
  });
  const store = () => createPairedJournal({ directory, site: SITE, actor: 7, locks, client });
  const bytes = async () => {
    const entries = await fs.readdir(directory);
    assert.equal(entries.length, 1);
    return fs.readFile(path.join(directory, entries[0]));
  };
  return { root, directory, calls, owner, locks, state, response, client, runtime, store, bytes,
    clientOptions: () => clientOptions };
}

test('explicit host recovery uses the owner lock receiver and durable original slot without returning content or acknowledging', async context => {
  const scenario = await fixture(context);
  assert.deepEqual(scenario.calls, []);
  assert.equal(await fs.stat(scenario.directory).catch(error => error.code), 'ENOENT');
  assert.deepEqual(Object.keys(scenario.runtime).sort(), ['dispose', 'invalidate', 'recover', 'testConnection']);
  await scenario.store().withLock(lease => lease.reserve(INTENT));
  const pendingBytes = await scenario.bytes();
  scenario.calls.length = 0;
  assert.deepEqual(await scenario.runtime.recover(), { status: 'confirmed' });
  assert.deepEqual(scenario.calls.filter(call => call[0] === 'get'), [
    ['get', INTENT.post, INTENT.operation_id, INTENT.request_hash],
  ]);
  assert.equal(scenario.calls.filter(call => call[0] === 'lock').length, 1);
  const record = await scenario.store().load();
  assert.equal(record.generation, 2);
  assert.equal(record.slot.state, 'confirmed');
  assert.deepEqual(record.slot.intent, INTENT);
  assert.notDeepEqual(await scenario.bytes(), pendingBytes);
  assert.equal((await scenario.bytes()).includes(Buffer.from(scenario.response.content)), false);
  const confirmedBytes = await scenario.bytes();
  assert.deepEqual(await scenario.runtime.recover(), { status: 'confirmed' });
  assert.deepEqual(await scenario.bytes(), confirmedBytes);
  assert.deepEqual(await fs.readdir(scenario.root), ['journal']);
});

test('empty and connection checks are explicit reads and never create a journal', async context => {
  const scenario = await fixture(context);
  assert.deepEqual(await scenario.runtime.testConnection(), { status: 'connected' });
  assert.deepEqual(await scenario.runtime.recover(), { status: 'empty' });
  assert.deepEqual(scenario.calls, [['probe'], ['probe']]);
  assert.equal(await fs.stat(scenario.directory).catch(error => error.code), 'ENOENT');
});

test('another journal holder produces host BUSY without an original GET or pending-byte change', async context => {
  const scenario = await fixture(context);
  const acquired = deferred();
  const release = deferred();
  const holding = scenario.store().withLock(async lease => {
    await lease.reserve(INTENT);
    acquired.resolve();
    await release.promise;
  });
  await acquired.promise;
  const before = await scenario.bytes();
  try {
    assert.deepEqual(await scenario.runtime.recover(), { status: 'busy' });
    assert.equal(scenario.calls.some(call => call[0] === 'get'), false);
    assert.deepEqual(await scenario.bytes(), before);
  } finally {
    release.resolve();
    await holding;
  }
});

test('unavailable owner missing locks settings secret and unsafe storage refuse before network', async context => {
  for (const mode of ['closed', 'realm', 'popout', 'locks', 'settings', 'secret', 'storage']) {
    const scenario = await fixture(context, mode === 'secret' ? { getSecret: () => null } :
      mode === 'storage' ? { getDirectory: async () => null } : {});
    if (mode === 'closed') scenario.owner.closed = true;
    if (mode === 'realm') scenario.owner.document.defaultView = {};
    if (mode === 'popout') scenario.owner.location.href = 'about:blank';
    if (mode === 'locks') scenario.owner.navigator.locks.request = null;
    if (mode === 'settings') scenario.state.settings.secretRef = '';
    const expected = { closed: 'unavailable', realm: 'unavailable', popout: 'unavailable',
      locks: 'lock-unavailable', settings: 'settings-missing', secret: 'secret-missing', storage: 'storage-unavailable' };
    assert.deepEqual(await scenario.runtime.recover(), { status: expected[mode] }, mode);
    assert.deepEqual(scenario.calls, [], mode);
    assert.equal(await fs.stat(scenario.directory).catch(error => error.code), 'ENOENT');
  }
});

test('permission protocol identity and original-result failures preserve exact pending bytes', async context => {
  for (const mode of ['permission', 'protocol', 'identity', 'result', 'network']) {
    const scenario = await fixture(context);
    await scenario.store().withLock(lease => lease.reserve(INTENT));
    const before = await scenario.bytes();
    if (mode === 'permission' || mode === 'protocol') scenario.client.probe = async () => {
      throw Object.assign(new Error('sensitive error text'), { code: mode === 'protocol' ? 'PAIRED_PROTOCOL_UNSUPPORTED' : 'MISSING_CAPABILITY' });
    };
    if (mode === 'identity') {
      let probes = 0;
      scenario.client.probe = async () => ({ site: { id: SITE }, ownerID: ++probes === 1 ? 7 : 8 });
    }
    if (mode === 'result') scenario.response.request_hash = 'f'.repeat(64);
    if (mode === 'network') scenario.client.getOperation = async () => { throw new Error(scenario.response.content); };
    const expected = mode === 'permission' ? 'permission-denied' : mode === 'protocol' ? 'incompatible' : 'unresolved';
    assert.deepEqual(await scenario.runtime.recover(), { status: expected }, mode);
    assert.deepEqual(await scenario.bytes(), before, mode);
  }
});

test('duplicate recovery refuses while selection settings secret reference owner or unload invalidates late identity', async context => {
  for (const change of ['selection', 'settings', 'secretRef', 'owner', 'unload']) {
    const scenario = await fixture(context);
    await scenario.store().withLock(lease => lease.reserve(INTENT));
    const before = await scenario.bytes();
    const entered = deferred();
    const gate = deferred();
    scenario.client.probe = async () => { entered.resolve(); await gate.promise; return { site: { id: SITE }, ownerID: 7 }; };
    scenario.calls.length = 0;
    const running = scenario.runtime.recover();
    await entered.promise;
    assert.deepEqual(await scenario.runtime.recover(), { status: 'busy' });
    if (change === 'selection') scenario.runtime.invalidate();
    if (change === 'settings') scenario.state.settings.siteUrl = 'https://changed.invalid';
    if (change === 'secretRef') scenario.state.settings.secretRef = 'another-ref';
    if (change === 'owner') scenario.owner.closed = true;
    if (change === 'unload') scenario.runtime.dispose();
    gate.resolve();
    assert.deepEqual(await running, { status: 'stale' }, change);
    assert.equal(scenario.clientOptions().signal.aborted, true);
    assert.deepEqual(scenario.calls, [], change);
    assert.deepEqual(await scenario.bytes(), before, change);
  }
});

test('invalidation during journal identity stops the original GET and late results cannot confirm', async context => {
  for (const stage of ['journal-probe', 'result']) {
    const scenario = await fixture(context);
    await scenario.store().withLock(lease => lease.reserve(INTENT));
    const before = await scenario.bytes();
    const entered = deferred();
    const gate = deferred();
    let probes = 0;
    scenario.client.probe = async () => {
      if (++probes === 2 && stage === 'journal-probe') { entered.resolve(); await gate.promise; }
      return { site: { id: SITE }, ownerID: 7 };
    };
    if (stage === 'result') scenario.client.getOperation = async (...args) => {
      scenario.calls.push(['get', ...args]); entered.resolve(); await gate.promise; return scenario.response;
    };
    scenario.calls.length = 0;
    const running = scenario.runtime.recover();
    await entered.promise;
    scenario.runtime.invalidate();
    gate.resolve();
    assert.deepEqual(await running, { status: 'stale' });
    assert.equal(scenario.calls.filter(call => call[0] === 'get').length, stage === 'result' ? 1 : 0);
    assert.deepEqual(await scenario.bytes(), before);
  }
});

test('test-only trust is copied and scoped to the exact configured site', async context => {
  const certificate = Buffer.from('SIMULATED-CA');
  const scenario = await fixture(context, { trustedCa: { siteUrl: 'https://synthetic.invalid', certificate } });
  certificate.fill(0);
  assert.deepEqual(await scenario.runtime.testConnection(), { status: 'connected' });
  assert.equal(scenario.clientOptions().trustedCa.toString(), 'SIMULATED-CA');
  scenario.state.settings.siteUrl = 'https://other.invalid';
  scenario.calls.length = 0;
  assert.deepEqual(await scenario.runtime.testConnection(), { status: 'unavailable' });
  assert.deepEqual(scenario.calls, []);
});

test('an already completed journal confirmation remains durable when the host becomes stale before returning', async context => {
  const entered = deferred();
  const gate = deferred();
  const scenario = await fixture(context, {
    createJournal: options => {
      const journal = createPairedJournal(options);
      return { load: journal.load, withLock: callback => journal.withLock(lease => callback({
        async recover() { await lease.recover(); entered.resolve(); await gate.promise; },
      })) };
    },
  });
  await scenario.store().withLock(lease => lease.reserve(INTENT));
  const running = scenario.runtime.recover();
  await entered.promise;
  scenario.runtime.dispose();
  gate.resolve();
  assert.deepEqual(await running, { status: 'stale' });
  const record = await scenario.store().load();
  assert.equal(record.slot.state, 'confirmed');
  assert.equal(record.generation, 2);
});
