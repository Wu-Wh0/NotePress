'use strict';

const obsidian = require('obsidian');
const fs = require('node:fs/promises');
const path = require('node:path');
const { createHostController, sanitizeSettings } = require('./host-controller');
const { extractImageReferences, renderArticle } = require('./article');
const { createPairedHostRuntime } = require('./paired-host-runtime');
const { createPairedJournal } = require('./paired-journal');
const { createPairedArticleRuntime } = require('./paired-article-runtime');
const { createPairedArticleView } = require('./paired-article-view');
const { createAssociationStore, importedImageDigest } = require('./paired-import');
const { createImportNotes } = require('./paired-import-notes');
const { readPreviewCss, safeCustomCss } = require('./preview-css');
const { LANGUAGES, normalizeLocale, translate, issueMessage } = require('./i18n');

const { Plugin, ItemView, PluginSettingTab, Setting, SecretComponent, MarkdownView, TFile, FileSystemAdapter,
  FuzzySuggestModal, Notice } = obsidian;
const PairedArticleView = createPairedArticleView(obsidian.Modal);
const VIEW_TYPE = 'native-wordpress-preview';
const CONTENT_SECURITY_POLICY = "default-src 'none'; img-src blob: data:; font-src data:; style-src 'unsafe-inline'; script-src 'none'; connect-src 'none'; frame-src 'none'; object-src 'none'; base-uri 'none'; form-action 'none';";
const BASE_CSS = 'html,body{margin:0;padding:0;background:var(--background-primary,#17191d);color:var(--text-normal,#e5e7eb);font-family:var(--font-text,system-ui,sans-serif)}body{padding:1.25rem;line-height:1.65}article{max-width:48rem;min-width:0;margin:0 auto;overflow-wrap:anywhere}img{max-width:100%;height:auto}article pre{max-width:100%;box-sizing:border-box;overflow-x:auto;white-space:pre;overflow-wrap:normal}article table{display:block;max-width:100%;overflow-x:auto}.math-scroll{max-width:100%;overflow-x:auto}.wiki-link-text{color:var(--text-accent,#93b4f4)}';
const LEGACY_PLUGIN_ID = 'wordpress-publisher';
const NOTEPRESS_PLUGIN_ID = 'notepress';

function sameFilesystemPath(left, right) {
  const a = path.resolve(left);
  const b = path.resolve(right);
  return process.platform === 'win32' ? a.toLowerCase() === b.toLowerCase() : a === b;
}

function isWithinPath(parent, child) {
  const relative = path.relative(path.resolve(parent), path.resolve(child));
  return relative !== '' && relative !== '..' && !relative.startsWith(`..${path.sep}`) && !path.isAbsolute(relative);
}

async function inspectSafeEntry(entryPath, vaultRoot) {
  const absolute = path.resolve(entryPath);
  if (!isWithinPath(vaultRoot, absolute)) throw new Error('unsafe_plugin_path');
  const volumeRoot = path.parse(absolute).root;
  const parts = absolute.slice(volumeRoot.length).split(path.sep).filter(Boolean);
  let current = volumeRoot;
  let leaf;
  for (let index = 0; index < parts.length; index += 1) {
    current = path.join(current, parts[index]);
    let info;
    try { info = await fs.lstat(current); }
    catch (error) {
      if (error.code === 'ENOENT') return null;
      throw error;
    }
    if (info.isSymbolicLink()) throw new Error('unsafe_plugin_path');
    const isLeaf = index === parts.length - 1;
    if ((!isLeaf && !info.isDirectory()) || (isLeaf && !info.isDirectory() && !info.isFile())) {
      throw new Error('unsafe_plugin_path');
    }
    if (!sameFilesystemPath(await fs.realpath(current), current)) throw new Error('unsafe_plugin_path');
    leaf = info;
  }
  return leaf;
}

async function inspectLegacyInstallation(adapter, configDir, pluginId) {
  if (pluginId !== NOTEPRESS_PLUGIN_ID) return { blocked: false, reason: 'not-notepress' };
  if (typeof FileSystemAdapter !== 'function' || !(adapter instanceof FileSystemAdapter)
      || typeof adapter.getBasePath !== 'function') return { blocked: false, reason: 'unsupported-adapter' };
  try {
    const basePath = adapter.getBasePath();
    if (typeof basePath !== 'string' || !path.isAbsolute(basePath)
        || typeof configDir !== 'string' || !configDir || path.isAbsolute(configDir)
        || configDir.split(/[\\/]/u).some(part => part === '..')) throw new Error('unsafe_plugin_path');
    const vaultRoot = path.resolve(basePath);
    const pluginsPath = path.resolve(vaultRoot, configDir, 'plugins');
    if (!isWithinPath(vaultRoot, pluginsPath)) throw new Error('unsafe_plugin_path');
    const legacyPath = path.join(pluginsPath, LEGACY_PLUGIN_ID);
    const currentPath = path.join(pluginsPath, NOTEPRESS_PLUGIN_ID);
    const legacyInfo = await inspectSafeEntry(legacyPath, vaultRoot);
    if (!legacyInfo) return { blocked: false, reason: 'clean' };
    if (!legacyInfo.isDirectory()) return { blocked: true, reason: 'conflict' };
    const currentInfo = await inspectSafeEntry(currentPath, vaultRoot);
    const currentJournal = await inspectSafeEntry(path.join(currentPath, 'journal'), vaultRoot);
    if (currentInfo || currentJournal) return { blocked: true, reason: 'conflict' };
    const legacyEntries = await fs.readdir(legacyPath);
    if (legacyEntries.length > 0) return { blocked: true, reason: 'legacy-data' };
    return { blocked: false, reason: 'clean' };
  } catch {
    return { blocked: true, reason: 'unsafe-state' };
  }
}

