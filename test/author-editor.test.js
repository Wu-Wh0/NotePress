const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { test } = require('node:test');
const { setTimeout: pause } = require('node:timers/promises');

const source = fs.readFileSync(path.join(__dirname, '../wordpress/notepress/preview-viewer.js'), 'utf8');
const binding = { site: `np-home-sha256:${'b'.repeat(64)}`, actor: 54, post: 285 };
const base = `np-native-state-v1:sha256:${'a'.repeat(64)}`;
const digest = `np-content-v2:sha256:${'c'.repeat(64)}`;
const requestHash = '8a6c7d78ad32d8ad0c3165c9596ecfa8e00665e0394a91d7b9ac6391cdbcb07c';
const operation = 'ui-000102030405060708090a0b0c0d0e0f';
const origin = 'https://example.test';
const slot = `notepress-author-v1:${origin}:${binding.site}:${binding.actor}:${binding.post}`;
const content = { title: 'Saved title', excerpt: 'Saved excerpt', markdown: 'Saved source', terms: [] };
const initial = () => ({
  schema: 'np-work-state-v1', ...binding, authority: { state: 'active', writer_epoch: 1, revision: 1 },
  work: { schema: 'np-work-version-v1', ...binding, operation_id: 'previous', writer_epoch: 1,
    revision: 1, base, content_digest: digest, content: structuredClone(content) },
  current: { fingerprint: base, snapshot: { native: { ID: binding.post, post_author: binding.actor,
    post_title: 'Public title', post_excerpt: 'Public excerpt', post_content: '<p>Public body</p>',
    post_status: 'draft', permalink: `${origin}/article/285` }, terms: [] } },
  comparison: 'matches', public_source: null, write_authorized: false,
});
const record = () => ({ schema: 'np-author-journal-v1', origin, ...binding, action: 'save-work',
  operation_id: operation, request_hash: requestHash });
const result = () => ({ schema: 'np-work-result-v1', action: 'save-work', ...binding,
  operation_id: operation, request_hash: requestHash, writer_epoch: 1, revision: 2, base, content_digest: digest });
