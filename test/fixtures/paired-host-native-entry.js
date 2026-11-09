'use strict';

const fs = require('node:fs/promises');
const path = require('node:path');
const crypto = require('node:crypto');
const { Modal, Notice } = require('obsidian');
const NativePlugin = require('../../src/main');
const { createPairedWordPressClient } = require('../../src/paired-client');
const { createPairedJournal, pairedJournalDigest } = require('../../src/paired-journal');
const { journalFiles } = require('../../src/journal-store');

const LABEL = 'TESTONLY / SIMULATED paired host';
const MARKER = '__notepress96RealmMarker';
const SITE_URL = 'https://notepress-96.invalid';
const USERNAME = 'SIMULATED-actor';
const SECRET_REF = 'simulated-notepress-96';
const sha256 = bytes => crypto.createHash('sha256').update(bytes).digest('hex');
const SITE = 'np-home-sha256:' + sha256(SITE_URL + '/');
const ACTOR = 96;
const RESUME_HASH = '693f1a8d39f835ddafb9a0b32b2228737b8ef7542535fc29504d8ab4321a19a1';
const RESUME_FILE = 'paired-journal-1ab27aec4305ed44a754fdb5aad01bfa5adce783d8cf3fc12487a7fcbad811bb.json';
const RESUME_KEY = 'notepress-paired:a44e225de40fa0d75633fc2b7c4dbdff5ff681a420366698554d4543d3a4333a';
const INTENT = Object.freeze({
  action: 'save-work', post: 96, operation_id: 'SIMULATED-notepress-96-window',
  request_hash: sha256('SIMULATED request'), note_id: sha256('SIMULATED note'),
  local_representation_hash: sha256('SIMULATED representation'),
});
const RESULT = Object.freeze({
  schema: 'np-work-result-v1', action: INTENT.action, site: SITE, actor: ACTOR,
  post: INTENT.post, operation_id: INTENT.operation_id, request_hash: INTENT.request_hash,
  content: 'SIMULATED-body-not-for-output',
});

function requireFixture(condition, code) {
  if (condition) return;
  const error = new Error(code);
  error.code = code;
  throw error;
}

function requireResumeRejection(result, witnessed, before, after) {
  requireFixture(result.status === 'unresolved' && witnessed === true &&
    after.probes === before.probes + 1 && after.original_gets === before.original_gets &&
    after.requests === before.requests && after.native_callbacks === before.native_callbacks &&
    after.null_callbacks === before.null_callbacks && after.lease_callbacks === before.lease_callbacks,
  'NP96_RESUME_BIND_REJECT');
}

async function readResumePending(options, current, lease) {
  current();
  requireFixture(options.site === SITE && options.actor === ACTOR, 'NP96_RESUME_IDENTITY');
  const filename = path.join(options.directory, 'paired-journal-' +
    sha256(JSON.stringify([options.site, options.actor])) + '.json');
  requireFixture(path.basename(filename) === RESUME_FILE &&
    await journalFiles.checkDirectory(options.directory, false) &&
    await journalFiles.inspectRegularFile(filename), 'NP96_RESUME_FILE');
  current();
  const bytes = await journalFiles.readBytes(filename);
  current();
  requireFixture(bytes.length === 534 && sha256(bytes) === RESUME_HASH, 'NP96_RESUME_HASH');
  const parsed = JSON.parse(bytes.toString('utf8'));
  const record = lease ? await lease.load() : parsed;
  current();
  requireFixture(record.schema === 'np-desktop-journal-v1' && record.site === SITE &&
    record.actor === ACTOR && record.generation === 1 && record.slot?.state === 'pending' &&
    record.slot.receipt === null && JSON.stringify(record) === JSON.stringify(parsed) &&
    Object.keys(record.slot.intent).length === Object.keys(INTENT).length &&
    Object.entries(INTENT).every(([key, value]) => record.slot.intent[key] === value),
  'NP96_RESUME_RECORD');
  return { bytes, record };
}

