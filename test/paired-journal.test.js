'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const { test } = require('node:test');
const { createPairedJournal, pairedJournalDigest } = require('../src/paired-journal');

const SITE = 'np-home-sha256:' + 'a'.repeat(64);
const HASH = 'b'.repeat(64);
const INTENT = { action: 'save-work', post: 12, operation_id: 'original-operation',
  request_hash: HASH, note_id: 'c'.repeat(64), local_representation_hash: 'd'.repeat(64) };

function lockManager() {
  const active = new Set();
  return {
    async request(name, options, callback) {
      if (active.has(name)) return callback(null);
      active.add(name);
      try { return await callback({ name }); }
      finally { active.delete(name); }
    },
  };
}

async function fixture(testContext) {
  const root = await fs.mkdtemp(path.join(process.env.TMPDIR || require('node:os').tmpdir(), 'paired-journal-'));
  testContext.after(() => fs.rm(root, { recursive: true, force: true }));
  const directory = path.join(root, 'journal');
  const locks = lockManager();
  const queries = [];
  let response = { schema: 'np-work-result-v1', action: 'save-work', site: SITE, actor: 7,
    post: 12, operation_id: INTENT.operation_id, request_hash: HASH, content: 'not persisted' };
  const client = {
    probe: async () => ({ site: { id: SITE }, ownerID: 7 }),
    getOperation: async (...args) => { queries.push(args); return response; },
    getCreationResult: async (...args) => { queries.push(args); return response; },
  };
  const create = overrides => createPairedJournal({ directory, site: SITE, actor: 7, client, locks, ...overrides });
  return { root, directory, locks, client, queries, create, response: value => { response = value; } };
}

test('paired intent survives cold stores, exact original readback and explicit digest acknowledgement', async testContext => {
  const scenario = await fixture(testContext);
  const legacyPath = path.join(scenario.root, 'legacy.json');
  await fs.writeFile(legacyPath, '{"stage":"completed","remoteHash":"legacy"}');
  const priorLegacy = await fs.readFile(legacyPath);
  const first = scenario.create();
  assert.equal((await first.load()).slot, null);
  let dispatchObserved = false;
  await first.withLock(async lease => {
    await lease.reserve(INTENT);
    assert.deepEqual((await scenario.create().load()).slot.intent, INTENT);
    dispatchObserved = true;
    throw new Error('SIMULATED lost write acknowledgement');
  }).catch(error => assert.match(error.message, /lost write/u));
  assert.equal(dispatchObserved, true);
  await assert.rejects(scenario.create().withLock(lease => lease.reserve({ ...INTENT, operation_id: 'replacement' })),
    { code: 'PAIRED_OPERATION_UNRESOLVED' });
  await assert.rejects(scenario.create().withLock(lease => lease.acknowledge(HASH)), { code: 'PAIRED_CONFIRMATION_STALE' });
  const recovered = await scenario.create().withLock(lease => lease.recover());
  assert.deepEqual(scenario.queries, [[12, INTENT.operation_id, HASH]]);
  assert.equal(recovered.result.content, 'not persisted');
  assert.equal(recovered.record.slot.state, 'confirmed');
  assert.equal(recovered.record.slot.receipt.result_hash,
    crypto.createHash('sha256').update(JSON.stringify(recovered.result)).digest('hex'));
  const file = path.join(scenario.directory, (await fs.readdir(scenario.directory))[0]);
  assert.equal((await fs.readFile(file, 'utf8')).includes('not persisted'), false);
  const digest = pairedJournalDigest(recovered.record);
  await assert.rejects(scenario.create().withLock(lease => lease.acknowledge(HASH)), { code: 'PAIRED_CONFIRMATION_STALE' });
  const same = await scenario.create().withLock(lease => lease.recover());
  assert.equal(pairedJournalDigest(same.record), digest);
  await scenario.create().withLock(lease => lease.acknowledge(digest));
  assert.equal((await first.load()).slot, null);
  await assert.rejects(first.withLock(lease => lease.acknowledge(digest)));
  await first.withLock(lease => lease.reserve({ ...INTENT, operation_id: 'new-author-intent' }));
  assert.deepEqual(await fs.readFile(legacyPath), priorLegacy);
});

