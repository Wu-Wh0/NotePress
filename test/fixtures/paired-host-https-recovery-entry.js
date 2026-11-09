'use strict';

const crypto = require('node:crypto');
const NativePlugin = require('../../src/main');
const { Modal } = require('obsidian');
const { createPairedWordPressClient } = require('../../src/paired-client');
const { createPairedJournal, pairedJournalDigest } = require('../../src/paired-journal');

const hash = value => crypto.createHash('sha256').update(value).digest('hex');
const HASH = /^[a-f0-9]{64}$/u;
const INTENT_KEYS = ['action', 'post', 'operation_id', 'request_hash', 'note_id', 'local_representation_hash'];
const ERROR_CODES = new Set([
  'TRANSPORT_ERROR', 'TLS_ERROR', 'TIMEOUT', 'HTTP_ERROR', 'ABORTED', 'INVALID_RESPONSE',
  'MISSING_CAPABILITY', 'MISSING_ROUTE', 'PAIRED_PROTOCOL_UNSUPPORTED', 'PAIRED_IDENTITY_MISMATCH',
  'PAIRED_HOST_STALE', 'PAIRED_JOURNAL_BUSY', 'PAIRED_JOURNAL_INVALID', 'PAIRED_JOURNAL_CORRUPT',
  'PAIRED_JOURNAL_RACE', 'PAIRED_JOURNAL_READBACK_FAILED', 'PAIRED_JOURNAL_IDENTITY',
  'PAIRED_JOURNAL_RESULT', 'PAIRED_LOCK_UNAVAILABLE', 'PAIRED_LEASE_EXPIRED',
  'TESTONLY_HTTPS_RECOVERY_REFUSED',
]);
const HOST_STATUSES = new Set([
  'empty', 'confirmed', 'connected', 'stale', 'busy', 'unavailable', 'lock-unavailable',
  'settings-missing', 'storage-unavailable', 'secret-missing', 'incompatible',
  'permission-denied', 'unresolved', 'blocked',
]);

function safeError(error) {
  try {
    const code = Object.getOwnPropertyDescriptor(error, 'code')?.value;
    const status = Object.getOwnPropertyDescriptor(error, 'status')?.value;
    return {
      error_code: typeof code === 'string' && ERROR_CODES.has(code) ? code : 'unknown',
      http_status: Number.isSafeInteger(status) && status >= 100 && status <= 599 ? status : null,
    };
  } catch { return { error_code: 'unknown', http_status: null }; }
}

function diagnostic(attempt = 0, action = 'none') {
  return {
    attempt, action, stage: action === 'none' ? 'idle' : 'entry',
    failure_stage: 'none', error_code: 'none', http_status: null, host_status: 'none',
    started_ms: action === 'none' ? null : Date.now(), probe_started_ms: null,
    probe_finished_ms: null, host_returned_ms: null, failed_ms: null,
  };
}

function requireFixture(condition) {
  if (condition) return;
  const error = new Error('TESTONLY_HTTPS_RECOVERY_REFUSED');
  error.code = 'TESTONLY_HTTPS_RECOVERY_REFUSED';
  throw error;
}

function fixedConfiguration(value) {
  const config = JSON.parse(JSON.stringify(value));
  requireFixture(Object.keys(config).length === 8 &&
    ['siteUrl', 'username', 'secretRef', 'site', 'actor', 'certificate', 'certificateSha256', 'intent']
      .every(key => Object.hasOwn(config, key)));
  const url = new URL(config.siteUrl);
  requireFixture(url.protocol === 'https:' && url.origin === config.siteUrl &&
    typeof config.username === 'string' && config.username.length > 0 &&
    /^[a-z0-9-]{1,64}$/u.test(config.secretRef) &&
    Number.isSafeInteger(config.actor) && config.actor > 0 &&
    config.site === 'np-home-sha256:' + hash(config.siteUrl + '/') &&
    typeof config.certificate === 'string' && config.certificate.startsWith('-----BEGIN CERTIFICATE-----') &&
    HASH.test(config.certificateSha256) && hash(config.certificate) === config.certificateSha256);
  const intent = config.intent;
  requireFixture(intent && Object.keys(intent).length === INTENT_KEYS.length &&
    INTENT_KEYS.every(key => Object.hasOwn(intent, key)) &&
    intent.action === 'release-work' && Number.isSafeInteger(intent.post) && intent.post > 0 &&
    typeof intent.operation_id === 'string' && /^[A-Za-z0-9._:-]{1,64}$/u.test(intent.operation_id) &&
    ['request_hash', 'note_id', 'local_representation_hash'].every(key =>
      typeof intent[key] === 'string' && HASH.test(intent[key])));
  Object.freeze(intent);
  return Object.freeze(config);
}

