'use strict';

const crypto = require('node:crypto');
const { createWordPressClient, createRestConnection, WordPressClientError } = require('./wordpress-client');

const SITE = /^np-home-sha256:[a-f0-9]{64}$/u;
const BASE = /^np-native-state-v1:sha256:[a-f0-9]{64}$/u;
const CONTENT = /^np-content-v2:sha256:[a-f0-9]{64}$/u;
const HASH = /^[a-f0-9]{64}$/u;
const OPERATION = /^[A-Za-z0-9._:-]{1,64}$/u;
const WORK_KEYS = ['schema', 'action', 'site', 'actor', 'post', 'operation_id',
  'expected_epoch', 'expected_revision', 'expected_content_digest', 'base', 'content'];
const TERMINAL_FEATURES = ['operation_end', 'operation_status'];
const TERMINAL_VERSIONS = {
  operation_end_request: 'np-operation-end-request-v1', operation_terminal: 'np-operation-terminal-v1',
};
const FEATURES = ['list_posts', 'operation_read', 'work_read', 'prepare_work', 'adopt_work',
  ...TERMINAL_FEATURES,
  'save_work', 'reconcile_work', 'release_work', 'create_draft', 'preview', 'preview_receipt', 'publish', 'media_write'];
const VERSIONS = {
  work_state: 'np-work-state-v1', work_preparation: 'np-work-preparation-v1',
  work_preparation_request: 'np-work-prepare-request-v1', operation_result: 'np-work-result-v1',
  owner_operation_result: 'np-owner-result-v1', operation_refusal_result: 'np-operation-refusal-v1',
  ...TERMINAL_VERSIONS,
  draft_request: 'np-draft-request-v1', draft_operation_result: 'np-draft-result-v1',
  media_upload_request: 'np-media-upload-request-v1', media_upload_result: 'np-media-upload-result-v1',
  media_abandoned_result: 'np-media-abandoned-result-v1', reconciliation_operation_result: 'np-reconciliation-result-v1',
  publication_operation_result: 'np-publication-result-v1',
  http_preview: 'np-http-preview-v1', preview_document: 'np-preview-document-v1',
  preview_qualification: 'np-preview-v1', qualified_publication_operation_result: 'np-qualified-publication-result-v1',
};
const RESULT_SCHEMAS = new Set(['np-work-result-v1', 'np-owner-result-v1', 'np-reconciliation-result-v1',
  'np-publication-result-v1', 'np-qualified-publication-result-v1', 'np-draft-result-v1', 'np-media-upload-result-v1',
  'np-media-abandoned-result-v1', 'np-operation-refusal-v1']);
const TERMINAL_RESULTS = {
  'adopt-work': ['np-work-result-v1'], 'save-work': ['np-work-result-v1'],
  'reconcile-work': ['np-reconciliation-result-v1'], 'release-work': ['np-owner-result-v1'],
  'publish-work': ['np-publication-result-v1', 'np-qualified-publication-result-v1'],
};
const TERMINAL_KEYS = ['schema', 'site', 'actor', 'post', 'action', 'operation_id',
  'request_hash', 'outcome', 'result_schema'];

function plain(value) {
  return value !== null && typeof value === 'object' && Object.getPrototypeOf(value) === Object.prototype;
}

function requireInput(condition) {
  if (!condition) throw new WordPressClientError('Paired request is invalid', { code: 'INVALID_ARGUMENT' });
}

function requireResponse(condition, write = false) {
  if (!condition) throw new WordPressClientError('Paired response could not be verified', {
    code: 'INVALID_RESPONSE', dispatched: true, indeterminate: write,
  });
}

function integer(value, minimum = 0) {
  return Number.isSafeInteger(value) && value >= minimum;
}

function keys(value, names) {
  return plain(value) && JSON.stringify(Object.keys(value).sort()) === JSON.stringify([...names].sort());
}

