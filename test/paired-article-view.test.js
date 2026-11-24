'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { createPairedArticleView } = require('../src/paired-article-view');
const { createPairedArticleRuntime } = require('../src/paired-article-runtime');
const { translate } = require('../src/i18n');

class Element {
  constructor(tag, options = {}) {
    this.tag = tag;
    this.textContent = options.text || '';
    this.children = [];
    this.listeners = {};
  }
  get text() { return this.textContent; }
  empty() { this.children = []; }
  createEl(tag, options) {
    const child = new Element(tag, options);
    child.ownerDocument = this.ownerDocument;
    this.children.push(child);
    return child;
  }
  descendants() { return this.children.flatMap(child => [child, ...child.descendants()]); }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  click() { if (!this.disabled) return this.listeners.click(); }
}

class Modal {
  constructor() { this.contentEl = new Element('section'); }
  open() { this.onOpen(); }
  close() { this.onClose(); }
}

const settle = () => new Promise(resolve => setImmediate(resolve));

test('linked note navigation retains the selected article after a missing note or interrupted focus', async () => {
  const View = createPairedArticleView(Modal);
  const selected = { id: 41, title: 'Selected work', status: 'draft' };
  const binding = { post: 41, site: 'site', notePath: 'linked.md', revision: 2, actor: 23 };
  let context = { file: { path: 'source.md' }, leaf: {} };
  const linked = { selected, binding, importStatus: 'open-linked-note' };
  let state = linked;
  let interrupt = false;
  const calls = [];
  const view = new View({}, {
    text: key => key, onClosed() {}, getSelectionContext: () => context,
    openLinkedNote: async (path, stillCurrent) => {
      assert.equal(path, binding.notePath);
      if (interrupt) {
        context = { file: { path: 'other.md' }, leaf: {} };
        view.activeContextChanged();
        assert.equal(stillCurrent(), false);
      }
      return false;
    },
    createRuntime: () => ({
      snapshot: () => ({ status: 'checked', page: 1, items: [selected], unavailableImages: [], ...state }),
      invalidate() { calls.push('invalidate'); state = {}; },
      async listPage() { calls.push('list'); },
      select(item) { assert.equal(item, selected); return true; },
      async checkSelected(expected) { assert.equal(expected, binding); calls.push('check'); state = linked; },
    }),
  });
  view.open();
  await settle();
  const openLinkedNote = () => view.contentEl.descendants().find(child =>
    child.tag === 'button' && child.text === 'article.import-open-linked-note');
  await openLinkedNote().click();
  assert.equal(view.statusEl.text, 'article.import-open-linked-note-failed');
  assert.equal(view.runtime.snapshot().selected, selected);
  assert.deepEqual(calls, ['list']);
  interrupt = true;
  await openLinkedNote().click();
  assert.equal(view.statusEl.text, 'article.import-open-linked-note-failed');
  assert.equal(view.runtime.snapshot().selected, selected);
  assert.ok(!openLinkedNote().disabled);
  assert.deepEqual(calls, ['list', 'invalidate', 'list', 'check']);
});

function fixture() {
  const calls = [];
  const behavior = {};
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const View = createPairedArticleView(Modal);
  const view = new View({}, {
    unassociated: true, text: key => translate('zh-CN', key), onClosed: () => calls.push('closed'),
    createRuntime: () => createPairedArticleRuntime({
      ownerWindow: owner, isOwnerCurrent: () => true,
      getSettings: () => ({ siteUrl: 'https://synthetic.invalid', username: 'author', secretRef: 'ref' }),
      getSelectionContext: () => ({}), getSecret: () => { calls.push('secret'); return 'SYNTHETIC_SECRET'; },
      createClient: () => ({
        probe: async () => { calls.push('probe'); return { site: { id: 'site' }, ownerID: 23 }; },
        async listPosts() {
          calls.push('list');
          await behavior.list?.();
          return { page: 1, totalPages: 1, total: 1,
            items: [{ id: 41, title: '<img src=https://external.invalid onerror=alert(1)>', status: 'draft' },
              { id: 42, title: 'Other work', status: 'draft' }] };
        },
        checkPostChanges: async post => { calls.push('changes'); await behavior.check?.(post); },
        getWork: async post => { calls.push('work'); return { post, workState: 'unmanaged',
          revision: 0, workComparison: 'baseline-required', content: 'PRIVATE_REMOTE_BODY' }; },
      }),
    }),
  });
  const button = label => view.contentEl.descendants().find(child => child.tag === 'button' && child.text === label);
  const text = () => view.contentEl.descendants().map(child => child.text).join('\n');
  return { view, calls, behavior, button, text };
}

test('a qualified preview uses a sandbox and enables the separate publish action after the frame loads', async () => {
  const View = createPairedArticleView(Modal);
  const author = { status: 'preview', version: { title: 'Work title', post: 41, revision: 2 },
    preview: { html: '<p>Remote body</p>', imageUrls: [] } };
  const actions = [];
  const view = new View({}, { text: key => key, onClosed() {}, createRuntime: () => ({
    snapshot: () => ({ status: 'idle', items: [], author, unavailableImages: [] }),
    listPage: async () => ({ status: 'listed' }),
    authorAction: (action, reviewed) => actions.push([action, reviewed]),
  }) });
  view.contentEl.ownerDocument = { createElement: () => ({ content: { querySelectorAll: () => [] } }) };
  view.open();
  await settle();
  const frame = view.bodyEl.children.find(child => child.tag === 'iframe');
  assert.match(frame.srcdoc, /default-src 'none'; img-src 'none'/);
  assert.match(frame.srcdoc, /<p>Remote body<\/p>/);
  const publish = view.bodyEl.children.find(child => child.text === 'article.author-confirm-publish');
  assert.equal(publish.disabled, true);
  publish.click();
  assert.deepEqual(actions, []);
  frame.listeners.load();
  assert.equal(publish.disabled, false);
  await publish.click();
  assert.deepEqual(actions, [['publish', author]]);
});