function pluginSettings(value) {
  const source = value && typeof value === 'object' ? value : {};
  const layout = normalizePreviewLayout(source.previewLayout);
  return { ...sanitizeSettings(source), uiLanguage: normalizeLocale(source.uiLanguage),
    ...(layout ? { previewLayout: layout } : {}) };
}

function normalizePreviewLayout(value) {
  return value === 'header' || value === 'footer' ? value : '';
}

function layoutPreviewArticle(html, layout) {
  const position = normalizePreviewLayout(layout);
  if (!position) return html;
  const article = /^(<article>)(<h1 class="article-title">[^<]*<\/h1>)([\s\S]*)(<\/article>)$/.exec(html);
  if (!article) return html;
  const [, open, title, body, close] = article;
  const content = `<div class="article-body">${body}</div>`;
  return open + (position === 'header'
    ? `<header>${title}</header>${content}`
    : `${content}<footer>${title}</footer>`) + close;
}

async function readSelectedSource(app, file) {
  const candidates = new Set();
  const active = app.workspace.getActiveViewOfType(MarkdownView);
  const views = [active, ...(app.workspace.getLeavesOfType?.('markdown') || []).map(leaf => leaf.view)];
  for (const view of views) {
    if (view?.file?.path !== file.path || !view.editor) continue;
    if (typeof view.getMode === 'function' && view.getMode() !== 'source') continue;
    candidates.add(view.editor.getValue().replace(/\r\n/g, '\n'));
  }
  if (candidates.size > 1) throw new Error('conflicting_editors');
  if (candidates.size === 1) return [...candidates][0];
  return (await app.vault.cachedRead(file)).replace(/\r\n/g, '\n');
}

function safeSiteUrl(value) {
  if (typeof value !== 'string' || !value || /[\u0000-\u0020\u007f\\]/u.test(value)
      || value.includes('?') || value.includes('#')) return '';
  try {
    const url = new URL(value);
    return url.protocol === 'https:' && !!url.hostname && !url.username && !url.password ? value : '';
  } catch {
    return '';
  }
}

function safePostUrl(value, siteValue) {
  const site = safeSiteUrl(siteValue);
  if (!site || typeof value !== 'string' || value.length > 4096 || /[\u0000-\u0020\u007f\\]/u.test(value)) return '';
  try {
    const base = new URL(site);
    const url = new URL(value);
    const query = [...url.searchParams];
    const nativeQuery = query.length === 1 && query[0][0] === 'p' && /^[1-9]\d*$/u.test(query[0][1])
      && Number.isSafeInteger(Number(query[0][1]));
    return url.protocol === 'https:' && url.origin === base.origin && !url.username && !url.password && !url.hash
      && (!url.search || nativeQuery) ? value : '';
  } catch {
    return '';
  }
}

function offlineCss(value) {
  if (typeof value !== 'string' || value.length > 4 * 1024 * 1024 || /@import\b/i.test(value)) return '';
  const urls = value.match(/url\(([^)]*)\)/gi) || [];
  if (urls.some((entry) => !/^url\(\s*['"]?data:/i.test(entry))) return '';
  return value.replace(/<\/style/gi, '<\\/style');
}

function articleWithoutLinks(html) {
  if (typeof html !== 'string' || html.length > 1024 * 1024) return '';
  if (typeof DOMParser === 'function') {
    const parsed = new DOMParser().parseFromString(html, 'text/html');
    for (const anchor of parsed.querySelectorAll('a')) {
      anchor.removeAttribute('href');
      anchor.removeAttribute('target');
      anchor.removeAttribute('rel');
    }
    return parsed.body.innerHTML;
  }
  return html
    .replace(/<a\b([^>]*)>/gi, (_tag, attrs) => `<span${attrs.replace(/\s+(?:href|target|rel)\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+)/gi, '')}>`)
    .replace(/<\/a\s*>/gi, '</span>');
}

function buildFrameDocument(html, katexCss = '', localImages = new Map(), customCss = '', light = false, layout = '') {
  const palette = light
    ? ':root{color-scheme:light;--background-primary:#fff;--text-normal:#222;--text-accent:#5940a4}'
    : ':root{color-scheme:dark}';
  const styles = `${BASE_CSS}\n${palette}\n${offlineCss(katexCss)}\n${safeCustomCss(customCss) || ''}`;
  // Renderer output contains quoted raster-image src attributes. Blob URLs
  // belong to the parent origin and cannot load in an opaque sandbox frame.
  // Only substitute data backed by the controller's already bounded reads.
  const body = layoutPreviewArticle(articleWithoutLinks(html), layout).replace(/\bsrc="(blob:[^"]*)"/g, (_attribute, url) => {
    const data = localImages.get(url);
    return typeof data === 'string' && /^data:image\/(?:png|jpeg|gif|webp|avif|bmp);base64,[A-Za-z0-9+/]+={0,2}$/.test(data)
      ? `src="${data}"` : '';
  });
  return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${CONTENT_SECURITY_POLICY}"><meta name="referrer" content="no-referrer"><style>${styles}</style></head><body>${body}</body></html>`;
}

