'use strict';

function previewDocument(document, { html, imageUrls }) {
  if (!document) return '';
  const fragment = document.createElement('template');
  fragment.innerHTML = html;
  const images = new Set(imageUrls);
  for (const node of fragment.content.querySelectorAll('*')) {
    if (['script', 'style', 'link', 'meta', 'base', 'iframe', 'frame', 'object', 'embed', 'form',
      'input', 'button', 'audio', 'video', 'source', 'svg', 'template'].includes(node.localName)) {
      node.remove();
      continue;
    }
    for (const attribute of [...node.attributes]) {
      if (attribute.name.startsWith('on') || attribute.namespaceURI || ['href', 'srcset', 'target', 'ping',
        'download', 'action', 'formaction', 'poster', 'background', 'style', 'srcdoc'].includes(attribute.name) ||
          (attribute.name === 'src' && (node.localName !== 'img' || !images.has(attribute.value)))) {
        node.removeAttributeNode(attribute);
      }
    }
  }
  const policy = `default-src 'none'; img-src ${imageUrls.join(' ') || "'none'"}; base-uri 'none'; form-action 'none'`;
  return `<!doctype html><html><head><meta charset="utf-8"><meta http-equiv="Content-Security-Policy" content="${policy}"><meta name="referrer" content="no-referrer"></head><body>${fragment.innerHTML}</body></html>`;
}