function createWorkspacePopout(workspace, owner) {
  requireFixture(['getLeaf', 'iterateAllLeaves', 'on', 'offref']
    .every(method => typeof workspace?.[method] === 'function'), 'NP96_WORKSPACE_API');
  const priorLeaves = new Set();
  const priorContainers = new Set();
  const priorWindows = new Set([owner]);
  workspace.iterateAllLeaves(leaf => {
    priorLeaves.add(leaf);
    const container = leaf.getContainer();
    priorContainers.add(container);
    if (container?.win) priorWindows.add(container.win);
  });
  const opened = [];
  const closed = [];
  const listeners = new Set();
  const references = [];
  const state = {
    leaf: null, container: null, win: null, doc: null, attempted: false, opening: false,
    bound: false, closeRequested: false, closeEvents: 0, disposed: false, cleanupFailed: false,
  };
  const matches = (container, win) => container === state.container && win === state.win;
  const notify = reason => { for (const listener of [...listeners]) listener(reason); };
  function dispose() {
    if (state.disposed) return;
    state.disposed = true;
    for (const reference of references) {
      try { workspace.offref(reference); } catch { state.cleanupFailed = true; }
    }
    notify('disposed');
    listeners.clear();
  }
  try {
    references.push(workspace.on('window-open', (container, win) => {
      if (!state.disposed && state.opening) opened.push({ container, win });
    }));
    references.push(workspace.on('window-close', (container, win) => {
      if (state.disposed) return;
      if (state.opening) closed.push({ container, win });
      if (state.bound && matches(container, win)) {
        state.closeEvents++;
        notify('closed');
      }
    }));
  } catch {
    dispose();
    requireFixture(false, 'NP96_WORKSPACE_API');
  }
  function assertCurrent() {
    requireFixture(!state.disposed && state.bound && state.closeEvents === 0 &&
      state.win !== owner && state.win.closed === false && state.win.window === state.win &&
      state.win.document === state.doc && state.doc.defaultView === state.win &&
      state.container.win === state.win && state.container.doc === state.doc &&
      state.leaf.getContainer() === state.container, 'NP96_WORKSPACE_IDENTITY');
    const leaves = [];
    workspace.iterateAllLeaves(leaf => {
      if (leaf.getContainer() === state.container) leaves.push(leaf);
    });
    requireFixture(leaves.length === 1 && leaves[0] === state.leaf &&
      state.leaf.getViewState()?.type === 'empty', 'NP96_WORKSPACE_CONTENT_CHANGED');
  }
  return {
    state,
    open() {
      requireFixture(!state.disposed && !state.attempted, 'NP96_WORKSPACE_ALREADY_CREATED');
      state.attempted = true;
      state.opening = true;
      try { state.leaf = workspace.getLeaf('window'); }
      finally { state.opening = false; }
      requireFixture(state.leaf && !priorLeaves.has(state.leaf) &&
        ['getContainer', 'getViewState', 'detach'].every(method =>
          typeof state.leaf[method] === 'function'), 'NP96_WORKSPACE_LEAF');
      state.container = state.leaf.getContainer();
      state.win = state.container?.win;
      state.doc = state.container?.doc;
      requireFixture(state.win && !priorWindows.has(state.win) && state.doc &&
        !priorContainers.has(state.container) &&
        opened.filter(event => matches(event.container, event.win)).length === 1 &&
        !closed.some(event => matches(event.container, event.win)), 'NP96_WORKSPACE_OPEN_EVENT');
      state.bound = true;
      assertCurrent();
      return state.win;
    },
    assertCurrent,
    close() {
      if (state.disposed || !state.bound || state.closeRequested || state.closeEvents) return false;
      assertCurrent();
      state.closeRequested = true;
      state.leaf.detach();
      return true;
    },
    onClose(listener) {
      requireFixture(!state.disposed && state.closeEvents === 0, 'NP96_WORKSPACE_IDENTITY');
      listeners.add(listener);
      return () => listeners.delete(listener);
    },
    dispose,
  };
}

function beginReleaseWitness(witness, check, closeStarted) {
  const { owner, manager, key } = witness;
  requireFixture(owner?.navigator?.locks === manager && typeof manager?.request === 'function' &&
    typeof owner.AbortController === 'function' && /^notepress-paired:[a-f0-9]{64}$/u.test(key),
  'NP96_WITNESS_IDENTITY');
  const controller = new owner.AbortController();
  const state = witness.state = {
    requested: false, pending: false, callbacks: 0, granted: false, released: false,
    cancel_requested: false, rejected: false,
  };
  let inactive = false;
  witness.cancel = () => {
    inactive = true;
    if (state.pending && !state.granted && !state.cancel_requested) {
      state.cancel_requested = true;
      controller.abort();
    }
  };
  const requireCurrent = () => {
    requireFixture(!inactive && owner.navigator.locks === manager, 'NP96_WITNESS_STALE');
    check();
  };
  requireCurrent();
  state.requested = true;
  state.pending = true;
  let request;
  try {
    request = manager.request.call(manager, key, { mode: 'exclusive', signal: controller.signal }, lock => {
      state.pending = false;
      state.callbacks++;
      state.granted = lock !== null;
      requireCurrent();
      requireFixture(closeStarted() && state.callbacks === 1 && state.granted &&
        lock.name === key && lock.mode === 'exclusive', 'NP96_WITNESS_GRANT');
    });
  } catch {
    state.rejected = true;
    requireFixture(false, 'NP96_WITNESS_REQUEST_FAILED');
  }
  const released = Promise.resolve(request).then(() => {
    state.pending = false;
    requireCurrent();
    requireFixture(state.granted && state.callbacks === 1, 'NP96_WITNESS_NOT_GRANTED');
    state.released = true;
  }).catch(() => {
    state.pending = false;
    state.rejected = true;
    requireFixture(false, 'NP96_WITNESS_RELEASE_FAILED');
  });
  released.catch(() => {});
  return released;
}

