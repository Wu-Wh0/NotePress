'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { createPairedArticleRuntime } = require('../src/paired-article-runtime');
const { bindingFor, createAssociationStore, digest } = require('../src/paired-import');
const { createPairedJournal } = require('../src/paired-journal');
const { pairedRequestHash } = require('../src/paired-client');

async function fixture(t) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'np-author-'));
  t.after(() => fs.rm(root, { recursive: true, force: true }));
  const locks = { request: (_name, _options, action) => action({}) };
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const file = { path: 'author.md' };
  const site = `np-home-sha256:${'a'.repeat(64)}`;
  const actor = 23;
  const post = 41;
  const base = `np-native-state-v1:sha256:${'b'.repeat(64)}`;
  const assetHash = 'c'.repeat(64);
  const asset = `notepress-${site.slice(-16)}-${post}-5-${assetHash}.png`;
  const source = { sha256: assetHash, mime: 'image/png', url: 'https://fixture.invalid/uploads/5.png' };
  const terms = [{ taxonomy: 'category', term_id: 19 }, { taxonomy: 'post_tag', term_id: 21 }];
  const contentDigest = `np-content-v2:sha256:${'d'.repeat(64)}`;
  const native = { post_status: 'draft', permalink: 'https://fixture.invalid/article' };
  const work = { site, actor, post, writer_epoch: 1, revision: 1, operation_id: 'imported-work',
    base, content_digest: contentDigest, content: {
      markdown: 'Original\n\n![WP](notepress-media:5)\n', title: 'WP title', excerpt: 'WP excerpt',
      terms, media: [{ id: 5, source }],
    } };
  const prefix = '---\ncategory: local-only\n---\n';
  const state = { work, text: prefix + work.content.markdown.replace('notepress-media:5', asset),
    mediaOK: true, unavailableResults: false, publicSource: null, requests: [], results: new Map() };
  const association = createAssociationStore(path.join(root, 'association'), locks);
  const draft = { site, actor, post, title: work.content.title, body: work.content.markdown,
    revision: 1, epoch: 1, digest: contentDigest, media: [{ id: 5, ...source }] };
  await association.withLock((_, stage) => stage(bindingFor(draft, file.path, state.text.slice(prefix.length),
    [{ id: 5, target: asset }]))());
  const identity = { site: { id: site }, ownerID: actor };
  const writer = {
    probe: async () => identity,
    getWork: async requested => {
      assert.equal(requested, post);
      state.beforeWork?.();
      return structuredClone({ work: state.work, authority: { state: 'active' }, comparison: 'matches',
        current: { fingerprint: state.work.base, snapshot: { native } }, public_source: state.publicSource });
    },
    prepareWork: async input => {
      state.requests.push(input);
      const request = { ...input, schema: 'np-work-request-v1',
        expected_content_digest: `np-content-v2:sha256:${'e'.repeat(64)}` };
      return { request, request_hash: pairedRequestHash(request) };
    },
    getPreview: async input => {
      state.requests.push(input);
      if (state.previewUnavailable) throw new Error('synthetic preview unavailable');
      assert.equal(input.work_operation, state.work.operation_id);
      return { preview: { html: '<p>Verified body</p>', receipt: 'original-preview-receipt',
        claims: { ticket_id: 'f'.repeat(64), expires_at: Math.floor(Date.now() / 1000) + 300 } } };
    },
    saveWork: async (request, hash) => commit(request, hash),
    publish: async (request, hash) => commit(request, hash),
    getOperation: async (requested, operation, hash) => {
      assert.equal(requested, post);
      state.requests.push({ action: 'get-operation', operation, hash });
      if (state.unavailableResults) throw new Error('synthetic unavailable');
      const result = state.results.get(operation);
      assert.equal(hash, result.request_hash);
      return result;
    },
  };
  function commit(request, hash) {
    state.requests.push(request);
    assert.equal(request.post, post);
    assert.equal(request.site, site);
    assert.equal(request.actor, actor);
    assert.equal(request.expected_revision, state.work.revision);
    assert.equal(pairedRequestHash(request), hash);
    const published = request.action === 'publish-work';
    const previous = state.work;
    state.work = { ...previous, revision: previous.revision + 1, operation_id: request.operation_id,
      content_digest: request.expected_content_digest,
      content: published ? previous.content : { ...previous.content, markdown: request.content.markdown },
      base: published ? `np-native-state-v1:sha256:${'9'.repeat(64)}` : previous.base };
    const result = { site, actor, post, action: request.action, operation_id: request.operation_id, request_hash: hash,
      writer_epoch: state.work.writer_epoch, revision: state.work.revision, base: state.work.base,
      content_digest: state.work.content_digest, schema: published ? 'np-qualified-publication-result-v1' : 'np-work-result-v1' };
    if (published) {
      native.post_status = 'publish';
      Object.assign(result, { status: 'publish', input_operation: previous.operation_id, input_base: previous.base,
        preview_ticket: 'f'.repeat(64), preview_receipt_hash: digest(request.preview_receipt), link: native.permalink });
      state.publicSource = { schema: 'np-public-source-v1', current: true, operation: result, version: state.work };
    }
    state.results.set(request.operation_id, result);
    if (state.unavailableResults) throw new Error('synthetic lost write response');
    return result;
  }
  const journal = createPairedJournal({ directory: path.join(root, 'journal'), site, actor, locks, client: writer });
  const restart = async () => {
    const runtime = createPairedArticleRuntime({ ownerWindow: owner, isOwnerCurrent: () => true,
      getSettings: () => ({ username: 'fixture', siteUrl: 'https://fixture.invalid', secretRef: 'fixture' }),
      getSecret: () => 'fixture', getSelectionContext: () => ({ file }), createWriter: () => writer,
      notes: {
        read: async () => ({ text: state.text, file }),
        verifyImage: async (notePath, name, hash) => state.mediaOK && notePath === file.path &&
          name === asset && hash === assetHash,
        async confirm(_path, original, output, requireCurrent) {
          requireCurrent();
          assert.equal(state.text, original.text);
          state.text = output;
        },
      }, getStore: () => association, getAuthorJournal: () => journal });
    assert.equal((await runtime.loadBinding()).status, 'linked');
    return runtime;
  };
  return { state, restart, journal, prefix, asset, terms, post };
}

