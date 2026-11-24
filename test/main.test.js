'use strict';

const assert = require('node:assert/strict');
const Module = require('node:module');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { createPairedJournal } = require('../src/paired-journal');

class FakeElement {
  constructor(tag = 'div', options = {}) {
    this.tagName = tag;
    this.children = [];
    this.attributes = { ...(options.attr || {}) };
    if (options.href) this.attributes.href = options.href;
    this.textContent = options.text || '';
    this.listeners = {};
    this.disabled = false;
    this.srcdoc = '';
    this.style = {};
    this.className = options.cls || '';
  }
  empty() { this.children = []; this.textContent = ''; }
  createDiv(options = {}) { return this.createEl('div', options); }
  createSpan(options = {}) { return this.createEl('span', options); }
  createEl(tag, options = {}) {
    const element = new FakeElement(tag, options);
    this.children.push(element);
    return element;
  }
  setText(text) { this.textContent = String(text); }
  setAttribute(name, value) { this.attributes[name] = String(value); }
  addClass(value) { this.className = [this.className, value].filter(Boolean).join(' '); }
  addEventListener(name, callback) { this.listeners[name] = callback; }
  click() { if (!this.disabled) this.listeners.click?.({ target: this }); }
}

class FakeTFile {
  constructor(pathName, extension = 'md') {
    this.path = pathName;
    this.basename = path.posix.basename(pathName, `.${extension}`);
    this.extension = extension;
    this.stat = { size: 0, mtime: 1 };
  }
}

class FakePlugin {
  constructor(app, manifest) {
    this.app = app;
    this.manifest = manifest;
    this.registeredEvents = [];
  }
  async loadData() { return { siteUrl: 'https://blog.example', username: 'writer', secretRef: 'saved-ref', password: 'DO_NOT_KEEP' }; }
  async saveData(value) { this.savedData = value; }
  registerEvent(event) { this.registeredEvents.push(event); }
  register(callback) { (this.cleanups ||= []).push(callback); }
  registerView(type, factory) { this.viewType = type; this.viewFactory = factory; }
  addRibbonIcon(icon, label, callback) { this.ribbon = { icon, label, callback }; return new FakeElement('button', { attr: { 'aria-label': label, title: label } }); }
  addCommand(command) { this.commands ||= []; this.commands.push(command); if (!this.command) this.command = command; }
  removeCommand(id) { this.commands = (this.commands || []).filter(command => command.id !== id); }
  addSettingTab(tab) { this.settingsTab = tab; }
}

class FakeItemView {
  constructor(leaf) {
    this.leaf = leaf;
    this.contentEl = new FakeElement('section');
  }
}

class FakePluginSettingTab {
  constructor(app, plugin) { this.app = app; this.plugin = plugin; this.containerEl = new FakeElement('section'); }
}
class FakeModal {
  constructor(app) { this.app = app; this.contentEl = new FakeElement('section'); FakeModal.last = this; }
  open() { this.onOpen(); }
  close() { this.closed = true; this.onClose?.(); }
}

const settingComponents = [];
class FakeSetting {
  constructor(container) { this.container = container; settingComponents.push(this); }
  setName(value) { this.name = value; return this; }
  setDesc(value) { this.desc = value; return this; }
  addText(callback) {
    const component = { value: '', setPlaceholder(value) { this.placeholder = value; return this; }, setValue(value) { this.value = value; return this; }, onChange(callback) { this.change = callback; return this; } };
    callback(component); this.textComponent = component; return this;
  }
  addComponent(callback) { const element = new FakeElement(); callback(element); this.customComponent = element.component; return this; }
  addButton(callback) {
    const component = { setButtonText(value) { this.text = value; return this; }, onClick(callback) { this.click = callback; return this; } };
    callback(component); this.buttonComponent = component; return this;
  }
  addDropdown(callback) {
    const component = {
      options: {},
      addOption(value, label) { this.options[value] = label; return this; },
      setValue(value) { this.value = value; return this; },
      onChange(callback) { this.change = callback; return this; },
    };
    callback(component); this.dropdownComponent = component; return this;
  }
}

class FakeSecretComponent {
  constructor(app, element) { this.app = app; this.element = element; element.component = this; }
  setValue(value) { this.value = value; return this; }
  onChange(callback) { this.change = callback; return this; }
}

class FakeMarkdownView {}
class FakeFileSystemAdapter {
  constructor(basePath = 'C:/synthetic-vault') { this.basePath = basePath; }
  getBasePath() { return this.basePath; }
}
const notices = [];
class FakeNotice { constructor(message) { notices.push(message); } }
const fakeObsidian = {
  Plugin: FakePlugin, ItemView: FakeItemView, PluginSettingTab: FakePluginSettingTab, Setting: FakeSetting,
  SecretComponent: FakeSecretComponent, MarkdownView: FakeMarkdownView, TFile: FakeTFile,
  FileSystemAdapter: FakeFileSystemAdapter, Notice: FakeNotice,
  Modal: FakeModal,
};

test('selected article commands open a native modal, refuse an unavailable owner and invalidate on host events', async () => {
  const Main = loadMainWithSyntheticModules();
  const { app, listeners, note } = makeApp();
  let secretReads = 0;
  app.secretStorage.getSecret = () => { secretReads++; throw new Error('must remain lazy'); };
  const plugin = new Main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const saves = plugin.savedData;
  const command = plugin.commands.find(item => item.id === 'check-current-paired-article');
  assert.equal(command.name, '检查当前笔记关联文章');
  command.callback();
  const modal = plugin.articleModal;
  assert.equal(modal.unassociated, true);
  assert.equal(modal.runtime.snapshot().status, 'unavailable');
  assert.equal(secretReads, 0);
  listeners.workspace['active-leaf-change']();
  assert.equal(modal.runtime.snapshot().status, 'unavailable');
  app.workspace.activeLeaf = {};
  listeners.workspace['active-leaf-change']();
  assert.equal(modal.runtime.snapshot().status, 'stale');
  await plugin.updateLocale('en');
  assert.equal(plugin.commands.find(item => item.id === 'select-paired-article').name, 'Select article and check');
  assert.equal(plugin.commands.filter(item => item.id === 'recover-paired-operation').length, 1);
  assert.ok(modal.contentEl.children.some(element => element.textContent === 'Article check'));
  await plugin.updateSetting('username', 'changed-author');
  assert.equal(modal.runtime.snapshot().result, null);
  assert.equal(secretReads, 0);
  assert.equal(plugin.getJournalStore(), null);
  assert.equal(saves.siteUrl, plugin.settings.siteUrl);
  const nextFile = new FakeTFile('next.md');
  app.workspace.getActiveFile = () => nextFile;
  plugin.commands.find(item => item.id === 'select-paired-article').callback();
  const nextModal = plugin.articleModal;
  listeners.workspace['editor-change']({}, { file: nextFile });
  assert.equal(nextModal.runtime.snapshot().status, 'stale');
  nextModal.close();
  assert.equal(plugin.articleModal, null);
  assert.equal(modal.opened, false);
  plugin.openArticleCheck();
  await plugin.onunload();
  assert.equal(plugin.articleModal, null);
  assert.equal(secretReads, 0);
  assert.equal(note.path, 'Drafts/post.md');
  notices.length = 0;
});

