'use strict';

function createPairedArticleView(Modal) {
  return class PairedArticleView extends Modal {
    constructor(app, { createRuntime, text, onClosed, unassociated = false }) {
      super(app);
      this.createRuntime = createRuntime;
      this.text = text;
      this.onClosed = onClosed;
      this.unassociated = unassociated;
      this.revision = 0;
      this.opened = false;
    }

    onOpen() {
      this.opened = true;
      this.failed = false;
      this.running = false;
      this.runtime = this.createRuntime();
      this.render();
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
          if (this.opened && revision === this.revision) this.render();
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
      if (this.unassociated) content.createEl('p', { text: this.text('article.unassociated') });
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
        content.createEl('p', { text: this.text('article.baseline') });
        content.createEl('p', { text: this.text('article.work-' + state.result.workState) });
        if (state.result.workState !== 'unmanaged') {
          content.createEl('p', { text: `${this.text('article.revision')} ${state.result.revision}` });
          content.createEl('p', { text: this.text('article.work-' + state.result.workComparison) });
        }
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

module.exports = { createPairedArticleView };