const until = async (condition) => {
  const deadline = Date.now() + 3000;
  while (!condition() && Date.now() < deadline) await pause(2);
  assert(condition(), 'client did not reach the expected bounded state');
};
function deferred() {
  let resolve;
  return { promise: new Promise((done) => { resolve = done; }), resolve: (value) => resolve(value) };
}
function editor(options = {}) {
  const elements = new Map();
  const storage = options.storage ?? new Map();
  const events = new Map();
  const calls = [];
  const timers = new Map();
  let timerId = 0;
  let holding = false;
  let context;
  let current = initial();
  const element = (name) => {
    if (!elements.has(name)) elements.set(name, {
      value: '', checked: false, disabled: false, hidden: true, textContent: '', listeners: new Map(),
      addEventListener(type, callback) { this.listeners.set(type, callback); },
      setAttribute(name, value) { this[name] = value; },
      removeAttribute(name) { delete this[name]; },
    });
    return elements.get(name);
  };
  const into = (value) => vm.runInContext(`JSON.parse(${JSON.stringify(JSON.stringify(value))})`, context);
  const response = (value, ok = true) => ({ ok, json: async () => into(value) });
  const prepare = async (body) => ({
    schema: 'np-work-preparation-v1', request: { ...body, schema: 'np-work-request-v1', expected_content_digest: digest },
    request_hash: requestHash, write_authorized: false,
  });
  context = vm.createContext({
    document: { getElementById: (name) => element(name.replace(/^notepress-/, '')) },
    window: { addEventListener: (name, callback) => events.set(name, callback) },
    location: { origin }, notePressPreview: { ...binding, ...options.binding,
      rest: options.rest ?? `${origin}/wp-json/notepress/v1/`, nonce: 'TESTONLY-nonce' },
    navigator: { locks: options.noLocks ? undefined : { request: async (key, flags, callback) => {
      assert.equal(key, slot);
      assert.equal(flags.ifAvailable, true);
      if (options.lockBusy) return callback(null);
      assert.equal(holding, false);
      holding = true;
      try { return await callback({ name: key }); } finally { holding = false; }
    } } },
    localStorage: {
      getItem: (key) => storage.get(key) ?? null,
      setItem: (key, value) => { assert(holding, 'journal write escaped its lock'); storage.set(key, value); },
      removeItem: (key) => { assert(holding, 'journal clear escaped its lock'); storage.delete(key); },
    },
    TextEncoder, TextDecoder, URL, AbortController, Uint8Array,
    structuredClone: (value) => into(value),
    crypto: { subtle: crypto.webcrypto.subtle,
      getRandomValues: (buffer) => { buffer.set(Array.from({ length: buffer.length }, (_, index) => index)); return buffer; } },
    setTimeout: (callback, milliseconds) => { const id = ++timerId; timers.set(id, { callback, milliseconds }); return id; },
    clearTimeout: (id) => timers.delete(id),
    fetch: async (url, request) => {
      calls.push({ url, request });
      const parsed = new URL(url);
      const route = (parsed.searchParams.get('rest_route') ?? parsed.pathname).split('/').pop();
      if (route === 'work' && !request.method) return response(options.state ? await options.state(current) : current);
      if (route === 'prepare') return response(await (options.prepare ?? prepare)(JSON.parse(request.body), prepare));
      if (route === operation) return options.operation ? response(await options.operation()) :
        response({ code: 'notepress_pending' }, false);
      if (route === 'preview') {
        const input = JSON.parse(request.body);
        return response(await options.preview(input));
      }
      if (route === 'work' && request.method === 'PUT') {
        if (options.write) return options.write(JSON.parse(request.body), response);
        current.work = { ...current.work, operation_id: operation, revision: 2 };
        current.authority.revision = 2;
        return response(result());
      }
      throw new Error('unexpected route');
    },
  });
  vm.runInContext(source, context);
  return { element, storage, calls, events, timers, get current() { return current; },
    ready: () => until(() => element('author-markdown').value === 'Saved source' && !element('author-check').disabled),
    click: (name) => element(name).listeners.get('click')(),
    edit: (name, value) => { element(`author-${name}`).value = value; element(`author-${name}`).listeners.get('input')(); },
    confirm: () => { element('author-confirm').checked = true; element('author-confirm').listeners.get('change')(); },
  };
}
const targets = (client) => client.calls.filter(({ url, request }) =>
  request.method && !url.endsWith('/prepare') && !url.endsWith('/preview'));

test('query-style core REST recovery keeps request hash outside the route', async () => {
  const client = editor({ rest: `${origin}/index.php?rest_route=/notepress/v1/`, operation: async () => result() });
  await client.ready();
  await client.click('author-save');
  assert.equal(client.storage.get(slot), undefined);
  const lookup = client.calls.find(({ url }) => url.includes('/operations/'));
  const parsed = new URL(lookup.url);
  assert.equal(parsed.searchParams.get('request_hash'), requestHash);
  assert.equal(parsed.searchParams.get('rest_route'), `/notepress/v1/posts/${binding.post}/operations/${operation}`);
});

test('bound terminal noncommit proof settles only its original journal and preserves input', async () => {
  const refusal = { schema: 'np-operation-refusal-v1', outcome: 'not-committed',
    action: 'save-work', ...binding, operation_id: operation, request_hash: requestHash,
    reason: 'base_conflict' };
  const client = editor({
    write: async (_, response) => response({ code: 'notepress_internal_base_conflict' }, false),
    operation: async () => refusal,
  });
  await client.ready();
  await client.click('author-save');
  assert.equal(targets(client).length, 1);
  assert.equal(client.storage.get(slot), undefined);
  assert.equal(client.element('author-markdown').value, 'Saved source');
  assert.match(client.element('preview-status').textContent, /未提交/);
});

test('malformed or differently bound negative results cannot clear the original journal', async () => {
  const original = { schema: 'np-operation-refusal-v1', outcome: 'not-committed',
    action: 'save-work', ...binding, operation_id: operation, request_hash: requestHash, reason: 'base_conflict' };
  for (const change of [{ outcome: 'unknown' }, { action: 'adopt-work' }, { actor: 99 },
    { request_hash: 'd'.repeat(64) }, { reason: 'unsafe\n' }, { extra: true }]) {
    const client = editor({
      write: async (_, response) => response({ code: 'TESTONLY-conflict' }, false),
      operation: async () => ({ ...original, ...change }),
    });
    await client.ready();
    await client.click('author-save');
    assert.deepEqual(JSON.parse(client.storage.get(slot)), record());
    assert.equal(client.element('author-markdown').value, 'Saved source');
    assert.equal(targets(client).length, 1);
  }
});