test('selected article host injects reader trust without borrowing recovery clients or journal storage', async () => {
  const Main = loadMainWithSyntheticModules();
  const { app, listeners } = makeApp();
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' },
    addEventListener() {}, removeEventListener() {} };
  owner.window = owner;
  owner.document = { defaultView: owner };
  app.workspace.containerEl = { ownerDocument: { defaultView: owner } };
  app.secretStorage.getSecret = () => 'SYNTHETIC_SECRET';
  const calls = [];
  let options;
  const plugin = new Main(app, { id: 'synthetic-wordpress' }, {
    createClient: () => { throw new Error('recovery client must not be borrowed'); },
    createJournal: () => { throw new Error('journal must not be opened'); },
  }, {
    trustedCa: { siteUrl: 'https://blog.example', certificate: Buffer.from('SYNTHETIC_CA') },
    createClient: supplied => {
      options = supplied;
      return {
        probe: async () => ({ site: { id: 'synthetic-site' }, ownerID: 23 }),
        listPosts: async () => ({ page: 1, totalPages: 1, total: 1,
          items: [{ id: 41, title: 'synthetic', status: 'draft' }] }),
        checkPostChanges: async post => { calls.push(['changes', post]); },
        getWork: async post => { calls.push(['work', post]); return {
          post, workState: 'unmanaged', revision: 0, workComparison: 'baseline-required' }; },
      };
    },
  });
  await plugin.onload();
  plugin.getPairedDataDirectory = async () => path.join(__dirname, 'fixtures', 'empty-association-directory');
  const selectedNote = new FakeTFile('different.md');
  app.workspace.getActiveFile = () => selectedNote;
  plugin.commands.find(command => command.id === 'select-paired-article').callback();
  const modal = plugin.articleModal;
  await new Promise(resolve => setImmediate(resolve));
  const row = modal.bodyEl.children.find(element => element.tagName === 'details').children
    .find(element => element.className === 'notepress-article-results').children[0];
  await row.listeners.click();
  assert.deepEqual(calls, [['changes', 41], ['work', 41]]);
  assert.equal(options.trustedCa.toString(), 'SYNTHETIC_CA');
  assert.equal(modal.runtime.snapshot().status, 'checked');
  app.workspace.getActiveFile = () => null;
  listeners.vault.delete(selectedNote);
  assert.equal(modal.runtime.snapshot().status, 'stale');
  await plugin.onunload();
  assert.equal(plugin.articleModal, null);
  notices.length = 0;
});

function loadMainWithSyntheticModules() {
  const entry = require.resolve('../src/main');
  delete require.cache[entry];
  const originalLoad = Module._load;
  const stubs = {
    obsidian: fakeObsidian,
    './article': {
      extractImageReferences: () => [],
      renderArticle: ({ title }) => ({ blocked: false, html: `<article><h1>${title}</h1><a href="https://outside.example">link</a></article>`, bodyHtml: '<p>test</p>', issues: [] }),
    },
    './wordpress-client': { createWordPressClient: () => { throw new Error('should not create on preview'); } },
    './publisher': { createPublisher: () => { throw new Error('should not create on preview'); } },
  };
  Module._load = function patched(request, parent, isMain) {
    if (parent?.filename === entry && Object.hasOwn(stubs, request)) return stubs[request];
    return originalLoad.call(this, request, parent, isMain);
  };
  try { return require(entry); }
  finally { Module._load = originalLoad; }
}

function makeApp(basePath = 'C:/synthetic-vault') {
  const note = new FakeTFile('Drafts/post.md');
  const listeners = { workspace: {}, vault: {} };
  const markdownView = { file: note, editor: { getValue: () => '# Preview body' } };
  const leaves = [];
  let createdLeafCount = 0;
  let workspace;
  const createLeaf = () => ({
    async setViewState(state) {
      await workspace.beforeSetViewState?.(this, state);
      this.state = state;
      if (!leaves.includes(this)) leaves.push(this);
    },
  });
  workspace = {
    getActiveFile: () => note,
    getActiveViewOfType: () => markdownView,
    on(name, callback) { listeners.workspace[name] = callback; return { name }; },
    getLeavesOfType: (type) => leaves.filter(leaf => leaf.state?.type === type),
    getRightLeaf: () => null,
    getLeaf: () => { createdLeafCount++; return createLeaf(); },
    get createdLeafCount() { return createdLeafCount; },
    async revealLeaf(leaf) { this.revealed = leaf; },
  };
  return {
    note, listeners,
    app: {
      workspace,
      vault: {
        adapter: new FakeFileSystemAdapter(basePath),
        configDir: '.obsidian',
        cachedRead: async () => { throw new Error('cachedRead should not be used for active editor'); },
        readBinary: async () => new ArrayBuffer(0),
        getAbstractFileByPath: () => null,
        on(name, callback) { listeners.vault[name] = callback; return { name }; },
      },
      metadataCache: { getFirstLinkpathDest: () => null },
      secretStorage: { getSecret: (reference) => reference === 'saved-ref' ? 'synthetic-only' : null },
    },
  };
}

function makeMigrationFixture(t) {
  const scratch = process.env.WORDPRESS_TEST_SCRATCH || os.tmpdir();
  fs.mkdirSync(scratch, { recursive: true });
  const vaultPath = fs.realpathSync.native(fs.mkdtempSync(path.join(scratch, 'notepress-migration-')));
  t.after(() => fs.rmSync(vaultPath, { recursive: true, force: true }));
  const plugins = path.join(vaultPath, '.obsidian', 'plugins');
  return {
    vaultPath,
    plugins,
    legacy: path.join(plugins, 'wordpress-publisher'),
    current: path.join(plugins, 'notepress'),
    legacyJournal: path.join(plugins, 'wordpress-publisher', 'journal'),
    currentJournal: path.join(plugins, 'notepress', 'journal'),
  };
}