function localKatexCss() {
  try {
    const assets = require('./preview-assets');
    return typeof assets.katexCss === 'string' ? assets.katexCss : '';
  } catch {
    return '';
  }
}

class BlogPreviewView extends ItemView {
  constructor(leaf, plugin) {
    super(leaf);
    this.plugin = plugin;
    this.preview = null;
    this.busy = false;
  }

  getViewType() { return VIEW_TYPE; }
  getDisplayText() { return this.plugin.text('preview.title'); }
  getIcon() { return 'file-text'; }

  async onOpen() {
    const root = this.contentEl;
    root.empty();
    root.addClass('native-wordpress-preview');
    const toolbar = root.createDiv({ cls: 'native-wordpress-toolbar' });
    this.infoEl = toolbar.createDiv({ cls: 'native-wordpress-info' });
    const actions = toolbar.createDiv({ cls: 'native-wordpress-actions' });
    this.articleButton = actions.createEl('button', { text: this.plugin.text('article.commandCurrent'), attr: { type: 'button' } });
    this.checkButton = actions.createEl('button', { text: this.plugin.text('preview.check'), attr: { type: 'button' } });
    this.restoreButton = actions.createEl('button', { text: this.plugin.text('preview.restore'), attr: { type: 'button' } });
    this.recoveryButton = actions.createEl('button', { text: this.plugin.text('paired.recover'), attr: { type: 'button' } });
    this.feedbackEl = root.createDiv({ cls: 'native-wordpress-feedback', attr: { 'aria-live': 'polite' } });
    this.frame = root.createEl('iframe', { cls: 'native-wordpress-frame', attr: { title: this.plugin.text('preview.toolbarTitle'), sandbox: '' } });
    this.frame.setAttribute('sandbox', '');
    this.articleButton.addEventListener('click', () => {
      const workspace = this.plugin.app.workspace;
      if (workspace.activeLeaf === this.leaf) {
        const file = workspace.getActiveFile();
        const editors = workspace.getLeavesOfType('markdown').filter(leaf => leaf.view.file === file &&
          leaf.view.containerEl?.ownerDocument === this.contentEl.ownerDocument);
        if (editors.length === 1) {
          const editor = editors[0];
          const ref = workspace.on('active-leaf-change', leaf => {
            workspace.offref(ref);
            if (leaf === editor) this.plugin.openArticleCheck(true);
          });
          this.plugin.registerEvent(ref);
          workspace.setActiveLeaf(editor, { focus: true });
          return;
        }
      }
      this.plugin.openArticleCheck(true);
    });
    this.checkButton.addEventListener('click', () => { void this.plugin.runAction('checkStatus'); });
    this.restoreButton.addEventListener('click', () => { this.plugin.openRestoreModal(); });
    this.recoveryButton.addEventListener('click', () => { void this.plugin.runPairedAction('recover'); });
    this.plugin.attachView(this);
    this.update(this.plugin.lastPreview);
    this.plugin.scheduleRefresh();
  }

  async onClose() {
    this.plugin.detachView(this);
    if (this.frame) this.frame.srcdoc = '';
  }

  update(preview) {
    this.preview = preview || null;
    if (!this.infoEl || !this.articleButton || !this.checkButton) return;
    this.infoEl.empty();
    const siteUrl = safeSiteUrl(preview?.siteUrl || this.plugin.settings.siteUrl);
    const publishedUrl = safePostUrl(preview?.publishedLink || '', siteUrl);
    if (publishedUrl) {
      this.infoEl.createEl('a', { text: this.plugin.text('preview.viewArticle'), href: publishedUrl, attr: { target: '_blank', rel: 'noopener noreferrer' } });
    } else if (siteUrl) {
      this.infoEl.createEl('a', { text: this.plugin.text('preview.site'), href: siteUrl, attr: { target: '_blank', rel: 'noopener noreferrer' } });
    } else {
      this.infoEl.createSpan({ text: this.plugin.text('preview.siteUnset') });
    }
    const stateKey = preview?.manualRequired ? 'preview.stateManual' : preview?.needsCheck ? 'preview.stateNeedsCheck'
      : preview?.dirty ? 'preview.stateDirty'
        : preview?.publishedLink ? 'preview.statePublished' : 'preview.stateLocal';
    const stateText = this.plugin.text(stateKey);
    this.infoEl.createSpan({ text: stateText, cls: 'native-wordpress-state' });

    const issueText = Array.isArray(preview?.issues) ? preview.issues.map((item) => issueMessage(this.plugin.settings.uiLanguage, item.code)).filter(Boolean).join(' ') : '';
    const styleText = this.plugin.styleMessage ? this.plugin.text(this.plugin.styleMessage) : '';
    this.feedbackEl.setText([issueText, styleText].filter(Boolean).join(' '));
    if (preview?.imageIssues?.length) {
      const references = this.feedbackEl.createEl('ul');
      for (const { reference, candidate } of preview.imageIssues) {
        const item = references.createEl('li');
        item.createEl('code', { text: reference });
        if (candidate) {
          item.createSpan({ text: ` · ${this.plugin.text('preview.imageCandidate')} ` });
          item.createEl('code', { text: candidate });
        }
      }
    }
    this.articleButton.setText(this.plugin.text('article.commandCurrent'));
    this.articleButton.disabled = this.busy;
    this.checkButton.disabled = true;
    this.checkButton.hidden = true;
    this.restoreButton.disabled = true;
    this.restoreButton.hidden = true;
    this.recoveryButton.setText(this.plugin.text('paired.recover'));
    this.recoveryButton.disabled = this.busy || this.plugin.recoveryBusy === true;
    if (this.frame) this.frame.setAttribute('title', this.plugin.text('preview.toolbarTitle'));
    this.renderFrame();
  }

