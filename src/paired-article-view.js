'use strict';

function previewDocument(document, { html, imageUrls, mode, document: siteDocument }) {
  if (!document) return '';
  const fragment = document.createElement('template');
  let styles = '';
  const themed = mode === 'theme';
  fragment.innerHTML = themed ? siteDocument : html;
  if (themed) {
    styles = [...fragment.content.querySelectorAll('style')].map(style => style.textContent).join('\n');
    if (!styles || !safePreviewCss(styles)) return '';
  }
  const images = new Set(imageUrls);
  for (const node of fragment.content.querySelectorAll('*')) {
    if (['script', 'style', 'link', 'meta', 'base', 'title', 'iframe', 'frame', 'object', 'embed', 'form',
      'input', 'button', 'audio', 'video', 'source', 'svg', 'template', 'noscript', 'portal', 'fencedframe'].includes(node.localName)) {
      node.remove();
      continue;
    }
    for (const attribute of [...node.attributes]) {
      if (attribute.name.startsWith('on') || attribute.namespaceURI || ['href', 'srcset', 'target', 'ping',
        'download', 'action', 'formaction', 'poster', 'background', 'srcdoc', 'is'].includes(attribute.name) ||
          (attribute.name === 'style' && (!themed || !safePreviewCss(attribute.value))) ||
          (attribute.name === 'src' && (node.localName !== 'img' || !images.has(attribute.value)))) {
        node.removeAttributeNode(attribute);
      }
    }
  }
  const policy = `default-src 'none'; img-src ${imageUrls.join(' ') || "'none'"}; base-uri 'none'; form-action 'none'${themed ?
    "; style-src 'unsafe-inline'" : ''}`;
  const styleTag = styles ? `<style>${styles}</style>` : '';
  return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${policy}"><meta name="referrer" content="no-referrer">${styleTag}</head><body>${fragment.innerHTML}</body></html>`;
}