function attachMainWindow(app) {
  const listeners = {};
  const locks = {
    async request(name, options, callback) {
      assert.equal(this, locks);
      return callback({ name });
    },
  };
  const owner = { closed: false, navigator: { locks }, location: { href: 'app://obsidian.md/index.html' },
    addEventListener(name, callback) { listeners[name] = callback; },
    removeEventListener(name) { delete listeners[name]; } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  app.workspace.containerEl = { ownerDocument: owner.document };
  return { owner, listeners };
}

test('native paired command button and connection share the runtime without an active Markdown note or automatic requests', async context => {
  const paths = makeMigrationFixture(context);
  const Main = loadMainWithSyntheticModules();
  const { app } = makeApp(paths.vaultPath);
  const { owner } = attachMainWindow(app);
  app.workspace.getActiveFile = () => null;
  app.workspace.getActiveViewOfType = () => null;
  const calls = [];
  let journal;
  const site = 'np-home-sha256:' + 'a'.repeat(64);
  const intent = { action: 'save-work', post: 41, operation_id: 'SIMULATED-original',
    request_hash: 'b'.repeat(64), note_id: 'c'.repeat(64), local_representation_hash: 'd'.repeat(64) };
  const plugin = new Main(app, { id: 'notepress' }, {
    createClient: () => ({
      async probe() { calls.push('probe'); return { site: { id: site }, ownerID: 7 }; },
      async getOperation(...args) {
        calls.push(args);
        return { schema: 'np-work-result-v1', action: intent.action, site, actor: 7, post: intent.post,
          operation_id: intent.operation_id, request_hash: intent.request_hash, content: 'DO-NOT-DISPLAY-CONTENT' };
      },
    }),
    createJournal: options => { journal = createPairedJournal(options); return journal; },
  });
  await plugin.onload();
  assert.deepEqual(calls, []);
  assert.equal(plugin.pairedRuntime, undefined);
  assert.equal(plugin.client, undefined);
  assert.equal(fs.existsSync(path.join(paths.currentJournal, 'paired')), false);
  const command = plugin.commands.find(item => item.id === 'recover-paired-operation');
  assert.deepEqual(await command.callback(), { status: 'empty' });
  assert.equal(notices.at(-1), plugin.text('paired.empty'));
  await journal.withLock(lease => lease.reserve(intent));
  const view = plugin.viewFactory({});
  await view.onOpen();
  assert.equal(view.recoveryButton.disabled, false);
  const oldAction = plugin.runPairedAction.bind(plugin);
  let buttonAction;
  plugin.runPairedAction = action => { buttonAction = oldAction(action); return buttonAction; };
  view.recoveryButton.click();
  assert.deepEqual(await buttonAction, { status: 'confirmed' });
  assert.deepEqual(calls.filter(Array.isArray), [[intent.post, intent.operation_id, intent.request_hash]]);
  assert.equal((await journal.load()).slot.state, 'confirmed');
  assert.equal((await journal.load()).generation, 2);
  assert.equal(plugin.lastPreview === null || !JSON.stringify(plugin.lastPreview).includes('DO-NOT-DISPLAY-CONTENT'), true);
  assert.doesNotMatch(notices.join('\n'), /DO-NOT-DISPLAY-CONTENT|SIMULATED-original|[b-d]{64}/u);
  plugin.settingsTab.display();
  await settingComponents.filter(item => item.name === '连接测试').at(-1).buttonComponent.click();
  assert.equal(notices.at(-1), plugin.text('paired.connected'));
  assert.equal((await journal.load()).generation, 2);
  owner.closed = true;
  const before = calls.length;
  assert.deepEqual(await command.callback(), { status: 'unavailable' });
  assert.equal(calls.length, before);
  await plugin.onunload();
  notices.length = 0;
});

test('native recovery suppresses late UI results and further dispatch after settings selection owner and unload changes', async context => {
  for (const change of ['settings', 'secretRef', 'selection', 'owner', 'unload']) {
    const paths = makeMigrationFixture(context);
    const Main = loadMainWithSyntheticModules();
    const { app, listeners } = makeApp(paths.vaultPath);
    const windowState = attachMainWindow(app);
    let release;
    let entered;
    const gate = new Promise(resolve => { release = resolve; });
    const started = new Promise(resolve => { entered = resolve; });
    let options;
    let queries = 0;
    const plugin = new Main(app, { id: 'notepress' }, {
      createClient: value => {
        options = value;
        return { async probe() { entered(); await gate; return { site: { id: 'np-home-sha256:' + 'a'.repeat(64) }, ownerID: 7 }; } };
      },
      createJournal: () => { queries++; throw new Error('late journal creation'); },
    });
    await plugin.onload();
    const before = notices.length;
    const running = plugin.runPairedAction('recover');
    await started;
    assert.deepEqual(await plugin.runPairedAction('recover'), { status: 'busy' });
    if (change === 'settings') await plugin.updateSetting('siteUrl', 'https://other.invalid');
    if (change === 'secretRef') await plugin.updateSetting('secretRef', 'next-ref');
    if (change === 'selection') listeners.workspace['active-leaf-change']();
    if (change === 'owner') windowState.listeners.pagehide();
    if (change === 'unload') await plugin.onunload();
    release();
    assert.deepEqual(await running, { status: 'stale' }, change);
    assert.equal(options.signal.aborted, true, change);
    assert.equal(queries, 0, change);
    assert.equal(notices.length, before, change);
    assert.equal(fs.existsSync(path.join(paths.currentJournal, 'paired')), false);
    if (change !== 'unload') await plugin.onunload();
  }
});

for (const lifecycle of ['invalidated', 'reattached', 'unloaded']) {
  test(`stale recovery releases its busy state after preview refresh with the view ${lifecycle}`, async context => {
    const paths = makeMigrationFixture(context);
    const Main = loadMainWithSyntheticModules();
    const { app, listeners } = makeApp(paths.vaultPath);
    attachMainWindow(app);
    let release;
    let entered;
    const gate = new Promise(resolve => { release = resolve; });
    const started = new Promise(resolve => { entered = resolve; });
    let probes = 0;
    let journals = 0;
    const plugin = new Main(app, { id: 'notepress' }, {
      createClient: () => ({
        async probe() {
          probes++;
          entered();
          await gate;
          return { site: { id: 'np-home-sha256:' + 'a'.repeat(64) }, ownerID: 7 };
        },
      }),
      createJournal: () => { journals++; throw new Error('stale recovery reached the journal'); },
    });
    let running;
    context.after(async () => {
      release();
      await running;
      if (!plugin.unloaded) await plugin.onunload();
      notices.length = 0;
    });
    await plugin.onload();
    const originalView = plugin.viewFactory({});
    await originalView.onOpen();
    running = plugin.runPairedAction('recover');
    await started;
    assert.equal(originalView.recoveryButton.disabled, true);
    listeners.workspace['active-leaf-change']();
    clearTimeout(plugin.refreshTimer);
    plugin.refreshTimer = null;
    await plugin.controller.refresh();
    assert.equal(originalView.busy, false);
    assert.equal(originalView.recoveryButton.disabled, true);
    let destroyedTouches = 0;
    if (lifecycle === 'reattached') {
      await originalView.onClose();
      originalView.setBusy = () => { destroyedTouches++; };
      const replacement = plugin.viewFactory({});
      await replacement.onOpen();
      clearTimeout(plugin.refreshTimer);
      plugin.refreshTimer = null;
      await plugin.controller.refresh();
      assert.equal(replacement.recoveryButton.disabled, true);
    }
    assert.equal(plugin.recoveryBusy, true);
    assert.deepEqual(await plugin.runPairedAction('recover'), { status: 'busy' });
    const liveView = plugin.currentView;
    const preview = plugin.lastPreview;
    const beforeNotices = notices.length;
    let finishUpdates = 0;
    const setBusy = liveView.setBusy.bind(liveView);
    liveView.setBusy = busy => { finishUpdates++; setBusy(busy); };
    if (lifecycle === 'unloaded') {
      await plugin.onunload();
      await originalView.onClose();
      originalView.setBusy = () => { destroyedTouches++; };
      finishUpdates = 0;
    }
    release();
    assert.deepEqual(await running, { status: 'stale' });
    assert.equal(plugin.recoveryBusy, false);
    assert.equal(probes, 1);
    assert.equal(journals, 0);
    assert.equal(notices.length, beforeNotices);
    assert.equal(plugin.lastPreview, preview);
    assert.equal(destroyedTouches, 0);
    assert.equal(finishUpdates, lifecycle === 'unloaded' ? 0 : 1);
    if (lifecycle === 'unloaded') {
      assert.equal(plugin.currentView, null);
    } else {
      assert.equal(plugin.currentView, liveView);
      assert.equal(liveView.busy, false);
      assert.equal(liveView.recoveryButton.disabled, false);
    }
  });
}

test('paired journal directory stays inside a validated native plugin path and rejects traversal and regular-file targets', async context => {
  const paths = makeMigrationFixture(context);
  const Main = loadMainWithSyntheticModules();
  const { app } = makeApp(paths.vaultPath);
  const plugin = new Main(app, { id: 'notepress' });
  await plugin.onload();
  const expected = path.join(paths.currentJournal, 'paired');
  assert.equal(await plugin.getPairedJournalDirectory(), expected);
  assert.equal(fs.existsSync(expected), false);
  app.vault.configDir = '../outside';
  assert.equal(await plugin.getPairedJournalDirectory(), null);
  app.vault.configDir = '.obsidian';
  plugin.manifest.id = '../other-plugin';
  assert.equal(await plugin.getPairedJournalDirectory(), null);
  plugin.manifest.id = 'notepress';
  fs.mkdirSync(path.dirname(expected), { recursive: true });
  fs.writeFileSync(expected, 'protected non-directory');
  assert.equal(await plugin.getPairedJournalDirectory(), null);
  assert.equal(fs.readFileSync(expected, 'utf8'), 'protected non-directory');
  const adapter = app.vault.adapter;
  app.vault.adapter = { getBasePath: () => paths.vaultPath };
  assert.equal(await plugin.getPairedJournalDirectory(), null);
  app.vault.adapter = adapter;
  await plugin.onunload();
});

test('NotePress blocks legacy journal state without reading it or creating a new journal', async (t) => {
  const paths = makeMigrationFixture(t);
  fs.mkdirSync(paths.legacyJournal, { recursive: true });
  const oldData = Buffer.from('{"secretRef":"synthetic-legacy-reference"}');
  const oldJournal = Buffer.from('{"journal":"preserve-these-bytes"}');
  fs.writeFileSync(path.join(paths.legacy, 'data.json'), oldData);
  fs.writeFileSync(path.join(paths.legacyJournal, 'journal-synthetic.json'), oldJournal);

  const main = loadMainWithSyntheticModules();
  const { app } = makeApp(paths.vaultPath);
  let secretReads = 0;
  app.secretStorage.getSecret = () => { secretReads += 1; return 'synthetic-only'; };
  const plugin = new main(app, { id: 'notepress' });
  let settingsReads = 0;
  plugin.loadData = async () => { settingsReads += 1; throw new Error('settings must not be loaded during migration guard'); };
  const fsPromises = require('node:fs/promises');
  const originalReadFile = fsPromises.readFile;
  let legacyContentReads = 0;
  fsPromises.readFile = async (filename, ...args) => {
    if (path.resolve(String(filename)).startsWith(path.resolve(paths.legacy))) {
      legacyContentReads += 1;
      throw new Error('legacy file contents must not be read');
    }
    return originalReadFile(filename, ...args);
  };
  try {
    await plugin.onload();
    await plugin.styleRefresh;
    await plugin.controller.refresh();
    assert.equal(plugin.lastPreview.canPublish, false);
    assert.equal(plugin.lastPreview.issues[0].code, 'legacy_install_migration');
    assert.match(plugin.lastPreview.issues[0].message, /wordpress-publisher|迁移|migration/i);
    assert.equal(plugin.getJournalStore(plugin.settings), null);
    const result = await plugin.controller.publish();
    assert.equal(result.status, 'blocked');
    assert.equal(result.reason, 'paired-write-closed');
    await plugin.runAction('publish');
    assert.match(notices.at(-1), /wordpress-publisher|迁移|migration/i);
  } finally {
    fsPromises.readFile = originalReadFile;
    await plugin.onunload();
    notices.length = 0;
  }
  assert.equal(legacyContentReads, 0);
  assert.equal(settingsReads, 0);
  assert.equal(secretReads, 0);
  assert.equal(fs.existsSync(paths.currentJournal), false);
  assert.deepEqual(fs.readFileSync(path.join(paths.legacy, 'data.json')), oldData);
  assert.deepEqual(fs.readFileSync(path.join(paths.legacyJournal, 'journal-synthetic.json')), oldJournal);
});

test('NotePress preserves settings and migration files when settings change during a directory conflict', async (t) => {
  const paths = makeMigrationFixture(t);
  fs.mkdirSync(paths.legacyJournal, { recursive: true });
  fs.mkdirSync(paths.currentJournal, { recursive: true });
  const oldData = Buffer.from('{"legacy":"preserve"}');
  const oldJournal = Buffer.from('{"journal":"legacy"}');
  const currentData = Buffer.from('{"siteUrl":"https://saved.example","username":"saved-writer","secretRef":"saved-ref","uiLanguage":"en"}');
  const currentJournal = Buffer.from('{"journal":"current-preserve"}');
  const currentPackage = Buffer.from('synthetic NotePress bundle');
  const oldDataPath = path.join(paths.legacy, 'data.json');
  const oldJournalPath = path.join(paths.legacyJournal, 'journal-legacy.json');
  const currentDataPath = path.join(paths.current, 'data.json');
  const currentJournalPath = path.join(paths.currentJournal, 'journal-current.json');
  fs.writeFileSync(oldDataPath, oldData);
  fs.writeFileSync(oldJournalPath, oldJournal);
  fs.writeFileSync(currentDataPath, currentData);
  fs.writeFileSync(currentJournalPath, currentJournal);
  fs.writeFileSync(path.join(paths.current, 'main.js'), currentPackage);

  const main = loadMainWithSyntheticModules();
  const { app } = makeApp(paths.vaultPath);
  const plugin = new main(app, { id: 'notepress' });
  let saveCalls = 0;
  plugin.saveData = async (value) => {
    saveCalls += 1;
    fs.writeFileSync(currentDataPath, JSON.stringify(value));
  };
  await plugin.onload();
  await plugin.styleRefresh;
  await plugin.controller.refresh();
  assert.equal(plugin.lastPreview.canPublish, false);
  assert.equal(plugin.lastPreview.issues[0].code, 'legacy_install_migration');
  assert.equal(plugin.getJournalStore(plugin.settings), null);
  const originalSettings = { ...plugin.settings };
  const initialNoticeCount = notices.length;

  await plugin.updateSetting('username', 'changed-writer');
  assert.equal(notices.length, initialNoticeCount + 1);
  assert.match(notices.at(-1), /README/i);
  await plugin.updateLocale('en');
  assert.equal(notices.length, initialNoticeCount + 2);

  assert.equal(saveCalls, 0);
  assert.deepEqual(plugin.settings, originalSettings);
  assert.match(notices.at(-1), /README/i);
  assert.deepEqual(fs.readFileSync(oldDataPath), oldData);
  assert.deepEqual(fs.readFileSync(oldJournalPath), oldJournal);
  assert.deepEqual(fs.readFileSync(currentDataPath), currentData);
  assert.deepEqual(fs.readFileSync(currentJournalPath), currentJournal);
  assert.deepEqual(fs.readFileSync(path.join(paths.current, 'main.js')), currentPackage);
  await plugin.onunload();
  notices.length = 0;
});

test('NotePress without legacy state keeps old journal access closed', async (t) => {
  const paths = makeMigrationFixture(t);
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp(paths.vaultPath);
  const plugin = new main(app, { id: 'notepress' });
  await plugin.onload();
  const diagnostic = () => {
    const state = plugin.legacyInstallState || {};
    const reasons = ['clean', 'not-notepress', 'unsupported-adapter', 'conflict', 'legacy-data', 'unsafe-state'];
    const canonical = value => process.platform === 'win32' ? path.resolve(value).toLowerCase() : path.resolve(value);
    const ancestors = [];
    for (let current = paths.vaultPath; ; current = path.dirname(current)) {
      try {
        const stat = fs.lstatSync(current);
        const realpath = fs.realpathSync.native(current);
        ancestors.push({ path: current, isDirectory: stat.isDirectory(), isSymbolicLink: stat.isSymbolicLink(),
          mode: stat.mode, dev: stat.dev, ino: stat.ino, realpath, realpathMatches: canonical(realpath) === canonical(current) });
      } catch (error) { ancestors.push({ path: current, error: error.code || 'unknown' }); }
      if (path.dirname(current) === current) break;
    }
    return JSON.stringify({
      legacyInstallState: { blocked: typeof state.blocked === 'boolean' ? state.blocked : null,
        reason: reasons.includes(state.reason) ? state.reason : typeof state.reason === 'string' ? 'other' : null },
      settingsFieldPresence: Object.fromEntries(['siteUrl', 'username', 'secretRef', 'previewCssPath', 'uiLanguage']
        .map(key => [key, Object.hasOwn(plugin.settings || {}, key)])),
      vaultPath: paths.vaultPath, ancestors,
    });
  };
  assert.equal(plugin.legacyInstallState?.blocked, false,
    plugin.legacyInstallState?.blocked === false ? undefined : diagnostic());
  const store = plugin.getJournalStore(plugin.settings);
  assert.equal(store, null, diagnostic());
  await plugin.onunload();
});

test('openPreview coalesces concurrent opens and reveals the existing preview leaf', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();

  const pendingOpens = [];
  app.workspace.beforeSetViewState = () => new Promise(resolve => { pendingOpens.push(resolve); });
  const firstOpen = plugin.openPreview();
  const concurrentOpen = plugin.openPreview();
  const createdBeforeOpenCompletes = app.workspace.createdLeafCount;
  pendingOpens.forEach(resolve => resolve());
  await Promise.all([firstOpen, concurrentOpen]);
  assert.equal(createdBeforeOpenCompletes, 1);

  app.workspace.beforeSetViewState = null;
  const existingLeaf = app.workspace.revealed;
  await plugin.openPreview();
  assert.equal(app.workspace.createdLeafCount, 1);
  assert.equal(app.workspace.revealed, existingLeaf);
  await plugin.onunload();
});

