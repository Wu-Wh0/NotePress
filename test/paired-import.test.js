'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs/promises');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { createPairedArticleRuntime } = require('../src/paired-article-runtime');
const { createAssociationStore } = require('../src/paired-import');
const { createImportNotes } = require('../src/paired-import-notes');

async function fixture(t) {
  const root = await fs.mkdtemp(path.join(os.tmpdir(), 'np-import-'));
  t.after(() => fs.rm(root, { recursive: true, force: true }));
  const locks = { request: async (_name, _options, action) => action({}) };
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const site = `np-home-sha256:${'a'.repeat(64)}`;
  const state = { draft: { site, post: 41, actor: 5, title: 'Remote title', revision: 1,
    epoch: 1, digest: `np-content-v2:sha256:${'b'.repeat(64)}`, body: 'WordPress\n' } };
  class TFile {
    constructor(notePath) { this.path = notePath; }
  }
  class MarkdownView {
    getMode() { return 'source'; }
  }
  const file = new TFile('existing.md');
  const indexed = new Map([[file.path, file]]);
  const original = '---\ncustom: keep\n---\nLocal\n';
  const read = note => fs.readFile(path.join(root, note.path), 'utf8');
  const write = (note, text) => fs.writeFile(path.join(root, note.path), text, 'utf8');
  await write(file, original);
  const leaves = [];
  const workspace = { iterateAllLeaves: action => leaves.forEach(action) };
  const vault = {
    read,
    getAbstractFileByPath: notePath => indexed.get(notePath) ?? null,
    async process(note, action) {
      await state.beforeProcess?.();
      const text = await read(note);
      const next = action(text);
      if (next !== text) await write(note, next);
    },
  };
  const notes = createImportNotes({ vault, workspace, TFile, MarkdownView, root, ownerWindow: owner,
    safeEntry: entry => fs.lstat(entry) });
  const createRuntime = (activeFile = file) => createPairedArticleRuntime({
    ownerWindow: owner, isOwnerCurrent: () => true,
    getSettings: () => ({ siteUrl: 'https://synthetic.invalid', username: 'author', secretRef: 'test' }),
    getSecret: () => 'synthetic',
    getSelectionContext: () => ({ file: activeFile }),
    notes, getStore: () => {
      const store = createAssociationStore(path.join(root, 'association'), locks);
      return state.failBinding ? { ...store, withLock: action => store.withLock((entries, stage) =>
        action(entries, record => {
          stage(record);
          return async () => { throw new Error('synthetic association save failure'); };
        })) } : store;
    },
    createClient: () => ({
      probe: async () => ({ site: { id: state.draft.site }, ownerID: 5 }),
      listPosts: async () => ({ items: [{ id: 41 }], page: 1, totalPages: 1, total: 1 }),
      checkPostChanges: async () => {},
      getWork: async () => ({ post: 41, workState: 'active', workComparison: 'matches',
        revision: state.draft.revision, draft: { ...state.draft } }),
    }),
  });
  const runtime = createRuntime();
  await runtime.listPage();
  runtime.select(runtime.snapshot().items[0]);
  assert.equal((await runtime.checkSelected()).status, 'checked');
  return { state, runtime, createRuntime, file, notes, leaves, workspace, MarkdownView, owner, root,
    read, write, original, discover: notePath => indexed.set(notePath, new TFile(notePath)) };
}

test('new import uses exclusive creation and persists the exact title and post identity across restart', async t => {
  const { runtime, root, createRuntime, state } = await fixture(t);
  const notePath = 'Remote title.md';
  assert.equal((await runtime.prepare('new', '')).status, 'ready');
  const plan = runtime.snapshot().plan;
  await fs.writeFile(path.join(root, notePath), 'Another file');
  assert.equal((await runtime.confirm(plan, 'adopt')).status, 'path-exists');
  assert.equal(await fs.readFile(path.join(root, notePath), 'utf8'), 'Another file');
  await fs.unlink(path.join(root, notePath));
  assert.equal((await runtime.confirm(plan, 'adopt')).status, 'imported');
  assert.equal(await fs.readFile(path.join(root, notePath), 'utf8'), state.draft.body);
  const restarted = createRuntime({ path: notePath });
  assert.equal((await restarted.loadBinding()).status, 'linked');
  const binding = restarted.snapshot().binding;
  assert.equal(binding.title, state.draft.title);
  assert.equal(binding.site, state.draft.site);
  assert.equal(binding.post, state.draft.post);
  assert.equal(binding.localBody, binding.remoteBody);
  state.draft.site = `np-home-sha256:${'c'.repeat(64)}`;
  assert.equal((await restarted.checkBinding()).status, 'identity-changed');
});