test('creation, refusal and original-upload abandonment retain distinct typed terminal results', async testContext => {
  const scenario = await fixture(testContext);
  const cases = [
    ['create-draft', 0, 'np-draft-result-v1', 'create-draft', 55, 'committed', {}],
    ['create-draft', 0, 'np-operation-refusal-v1', 'create-draft', 0, 'not-committed', { outcome: 'not-committed' }],
    ['release-work', 12, 'np-operation-refusal-v1', 'release-work', 12, 'not-committed', { outcome: 'not-committed' }],
    ['upload-image', 12, 'np-media-abandoned-result-v1', 'abandon-upload', 12, 'abandoned',
      { attachment: null, files_may_remain: true }],
  ];
  for (const [action, post, schema, resultAction, resultPost, outcome, fields] of cases) {
    const intent = { ...INTENT, action, post };
    scenario.response({ schema, action: resultAction, post: resultPost, site: SITE, actor: 7,
      operation_id: intent.operation_id, request_hash: HASH, ...fields });
    await scenario.create().withLock(lease => lease.reserve(intent));
    const { record } = await scenario.create().withLock(lease => lease.recover());
    assert.equal(record.slot.intent.post, post);
    assert.deepEqual(record.slot.receipt, { schema, post: resultPost, outcome,
      result_hash: record.slot.receipt.result_hash });
    assert.match(record.slot.receipt.result_hash, /^[a-f0-9]{64}$/u);
    assert.deepEqual(scenario.queries.at(-1), post === 0 ? [intent.operation_id, HASH] : [post, intent.operation_id, HASH]);
    await scenario.create().withLock(lease => lease.acknowledge(pairedJournalDigest(record)));
  }
});

test('missing or mismatched original results and changed identity keep exact pending bytes', async testContext => {
  const scenario = await fixture(testContext);
  const store = scenario.create();
  await store.withLock(lease => lease.reserve(INTENT));
  const before = await store.load();
  const base = { schema: 'np-work-result-v1', action: 'save-work', site: SITE, actor: 7,
    post: 12, operation_id: INTENT.operation_id, request_hash: HASH };
  for (const wrong of [null, { ...base, actor: '7' }, { ...base, post: '12' },
    { ...base, site: SITE + '0' }, { ...base, operation_id: 1 }, { ...base, request_hash: '0'.repeat(64) },
    { ...base, action: 'adopt-work' }, { ...base, schema: 'np-owner-result-v1' }]) {
    scenario.response(wrong);
    await assert.rejects(store.withLock(lease => lease.recover()), { code: 'PAIRED_JOURNAL_RESULT' });
    assert.deepEqual(await store.load(), before);
  }
  scenario.client.probe = async () => ({ site: { id: SITE }, ownerID: 8 });
  await assert.rejects(store.withLock(lease => lease.recover()), { code: 'PAIRED_JOURNAL_IDENTITY' });
  assert.deepEqual(await store.load(), before);
  scenario.client.probe = async () => ({ site: { id: SITE }, ownerID: 7 });
  scenario.client.getOperation = async () => { throw new Error('SIMULATED missing/timeout'); };
  await assert.rejects(store.withLock(lease => lease.recover()), /missing\/timeout/u);
  assert.deepEqual(await store.load(), before);
});

test('independent callers contend and leaked leases cannot mutate after release', async testContext => {
  const scenario = await fixture(testContext);
  let release;
  let acquired;
  const barrier = new Promise(resolve => { acquired = resolve; });
  const wait = new Promise(resolve => { release = resolve; });
  let expired;
  const owner = scenario.create().withLock(async lease => {
    expired = lease;
    await lease.reserve(INTENT);
    acquired();
    await wait;
  });
  await barrier;
  await assert.rejects(scenario.create().withLock(lease => lease.reserve(INTENT)), { code: 'PAIRED_JOURNAL_BUSY' });
  release();
  await owner;
  assert.throws(() => expired.reserve(INTENT), { code: 'PAIRED_LEASE_EXPIRED' });
  assert.throws(() => expired.recover(), { code: 'PAIRED_LEASE_EXPIRED' });
  assert.throws(() => expired.acknowledge(HASH), { code: 'PAIRED_LEASE_EXPIRED' });
  assert.equal((await scenario.create().load()).slot.state, 'pending');
});