test('native rename preserves local preview but old restore UI and direct calls cannot bind', async () => {
  const main = loadMainWithSyntheticModules();
  const { app, note, listeners } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const calls = [];
  plugin.controller.noteRenamed = async (file, oldPath) => { calls.push([file, oldPath]); return true; };
  plugin.controller.proposedOldPath = () => 'Drafts/post.md';
  plugin.controller.restoreAssociation = async oldPath => { calls.push(['restore', oldPath]); throw new Error('must not bind'); };
  note.path = 'Drafts/moved.md';
  listeners.vault.rename(note, 'Drafts/post.md');
  await Promise.resolve();
  assert.deepEqual(calls[0], [note, 'Drafts/post.md']);
  const view = plugin.viewFactory({});
  await view.onOpen();
  view.update({ html: '<p>test</p>', canRestore: true, canPublish: false });
  assert.equal(view.restoreButton.hidden, true);
  assert.equal(view.restoreButton.disabled, true);
  view.restoreButton.click();
  assert.deepEqual(await plugin.openRestoreModal(), { status: 'blocked', reason: 'paired-write-closed' });
  assert.equal(plugin.commands.some(command => command.id === 'restore-published-association'), false);
  assert.equal(calls.filter(call => call[0] === 'restore').length, 0);
  await plugin.onunload();
  notices.length = 0;
});

