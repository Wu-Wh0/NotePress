'use strict';

const { createPairedArticleReadClient, createPairedWordPressClient } = require('./paired-client');
const { runAuthorAction } = require('./paired-author');
const { newNotePath, splitNote, replaceBody, bindingFor, comparison } = require('./paired-import');
const { prepareImages, rewriteImages } = require('./paired-import-media');

function createPairedArticleRuntime({
  ownerWindow, isOwnerCurrent, getSettings, getSecret, getSelectionContext,
  createClient = createPairedArticleReadClient, trustedCa,
  notes, getStore, onUnverified, getAuthorJournal, createWriter = createPairedWordPressClient,
}) {
  let generation = 0;
  let disposed = false;
  let active = null;
  let items = [];
  let selected = null;
  let listContext = null;
  let identity = null;
  let draft = null;
  let plan = null;
  let binding = null;
  let importStatus = null;
  let matched = null;
  let observationContext = null;
  let recovery = null;
  let unavailableImages = [];
  let author = null;
  let state = { status: 'idle', page: 0, totalPages: 0, total: 0, result: null };
  const trust = trustedCa === undefined ? null : { siteUrl: trustedCa.siteUrl,
    certificate: Buffer.isBuffer(trustedCa.certificate) ? Buffer.from(trustedCa.certificate) : trustedCa.certificate };
  const settingsKey = value => JSON.stringify([value.siteUrl, value.username, value.secretRef]);
  const context = () => {
    const value = getSelectionContext();
    return { file: value?.file, leaf: value?.leaf, path: value?.file?.path ?? null };
  };
  const sameContext = (left, right) => left.file === right.file && left.leaf === right.leaf && left.path === right.path;
  const ownerAvailable = () => {
    try {
      return !disposed && ownerWindow?.closed === false && ownerWindow.window === ownerWindow &&
        ownerWindow.document?.defaultView === ownerWindow &&
        ownerWindow.location?.href === 'app://obsidian.md/index.html' && isOwnerCurrent(ownerWindow) === true;
    } catch { return false; }
  };

  function invalidate() {
    generation += 1;
    active?.controller.abort();
    items = [];
    selected = null;
    listContext = null;
    identity = null;
    clearImport();
    binding = null;
    state = { status: 'stale', page: 0, totalPages: 0, total: 0, result: null };
  }

  function clearImport() {
    draft = null;
    plan = null;
    importStatus = null;
    matched = null;
    observationContext = null;
    recovery = null;
    unavailableImages = [];
    author = null;
  }

  function snapshot() {
    return Object.freeze({ ...state, busy: active !== null, items: Object.freeze([...items]), selected,
      importAvailable: Boolean(draft && notes && !matched && (!binding || binding.post !== draft.post ||
        binding.site !== draft.site)), plan, importStatus, binding, matched,
      retryPath: recovery?.record.notePath, unavailableImages: Object.freeze([...unavailableImages]), author });
  }

  async function run(action, argument) {
    if (active) return { status: 'busy' };
    const refuse = status => { state = { ...state, status, result: null }; return { status }; };
    if (!ownerAvailable()) return refuse('unavailable');
    const settings = { ...getSettings() };
    const key = settingsKey(settings);
    const originContext = context();
    const authorAction = action.startsWith('author-');
    const local = action === 'prepare' || action === 'load-binding';
    const importing = action === 'prepare' || action === 'confirm' || action === 'load-binding' || authorAction;
    if (!local && (!settings.siteUrl || !settings.username || !settings.secretRef)) {
      if (authorAction) { author = { status: 'settings-missing' }; return { status: author.status }; }
      if (importing) { importStatus = 'settings-missing'; return { status: importStatus }; }
      return refuse('settings-missing');
    }
    if (action === 'check' && (!selected || !listContext ||
        listContext.key !== key || !sameContext(listContext.context, originContext))) return refuse('selection-required');
    if ((action === 'prepare' || action === 'confirm') && (!observationContext ||
        observationContext.key !== key || !sameContext(observationContext.context, originContext))) {
      clearImport();
      return { status: 'stale' };
    }
    const post = action === 'check-binding' ? binding?.post : selected?.id;
    if (action === 'check-binding' && (!post || originContext.path !== binding.notePath)) return refuse('selection-required');
    if (authorAction && (!getAuthorJournal || !binding || originContext.path !== binding.notePath)) {
      return refuse('selection-required');
    }
    const token = generation;
    const operation = { action, controller: new AbortController() };
    const current = () => token === generation && ownerAvailable() &&
      !operation.controller.signal.aborted && key === settingsKey(getSettings()) &&
      sameContext(originContext, context());
    const requireCurrent = () => {
      if (!current()) {
        operation.controller.abort();
        const error = new Error('Article read expired');
        error.code = 'ARTICLE_STALE';
        throw error;
      }
    };
    active = operation;
    if (!importing) {
      clearImport();
      state = { ...state, status: 'loading', result: null };
    }
    if (action === 'list' || action === 'check') binding = null;
    if (action === 'list') {
      items = [];
      selected = null;
      listContext = null;
    }
    const report = status => { importStatus = status; return { status }; };
    const store = async () => {
      const value = await getStore?.();
      requireCurrent();
      if (!value) throw importError('IMPORT_STORAGE');
      return value;
    };
    let writeStarted = false;
    let written = null;
    let compareAfterChange = null;

    async function buildPlan(nextDraft, kind, target, changed = false) {
      const notePath = kind === 'new' ? newNotePath(target, nextDraft.title) : target;
      const localNote = kind === 'existing' ? await notes.read(notePath) : null;
      requireCurrent();
      draft = nextDraft;
      plan = Object.freeze({ kind, target, notePath, localNote: localNote && Object.freeze(localNote),
        localBody: localNote ? splitNote(localNote.text).body : null, draft: Object.freeze(nextDraft) });
      return report(changed ? 'changed' : 'ready');
    }

    async function inspectAuthor(options, readAction, argument) {
      const writer = createWriter(options);
      const probed = await writer.probe();
      requireCurrent();
      if (probed.site.id !== binding.site || probed.ownerID !== binding.actor) {
        author = { status: 'identity-changed' };
        return { status: author.status };
      }
      const journal = await getAuthorJournal(binding, writer);
      requireCurrent();
      if (!journal) throw importError('IMPORT_STORAGE');
      const association = await store();
      const dependencies = { client: writer, notes, association, journal, requireCurrent,
        origin: new URL(settings.siteUrl).origin, uploadAllowed: probed.capabilities?.upload_files === true };
      const outcome = await runAuthorAction({ ...dependencies, action: readAction, previous: author, binding,
        previewMode: argument });
      requireCurrent();
      author = outcome.state;
      binding = Object.freeze(outcome.binding);
      if (readAction === 'author-save' && author.status === 'saved') {
        const saved = author;
        try {
          const next = await runAuthorAction({ ...dependencies, action: 'author-preview', previous: saved, binding,
            previewMode: argument });
          requireCurrent();
          author = next.state.status === 'preview' ? { ...next.state, handbackVerified: true } :
            { ...saved, previewFailed: true };
        } catch {
          requireCurrent();
          author = { ...saved, previewFailed: true };
        }
      }
      return { status: author.status };
    }

    try {
      if (action === 'load-binding') {
        binding = null;
        clearImport();
        if (!originContext.path || !getStore || !ownerAvailable()) return { status: 'unassociated' };
        const record = (await (await store()).list()).find(entry => entry.notePath === originContext.path);
        requireCurrent();
        binding = record ? Object.freeze(record) : null;
        return report(binding ? 'linked' : null);
      }
      if (action === 'prepare') {
        plan = null;
        if (!draft || !notes || !['new', 'existing'].includes(argument.kind)) return report('no-work');
        return await buildPlan(draft, argument.kind, argument.target);
      }
      const secret = await getSecret(settings.secretRef);
      requireCurrent();
      if (typeof secret !== 'string' || !secret) {
        if (authorAction) { author = { status: 'secret-missing' }; return { status: author.status }; }
        return importing ? report('secret-missing') : (state = { ...state, status: 'secret-missing' });
      }
      if (trust && (trust.siteUrl !== settings.siteUrl ||
          !(typeof trust.certificate === 'string' || Buffer.isBuffer(trust.certificate)))) {
        if (authorAction) { author = { status: 'unavailable' }; return { status: author.status }; }
        return importing ? report('unavailable') : (state = { ...state, status: 'unavailable' });
      }
      const options = { siteUrl: settings.siteUrl, username: settings.username, secret,
        signal: operation.controller.signal, ...(trust ? { trustedCa: trust.certificate } : {}) };
      if (authorAction) return await inspectAuthor(options, action, argument);
      const client = createClient(options);
      const probed = await client.probe();
      requireCurrent();
      if (action === 'check-binding' && (probed.site.id !== binding.site || probed.ownerID !== binding.actor)) {
        return refuse('identity-changed');
      }
      if (identity && (probed.site.id !== identity.site.id || probed.ownerID !== identity.ownerID)) {
        const error = new Error('Article identity changed');
        error.code = 'PAIRED_IDENTITY_MISMATCH';
        throw error;
      }
      identity = { site: { id: probed.site.id }, ownerID: probed.ownerID };
      if (action === 'check' && argument && (argument.site !== identity.site.id || argument.actor !== identity.ownerID ||
          argument.post !== post)) return refuse('identity-changed');
      if (action === 'list') {
        const listed = await client.listPosts({ page: argument, perPage: 20 });
        requireCurrent();
        items = listed.items.map(item => Object.freeze({ ...item }));
        listContext = { key, context: originContext };
        state = { status: 'listed', page: listed.page, totalPages: listed.totalPages, total: listed.total, result: null };
      } else {
        if (action === 'check' && notes && getStore) {
          const entries = await (await store()).list();
          requireCurrent();
          const linked = entries.find(entry => entry.site === probed.site.id && entry.post === post);
          if (argument && (linked?.notePath !== argument.notePath || linked.actor !== argument.actor)) {
            return refuse('identity-changed');
          }
          if (linked) {
            state = { ...state, status: 'checked' };
            if (linked.actor !== probed.ownerID) {
              report('identity-changed');
              return { status: 'checked' };
            }
            binding = Object.freeze(linked);
            if (originContext.path !== binding.notePath) {
              report('open-linked-note');
              return { status: 'checked' };
            }
            if (getAuthorJournal) {
              await inspectAuthor(options, 'author-check');
              return { status: 'checked' };
            }
          }
        }
        await client.checkPostChanges(post);
        requireCurrent();
        const result = await client.getWork(post, { forImport: Boolean(notes) });
        requireCurrent();
        const nextDraft = result.draft && Object.freeze({ ...result.draft,
          ...(result.draft.media ? { media: Object.freeze(result.draft.media.map(Object.freeze)) } : {}) });
        if (nextDraft && (nextDraft.site !== probed.site.id || nextDraft.actor !== probed.ownerID ||
            nextDraft.post !== post || typeof nextDraft.title !== 'string' || typeof nextDraft.body !== 'string')) {
          throw importError('IMPORT_IDENTITY');
        }
        if (action === 'confirm') {
          const pending = argument.plan;
          if (!nextDraft) { clearImport(); return report('no-work'); }
          if (nextDraft.site !== pending.draft.site || nextDraft.actor !== pending.draft.actor) {
            clearImport();
            return report('identity-changed');
          }
          if (JSON.stringify(nextDraft) !== JSON.stringify(pending.draft)) {
            return await buildPlan(nextDraft, pending.kind, pending.target, true);
          }
          compareAfterChange = () => buildPlan(nextDraft, pending.kind, pending.target, true);
          const { localNote, localBody, notePath } = pending;
          const chosenBody = argument.choice === 'merge' ? argument.body :
            argument.choice === 'keep' ? localBody : nextDraft.body;
          if (typeof chosenBody !== 'string') return report('invalid-note');
          const prefix = localNote ? splitNote(localNote.text).prefix : '';
          if (chosenBody !== localBody) replaceBody(prefix, chosenBody);
          const associationStore = await store();
          return await associationStore.withLock(async (entries, stage) => {
            requireCurrent();
            unavailableImages = [];
            const conflict = entries.find(entry => notes.samePath(entry.notePath, notePath) ||
              (entry.site === nextDraft.site && entry.post === post));
            if (conflict) {
              if (conflict.site === nextDraft.site && conflict.actor === nextDraft.actor && conflict.post === post &&
                  notes.samePath(conflict.notePath, notePath) && localNote) {
                binding = Object.freeze(conflict);
                matched = comparison(conflict, nextDraft, localBody);
                recovery = null;
                plan = null;
                return report('linked');
              }
              return report('already-linked');
            }
            const migrated = argument.choice === 'keep' ? null : await prepareImages(chosenBody, nextDraft, {
              siteUrl: settings.siteUrl, signal: operation.controller.signal, trustedCa: trust?.certificate,
              checkMedia: id => client.checkImportMedia(post, id),
            }, requireCurrent);
            if (migrated?.files.length) {
              await client.checkPostChanges(post);
              requireCurrent();
              const refreshed = await client.getWork(post, { forImport: true });
              requireCurrent();
              if (!refreshed.draft) { clearImport(); return report('no-work'); }
              if (refreshed.draft.site !== nextDraft.site || refreshed.draft.actor !== nextDraft.actor ||
                  refreshed.draft.post !== post) return report('identity-changed');
              if (JSON.stringify(refreshed.draft) !== JSON.stringify(nextDraft)) {
                return buildPlan(refreshed.draft, pending.kind, pending.target, true);
              }
            }
            const previousWrite = argument.choice === 'keep' && recovery?.record.notePath === notePath &&
              recovery.record.site === nextDraft.site && recovery.record.post === post ? recovery : null;
            const media = [...(previousWrite?.record.media ?? [])];
            for (const image of migrated?.files ?? []) {
              try {
                await notes.saveImage(notePath, image, requireCurrent);
                media.push({ id: image.id, target: image.target });
              } catch {
                requireCurrent();
                migrated.unavailable.add(`notepress-media:${image.id}`);
              }
            }
            const resolvedBody = migrated ? rewriteImages(chosenBody, migrated.images, media) : chosenBody;
            const output = localNote && resolvedBody === localBody ? localNote.text :
              replaceBody(prefix, resolvedBody);
            const record = Object.freeze(bindingFor(nextDraft, notePath, splitNote(output).body, media));
            const save = stage(record);
            const beginWrite = () => { requireCurrent(); writeStarted = true; };
            if (!localNote) {
              await notes.create(notePath, output, beginWrite);
            } else {
              await notes.confirm(notePath, localNote, output, requireCurrent, beginWrite);
            }
            const missing = [...(migrated?.unavailable ?? previousWrite?.missing ?? [])];
            if (writeStarted) written = { record, missing };
            if (!writeStarted) requireCurrent();
            await save();
            if (current()) {
              binding = record;
              matched = comparison(record, nextDraft, resolvedBody);
              plan = null;
              recovery = null;
              unavailableImages = missing;
              report('imported');
            }
            return { status: 'imported' };
          });
        }
        draft = action === 'check-binding' ? null : nextDraft ?? null;
        observationContext = { key, context: originContext };
        if (binding?.site === nextDraft?.site && binding?.post === post &&
            binding.actor === nextDraft.actor && originContext.path === binding.notePath) {
          try {
            const localNote = await notes.read(binding.notePath);
            requireCurrent();
            matched = comparison(binding, nextDraft, splitNote(localNote.text).body);
          } catch (error) {
            requireCurrent();
            if (error.code?.startsWith('IMPORT_')) report('unsupported-note');
            else throw error;
          }
        }
        state = { ...state, status: 'checked', result: Object.freeze({ post: result.post,
          workState: result.workState, revision: result.revision, workComparison: result.workComparison,
          baseline: 'required', writeAuthorized: false }) };
      }
      return { status: state.status };
    } catch (error) {
      if (writeStarted && error?.code !== 'IMPORT_EXISTS') {
        if (!disposed) { plan = null; importStatus = 'write-unverified'; recovery = written; }
        onUnverified?.();
        return { status: 'write-unverified' };
      }
      if (!current()) {
        if (token === generation) invalidate();
        return { status: 'stale' };
      }
      if (error?.code === 'IMPORT_CHANGED' && compareAfterChange) {
        try { return await compareAfterChange(); }
        catch {
          if (!current()) return { status: 'stale' };
          plan = null;
          return report('unsupported-note');
        }
      }
      const importErrors = { IMPORT_TARGET: 'invalid-target', IMPORT_NOTE: 'invalid-note',
        IMPORT_BODY: 'unsupported-body', IMPORT_VIEW: 'unsupported-note', IMPORT_EXISTS: 'path-exists',
        IMPORT_STORAGE: 'storage-unavailable', IMPORT_BUSY: 'busy', IMPORT_IDENTITY: 'identity-changed' };
      const status = error?.code === 'ARTICLE_READ_CHANGED' ? 'changed-during-read' :
        error?.code === 'PAIRED_PROTOCOL_UNSUPPORTED' ? 'incompatible' :
        error?.code === 'PAIRED_IDENTITY_MISMATCH' ? 'identity-changed' :
        error?.code === 'MISSING_CAPABILITY' || error?.status === 401 || error?.status === 403 ? 'permission-denied' :
        error?.status === 404 ? 'not-found' : error?.code === 'INVALID_RESPONSE' ? 'invalid-response' : 'failed';
      if (authorAction || (action === 'check' && binding && getAuthorJournal)) {
        author = { status: error?.code === 'PAIRED_JOURNAL_BUSY' || error?.code === 'IMPORT_BUSY' ? 'busy' :
          error?.code === 'IMPORT_STORAGE' ? 'storage-unavailable' :
          error?.status === 409 || error?.code === 'IMPORT_CHANGED' ? 'changed' :
            error?.code === 'IMPORT_VIEW' || error?.code === 'IMPORT_NOTE' ? 'unsupported-note' :
              error?.status === 422 ? 'unsupported-body' : status };
        return { status: author.status };
      }
      if (importing || (action === 'check' && error?.code === 'IMPORT_STORAGE')) return report(importErrors[error?.code] ??
        (action === 'load-binding' ? 'storage-unavailable' : status));
      state = { ...state, status, result: null };
      return { status };
    } finally {
      operation.controller.abort();
      if (active === operation) active = null;
    }
  }

  return Object.freeze({
    snapshot,
    listPage(page = 1) {
      if (!Number.isSafeInteger(page) || page < 1) return Promise.resolve({ status: 'invalid-page' });
      return run('list', page);
    },
    select(item) {
      if ((active && active.action !== 'check') || !ownerAvailable() || !items.includes(item) || !listContext ||
          listContext.key !== settingsKey(getSettings()) || !sameContext(listContext.context, context())) return false;
      generation += 1;
      active?.controller.abort();
      active = null;
      clearImport();
      if (binding?.post !== item.id) binding = null;
      selected = item;
      state = { ...state, result: null, status: 'selected' };
      return true;
    },
    checkSelected: expectedBinding => run('check', expectedBinding),
    loadBinding: () => run('load-binding'),
    checkBinding: () => run(getAuthorJournal ? 'author-check' : 'check-binding'),
    authorAction(kind, reviewed, previewMode = 'builtin') {
      if (author !== reviewed || !['adopt', 'save', 'preview', 'publish', 'recover', 'abandon-upload'].includes(kind) ||
          !['builtin', 'theme'].includes(previewMode)) {
        return Promise.resolve({ status: 'stale' });
      }
      return run(`author-${kind}`, previewMode);
    },
    prepare: (kind, target) => run('prepare', { kind, target }),
    confirm(confirmedPlan, choice, body) {
      if (!plan || plan !== confirmedPlan || !['keep', 'adopt', 'merge'].includes(choice) ||
          (plan.kind === 'new' && choice !== 'adopt')) return Promise.resolve({ status: 'stale' });
      return run('confirm', { plan, choice, body });
    },
    invalidate,
    dispose() { disposed = true; invalidate(); },
  });
}

function importError(code) {
  return Object.assign(new Error(code), { code });
}

module.exports = { createPairedArticleRuntime };
