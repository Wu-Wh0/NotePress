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

async function fixture(t, { legacyImages = false } = {}) {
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
  const state = { work, text: prefix + work.content.markdown.replace('notepress-media:5', legacyImages ? asset : `./${asset}`),
    mediaOK: true, unavailableResults: false, publicSource: null, requests: [], results: new Map() };
  const association = createAssociationStore(path.join(root, 'association'), locks);
  const draft = { site, actor, post, title: work.content.title, body: work.content.markdown,
    revision: 1, epoch: 1, digest: contentDigest, media: [{ id: 5, ...source }] };
  const binding = bindingFor(draft, file.path, state.text.slice(prefix.length), [{ id: 5, target: asset }]);
  if (legacyImages) binding.remoteBody = binding.localBody;
  await association.withLock((_, stage) => stage(binding)());
  const identity = { site: { id: site }, ownerID: actor, capabilities: { upload_files: true } };
  const attachments = new Map();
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
    getPreview: async (input, mode) => {
      state.requests.push(input);
      state.previewMode = mode;
      if (state.previewUnavailable) throw new Error('synthetic preview unavailable');
      assert.equal(input.work_operation, state.work.operation_id);
      const display = await state.previewDisplay?.(mode);
      return { ...display, preview: { html: '<p>Verified body</p>', receipt: 'original-preview-receipt',
        claims: { ticket_id: 'f'.repeat(64), expires_at: Math.floor(Date.now() / 1000) + 300 } } };
    },
    saveWork: async (request, hash) => commit(request, hash),
    publish: async (request, hash) => commit(request, hash),
    async uploadImage(request, hash) {
      const { bytes, ...metadata } = request;
      state.requests.push(metadata);
      assert.equal(request.post, post);
      assert.equal(request.site, site);
      assert.equal(request.actor, actor);
      assert.equal(request.expected_revision, state.work.revision);
      assert.equal(request.expected_epoch, state.work.writer_epoch);
      assert.equal(request.base, state.work.base);
      assert.equal(pairedRequestHash(request), hash);
      assert.equal(digest(Buffer.from(bytes, 'base64')), request.sha256);
      if (state.pendingUpload) return;
      const id = 40 + attachments.size;
      const media = { id, source: { sha256: request.sha256, mime: request.mime,
        url: `https://fixture.invalid/uploads/${id}.png` } };
      attachments.set(id, media);
      state.results.set(request.operation_id, { site, actor, post, action: request.action,
        operation_id: request.operation_id, request_hash: hash, request: metadata, attachment: id,
        media, reference: `notepress-media:${id}`, schema: 'np-media-upload-result-v1' });
      throw new Error('synthetic lost POST response');
    },
    async abandonImage(input) {
      state.requests.push(input);
      if (state.results.has(input.operation_id)) return;
      state.results.set(input.operation_id, { ...input, schema: 'np-media-abandoned-result-v1',
        action: 'abandon-upload', attachment: null, files_may_remain: true });
    },
    getOperation: async (requested, operation, hash) => {
      assert.equal(requested, post);
      state.requests.push({ action: 'get-operation', operation, hash });
      if (state.unavailableResults || (state.hideSecondUpload && state.results.get(operation)?.attachment === 41)) {
        throw new Error('synthetic unavailable');
      }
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
    const referenced = [...attachments.values()].filter(({ id }) => request.content?.markdown.includes(`notepress-media:${id}`));
    state.work = { ...previous, revision: previous.revision + 1, operation_id: request.operation_id,
      content_digest: request.expected_content_digest,
      content: published ? previous.content : { ...previous.content, markdown: request.content.markdown,
        media: [{ id: 5, source }, ...referenced] },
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
  const restart = async (loadBinding = true) => {
    const runtime = createPairedArticleRuntime({ ownerWindow: owner, isOwnerCurrent: () => true,
      getSettings: () => ({ username: 'fixture', siteUrl: 'https://fixture.invalid', secretRef: 'fixture',
        ...state.previewSettings }),
      getSecret: () => 'fixture', getSelectionContext: () => ({ file }), createWriter: () => writer,
      createClient: () => ({
        probe: async () => identity,
        listPosts: async () => ({ page: 1, totalPages: 1, total: 1,
          items: [{ id: post, title: work.content.title, status: 'draft' }] }),
        checkPostChanges: async () => {},
        getWork: async () => ({ post, draft: { ...draft, site: identity.site.id, actor: identity.ownerID } }),
      }),
      notes: {
        read: async () => ({ text: state.text, file }),
        verifyImage: async (notePath, name, hash) => state.mediaOK && notePath === file.path &&
          name === asset && hash === assetHash,
        readHandbackImage: async (notePath, name) => {
          assert.equal(notePath, file.path);
          return state.vaultImages?.[name] ?? { reason: 'missing' };
        },
        async confirm(_path, original, output, requireCurrent) {
          requireCurrent();
          assert.equal(state.text, original.text);
          state.text = output;
        },
      }, getStore: () => association, getAuthorJournal: () => journal });
    if (loadBinding) assert.equal((await runtime.loadBinding()).status, 'linked');
    return runtime;
  };
  return { state, restart, journal, prefix, asset, terms, post, identity, association, file };
}

const act = (runtime, action) => runtime.authorAction(action, runtime.snapshot().author);

test('list selection enters the same linked author flow and never offers a duplicate import', async t => {
  const { restart, state, identity, file, journal } = await fixture(t);
  const current = await restart();
  assert.equal((await current.checkBinding()).status, 'aligned');
  const list = await restart(false);
  const selectDraft = async runtime => {
    assert.equal((await runtime.listPage()).status, 'listed');
    assert.equal(runtime.select(runtime.snapshot().items[0]), true);
    assert.equal((await runtime.checkSelected()).status, 'checked');
    return runtime.snapshot();
  };
  const selected = await selectDraft(list);
  assert.deepEqual(selected.binding, current.snapshot().binding);
  assert.deepEqual(selected.author, current.snapshot().author);
  assert.equal(selected.importAvailable, false);
  state.previewUnavailable = true;
  await act(list, 'preview');
  assert.equal(list.snapshot().author.previewFailed, true);
  state.previewUnavailable = false;
  assert.equal((await act(list, 'preview')).status, 'preview');
  assert.equal((await journal.load()).slot, null);

  file.path = 'another-note.md';
  const elsewhere = await selectDraft(list);
  assert.equal(elsewhere.importStatus, 'open-linked-note');
  assert.equal(elsewhere.binding.notePath, 'author.md');
  assert.equal(elsewhere.author, null);
  assert.equal(elsewhere.importAvailable, false);

  identity.ownerID++;
  const mismatched = await selectDraft(await restart(false));
  assert.equal(mismatched.importStatus, 'identity-changed');
  assert.equal(mismatched.author, null);
  assert.equal(mismatched.importAvailable, false);

  identity.site.id = `np-home-sha256:${'b'.repeat(64)}`;
  const otherSite = await selectDraft(await restart(false));
  assert.equal(otherSite.binding, null);
  assert.equal(otherSite.author, null);
  assert.equal(otherSite.importAvailable, true);
});

test('theme preview refreshes the saved revision with pending local edits and falls back without writing', async t => {
  const { state, restart, journal, post } = await fixture(t);
  const runtime = await restart();
  state.text += '\nPending local edit\n';
  assert.equal((await runtime.checkBinding()).status, 'local');
  const theme = () => runtime.authorAction('preview', runtime.snapshot().author, 'theme');
  const before = runtime.snapshot().author;
  assert.equal((await theme()).status, 'local');
  const legacy = runtime.snapshot().author.preview;
  assert.equal(legacy.mode, 'builtin');
  assert.equal(legacy.notice, undefined);
  assert.equal((await runtime.authorAction('preview', before, 'builtin')).status, 'stale');
  state.previewDisplay = mode => {
    assert.equal(mode, 'theme');
    return { display_mode: 'theme', display_notice: 'Active theme', document: '<body>Theme</body>' };
  };
  assert.equal((await theme()).status, 'local');
  assert.equal(runtime.snapshot().author.preview.document, '<body>Theme</body>');
  state.previewDisplay = () => ({ display_mode: 'builtin', display_notice: 'Unsupported block' });
  assert.equal((await theme()).status, 'local');
  assert.equal(runtime.snapshot().author.preview.notice, 'Unsupported block');
  assert.equal((await act(runtime, 'publish')).status, 'local');
  state.previewUnavailable = true;
  assert.equal((await theme()).status, 'local');
  assert.equal(runtime.snapshot().author.themePreviewFailed, true);
  assert.ok(state.requests.every(request => request.schema === 'np-preview-request-v1' &&
    request.post === post && request.revision === 1));
  assert.equal((await journal.load()).slot, null);
});

test('site preview drops a response if the work changes while a mode request is in flight', async t => {
  const { state, restart } = await fixture(t);
  const runtime = await restart();
  await runtime.checkBinding();
  let started, release;
  const requested = new Promise(resolve => { started = resolve; });
  const held = new Promise(resolve => { release = resolve; });
  state.previewDisplay = async () => { started(); await held; };
  const reviewed = runtime.snapshot().author;
  const rendering = runtime.authorAction('preview', reviewed, 'theme');
  await requested;
  assert.equal((await runtime.authorAction('preview', reviewed, 'builtin')).status, 'busy');
  state.work.revision += 1;
  release();
  assert.equal((await rendering).status, 'changed');
  assert.equal(runtime.snapshot().author.preview, undefined);
});

test('reviewed paste embeds recover the original second upload across restart and share one attachment per image', async t => {
  const { state, restart, journal, association, post } = await fixture(t);
  state.vaultImages = {
    'Pasted image 1.png': { path: 'attachments/Pasted image 1.png', bytes: Buffer.from('first'), mime: 'image/png' },
    'shots/Pasted image 2.jpg': { path: 'shots/Pasted image 2.jpg', bytes: Buffer.from('second'), mime: 'image/jpeg' },
  };
  state.text += '\r\n> ![[Pasted image 1.png]]\r\n\r\n![second](<shots/Pasted image 2.jpg> "caption")\n' +
    '\n- ![[Pasted image 1.png|Again]]\n\n`![[example.png]]`\n';
  const local = state.text;
  const runtime = await restart();
  assert.equal((await runtime.checkBinding()).status, 'local');
  assert.deepEqual(runtime.snapshot().author.uploadFiles, ['attachments/Pasted image 1.png', 'shots/Pasted image 2.jpg']);
  assert.equal(state.requests.length, 0);
  state.hideSecondUpload = true;
  assert.equal((await act(runtime, 'save')).status, 'upload-pending');
  assert.equal(state.work.revision, 1);
  const original = (await journal.load()).slot.intent;
  assert.equal(original.action, 'upload-image');
  const uploads = () => state.requests.filter(request => request.action === 'upload-image');
  assert.equal(uploads().length, 2);
  assert.deepEqual((await association.list())[0].uploads, { [digest('first')]: 40 });
  const reopened = await restart();
  assert.equal((await reopened.checkBinding()).status, 'upload-pending');
  assert.equal((await act(reopened, 'recover')).status, 'upload-pending');
  assert.equal((await journal.load()).slot.intent.operation_id, original.operation_id);
  state.hideSecondUpload = false;
  assert.equal((await act(reopened, 'recover')).status, 'local');
  assert.deepEqual(reopened.snapshot().author.uploadFiles, []);
  assert.equal(state.work.revision, 1);
  assert.equal((await act(reopened, 'save')).status, 'preview');
  assert.equal(uploads().length, 2);
  assert.equal(state.work.post, post);
  assert.equal(state.work.revision, 2);
  assert.match(state.work.content.markdown, /> !\[Pasted image 1.png\]\(notepress-media:40\)/u);
  assert.match(state.work.content.markdown, /!\[second\]\(notepress-media:41 "caption"\)/u);
  assert.match(state.work.content.markdown, /- !\[Again\]\(notepress-media:40\)/u);
  assert.match(state.work.content.markdown, /`!\[\[example.png\]\]`/u);
  assert.equal(state.work.content.markdown.match(/notepress-media:40/gu).length, 2);
  assert.equal(reopened.snapshot().author.preview.imageUrls.length, 3);
  assert.equal(state.text, local);
  assert.equal((await journal.load()).slot, null);
  assert.equal(state.requests.some(request => request.action === 'publish-work'), false);
});

test('an unresolved upload can be explicitly ended by original identity before a newly confirmed retry', async t => {
  const { state, restart, journal } = await fixture(t);
  state.vaultImages = { 'paste.png': { path: 'paste.png', bytes: Buffer.from('image'), mime: 'image/png' } };
  state.text += '\n![[paste.png]]';
  const runtime = await restart();
  await runtime.checkBinding();
  state.pendingUpload = true;
  assert.equal((await act(runtime, 'save')).status, 'upload-pending');
  const original = (await journal.load()).slot.intent;
  assert.equal((await act(runtime, 'abandon-upload')).status, 'local');
  assert.equal((await journal.load()).slot, null);
  const fence = state.requests.find(request => request.schema === 'np-media-abandon-request-v1');
  assert.equal(fence.operation_id, original.operation_id);
  assert.equal(fence.request_hash, original.request_hash);
  assert.equal(state.requests.filter(request => request.action === 'upload-image').length, 1);
  state.pendingUpload = false;
  assert.equal((await act(runtime, 'save')).status, 'preview');
  assert.notEqual(state.requests.filter(request => request.action === 'upload-image').at(-1).operation_id, original.operation_id);
});

test('missing, ambiguous and remote references identify their body lines before any write', async t => {
  const { state, restart } = await fixture(t);
  state.vaultImages = { 'duplicate.png': { reason: 'ambiguous' } };
  state.text += '\n![[missing.png]]\n![[duplicate.png]]\n![remote](https://example.invalid/a.png)\n';
  const runtime = await restart();
  assert.equal((await runtime.checkBinding()).status, 'unsupported-image');
  assert.deepEqual(runtime.snapshot().author.imageIssues, [
    { reference: 'missing.png', line: 5, reason: 'missing' },
    { reference: 'duplicate.png', line: 6, reason: 'ambiguous' },
    { reference: 'https://example.invalid/a.png', line: 7, reason: 'remote' },
  ]);
  assert.equal(state.requests.length, 0);
});

test('a changed file at the same path requires fresh confirmation and missing upload permissions block dispatch', async t => {
  const { state, restart, identity } = await fixture(t);
  const image = { path: 'paste.png', bytes: Buffer.from('first'), mime: 'image/png' };
  state.vaultImages = { 'paste.png': image };
  state.text += '\n![[paste.png]]';
  const runtime = await restart();
  identity.capabilities.upload_files = false;
  assert.equal((await runtime.checkBinding()).status, 'upload-forbidden');
  identity.capabilities.upload_files = true;
  assert.equal((await runtime.checkBinding()).status, 'local');
  image.bytes = Buffer.from('second');
  assert.equal((await act(runtime, 'save')).status, 'local');
  assert.equal(state.requests.length, 0);
  assert.equal((await act(runtime, 'save')).status, 'preview');
  assert.equal(state.requests.find(request => request.action === 'upload-image').sha256, digest('second'));
});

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

test('local title placement preserves the site preview input and qualified publication request', async t => {
  const run = async (initialSettings, publicationSettings) => {
    const { state, restart } = await fixture(t);
    state.previewSettings = initialSettings;
    state.previewDisplay = () => ({ display_mode: 'theme', document: '<body>Theme body</body>' });
    const runtime = await restart();
    assert.equal((await runtime.checkBinding()).status, 'aligned');
    assert.equal((await runtime.authorAction('preview', runtime.snapshot().author, 'theme')).status, 'preview');
    const { html, document } = runtime.snapshot().author.preview;
    state.previewSettings = publicationSettings;
    assert.equal((await act(runtime, 'publish')).status, 'published');
    const preview = state.requests.find(request => request.schema === 'np-preview-request-v1');
    const { operation_id, ...publication } = state.requests.find(request => request.action === 'publish-work');
    assert.ok(operation_id);
    return { preview, publication, html, document, content: state.publicSource.version.content };
  };
  const defaults = await run({}, {});
  const changed = await run({ previewLayout: 'header' }, { previewLayout: 'footer' });
  assert.deepEqual(changed, defaults);
  assert.equal(changed.publication.content, null);
  assert.equal(changed.publication.expected_content_digest, changed.preview.content_digest);
  assert.equal(changed.publication.preview_receipt, 'original-preview-receipt');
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
  const { state, restart, prefix, asset } = await fixture(t, { legacyImages: true });
  state.work = { ...state.work, revision: 2, operation_id: 'remote-edit',
    content: { ...state.work.content, markdown: 'Remote edit\n\n![WP](notepress-media:5)\n' } };
  const runtime = await restart();
  assert.equal((await runtime.checkBinding()).status, 'remote');
  assert.equal((await act(runtime, 'adopt')).status, 'adopted');
  assert.equal(state.text, `${prefix}Remote edit\n\n![WP](./${asset})\n`);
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