test('direct legacy action dispatch remains blocked after selection changes and forged ready previews', async () => {
  const main = loadMainWithSyntheticModules();
  const { app, note, listeners } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  let bindings = 0;
  plugin.getJournalStore = () => { bindings += 1; throw new Error('should not bind'); };
  let writes = 0;
  plugin.controller.publish = async () => { writes++; };
  plugin.controller.checkStatus = async () => { writes++; };
  plugin.controller.restoreAssociation = async () => { writes++; };
  plugin.lastPreview = { canPublish: true, needsCheck: false, canRestore: true };
  app.workspace.getActiveFile = () => new FakeTFile('Drafts/other.md');
  listeners.workspace['active-leaf-change']();
  for (const action of ['publish', 'checkStatus', 'restoreAssociation', 'unknown']) {
    assert.deepEqual(await plugin.runAction(action), { status: 'blocked', reason: 'paired-write-closed' });
  }
  await plugin.openRestoreModal();
  assert.equal(writes, 0);
  assert.equal(bindings, 0);
  await plugin.onunload();
  notices.length = 0;
});

test('CommonJS plugin entry registers native preview, command, settings, and a sandboxed no-network frame', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();

  assert.equal(plugin.viewType, main.VIEW_TYPE);
  assert.equal(plugin.ribbon.label, '打开博客预览');
  assert.equal(plugin.command.id, 'open-blog-preview');
  assert.deepEqual(plugin.settings, { siteUrl: 'https://blog.example', username: 'writer', secretRef: 'saved-ref', uiLanguage: 'zh-CN' });
  assert.deepEqual(plugin.savedData, { siteUrl: 'https://blog.example', username: 'writer', secretRef: 'saved-ref', uiLanguage: 'zh-CN' });
  assert.equal(Object.hasOwn(plugin.settings, 'password'), false);
  const realAdapter = app.vault.adapter;
  app.vault.adapter = { getBasePath: () => 'C:/unsafe-fake-adapter' };
  assert.equal(plugin.getJournalStore(plugin.settings), null);
  app.vault.adapter = realAdapter;
  await plugin.updateSetting('username', 'writer-updated');
  assert.deepEqual(plugin.savedData, { siteUrl: 'https://blog.example', username: 'writer-updated', secretRef: 'saved-ref', uiLanguage: 'zh-CN' });

  plugin.settingsTab.display();
  const languageSetting = settingComponents.filter(setting => setting.name === '界面语言').at(-1);
  assert.deepEqual(languageSetting.dropdownComponent.options, { 'zh-CN': '简体中文', en: 'English' });
  assert.equal(languageSetting.dropdownComponent.value, 'zh-CN');
  assert.ok(settingComponents.some((setting) => setting.customComponent instanceof FakeSecretComponent));
  assert.equal(settingComponents.find((setting) => setting.customComponent instanceof FakeSecretComponent).customComponent.value, 'saved-ref');

  const view = plugin.viewFactory({});
  await view.onOpen();
  await new Promise((resolve) => setTimeout(resolve, 190));
  assert.equal(view.frame.attributes.sandbox, '');
  assert.match(view.frame.srcdoc, /default-src 'none'/);
  assert.match(view.frame.srcdoc, /img-src blob: data:/);
  assert.match(view.frame.srcdoc, /frame-src 'none'/);
  assert.doesNotMatch(view.frame.srcdoc, /<script\b/i);
  assert.doesNotMatch(view.frame.srcdoc, /href="https:\/\/outside\.example"/);
  assert.equal(view.articleButton.disabled, false);
  assert.equal(view.articleButton.textContent, '检查当前笔记关联文章');
  assert.equal(view.checkButton.disabled, true);
  assert.equal(notices.length, 0);

  view.update({ html: '<p>synthetic</p>', siteUrl: 'https://blog.example', canPublish: false, needsCheck: true, manualRequired: true });
  assert.equal(view.articleButton.disabled, false);
  assert.equal(view.checkButton.disabled, true);
  assert.match(view.infoEl.children.map(child => child.textContent).join(''), /人工核对/);

  await view.onClose();
  await plugin.onunload();
});

test('preview uses a panel-sized frame and one toolbar without a permanently disabled check action', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const view = plugin.viewFactory({});
  await view.onOpen();
  assert.equal(view.frame.style.height || '', '');
  assert.equal(view.frame.style.minHeight || '', '');
  assert.match(view.contentEl.className, /native-wordpress-preview/);
  const toolbar = view.contentEl.children.find(child => child.className === 'native-wordpress-toolbar');
  assert.ok(toolbar.children.includes(view.infoEl));
  view.update({ html: '<p>ready</p>', canPublish: true, siteUrl: 'https://blog.example' });
  assert.equal(view.checkButton.hidden, true);
  view.update({ html: '<p>pending</p>', canPublish: false, needsCheck: true, siteUrl: 'https://blog.example' });
  assert.equal(view.checkButton.hidden, true);
  assert.equal(view.checkButton.disabled, true);
  assert.equal(view.recoveryButton.disabled, false);
  view.update({ html: '<p>manual</p>', needsCheck: true, manualRequired: true, siteUrl: 'https://blog.example' });
  assert.equal(view.checkButton.hidden, true);
  assert.equal(view.articleButton.disabled, false);
  let opened;
  plugin.openArticleCheck = current => { opened = current; };
  view.articleButton.listeners.click();
  assert.equal(opened, true);
  await view.onClose();
  await plugin.onunload();
});