const act = (runtime, action) => runtime.authorAction(action, runtime.snapshot().author);

test('handback preserves metadata, restores mapped images, and publishes only after shown-version qualification', async t => {
  const { state, restart, journal, terms, post } = await fixture(t);
  state.text = state.text.replace('Original', 'Local edit');
  const runtime = await restart();
  assert.equal((await runtime.checkBinding()).status, 'local');
  assert.equal((await act(runtime, 'publish')).status, 'local');
  assert.equal(state.requests.length, 0);
  assert.equal((await act(runtime, 'save')).status, 'preview');
  const save = state.requests.find(request => request.schema === 'np-work-request-v1');
  assert.deepEqual(save.content, { markdown: 'Local edit\n\n![WP](notepress-media:5)\n', title: 'WP title',
    excerpt: 'WP excerpt', terms: { category: [terms[0].term_id], post_tag: [terms[1].term_id] } });
  assert.equal((await journal.load()).slot, null);
  assert.equal(runtime.snapshot().author.handbackVerified, true);
  const preview = state.requests.find(request => request.schema === 'np-preview-request-v1');
  assert.equal(preview.revision, 2);
  assert.equal(preview.post, post);
  assert.equal(preview.work_operation, save.operation_id);
  assert.equal(preview.content_digest, save.expected_content_digest);
  assert.match(runtime.snapshot().author.preview.html, /Verified body/);
  assert.equal(state.requests.filter(request => request.action === 'publish-work').length, 0);
  assert.equal((await act(runtime, 'publish')).status, 'published');
  assert.equal(state.publicSource.operation.post, post);
  assert.equal(state.work.revision, 3);
  const reopened = await restart();
  assert.equal((await reopened.checkBinding()).status, 'aligned');
  assert.equal(reopened.snapshot().binding.revision, 1);
  assert.equal(reopened.snapshot().binding.checkpoint.revision, 3);
});

