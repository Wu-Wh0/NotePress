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
const draftHash = '53a19aa0ab04131295d1476e7b0ced1eb0e98e617ab099d4a559b1c315bf74f9';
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
const draftRecord = () => ({ ...record(), post: 0, action: 'create-draft', request_hash: draftHash });
const draftResult = () => ({
  schema: 'np-draft-result-v1', action: 'create-draft', site: binding.site, actor: binding.actor,
  post: 905, operation_id: operation, request_hash: draftHash, title: 'TESTONLY 新草稿',
  initial: { schema: 'np-native-state-v1', write_authorized: false,
    fingerprint: 'np-native-state-v1:sha256:0c3ee983a0a0d91623c875c77fa6fbbcc6575951571f9a542f06e56b73ea8285',
    snapshot: { schema: 'np-native-state-v1', domain: 'notepress-native-state', site: binding.site, post_id: 905,
      native: { ID: 905, post_author: binding.actor, post_type: 'post', post_status: 'draft',
        post_title: 'TESTONLY 新草稿', post_content: '', post_excerpt: '', post_parent: 0,
        post_password_present: false, post_content_filtered: '', featured_media: { exists: false, id: null } },
      media: [], terms: [] } },
  write_authorized: false,
});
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
  const activeBinding = { ...binding, ...options.binding };
  const activeSlot = `notepress-author-v1:${origin}:${activeBinding.site}:${activeBinding.actor}:${activeBinding.post}`;
  const elements = new Map();
  const storage = options.storage ?? new Map();
  const events = new Map();
  const calls = [];
  const timers = new Map();
  const navigations = [];
  let timerId = 0;
  let holding = false;
  let context;
  let current = initial();
  const element = (name) => {
    if (!elements.has(name)) elements.set(name, {
      value: '', checked: false, disabled: false, hidden: true, textContent: '', listeners: new Map(),
      open: false, focused: false,
      addEventListener(type, callback) { this.listeners.set(type, callback); },
      setAttribute(name, value) { this[name] = value; },
      removeAttribute(name) { delete this[name]; },
      showModal() { this.open = true; },
      close() { this.open = false; this.listeners.get('close')?.(); },
      getClientRects() { return this.hidden ? [] : [{}]; },
      focus() { this.focused = true; },
    });
    return elements.get(name);
  };
  const into = (value) => vm.runInContext(`JSON.parse(${JSON.stringify(JSON.stringify(value))})`, context);
  const response = (value, ok = true, status = ok ? 200 : 400) => ({ ok, status, json: async () => into(value) });
  const prepare = async (body) => ({
    schema: 'np-work-preparation-v1', request: { ...body, schema: 'np-work-request-v1', expected_content_digest: digest },
    request_hash: requestHash, write_authorized: false,
  });
  context = vm.createContext({
    document: { getElementById: (name) => element(name.replace(/^notepress-/, '')) },
    window: { addEventListener: (name, callback) => events.set(name, callback) },
    location: { origin, assign: (url) => navigations.push(url) }, notePressPreview: { ...activeBinding,
      editor: `${origin}/wp-admin/edit.php?page=notepress-preview`,
      rest: options.rest ?? `${origin}/wp-json/notepress/v1/`, nonce: 'TESTONLY-nonce',
      canUpload: options.canUpload !== false },
    navigator: { locks: options.noLocks ? undefined : { request: async (key, flags, callback) => {
      assert.equal(key, activeSlot);
      assert.equal(flags.ifAvailable, true);
      if (options.lockBusy) return callback(null);
      assert.equal(holding, false);
      holding = true;
      try { return await callback({ name: key }); } finally { holding = false; }
    } } },
    localStorage: {
      getItem: (key) => storage.get(key) ?? null,
      setItem: (key, value) => {
        assert(holding, 'journal write escaped its lock');
        if (options.storageFailWrite) throw new Error('TESTONLY quota');
        storage.set(key, value);
      },
      removeItem: (key) => {
        assert(holding, 'journal clear escaped its lock');
        if (options.storageFailClear?.()) throw new Error('TESTONLY clear failed');
        storage.delete(key);
      },
    },
    TextEncoder, TextDecoder, URL, AbortController, Uint8Array,
    btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
    structuredClone: (value) => into(value),
    crypto: { subtle: options.noCrypto ? undefined : (options.subtle ?? crypto.webcrypto.subtle),
      getRandomValues: (buffer) => { buffer.set(Array.from({ length: buffer.length }, (_, index) => index)); return buffer; } },
    setTimeout: (callback, milliseconds) => { const id = ++timerId; timers.set(id, { callback, milliseconds }); return id; },
    clearTimeout: (id) => timers.delete(id),
    fetch: async (url, request) => {
      calls.push({ url, request });
      const parsed = new URL(url);
      const route = (parsed.searchParams.get('rest_route') ?? parsed.pathname).split('/').pop();
      if (activeBinding.post === 0) {
        if (route === 'posts' && request.method === 'POST') {
          assert(holding, 'creation escaped its lock');
          assert.deepEqual(JSON.parse(storage.get(activeSlot)), draftRecord(), 'creation preceded durable identity');
          return options.create ? options.create(JSON.parse(request.body), response) : response(draftResult());
        }
        if (route === operation && !request.method) {
          return options.creationResult ? options.creationResult(response) : response(draftResult());
        }
        throw new Error('unexpected creation route');
      }
      if (route === 'work' && !request.method) return response(options.state ? await options.state(current) : current);
      if (['media', 'media-abandon'].includes(route)) {
        assert(holding, 'media escaped the selected article lock');
        assert.equal(JSON.parse(storage.get(activeSlot)).action, 'upload-image', 'media preceded durable identity');
        return (route === 'media' ? options.media : options.abandon)(JSON.parse(request.body), response);
      }
      if (route === 'prepare') return response(await (options.prepare ?? prepare)(JSON.parse(request.body), prepare));
      if (route === operation) return options.operation ? response(await options.operation()) :
        response({ code: 'notepress_pending' }, false);
      if (route === 'preview') {
        const input = JSON.parse(request.body);
        return options.previewResponse ? options.previewResponse(input, response) : response(await options.preview(input));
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
  return { element, storage, calls, events, timers, navigations, context, get current() { return current; },
    ready: () => until(() => element('author-markdown').value === 'Saved source' && !element('author-check').disabled),
    click: (name) => element(name).listeners.get('click')(),
    edit: (name, value) => { element(`author-${name}`).value = value; element(`author-${name}`).listeners.get('input')(); },
    confirm: () => { element('author-confirm').checked = true; element('author-confirm').listeners.get('change')(); },
  };
}
const targets = (client) => client.calls.filter(({ url, request }) =>
  request.method && !url.endsWith('/prepare') && !url.endsWith('/preview'));
const mediaHash = 'f1ef9fd73995ad0e15ae33caa462f842e4ac1c10ec597868dcf837c65992afe9';
const imageRecord = () => ({ ...record(), action: 'upload-image', request_hash: mediaHash });
const imageMetadata = () => ({
  schema: 'np-media-upload-request-v1', action: 'upload-image', ...binding, operation_id: operation,
  expected_epoch: 1, expected_revision: 1, base, mime: 'image/png', length: 3,
  sha256: 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
});
const canonicalMedia = (value) => {
  if (value === null || typeof value === 'boolean') return JSON.stringify(value);
  if (typeof value !== 'object') return JSON.stringify(String(value));
  if (Array.isArray(value)) return `[${value.map(canonicalMedia).join(',')}]`;
  return `{${Object.keys(value).sort().map((key) => `${JSON.stringify(key)}:${canonicalMedia(value[key])}`).join(',')}}`;
};
const imageResult = () => {
  const media = { id: 901, owner: binding.actor, mime: 'image/png' };
  return { schema: 'np-media-upload-result-v1', action: 'upload-image', ...binding,
    operation_id: operation, request_hash: mediaHash, request: imageMetadata(), attachment: 901,
    reference: 'notepress-media:901', media,
    media_digest: `np-media-upload-v1:sha256:${crypto.createHash('sha256').update(canonicalMedia(media)).digest('hex')}` };
};
const imageAbandoned = () => ({ schema: 'np-media-abandoned-result-v1', action: 'abandon-upload',
  ...binding, operation_id: operation, request_hash: mediaHash, attachment: null, files_may_remain: true });
const selectImage = (client, extra = {}) => {
  const file = { name: 'PRIVATE-filename.png', type: 'image/png', size: 3,
    arrayBuffer: async () => Uint8Array.from(Buffer.from('abc')).buffer, ...extra };
  client.element('author-image').files = [file];
  client.element('author-image').listeners.get('change')();
  return file;
};

test('image selection is read-only and PHP metadata hash precedes one upload and exact-result insertion', async () => {
  const client = editor({ media: async (body, response) => {
    assert.deepEqual(body, { ...imageMetadata(), bytes: 'YWJj' });
    assert.deepEqual(JSON.parse(client.storage.get(slot)), imageRecord());
    assert.equal(client.storage.get(slot).includes('PRIVATE'), false);
    assert.equal(client.storage.get(slot).includes('bytes'), false);
    return response({ schema: 'TESTONLY-ignore-upload-response' });
  }, operation: async () => imageResult() });
  await client.ready();
  selectImage(client);
  assert.equal(targets(client).length, 0);
  assert.equal(client.storage.has(slot), false);
  await client.click('author-upload');
  assert.equal(targets(client).length, 1);
  assert.match(targets(client)[0].url, /\/media$/);
  assert.equal(client.storage.has(slot), false);
  assert.equal(client.element('author-markdown').value, 'Saved source\n\n![](notepress-media:901)\n');
  assert.equal(client.element('author-publish').disabled, true);
  assert.match(client.element('preview-status').textContent, /尚未保存或发布/);
});

test('contributors, invalid files and changed permissions never read or journal an upload intent', async () => {
  for (const options of [{ canUpload: false }, { storageFailWrite: true }]) {
    const client = editor(options);
    await client.ready();
    let reads = 0;
    selectImage(client, { arrayBuffer: async () => { reads++; return Uint8Array.from([1, 2, 3]).buffer; } });
    if (options.canUpload === false) assert.equal(client.element('author-upload').disabled, true);
    await client.click('author-upload');
    assert.equal(reads, options.canUpload === false ? 0 : 1);
    assert.equal(targets(client).length, 0);
    assert.equal(client.storage.has(slot), false);
  }
  for (const extra of [{ size: 0 }, { size: 5242881 }, { type: 'image/gif' }]) {
    const client = editor();
    await client.ready();
    selectImage(client, { ...extra, arrayBuffer: () => { throw new Error('invalid file was read'); } });
    await client.click('author-upload');
    assert.equal(targets(client).length, 0);
    assert.equal(client.storage.has(slot), false);
  }
  const gate = deferred();
  const client = editor();
  await client.ready();
  let reading = false;
  selectImage(client, { arrayBuffer: async () => { reading = true; return gate.promise; } });
  const upload = client.click('author-upload');
  await until(() => reading);
  client.context.notePressPreview.canUpload = false;
  gate.resolve(Uint8Array.from([1, 2, 3]).buffer);
  await upload;
  assert.equal(targets(client).length, 0);
  assert.equal(client.storage.has(slot), false);
});

test('file reading cannot persist a stale image intent after typing, reselection or a competing record', async () => {
  for (const change of ['typing', 'file', 'record']) {
    const gate = deferred();
    const client = editor();
    await client.ready();
    let reading = false;
    selectImage(client, { arrayBuffer: async () => { reading = true; return gate.promise; } });
    const upload = client.click('author-upload');
    await until(() => reading);
    if (change === 'typing') client.edit('markdown', 'New typing');
    if (change === 'file') selectImage(client);
    if (change === 'record') client.storage.set(slot, JSON.stringify(record()));
    gate.resolve(Uint8Array.from(Buffer.from('abc')).buffer);
    await upload;
    assert.equal(targets(client).length, 0);
    assert.equal(client.storage.has(slot), change === 'record');
    if (change === 'record') assert.deepEqual(JSON.parse(client.storage.get(slot)), record());
  }
});

test('typing during image upload preserves text and requires explicit verified insertion', async () => {
  const gate = deferred();
  const client = editor({ media: async (_body, response) => { await gate.promise; return response(imageResult()); },
    operation: async () => imageResult() });
  await client.ready();
  selectImage(client);
  const upload = client.click('author-upload');
  await until(() => targets(client).length === 1);
  client.edit('markdown', 'Keep these later words');
  gate.resolve();
  await upload;
  assert.equal(client.element('author-markdown').value, 'Keep these later words');
  assert.deepEqual(JSON.parse(client.storage.get(slot)), imageRecord());
  assert.equal(client.element('author-insert').disabled, false);
  await client.click('author-insert');
  assert.equal(client.element('author-markdown').value, 'Keep these later words\n\n![](notepress-media:901)\n');
  assert.equal(client.storage.has(slot), false);
  assert.equal(targets(client).length, 1);
});

test('cold image recovery reads only original result until explicit insertion and does not duplicate its reference', async () => {
  const client = editor({ storage: new Map([[slot, JSON.stringify(imageRecord())]]),
    operation: async () => imageResult() });
  await client.ready();
  assert.equal(client.element('author-markdown').value, 'Saved source');
  assert.equal(client.element('author-save').disabled, true);
  assert.equal(client.element('author-image-recovery').hidden, false);
  assert.equal(client.element('author-retry').disabled, true);
  client.edit('markdown', 'Existing ![](notepress-media:901) text');
  await client.click('author-insert');
  assert.equal(client.element('author-markdown').value, 'Existing ![](notepress-media:901) text');
  assert.equal(client.storage.has(slot), false);
  assert.equal(targets(client).length, 0);
});

test('unread image response stays pending without resend and explicit ending clears only original confirmed fence', async () => {
  let ended = false;
  const client = editor({
    media: async () => { throw new Error('TESTONLY unread'); },
    operation: async () => { if (!ended) throw new Error('TESTONLY unknown'); return imageAbandoned(); },
    abandon: async (body, response) => {
      assert.deepEqual(body, { schema: 'np-media-abandon-request-v1', ...binding,
        operation_id: operation, request_hash: mediaHash });
      ended = true;
      return response({ schema: 'TESTONLY-ignore-ending-response' });
    },
  });
  await client.ready();
  selectImage(client);
  await client.click('author-upload');
  assert.deepEqual(JSON.parse(client.storage.get(slot)), imageRecord());
  assert.equal(client.element('author-retry').disabled, true);
  await client.click('author-retry');
  assert.equal(targets(client).length, 1);
  await client.click('author-abandon');
  assert.equal(targets(client).length, 2);
  assert.match(targets(client)[1].url, /\/media-abandon$/);
  assert.equal(client.storage.has(slot), false);
  assert.equal(client.element('author-markdown').value, 'Saved source');
  assert.equal(client.element('author-save').disabled, true);
  assert.match(client.element('preview-status').textContent, /文件可能残留/);
});

test('image lookup rejects changed result links, metadata, manifests and false abandonment without clearing', async () => {
  for (const change of [{ actor: 99 }, { reference: 'https://example.test/image' },
    { request_hash: 'd'.repeat(64) }, { attachment: 9007199254740992 },
    { request: { ...imageMetadata(), length: 4 } },
    { request: { ...imageMetadata(), expected_epoch: '1' } },
    { media: { ...imageResult().media, owner: 99 } },
    { media_digest: 'np-media-upload-v1:sha256:' + '0'.repeat(64) }, { extra: true },
    { ...imageAbandoned(), files_may_remain: false }]) {
    const client = editor({ storage: new Map([[slot, JSON.stringify(imageRecord())]]),
      operation: async () => change.schema === 'np-media-abandoned-result-v1' ? change : ({ ...imageResult(), ...change }) });
    await client.ready();
    assert.deepEqual(JSON.parse(client.storage.get(slot)), imageRecord());
    assert.equal(client.element('author-insert').disabled, true);
    assert.equal(client.element('author-markdown').value, 'Saved source');
    assert.equal(targets(client).length, 0);
  }
});

test('cross-tab change during original image lookup preserves the newer record and text', async () => {
  const gate = deferred();
  const client = editor({ media: async (_body, response) => response(imageResult()),
    operation: async () => { await gate.promise; return imageResult(); } });
  await client.ready();
  selectImage(client);
  const upload = client.click('author-upload');
  await until(() => client.calls.some(({ url }) => url.includes('/operations/')));
  const newer = { ...record(), operation_id: 'ui-newer' };
  client.storage.set(slot, JSON.stringify(newer));
  client.events.get('storage')({ key: slot });
  gate.resolve();
  await upload;
  assert.deepEqual(JSON.parse(client.storage.get(slot)), newer);
  assert.equal(client.element('author-markdown').value, 'Saved source');
  assert.equal(client.element('author-insert').disabled, true);
  assert.equal(targets(client).length, 1);
});

test('failed journal clear preserves the accepted image and explicit insertion cannot append it twice', async () => {
  let failClear = true;
  const client = editor({ storageFailClear: () => failClear,
    media: async (_body, response) => response(imageResult()), operation: async () => imageResult() });
  await client.ready();
  selectImage(client);
  await client.click('author-upload');
  const inserted = client.element('author-markdown').value;
  assert.equal(inserted, 'Saved source\n\n![](notepress-media:901)\n');
  assert.deepEqual(JSON.parse(client.storage.get(slot)), imageRecord());
  assert.equal(client.element('author-save').disabled, true);
  failClear = false;
  await client.click('author-insert');
  assert.equal(client.element('author-markdown').value, inserted);
  assert.equal(client.storage.has(slot), false);
  assert.equal(targets(client).length, 1);
});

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

test('active theme preview refreshes the same reviewed binding and expires normally', async () => {
  let previewCount = 0;
  const client = editor({ preview: async (request) => {
    previewCount++;
    return { schema: 'np-http-preview-v1', document_version: 'np-preview-document-v1',
      document: `<!doctype html><header>Theme revision ${previewCount}</header>`, write_authorized: false,
      display_notice: '活动区块主题预览 · TESTONLY',
      preview: { write_authorized: false, receipt: 'TESTONLY', claims: {
        ...request, expires_at: Math.floor(Date.now() / 1000) + 300,
      } } };
  } });
  await client.ready();
  client.element('preview-theme').checked = true;
  await client.click('preview-check');
  assert.match(client.element('preview-frame').srcdoc, /Theme revision 1/);
  await client.click('preview-check');
  const previews = client.calls.filter(({ url }) => url.endsWith('/preview'));
  assert.equal(previews.length, 2);
  assert.equal(previews[0].request.headers['X-NotePress-Preview'], 'theme');
  assert.deepEqual(previews[0].request.headers, previews[1].request.headers);
  assert.equal(previews[0].request.body, previews[1].request.body);
  assert.match(client.element('preview-frame').srcdoc, /Theme revision 2/);
  assert.equal(client.element('preview-frame').sandbox, '');
  assert.match(client.element('preview-status').textContent, /活动区块主题预览/);
  client.element('preview-theme').checked = false;
  assert.match(client.element('preview-status').textContent, /当前显示：活动区块主题预览/);
  await client.click('preview-open');
  assert.equal(client.element('preview-reader').open, true);
  assert.equal(client.element('reader-frame').srcdoc, client.element('preview-frame').srcdoc);
  assert.equal(client.element('reader-heading').textContent, client.element('preview-status').textContent);
  client.element('preview-reader').close();
  assert.equal(client.element('reader-frame').srcdoc, undefined);
  assert.equal(client.element('preview-open').focused, true);
  assert.equal(client.element('author-publish').disabled, false);
  assert.equal(targets(client).length, 0);
  await client.click('preview-open');
  const [expiry] = client.timers.values();
  expiry.callback();
  assert.equal(client.element('preview-reader').open, false);
  assert.equal(client.element('preview-open').hidden, true);
  assert.equal(client.element('work-preview-heading').focused, true);
  assert.equal(client.element('preview-frame').hidden, true);
  assert.equal(client.element('author-publish').disabled, true);
  assert.match(client.element('preview-status').textContent, /预览已过期/);
});

test('a preview failure prompts a retry of the same work without qualifying publication', async () => {
  let attempts = 0;
  const client = editor({ previewResponse: (request, response) => {
    if (++attempts === 1) return response({ code: 'notepress_snapshot_media_missing_or_outside' }, false, 422);
    if (attempts === 2) return response({ code: 'notepress_render_timeout' }, false, 422);
    return response({ schema: 'np-http-preview-v1', document_version: 'np-preview-document-v1',
      document: '<p>Confirmed work draft</p>', write_authorized: false,
      preview: { write_authorized: false, receipt: 'TESTONLY', claims: {
        ...request, expires_at: Math.floor(Date.now() / 1000) + 300,
      } } });
  } });
  await client.ready();
  await client.click('preview-check');
  assert.match(client.element('preview-status').textContent, /无法读取引用图片/);
  assert.equal(client.element('author-publish').disabled, true);
  assert.equal(client.element('preview-check').disabled, false);
  await client.click('preview-check');
  assert.match(client.element('preview-status').textContent, /预览渲染超时/);
  assert.equal(client.element('author-publish').disabled, true);
  await client.click('preview-check');
  assert.match(client.element('preview-status').textContent, /内置预览/);
  assert.equal(client.element('preview-frame').hidden, false);
  assert.equal(new Set(client.calls.filter(({ url }) => url.endsWith('/preview')).map(({ request }) => request.body)).size, 1);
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

const draftSlot = `notepress-author-v1:${origin}:${binding.site}:${binding.actor}:0`;
const creator = (options = {}) => editor({ ...options, binding: { post: 0, ...options.binding } });
const titleDraft = (client) => {
  client.element('draft-title').value = 'TESTONLY 新草稿';
  client.element('draft-title').listeners.get('input')();
};
const readyDraft = (client) => until(() => !client.element('draft-create').disabled);
const draftWrites = (client) => client.calls.filter(({ request }) => request.method === 'POST');

test('draft creation persists only original identity before one POST then reads it and opens the assigned ID', async () => {
  const client = creator({ rest: `${origin}/index.php?rest_route=/notepress/v1/` });
  await readyDraft(client);
  assert.equal(client.calls.length, 0);
  titleDraft(client);
  await client.click('draft-create');
  assert.equal(draftWrites(client).length, 1);
  const written = JSON.parse(draftWrites(client)[0].request.body);
  assert.deepEqual(written, { schema: 'np-draft-request-v1', action: 'create-draft',
    site: binding.site, actor: binding.actor, post: 0, operation_id: operation, title: 'TESTONLY 新草稿' });
  assert.deepEqual(JSON.parse(client.storage.get(draftSlot)), draftRecord());
  const lookup = new URL(client.calls[1].url);
  assert.equal(lookup.searchParams.get('rest_route'), `/notepress/v1/operations/${operation}`);
  assert.equal(lookup.searchParams.get('request_hash'), draftHash);
  assert.equal(client.calls[1].request.headers['X-WP-Nonce'], 'TESTONLY-nonce');
  assert.equal(client.calls[1].request.credentials, 'same-origin');
  assert.deepEqual(client.navigations, [`${origin}/wp-admin/edit.php?page=notepress-preview&post=905`]);
  assert.equal(client.element('draft-create').disabled, true);
});

test('lost creation response and cold startup recover the original without replay or replacement', async () => {
  const client = creator({ create: async () => { throw new Error('TESTONLY response lost'); } });
  await readyDraft(client);
  titleDraft(client);
  await client.click('draft-create');
  assert.equal(draftWrites(client).length, 1);
  assert.equal(client.navigations.length, 1);
  const cold = creator({ storage: client.storage });
  await until(() => !cold.element('draft-open').hidden);
  assert.equal(cold.calls.length, 1);
  assert.equal(draftWrites(cold).length, 0);
  assert.equal(cold.navigations.length, 0);
  assert.equal(cold.element('draft-open').href, client.navigations[0]);
  assert.deepEqual(JSON.parse(cold.storage.get(draftSlot)), draftRecord());
  await cold.click('draft-another');
  assert.equal(cold.storage.has(draftSlot), false);
  assert.equal(cold.element('draft-title').value, '');
  assert.equal(cold.element('draft-create').disabled, false);
  assert.equal(draftWrites(cold).length, 0);
});

test('draft recovery rejects changed identity, request hash, native policy, snapshot digest and title', async () => {
  for (const change of [
    (value) => { value.actor++; },
    (value) => { value.request_hash = 'e'.repeat(64); },
    (value) => { value.initial.snapshot.native.post_content = 'changed'; },
    (value) => { value.initial.fingerprint = base; },
    (value) => { value.title = 'another title'; },
    (value) => { value.post = Number.MAX_SAFE_INTEGER + 1; },
  ]) {
    const value = draftResult();
    change(value);
    const client = creator({ storage: new Map([[draftSlot, JSON.stringify(draftRecord())]]),
      creationResult: async (response) => response(value) });
    await until(() => client.calls.length === 1 && !client.element('draft-recover').disabled);
    assert.equal(client.element('draft-open').hidden, true);
    assert.equal(client.navigations.length, 0);
    assert.deepEqual(JSON.parse(client.storage.get(draftSlot)), draftRecord());
    assert.equal(draftWrites(client).length, 0);
  }
});

const draftRefusal = () => ({ ...draftRecord(), schema: 'np-operation-refusal-v1',
  outcome: 'not-committed', reason: 'draft_refused' });
const refusalResult = () => {
  const value = draftRefusal();
  delete value.origin;
  return value;
};
test('only an exact original draft noncommit clears its record; absence and forged refusal remain pending', async () => {
  const client = creator({ storage: new Map([[draftSlot, JSON.stringify(draftRecord())]]),
    creationResult: async (response) => response(refusalResult()) });
  await readyDraft(client);
  assert.equal(client.storage.has(draftSlot), false);
  assert.equal(draftWrites(client).length, 0);
  for (const value of [{ code: 'notepress_internal_pending' }, { ...refusalResult(), post: 905 },
    { ...refusalResult(), request_hash: 'e'.repeat(64) }]) {
    const pending = creator({ storage: new Map([[draftSlot, JSON.stringify(draftRecord())]]),
      creationResult: async (response) => response(value, !value.code) });
    await until(() => pending.calls.length === 1 && !pending.element('draft-recover').disabled);
    assert.deepEqual(JSON.parse(pending.storage.get(draftSlot)), draftRecord());
    assert.equal(pending.element('draft-create').disabled, true);
    assert.equal(pending.navigations.length, 0);
  }
});

test('title, identity and competing record changes during hashing stop the old create before it is sent', async () => {
  for (const change of ['title', 'actor', 'storage']) {
    const gate = deferred();
    let hashing = false;
    const client = creator({ subtle: { digest: async (...args) => {
      hashing = true;
      await gate.promise;
      return crypto.webcrypto.subtle.digest(...args);
    } } });
    await readyDraft(client);
    titleDraft(client);
    const sending = client.click('draft-create');
    await until(() => hashing);
    if (change === 'title') {
      client.element('draft-title').value += ' changed';
      client.element('draft-title').listeners.get('input')();
    } else if (change === 'actor') client.context.notePressPreview.actor++;
    else client.storage.set(draftSlot, JSON.stringify(draftRecord()));
    gate.resolve();
    await sending;
    assert.equal(draftWrites(client).length, 0);
    assert.equal(client.navigations.length, 0);
    assert.equal(client.storage.has(draftSlot), change === 'storage');
  }
});

test('stale positive or negative draft recovery cannot clear or navigate past another tabs new record', async () => {
  for (const value of [draftResult(), refusalResult()]) {
    const gate = deferred();
    const storage = new Map([[draftSlot, JSON.stringify(draftRecord())]]);
    const client = creator({ storage, creationResult: async (response) => {
      await gate.promise;
      return response(value);
    } });
    await until(() => client.calls.length === 1);
    const newer = { ...draftRecord(), operation_id: 'ui-another', request_hash: 'd'.repeat(64) };
    storage.set(draftSlot, JSON.stringify(newer));
    client.events.get('storage')({ key: draftSlot });
    gate.resolve();
    await until(() => !client.element('draft-recover').disabled);
    assert.deepEqual(JSON.parse(storage.get(draftSlot)), newer);
    assert.equal(client.navigations.length, 0);
    assert.equal(client.element('draft-open').hidden, true);
  }
});

test('unsupported facilities, corrupt storage and failed durable write cannot send a draft', async () => {
  for (const options of [{ noLocks: true }, { noCrypto: true },
    { storage: new Map([[draftSlot, '{"schema":"broken"}']]) }]) {
    const client = creator(options);
    await until(() => client.element('preview-status').textContent !== '');
    assert.equal(client.element('draft-create').disabled, true);
    assert.equal(client.calls.length, 0);
  }
  const client = creator({ storageFailWrite: true });
  await readyDraft(client);
  titleDraft(client);
  await client.click('draft-create');
  assert.equal(client.calls.length, 0);
  assert.equal(client.storage.has(draftSlot), false);
  assert.equal(client.element('draft-create').disabled, true);
});

test('empty and invalid draft titles, another tabs lock and a second click never submit an extra create', async () => {
  const client = creator();
  await readyDraft(client);
  for (const title of ['', '   ', '\0', 'x'.repeat(1025), '\ud800']) {
    client.element('draft-title').value = title;
    await client.click('draft-create');
    assert.equal(client.calls.length, 0);
    assert.equal(client.storage.has(draftSlot), false);
  }
  const locked = creator({ lockBusy: true });
  await until(() => locked.element('preview-status').textContent !== '');
  titleDraft(locked);
  await locked.click('draft-create');
  assert.equal(locked.calls.length, 0);
  const gate = deferred();
  const busy = creator({ create: async (_body, response) => {
    await gate.promise;
    return response(draftResult());
  } });
  await readyDraft(busy);
  titleDraft(busy);
  const creating = busy.click('draft-create');
  await until(() => draftWrites(busy).length === 1);
  await busy.click('draft-create');
  gate.resolve();
  await creating;
  assert.equal(draftWrites(busy).length, 1);
});