test('connection settings immediately invalidate displayed publication while save is pending', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const view = plugin.viewFactory({});
  await view.onOpen();
  await plugin.controller.refresh();
  assert.equal(view.articleButton.disabled, false);
  let release;
  plugin.saveData = () => new Promise(resolve => { release = resolve; });
  let calls = 0;
  plugin.controller.publish = async () => { calls++; return { status: 'published' }; };
  const change = plugin.updateSetting('siteUrl', 'https://new.example');
  await Promise.resolve();
  assert.equal(view.articleButton.disabled, false);
  assert.equal(plugin.lastPreview, null);
  await plugin.runAction('publish');
  assert.equal(calls, 0);
  release();
  await change;
  await plugin.controller.refresh();
  assert.equal(view.articleButton.disabled, false);
  assert.equal(plugin.lastPreview.siteUrl, 'https://new.example');
  await view.onClose();
  await plugin.onunload();
});

test('application password settings explain purpose, WordPress source, local labels, and revocation without a wizard', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  plugin.settingsTab.display();
  const setting = settingComponents.filter(item => item.name === '应用程序密码').at(-1);
  assert.match(setting.desc, /发布文章/);
  assert.match(setting.desc, /不是.*登录密码/);
  const help = plugin.settingsTab.containerEl.children.find(child => child.tagName === 'details');
  assert.ok(help);
  assert.equal(help.children[0].tagName, 'summary');
  const text = help.children.map(child => child.textContent).join(' ');
  assert.match(text, /WordPress 后台.*个人资料.*应用程序密码/);
  assert.match(text, /名称只是.*标签/);
  assert.match(text, /撤销/);
  assert.equal(setting.customComponent.value, 'saved-ref');
  await plugin.onunload();
});

test('frame builder rejects remote CSS imports, removes article links, and preserves native plain permalinks', () => {
  const main = loadMainWithSyntheticModules();
  const frame = main.buildFrameDocument('<article><a href="https://outside.example">label</a></article>', '@import url(https://outside.example/x.css);');
  assert.match(frame, /default-src 'none'/);
  assert.doesNotMatch(frame, /href="https:\/\/outside\.example"/);
  assert.doesNotMatch(frame, /outside\.example\/x\.css/);
  assert.equal(main.safePostUrl('https://blog.example/?p=41', 'https://blog.example'), 'https://blog.example/?p=41');
  assert.equal(main.safePostUrl('https://blog.example/?other=41', 'https://blog.example'), '');
  assert.equal(main.safePostUrl('https://attacker.example/post', 'https://blog.example'), '');
});

test('opaque preview document keeps wide content inside local scrollers and wraps article text', () => {
  const main = loadMainWithSyntheticModules();
  const html = '<article><p>long-unbroken-link-text</p><ul><li><ul><li>nested-long-text</li></ul></li></ul><pre><code>  keep all code\n  and spaces</code></pre><table><tr><td>wide cell</td></tr></table><div class="math-scroll">wide math</div></article>';
  const frame = main.buildFrameDocument(html);
  const css = frame.match(/<style>([\s\S]*?)<\/style>/)?.[1];
  assert.ok(css, 'styles must be inside the iframe document');
  assert.match(css, /article\{[^}]*overflow-wrap:anywhere/);
  assert.match(css, /article pre\{[^}]*max-width:100%[^}]*overflow-x:auto[^}]*white-space:pre/);
  assert.match(css, /article table\{[^}]*display:block[^}]*max-width:100%[^}]*overflow-x:auto/);
  assert.match(css, /\.math-scroll\{[^}]*max-width:100%[^}]*overflow-x:auto/);
  assert.ok(frame.includes(html), 'preview must retain the full code, table, list and math markup');
});

test('local preview uses the host color mode and lets Vault CSS override its palette', () => {
  const main = loadMainWithSyntheticModules();
  const customCss = ':root{--background-primary:#f4eee8}';
  const light = main.buildFrameDocument('<p>body</p>', '', new Map(), customCss, true);
  const dark = main.buildFrameDocument('<p>body</p>');
  assert.match(light, /color-scheme:light;--background-primary:#fff;--text-normal:#222/);
  assert.ok(light.indexOf(customCss) > light.indexOf('color-scheme:light'));
  assert.match(dark, /color-scheme:dark/);
  assert.doesNotMatch(dark, /color-scheme:light/);
});

test('opaque sandbox image document uses only byte-backed local raster data URLs', () => {
  const main = loadMainWithSyntheticModules();
  const assets = new Map([['blob:synthetic/local', 'data:image/png;base64,aW1hZ2U='], ['blob:synthetic/unsafe', 'https://outside.example/image']]);
  const frame = main.buildFrameDocument('<article><img src="blob:synthetic/local"><img src="blob:synthetic/missing"><img src="blob:synthetic/unsafe"></article>', '', assets);
  assert.match(frame, /src="data:image\/png;base64,aW1hZ2U="/);
  assert.doesNotMatch(frame, /src="blob:|src="https:/);
  assert.match(frame, /script-src 'none'/);
});

test('preview-focused publication reads unsaved source and rejects conflicting source buffers', async () => {
  const main = loadMainWithSyntheticModules();
  const { app, note } = makeApp();
  app.workspace.getActiveViewOfType = () => null;
  const view = { file: note, getMode: () => 'source', editor: { getValue: () => 'unsaved\r\nbody' } };
  app.workspace.getLeavesOfType = () => [{ view }];
  assert.equal(await main.readSelectedSource(app, note), 'unsaved\nbody');
  app.workspace.getLeavesOfType = () => [{ view }, { view: { ...view, editor: { getValue: () => 'other body' } } }];
  await assert.rejects(main.readSelectedSource(app, note), /conflicting_editors/);
});

test('font-inlined CSS larger than the old limit remains in the sandbox document', () => {
  const main = loadMainWithSyntheticModules();
  const css = '@font-face{font-family:KaTeX_Main;src:url("data:font/woff2;base64,' + 'A'.repeat(300000) + '")}';
  assert.match(main.buildFrameDocument('<p>math</p>', css), /font-family:KaTeX_Main/);
});

test('custom CSS overrides built-in styling without changing sandbox or offline fonts', () => {
  const main = loadMainWithSyntheticModules();
  const css = 'article{color:tomato}';
  const frame = main.buildFrameDocument('<p>body</p>', '@font-face{src:url(data:font/woff2;base64,AAAA)}', new Map(), css);
  assert.ok(frame.indexOf(css) > frame.indexOf('@font-face'));
  assert.match(frame, /connect-src 'none'/);
  for (const unsafe of ['</style><script>alert(1)</script>', '@import "https://evil.test/x";', 'a{background:url(https://evil.test/x)}', 'a{background:u\\72l(https://evil.test/x)}', 'a{background:image-set("https://evil.test/x" 1x)}']) {
    assert.ok(!main.buildFrameDocument('', '', new Map(), unsafe).includes(unsafe));
  }
});

test('local preview positions a single escaped title and preserves CSS, images and the sandbox policy', () => {
  const main = loadMainWithSyntheticModules();
  const title = '<h1 class="article-title">&lt;Synthetic&gt;</h1>';
  const body = '<p>Body</p><img src="blob:local">';
  const article = `<article>${title}${body}</article>`;
  const images = new Map([['blob:local', 'data:image/png;base64,AAAA']]);
  const css = 'article{color:tomato}';
  const frame = layout => main.buildFrameDocument(article, '', images, css, false, layout);
  const displayedBody = body.replace('blob:local', images.get('blob:local'));
  assert.ok(frame().includes(`<article>${title}${displayedBody}</article>`));
  assert.ok(frame('header').includes(`<article><header>${title}</header><div class="article-body">${displayedBody}</div></article>`));
  assert.ok(frame('footer').includes(`<article><div class="article-body">${displayedBody}</div><footer>${title}</footer></article>`));
  assert.equal(frame('<script>'), frame());
  assert.equal(main.buildFrameDocument('<p>Body</p>', '', images, css, false, 'header'),
    main.buildFrameDocument('<p>Body</p>', '', images, css));
  assert.ok(frame('header').includes(css));
  assert.match(frame('footer'), /connect-src 'none'/);
});

test('local structure setting only repaints the frame and can be cleared', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const view = plugin.viewFactory({});
  await view.onOpen();
  await plugin.controller.refresh();
  const original = plugin.lastPreview;
  const defaultFrame = view.frame.srcdoc;
  plugin.controller.setSettings = () => assert.fail('controller settings changed');
  plugin.invalidatePairedRecovery = () => assert.fail('paired session invalidated');
  plugin.scheduleRefresh = () => assert.fail('preview input refreshed');
  await plugin.updateSetting('previewLayout', 'header');
  assert.equal(plugin.savedData.previewLayout, 'header');
  await plugin.updateSetting('previewLayout', 'footer');
  assert.equal(plugin.savedData.previewLayout, 'footer');
  assert.equal(plugin.lastPreview, original);
  await plugin.updateSetting('previewLayout', 'invalid');
  assert.equal(plugin.savedData.previewLayout, undefined);
  await plugin.updateSetting('previewLayout', 'header');
  await plugin.updateSetting('previewLayout', '');
  assert.equal(plugin.savedData.previewLayout, undefined);
  assert.equal(view.frame.srcdoc, defaultFrame);
  delete plugin.invalidatePairedRecovery;
  await plugin.onunload();
});