test('preview failure leaves verified handback intact and retry does not repeat that write', async t => {
  const { state, restart, journal } = await fixture(t);
  state.text = state.text.replace('Original', 'Saved despite preview failure');
  state.previewUnavailable = true;
  const runtime = await restart();
  await runtime.checkBinding();
  assert.equal((await act(runtime, 'save')).status, 'saved');
  assert.equal(runtime.snapshot().author.previewFailed, true);
  assert.equal(runtime.snapshot().author.preview, undefined);
  assert.equal(runtime.snapshot().binding.checkpoint.revision, 2);
  assert.equal((await journal.load()).slot, null);
  state.previewUnavailable = false;
  assert.equal((await act(runtime, 'preview')).status, 'preview');
  assert.equal(state.requests.filter(request => request.schema === 'np-work-request-v1').length, 1);
  assert.equal(state.requests.filter(request => request.action === 'publish-work').length, 0);
});

test('a newer remote revision arriving after handback verification cannot replace the automatic preview', async t => {
  const { state, restart } = await fixture(t);
  state.text = state.text.replace('Original', 'Local edit');
  const runtime = await restart();
  await runtime.checkBinding();
  let readsAfterSave = 0;
  state.beforeWork = () => {
    if (state.work.revision === 2 && ++readsAfterSave === 2) {
      state.work = { ...state.work, revision: 3, operation_id: 'another-writer' };
    }
  };
  assert.equal((await act(runtime, 'save')).status, 'saved');
  assert.equal(runtime.snapshot().author.previewFailed, true);
  assert.equal(runtime.snapshot().binding.checkpoint.revision, 2);
  assert.equal(state.requests.filter(request => request.schema === 'np-preview-request-v1').length, 0);
  assert.equal((await act(runtime, 'preview')).status, 'remote');
});

test('localized image representation does not turn a remote-only edit into conflict, and adopting advances comparison', async t => {
  const { state, restart, prefix, asset } = await fixture(t);
  state.work = { ...state.work, revision: 2, operation_id: 'remote-edit',
    content: { ...state.work.content, markdown: 'Remote edit\n\n![WP](notepress-media:5)\n' } };
  const runtime = await restart();
  assert.equal((await runtime.checkBinding()).status, 'remote');
  assert.equal((await act(runtime, 'adopt')).status, 'adopted');
  assert.equal(state.text, `${prefix}Remote edit\n\n![WP](${asset})\n`);
  state.text = state.text.replace('Remote edit', 'Local second edit');
  assert.equal((await runtime.checkBinding()).status, 'local');
  state.work = { ...state.work, revision: 3, operation_id: 'remote-second-edit' };
  assert.equal((await act(runtime, 'save')).status, 'conflict');
  assert.equal((await act(runtime, 'publish')).status, 'conflict');
  assert.match(state.text, /Local second edit/);
  assert.match(state.work.content.markdown, /Remote edit/);
  assert.equal(state.requests.length, 0);
});

for (const action of ['save', 'publish']) {
  test(`lost ${action} response survives restart and recovers the original operation without replay`, async t => {
    const { state, restart, journal } = await fixture(t);
    if (action === 'save') state.text = state.text.replace('Original', 'Pending edit');
    const runtime = await restart();
    await runtime.checkBinding();
    if (action === 'publish') await act(runtime, 'preview');
    state.unavailableResults = true;
    assert.equal((await act(runtime, action)).status, 'recover');
    const original = (await journal.load()).slot.intent;
    assert.equal(original.action, action === 'save' ? 'save-work' : 'publish-work');
    state.unavailableResults = false;
    const reopened = await restart();
    assert.equal((await reopened.checkBinding()).status, 'recover');
    assert.equal((await act(reopened, 'recover')).status, action === 'save' ? 'saved' : 'published');
    assert.equal((await journal.load()).slot, null);
    assert.equal(state.requests.filter(request => request.schema === (action === 'save' ?
      'np-work-request-v1' : 'np-qualified-publication-request-v1')).length, 1);
    assert.equal(state.requests.at(-1).operation, original.operation_id);
    assert.equal(state.requests.at(-1).hash, original.request_hash);
  });
}

test('changed images and stale previews stop before any write is reserved', async t => {
  const { state, restart, journal } = await fixture(t);
  const runtime = await restart();
  await runtime.checkBinding();
  await act(runtime, 'preview');
  state.text = state.text.replace('Original', 'Edit after preview');
  assert.equal((await act(runtime, 'publish')).status, 'local');
  state.mediaOK = false;
  assert.equal((await act(runtime, 'save')).status, 'unsupported-image');
  assert.equal((await journal.load()).slot, null);
  assert.deepEqual(state.requests.map(request => request.schema), ['np-preview-request-v1']);
});