test('author check preserves typed input and remote differences require fresh confirmation', async () => {
  const client = editor();
  await client.ready();
  assert.equal(client.calls.length, 1);
  client.edit('markdown', 'Local input');
  client.current.work.content.markdown = 'New server input';
  client.current.work.revision = 2;
  client.current.authority.revision = 2;
  await client.click('author-check');
  assert.equal(client.element('author-markdown').value, 'Local input');
  assert.match(client.element('comparison-work').textContent, /New server input/);
  await client.click('author-save');
  assert.equal(client.calls.length, 2);
  client.confirm();
  client.edit('title', 'New local title');
  await client.click('author-save');
  assert.equal(client.calls.length, 2);
  assert.equal(targets(client).length, 0);
});

test('unsafe article and actor numbers refuse before even reading another object', () => {
  for (const key of ['post', 'actor']) {
    const client = editor({ binding: { [key]: Number.MAX_SAFE_INTEGER + 1 } });
    assert.equal(client.calls.length, 0);
    assert.match(client.element('preview-status').textContent, /已停止读取和写入/);
  }
});

test('explicit server load retains the replaced page input and restores its old checkpoint', async () => {
  const client = editor();
  await client.ready();
  client.edit('markdown', 'Unsaved page input');
  client.current.work.content.markdown = 'Remote revision';
  client.current.work.revision = 2;
  client.current.authority.revision = 2;
  await client.click('author-check');
  await client.click('author-load');
  assert.equal(client.element('author-markdown').value, 'Remote revision');
  assert.match(client.element('local-previous').textContent, /Unsaved page input/);
  client.click('author-restore');
  assert.equal(client.element('author-markdown').value, 'Unsaved page input');
  await client.click('author-save');
  assert.equal(targets(client).length, 0);
  assert(!client.calls.some(({ url }) => url.endsWith('/prepare')));
});

test('changed preparation fields or original request hash refuse before journal and write', async () => {
  for (const changed of ['input', 'hash']) {
    const client = editor({ prepare: async (body, normal) => {
      const prepared = await normal(body);
      if (changed === 'input') prepared.request.content.title = 'Server substitution';
      else prepared.request_hash = '0'.repeat(64);
      return prepared;
    } });
    await client.ready();
    await client.click('author-save');
    assert.equal(targets(client).length, 0);
    assert.equal(client.storage.size, 0);
    assert.match(client.element('preview-status').textContent, /准备结果改变/);
  }
});

test('PHP request-hash golden vector is journaled under lock before the exact complete write', async () => {
  const client = editor({ operation: async () => result(), write: async (body, response) => {
    const pending = JSON.parse(client.storage.get(slot));
    assert.equal(pending.request_hash, requestHash);
    assert.equal(pending.operation_id, operation);
    assert.deepEqual(body.content, { ...content, terms: { category: [], post_tag: [] } });
    assert.equal(body.base, base);
    assert.equal(body.expected_epoch, 1);
    assert.equal(body.expected_revision, 1);
    assert.equal(body.expected_content_digest, digest);
    assert(!JSON.stringify(pending).includes('Saved source'));
    assert(!JSON.stringify(pending).includes('TESTONLY-nonce'));
    client.current.work.operation_id = operation;
    client.current.work.revision = 2;
    client.current.authority.revision = 2;
    return response(result());
  } });
  await client.ready();
  await client.click('author-save');
  assert.equal(targets(client).length, 1);
  assert.equal(client.storage.size, 0);
  assert.match(client.element('preview-status').textContent, /原操作已准确确认/);
});