async function closeWorkspacePopout(owned, nativeChild, current, verify = async () => {}, witness) {
  current();
  owned.assertCurrent();
  requireFixture(typeof nativeChild?.once === 'function' &&
    typeof nativeChild.removeListener === 'function', 'NP96_NATIVE_METADATA_UNAVAILABLE');
  let onNativeClosed;
  let unsubscribe;
  let deadline;
  let timedOut = false;
  let finished = false;
  let nativeObserved = false;
  let closing = false;
  const expiresAt = Date.now() + 30000;
  const check = () => {
    requireFixture(!timedOut && Date.now() < expiresAt, 'NP96_CHILD_CLOSE_TIMEOUT');
    requireFixture(!finished, 'NP96_CHILD_CLOSE_STALE');
    current();
  };
  const nativeClosed = new Promise(resolve => {
    onNativeClosed = () => { nativeObserved = true; resolve(); };
  });
  let onWorkspaceClosed;
  let onDisposed;
  const workspaceClosed = new Promise(resolve => { onWorkspaceClosed = resolve; });
  const disposed = new Promise((unused, reject) => { onDisposed = reject; });
  unsubscribe = owned.onClose(reason => {
    if (reason === 'closed') onWorkspaceClosed();
    else {
      try { requireFixture(false, 'NP96_WORKSPACE_DISPOSED'); }
      catch (error) { onDisposed(error); }
      witness?.cancel?.();
    }
  });
  const expired = new Promise((unused, reject) => {
    deadline = setTimeout(() => {
      timedOut = true;
      try { requireFixture(false, 'NP96_CHILD_CLOSE_TIMEOUT'); } catch (error) { reject(error); }
      witness?.cancel?.();
    }, 30000);
  });
  try {
    requireFixture(witness && typeof witness === 'object', 'NP96_WITNESS_REQUIRED');
    nativeChild.once('closed', onNativeClosed);
    const released = beginReleaseWitness(witness, check, () => closing);
    closing = true;
    requireFixture(owned.close(), 'NP96_CHILD_CLOSE_REFUSED');
    return await Promise.race([(async () => {
      await Promise.all([nativeClosed, workspaceClosed, released]);
      check();
      requireFixture(owned.state.closeEvents === 1, 'NP96_WORKSPACE_CLOSE_EVENT');
      const result = await verify(check);
      check();
      return result;
    })(), expired, disposed]);
  } finally {
    finished = true;
    clearTimeout(deadline);
    witness?.cancel?.();
    unsubscribe?.();
    if (!nativeObserved) {
      try { nativeChild.removeListener('closed', onNativeClosed); }
      catch { owned.state.cleanupFailed = true; }
    }
  }
}

function journalFactory(options, capture) {
  const journal = createPairedJournal(options);
  return {
    load: async () => {
      const record = await journal.load();
      if (['choose', 'selected'].includes(capture.phase)) {
        if (capture.resumeRequested && record.slot !== null) capture.initialGuardRejected = true;
        requireFixture(record.slot === null, 'NP96_INITIAL_NOT_EMPTY');
      }
      return record;
    },
    withLock: callback => journal.withLock(lease => {
      capture.leaseCallbacks++;
      return callback(lease);
    }),
  };
}

class PairedHostNativeFixture extends NativePlugin {
  #capture;
  #modal = null;
  #buttons = [];
  #busy = false;

  constructor(app, manifest) {
    const capture = {
      mode: 'real', phase: 'choose', stopped: false, options: null, binding: null,
      owner: null, settingsKey: null, child: null, childState: null, nativeChild: null,
      marker: 'SIMULATED-np96-' + crypto.randomBytes(12).toString('hex'),
      probes: 0, gets: 0, tupleMatches: 0, lockCalls: 0, nativeCallbacks: 0,
      nullCallbacks: 0, leaseCallbacks: 0, lockKey: null, lastLock: null, ca: null,
      childCloseRequested: false, ackStarted: false,
      resumeRequested: false, initialGuardRejected: false, closeSnapshot: null,
      workspaceChild: null, releaseWitness: null,
    };
    super(app, manifest, {
      createClient: options => {
        if (capture.mode === 'simulated') {
          requireFixture(options.siteUrl === SITE_URL && options.username === USERNAME,
            'NP96_SIMULATED_SETTINGS');
          return {
            async probe() { capture.probes++; return { site: { id: SITE }, ownerID: ACTOR }; },
            async getOperation(post, operation, hash) {
              capture.gets++;
              requireFixture(post === INTENT.post && operation === INTENT.operation_id &&
                hash === INTENT.request_hash, 'NP96_ORIGINAL_TUPLE');
              capture.tupleMatches++;
              return { ...RESULT };
            },
          };
        }
        requireFixture(!capture.ca || capture.ca.siteUrl === options.siteUrl, 'NP96_TRUST_SITE');
        return createPairedWordPressClient({ ...options,
          ...(capture.ca ? { trustedCa: capture.ca.certificate } : {}) });
      },
      createJournal: options => {
        const binding = JSON.stringify([options.directory, options.site, options.actor]);
        requireFixture(!capture.binding || capture.binding === binding, 'NP96_BINDING_CHANGED');
        capture.binding = binding;
        const observedLocks = {
          request(key, lockOptions, callback) {
            requireFixture(this === observedLocks && lockOptions.mode === 'exclusive' &&
              lockOptions.ifAvailable === true && /^notepress-paired:[a-f0-9]{64}$/u.test(key) &&
              (!capture.lockKey || capture.lockKey === key), 'NP96_LOCK_IDENTITY');
            capture.lockKey = key;
            capture.lockCalls++;
            const ownerManager = capture.owner.navigator.locks;
            requireFixture(ownerManager === capture.locks, 'NP96_OWNER_MANAGER_CHANGED');
            capture.lastLock = { key, mode: lockOptions.mode, ifAvailable: lockOptions.ifAvailable,
              adapter_receiver: this === observedLocks, owner_manager_current: ownerManager === capture.locks };
            return options.locks.request.call(options.locks, key, lockOptions, lock => {
              capture.nativeCallbacks++;
              if (lock === null) capture.nullCallbacks++;
              capture.lastLock.callback_null = lock === null;
              return callback(lock);
            });
          },
        };
        capture.options = { ...options, locks: observedLocks };
        return journalFactory(capture.options, capture);
      },
    });
    this.#capture = capture;
  }

  async onload() {
    await super.onload();
    const capture = this.#capture;
    capture.owner = this.app.workspace.containerEl?.ownerDocument?.defaultView;
    capture.locks = capture.owner?.navigator?.locks;
    const close = () => {
      capture.stopped = true;
      capture.releaseWitness?.cancel?.();
      this.#closeOwnedChild();
      capture.workspaceChild?.dispose();
    };
    capture.owner?.addEventListener('pagehide', close);
    this.register(() => capture.owner?.removeEventListener('pagehide', close));
    this.register(() => capture.workspaceChild?.dispose());
    this.addCommand({ id: 'testonly-paired-host-panel', name: LABEL, callback: () => this.openFixturePanel() });
  }