function safePreviewCss(css) {
  return !/[<\\]|@import|(?:url|src|image(?:-set)?)\s*\(/iu.test(css);
}

function createPairedArticleView(Modal) {
  return class PairedArticleView extends Modal {
    constructor(app, { createRuntime, text, onClosed, chooseNote, openLinkedNote, getSelectionContext, siteLabel,
      unassociated = false, notePath = '' }) {
      super(app);
      this.createRuntime = createRuntime;
      this.text = text;
      this.onClosed = onClosed;
      this.chooseNote = chooseNote;
      this.openLinkedNote = openLinkedNote;
      this.getSelectionContext = getSelectionContext;
      this.selectionContext = getSelectionContext?.();
      this.siteLabel = siteLabel;
      this.unassociated = unassociated;
      this.notePath = notePath;
      this.targetPath = notePath;
      this.folder = '';
      this.revision = 0;
      this.opened = false;
    }

    onOpen() {
      this.opened = true;
      this.failed = false;
      this.running = false;
      this.focusLabel = null;
      this.listOpen = !this.unassociated;
      this.runtime = this.createRuntime();
      this.contentEl.classList?.add('notepress-article');
      this.modalEl?.classList.add('notepress-article-modal');
      this.headingEl = this.contentEl.createEl('h2', { text: this.text('article.title') });
      this.statusEl = this.contentEl.createEl('p', { cls: 'notepress-article-status',
        attr: { role: 'status', tabindex: '-1' } });
      this.bodyEl = this.contentEl.createEl('div', { cls: 'notepress-article-body' });
      void this.execute(() => this.openArticle());
    }

    async openArticle() {
      const revision = this.revision;
      if (this.unassociated && this.notePath) {
        const { status } = await this.runtime.loadBinding();
        if (!this.opened || this.revision !== revision) return;
        if (status === 'linked') return this.runtime.checkBinding();
        if (status && status !== 'unassociated') return;
      }
      this.listOpen = true;
      return this.runtime.listPage();
    }

    invalidate() {
      this.revision += 1;
      this.runtime?.invalidate();
      if (this.opened) this.render();
    }

    activeContextChanged() {
      const context = this.getSelectionContext();
      const previous = this.selectionContext;
      if (context.leaf === previous.leaf && context.file === previous.file) return;
      this.selectionContext = context;
      if (this.linkedNavigation) {
        this.linkedNavigation.contextChanged = true;
        if (context.leaf !== this.linkedNavigation.leaf || context.file?.path !== this.linkedNavigation.notePath) {
          this.linkedNavigation.focusChanged = true;
        }
      } else this.invalidate();
    }

    async navigateLinkedNote(state) {
      const revision = this.revision;
      const { notePath } = state.binding;
      const navigation = { leaf: this.getSelectionContext().leaf, notePath };
      this.linkedNavigation = navigation;
      const current = () => this.opened && this.revision === revision;
      let opened;
      try {
        opened = await this.openLinkedNote(notePath, () => {
          if (!current()) return false;
          this.activeContextChanged();
          return !navigation.focusChanged;
        });
      } catch {
        opened = false;
      } finally {
        this.linkedNavigation = null;
      }
      if (opened || !current()) return;
      if (navigation.contextChanged) {
        this.runtime.invalidate();
        await this.runtime.listPage(state.page);
        if (!current()) return;
        const item = this.runtime.snapshot().items.find(item => item.id === state.selected?.id);
        if (item && this.runtime.select(item)) await this.runtime.checkSelected(state.binding);
      }
      if (current() && this.runtime.snapshot().importStatus === 'open-linked-note') this.navigationFailed = true;
    }

    async execute(action, checkingSelection = false, busyLabel = 'article.loading') {
      if (!this.opened || (this.running && !(checkingSelection && this.checkingSelection))) return;
      const revision = this.revision;
      const runtime = this.runtime;
      const operation = {};
      this.pendingAction = operation;
      this.running = true;
      this.checkingSelection = checkingSelection;
      this.busyLabel = busyLabel;
      this.failed = false;
      this.navigationFailed = false;
      try {
        const pending = Promise.resolve(action());
        pending.catch(() => {});
        this.render();
        await pending;
      } catch {
        if (this.opened && this.pendingAction === operation && revision === this.revision) {
          runtime.invalidate();
          this.failed = true;
        }
      } finally {
        if (this.pendingAction === operation) {
          this.pendingAction = null;
          this.running = false;
          this.checkingSelection = false;
          if (this.opened) this.render();
        }
      }
    }

    render() {
      if (!this.opened) return;
      const state = this.runtime.snapshot();
      const busy = this.running || state.busy;
      const content = this.bodyEl;
      this.headingEl.textContent = this.text('article.title');
      const active = content.ownerDocument?.activeElement;
      const restoreFocus = active && content.contains(active);
      if (restoreFocus) this.focusLabel = active.getAttribute('aria-label') || active.textContent;
      content.empty();
      if (!busy && this.unassociated && !state.binding && !state.importStatus) {
        content.createEl('p', { text: this.text('article.unassociated') });
      }
      let status = `article.${state.status}`;
      if (state.importStatus) status = `article.import-${state.importStatus}`;
      if (state.author) status = `article.author-${state.author.status}`;
      if (state.author?.handbackVerified) status = 'article.author-preview-after-save';
      if (this.failed) status = 'article.action-failed';
      if (this.navigationFailed) status = 'article.import-open-linked-note-failed';
      if (busy) status = this.busyLabel;
      const message = this.text(status);
      if (this.statusEl.textContent !== message) this.statusEl.textContent = message;
      const createButton = (parent, label, action, disabled = false, { attr, selection, primary, busyLabel } = {}) => {
        const element = parent.createEl('button', { text: label, cls: primary ? 'mod-cta' : undefined,
          attr: { type: 'button', ...attr } });
        element.disabled = disabled || (busy && !(selection && this.checkingSelection));
        element.addEventListener('click', () => this.execute(action, selection, busyLabel));
        return element;
      };
      const button = createButton.bind(null, content);
      if (!(this.unassociated && state.binding)) {
        this.renderList(content, state, createButton);
      }
      if (!busy && !state.items.length && !state.binding && (this.failed || state.status !== 'listed')) {
        button(this.text('article.retry'), () => this.openArticle(), false, { primary: true });
      }
      if (state.selected && !state.binding) {
        content.createEl('p', { text: `${this.text('article.selectedPost')} ${state.selected.id} · ${state.selected.title}` });
        if (!busy && !state.result && !state.importStatus) button(this.text('article.check'), () => this.runtime.checkSelected(), false,
          { primary: true, selection: true });
      }
      if (state.result) {
        const diagnostics = content.createEl('details', { attr: state.importAvailable || state.binding ? {} : { open: '' } });
        diagnostics.createEl('summary', { text: this.text('article.details') });
        if (!state.binding) diagnostics.createEl('p', { text: this.text('article.baseline') });
        diagnostics.createEl('p', { text: this.text('article.work-' + state.result.workState) });
        if (state.result.workState !== 'unmanaged') {
          diagnostics.createEl('p', { text: `${this.text('article.revision')} ${state.result.revision}` });
          diagnostics.createEl('p', { text: this.text('article.work-' + state.result.workComparison) });
        }
      }
      this.renderImport(content, state, button, busy, createButton);
      this.renderAuthor(content, state.author, createButton);
      if (restoreFocus || (active === this.statusEl && this.focusLabel && !busy)) {
        const controls = [...content.querySelectorAll('button:not(:disabled), input:not(:disabled), textarea:not(:disabled), summary')]
          .filter(control => !control.closest('details:not([open])') || control.matches('details:not([open]) > summary'));
        const replacement = controls.find(control => (control.getAttribute('aria-label') || control.textContent) === this.focusLabel);
        const primary = !busy && controls.find(control => control.matches('.mod-cta'));
        const reviewTarget = !busy && content.querySelector('.notepress-article-review-target');
        const next = active === this.statusEl ? primary || reviewTarget || replacement : replacement || primary || reviewTarget;
        (next || this.statusEl).focus();
        if (!busy) this.focusLabel = null;
      }
    }

    renderList(content, state, createButton) {
      const list = content.createEl('details', { cls: 'notepress-article-list',
        attr: this.listOpen ? { open: '' } : {} });
      list.addEventListener('toggle', () => {
        if (list.isConnected) this.listOpen = list.open;
      });
      list.createEl('summary', { text: this.text('article.list') });
      if (!state.page || (!state.items.length && state.status !== 'listed')) return;
      const pagination = list.createEl('div', { cls: 'notepress-article-actions' });
      pagination.createEl('span', { text: `${this.text('article.page')} ${state.page} / ${state.totalPages}` });
      createButton(pagination, this.text('article.previous'), () => this.runtime.listPage(state.page - 1), state.page <= 1);
      createButton(pagination, this.text('article.next'), () => this.runtime.listPage(state.page + 1), state.page >= state.totalPages);
      if (!state.items.length) list.createEl('p', { text: this.text('article.emptyPage') });
      const results = list.createEl('div', { cls: 'notepress-article-results' });
      for (const item of state.items) {
        createButton(results, `${item.id} · ${item.title} · ${this.text('article.post-' + item.status)}`, async () => {
          if (!this.runtime.select(item)) return;
          const operation = this.pendingAction;
          const { status } = await this.runtime.checkSelected();
          if (this.pendingAction === operation && status === 'checked') this.listOpen = false;
        }, false, { selection: true, attr: { 'aria-pressed': String(state.selected?.id === item.id) } });
      }
    }

    renderAuthor(content, state, createButton) {
      if (!state) return;
      const text = key => this.text(`article.author-${key}`);
      if (state.previewFailed) content.createEl('p', { text: text('preview-failed') });
      if (state.themePreviewFailed) content.createEl('p', { text: text('theme-failed') });
      if (state.link) content.createEl('p', { text: state.link });
      if (state.missingImages?.length) {
        content.createEl('p', { text: this.text('article.import-missing-images') });
        for (const reference of state.missingImages) content.createEl('code', { text: reference });
      }
      if (state.uploadFiles?.length && state.status === 'local') {
        content.createEl('p', { text: text('upload-list') });
        const list = content.createEl('ul');
        for (const file of state.uploadFiles) list.createEl('li', { text: file });
      }
      if (state.imageIssues?.length) {
        const list = content.createEl('ul');
        for (const { line, reference, reason } of state.imageIssues) {
          const detail = text(`image-${reason}`);
          list.createEl('li', { text: line ? `${text('body-line')} ${line} · ${reference} · ${detail}` : detail });
        }
      }
      if (state.version && ['local', 'remote', 'conflict'].includes(state.status)) {
        for (const [label, body] of [['local-body', state.localBody], ['work-body', state.version.body]]) {
          const details = content.createEl('details');
          details.createEl('summary', { text: this.text(`article.import-${label}`) });
          details.createEl('pre', { text: body, cls: 'notepress-import-body' });
        }
      }
      const actions = content.createEl('div', { cls: 'notepress-article-actions' });
      const perform = (key, action, busyLabel) => createButton(actions, text(key),
        () => this.runtime.authorAction(action, state, action === 'save' ? state.preview?.requestedMode : undefined),
        false, { primary: true, busyLabel });
      if (state.status === 'local') {
        perform(state.uploadFiles?.length ? 'confirm-upload-save' : 'confirm-save', 'save', 'article.author-saving');
      }
      if (state.status === 'remote') perform('confirm-adopt', 'adopt');
      if (!state.preview && state.localBody !== undefined && ['aligned', 'saved', 'adopted', 'expired'].includes(state.status)) {
        createButton(actions, text('request-preview'), () => this.runtime.authorAction('preview', state), false,
          { primary: true, busyLabel: 'article.author-preview-loading' });
      }
      if (state.version && ['aligned', 'saved', 'adopted', 'expired', 'preview', 'local',
        'unsupported-image', 'unsupported-body', 'upload-forbidden'].includes(state.status)) {
        const display = content.createEl('div', { cls: 'notepress-article-actions' });
        const previewButton = (key, mode) => createButton(display, text(key),
          () => this.runtime.authorAction('preview', state, mode), false,
          { busyLabel: 'article.author-preview-loading' });
        if (state.preview || ['local', 'unsupported-image', 'unsupported-body', 'upload-forbidden'].includes(state.status)) {
          previewButton('builtin-mode', 'builtin');
        }
        previewButton('theme-mode', 'theme');
        if (state.preview) previewButton('refresh-preview', state.preview.requestedMode ?? 'builtin');
      }
      if (state.preview) {
        const preview = state.preview;
        const requestedTheme = preview.requestedMode === 'theme';
        let document = previewDocument(content.ownerDocument, preview);
        const localFallback = !document && preview.mode === 'theme';
        if (localFallback) document = previewDocument(content.ownerDocument, { ...preview, mode: 'builtin' });
        content.createEl('h3', { text: text('work-preview'),
          cls: 'notepress-article-review-target', attr: { tabindex: '-1' } });
        if (state.status !== 'preview') content.createEl('p', { text: text('saved-version-only') });
        const mode = text(!localFallback && preview.mode === 'theme' ? 'theme-mode' : 'builtin-mode');
        const explanation = localFallback ? text('invalid-theme') :
          requestedTheme ? preview.notice ?? text('older-server') : '';
        const notice = [mode, explanation].filter(Boolean).join(' · ');
        content.createEl('p', { text: notice });
        if (document) {
          const frame = content.createEl('iframe', { cls: 'notepress-author-preview',
            attr: { title: text('work-draft'), sandbox: '', referrerpolicy: 'no-referrer' } });
          const publish = state.status === 'preview' && createButton(content, text('confirm-publish'),
            () => this.runtime.authorAction('publish', state), true, { busyLabel: 'article.author-publishing' });
          frame.addEventListener('load', () => {
            if (publish && this.opened && !this.running && this.runtime.snapshot().author === state) publish.disabled = false;
          }, { once: true });
          frame.srcdoc = document;
        } else content.createEl('p', { text: text('preview-failed') });
      }
      if (state.recoverable) perform('recover-operation', 'recover');
      if (state.status === 'upload-pending') {
        createButton(actions, text('abandon-upload'), () => this.runtime.authorAction('abandon-upload', state), false);
      }
    }

    renderImport(content, state, button, busy, createButton) {
      const label = key => this.text('article.import-' + key);
      const paragraph = text => content.createEl('p', { text });
      if (state.binding) {
        const { site, post, title, notePath, revision } = state.binding;
        paragraph(`${this.text('article.author-work-draft')} · ${state.author?.version?.title ?? (title || `#${post}`)} · #${post} · r${state.author?.version?.revision ?? revision}`);
        paragraph(`${label('local-note')} · ${notePath}`);
        const details = content.createEl('details');
        details.createEl('summary', { text: this.siteLabel && state.author?.status !== 'identity-changed' ?
          `${label('linked-site')} · ${this.siteLabel}` : label('site') });
        details.createEl('code', { text: site });
        if (!state.matched && state.binding.localBody !== state.binding.remoteBody) paragraph(label('pending-at-import'));
        if (state.importStatus === 'open-linked-note' && this.openLinkedNote) {
          button(label('open-linked-note'), () => this.navigateLinkedNote(state), false, { primary: true });
        } else if (!busy && notePath === this.notePath && (!state.author ||
            ['failed', 'unavailable', 'permission-denied', 'not-found', 'invalid-response',
              'changed', 'identity-changed', 'storage-unavailable', 'unsupported-note', 'busy'].includes(state.author.status))) {
          button(label('check-binding'), () => this.runtime.checkBinding(), false, { primary: true });
        }
      }
      if (state.matched) {
        const { pending, localChanged, remoteChanged } = state.matched;
        if (localChanged || remoteChanged) paragraph(label(localChanged && remoteChanged ? 'both-changed' :
          localChanged ? 'local-changed' : 'remote-changed'));
        if (pending) paragraph(label('pending'));
      }
      if (state.unavailableImages.length) {
        paragraph(label('missing-images'));
        for (const reference of state.unavailableImages) content.createEl('code', { text: reference.slice(0, 180) });
      }
      if (!state.importAvailable) return;
      content.createEl('h3', { text: label('title') });
      const plan = state.plan;
      const target = plan ? content.createEl('details', { cls: 'notepress-article-target' }) : content;
      if (plan) target.createEl('summary', { text: label('change-target') });
      const field = (parent, title, property) => {
        const wrapper = parent.createEl('label', { cls: 'notepress-article-field' });
        wrapper.createEl('span', { text: label(title) });
        const input = wrapper.createEl('input', { attr: { type: 'text', name: title, 'aria-label': label(title),
          autocomplete: 'off', spellcheck: 'false' } });
        input.value = this[property];
        input.disabled = busy;
        input.addEventListener('input', () => { this[property] = input.value; });
      };
      field(target, 'folder', 'folder');
      createButton(target, label('new'), () => {
        this.mergeText = undefined;
        return this.runtime.prepare('new', this.folder.trim());
      }, false, { primary: !state.plan });
      field(target, 'note-path', 'targetPath');
      const targetActions = target.createEl('div', { cls: 'notepress-article-actions' });
      if (this.chooseNote) {
        const revision = this.revision;
        const selected = state.selected;
        createButton(targetActions, label('choose-note'), () => this.chooseNote(notePath => {
          if (!this.opened || this.revision !== revision || this.running || this.runtime.snapshot().selected !== selected) return;
          this.targetPath = notePath;
          this.mergeText = undefined;
          void this.execute(() => this.runtime.prepare('existing', notePath));
        }));
      }
      createButton(targetActions, label('existing'), () => {
        this.mergeText = undefined;
        return this.runtime.prepare('existing', this.targetPath.trim());
      });
      if (state.retryPath) {
        button(`${label('retry-note')} ${state.retryPath}`, () => {
          this.targetPath = state.retryPath;
          this.mergeText = undefined;
          return this.runtime.prepare('existing', state.retryPath);
        });
      }
      if (!plan) return;
      content.createEl('p', { text: `${label('target')} ${plan.notePath}`,
        cls: 'notepress-article-review-target', attr: { tabindex: '-1' } });
      paragraph(`${label('work-title')} ${plan.draft.title}`);
      paragraph(label('references'));
      if (plan.draft.hasExcerpt || plan.draft.hasTerms) paragraph(label('metadata'));
      const showBody = (title, body) => {
        const details = content.createEl('details', { attr: { open: '' } });
        details.createEl('summary', { text: label(title) });
        details.createEl('pre', { text: body, cls: 'notepress-import-body' });
      };
      if (plan.localNote && plan.localBody !== plan.draft.body) {
        const local = plan.localBody.split('\n');
        const remote = plan.draft.body.split('\n');
        let start = 0;
        let end = 0;
        while (start < local.length && start < remote.length && local[start] === remote[start]) start++;
        while (end < local.length - start && end < remote.length - start &&
            local[local.length - 1 - end] === remote[remote.length - 1 - end]) end++;
        paragraph(`${label('diff')} ${start + 1}`);
        showBody('local-body', local.slice(start, local.length - end).join('\n'));
        showBody('remote-diff', remote.slice(start, remote.length - end).join('\n'));
      }
      const fullBody = content.createEl('details');
      fullBody.createEl('summary', { text: label('work-body') });
      fullBody.createEl('pre', { text: plan.draft.body, cls: 'notepress-import-body' });
      if (!plan.localNote || plan.localBody === plan.draft.body) fullBody.setAttribute('open', '');
      const choices = content.createEl('div', { cls: 'notepress-article-actions' });
      const choose = createButton.bind(null, choices);
      if (!plan.localNote || plan.localBody === plan.draft.body) {
        choose(label('confirm'), () => this.runtime.confirm(plan, 'adopt'), false, { primary: true });
        return;
      }
      choose(label('keep'), () => this.runtime.confirm(plan, 'keep'));
      choose(label('adopt'), () => this.runtime.confirm(plan, 'adopt'));
      choose(label('merge'), () => { this.mergeText ??= plan.localBody; });
      if (this.mergeText !== undefined) {
        const input = content.createEl('textarea', { attr: { name: 'merged-body', autocomplete: 'off',
          'aria-label': label('merged-body'), rows: '8' } });
        input.value = this.mergeText;
        input.disabled = busy;
        input.addEventListener('input', () => { this.mergeText = input.value; });
        button(label('confirm-merge'), () => this.runtime.confirm(plan, 'merge', this.mergeText));
      }
    }

    onClose() {
      this.opened = false;
      this.revision += 1;
      this.pendingAction = null;
      this.running = false;
      try { this.runtime?.dispose(); }
      finally {
        this.contentEl.empty();
        this.onClosed(this);
      }
    }
  };
}

module.exports = { createPairedArticleView, previewDocument };