function createPairedArticleView(Modal) {
  return class PairedArticleView extends Modal {
    constructor(app, { createRuntime, text, onClosed, chooseNote, unassociated = false, notePath = '' }) {
      super(app);
      this.createRuntime = createRuntime;
      this.text = text;
      this.onClosed = onClosed;
      this.chooseNote = chooseNote;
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
      this.runtime = this.createRuntime();
      this.render();
      if (this.unassociated && this.notePath) void this.execute(() => this.runtime.loadBinding());
    }

    invalidate() {
      this.revision += 1;
      this.runtime?.invalidate();
      if (this.opened) this.render();
    }

    async execute(action) {
      if (!this.opened || this.running) return;
      const revision = this.revision;
      const runtime = this.runtime;
      const operation = {};
      this.pendingAction = operation;
      this.running = true;
      try {
        const pending = Promise.resolve(action());
        pending.catch(() => {});
        this.render();
        await pending;
      } catch {
        runtime?.dispose();
        if (this.opened && this.pendingAction === operation && revision === this.revision) this.failed = true;
      } finally {
        if (this.pendingAction === operation) {
          this.pendingAction = null;
          this.running = false;
          if (this.opened) this.render();
        }
      }
    }

    render() {
      if (!this.opened) return;
      const state = this.runtime.snapshot();
      const busy = this.running || state.busy;
      const content = this.contentEl;
      content.empty();
      content.createEl('h2', { text: this.text('article.title') });
      if (this.unassociated && !state.binding) content.createEl('p', { text: this.text('article.unassociated') });
      content.createEl('p', { text: this.text('article.observation') });
      const statuses = new Set(['idle', 'loading', 'listed', 'selected', 'checked', 'stale', 'unavailable',
        'settings-missing', 'secret-missing', 'selection-required', 'changed-during-read', 'incompatible',
        'identity-changed', 'permission-denied', 'not-found', 'invalid-response', 'failed']);
      const status = this.failed || !statuses.has(state.status) ? 'failed' : state.status;
      content.createEl('p', { text: this.text('article.' + status) });
      const button = (label, action, disabled = false) => {
        const element = content.createEl('button', { text: label, attr: { type: 'button' } });
        element.disabled = busy || disabled;
        element.addEventListener('click', () => this.execute(action));
        return element;
      };
      button(this.text('article.load'), () => { this.failed = false; return this.runtime.listPage(1); });
      if (state.page) {
        content.createEl('p', { text: `${this.text('article.page')} ${state.page} / ${state.totalPages}` });
        button(this.text('article.previous'), () => this.runtime.listPage(state.page - 1), state.page <= 1);
        button(this.text('article.next'), () => this.runtime.listPage(state.page + 1), state.page >= state.totalPages);
        if (!state.items.length) content.createEl('p', { text: this.text('article.emptyPage') });
      }
      for (const item of state.items) {
        button(`${item.id} · ${item.title} · ${this.text('article.post-' + item.status)}`, () => {
          this.runtime.select(item);
        });
      }
      if (state.selected) {
        content.createEl('p', { text: `${this.text('article.selectedPost')} ${state.selected.id} · ${state.selected.title}` });
      }
      button(this.text('article.check'), () => this.runtime.checkSelected(), !state.selected);
      if (state.result) {
        if (!state.binding) content.createEl('p', { text: this.text('article.baseline') });
        content.createEl('p', { text: this.text('article.work-' + state.result.workState) });
        if (state.result.workState !== 'unmanaged') {
          content.createEl('p', { text: `${this.text('article.revision')} ${state.result.revision}` });
          content.createEl('p', { text: this.text('article.work-' + state.result.workComparison) });
        }
      }
      this.renderImport(content, state, button, busy);
      this.renderAuthor(content, state.author, button);
    }

    renderAuthor(content, state, button) {
      if (!state) return;
      const text = key => this.text(`article.author-${key}`);
      const perform = (key, action) => button(text(key), () => this.runtime.authorAction(action, state));
      content.createEl('p', { text: text(state.status) });
      if (state.link) content.createEl('p', { text: state.link });
      if (state.missingImages?.length) {
        content.createEl('p', { text: this.text('article.import-missing-images') });
        for (const reference of state.missingImages) content.createEl('code', { text: reference });
      }
      if (state.version && ['local', 'remote', 'conflict'].includes(state.status)) {
        for (const [label, body] of [['local-body', state.localBody], ['work-body', state.version.body]]) {
          const details = content.createEl('details');
          details.createEl('summary', { text: this.text(`article.import-${label}`) });
          details.createEl('pre', { text: body, cls: 'notepress-import-body' });
        }
      }
      if (state.status === 'local') perform('confirm-save', 'save');
      if (state.status === 'remote') perform('confirm-adopt', 'adopt');
      if (state.localBody !== undefined && ['aligned', 'saved', 'adopted', 'expired'].includes(state.status)) {
        perform('request-preview', 'preview');
      }
      if (state.preview) {
        content.createEl('h3', { text: `${state.version.title} · #${state.version.post} · r${state.version.revision}` });
        const document = previewDocument(content.ownerDocument, state.preview);
        if (document) {
          const frame = content.createEl('iframe', { cls: 'notepress-author-preview',
            attr: { title: text('preview'), sandbox: '', referrerpolicy: 'no-referrer' } });
          const publish = button(text('confirm-publish'), () => this.runtime.authorAction('publish', state), true);
          frame.addEventListener('load', () => {
            if (this.opened && !this.running && this.runtime.snapshot().author === state) publish.disabled = false;
          }, { once: true });
          frame.srcdoc = document;
        }
      }
      if (state.recoverable) perform('recover-operation', 'recover');
    }

    renderImport(content, state, button, busy) {
      const label = key => this.text('article.import-' + key);
      const paragraph = text => content.createEl('p', { text });
      if (state.binding) {
        const { site, post, title, notePath, revision } = state.binding;
        paragraph(`${label('binding')} ${title || `#${post}`} · #${post} · ${notePath} · ${label('version')} ${revision}`);
        content.createEl('code', { text: site });
        if (!state.matched && state.binding.localBody !== state.binding.remoteBody) paragraph(label('pending-at-import'));
        if (this.unassociated) button(label('check-binding'), () => this.runtime.checkBinding(), notePath !== this.notePath);
      }
      if (state.matched) {
        const { pending, localChanged, remoteChanged } = state.matched;
        if (localChanged || remoteChanged) paragraph(label(localChanged && remoteChanged ? 'both-changed' :
          localChanged ? 'local-changed' : 'remote-changed'));
        if (pending) paragraph(label('pending'));
      }
      if (state.importStatus) paragraph(label(state.importStatus));
      if (state.unavailableImages.length) {
        paragraph(label('missing-images'));
        for (const reference of state.unavailableImages) content.createEl('code', { text: reference.slice(0, 180) });
      }
      if (!state.importAvailable) return;
      content.createEl('h3', { text: label('title') });
      const field = (title, property) => {
        const input = content.createEl('input', { attr: { type: 'text', 'aria-label': label(title),
          placeholder: label(title) } });
        input.value = this[property];
        input.disabled = busy;
        input.addEventListener('input', () => { this[property] = input.value; });
      };
      field('folder', 'folder');
      button(label('new'), () => { this.mergeText = undefined; return this.runtime.prepare('new', this.folder.trim()); });
      field('note-path', 'targetPath');
      if (this.chooseNote) {
        const revision = this.revision;
        button(label('choose-note'), () => this.chooseNote(notePath => {
          if (!this.opened || this.revision !== revision || this.running) return;
          this.targetPath = notePath;
          this.mergeText = undefined;
          void this.execute(() => this.runtime.prepare('existing', notePath));
        }));
      }
      button(label('existing'), () => {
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
      const plan = state.plan;
      if (!plan) return;
      paragraph(`${label('target')} ${plan.notePath}`);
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
      showBody('work-body', plan.draft.body);
      if (!plan.localNote || plan.localBody === plan.draft.body) {
        button(label('confirm'), () => this.runtime.confirm(plan, 'adopt'));
        return;
      }
      button(label('keep'), () => this.runtime.confirm(plan, 'keep'));
      button(label('adopt'), () => this.runtime.confirm(plan, 'adopt'));
      button(label('merge'), () => { this.mergeText ??= plan.localBody; });
      if (this.mergeText !== undefined) {
        const input = content.createEl('textarea', { attr: { 'aria-label': label('merged-body'), rows: '8' } });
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