function canonical(value, depth = 0) {
  requireInput(depth <= 32);
  if (value === null || typeof value === 'boolean') return String(value);
  if (typeof value === 'number') {
    requireInput(Number.isSafeInteger(value));
    value = String(value);
  }
  if (typeof value === 'string') {
    requireInput(Buffer.from(value, 'utf8').toString('utf8') === value);
    return '"' + value.replace(/\r\n?/gu, '\n').replace(/[\x00-\x1f"\\]/gu, character =>
      character === '"' ? '\\"' : character === '\\' ? '\\\\' :
        `\\u${character.charCodeAt(0).toString(16).padStart(4, '0')}`) + '"';
  }
  if (Array.isArray(value)) {
    requireInput(Object.keys(value).length === value.length &&
      Object.keys(value).every((key, index) => key === String(index)));
    return '[' + value.map(entry => canonical(entry, depth + 1)).join(',') + ']';
  }
  requireInput(plain(value));
  const names = Object.keys(value).sort();
  requireInput(names.every(name => /^[\x20-\x7e]*$/u.test(name)));
  return '{' + names.map(name => canonical(name, depth + 1) + ':' + canonical(value[name], depth + 1)).join(',') + '}';
}

function pairedRequestHash(request) {
  requireInput(plain(request) && ['np-work-request-v1', 'np-qualified-publication-request-v1',
    'np-draft-request-v1', 'np-media-upload-request-v1'].includes(request.schema));
  const metadata = { ...request };
  if (request.schema === 'np-media-upload-request-v1') delete metadata.bytes;
  return crypto.createHash('sha256').update(canonical(metadata), 'utf8').digest('hex');
}

function copy(value) {
  canonical(value);
  return JSON.parse(JSON.stringify(value));
}

function contentInput(value) {
  return keys(value, ['markdown', 'title', 'excerpt', 'terms']) &&
    ['markdown', 'title', 'excerpt'].every(name => typeof value[name] === 'string') &&
    keys(value.terms, ['category', 'post_tag']) && ['category', 'post_tag'].every(name =>
      Array.isArray(value.terms[name]) && value.terms[name].every(term => integer(term, 1)));
}

function createPairedWordPressClient(options) {
  const fixed = { ...options };
  if (Buffer.isBuffer(fixed.trustedCa)) fixed.trustedCa = Buffer.from(fixed.trustedCa);
  const native = createWordPressClient(fixed);
  const { origin, basePath, requestJson } = createRestConnection(fixed);
  let binding;
  let pending;
  let terminalBinding;
  let terminalPending;
  const route = value => '/notepress/v1/' + value;

  function compatible(discovery, terminal = false) {
    if (discovery?.protocol?.version !== '1-controlled-candidate' ||
        discovery.protocol.mode !== 'paired-controlled' ||
        !(terminal ? TERMINAL_FEATURES : FEATURES).every(name => discovery.features?.[name] === true) ||
        !Object.entries(terminal ? TERMINAL_VERSIONS : VERSIONS)
          .every(([name, version]) => discovery.versions?.[name] === version) ||
        (!terminal && discovery.internal_renderer?.available !== true)) {
      throw new WordPressClientError('A compatible paired WordPress plugin is required', {
        code: 'PAIRED_PROTOCOL_UNSUPPORTED',
      });
    }
  }

  function discoveredBinding(identity, discovery) {
    const site = discovery.site;
    requireResponse(plain(site) && site.kind === 'home-url-bound' && typeof site.home_url === 'string' &&
      SITE.test(site.id) && site.id === 'np-home-sha256:' +
        crypto.createHash('sha256').update(site.home_url, 'utf8').digest('hex'));
    let home;
    try { home = new URL(site.home_url); } catch { requireResponse(false); }
    requireResponse(home.protocol === 'https:' && !home.username && !home.password && !home.search && !home.hash &&
      site.home_url === `${origin}${basePath}/`);
    if (identity.ownerID !== discovery.actor || [binding, terminalBinding].some(previous =>
      previous && (previous.site.id !== site.id || previous.ownerID !== discovery.actor))) {
      throw new WordPressClientError('Paired author or site identity changed', { code: 'PAIRED_IDENTITY_MISMATCH' });
    }
    return { ownerID: identity.ownerID, site: { ...site }, capabilities: { ...identity.capabilities } };
  }

  async function probe() {
    const [identity, discovery] = await Promise.all([
      native.probe(), requestJson({ route: route('capabilities') }),
    ]);
    compatible(discovery);
    binding = discoveredBinding(identity, discovery);
    return copy(binding);
  }

  async function probeTerminal() {
    const [user, discovery] = await Promise.all([
      requestJson({ route: '/wp/v2/users/me', query: { context: 'edit' } }),
      requestJson({ route: route('capabilities') }),
    ]);
    requireResponse(integer(user?.id, 1) && plain(user.capabilities));
    if (user.capabilities.edit_posts !== true) {
      throw new WordPressClientError('Post editing capability is required', {
        code: 'MISSING_CAPABILITY', capability: 'edit_posts', ownerID: user.id,
      });
    }
    compatible(discovery, true);
    terminalBinding = discoveredBinding({ ownerID: user.id, capabilities: { edit_posts: true } }, discovery);
    return terminalBinding;
  }

  async function identity() {
    if (binding) return binding;
    if (!pending) pending = probe().finally(() => { pending = null; });
    await pending;
    return binding;
  }

  async function terminalIdentity() {
    if (binding) return binding;
    if (terminalBinding) return terminalBinding;
    if (!terminalPending) terminalPending = probeTerminal().finally(() => { terminalPending = null; });
    await terminalPending;
    return terminalBinding;
  }

  function boundResponse(value, current, post, write = false) {
    requireResponse(plain(value) && value.site === current.site.id &&
      value.actor === current.ownerID && value.post === post, write);
  }

  async function intent(value, schema, action, readIdentity = identity) {
    const request = copy(value);
    const current = await readIdentity();
    requireInput(plain(request) && request.schema === schema && request.site === current.site.id &&
      request.actor === current.ownerID && integer(request.post, action === 'create-draft' ? 0 : 1) &&
      typeof request.operation_id === 'string' && OPERATION.test(request.operation_id) &&
      (action === undefined || request.action === action));
    return { request, current };
  }

  function result(value, current, request, hash, schemas, create = false, write = false) {
    boundResponse(value, current, create ? value?.post : request.post, write);
    requireResponse(schemas.includes(value.schema) && value.operation_id === request.operation_id &&
      value.request_hash === hash && (request.action === undefined || value.action === request.action) &&
      (create ? integer(value.post, value.schema === 'np-operation-refusal-v1' ? 0 : 1) : true), write);
    return value;
  }

  function terminalTuple(post, operation, hash, action) {
    requireInput(integer(post, 1) && typeof operation === 'string' && OPERATION.test(operation) &&
      typeof hash === 'string' && HASH.test(hash) && typeof action === 'string' &&
      Object.hasOwn(TERMINAL_RESULTS, action));
  }

  function terminalResult(value, current, request, write = false) {
    boundResponse(value, current, request.post, write);
    requireResponse(keys(value, TERMINAL_KEYS) && value.schema === 'np-operation-terminal-v1' &&
      value.action === request.action && value.operation_id === request.operation_id &&
      value.request_hash === request.request_hash &&
      ((value.outcome === 'not-committed' && value.result_schema === 'np-operation-refusal-v1') ||
        (value.outcome === 'committed' && TERMINAL_RESULTS[request.action].includes(value.result_schema))), write);
    return value;
  }

  async function write(value, hash, { endpoint, schema, action, results, create = false }) {
    requireInput(typeof hash === 'string' && HASH.test(hash));
    const { request, current } = await intent(value, schema, action);
    requireInput(pairedRequestHash(request) === hash);
    if (create) {
      requireInput(keys(request, ['schema', 'action', 'site', 'actor', 'post', 'operation_id', 'title']) &&
        request.post === 0 && typeof request.title === 'string' && request.title.trim() !== '');
    } else if (schema !== 'np-media-upload-request-v1') {
      requireInput(keys(request, schema === 'np-qualified-publication-request-v1' ?
        [...WORK_KEYS, 'preview_receipt'] : WORK_KEYS) &&
        integer(request.expected_epoch) && integer(request.expected_revision) && BASE.test(request.base) &&
        CONTENT.test(request.expected_content_digest) &&
        (['release-work', 'publish-work'].includes(action) ? request.content === null : contentInput(request.content)));
      if (action === 'publish-work') requireInput(typeof request.preview_receipt === 'string' && request.preview_receipt.length <= 16384);
    } else {
      requireInput(keys(request, ['schema', 'action', 'site', 'actor', 'post', 'operation_id', 'expected_epoch',
        'expected_revision', 'base', 'mime', 'length', 'sha256', 'bytes']) &&
        integer(request.expected_epoch) && integer(request.expected_revision) && BASE.test(request.base) &&
        ['image/png', 'image/jpeg'].includes(request.mime) && integer(request.length, 1) &&
        request.length <= 5242880 && HASH.test(request.sha256) && typeof request.bytes === 'string' &&
        request.bytes.length <= 6990508);
      const bytes = Buffer.from(request.bytes, 'base64');
      requireInput(bytes.toString('base64') === request.bytes && bytes.length === request.length &&
        crypto.createHash('sha256').update(bytes).digest('hex') === request.sha256);
    }
    const response = await requestJson({ route: route(create ? 'posts' : `posts/${request.post}/${endpoint}`),
      method: endpoint === 'work' ? 'PUT' : 'POST', jsonBody: request });
    return result(response, current, request, hash, results, create, true);
  }

  return {
    probe,
    async listPosts({ page = 1, perPage = 20 } = {}) {
      requireInput(integer(page, 1) && integer(perPage, 1) && perPage <= 100);
      const current = await identity();
      const response = await requestJson({ route: route('posts'), query: { page, per_page: perPage } });
      requireResponse(plain(response) && response.site?.id === current.site.id && response.actor === current.ownerID &&
        response.page === page && response.per_page === perPage && integer(response.total) &&
        integer(response.total_pages) && Array.isArray(response.items) && response.items.length <= perPage &&
        response.items.every(item => plain(item) && integer(item.id, 1) && item.owner === current.ownerID &&
          item.type === 'post' && ['draft', 'publish'].includes(item.status) && typeof item.title === 'string'));
      return response;
    },
    async getWork(post, { verifyContent = false } = {}) {
      requireInput(integer(post, 1));
      const current = await identity();
      const response = await requestJson({ route: route(`posts/${post}/work`) });
      boundResponse(response, current, post);
      requireResponse(response.schema === 'np-work-state-v1' && response.write_authorized === false &&
        ['unmanaged', 'active', 'released'].includes(response.authority?.state) &&
        integer(response.authority.writer_epoch) && integer(response.authority.revision) &&
        response.current?.schema === 'np-native-state-v1' && BASE.test(response.current.fingerprint) &&
        plain(response.current.snapshot?.native) &&
        ['baseline-required', 'matches', 'changed'].includes(response.comparison) &&
        (response.work === null || (plain(response.work) && response.work.schema === 'np-work-version-v1' &&
          response.work.site === current.site.id && response.work.actor === current.ownerID && response.work.post === post &&
          integer(response.work.writer_epoch, 1) && integer(response.work.revision, 1) &&
          OPERATION.test(response.work.operation_id) && CONTENT.test(response.work.content_digest) &&
          BASE.test(response.work.base) && response.work.content?.schema === 'np-content-v2' &&
          ['markdown', 'title', 'excerpt', 'html'].every(name => typeof response.work.content[name] === 'string'))));
      requireResponse(response.authority.state === 'unmanaged' ?
        response.work === null && response.authority.writer_epoch === 0 && response.authority.revision === 0 :
        response.work !== null && response.work.revision === response.authority.revision &&
          response.authority.writer_epoch === response.work.writer_epoch +
            (response.authority.state === 'released' ? 1 : 0));
      if (verifyContent) {
        const { snapshot, fingerprint } = response.current;
        const verifyDigest = (schema, value, expected) => expected === `${schema}:sha256:` +
          crypto.createHash('sha256').update(canonical(value), 'utf8').digest('hex');
        requireResponse(snapshot.site === current.site.id && snapshot.post_id === post &&
          snapshot.native.ID === post && snapshot.native.post_author === current.ownerID &&
          verifyDigest('np-native-state-v1', snapshot, fingerprint));
        if (response.work) {
          const { work } = response;
          requireResponse(work.native?.site === current.site.id && work.native.post_id === post &&
            verifyDigest('np-native-state-v1', work.native, work.base) &&
            work.content.domain === 'notepress-complete-content' && Array.isArray(work.content.terms) &&
            work.content.terms.length <= 128 && work.content.terms.every(term => plain(term) &&
              ['category', 'post_tag'].includes(term.taxonomy) && integer(term.term_id, 1)) &&
            Array.isArray(work.content.media) && work.content.media.length <= 32 &&
            work.content.media.every((item, index) => integer(item?.id, 1) &&
              (index === 0 || item.id > work.content.media[index - 1].id) && typeof item.source?.mime === 'string' &&
              typeof item.source.sha256 === 'string' && HASH.test(item.source.sha256)) &&
            verifyDigest('np-content-v2', work.content, work.content_digest) &&
            response.comparison === (work.base === fingerprint ? 'matches' : 'changed'));
        }
      }
      return response;
    },
    async prepareWork(value) {
      const { request, current } = await intent(value, 'np-work-prepare-request-v1');
      requireInput(['adopt-work', 'save-work', 'reconcile-work'].includes(request.action) &&
        keys(request, WORK_KEYS.filter(name => name !== 'expected_content_digest')) &&
        integer(request.expected_epoch) && integer(request.expected_revision) &&
        BASE.test(request.base) && contentInput(request.content));
      const response = await requestJson({ route: route(`posts/${request.post}/prepare`),
        method: 'POST', jsonBody: request });
      const prepared = response?.request;
      requireResponse(response?.schema === 'np-work-preparation-v1' && response.write_authorized === false &&
        keys(prepared, WORK_KEYS) && prepared.schema === 'np-work-request-v1' &&
        integer(prepared.expected_epoch) && integer(prepared.expected_revision) &&
        prepared.site === current.site.id && prepared.actor === current.ownerID && prepared.post === request.post &&
        prepared.operation_id === request.operation_id &&
        contentInput(prepared.content) && CONTENT.test(prepared.expected_content_digest) && HASH.test(response.request_hash));
      const original = { ...prepared, schema: request.schema };
      delete original.expected_content_digest;
      requireResponse(canonical(original) === canonical(request) && pairedRequestHash(prepared) === response.request_hash);
      return response;
    },
    async getPreview(value, mode = 'builtin') {
      requireInput(mode === 'builtin' || mode === 'theme');
      const request = copy(value);
      const current = await identity();
      requireInput(keys(request, ['schema', 'site', 'actor', 'post', 'writer_epoch', 'revision',
        'work_operation', 'base', 'content_digest']) && request.schema === 'np-preview-request-v1' &&
        request.site === current.site.id && request.actor === current.ownerID && integer(request.post, 1) &&
        integer(request.writer_epoch, 1) && integer(request.revision, 1) &&
        OPERATION.test(request.work_operation) && BASE.test(request.base) && CONTENT.test(request.content_digest));
      const response = await requestJson({ route: route(`posts/${request.post}/preview`),
        method: 'POST', jsonBody: request, previewMode: mode });
      const preview = response?.preview;
      requireResponse(response?.schema === 'np-http-preview-v1' && response.document_version === 'np-preview-document-v1' &&
        response.write_authorized === false && typeof response.document === 'string' &&
        (response.display_mode === undefined || (mode === 'theme' &&
          ['theme', 'builtin'].includes(response.display_mode) && typeof response.display_notice === 'string' &&
          response.display_notice.length > 0 && response.display_notice.length <= 1024 &&
          response.document.length <= 2097152)) &&
        preview?.schema === 'np-preview-v1' && typeof preview.html === 'string' &&
        typeof preview.receipt === 'string' && plain(preview.claims) &&
        ['site', 'actor', 'post', 'writer_epoch', 'revision', 'work_operation', 'base', 'content_digest']
          .every(name => preview.claims[name] === request[name]) &&
        preview.claims.html_hash === crypto.createHash('sha256').update(preview.html).digest('hex'));
      return response;
    },
    adoptWork: (request, hash) => write(request, hash, { endpoint: 'adopt', schema: 'np-work-request-v1',
      action: 'adopt-work', results: ['np-work-result-v1'] }),
    saveWork: (request, hash) => write(request, hash, { endpoint: 'work', schema: 'np-work-request-v1',
      action: 'save-work', results: ['np-work-result-v1'] }),
    reconcileWork: (request, hash) => write(request, hash, { endpoint: 'reconcile', schema: 'np-work-request-v1',
      action: 'reconcile-work', results: ['np-reconciliation-result-v1'] }),
    releaseWork: (request, hash) => write(request, hash, { endpoint: 'release', schema: 'np-work-request-v1',
      action: 'release-work', results: ['np-owner-result-v1'] }),
    publish: (request, hash) => write(request, hash, { endpoint: 'publish', schema: 'np-qualified-publication-request-v1',
      action: 'publish-work', results: ['np-qualified-publication-result-v1'] }),
    createDraft: (request, hash) => write(request, hash, { endpoint: 'posts', schema: 'np-draft-request-v1',
      action: 'create-draft', results: ['np-draft-result-v1'], create: true }),
    uploadImage: (request, hash) => write(request, hash, { endpoint: 'media', schema: 'np-media-upload-request-v1',
      action: 'upload-image', results: ['np-media-upload-result-v1'] }),
    async endOperation(value) {
      requireInput(keys(value, ['schema', 'site', 'actor', 'post', 'action', 'operation_id', 'request_hash']) &&
        value.schema === 'np-operation-end-request-v1');
      terminalTuple(value.post, value.operation_id, value.request_hash, value.action);
      const { request, current } = await intent(value, 'np-operation-end-request-v1', undefined, terminalIdentity);
      const response = await requestJson({ route: route(`posts/${request.post}/operation-end`),
        method: 'POST', jsonBody: request });
      return terminalResult(response, current, request, true);
    },
    async getOperationStatus(post, operation, hash, action) {
      terminalTuple(post, operation, hash, action);
      const current = await terminalIdentity();
      const response = await requestJson({ route: route(`posts/${post}/operation-status`),
        query: { operation_id: operation, request_hash: hash, action } });
      return terminalResult(response, current, { post, operation_id: operation, request_hash: hash, action });
    },
    async getOperation(post, operation, hash) {
      requireInput(integer(post, 1) && typeof operation === 'string' && OPERATION.test(operation) &&
        typeof hash === 'string' && HASH.test(hash));
      const current = await identity();
      const response = await requestJson({ route: route(`posts/${post}/operations/${operation}`),
        query: { request_hash: hash } });
      return result(response, current, { post, operation_id: operation }, hash, [...RESULT_SCHEMAS]);
    },
    async getCreationResult(operation, hash) {
      requireInput(typeof operation === 'string' && OPERATION.test(operation) && typeof hash === 'string' && HASH.test(hash));
      const current = await identity();
      const response = await requestJson({ route: route(`operations/${operation}`), query: { request_hash: hash } });
      return result(response, current, { operation_id: operation }, hash, ['np-draft-result-v1', 'np-operation-refusal-v1'], true);
    },
    async abandonImage(value) {
      const { request, current } = await intent(value, 'np-media-abandon-request-v1');
      requireInput(keys(request, ['schema', 'site', 'actor', 'post', 'operation_id', 'request_hash']) && HASH.test(request.request_hash));
      const response = await requestJson({ route: route(`posts/${request.post}/media-abandon`), method: 'POST', jsonBody: request });
      return result(response, current, request, request.request_hash,
        ['np-media-upload-result-v1', 'np-media-abandoned-result-v1'], false, true);
    },
  };
}

function createPairedArticleReadClient(options) {
  const fixed = { ...options };
  if (Buffer.isBuffer(fixed.trustedCa)) fixed.trustedCa = Buffer.from(fixed.trustedCa);
  const { origin, basePath, requestJson } = createRestConnection(fixed);
  let binding;
  let observation;
  let importMedia;
  const route = value => '/notepress/v1/' + value;
  const digest = (schema, value) => schema + ':sha256:' +
    crypto.createHash('sha256').update(canonical(value), 'utf8').digest('hex');
  const nativeStrings = ['post_type', 'post_status', 'post_title', 'post_content', 'post_content_filtered',
    'post_excerpt', 'post_name', 'guid', 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt',
    'comment_status', 'ping_status', 'permalink'];
  const nativeIntegers = ['ID', 'post_author', 'post_parent', 'menu_order'];

  function current() {
    requireInput(binding !== undefined);
    return binding;
  }

  function bound(value, post) {
    requireResponse(plain(value) && value.site === current().site.id &&
      value.actor === current().ownerID && value.post === post);
  }

  function snapshot(value, schema, post) {
    const publicState = schema === 'np-public-v1';
    requireResponse(keys(value, publicState ?
      ['domain', 'schema', 'content_rules', 'site', 'post_id', 'owner', 'native', 'source', 'terms', 'media'] :
      ['domain', 'schema', 'content_rules', 'site', 'post_id', 'native', 'terms', 'media']) &&
      value.domain === (publicState ? 'notepress-public' : 'notepress-native-state') &&
      value.schema === schema && value.content_rules === 'np-content-v1' &&
      value.site === current().site.id && value.post_id === post &&
      keys(value.native, [...nativeStrings, ...nativeIntegers, 'post_password_present', 'featured_media']) &&
      nativeStrings.every(name => typeof value.native[name] === 'string') &&
      nativeIntegers.every(name => Number.isSafeInteger(value.native[name]) &&
        (name === 'menu_order' || value.native[name] >= 0)) &&
      value.native.ID === post && value.native.post_author === current().ownerID &&
      value.native.post_type === 'post' && ['draft', 'publish'].includes(value.native.post_status) &&
      value.native.post_password_present === false &&
      keys(value.native.featured_media, ['exists', 'id']) &&
      typeof value.native.featured_media.exists === 'boolean' &&
      (value.native.featured_media.exists ? integer(value.native.featured_media.id, 1) :
        value.native.featured_media.id === null) &&
      Array.isArray(value.terms) && Array.isArray(value.media) && value.media.length <= 32);
    requireResponse(value.terms.every(term => keys(term, ['taxonomy', 'term_taxonomy_id', 'term_id',
      'name', 'slug', 'description', 'parent', 'term_order']) &&
      ['category', 'post_tag'].includes(term.taxonomy) &&
      ['name', 'slug', 'description'].every(name => typeof term[name] === 'string') &&
      ['term_taxonomy_id', 'term_id'].every(name => integer(term[name])) &&
      ((typeof term.parent === 'string' && /^(?:0|[1-9][0-9]*)$/u.test(term.parent) &&
        Number.isSafeInteger(Number(term.parent))) || integer(term.parent)) &&
      Number.isSafeInteger(term.term_order)));
    const image = value => keys(value, ['url', 'sha256', 'width', 'height', 'mime']) &&
      typeof value.url === 'string' && typeof value.sha256 === 'string' && HASH.test(value.sha256) &&
      integer(value.width, 1) && integer(value.height, 1) &&
      ['image/png', 'image/jpeg', 'image/gif', 'image/webp', 'image/avif'].includes(value.mime);
    requireResponse(value.media.every((media, index) => keys(media, ['id', 'owner', 'status', 'mime',
      'title', 'caption', 'description', 'alt', 'source', 'variants']) &&
      integer(media.id, 1) && (index === 0 || media.id > value.media[index - 1].id) && integer(media.owner) &&
      ['status', 'mime', 'title', 'caption', 'description'].every(name => typeof media[name] === 'string') &&
      keys(media.alt, ['exists', 'value']) && typeof media.alt.exists === 'boolean' &&
      (media.alt.exists ? typeof media.alt.value === 'string' : media.alt.value === null) &&
      image(media.source) && media.mime === media.source.mime && Array.isArray(media.variants) &&
      media.variants.every(variant => {
        if (!plain(variant)) return false;
        const { name, ...variantImage } = variant;
        return typeof name === 'string' && /^[A-Za-z0-9_.-]+$/u.test(name) && image(variantImage);
      })));
    if (publicState) {
      requireResponse(keys(value.owner, ['managed', 'writer', 'epoch', 'state', 'schema']) &&
        value.owner.schema === 'np-owner-v1' &&
        (value.owner.managed === false ?
          value.owner.writer === null && value.owner.epoch === 0 && value.owner.state === 'unmanaged' :
          value.owner.managed === true && value.owner.writer === 'notepress' &&
          integer(value.owner.epoch, 1) && ['active', 'frozen'].includes(value.owner.state)) &&
        keys(value.source, ['exists', 'markdown', 'content_version']) &&
        value.source.exists === false && value.source.markdown === null && value.source.content_version === null);
    }
    canonical(value);
  }

  function verifiedCurrent(value, schema, post) {
    requireResponse(plain(value) && value.schema === schema && typeof value.fingerprint === 'string');
    snapshot(value.snapshot, schema, post);
    requireResponse(value.fingerprint === digest(schema, value.snapshot));
  }

  return Object.freeze({
    async probe() {
      const [user, discovery] = await Promise.all([
        requestJson({ route: '/wp/v2/users/me', query: { context: 'edit' } }),
        requestJson({ route: route('capabilities') }),
      ]);
      requireResponse(integer(user?.id, 1) && plain(user.capabilities));
      if (user.capabilities.edit_posts !== true) {
        throw new WordPressClientError('Post reading capability is required', { code: 'MISSING_CAPABILITY' });
      }
      if (discovery?.protocol?.version !== '1-controlled-candidate' ||
          discovery.protocol.mode !== 'paired-controlled' ||
          !['list_posts', 'check_post_changes', 'work_read'].every(name => discovery.features?.[name] === true) ||
          discovery.versions?.change_check !== 'np-change-check-v1' ||
          discovery.versions?.change_check_fingerprint !== 'np-public-v1' ||
          discovery.versions?.work_state !== 'np-work-state-v1') {
        throw new WordPressClientError('Compatible article reading is required', { code: 'PAIRED_PROTOCOL_UNSUPPORTED' });
      }
      const site = discovery.site;
      requireResponse(plain(site) && site.kind === 'home-url-bound' &&
        site.home_url === `${origin}${basePath}/` && SITE.test(site.id) &&
        site.id === 'np-home-sha256:' + crypto.createHash('sha256').update(site.home_url).digest('hex') &&
        discovery.actor === user.id);
      if (binding && (binding.site.id !== site.id || binding.ownerID !== user.id)) {
        throw new WordPressClientError('Article identity changed', { code: 'PAIRED_IDENTITY_MISMATCH' });
      }
      binding = { site: { ...site }, ownerID: user.id };
      observation = undefined;
      importMedia = undefined;
      return copy(binding);
    },
    async listPosts({ page = 1, perPage = 20 } = {}) {
      requireInput(integer(page, 1) && integer(perPage, 1) && perPage <= 100);
      const identity = current();
      const response = await requestJson({ route: route('posts'), query: { page, per_page: perPage } });
      requireResponse(plain(response) && keys(response.site, ['kind', 'id', 'home_url']) &&
        canonical(response.site) === canonical(identity.site) && response.actor === identity.ownerID &&
        response.page === page && response.per_page === perPage && integer(response.total) &&
        integer(response.total_pages) && response.total_pages === Math.ceil(response.total / perPage) &&
        Array.isArray(response.items) && response.items.length <= perPage && response.items.length <= response.total &&
        (page <= response.total_pages || response.items.length === 0) &&
        response.items.every((item, index) => keys(item,
          ['id', 'type', 'status', 'owner', 'title', 'modified_gmt', 'link']) &&
          integer(item.id, 1) && (index === 0 || item.id > response.items[index - 1].id) &&
          item.owner === identity.ownerID && item.type === 'post' && ['draft', 'publish'].includes(item.status) &&
          ['title', 'modified_gmt', 'link'].every(name => typeof item[name] === 'string')));
      return { page, perPage, total: response.total, totalPages: response.total_pages,
        items: response.items.map(({ id, title, status, modified_gmt }) => ({ id, title, status, modified: modified_gmt })) };
    },
    async checkPostChanges(post, options = {}) {
      requireInput(integer(post, 1) && plain(options) && Object.keys(options).every(name => name === 'base') &&
        (!Object.hasOwn(options, 'base') ||
          (typeof options.base === 'string' && /^np-public-v1:sha256:[a-f0-9]{64}$/u.test(options.base))));
      current();
      observation = undefined;
      importMedia = undefined;
      const response = await requestJson({ route: route(`posts/${post}/changes`),
        ...(Object.hasOwn(options, 'base') ? { query: { base: options.base } } : {}) });
      requireResponse(plain(response) && canonical(response.site) === canonical(current().site));
      bound({ ...response, site: response.site.id }, post);
      requireResponse(response.schema === 'np-change-check-v1' && response.mode === 'paired-read-only' &&
        response.write_authorized === false);
      verifiedCurrent(response.current, 'np-public-v1', post);
      requireResponse(response.comparison === (!Object.hasOwn(options, 'base') ? 'baseline-required' :
        response.current.fingerprint === options.base ? 'matches' : 'changed'));
      observation = copy({ post, current: response.current });
      return { post, fingerprint: response.current.fingerprint, comparison: response.comparison };
    },
    async getWork(post, { forImport = false } = {}) {
      requireInput(integer(post, 1) && observation?.post === post);
      const observed = observation;
      observation = undefined;
      const response = await requestJson({ route: route(`posts/${post}/work`) });
      bound(response, post);
      requireResponse(response.schema === 'np-work-state-v1' && response.write_authorized === false &&
        keys(response.authority, ['state', 'writer_epoch', 'revision']));
      verifiedCurrent(response.current, 'np-native-state-v1', post);
      requireResponse(response.current.write_authorized === false);
      const original = observed.current.snapshot;
      const projected = { domain: 'notepress-native-state', schema: 'np-native-state-v1',
        content_rules: original.content_rules, site: original.site, post_id: original.post_id,
        native: original.native, terms: original.terms, media: original.media };
      if (canonical(projected) !== canonical(response.current.snapshot)) {
        throw new WordPressClientError('Article observations differ', { code: 'ARTICLE_READ_CHANGED' });
      }
      const authority = response.authority;
      const work = response.work;
      const owner = original.owner;
      requireResponse(integer(authority.writer_epoch) && integer(authority.revision));
      if (authority.state === 'unmanaged') {
        requireResponse(work === null && authority.writer_epoch === 0 && authority.revision === 0 &&
          owner.managed === false && response.comparison === 'baseline-required');
      } else {
        requireResponse(['active', 'released'].includes(authority.state) && plain(work) &&
          work.schema === 'np-work-version-v1' && work.site === current().site.id &&
          work.actor === current().ownerID && work.post === post && integer(work.writer_epoch, 1) &&
          integer(work.revision, 1) && typeof work.operation_id === 'string' && OPERATION.test(work.operation_id) &&
          work.revision === authority.revision &&
          authority.writer_epoch === work.writer_epoch + (authority.state === 'released' ? 1 : 0) &&
          (authority.state === 'active' ? owner.managed === true && owner.state === 'active' &&
            owner.epoch === authority.writer_epoch : owner.managed === false));
        snapshot(work.native, 'np-native-state-v1', post);
        requireResponse(work.base === digest('np-native-state-v1', work.native) &&
          keys(work.content, ['domain', 'schema', 'render_version', 'markdown', 'title', 'excerpt',
            'html', 'formulas', 'media', 'terms']) &&
          work.content.schema === 'np-content-v2' && work.content.domain === 'notepress-complete-content' &&
          work.content.render_version === 'np-render-v1' &&
          ['markdown', 'title', 'excerpt', 'html', 'render_version'].every(name => typeof work.content[name] === 'string') &&
          Array.isArray(work.content.formulas) && Array.isArray(work.content.media) &&
          Array.isArray(work.content.terms) && work.content.terms.length <= 128 &&
          work.content.terms.every(term => keys(term, ['taxonomy', 'term_taxonomy_id', 'term_id',
            'name', 'slug', 'description', 'parent', 'term_order']) &&
            ['category', 'post_tag'].includes(term.taxonomy) &&
            ['name', 'slug', 'description'].every(name => typeof term[name] === 'string') &&
            ['term_taxonomy_id', 'term_id', 'parent'].every(name => integer(term[name])) &&
            Number.isSafeInteger(term.term_order)) &&
          work.content_digest === digest('np-content-v2', work.content) &&
          response.comparison === (work.base === response.current.fingerprint ? 'matches' : 'changed'));
      }
      const draft = forImport && authority.state === 'active' && response.comparison === 'matches' ? {
        site: current().site.id, actor: current().ownerID, post, revision: work.revision,
        epoch: work.writer_epoch, digest: work.content_digest,
        native: response.current.fingerprint, public: observed.current.fingerprint,
        title: work.content.title, body: work.content.markdown,
        hasExcerpt: work.content.excerpt !== '', hasTerms: work.content.terms.length > 0,
        media: work.content.media.map(item => ({ id: item?.id, owner: item?.owner,
          url: item?.source?.url, sha256: item?.source?.sha256, mime: item?.source?.mime })),
      } : null;
      if (draft) {
        requireResponse(draft.media.length <= 32 && draft.media.every((item, index) =>
          integer(item.id, 1) && (index === 0 || item.id > draft.media[index - 1].id) && integer(item.owner) &&
          typeof item.url === 'string' && typeof item.sha256 === 'string' && HASH.test(item.sha256) &&
          typeof item.mime === 'string'));
        importMedia = { post, entries: copy(draft.media) };
      }
      return { post, publicFingerprint: observed.current.fingerprint,
        nativeFingerprint: response.current.fingerprint, workState: authority.state,
        revision: authority.revision, workComparison: response.comparison,
        baseline: 'required', writeAuthorized: false,
        ...(draft ? { draft } : {}),
      };
    },
    async checkImportMedia(post, id) {
      const entry = importMedia?.post === post && importMedia.entries.find(item => item.id === id);
      requireInput(Boolean(entry));
      const result = await requestJson({ route: `/wp/v2/media/${id}`, query: { context: 'view',
        _fields: 'id,author,media_type,mime_type,source_url' } });
      requireResponse(result?.id === id && result.author === entry.owner && result.media_type === 'image' &&
        result.mime_type === entry.mime && result.source_url === entry.url);
    },
  });
}

module.exports = { createPairedWordPressClient, createPairedArticleReadClient, pairedRequestHash };
