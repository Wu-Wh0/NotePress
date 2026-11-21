'use strict';

const assert = require('node:assert/strict');
const test = require('node:test');
const { createPairedArticleView } = require('../src/paired-article-view');
const { createPairedArticleRuntime } = require('../src/paired-article-runtime');
const { translate } = require('../src/i18n');

class Element {
  constructor(tag, options = {}) {
    this.tag = tag;
    this.text = options.text || '';
    this.children = [];
    this.listeners = {};
  }
  empty() { this.children = []; }
  createEl(tag, options) { const child = new Element(tag, options); this.children.push(child); return child; }
  descendants() { return this.children.flatMap(child => [child, ...child.descendants()]); }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  click() { if (!this.disabled) return this.listeners.click(); }
}

class Modal {
  constructor() { this.contentEl = new Element('section'); }
  open() { this.onOpen(); }
  close() { this.onClose(); }
}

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
            items: [{ id: 41, title: '<img src=https://external.invalid onerror=alert(1)>', status: 'draft' }] };
        },
        checkPostChanges: async () => { calls.push('changes'); },
        getWork: async () => { calls.push('work'); return { post: 41, workState: 'unmanaged',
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
    authorAction: (action, reviewed) => actions.push([action, reviewed]),
  }) });
  view.contentEl.ownerDocument = { createElement: () => ({ content: { querySelectorAll: () => [] } }) };
  view.open();
  const frame = view.contentEl.children.find(child => child.tag === 'iframe');
  assert.match(frame.srcdoc, /default-src 'none'; img-src 'none'/);
  assert.match(frame.srcdoc, /<p>Remote body<\/p>/);
  const publish = view.contentEl.children.find(child => child.text === 'article.author-confirm-publish');
  assert.equal(publish.disabled, true);
  publish.click();
  assert.deepEqual(actions, []);
  frame.listeners.load();
  assert.equal(publish.disabled, false);
  await publish.click();
  assert.deepEqual(actions, [['publish', author]]);
});

test('article view opens without requests and explicitly lists selects and checks using text only and no baseline claims', async () => {
  const sample = fixture();
  sample.view.open();
  assert.deepEqual(sample.calls, []);
  assert.match(sample.text(), /当前笔记未关联/);
  await sample.button('读取文章列表').click();
  const row = sample.view.contentEl.descendants().find(child => child.text.startsWith('41 ·'));
  await row.click();
  assert.deepEqual(sample.calls, ['secret', 'probe', 'list']);
  await sample.button('检查所选文章').click();
  assert.match(sample.text(), /无本地共同基线，需要首次接入/);
  assert.match(sample.text(), /不代表其他系统没有草稿/);
  assert.doesNotMatch(sample.text(), /PRIVATE_REMOTE_BODY|SYNTHETIC_SECRET|已同步|article\./);
  assert.deepEqual(sample.calls.slice(-4), ['secret', 'probe', 'changes', 'work']);
  assert.equal(sample.view.contentEl.children.some(child => ['iframe', 'img', 'a'].includes(child.tag)), false);
  assert.match(row.text, /<img src=https:/);
  assert.equal(Object.hasOwn(row, 'innerHTML'), false);
});

test('article view close and reopen discard pending callbacks and stale row tokens', async () => {
  const sample = fixture();
  let finish;
  let started;
  const entered = new Promise(resolve => { started = resolve; });
  sample.behavior.list = () => { started(); return new Promise(resolve => { finish = resolve; }); };
  sample.view.open();
  const pending = sample.button('读取文章列表').click();
  await entered;
  assert.equal(typeof finish, 'function');
  sample.view.close();
  sample.view.open();
  const initial = sample.text();
  finish();
  await pending;
  assert.equal(sample.text(), initial);
  assert.deepEqual(sample.view.runtime.snapshot().items, []);
  assert.equal(sample.calls.filter(call => call === 'list').length, 1);
  sample.view.close();
});

test('article view callback errors become fixed text and invalidation never renders remote errors', async () => {
  const sample = fixture();
  sample.view.open();
  await sample.view.execute(() => { throw new Error('PRIVATE_RESPONSE_SECRET'); });
  assert.equal(sample.view.runtime.snapshot().status, 'stale');
  assert.match(sample.text(), /只读检查未完成/);
  assert.doesNotMatch(sample.text(), /PRIVATE_RESPONSE_SECRET/);
  sample.view.invalidate();
  sample.view.close();
  assert.equal(sample.view.opened, false);
  assert.equal(sample.view.contentEl.children.length, 0);
});

test('article view late callback rejection cannot dispose or redraw a reopened modal', async () => {
  const sample = fixture();
  sample.view.open();
  let reject;
  const pending = sample.view.execute(() => new Promise((_resolve, failure) => { reject = failure; }));
  sample.view.close();
  sample.view.open();
  const before = sample.text();
  reject(new Error('PRIVATE_LATE_ERROR'));
  await pending;
  assert.equal(sample.view.runtime.snapshot().status, 'idle');
  assert.equal(sample.text(), before);
  sample.view.close();
});