function createHttpsRecoveryFixture(configuration) {
  const config = fixedConfiguration(configuration);
  const intentMatches = intent => intent && Object.keys(intent).length === INTENT_KEYS.length &&
    INTENT_KEYS.every(key => intent[key] === config.intent[key]);

  class HttpsRecoveryFixture extends NativePlugin {
    #state;
    #modal = null;
    #output = null;

    constructor(app, manifest) {
      const state = {
        plugin: null, owner: null, revision: null, running: false, attempted: false,
        phase: 'fresh', options: null, journal: null, receipt: null,
        probes: 0, gets: 0, tupleMatches: 0, generation: null, recordDigest: null,
        lastStatus: 'idle', diagnostic: diagnostic(),
      };
      const current = () => {
        const plugin = state.plugin;
        try {
          return plugin && !plugin.unloaded && state.owner?.closed === false &&
            state.owner.window === state.owner && state.owner.document?.defaultView === state.owner &&
            app.workspace.containerEl?.ownerDocument?.defaultView === state.owner &&
            plugin.recoveryRevision === state.revision &&
            plugin.settings.siteUrl === config.siteUrl && plugin.settings.username === config.username &&
            plugin.settings.secretRef === config.secretRef;
        } catch { return false; }
      };
      const observe = (values, token = state.diagnostic) => {
        if (token === state.diagnostic && state.running && current() && state.phase !== 'stopped') {
          Object.assign(token, values);
        }
      };
      const step = (stage, token = state.diagnostic) => {
        if (token.failure_stage === 'none') observe({ stage }, token);
      };
      const failed = (stage, error, token = state.diagnostic) => {
        if (token.failure_stage === 'none') {
          observe({ stage, failure_stage: stage, ...safeError(error), failed_ms: Date.now() }, token);
        }
      };
      const requireCurrent = () => requireFixture(current() && state.phase !== 'stopped');
      const checkRecord = record => {
        step('journal-check');
        try {
          requireCurrent();
          requireFixture(record.site === config.site && record.actor === config.actor);
          if (state.phase === 'fresh' || state.phase === 'preparing') {
            requireFixture(record.generation === 0 && record.slot === null);
            return;
          }
          requireFixture(intentMatches(record.slot?.intent));
          if (record.slot.state === 'pending') {
            requireFixture(state.phase === 'pending' && record.generation === 1 && record.slot.receipt === null);
          } else {
            requireFixture(record.slot.state === 'confirmed' && record.generation === 2 &&
              state.receipt && JSON.stringify(record.slot.receipt) === JSON.stringify(state.receipt));
          }
        } catch (error) { failed('journal-check', error); throw error; }
      };
      super(app, manifest, {
        trustedCa: { siteUrl: config.siteUrl, certificate: config.certificate },
        createClient: options => {
          step('client-binding');
          let client;
          try {
            requireCurrent();
            requireFixture(options.siteUrl === config.siteUrl && options.username === config.username &&
              options.trustedCa === config.certificate);
            client = createPairedWordPressClient(options);
          } catch (error) { failed('client-binding', error); throw error; }
          return Object.freeze({
            async probe() {
              const token = state.diagnostic;
              step('probe', token);
              requireCurrent();
              state.probes++;
              observe({ probe_started_ms: Date.now() }, token);
              try {
                const identity = await client.probe();
                requireCurrent();
                step('probe-identity', token);
                requireFixture(identity.site.id === config.site && identity.ownerID === config.actor);
                observe({ probe_finished_ms: Date.now() }, token);
                return identity;
              } catch (error) { failed(token.stage, error, token); throw error; }
            },
            async getOperation(post, operation, digest) {
              const token = state.diagnostic;
              step('get-tuple', token);
              try {
                requireCurrent();
                requireFixture(['pending', 'confirmed'].includes(state.phase) &&
                  post === config.intent.post && operation === config.intent.operation_id &&
                  digest === config.intent.request_hash);
                state.gets++;
                step('get', token);
                const result = await client.getOperation(post, operation, digest);
                requireCurrent();
                step('get-result', token);
                requireFixture(result.site === config.site && result.actor === config.actor &&
                  result.post === post && result.operation_id === operation && result.request_hash === digest &&
                  result.action === config.intent.action && result.schema === 'np-owner-result-v1');
                state.tupleMatches++;
                state.receipt = {
                  schema: result.schema, post: result.post, outcome: 'committed',
                  result_hash: pairedJournalDigest(result),
                };
                return result;
              } catch (error) { failed(token.stage, error, token); throw error; }
            },
            getCreationResult() { requireFixture(false); },
          });
        },
        createJournal: options => {
          step('journal-create');
          let journal;
          try {
            requireCurrent();
            requireFixture(options.site === config.site && options.actor === config.actor &&
              (!state.options || state.options.directory === options.directory));
            journal = createPairedJournal(options);
            state.options = options;
            state.journal = journal;
          } catch (error) { failed('journal-create', error); throw error; }
          return Object.freeze({
            async load() {
              const token = state.diagnostic;
              step('journal-load', token);
              try {
                const record = await journal.load();
                checkRecord(record);
                return record;
              } catch (error) { failed(token.stage, error, token); throw error; }
            },
            withLock: callback => {
              const token = state.diagnostic;
              step('journal-lock', token);
              return journal.withLock(async lease => {
                requireCurrent();
                step('journal-load', token);
                checkRecord(await lease.load());
                requireCurrent();
                return callback(lease);
              }).catch(error => { failed(token.stage, error, token); throw error; });
            },
          });
        },
      });
      state.plugin = this;
      state.current = current;
      state.requireCurrent = requireCurrent;
      state.checkRecord = checkRecord;
      state.observe = observe;
      state.step = step;
      state.failed = failed;
      this.#state = state;
    }

    async onload() {
      this.#state.owner = this.app.workspace.containerEl?.ownerDocument?.defaultView;
      await super.onload();
      this.#state.revision = this.recoveryRevision;
      this.addCommand({
        id: 'testonly-https-recovery', name: 'TESTONLY / HTTPS original operation recovery',
        callback: () => this.#openPanel(),
      });
    }

    getHttpsRecoveryEvidence() {
      const state = this.#state;
      return {
        phase: state.phase, attempted: state.attempted, running: state.running,
        probes: state.probes, gets: state.gets, tuple_matches: state.tupleMatches,
        generation: state.generation, record_digest: state.recordDigest,
        receipt_matches: state.phase === 'confirmed', status: state.lastStatus,
        diagnostic: { ...state.diagnostic },
      };
    }

    #render() {
      if (this.#state.current() && this.#output) {
        this.#output.setText(JSON.stringify(this.getHttpsRecoveryEvidence(), null, 2));
      }
    }

    #snapshot(record) {
      this.#state.checkRecord(record);
      this.#state.generation = record.generation;
      this.#state.recordDigest = pairedJournalDigest(record);
    }

    #beginDiagnostic(action) {
      const state = this.#state;
      if (state.phase !== 'stopped') state.diagnostic = diagnostic(state.diagnostic.attempt + 1, action);
      return state.diagnostic;
    }

    #hostResult(result, token) {
      let status;
      try { status = Object.getOwnPropertyDescriptor(result, 'status')?.value; } catch {}
      this.#state.observe({
        host_status: typeof status === 'string' && HOST_STATUSES.has(status) ? status : 'unknown',
        host_returned_ms: Date.now(),
      }, token);
    }

    async prepareHttpsRecovery() {
      const state = this.#state;
      if (state.running || this.recoveryBusy) return { status: 'busy' };
      if (state.attempted || state.phase !== 'fresh') return { status: 'refused' };
      state.attempted = true;
      state.revision = this.recoveryRevision;
      state.running = true;
      state.phase = 'preparing';
      const token = this.#beginDiagnostic('prepare');
      try {
        state.requireCurrent();
        const result = await super.runPairedAction('recover');
        this.#hostResult(result, token);
        state.requireCurrent();
        state.step('prepare-result', token);
        requireFixture(result.status === 'empty' && state.journal && state.gets === 0);
        state.step('journal-lock', token);
        const record = await state.journal.withLock(async lease => {
          state.requireCurrent();
          state.step('journal-load', token);
          const empty = await lease.load();
          state.checkRecord(empty);
          state.requireCurrent();
          state.step('reserve', token);
          return lease.reserve(config.intent);
        });
        state.requireCurrent();
        state.phase = 'pending';
        this.#snapshot(record);
        state.step('complete', token);
        state.lastStatus = 'pending';
        return { status: 'pending' };
      } catch (error) {
        state.failed(token.stage, error, token);
        state.phase = 'stopped';
        state.lastStatus = 'refused';
        return { status: 'refused' };
      } finally {
        state.running = false;
        this.#render();
      }
    }

    async runPairedAction(action) {
      const state = this.#state;
      if (state.running || this.recoveryBusy) return { status: 'busy' };
      if (action !== 'recover' || !['pending', 'confirmed'].includes(state.phase)) {
        return { status: 'refused' };
      }
      state.running = true;
      const token = this.#beginDiagnostic(action);
      try {
        state.requireCurrent();
        const result = await super.runPairedAction(action);
        this.#hostResult(result, token);
        state.requireCurrent();
        if (result.status === 'confirmed') {
          requireFixture(action === 'recover' && ['pending', 'confirmed'].includes(state.phase));
          this.#snapshot(await state.journal.load());
          state.phase = 'confirmed';
        } else {
          requireFixture(result.status === 'empty' || result.status === 'connected');
        }
        state.lastStatus = result.status;
        state.step('complete', token);
        return result;
      } catch (error) {
        state.failed(token.stage, error, token);
        state.phase = 'stopped';
        state.lastStatus = 'refused';
        return { status: 'refused' };
      } finally {
        state.running = false;
        this.#render();
      }
    }

    #openPanel() {
      if (this.unloaded) return;
      if (this.#modal) { this.#modal.open(); return; }
      const plugin = this;
      class RecoveryPanel extends Modal {
        onOpen() {
          this.contentEl.createEl('h2', { text: 'TESTONLY / HTTPS original operation recovery' });
          this.contentEl.createEl('p', { text: '仅准备一次固定本地未决记录，再由普通恢复入口核对；不发布、不清槽。' });
          plugin.#output = this.contentEl.createEl('pre');
          for (const [label, action] of [
            ['准备固定HTTPS原操作（仅一次）', () => plugin.prepareHttpsRecovery()],
            ['普通恢复 / 再核confirmed', () => plugin.runPairedAction('recover')],
          ]) {
            this.contentEl.createEl('button', { text: label }).addEventListener('click', () => { void action(); });
          }
          plugin.#output.setText(JSON.stringify(plugin.getHttpsRecoveryEvidence(), null, 2));
        }
        onClose() {
          if ((plugin.#state.running || plugin.recoveryBusy) && plugin.#state.phase !== 'stopped') {
            plugin.#state.failed('panel-close', { code: 'PAIRED_HOST_STALE' });
            plugin.#state.phase = 'stopped';
            plugin.invalidatePairedRecovery();
          }
          plugin.#output = null;
          plugin.#modal = null;
        }
      }
      this.#modal = new RecoveryPanel(this.app);
      this.#modal.open();
    }

    async onunload() {
      this.#state.failed('unload', { code: 'PAIRED_HOST_STALE' });
      this.#state.phase = 'stopped';
      this.#modal?.close();
      await super.onunload();
    }
  }

  HttpsRecoveryFixture.default = HttpsRecoveryFixture;
  return HttpsRecoveryFixture;
}

module.exports = { createHttpsRecoveryFixture };