  #settingsKey() {
    return JSON.stringify([this.settings.siteUrl, this.settings.username, this.settings.secretRef]);
  }

  #current() {
    const capture = this.#capture;
    requireFixture(!this.unloaded && !capture.stopped && this.#modal &&
      capture.owner?.closed === false && capture.owner.window === capture.owner &&
      capture.owner.document?.defaultView === capture.owner &&
      this.app.workspace.containerEl?.ownerDocument?.defaultView === capture.owner &&
      capture.owner.navigator.locks === capture.locks &&
      (!capture.settingsKey || capture.settingsKey === this.#settingsKey()), 'NP96_STALE_SESSION');
  }

  #fresh() {
    this.#current();
    requireFixture(this.#capture.options !== null, 'NP96_BIND_FIRST');
    return journalFactory(this.#capture.options, this.#capture);
  }

  #filename() {
    const options = this.#capture.options;
    return path.join(options.directory, 'paired-journal-' +
      sha256(JSON.stringify([options.site, options.actor])) + '.json');
  }

  async #snapshot() {
    this.#current();
    const record = await this.#fresh().load();
    this.#current();
    requireFixture(await journalFiles.checkDirectory(this.#capture.options.directory, false) &&
      await journalFiles.inspectRegularFile(this.#filename()), 'NP96_SNAPSHOT_FILE');
    this.#current();
    const bytes = await journalFiles.readBytes(this.#filename());
    this.#current();
    requireFixture(JSON.stringify(JSON.parse(bytes.toString('utf8'))) === JSON.stringify(record),
      'NP96_SNAPSHOT_CHANGED');
    return { bytes, record };
  }

  #matches(snapshot, state, generation) {
    requireFixture(snapshot.record.generation === generation && snapshot.record.slot?.state === state &&
      Object.entries(INTENT).every(([key, value]) => snapshot.record.slot.intent[key] === value),
    'NP96_RECORD_CHANGED');
  }

  #summary(snapshot) {
    return { generation: snapshot.record.generation, state: snapshot.record.slot?.state ?? null,
      file_sha256: sha256(snapshot.bytes) };
  }

  #counts() {
    const capture = this.#capture;
    return { probes: capture.probes, original_gets: capture.gets, tuple_matches: capture.tupleMatches,
      requests: capture.lockCalls, native_callbacks: capture.nativeCallbacks,
      null_callbacks: capture.nullCallbacks, lease_callbacks: capture.leaseCallbacks };
  }

  async #held() {
    this.#current();
    requireFixture(typeof this.#capture.locks.query === 'function', 'NP96_NATIVE_QUERY_UNAVAILABLE');
    const query = await this.#capture.locks.query.call(this.#capture.locks);
    this.#current();
    requireFixture(!query.pending.some(lock => lock.name === this.#capture.lockKey), 'NP96_UNKNOWN_WAITER');
    return query.held.filter(lock => lock.name === this.#capture.lockKey);
  }

  #nativeIdentity(nativeWindow) {
    requireFixture(nativeWindow && typeof nativeWindow.getNativeWindowHandle === 'function' &&
      typeof nativeWindow.webContents?.getOSProcessId === 'function', 'NP96_NATIVE_METADATA_UNAVAILABLE');
    const handle = nativeWindow.getNativeWindowHandle();
    const identity = { browser_window_id: nativeWindow.id, web_contents_id: nativeWindow.webContents.id,
      renderer_pid: nativeWindow.webContents.getOSProcessId(),
      hwnd: Buffer.isBuffer(handle) ? handle.toString('hex') : '', hidden: !nativeWindow.isVisible() };
    requireFixture(Number.isSafeInteger(identity.browser_window_id) && identity.browser_window_id > 0 &&
      Number.isSafeInteger(identity.web_contents_id) && identity.web_contents_id > 0 &&
      Number.isSafeInteger(identity.renderer_pid) && identity.renderer_pid > 0 && identity.hwnd.length > 0,
    'NP96_NATIVE_METADATA_UNAVAILABLE');
    return identity;
  }

  #closeOwnedChild() {
    const capture = this.#capture;
    try {
      return capture.workspaceChild?.close() ?? false;
    } catch {
      return false;
    } finally {
      capture.childCloseRequested = capture.workspaceChild?.state.closeRequested === true;
    }
  }

  async #openChild() {
    this.#current();
    const capture = this.#capture;
    const owner = capture.owner;
    requireFixture(!capture.child && capture.lockKey && owner.isSecureContext &&
      !Object.hasOwn(owner, MARKER), 'NP96_CHILD_PRECONDITION');
    const remote = owner.electron?.remote;
    requireFixture(typeof remote?.BrowserWindow?.getAllWindows === 'function' && owner.electronWindow,
      'NP96_NATIVE_METADATA_UNAVAILABLE');
    capture.remote = remote;
    capture.ownerIdentity = this.#nativeIdentity(owner.electronWindow);
    const priorIDs = remote.BrowserWindow.getAllWindows().map(nativeWindow => nativeWindow.id);
    owner[MARKER] = capture.marker + '-A';
    capture.workspaceChild = createWorkspacePopout(this.app.workspace, owner);
    const child = capture.workspaceChild.open();
    capture.child = child;
    requireFixture(child && child !== owner && child.Function !== owner.Function, 'NP96_CHILD_REALM');
    const created = remote.BrowserWindow.getAllWindows().filter(nativeWindow => !priorIDs.includes(nativeWindow.id));
    requireFixture(created.length === 1, 'NP96_NATIVE_WINDOW_AMBIGUOUS');
    capture.nativeChild = created[0];
    capture.childIdentity = this.#nativeIdentity(capture.nativeChild);
    requireFixture(child.electronWindow?.id === capture.childIdentity.browser_window_id &&
      child.electronWindow.webContents.id === capture.childIdentity.web_contents_id,
    'NP96_WORKSPACE_NATIVE_IDENTITY');
    const start = child.Function('lockKey', 'ownerMarker', 'childMarker', `
      'use strict';
      const markerKey = '__notepress96RealmMarker';
      const ownMarkerAbsent = !Object.prototype.hasOwnProperty.call(window, markerKey);
      window[markerKey] = childMarker;
      const nativeLocks = navigator.locks;
      const state = {
        own_marker_absent: ownMarkerAbsent,
        window_self: window === globalThis && window.window === window && document.defaultView === window,
        opener_marker: window.opener[markerKey] === ownerMarker,
        secure_context: window.isSecureContext, effective_origin: window.origin,
        renderer_pid: window.process?.pid ?? null, callbacks: 0, pagehides: 0, failed: false
      };
      window.addEventListener('pagehide', () => { state.pagehides++; });
      state.ready = new Promise((resolve, reject) => {
        nativeLocks.request.call(nativeLocks, lockKey, { mode: 'exclusive', ifAvailable: true }, lock => {
          state.callbacks++;
          if (lock === null) { reject(new Error('NP96_CHILD_BUSY')); return; }
          state.lock_nonnull = true;
          state.receiver_current = navigator.locks === nativeLocks;
          resolve();
          return new Promise(() => {});
        }).catch(() => { state.failed = true; reject(new Error('NP96_CHILD_LOCK_FAILED')); });
      });
      return state;
    `);
    capture.childState = start(capture.lockKey, owner[MARKER], capture.marker + '-B');
    await capture.childState.ready;
    this.#current();
    capture.workspaceChild.assertCurrent();
    const held = await this.#held();
    const state = capture.childState;
    requireFixture(state.own_marker_absent && state.window_self && state.opener_marker &&
      state.secure_context && state.receiver_current && state.lock_nonnull && state.callbacks === 1 &&
      !state.failed && held.length === 1 && held[0].mode === 'exclusive' &&
      typeof state.effective_origin === 'string' && state.effective_origin === owner.origin &&
      owner[MARKER] === capture.marker + '-A' && child[MARKER] === capture.marker + '-B' &&
      capture.childIdentity.browser_window_id !== capture.ownerIdentity.browser_window_id &&
      capture.childIdentity.web_contents_id !== capture.ownerIdentity.web_contents_id &&
      capture.childIdentity.renderer_pid === state.renderer_pid, 'NP96_CHILD_EVIDENCE');
    return { owner: capture.ownerIdentity, child: capture.childIdentity,
      workspace_leaf_created: true, workspace_open_observed: true, workspace_container_bound: true,
      same_renderer: capture.ownerIdentity.renderer_pid === capture.childIdentity.renderer_pid,
      independent_realms: true, window_self: true, markers_independent: true,
      owner_origin: owner.origin, child_origin: state.effective_origin, secure_context: true,
      child_callbacks: state.callbacks, held: held.length, lock_key: capture.lockKey };
  }

  async #closeChild() {
    this.#current();
    const capture = this.#capture;
    const names = ['child_closed', 'child_pagehides', 'child_native_absent',
      'owner_native_present', 'held_count', 'owner_alive'];
    capture.closeSnapshot = Object.fromEntries(names.map(name =>
      [name, { ok: false, code: 'NP96_CLOSE_NOT_OBSERVED' }]));
    requireFixture(capture.nativeChild && capture.childState?.callbacks === 1 &&
      capture.child?.closed === false, 'NP96_CHILD_NOT_HELD');
    capture.releaseWitness = { owner: capture.owner, manager: capture.locks, key: capture.lockKey };
    try {
      return await closeWorkspacePopout(capture.workspaceChild, capture.nativeChild, () => this.#current(),
        async check => {
          const read = async (name, get, count = false) => {
            try {
              check();
              const value = await get();
              check();
              requireFixture(count ? Number.isSafeInteger(value) && value >= 0 : typeof value === 'boolean',
                'NP96_CLOSE_READ_FAILED');
              capture.closeSnapshot[name] = { ok: true, value };
            } catch {
              capture.closeSnapshot[name] = { ok: false, code: 'NP96_CLOSE_READ_FAILED' };
            }
          };
          await read('child_closed', () => capture.child.closed);
          await read('child_pagehides', () => capture.childState.pagehides, true);
          await read('child_native_absent', () => !capture.remote.BrowserWindow.getAllWindows()
            .some(nativeWindow => nativeWindow.id === capture.childIdentity.browser_window_id));
          await read('owner_native_present', () => capture.remote.BrowserWindow.getAllWindows()
            .some(nativeWindow => nativeWindow.id === capture.ownerIdentity.browser_window_id));
          await read('held_count', async () => (await this.#held()).length, true);
          await read('owner_alive', () => capture.owner.closed === false);
          check();
          const expected = [true, 1, true, true, 0, true];
          requireFixture(names.every((name, index) => capture.closeSnapshot[name].ok &&
            capture.closeSnapshot[name].value === expected[index]), 'NP96_CHILD_CLOSE_UNVERIFIED');
          const snapshot = await this.#snapshot();
          check();
          requireFixture(snapshot.bytes.equals(capture.pending.bytes), 'NP96_PENDING_CHANGED');
          return { child_closed: true, child_callbacks: capture.childState.callbacks,
            child_pagehides: capture.childState.pagehides, held: 0, owner_alive: true,
            workspace_close_observed: capture.workspaceChild.state.closeEvents === 1,
            close_snapshot: capture.closeSnapshot, release_witness: capture.releaseWitness.state,
            ...this.#summary(snapshot) };
        }, capture.releaseWitness);
    } finally {
      capture.childCloseRequested = capture.workspaceChild?.state.closeRequested === true;
    }
  }

  #updateButtons() {
    for (const { button, phases } of this.#buttons) {
      button.disabled = this.#busy || this.#capture.stopped || !phases.includes(this.#capture.phase);
    }
  }

  openFixturePanel() {
    if (this.#modal) return this.#modal;
    const capture = this.#capture;
    const modal = new Modal(this.app);
    this.#modal = modal;
    const root = modal.contentEl;
    root.createEl('h2', { text: LABEL });
    root.createEl('p', { text: '默认真实客户端。仅隔离宿主；先显式选择 SIMULATED，再按编号逐项执行。' });
    root.createEl('p', { text: `SIMULATED 配置须另行获准：${SITE_URL} / ${USERNAME} / secretRef ${SECRET_REF}；面板不直接配置或读取密钥，真实运行时仍检查该引用。` });
    root.createEl('p', { text: 'B 是正式 workspace 浮动空页，宿主可能显示并激活它。不要向 B 添加内容或页签；仅经本测试 leaf.detach 正常收尾。异常保留记录，不清槽或自动重试。' });
    root.createEl('p', { text: '步骤 2–9 仅 SIMULATED。停止不回滚已开始的持久化；已启动的精确 ack 可能完成，须另行核原文件。' });
    root.createEl('p', { text: '已有本次已核 pending：先点 0，再点“续接”，不要点 1/2；只读核对成功后从 3 继续。任何关闭字段失败即停，保留记录。' });
    root.createEl('p', { text: '步骤 5 在同一 30 秒期限内仅排队一次 A 空见证；正常关闭 B 后须等 A 获授及自身正常释放，再核原六项。停止仅取消 A 尚未获授的见证，不释放 B。' });
    const caInput = root.createEl('textarea', { attr: { 'aria-label': 'TESTONLY site CA PEM (optional)' } });
    const output = root.createEl('pre');
    const action = (label, phases, next, run) => {
      const button = root.createEl('button', { text: label, attr: { type: 'button' } });
      this.#buttons.push({ button, phases });
      button.addEventListener('click', async () => {
        if (this.#busy || capture.stopped || !phases.includes(capture.phase)) return;
        const startedPhase = capture.phase;
        this.#busy = true;
        this.#updateButtons();
        try {
          this.#current();
          const result = await run();
          this.#current();
          requireFixture(capture.phase === startedPhase, 'NP96_PHASE_CHANGED');
          capture.phase = next;
          output.setText(JSON.stringify({ TESTONLY: true, SIMULATED: capture.mode === 'simulated',
            phase: capture.phase, marker: capture.marker, ...result }));
        } catch (error) {
          capture.stopped = true;
          capture.releaseWitness?.cancel?.();
          if (!this.unloaded) this.invalidatePairedRecovery();
          const closeRequested = this.#closeOwnedChild();
          capture.workspaceChild?.dispose();
          if (!this.unloaded && this.#modal === modal) output.setText(JSON.stringify({
            phase: 'stopped', automatic_cleanup: false, started_persistence_may_settle: true,
            exact_ack_started: capture.ackStarted, child_close_requested: closeRequested,
            reason: /^NP96_[A-Z_]+$/u.test(error?.code ?? '') ? error.code : 'NP96_STAGE_FAILED',
            close_snapshot: capture.closeSnapshot,
            release_witness: capture.releaseWitness?.state ?? null,
            workspace_child_bound: capture.workspaceChild?.state.bound === true,
            workspace_close_observed: capture.workspaceChild?.state.closeEvents === 1,
            workspace_cleanup_failed: capture.workspaceChild?.state.cleanupFailed === true,
          }));
        } finally {
          this.#busy = false;
          if (!this.unloaded && this.#modal === modal) this.#updateButtons();
        }
      });
    };
    action('0. 选择 TESTONLY/SIMULATED 固定网络', ['choose'], 'selected', async () => {
      requireFixture(!capture.options && !this.recoveryBusy, 'NP96_MODE_ALREADY_BOUND');
      capture.mode = 'simulated';
      this.invalidatePairedRecovery();
      return { network: 'TESTONLY/SIMULATED fixed network', writer_methods: 0 };
    });
    action('续接本次已核 SIMULATED pending（只读）', ['selected'], 'pending', async () => {
      requireFixture(capture.mode === 'simulated' && !capture.options && !capture.child &&
        !this.recoveryBusy && this.settings.siteUrl === SITE_URL && this.settings.username === USERNAME &&
        this.settings.secretRef === SECRET_REF && !caInput.value.trim(), 'NP96_RESUME_PRECONDITION');
      capture.settingsKey = this.#settingsKey();
      const directory = await this.getPairedJournalDirectory();
      this.#current();
      requireFixture(typeof directory === 'string', 'NP96_RESUME_FILE');
      const initial = await readResumePending({ directory, site: SITE, actor: ACTOR }, () => this.#current());
      const beforeBind = this.#counts();
      capture.resumeRequested = true;
      capture.initialGuardRejected = false;
      let result;
      try { result = await this.runPairedAction('recover'); }
      finally { capture.resumeRequested = false; }
      this.#current();
      const afterBind = this.#counts();
      requireResumeRejection(result, capture.initialGuardRejected, beforeBind, afterBind);
      const options = capture.options;
      requireFixture(options?.directory === directory && options.site === SITE && options.actor === ACTOR,
        'NP96_RESUME_OPTIONS');
      const current = () => {
        this.#current();
        requireFixture(capture.options === options, 'NP96_RESUME_OPTIONS');
      };
      const before = await readResumePending(options, current);
      requireFixture(before.bytes.equals(initial.bytes), 'NP96_RESUME_CHANGED');
      const counts = this.#counts();
      let pending;
      await this.#fresh().withLock(async lease => {
        current();
        pending = await readResumePending(options, current, lease);
        requireFixture(pending.bytes.equals(before.bytes), 'NP96_RESUME_CHANGED');
      });
      current();
      const after = await readResumePending(options, current);
      const loadedCounts = this.#counts();
      requireFixture(after.bytes.equals(before.bytes) && capture.lockKey === RESUME_KEY &&
        capture.lastLock.adapter_receiver && capture.lastLock.owner_manager_current &&
        capture.lastLock.ifAvailable && capture.lastLock.callback_null === false &&
        loadedCounts.requests === counts.requests + 1 &&
        loadedCounts.native_callbacks === counts.native_callbacks + 1 &&
        loadedCounts.lease_callbacks === counts.lease_callbacks + 1 &&
        loadedCounts.null_callbacks === counts.null_callbacks &&
        loadedCounts.original_gets === counts.original_gets &&
        loadedCounts.probes === counts.probes, 'NP96_RESUME_LOCK');
      capture.pending = pending;
      capture.generation = 0;
      return { resumed: true, ...this.#summary(pending), intent_matches: true, byte_equal: true,
        initial_guard_rejected: true, bind_probe_delta: 1, bind_request_delta: 0,
        bind_native_callback_delta: 0, bind_lease_callback_delta: 0, bind_get_delta: 0,
        load_request_delta: 1, load_native_callback_delta: 1, load_lease_callback_delta: 1,
        load_get_delta: 0, ...capture.lastLock };
    });
    action('1. 绑定空槽（正常恢复入口）', ['choose', 'selected'], 'bound', async () => {
      requireFixture(!capture.options && !this.recoveryBusy, 'NP96_ALREADY_BOUND');
      if (capture.mode === 'simulated') {
        requireFixture(this.settings.siteUrl === SITE_URL && this.settings.username === USERNAME &&
          this.settings.secretRef === SECRET_REF && !caInput.value.trim(), 'NP96_SIMULATED_SETTINGS');
      } else if (caInput.value.trim()) {
        capture.ca = { siteUrl: this.settings.siteUrl, certificate: caInput.value.trim() };
      }
      capture.settingsKey = this.#settingsKey();
      const result = await this.runPairedAction('recover');
      this.#current();
      requireFixture(result.status === 'empty', 'NP96_INITIAL_NOT_EMPTY');
      const record = await this.#fresh().load();
      this.#current();
      requireFixture(record.slot === null, 'NP96_INITIAL_NOT_EMPTY');
      capture.generation = record.generation;
      requireFixture(capture.mode === 'real' || (record.site === SITE && record.actor === ACTOR),
        'NP96_SIMULATED_IDENTITY');
      return { state: 'empty', generation: record.generation, network: capture.mode };
    });
    action('2. reserve 固定意图 / 新 factory pending', ['bound'], 'pending', async () => {
      requireFixture(capture.mode === 'simulated', 'NP96_SELECT_SIMULATED');
      await this.#fresh().withLock(lease => { this.#current(); return lease.reserve(INTENT); });
      capture.pending = await this.#snapshot();
      this.#matches(capture.pending, 'pending', capture.generation + 1);
      return { ...this.#summary(capture.pending), intent_matches: true, ...capture.lastLock };
    });
    action('3. 创建正式 workspace B / 等待真实持锁', ['pending'], 'holding', async () => {
      const identity = await this.#openChild();
      const current = await this.#snapshot();
      requireFixture(current.bytes.equals(capture.pending.bytes), 'NP96_PENDING_CHANGED');
      return { ...identity, ...this.#summary(current) };
    });
    action('4. A 真实竞争 / callback 与字节保护', ['holding'], 'busy-verified', async () => {
      capture.workspaceChild.assertCurrent();
      requireFixture(!this.recoveryBusy && capture.child?.closed === false &&
        capture.childState.callbacks === 1 && (await this.#held()).length === 1, 'NP96_COMPETITION_PRECONDITION');
      const before = this.#counts();
      const result = await this.runPairedAction('recover');
      this.#current();
      const after = this.#counts();
      const current = await this.#snapshot();
      this.#matches(current, 'pending', capture.generation + 1);
      requireFixture(result.status === 'busy' && after.requests === before.requests + 1 &&
        after.native_callbacks === before.native_callbacks + 1 &&
        after.null_callbacks === before.null_callbacks + 1 && after.lease_callbacks === before.lease_callbacks &&
        after.original_gets === before.original_gets && capture.lastLock.callback_null === true &&
        current.bytes.equals(capture.pending.bytes), 'NP96_BUSY_EVIDENCE');
      return { ...this.#summary(current), runtime_busy_at_start: false, byte_equal: true,
        request_delta: 1, native_null_delta: 1, lease_callback_delta: 0, original_get_delta: 0 };
    });
    action('5. 正常关闭准确 B / 核锁释放', ['busy-verified'], 'closed', async () => {
      return this.#closeChild();
    });
    const recover = async repeated => {
      requireFixture(!this.recoveryBusy && capture.child?.closed === true &&
        (await this.#held()).length === 0, 'NP96_RECOVERY_PRECONDITION');
      const before = this.#counts();
      const previous = repeated ? await this.#snapshot() : capture.pending;
      const result = await this.runPairedAction('recover');
      this.#current();
      const current = await this.#snapshot();
      const after = this.#counts();
      this.#matches(current, 'confirmed', capture.generation + 2);
      requireFixture(result.status === 'confirmed' && after.original_gets === before.original_gets + 1 &&
        after.tuple_matches === before.tuple_matches + 1 && after.lease_callbacks === before.lease_callbacks + 1 &&
        (!repeated || current.bytes.equals(previous.bytes)), 'NP96_RECOVERY_EVIDENCE');
      capture.confirmed = current;
      return { ...this.#summary(current), tuple_matches: true, original_get_delta: 1,
        lease_callback_delta: 1, confirmed_recheck: repeated, byte_equal: repeated ? true : undefined };
    };
    action('6. A 普通恢复 / 原 tuple GET', ['closed'], 'confirmed', () => recover(false));
    action('7. confirmed 重复核查不增长', ['confirmed'], 'rechecked', () => recover(true));
    action('8. 错误 digest ack / 字节不变', ['rechecked'], 'wrong-ack', async () => {
      const current = await this.#snapshot();
      requireFixture(current.bytes.equals(capture.confirmed.bytes), 'NP96_CONFIRMED_CHANGED');
      const digest = pairedJournalDigest(current.record);
      const wrong = (digest[0] === '0' ? '1' : '0') + digest.slice(1);
      let refused = false;
      try { await this.#fresh().withLock(lease => { this.#current(); return lease.acknowledge(wrong); }); }
      catch (error) { if (error.code !== 'PAIRED_CONFIRMATION_STALE') throw error; refused = true; }
      const after = await this.#snapshot();
      requireFixture(refused && after.bytes.equals(current.bytes), 'NP96_WRONG_ACK_CHANGED');
      return { ...this.#summary(after), stale_ack_refused: true, byte_equal: true };
    });
    action('9. 合成完成记录 fsync / 精确 ack', ['wrong-ack'], 'done', async () => {
      const current = await this.#snapshot();
      requireFixture(current.bytes.equals(capture.confirmed.bytes), 'NP96_CONFIRMED_CHANGED');
      const digest = pairedJournalDigest(current.record);
      const completion = path.join(path.dirname(capture.options.directory), `SIMULATED-completion-${digest}.json`);
      const bytes = Buffer.from(JSON.stringify({ SIMULATED: true, marker: capture.marker,
        confirmed_envelope_digest: digest, generation: current.record.generation }));
      requireFixture(await journalFiles.checkDirectory(path.dirname(capture.options.directory), false),
        'NP96_COMPLETION_DIRECTORY');
      this.#current();
      const handle = await fs.open(completion, 'wx', 0o600);
      try { await handle.writeFile(bytes); await handle.sync(); }
      finally { await handle.close(); }
      this.#current();
      requireFixture(await journalFiles.inspectRegularFile(completion) &&
        (await journalFiles.readBytes(completion)).equals(bytes), 'NP96_COMPLETION_READBACK');
      this.#current();
      await this.#fresh().withLock(lease => {
        this.#current();
        capture.ackStarted = true;
        return lease.acknowledge(digest);
      });
      const after = await this.#snapshot();
      requireFixture(after.record.slot === null && after.record.generation === capture.generation + 3,
        'NP96_ACK_READBACK');
      return { ...this.#summary(after), confirmed_envelope_digest: digest,
        completion_sha256: sha256(bytes), completion_readback: true, ...this.#counts() };
    });
    const stop = root.createEl('button', { text: '停止并仅请求关闭本次 B（保留记录）', attr: { type: 'button' } });
    stop.addEventListener('click', () => {
      if (this.unloaded || this.#modal !== modal) return;
      capture.stopped = true;
      capture.releaseWitness?.cancel?.();
      this.invalidatePairedRecovery();
      const closeRequested = this.#closeOwnedChild();
      capture.workspaceChild?.dispose();
      output.setText(JSON.stringify({ phase: 'stopped', automatic_cleanup: false,
        started_persistence_may_settle: true, exact_ack_started: capture.ackStarted,
        release_witness: capture.releaseWitness?.state ?? null,
        child_close_requested: closeRequested }));
      this.#updateButtons();
    });
    const onClose = modal.onClose.bind(modal);
    modal.onClose = () => {
      capture.stopped = true;
      capture.releaseWitness?.cancel?.();
      if (!this.unloaded) this.invalidatePairedRecovery();
      this.#closeOwnedChild();
      capture.workspaceChild?.dispose();
      this.#modal = null;
      this.#buttons = [];
      onClose();
    };
    this.#updateButtons();
    modal.open();
    new Notice(LABEL);
    return modal;
  }

  async onunload() {
    this.#capture.stopped = true;
    this.#capture.releaseWitness?.cancel?.();
    this.#closeOwnedChild();
    this.#modal?.close();
    this.#capture.workspaceChild?.dispose();
    try {
      if (this.#capture.owner?.[MARKER] === this.#capture.marker + '-A') delete this.#capture.owner[MARKER];
    } catch {}
    await super.onunload();
  }
}

module.exports = PairedHostNativeFixture;
module.exports.default = PairedHostNativeFixture;