test('article view loads on open and checks on selection using text only and no baseline claims', async () => {
  const sample = fixture();
  sample.view.open();
  await settle();
  assert.deepEqual(sample.calls, ['secret', 'probe', 'list']);
  assert.match(sample.text(), /当前笔记未关联/);
  const row = sample.view.contentEl.descendants().find(child => child.text.startsWith('41 ·'));
  await row.click();
  assert.ok(!sample.button('检查所选文章'));
  assert.match(sample.text(), /无本地共同基线，需要首次接入/);
  assert.match(sample.text(), /不代表其他系统没有草稿/);
  assert.doesNotMatch(sample.text(), /PRIVATE_REMOTE_BODY|SYNTHETIC_SECRET|已同步|article\./);
  assert.deepEqual(sample.calls.slice(-4), ['secret', 'probe', 'changes', 'work']);
  assert.equal(sample.view.contentEl.children.some(child => ['iframe', 'img', 'a'].includes(child.tag)), false);
  assert.match(row.text, /<img src=https:/);
  assert.equal(Object.hasOwn(row, 'innerHTML'), false);
});

test('article view close and reopen discard a pending first page from the old instance', async () => {
  const sample = fixture();
  let finish;
  let started;
  const entered = new Promise(resolve => { started = resolve; });
  sample.behavior.list = () => { started(); return new Promise(resolve => { finish = resolve; }); };
  sample.view.open();
  await entered;
  assert.equal(typeof finish, 'function');
  sample.view.close();
  sample.behavior.list = undefined;
  sample.view.open();
  await settle();
  const initial = sample.text();
  finish();
  await settle();
  assert.equal(sample.text(), initial);
  assert.equal(sample.view.runtime.snapshot().items.length, 2);
  assert.equal(sample.calls.filter(call => call === 'list').length, 2);
  sample.view.close();
});

test('article view retries a failed list or selection and only the latest row can supply a result', async () => {
  const sample = fixture();
  sample.behavior.list = () => { throw new Error('PRIVATE_LIST_FAILURE'); };
  sample.view.open();
  await settle();
  assert.match(sample.text(), /只读检查未完成/);
  assert.doesNotMatch(sample.text(), /PRIVATE_LIST_FAILURE/);
  sample.behavior.list = undefined;
  await sample.button('重试连接并检查').click();
  const row = id => sample.view.contentEl.descendants().find(child =>
    child.tag === 'button' && child.text.startsWith(`${id} ·`));
  let release;
  sample.behavior.check = post => post === 41 ? new Promise(resolve => { release = resolve; }) :
    Promise.reject(new Error('PRIVATE_CHECK_FAILURE'));
  const old = row(41).click();
  await settle();
  assert.equal(row(42).disabled, false);
  await row(42).click();
  assert.equal(sample.view.runtime.snapshot().selected.id, 42);
  assert.equal(sample.view.runtime.snapshot().result, null);
  assert.doesNotMatch(sample.text(), /PRIVATE_CHECK_FAILURE/);
  sample.behavior.check = undefined;
  await sample.button('检查所选文章').click();
  release();
  await old;
  assert.equal(sample.view.runtime.snapshot().result.post, 42);
  assert.equal(sample.calls.filter(call => call === 'work').length, 1);
});

test('opening the linked note checks only its association and keeps handback explicit', async () => {
  const View = createPairedArticleView(Modal);
  const calls = [];
  const state = { status: 'idle', items: [], unavailableImages: [] };
  const view = new View({}, { notePath: 'linked.md', unassociated: true, text: key => key, onClosed() {},
    createRuntime: () => ({
      snapshot: () => state,
      async loadBinding() {
        calls.push('binding');
        state.binding = { notePath: 'linked.md', post: 42, revision: 1 };
        return { status: 'linked' };
      },
      async checkBinding() {
        calls.push('check');
        state.author = { status: 'local' };
        return state.author;
      },
      authorAction(action) { calls.push(action); },
    }),
  });
  view.open();
  await settle();
  assert.deepEqual(calls, ['binding', 'check']);
  const handback = view.bodyEl.descendants().find(child => child.text === 'article.author-confirm-save');
  await handback.click();
  assert.deepEqual(calls, ['binding', 'check', 'save']);
});

test('article view callback errors become fixed text and invalidation never renders remote errors', async () => {
  const sample = fixture();
  sample.view.open();
  await settle();
  await sample.view.execute(() => { throw new Error('PRIVATE_RESPONSE_SECRET'); });
  assert.equal(sample.view.runtime.snapshot().status, 'stale');
  assert.match(sample.text(), /操作未完成/);
  assert.doesNotMatch(sample.text(), /PRIVATE_RESPONSE_SECRET/);
  sample.view.invalidate();
  sample.view.close();
  assert.equal(sample.view.opened, false);
  assert.equal(sample.view.contentEl.children.length, 0);
});

test('article view late callback rejection cannot dispose or redraw a reopened modal', async () => {
  const sample = fixture();
  sample.view.open();
  await settle();
  let reject;
  const pending = sample.view.execute(() => new Promise((_resolve, failure) => { reject = failure; }));
  sample.view.close();
  sample.view.open();
  await settle();
  const before = sample.text();
  reject(new Error('PRIVATE_LATE_ERROR'));
  await pending;
  assert.equal(sample.view.runtime.snapshot().status, 'listed');
  assert.equal(sample.text(), before);
  sample.view.close();
});