test('unawaited lease writes serialize and drain before Web Lock release even after callback failure', async testContext => {
  const scenario = await fixture(testContext);
  let writing;
  let release;
  const entered = new Promise(resolve => { writing = resolve; });
  const barrier = new Promise(resolve => { release = resolve; });
  const rename = fs.rename;
  fs.rename = async (...args) => { writing(); await barrier; return rename(...args); };
  let queued;
  const owner = scenario.create().withLock(lease => {
    lease.reserve(INTENT);
    queued = lease.reserve({ ...INTENT, operation_id: 'second-racing-write' });
    throw new Error('SIMULATED callback error');
  });
  const ownerChecked = assert.rejects(owner, /callback error/u);
  const queuedChecked = new Promise(resolve => setImmediate(resolve)).then(async () => {
    await entered;
    await assert.rejects(scenario.create().withLock(() => {}), { code: 'PAIRED_JOURNAL_BUSY' });
    release();
    await assert.rejects(queued, { code: 'PAIRED_OPERATION_UNRESOLVED' });
  });
  try { await Promise.all([ownerChecked, queuedChecked]); }
  finally { fs.rename = rename; release(); }
  assert.equal((await scenario.create().load()).slot.intent.operation_id, INTENT.operation_id);
  await scenario.create().withLock(async lease => assert.equal((await lease.load()).slot.state, 'pending'));
  await assert.rejects(scenario.create().withLock(lease => { lease.reserve(INTENT); }),
    { code: 'PAIRED_OPERATION_UNRESOLVED' });
  const differentActor = scenario.create({ actor: 9 });
  await differentActor.withLock(lease => { lease.reserve(INTENT); });
  assert.equal((await differentActor.load()).slot.state, 'pending');
});

test('write failure preserves prior intent, unsafe and corrupt journals refuse without rewriting', async testContext => {
  const scenario = await fixture(testContext);
  const store = scenario.create();
  await store.withLock(lease => lease.reserve(INTENT));
  const before = await store.load();
  const rename = fs.rename;
  fs.rename = async () => { throw new Error('SIMULATED rename failure'); };
  try { await assert.rejects(store.withLock(lease => lease.recover()), /rename failure/u); }
  finally { fs.rename = rename; }
  assert.deepEqual(await store.load(), before);
  const open = fs.open;
  fs.open = async (...args) => {
    const handle = await open(...args);
    if (args[1] === 'wx') handle.writeFile = async () => { throw new Error('SIMULATED write failure'); };
    return handle;
  };
  try { await assert.rejects(store.withLock(lease => lease.recover()), /write failure/u); }
  finally { fs.open = open; }
  assert.deepEqual(await store.load(), before);
  const file = path.join(scenario.directory, (await fs.readdir(scenario.directory))[0]);
  for (const bytes of ['{bad', JSON.stringify({ ...before, actor: 8 }),
    JSON.stringify({ ...before, schema: 2 }), 'x'.repeat(256 * 1024 + 1)]) {
    await fs.writeFile(file, bytes);
    await assert.rejects(store.load());
    await assert.rejects(store.withLock(lease => lease.reserve(INTENT)));
    assert.equal(await fs.readFile(file, 'utf8'), bytes);
  }
  const linked = path.join(scenario.root, 'linked');
  await fs.symlink(scenario.directory, linked, process.platform === 'win32' ? 'junction' : 'dir');
  await assert.rejects(scenario.create({ directory: linked }).load(), { code: 'UNSAFE_DIRECTORY' });
  await fs.writeFile(file, JSON.stringify(before));
  await fs.unlink(file);
  await fs.mkdir(file);
  await assert.rejects(store.load(), { code: 'UNSAFE_JOURNAL_FILE' });
});

test('invalid metadata, secret-bearing fields and absent Web Locks cannot create a paired intent', async testContext => {
  const scenario = await fixture(testContext);
  const missingLocks = scenario.create({ locks: undefined });
  assert.equal((await missingLocks.load()).slot, null);
  await assert.rejects(missingLocks.withLock(() => {}), { code: 'PAIRED_LOCK_UNAVAILABLE' });
  await assert.rejects(fs.stat(scenario.directory), { code: 'ENOENT' });
  for (const wrong of [{ ...INTENT, markdown: 'private' }, { ...INTENT, authorization: 'private' },
    { ...INTENT, note_id: 'Vault/private.md' }, { ...INTENT, operation_id: 1 },
    { ...INTENT, post: '12' }, { ...INTENT, action: '__proto__' },
    { ...INTENT, local_representation_hash: null }]) {
    await assert.rejects(scenario.create().withLock(lease => lease.reserve(wrong)));
    assert.equal((await scenario.create().load()).slot, null);
  }
  await scenario.create().withLock(lease => lease.reserve(INTENT));
  assert.equal((await scenario.create({ actor: 8 }).load()).slot, null);
  const otherSite = 'np-home-sha256:' + crypto.randomBytes(32).toString('hex');
  assert.equal((await scenario.create({ site: otherSite }).load()).slot, null);
});

test('non-string action keys refuse before a typed intent can be persisted', async testContext => {
  const scenario = await fixture(testContext);
  for (const action of [['save-work'], new String('save-work')]) {
    await assert.rejects(scenario.create().withLock(lease => lease.reserve({ ...INTENT, action })),
      { code: 'PAIRED_JOURNAL_INVALID' });
    assert.equal((await scenario.create().load()).slot, null);
    assert.deepEqual(await fs.readdir(scenario.directory), []);
  }
});