test('typing while preparation is pending rejects the old prepared intent', async () => {
  const gate = deferred();
  const client = editor({ prepare: async (body, normal) => { await gate.promise; return normal(body); } });
  await client.ready();
  const saving = client.click('author-save');
  await until(() => client.calls.some(({ url }) => url.endsWith('/prepare')));
  client.edit('markdown', 'Edited during preparation');
  gate.resolve();
  await saving;
  assert.equal(targets(client).length, 0);
  assert.equal(client.storage.size, 0);
  assert.match(client.element('preview-status').textContent, /确认期间内容或版本已变化/);
});

test('missing lock capability and busy article lock both refuse a valid prepared mutation', async () => {
  for (const options of [{ noLocks: true }, { lockBusy: true }]) {
    const client = editor(options);
    await client.ready();
    await client.click('author-save');
    assert.equal(targets(client).length, 0);
    assert.equal(client.storage.size, 0);
  }
});

test('unread response retains metadata-only journal and reload reads only the original operation', async () => {
  const client = editor({ write: async () => { throw new Error('TESTONLY unread response'); } });
  await client.ready();
  await client.click('author-save');
  assert.equal(targets(client).length, 1);
  assert.deepEqual(JSON.parse(client.storage.get(slot)), record());
  const restarted = editor({ storage: client.storage });
  await restarted.ready();
  assert.equal(targets(restarted).length, 0);
  assert.equal(restarted.element('author-save').disabled, true);
  assert.equal(restarted.element('author-retry').disabled, true);
  assert(restarted.calls.some(({ url }) => url.endsWith(`/operations/${operation}?request_hash=${requestHash}`)));
  assert.deepEqual(JSON.parse(restarted.storage.get(slot)), record());
});

test('historical recovery clears only its bound locked journal and preserves new typing', async () => {
  const gate = deferred();
  const storage = new Map([[slot, JSON.stringify(record())]]);
  const client = editor({ storage, operation: async () => gate.promise });
  await until(() => client.calls.some(({ url }) => url.includes('/operations/')));
  client.edit('markdown', 'Typed while recovering');
  client.current.work.operation_id = 'newer';
  client.current.work.revision = 3;
  client.current.authority.revision = 3;
  client.current.work.content.markdown = 'Newer accepted work';
  gate.resolve(result());
  await until(() => !client.element('author-check').disabled);
  assert.equal(client.element('author-markdown').value, 'Typed while recovering');
  assert.equal(storage.size, 0);
  assert.match(client.element('comparison-work').textContent, /Newer accepted work/);
  assert.match(client.element('preview-status').textContent, /服务器已有其他变化/);
  assert.equal(client.element('public-link').hidden, true);
});

test('old preview response cannot authorize publication after typing', async () => {
  const gate = deferred();
  const client = editor({ preview: async (request) => {
    await gate.promise;
    return { schema: 'np-http-preview-v1', document_version: 'np-preview-document-v1',
      document: '<!doctype html><p>Saved source</p>', write_authorized: false,
      preview: { write_authorized: false, receipt: 'TESTONLY', claims: {
        ...request, expires_at: Math.floor(Date.now() / 1000) + 300,
      } } };
  } });
  await client.ready();
  const previewing = client.click('preview-check');
  await until(() => client.calls.some(({ url }) => url.endsWith('/preview')));
  client.edit('markdown', 'New input while previewing');
  gate.resolve();
  await previewing;
  assert.equal(client.element('preview-frame').hidden, true);
  assert.equal(client.element('author-publish').disabled, true);
  assert.equal(targets(client).length, 0);
});

test('corrupt journal and cross-tab notification cannot clear pending data or retain old eligibility', async () => {
  const corrupt = new Map([[slot, '{"schema":"wrong","markdown":"TESTONLY old input"}']]);
  const client = editor({ storage: corrupt });
  await client.ready();
  assert.equal(client.element('author-save').disabled, true);
  assert.equal(client.storage.get(slot), corrupt.get(slot));
  const healthy = editor();
  await healthy.ready();
  healthy.edit('markdown', 'Current local input');
  healthy.storage.set(slot, JSON.stringify(record()));
  healthy.events.get('storage')({ key: slot });
  assert.equal(healthy.element('author-save').disabled, true);
  assert.equal(healthy.element('author-markdown').value, 'Current local input');
  assert.equal(healthy.element('preview-frame').hidden, true);
  assert.deepEqual(JSON.parse(healthy.storage.get(slot)), record());
});