test('failed association save can be retried by explicitly selecting the indexed note without another create', async t => {
  const { runtime, root, createRuntime, state, discover } = await fixture(t);
  const notePath = 'Remote title.md';
  const absolute = path.join(root, notePath);
  await runtime.prepare('new', '');
  state.failBinding = true;
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'write-unverified');
  assert.equal(runtime.snapshot().retryPath, notePath);
  assert.equal(await fs.readFile(absolute, 'utf8'), state.draft.body);
  const early = await runtime.prepare('existing', notePath);
  assert.equal(early.status, 'invalid-note');
  discover(notePath);
  state.failBinding = false;
  await runtime.prepare('new', '');
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'path-exists');
  await runtime.prepare('existing', notePath);
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'keep')).status, 'imported');
  assert.equal(await fs.readFile(absolute, 'utf8'), state.draft.body);
  assert.deepEqual((await fs.readdir(root)).sort(), [notePath, 'association', 'existing.md'].sort());
  const restarted = createRuntime({ path: notePath });
  assert.equal((await restarted.loadBinding()).status, 'linked');
  assert.equal(restarted.snapshot().binding.notePath, notePath);
});

test('confirmation refreshes the remote version and full local original at the process callback', async t => {
  const { runtime, state, file, read, write, original } = await fixture(t);
  await runtime.prepare('existing', file.path);
  const first = runtime.snapshot().plan;
  state.draft.revision++;
  state.draft.body = 'Latest draft\n';
  assert.equal((await runtime.confirm(first, 'adopt')).status, 'changed');
  assert.equal(await read(file), original);
  assert.equal((await runtime.confirm(first, 'adopt')).status, 'stale');

  state.beforeProcess = async () => {
    delete state.beforeProcess;
    await write(file, original.replace('custom: keep', 'custom: updated'));
  };
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'changed');
  assert.match(await read(file), /custom: updated\n---\nLocal/);
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'imported');
  assert.equal(await read(file), '---\ncustom: updated\n---\nLatest draft\n');
});

for (const choice of ['keep', 'merge']) {
  test(`${choice} preserves frontmatter and persists the pending handback baseline`, async t => {
    const { runtime, file, read, original, createRuntime } = await fixture(t);
    await runtime.prepare('existing', file.path);
    assert.equal((await runtime.confirm(runtime.snapshot().plan, choice, 'Merged\n')).status, 'imported');
    assert.equal(await read(file), choice === 'keep' ? original : original.replace('Local\n', 'Merged\n'));
    assert.equal(runtime.snapshot().matched.pending, true);
    const restarted = createRuntime();
    assert.equal((await restarted.loadBinding()).status, 'linked');
    assert.equal((await restarted.checkBinding()).status, 'checked');
    assert.deepEqual(restarted.snapshot().matched, { localChanged: false, remoteChanged: false, pending: true });
  });
}

test('single active editor rechecks the buffer and refuses a second or deferred target view', async t => {
  const { runtime, file, read, write, original, MarkdownView, leaves, workspace, owner } = await fixture(t);
  const view = new MarkdownView();
  view.file = file;
  view.containerEl = { ownerDocument: { defaultView: owner } };
  let buffer = original;
  let transactions = 0;
  view.editor = {
    getValue: () => buffer, offsetToPos: offset => ({ line: 4, ch: offset }),
    transaction({ changes }) { transactions++; buffer = changes[0].text; },
  };
  view.save = () => write(file, buffer);
  const leaf = { view, getViewState: () => ({ type: 'markdown', state: { file: file.path } }) };
  leaves.push(leaf);
  for (const type of ['backlink', 'outgoing-link', 'outline']) {
    leaves.push({ getViewState: () => ({ type, state: { file: file.path } }) });
  }
  workspace.activeLeaf = leaf;
  await runtime.prepare('existing', file.path);
  buffer = original.replace('Local', 'Unsaved');
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'changed');
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'unsupported-note');
  assert.equal(transactions, 0);
  await view.save();
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'changed');
  leaves.push({ getViewState: leaf.getViewState });
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'unsupported-note');
  assert.equal(transactions, 0);
  leaves.pop();
  assert.equal((await runtime.confirm(runtime.snapshot().plan, 'adopt')).status, 'imported');
  assert.equal(transactions, 1);
  assert.equal(await read(file), '---\ncustom: keep\n---\nWordPress\n');
});