  renderFrame() {
    if (!this.frame || !this.preview) return;
    const light = this.contentEl.ownerDocument?.body?.classList.contains('theme-light');
    this.frame.srcdoc = buildFrameDocument(this.preview.html, localKatexCss(),
      this.plugin.previewImages, this.plugin.customCss, light, this.plugin.settings.previewLayout);
  }

  setBusy(value) {
    this.busy = value === true;
    this.update(this.preview);
  }

  showAction(message) {
    if (this.feedbackEl && message) this.feedbackEl.setText(message);
  }
}

class BlogSettingsTab extends PluginSettingTab {
  constructor(app, plugin) {
    super(app, plugin);
    this.plugin = plugin;
  }

  display() {
    const { containerEl } = this;
    containerEl.empty();
    const t = (key) => this.plugin.text(key);
    containerEl.createEl('h2', { text: t('settings.title') });
    new Setting(containerEl)
      .setName(t('settings.language'))
      .addDropdown((dropdown) => {
        for (const language of LANGUAGES) dropdown.addOption(language.value, language.label);
        dropdown.setValue(this.plugin.settings.uiLanguage)
          .onChange((value) => { void this.plugin.updateLocale(value); });
      });
    new Setting(containerEl)
      .setName(t('settings.site'))
      .setDesc(t('settings.siteDescription'))
      .addText((text) => text.setPlaceholder('https://example.com').setValue(this.plugin.settings.siteUrl)
        .onChange((value) => { void this.plugin.updateSetting('siteUrl', value); }));
    new Setting(containerEl)
      .setName(t('settings.username'))
      .setDesc(t('settings.usernameDescription'))
      .addText((text) => text.setValue(this.plugin.settings.username)
        .onChange((value) => { void this.plugin.updateSetting('username', value); }));
    new Setting(containerEl)
      .setName(t('settings.secret'))
      .setDesc(t('settings.secretDescription'))
      .addComponent((element) => new SecretComponent(this.app, element)
        .setValue(this.plugin.settings.secretRef)
        .onChange((value) => { void this.plugin.updateSetting('secretRef', value || ''); }));
    const passwordHelp = containerEl.createEl('details', { cls: 'native-wordpress-password-help' });
    passwordHelp.createEl('summary', { text: t('settings.passwordHelpTitle') });
    passwordHelp.createEl('p', { text: t('settings.passwordHelp1') });
    passwordHelp.createEl('p', { text: t('settings.passwordHelp2') });
    passwordHelp.createEl('p', { text: t('settings.passwordHelp3') });
    new Setting(containerEl)
      .setName(t('settings.previewCss'))
      .setDesc(t('settings.previewCssDescription'))
      .addText(text => text.setPlaceholder('styles/blog.css').setValue(this.plugin.settings.previewCssPath || '')
        .onChange(value => { void this.plugin.updateSetting('previewCssPath', value); }));
    new Setting(containerEl)
      .setName(t('settings.previewLayout'))
      .setDesc(t('settings.previewLayoutDescription'))
      .addDropdown(dropdown => dropdown
        .addOption('', t('settings.previewLayoutDefault'))
        .addOption('header', t('settings.previewLayoutHeader'))
        .addOption('footer', t('settings.previewLayoutFooter'))
        .setValue(this.plugin.settings.previewLayout || '')
        .onChange(value => { void this.plugin.updateSetting('previewLayout', value); }));
    new Setting(containerEl)
      .setName(t('settings.connection'))
      .setDesc(t('settings.connectionDescription'))
      .addButton((button) => button.setButtonText(t('settings.connectionButton')).onClick(async () => {
        await this.plugin.runPairedAction('connection');
      }));
  }
}

class NativeWordPressPlugin extends Plugin {
  #recoveryDependencies;
  #pairedRuntime;
  #articleDependencies;

  constructor(app, manifest, recoveryDependencies = {}, articleDependencies = {}) {
    super(app, manifest);
    this.#recoveryDependencies = recoveryDependencies;
    this.#articleDependencies = articleDependencies;
  }

