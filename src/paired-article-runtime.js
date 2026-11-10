'use strict';

const { createPairedArticleReadClient } = require('./paired-client');

function createPairedArticleRuntime({
  ownerWindow, isOwnerCurrent, getSettings, getSecret, getSelectionContext,
  createClient = createPairedArticleReadClient, trustedCa,
}) {
  let generation = 0;
  let disposed = false;
  let active = null;
  let items = [];
  let selected = null;
  let listContext = null;
  let identity = null;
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
    state = { status: 'stale', page: 0, totalPages: 0, total: 0, result: null };
  }

  function snapshot() {
    return Object.freeze({ ...state, busy: active !== null, items: Object.freeze([...items]), selected });
  }

  async function run(action, page) {
    if (active) return { status: 'busy' };
    const refuse = status => { state = { ...state, status, result: null }; return { status }; };
    if (!ownerAvailable()) return refuse('unavailable');
    const settings = { ...getSettings() };
    const key = settingsKey(settings);
    const originContext = context();
    if (!settings.siteUrl || !settings.username || !settings.secretRef) return refuse('settings-missing');
    if (action === 'check' && (!selected || !listContext ||
        listContext.key !== key || !sameContext(listContext.context, originContext))) return refuse('selection-required');
    const post = selected?.id;
    const token = generation;
    const operation = { controller: new AbortController() };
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
    state = { ...state, status: 'loading', result: null };
    if (action === 'list') { items = []; selected = null; listContext = null; }
    try {
      const secret = await getSecret(settings.secretRef);
      requireCurrent();
      if (typeof secret !== 'string' || !secret) return (state = { ...state, status: 'secret-missing' });
      if (trust && (trust.siteUrl !== settings.siteUrl ||
          !(typeof trust.certificate === 'string' || Buffer.isBuffer(trust.certificate)))) {
        return (state = { ...state, status: 'unavailable' });
      }
      const client = createClient({ siteUrl: settings.siteUrl, username: settings.username, secret,
        signal: operation.controller.signal, ...(trust ? { trustedCa: trust.certificate } : {}) });
      const probed = await client.probe();
      requireCurrent();
      if (identity && (probed.site.id !== identity.site.id || probed.ownerID !== identity.ownerID)) {
        const error = new Error('Article identity changed');
        error.code = 'PAIRED_IDENTITY_MISMATCH';
        throw error;
      }
      identity = { site: { id: probed.site.id }, ownerID: probed.ownerID };
      if (action === 'list') {
        const listed = await client.listPosts({ page, perPage: 20 });
        requireCurrent();
        items = listed.items.map(item => Object.freeze({ ...item }));
        listContext = { key, context: originContext };
        state = { status: 'listed', page: listed.page, totalPages: listed.totalPages, total: listed.total, result: null };
      } else {
        await client.checkPostChanges(post);
        requireCurrent();
        const result = await client.getWork(post);
        requireCurrent();
        state = { ...state, status: 'checked', result: Object.freeze({ post: result.post,
          workState: result.workState, revision: result.revision, workComparison: result.workComparison,
          baseline: 'required', writeAuthorized: false }) };
      }
      return { status: state.status };
    } catch (error) {
      if (!current()) {
        if (token === generation) invalidate();
        return { status: 'stale' };
      }
      const status = error?.code === 'ARTICLE_READ_CHANGED' ? 'changed-during-read' :
        error?.code === 'PAIRED_PROTOCOL_UNSUPPORTED' ? 'incompatible' :
        error?.code === 'PAIRED_IDENTITY_MISMATCH' ? 'identity-changed' :
        error?.code === 'MISSING_CAPABILITY' || error?.status === 401 || error?.status === 403 ? 'permission-denied' :
        error?.status === 404 ? 'not-found' : error?.code === 'INVALID_RESPONSE' ? 'invalid-response' : 'failed';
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
      if (!ownerAvailable() || !items.includes(item) || !listContext ||
          listContext.key !== settingsKey(getSettings()) || !sameContext(listContext.context, context())) return false;
      generation += 1;
      active?.controller.abort();
      selected = item;
      state = { ...state, result: null, status: 'selected' };
      return true;
    },
    checkSelected: () => run('check'),
    invalidate,
    dispose() { disposed = true; invalidate(); },
  });
}

module.exports = { createPairedArticleRuntime };