test('local stylesheet persists, refreshes on modify/delete/rename and clears without network writes', async () => {
  const main = loadMainWithSyntheticModules();
  const { app, listeners } = makeApp();
  let css = 'article{color:tomato}';
  let exists = true;
  const reads = [];
  // Pure Vault adapter stub; real filesystem confinement is tested separately.
  app.vault.adapter.getBasePath = undefined;
  app.vault.adapter.stat = async p => p === 'styles/blog.css' && exists ? { type: 'file', size: Buffer.byteLength(css) } : null;
  app.vault.adapter.read = async p => { reads.push(p); return css; };
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const view = plugin.viewFactory({});
  await view.onOpen();
  await plugin.controller.refresh();
  await plugin.updateSetting('previewCssPath', 'styles/blog.css');
  await plugin.styleRefresh;
  assert.equal(plugin.savedData.previewCssPath, 'styles/blog.css');
  const reloadApp = makeApp().app;
  reloadApp.vault.adapter = app.vault.adapter;
  const restored = new main(reloadApp, { id: 'synthetic-wordpress' });
  restored.loadData = async () => ({ ...plugin.savedData, password: 'DO_NOT_KEEP' });
  await restored.onload();
  await restored.styleRefresh;
  assert.equal(restored.customCss, css);
  assert.equal(restored.savedData.password, undefined);
  await restored.onunload();
  assert.match(view.frame.srcdoc, /article\{color:tomato\}/);
  assert.equal(view.frame.attributes.sandbox, '');
  css = 'article{color:blue}';
  listeners.vault.modify({ path: 'styles/blog.css' });
  await plugin.styleRefresh;
  assert.match(view.frame.srcdoc, /article\{color:blue\}/);
  exists = false;
  listeners.vault.rename({ path: 'styles/moved.css' }, 'styles/blog.css');
  await plugin.styleRefresh;
  assert.doesNotMatch(view.frame.srcdoc, /article\{color:blue\}/);
  assert.match(view.feedbackEl.textContent, /CSS/);
  const previewBeforeLocaleSwitch = plugin.lastPreview;
  await plugin.updateLocale('en');
  assert.equal(plugin.lastPreview, previewBeforeLocaleSwitch);
  assert.match(view.feedbackEl.textContent, /Local CSS was not applied/i);
  const noticeCount = notices.length;
  await plugin.controller.refresh();
  await plugin.controller.refresh();
  assert.equal(notices.length, noticeCount);
  exists = true;
  assert.equal(typeof listeners.vault.create, 'function');
  listeners.vault.create({ path: 'styles/blog.css' });
  await plugin.styleRefresh;
  assert.match(view.frame.srcdoc, /article\{color:blue\}/);
  exists = false;
  listeners.vault.delete({ path: 'styles/blog.css' });
  await plugin.styleRefresh;
  assert.doesNotMatch(view.frame.srcdoc, /article\{color:blue\}/);
  await plugin.updateSetting('previewCssPath', '');
  assert.equal(plugin.customCss, '');
  assert.equal(plugin.styleMessage, '');
  assert.ok(reads.every(p => p === 'styles/blog.css'));
  await plugin.onunload();
});

test('late stylesheet reads cannot restore cleared, replaced or unloaded CSS', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const pending = [];
  app.vault.adapter.getBasePath = undefined;
  app.vault.adapter.stat = async () => ({ type: 'file', size: 20 });
  app.vault.adapter.read = () => new Promise(resolve => pending.push(resolve));
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  await plugin.updateSetting('previewCssPath', 'old.css');
  const old = plugin.styleRefresh;
  await plugin.updateSetting('previewCssPath', 'new.css');
  pending[1]('article{color:blue}');
  await plugin.styleRefresh;
  pending[0]('article{color:red}');
  await old;
  assert.equal(plugin.customCss, 'article{color:blue}');
  await plugin.updateSetting('previewCssPath', 'clear.css');
  const clearing = plugin.styleRefresh;
  await plugin.updateSetting('previewCssPath', '');
  pending[2]('article{color:red}');
  await clearing;
  assert.equal(plugin.customCss, '');
  await plugin.updateSetting('previewCssPath', 'unload.css');
  const unloading = plugin.styleRefresh;
  await plugin.onunload();
  pending[3]('article{color:red}');
  await unloading;
  assert.equal(plugin.customCss, '');
  assert.equal(plugin.refreshTimer, null);
});

test('legacy and invalid locale config falls back to Chinese and saves beside existing settings', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  plugin.loadData = async () => ({
    siteUrl: 'https://blog.example', username: 'writer', secretRef: 'saved-ref', previewCssPath: 'styles/blog.css',
    ...(plugin.invalidLocale === undefined ? {} : { uiLanguage: plugin.invalidLocale }),
  });
  plugin.invalidLocale = 'fr';
  await plugin.onload();
  await plugin.styleRefresh;
  clearTimeout(plugin.refreshTimer);
  plugin.refreshTimer = null;
  assert.equal(plugin.settings.uiLanguage, 'zh-CN');
  await plugin.updateLocale('en');
  assert.deepEqual(plugin.savedData, {
    siteUrl: 'https://blog.example', username: 'writer', secretRef: 'saved-ref',
    previewCssPath: 'styles/blog.css', uiLanguage: 'en',
  });
  await plugin.updateSetting('username', 'writer-updated');
  assert.deepEqual(plugin.savedData, {
    siteUrl: 'https://blog.example', username: 'writer-updated', secretRef: 'saved-ref',
    previewCssPath: 'styles/blog.css', uiLanguage: 'en',
  });
  await plugin.onunload();
});