  text(key) {
    return translate(this.settings?.uiLanguage, key);
  }

  registerLocalizedCommands() {
    if (this.commandsRegistered) {
      this.removeCommand('open-blog-preview');
      this.removeCommand('restore-published-association');
      this.removeCommand('recover-paired-operation');
      this.removeCommand('select-paired-article');
      this.removeCommand('check-current-paired-article');
    }
    this.addCommand({ id: 'open-blog-preview', name: this.text('command.openPreview'), callback: () => { void this.openPreview(); } });
    this.addCommand({ id: 'recover-paired-operation', name: this.text('paired.recover'), callback: () => this.runPairedAction('recover') });
    this.addCommand({ id: 'select-paired-article', name: this.text('article.commandSelect'), callback: () => this.openArticleCheck() });
    this.addCommand({ id: 'check-current-paired-article', name: this.text('article.commandCurrent'), callback: () => this.openArticleCheck(true) });
    this.commandsRegistered = true;
  }

  async onload() {
    this.legacyInstallState = await inspectLegacyInstallation(this.app?.vault?.adapter, this.app?.vault?.configDir, this.manifest?.id);
    const stored = this.legacyInstallState.blocked ? null : await this.loadData();
    this.settings = pluginSettings(stored);
    if (this.legacyInstallState.blocked) new Notice(this.text('notice.legacyInstallMigration'), 8000);
    const hasUnknownSettings = stored && typeof stored === 'object' && !Array.isArray(stored)
      && Object.keys(stored).some((key) => !['siteUrl', 'username', 'secretRef', 'previewCssPath', 'previewLayout', 'uiLanguage'].includes(key));
    if (hasUnknownSettings) {
      try { await this.saveData({ ...this.settings }); } catch {
        this.settings.secretRef = '';
        new Notice(this.text('notice.legacySettings'), 5000);
      }
    }
    this.currentView = null;
    this.lastPreview = null;
    this.refreshTimer = null;
    this.previewImages = new Map();
    this.styleGeneration = 0;
    this.unloaded = false;
    this.customCss = '';
    this.styleMessage = '';
    this.selectedFile = this.app.workspace.getActiveFile();
    this.recoveryRevision = 0;
    this.recoveryBusy = false;
    const ownerWindow = this.app.workspace.containerEl?.ownerDocument?.defaultView;
    this.#pairedRuntime = createPairedHostRuntime({
      ...this.#recoveryDependencies,
      ownerWindow,
      isOwnerCurrent: owner => this.app.workspace.containerEl?.ownerDocument?.defaultView === owner,
      getSettings: () => this.settings,
      getSecret: reference => this.app.secretStorage?.getSecret(reference) ?? null,
      getDirectory: () => this.getPairedJournalDirectory(),
    });
    if (ownerWindow?.addEventListener) {
      const closed = () => { this.articleModal?.close(); this.invalidatePairedRecovery(); this.#pairedRuntime.dispose(); };
      ownerWindow.addEventListener('pagehide', closed);
      this.register(() => ownerWindow.removeEventListener('pagehide', closed));
    }
    this.controller = createHostController({
      readOnly: true,
      getSettings: () => this.settings,
      getSelectedFile: () => {
        const file = this.app.workspace.getActiveFile();
        if (file instanceof TFile) { this.selectedFile = file; return file; }
        return this.app.workspace.activeLeaf?.view instanceof BlogPreviewView ? this.selectedFile : null;
      },
      isFile: (file) => file instanceof TFile,
      readSource: (file) => readSelectedSource(this.app, file),
      getAttachmentFolderPath: async () => {
        const configPath = `${this.app.vault.configDir}/app.json`;
        const stat = await this.app.vault.adapter.stat(configPath);
        if (!stat) return '';
        if (stat.size > 64 * 1024) return null;
        const config = JSON.parse(await this.app.vault.adapter.read(configPath));
        return typeof config.attachmentFolderPath === 'string' ? config.attachmentFolderPath : '';
      },
      resolveImage: (reference, notePath) => this.app.metadataCache.getFirstLinkpathDest(reference, notePath),
      getImportedImageChecks: async (notePath) => {
        const checks = new Map();
        try {
          const directory = await this.getPairedDataDirectory('association');
          if (!directory) return checks;
          const entries = await createAssociationStore(directory, ownerWindow?.navigator?.locks).list();
          const binding = entries.find(entry => entry.notePath === notePath);
          if (!binding?.media?.length) return checks;
          const vault = this.app.vault;
          const root = vault.adapter.getBasePath();
          for (const { target } of binding.media) {
            checks.set(target, async (file) => {
              try {
                const digest = importedImageDigest(binding, target);
                const expected = path.posix.join(path.posix.dirname(notePath), target);
                if (!digest || !(file instanceof TFile) || file.path !== expected ||
                    vault.getAbstractFileByPath(expected) !== file ||
                    vault.getFiles().some(candidate => candidate !== file &&
                      candidate.name.toLowerCase() === target.toLowerCase())) return null;
                return (await inspectSafeEntry(path.join(root, expected), root))?.isFile() ? digest : null;
              } catch {
                return null;
              }
            });
          }
        } catch {
          return new Map();
        }
        return checks;
      },
      readBinary: (file) => this.app.vault.readBinary(file),
      getSecret: (reference) => this.app.secretStorage?.getSecret(reference) ?? null,
      extractImageReferences,
      renderArticle,
      createObjectURL: (bytes, mime) => {
        const url = URL.createObjectURL(new Blob([bytes], { type: mime }));
        this.previewImages.set(url, `data:${mime};base64,${Buffer.from(bytes).toString('base64')}`);
        return url;
      },
      revokeObjectURL: (url) => { this.previewImages.delete(url); URL.revokeObjectURL(url); },
      createClient: () => { throw new Error('paired-write-closed'); },
      createPublisher: () => { throw new Error('paired-write-closed'); },
      getStore: () => null,
      pathExists: (oldPath) => !!this.app.vault.getAbstractFileByPath(oldPath),
      onPreview: (preview) => {
        if (this.legacyInstallState.blocked) {
          const migrationIssue = { code: 'legacy_install_migration', message: issueMessage(this.settings.uiLanguage, 'legacy_install_migration') };
          preview = { ...preview, status: 'warning', issues: [migrationIssue, ...(preview.issues || []).filter(issue => issue.code !== migrationIssue.code)],
            canPublish: false, canRestore: false, needsCheck: false, manualRequired: false };
        }
        this.lastPreview = preview;
        this.currentView?.update(preview);
      },
      onAction: (state) => {
        this.currentView?.setBusy(state.busy);
        if (state.result) this.currentView?.showAction(resultMessage(this.settings.uiLanguage, state.result));
      },
    });

    this.registerView(VIEW_TYPE, (leaf) => new BlogPreviewView(leaf, this));
    this.ribbonButtonEl = this.addRibbonIcon('file-text', this.text('command.openPreview'), () => { void this.openPreview(); });
    this.registerLocalizedCommands();
    this.settingsTab = new BlogSettingsTab(this.app, this);
    this.addSettingTab(this.settingsTab);
    this.registerEvent(this.app.workspace.on('css-change', () => this.currentView?.renderFrame()));
    this.registerEvent(this.app.workspace.on('active-leaf-change', () => {
      this.articleModal?.activeContextChanged();
      this.invalidatePairedRecovery(false);
      this.controller.invalidate('active-leaf-change');
      this.scheduleRefresh();
    }));
    this.registerEvent(this.app.workspace.on('editor-change', (_editor, view) => {
      const active = this.selectedFile;
      const article = this.articleModal?.runtime?.snapshot();
      const compareOnConfirm = Boolean(article?.plan || article?.author);
      if (!compareOnConfirm && active !== this.app.workspace.getActiveFile() &&
          (!view?.file?.path || view.file.path === this.app.workspace.getActiveFile()?.path)) this.articleModal?.invalidate();
      if (!active || (view?.file?.path && view.file.path !== active.path)) return;
      this.invalidatePairedRecovery(!compareOnConfirm);
      this.controller.invalidate('editor-change');
      this.scheduleRefresh();
    }));
    this.registerEvent(this.app.vault.on('create', (file) => this.handleVaultChange(file?.path)));
    this.registerEvent(this.app.vault.on('modify', (file) => this.handleVaultChange(file?.path)));
    this.registerEvent(this.app.vault.on('delete', (file) => {
      this.articleModal?.invalidate();
      this.handleVaultChange(file?.path);
    }));
    this.registerEvent(this.app.vault.on('rename', (file, oldPath) => {
      this.invalidatePairedRecovery();
      if ([oldPath, file?.path].includes(this.settings.previewCssPath)) this.refreshStyle();
      const changed = this.controller.invalidate('vault-rename', oldPath) || this.controller.invalidate('vault-rename', file?.path);
      if (changed) this.scheduleRefresh();
      void this.controller.noteRenamed(file, oldPath)
        .then(associated => { if (associated) this.scheduleRefresh(); })
        .catch(() => { new Notice(this.text('notice.associationCheckFailed'), 5000); this.scheduleRefresh(); });
    }));
    this.refreshStyle();
  }

  getJournalStore() {
    return null;
  }

  async getPairedJournalDirectory() {
    return this.getPairedDataDirectory('journal', 'paired');
  }

  async getPairedDataDirectory(...segments) {
    if (this.legacyInstallState?.blocked || this.unloaded) return null;
    const adapter = this.app.vault?.adapter;
    if (typeof FileSystemAdapter !== 'function' || !(adapter instanceof FileSystemAdapter)
        || typeof adapter.getBasePath !== 'function' || !this.app.vault.configDir || !this.manifest?.id) return null;
    try {
      const root = adapter.getBasePath();
      const configDir = this.app.vault.configDir;
      if (!path.isAbsolute(root) || path.isAbsolute(configDir) ||
          configDir.split(/[\\/]/u).some(part => !part || part === '.' || part === '..') ||
          !/^[a-z0-9]+(?:-[a-z0-9]+)*$/u.test(this.manifest.id)) return null;
      const directory = path.join(root, configDir, 'plugins', this.manifest.id, ...segments);
      const entry = await inspectSafeEntry(directory, root);
      if (entry && !entry.isDirectory()) return null;
      if (this.app.vault.adapter !== adapter || adapter.getBasePath() !== root ||
          this.app.vault.configDir !== configDir) return null;
      return directory;
    } catch {
      return null;
    }
  }

  async openPreview() {
    if (this.previewOpening) return this.previewOpening;
    this.previewOpening = (async () => {
      const existingLeaf = this.app.workspace.getLeavesOfType(VIEW_TYPE)[0];
      const leaf = existingLeaf || this.app.workspace.getRightLeaf(false) || this.app.workspace.getLeaf(true);
      await leaf.setViewState({ type: VIEW_TYPE, active: true });
      this.app.workspace.revealLeaf(leaf);
      this.scheduleRefresh();
    })();
    try {
      await this.previewOpening;
    } finally {
      this.previewOpening = null;
    }
  }

  openArticleCheck(unassociated = false) {
    if (this.unloaded) return;
    if (this.legacyInstallState?.blocked) return this.runAction('article-check');
    this.articleModal?.close();
    const ownerWindow = this.app.workspace.containerEl?.ownerDocument?.defaultView;
    const { vault, workspace } = this.app;
    const getSelectionContext = () => ({ file: workspace.getActiveFile(), leaf: workspace.activeLeaf });
    const adapter = vault.adapter;
    const root = typeof FileSystemAdapter === 'function' && adapter instanceof FileSystemAdapter
      ? adapter.getBasePath?.() : null;
    const modal = new PairedArticleView(this.app, {
      unassociated,
      notePath: workspace.getActiveFile()?.path ?? '',
      text: key => this.text(key),
      siteLabel: safeSiteUrl(this.settings.siteUrl),
      getSelectionContext,
      openLinkedNote: async (notePath, stillCurrent) => {
        const file = vault.getAbstractFileByPath(notePath);
        if (!(file instanceof TFile)) return false;
        const existing = workspace.getLeavesOfType('markdown').find(leaf => leaf.view.file === file);
        const leaf = existing ?? workspace.getLeaf(false);
        if (!existing) await leaf.openFile(file, { active: false });
        if (!stillCurrent() || this.articleModal !== modal) return false;
        workspace.setActiveLeaf(leaf);
        if (workspace.getActiveFile() !== file) return false;
        this.openArticleCheck(true);
        return true;
      },
      chooseNote: typeof FuzzySuggestModal === 'function' ? selected => {
        const picker = new class extends FuzzySuggestModal {
          getItems() { return vault.getMarkdownFiles(); }
          getItemText(file) { return file.path; }
          onChooseItem(file) { selected(file.path); }
        }(this.app);
        picker.open();
      } : null,
      createRuntime: () => createPairedArticleRuntime({
        notes: createImportNotes({ vault, workspace, TFile, MarkdownView, ownerWindow, root, safeEntry: inspectSafeEntry,
          resolveImage: (reference, notePath) => this.app.metadataCache.getFirstLinkpathDest(reference, notePath) }),
        getStore: async () => {
          const directory = await this.getPairedDataDirectory('association');
          return directory && createAssociationStore(directory, ownerWindow?.navigator?.locks);
        },
        getAuthorJournal: async (binding, client) => {
          const directory = await this.getPairedJournalDirectory();
          return directory && createPairedJournal({ directory, site: binding.site, actor: binding.actor,
            locks: ownerWindow?.navigator?.locks, client });
        },
        onUnverified: () => new Notice(this.text('article.import-write-unverified'), 8000),
        ...this.#articleDependencies,
        ownerWindow,
        isOwnerCurrent: owner => this.app.workspace.containerEl?.ownerDocument?.defaultView === owner,
        getSettings: () => this.settings,
        getSecret: reference => this.app.secretStorage?.getSecret(reference) ?? null,
        getSelectionContext,
      }),
      onClosed: closed => { if (this.articleModal === closed) this.articleModal = null; },
    });
    this.articleModal = modal;
    modal.open();
  }

  openRestoreModal() {
    return this.runAction('restoreAssociation');
  }

  attachView(view) {
    this.currentView = view;
  }

  detachView(view) {
    if (this.currentView === view) this.currentView = null;
  }

  handleVaultChange(filePath) {
    const article = this.articleModal?.runtime?.snapshot();
    const compareOnConfirm = Boolean(article?.plan || article?.author);
    if (filePath === this.selectedFile?.path) this.invalidatePairedRecovery(!compareOnConfirm);
    else if (!compareOnConfirm && filePath === this.app.workspace.getActiveFile()?.path) this.articleModal?.invalidate();
    if (filePath && filePath === this.settings.previewCssPath) this.refreshStyle();
    if (this.controller.invalidate('vault-change', filePath)) this.scheduleRefresh();
  }

  refreshStyle() {
    if (this.unloaded) return;
    const generation = ++this.styleGeneration;
    const filePath = this.settings.previewCssPath || '';
    this.controller.invalidate('preview-style-change');
    this.customCss = '';
    this.styleMessage = '';
    this.currentView?.update(this.lastPreview);
    this.styleRefresh = readPreviewCss(this.app.vault.adapter, filePath).then(result => {
      if (this.unloaded || generation !== this.styleGeneration || filePath !== (this.settings.previewCssPath || '')) return;
      this.customCss = result.css;
      this.styleMessage = result.message ? 'style.cssFallback' : '';
      this.currentView?.update(this.lastPreview);
      this.scheduleRefresh();
    });
  }

  scheduleRefresh() {
    if (this.unloaded) return;
    clearTimeout(this.refreshTimer);
    this.refreshTimer = setTimeout(() => {
      this.refreshTimer = null;
      if (this.currentView) void this.controller.refresh();
    }, 140);
  }

  async updateSetting(key, value) {
    if (this.unloaded) return;
    if (this.legacyInstallState?.blocked) {
      new Notice(this.text('notice.legacyInstallMigration'), 8000);
      return;
    }
    if (!['siteUrl', 'username', 'secretRef', 'previewCssPath', 'previewLayout'].includes(key)) return;
    this.settings = pluginSettings({ ...this.settings, [key]: value });
    if (key === 'previewLayout') {
      this.currentView?.renderFrame();
    } else {
      this.invalidatePairedRecovery();
      this.controller.setSettings();
      if (key === 'previewCssPath') {
        this.refreshStyle();
      } else {
        this.lastPreview = null;
        this.currentView?.update(null);
      }
    }
    const snapshot = { ...this.settings };
    this._settingsSave = (this._settingsSave || Promise.resolve()).catch(() => {}).then(() => this.saveData(snapshot));
    try { await this._settingsSave; } catch {
      new Notice(this.text('notice.settingsSaveFailed'), 5000);
    }
    if (key !== 'previewLayout') this.scheduleRefresh();
  }

  async updateLocale(value) {
    if (this.unloaded) return;
    if (this.legacyInstallState?.blocked) {
      new Notice(this.text('notice.legacyInstallMigration'), 8000);
      return;
    }
    const uiLanguage = normalizeLocale(value);
    if (uiLanguage === this.settings.uiLanguage) return;
    this.settings = { ...this.settings, uiLanguage };
    const snapshot = { ...this.settings };
    this.registerLocalizedCommands();
    this.ribbonButtonEl?.setAttribute('aria-label', this.text('command.openPreview'));
    this.ribbonButtonEl?.setAttribute('title', this.text('command.openPreview'));
    this.currentView?.update(this.lastPreview);
    this.restoreModal?.render();
    this.settingsTab?.display();
    this.articleModal?.render();
    this._settingsSave = (this._settingsSave || Promise.resolve()).catch(() => {}).then(() => this.saveData(snapshot));
    try { await this._settingsSave; } catch {
      new Notice(this.text('notice.settingsSaveFailed'), 5000);
    }
  }

  async runAction(action) {
    if (this.legacyInstallState?.blocked) {
      new Notice(this.text('notice.legacyInstallMigration'), 8000);
      return;
    }
    if (!this.unloaded) new Notice(this.text('paired.writeClosed'), 5000);
    return { status: 'blocked', reason: 'paired-write-closed' };
  }

  invalidatePairedRecovery(invalidateArticle = true) {
    if (invalidateArticle) this.articleModal?.invalidate();
    this.recoveryRevision += 1;
    this.#pairedRuntime?.invalidate();
    this.currentView?.setBusy?.(false);
  }

  async runPairedAction(action) {
    if (this.unloaded || !['recover', 'connection'].includes(action)) return { status: 'stale' };
    if (this.legacyInstallState?.blocked) return this.runAction(action);
    if (this.recoveryBusy) return { status: 'busy' };
    const revision = this.recoveryRevision;
    this.recoveryBusy = true;
    this.currentView?.setBusy(true);
    try {
      const result = await (action === 'recover' ? this.#pairedRuntime.recover() : this.#pairedRuntime.testConnection());
      if (this.unloaded || revision !== this.recoveryRevision || result.status === 'stale') return { status: 'stale' };
      new Notice(this.text(`paired.${result.status}`), 5000);
      return result;
    } finally {
      this.recoveryBusy = false;
      if (!this.unloaded) this.currentView?.setBusy(false);
    }
  }

  async onunload() {
    this.unloaded = true;
    this.articleModal?.close();
    this.invalidatePairedRecovery();
    this.#pairedRuntime?.dispose();
    this.styleGeneration += 1;
    this.customCss = '';
    this.styleMessage = '';
    if (this.currentView?.frame) this.currentView.frame.srcdoc = '';
    clearTimeout(this.refreshTimer);
    this.refreshTimer = null;
    this.controller?.dispose();
    this.currentView = null;
  }
}

module.exports = NativeWordPressPlugin;
module.exports.default = NativeWordPressPlugin;
module.exports.VIEW_TYPE = VIEW_TYPE;
module.exports.BlogPreviewView = BlogPreviewView;
module.exports.BlogSettingsTab = BlogSettingsTab;
module.exports.buildFrameDocument = buildFrameDocument;
module.exports.articleWithoutLinks = articleWithoutLinks;
module.exports.safePostUrl = safePostUrl;
module.exports.readSelectedSource = readSelectedSource;