test('English selector translates major plugin UI while preserving user values and preview gates', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  plugin.loadData = async () => ({
    siteUrl: 'https://blog.example', username: 'writer <author>', secretRef: 'saved-ref', uiLanguage: 'en',
  });
  await plugin.onload();
  await plugin.styleRefresh;
  clearTimeout(plugin.refreshTimer);
  plugin.refreshTimer = null;
  plugin.settingsTab.display();
  const language = settingComponents.filter(item => item.name === 'Interface language').at(-1);
  assert.deepEqual(language.dropdownComponent.options, { 'zh-CN': '简体中文', en: 'English' });
  assert.equal(language.dropdownComponent.value, 'en');
  assert.equal(settingComponents.filter(item => item.name === 'Username').at(-1).textComponent.value, 'writer <author>');
  assert.equal(settingComponents.filter(item => item.name === 'WordPress HTTPS site URL').at(-1).textComponent.value, 'https://blog.example');
  assert.equal(settingComponents.filter(item => item.name === 'Connection test').at(-1).buttonComponent.text, 'Test connection');
  assert.equal(plugin.command.id, 'open-blog-preview');
  assert.deepEqual(plugin.commands.map(command => command.id), [
    'open-blog-preview', 'recover-paired-operation', 'select-paired-article', 'check-current-paired-article',
  ]);
  assert.equal(plugin.command.name, 'Open blog preview');
  const view = plugin.viewFactory({});
  await view.onOpen();
  const preview = {
    html: '<article><h1>文章原题</h1></article>', siteUrl: 'https://blog.example',
    publishedLink: 'https://blog.example/?p=27', dirty: true,
    issues: [{ code: 'missing_image', message: '有图片未找到；请检查图片引用。' }], canPublish: false,
  };
  plugin.lastPreview = preview;
  view.update(preview);
  assert.equal(view.articleButton.textContent, 'Check current note article association');
  assert.equal(view.articleButton.disabled, false);
  assert.equal(view.infoEl.children[0].textContent, 'View article');
  assert.equal(view.infoEl.children[0].attributes.href, 'https://blog.example/?p=27');
  assert.match(view.infoEl.children.map(child => child.textContent).join(' '), /Unpublished changes/);
  assert.match(view.feedbackEl.textContent, /image/i);
  assert.match(view.frame.srcdoc, /文章原题/);
  const noticesBefore = notices.length;
  await plugin.runAction('publish');
  assert.equal(notices.at(-1), plugin.text('paired.writeClosed'));
  assert.equal(notices.length, noticesBefore + 1);
  plugin.lastPreview = { ...preview, canPublish: true };
  plugin.controller.publish = async () => ({ status: 'needs-check', reason: 'create-write-uncertain' });
  await plugin.runAction('publish');
  assert.equal(notices.at(-1), plugin.text('paired.writeClosed'));
  assert.doesNotMatch(notices.at(-1), /create-write-uncertain/);
  plugin.lastPreview = preview;
  await plugin.updateLocale('zh-CN');
  assert.equal(plugin.lastPreview, preview);
  assert.equal(view.articleButton.disabled, false);
  assert.equal(view.checkButton.hidden, true);
  assert.equal(view.articleButton.textContent, '检查当前笔记关联文章');
  const pendingPreview = { ...preview, publishedLink: '', canPublish: true, needsCheck: true, manualRequired: false };
  plugin.lastPreview = pendingPreview;
  view.update(pendingPreview);
  view.setBusy(true);
  await plugin.updateLocale('en');
  assert.equal(view.checkButton.hidden, true);
  assert.equal(view.checkButton.disabled, true);
  assert.equal(view.articleButton.disabled, true);
  assert.equal(view.restoreButton.disabled, true);
  await view.onClose();
  await plugin.onunload();
  notices.length = 0;
});

test('locale-only change serializes saves and redraws without touching controller intent or preview', async () => {
  const main = loadMainWithSyntheticModules();
  const { app } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  await plugin.styleRefresh;
  clearTimeout(plugin.refreshTimer);
  plugin.refreshTimer = null;
  const preview = { html: '<p>unchanged</p>', canPublish: true };
  plugin.lastPreview = preview;
  const redrawn = [];
  plugin.currentView = { update(value) { redrawn.push(value); } };
  const modal = { renderCount: 0, render() { this.renderCount += 1; } };
  plugin.restoreModal = modal;
  const calls = [];
  for (const name of ['setSettings', 'invalidate', 'refresh', 'testConnection', 'publish', 'checkStatus', 'restoreAssociation']) {
    const original = plugin.controller[name].bind(plugin.controller);
    plugin.controller[name] = (...args) => { calls.push(name); return original(...args); };
  }
  let releaseFirstSave;
  let markFirstSaveStarted;
  const firstSaveStarted = new Promise(resolve => { markFirstSaveStarted = resolve; });
  const firstSaveGate = new Promise(resolve => { releaseFirstSave = resolve; });
  const snapshots = [];
  plugin.saveData = async value => {
    snapshots.push({ ...value });
    if (snapshots.length === 1) { markFirstSaveStarted(); await firstSaveGate; }
  };
  const settingsSave = plugin.updateSetting('username', 'writer-next');
  plugin.lastPreview = preview;
  redrawn.length = 0;
  const localeSave = plugin.updateLocale('en');
  await firstSaveStarted;
  assert.equal(snapshots.length, 1);
  assert.equal('uiLanguage' in snapshots[0], true);
  releaseFirstSave();
  await Promise.all([settingsSave, localeSave]);
  assert.equal(plugin.lastPreview, preview);
  assert.deepEqual(redrawn, [preview]);
  assert.equal(modal.renderCount, 1);
  assert.deepEqual(calls, ['setSettings']);
  assert.deepEqual(plugin.commands.map(command => [command.id, command.name]), [
    ['open-blog-preview', 'Open blog preview'],
    ['recover-paired-operation', 'Check pending operation'],
    ['select-paired-article', 'Select article and check'],
    ['check-current-paired-article', 'Check current note article association'],
  ]);
  assert.equal(plugin.ribbonButtonEl.attributes.title, 'Open blog preview');
  assert.equal(snapshots.length, 2);
  assert.equal(snapshots.at(-1).siteUrl, 'https://blog.example');
  assert.equal(snapshots.at(-1).username, 'writer-next');
  assert.equal(snapshots.at(-1).secretRef, 'saved-ref');
  assert.equal(snapshots.at(-1).uiLanguage, 'en');
  clearTimeout(plugin.refreshTimer);
  plugin.refreshTimer = null;
  calls.length = 0;
  redrawn.length = 0;
  await plugin.updateLocale('zh-CN');
  assert.equal(plugin.lastPreview, preview);
  assert.deepEqual(redrawn, [preview]);
  assert.deepEqual(calls, []);
  assert.equal(snapshots.at(-1).siteUrl, 'https://blog.example');
  assert.equal(snapshots.at(-1).username, 'writer-next');
  assert.equal(snapshots.at(-1).secretRef, 'saved-ref');
  assert.equal(snapshots.at(-1).uiLanguage, 'zh-CN');
  await plugin.onunload();
});

test('locale redraw keeps paired recovery available without restoring legacy association controls', async () => {
  const main = loadMainWithSyntheticModules();
  const { app, note, listeners } = makeApp();
  const plugin = new main(app, { id: 'synthetic-wordpress' });
  await plugin.onload();
  const view = plugin.viewFactory({});
  await view.onOpen();
  await plugin.updateLocale('en');
  assert.equal(view.recoveryButton.textContent, 'Check pending operation');
  assert.equal(view.restoreButton.disabled, true);
  assert.equal(view.restoreButton.hidden, true);
  app.workspace.getActiveFile = () => new FakeTFile('Drafts/other.md');
  listeners.workspace['active-leaf-change']();
  assert.deepEqual(await plugin.openRestoreModal(), { status: 'blocked', reason: 'paired-write-closed' });
  assert.equal(notices.at(-1), plugin.text('paired.writeClosed'));
  await plugin.onunload();
  notices.length = 0;
});
