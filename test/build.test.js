'use strict';

const assert = require('node:assert/strict');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const test = require('node:test');
const { build, DEFAULT_OUTPUT } = require('../build.mjs');

const root = path.resolve(__dirname, '..');
const distRoot = path.join(root, 'dist');

function httpsRecoveryFixture(context, behavior = {}) {
  const vm = require('node:vm');
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'notepress-https-entry-'));
  context.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const digest = value => crypto.createHash('sha256').update(value).digest('hex');
  const config = {
    siteUrl: 'https://synthetic.invalid:18443', username: 'synthetic-author',
    secretRef: 'testonly-https-author',
    site: 'np-home-sha256:' + digest('https://synthetic.invalid:18443/'), actor: 7,
    certificate: '-----BEGIN CERTIFICATE-----\nUNIT-ONLY\n-----END CERTIFICATE-----\n',
    intent: {
      action: 'release-work', post: 17, operation_id: 'unit-original-release',
      request_hash: digest('unit-original-request'), note_id: digest('unit-note'),
      local_representation_hash: digest('unit-representation'),
    },
  };
  config.certificateSha256 = digest(config.certificate);
  const calls = { clients: 0, probes: 0, gets: 0, locks: 0 };
  const owner = { closed: false, location: { href: 'app://obsidian.md/index.html' } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const manager = {
    async request(key, options, callback) {
      assert.equal(this, manager);
      assert.match(key, /^notepress-paired:[a-f0-9]{64}$/u);
      assert.deepEqual(options, { mode: 'exclusive', ifAvailable: true });
      calls.locks++;
      return callback({ name: key });
    },
  };
  owner.navigator = { locks: manager };
  const app = { workspace: { containerEl: { ownerDocument: owner.document } } };
  class NativeBase {
    constructor(application, manifest, dependencies) {
      this.app = application;
      this.dependencies = dependencies;
      this.commands = new Map();
      this.notices = [];
    }
    async onload() {
      this.settings = { siteUrl: config.siteUrl, username: config.username, secretRef: config.secretRef };
      this.recoveryRevision = 0;
      this.recoveryBusy = false;
      const { createPairedHostRuntime } = require('../src/paired-host-runtime');
      this.runtime = createPairedHostRuntime({
        ...this.dependencies, ownerWindow: owner,
        isOwnerCurrent: current => current === app.workspace.containerEl.ownerDocument.defaultView,
        getSettings: () => this.settings,
        getSecret: async () => behavior.missingSecret ? null : 'UNIT-NOT-A-CREDENTIAL',
        getDirectory: async () => directory,
      });
      this.addCommand({ id: 'recover-paired-operation', callback: () => this.runPairedAction('recover') });
    }
    addCommand(command) { this.commands.set(command.id, command); }
    async runPairedAction(action) {
      const revision = this.recoveryRevision;
      this.recoveryBusy = true;
      try {
        const result = await this.runtime[action === 'recover' ? 'recover' : 'testConnection']();
        if (this.unloaded || revision !== this.recoveryRevision || result.status === 'stale') return { status: 'stale' };
        this.notices.push(result.status);
        return result;
      }
      finally { this.recoveryBusy = false; }
    }
    invalidatePairedRecovery() { this.recoveryRevision++; this.runtime.invalidate(); }
    async onunload() { this.unloaded = true; this.runtime.dispose(); }
  }
  NativeBase.default = NativeBase;
  const result = {
    schema: 'np-owner-result-v1', action: 'release-work', site: config.site,
    actor: config.actor, post: config.intent.post, operation_id: config.intent.operation_id,
    request_hash: config.intent.request_hash, body: 'UNIT-RESULT-MUST-NOT-ESCAPE',
  };
  const transportBoundary = {
    createPairedWordPressClient(options) {
      calls.clients++;
      assert.equal(options.trustedCa, config.certificate);
      assert.equal(options.secret, 'UNIT-NOT-A-CREDENTIAL');
      return {
        async probe() {
          calls.probes++;
          await behavior.probe?.(calls.probes);
          return { site: { id: config.site }, ownerID: behavior.wrongActor ? 8 : config.actor };
        },
        async getOperation(...tuple) {
          calls.gets++;
          assert.deepEqual(tuple, [config.intent.post, config.intent.operation_id, config.intent.request_hash]);
          await behavior.get?.();
          return result;
        },
      };
    },
  };
  const panels = [];
  function element() {
    return {
      children: [], writes: [],
      createEl() { const child = element(); this.children.push(child); return child; },
      setText(text) { this.writes.push(text); },
      addEventListener() {},
    };
  }
  class TestModal {
    constructor() { this.contentEl = element(); panels.push(this); }
    open() { this.onOpen(); }
    close() { this.onClose(); }
  }
  const moduleRecord = { exports: {} };
  const evaluate = new vm.Script('(function(module, require) {\n' +
    fs.readFileSync(path.join(root, 'test/fixtures/paired-host-https-recovery-entry.js'), 'utf8') +
    '\n})').runInThisContext();
  evaluate(moduleRecord, specifier => {
        if (specifier.startsWith('node:')) return require(specifier);
        if (specifier === '../../src/main') return NativeBase;
        if (specifier === 'obsidian') return { Modal: TestModal };
        if (specifier === '../../src/paired-client') return transportBoundary;
        if (specifier === '../../src/paired-journal') {
          const journalModule = require('../src/paired-journal');
          return behavior.reserveError ? {
            ...journalModule,
            createPairedJournal(options) {
              const journal = journalModule.createPairedJournal(options);
              return {
                ...journal,
                withLock: callback => journal.withLock(lease => callback({
                  ...lease, reserve() { throw behavior.reserveError; },
                })),
              };
            },
          } : journalModule;
        }
        throw new Error(`Unexpected HTTPS fixture dependency: ${specifier}`);
  });
  const factory = moduleRecord.exports.createHttpsRecoveryFixture;
  const Fixture = factory(config);
  const plugin = new Fixture(app, {});
  const journal = () => require('../src/paired-journal').createPairedJournal({
    directory, site: config.site, actor: config.actor, locks: manager,
  });
  const bytes = () => {
    const filename = fs.readdirSync(directory).find(name => name.endsWith('.json'));
    return filename ? fs.readFileSync(path.join(directory, filename)) : null;
  };
  const openPanel = () => {
    plugin.commands.get('testonly-https-recovery').callback();
    return panels.at(-1);
  };
  return { factory, Fixture, NativeBase, plugin, app, owner, config, calls, result, journal, bytes, directory, openPanel };
}

for (const stage of ['preparation-probe', 'recovery-probe', 'dispatched-get']) {
  test(`HTTPS fixture modal close cancels ${stage} and suppresses late dispatch notices and new panel updates`, { timeout: 5000 }, async context => {
    let release;
    let started;
    const gate = new Promise(resolve => { release = resolve; });
    const entered = new Promise(resolve => { started = resolve; });
    const block = async () => { started(); await gate; };
    const fixture = httpsRecoveryFixture(context, {
      probe: async count => {
        if ((stage === 'preparation-probe' && count === 1) ||
            (stage === 'recovery-probe' && count === 2)) await block();
      },
      get: stage === 'dispatched-get' ? block : undefined,
    });
    await fixture.plugin.onload();
    if (stage !== 'preparation-probe') {
      assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'pending');
    }
    const before = fixture.bytes();
    fixture.plugin.notices.length = 0;
    const panel = fixture.openPanel();
    const operation = stage === 'preparation-probe' ? fixture.plugin.prepareHttpsRecovery() :
      fixture.plugin.commands.get('recover-paired-operation').callback();
    await entered;
    const revision = fixture.plugin.recoveryRevision;
    panel.close();
    const diagnostic = fixture.plugin.getHttpsRecoveryEvidence().diagnostic;
    assert.equal(diagnostic.failure_stage, 'panel-close');
    assert.equal(diagnostic.error_code, 'PAIRED_HOST_STALE');
    const reopened = fixture.openPanel();
    const output = reopened.contentEl.children[2];
    const writes = output.writes.length;
    release();
    assert.equal((await operation).status, 'refused');
    assert.equal(fixture.plugin.recoveryRevision, revision + 1);
    assert.equal(fixture.calls.gets, stage === 'dispatched-get' ? 1 : 0);
    assert.deepEqual(fixture.bytes(), before);
    assert.deepEqual(fixture.plugin.notices, []);
    assert.equal(output.writes.length, writes);
    assert.deepEqual(fixture.plugin.getHttpsRecoveryEvidence().diagnostic, diagnostic);
    assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
  });
}

test('HTTPS fixture diagnostics preserve probe codes and host statuses without sensitive error fields', async context => {
  for (const [code, status, expectedStatus, expectedCode] of [
    ['TRANSPORT_ERROR', undefined, 'unresolved', 'TRANSPORT_ERROR'],
    ['TLS_ERROR', undefined, 'unresolved', 'TLS_ERROR'],
    ['TIMEOUT', undefined, 'unresolved', 'TIMEOUT'],
    ['HTTP_ERROR', 401, 'permission-denied', 'HTTP_ERROR'],
    ['HTTP_ERROR', 403, 'permission-denied', 'HTTP_ERROR'],
    ['MISSING_CAPABILITY', undefined, 'permission-denied', 'MISSING_CAPABILITY'],
    ['PAIRED_PROTOCOL_UNSUPPORTED', undefined, 'incompatible', 'PAIRED_PROTOCOL_UNSUPPORTED'],
    ['SENSITIVE-UNRECOGNIZED-CODE', undefined, 'unresolved', 'unknown'],
  ]) {
    const error = Object.assign(new Error('SENSITIVE-MESSAGE'), {
      code, status, body: 'SENSITIVE-BODY', headers: { Authorization: 'SENSITIVE-AUTH' },
    });
    let causeReads = 0;
    Object.defineProperty(error, 'cause', { get() { causeReads++; throw new Error('SENSITIVE-CAUSE'); } });
    const fixture = httpsRecoveryFixture(context, { probe: async () => { throw error; } });
    await fixture.plugin.onload();
    assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
    const evidence = fixture.plugin.getHttpsRecoveryEvidence();
    assert.equal(evidence.diagnostic.failure_stage, 'probe');
    assert.equal(evidence.diagnostic.error_code, expectedCode);
    assert.equal(evidence.diagnostic.host_status, expectedStatus);
    assert.equal(evidence.diagnostic.http_status, status ?? null);
    assert.equal(evidence.diagnostic.action, 'prepare');
    assert.equal(Number.isSafeInteger(evidence.diagnostic.probe_started_ms), true);
    assert.equal(Number.isSafeInteger(evidence.diagnostic.failed_ms), true);
    assert.equal(Number.isSafeInteger(evidence.diagnostic.host_returned_ms), true);
    assert.equal(causeReads, 0);
    assert.doesNotMatch(JSON.stringify(evidence), /SENSITIVE|Authorization|headers|body|stack|cause/u);
    assert.equal(fixture.calls.probes, 1);
    assert.equal(fixture.calls.gets, 0);
    assert.equal(fixture.calls.locks, 0);
    assert.equal(fixture.bytes(), null);
  }
});

test('HTTPS fixture diagnostics distinguish identity journal check load and reserve refusals', async context => {
  for (const kind of ['identity', 'journal-check', 'journal-load', 'reserve']) {
    const fixture = httpsRecoveryFixture(context, {
      wrongActor: kind === 'identity',
      reserveError: kind === 'reserve' ? Object.assign(new Error('SENSITIVE-RESERVE'), { code: 'PAIRED_JOURNAL_RACE' }) : undefined,
    });
    if (['journal-check', 'journal-load'].includes(kind)) {
      await fixture.journal().withLock(lease => lease.reserve(fixture.config.intent));
      if (kind === 'journal-load') {
        const filename = fs.readdirSync(fixture.directory).find(name => name.endsWith('.json'));
        fs.writeFileSync(path.join(fixture.directory, filename), 'SENSITIVE-CORRUPT-RECORD');
      }
    }
    const before = fixture.bytes();
    await fixture.plugin.onload();
    const locks = fixture.calls.locks;
    assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
    const diagnostic = fixture.plugin.getHttpsRecoveryEvidence().diagnostic;
    assert.equal(diagnostic.failure_stage, kind === 'identity' ? 'probe-identity' : kind);
    assert.equal(diagnostic.error_code, kind === 'journal-load' ? 'PAIRED_JOURNAL_CORRUPT' :
      kind === 'reserve' ? 'PAIRED_JOURNAL_RACE' : 'TESTONLY_HTTPS_RECOVERY_REFUSED');
    assert.equal(diagnostic.host_status, kind === 'reserve' ? 'empty' : 'unresolved');
    assert.deepEqual(fixture.bytes(), before);
    assert.equal(fixture.calls.probes, 1);
    assert.equal(fixture.calls.gets, 0);
    assert.equal(fixture.calls.locks - locks, kind === 'reserve' ? 1 : 0);
    assert.doesNotMatch(JSON.stringify(diagnostic), /SENSITIVE/u);
  }
});

test('HTTPS fixture diagnostics retain original GET failure and do not erase it on stopped commands', async context => {
  const fixture = httpsRecoveryFixture(context, {
    get: async () => { throw Object.assign(new Error('SENSITIVE-GET'), { code: 'TIMEOUT' }); },
  });
  await fixture.plugin.onload();
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().diagnostic.action, 'none');
  assert.equal(fixture.calls.probes, 0);
  await fixture.plugin.prepareHttpsRecovery();
  const pending = fixture.bytes();
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'refused');
  const diagnostic = fixture.plugin.getHttpsRecoveryEvidence().diagnostic;
  assert.equal(diagnostic.failure_stage, 'get');
  assert.equal(diagnostic.error_code, 'TIMEOUT');
  assert.equal(diagnostic.host_status, 'unresolved');
  assert.equal(diagnostic.action, 'recover');
  const calls = { ...fixture.calls };
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'refused');
  assert.deepEqual(fixture.plugin.getHttpsRecoveryEvidence().diagnostic, diagnostic);
  assert.deepEqual(fixture.calls, calls);
  assert.deepEqual(fixture.bytes(), pending);
  assert.equal(fixture.calls.gets, 1);
});

test('HTTPS fixture diagnostics preserve confirmed bytes when repeated GET fails', async context => {
  let gets = 0;
  const fixture = httpsRecoveryFixture(context, {
    get: async () => {
      if (++gets === 2) throw Object.assign(new Error('SENSITIVE-REPEATED-GET'), { code: 'TLS_ERROR' });
    },
  });
  await fixture.plugin.onload();
  await fixture.plugin.prepareHttpsRecovery();
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'confirmed');
  const before = fixture.bytes();
  assert.equal((await fixture.plugin.commands.get('recover-paired-operation').callback()).status, 'refused');
  const evidence = fixture.plugin.getHttpsRecoveryEvidence();
  assert.equal(evidence.diagnostic.error_code, 'TLS_ERROR');
  assert.equal(evidence.diagnostic.failure_stage, 'get');
  assert.equal(evidence.diagnostic.host_status, 'unresolved');
  assert.deepEqual(fixture.bytes(), before);
  assert.equal((await fixture.journal().load()).generation, 2);
  assert.equal(fixture.calls.gets, 2);
});

test('HTTPS fixture rejects non-preparation entries without network or poisoning fresh state', async context => {
  for (const action of ['connection', 'recover', 'unknown']) {
    const fixture = httpsRecoveryFixture(context, {
      probe: async () => { throw Object.assign(new Error('UNIT-NOT-A-CREDENTIAL'), { code: 'TIMEOUT' }); },
    });
    await fixture.plugin.onload();
    fixture.openPanel().close();
    const before = fixture.plugin.getHttpsRecoveryEvidence();
    const response = action === 'recover' ?
      await fixture.plugin.commands.get('recover-paired-operation').callback() :
      await fixture.plugin.runPairedAction(action);
    assert.equal(response.status, 'refused');
    assert.deepEqual(fixture.plugin.getHttpsRecoveryEvidence(), before);
    assert.deepEqual(fixture.calls, { clients: 0, probes: 0, gets: 0, locks: 0 });
    assert.equal(fixture.bytes(), null);
    assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
    const evidence = fixture.plugin.getHttpsRecoveryEvidence();
    assert.equal(evidence.attempted, true);
    assert.equal(evidence.phase, 'stopped');
    assert.equal(evidence.diagnostic.action, 'prepare');
    assert.equal(evidence.diagnostic.error_code, 'TIMEOUT');
    assert.equal(fixture.calls.probes, 1);
    assert.equal(fixture.bytes(), null);
  }
});

test('HTTPS fixture keeps connection checks outside pending and confirmed recovery', async context => {
  const fixture = httpsRecoveryFixture(context);
  await fixture.plugin.onload();
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'pending');
  for (const phase of ['pending', 'confirmed']) {
    assert.equal(fixture.plugin.getHttpsRecoveryEvidence().phase, phase);
    const before = fixture.plugin.getHttpsRecoveryEvidence();
    const bytes = fixture.bytes();
    const calls = { ...fixture.calls };
    assert.equal((await fixture.plugin.runPairedAction('connection')).status, 'refused');
    assert.deepEqual(fixture.plugin.getHttpsRecoveryEvidence(), before);
    assert.deepEqual(fixture.bytes(), bytes);
    assert.deepEqual(fixture.calls, calls);
    assert.equal((await fixture.plugin.commands.get('recover-paired-operation').callback()).status, 'confirmed');
  }
  assert.equal(fixture.calls.gets, 2);
});

test('HTTPS fixture idle modal close preserves pending and ordinary commands without a panel', async context => {
  const fixture = httpsRecoveryFixture(context);
  await fixture.plugin.onload();
  fixture.openPanel().close();
  assert.equal(fixture.plugin.recoveryRevision, 0);
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'pending');
  const before = fixture.bytes();
  fixture.openPanel().close();
  assert.equal(fixture.plugin.recoveryRevision, 0);
  assert.deepEqual(fixture.bytes(), before);
  assert.equal((await fixture.plugin.commands.get('recover-paired-operation').callback()).status, 'confirmed');
  assert.equal(fixture.calls.gets, 1);
  assert.equal(fixture.plugin.notices.at(-1), 'confirmed');
});

test('HTTPS fixture owns loader export freezes instance configuration and rejects unsafe binding or CA', async context => {
  const fixture = httpsRecoveryFixture(context);
  assert.equal(Object.hasOwn(fixture.Fixture, 'default'), true);
  assert.equal(fixture.Fixture.default, fixture.Fixture);
  assert.notEqual(fixture.Fixture.default, fixture.NativeBase);
  assert.equal(Object.getPrototypeOf(fixture.Fixture.prototype), fixture.NativeBase.prototype);
  for (const mutation of [
    { site: 'np-home-sha256:' + 'a'.repeat(64) }, { actor: 0 }, { secretRef: 'UPPER-REF' },
    { certificate: fixture.config.certificate + 'changed' }, { siteUrl: 'http://synthetic.invalid' },
    { arbitraryUrl: 'https://other.invalid' },
  ]) {
    assert.throws(() => fixture.factory({ ...fixture.config, ...mutation }));
  }
  await fixture.plugin.onload();
  fixture.config.intent.post = 999;
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'pending');
  assert.equal((await fixture.journal().load()).slot.intent.post, 17);
});

test('HTTPS fixture has no automatic network and guards ordinary commands before single preparation', async context => {
  const fixture = httpsRecoveryFixture(context);
  await fixture.plugin.onload();
  assert.deepEqual(fixture.calls, { clients: 0, probes: 0, gets: 0, locks: 0 });
  assert.equal(fixture.bytes(), null);
  assert.equal((await fixture.plugin.commands.get('recover-paired-operation').callback()).status, 'refused');
  assert.deepEqual(fixture.calls, { clients: 0, probes: 0, gets: 0, locks: 0 });
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().phase, 'fresh');
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'pending');
  const pending = fixture.bytes();
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
  assert.deepEqual(fixture.bytes(), pending);
  assert.equal(fixture.calls.gets, 0);
});

for (const invocation of ['ordinary-command', 'prepare']) {
  test(`HTTPS fixture refuses unknown pending before original GET through ${invocation}`, async context => {
    const fixture = httpsRecoveryFixture(context);
    await fixture.journal().withLock(lease => lease.reserve({
      ...fixture.config.intent, operation_id: 'different-operation',
    }));
    const before = fixture.bytes();
    const locks = fixture.calls.locks;
    await fixture.plugin.onload();
    const result = invocation === 'prepare' ? await fixture.plugin.prepareHttpsRecovery() :
      await fixture.plugin.commands.get('recover-paired-operation').callback();
    assert.equal(result.status, 'refused');
    assert.equal(fixture.calls.gets, 0);
    assert.equal(fixture.calls.locks, locks);
    assert.deepEqual(fixture.bytes(), before);
  });
}

test('HTTPS fixture real journal confirms original GET and repeated confirmation keeps bytes without ack', async context => {
  const fixture = httpsRecoveryFixture(context);
  await fixture.plugin.onload();
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'pending');
  const pending = await fixture.journal().load();
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().diagnostic.host_status, 'empty');
  assert.equal(pending.generation, 1);
  assert.equal(pending.slot.state, 'pending');
  assert.equal(fixture.calls.gets, 0);
  assert.equal((await fixture.plugin.commands.get('recover-paired-operation').callback()).status, 'confirmed');
  const confirmed = await fixture.journal().load();
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().diagnostic.host_status, 'confirmed');
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().diagnostic.failure_stage, 'none');
  const before = fixture.bytes();
  assert.equal(confirmed.generation, 2);
  assert.equal(confirmed.slot.state, 'confirmed');
  assert.equal(confirmed.slot.receipt.result_hash, require('../src/paired-journal').pairedJournalDigest(fixture.result));
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'confirmed');
  assert.deepEqual(fixture.bytes(), before);
  assert.equal(fixture.calls.gets, 2);
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().tuple_matches, 2);
  assert.doesNotMatch(JSON.stringify(fixture.plugin.getHttpsRecoveryEvidence()), /UNIT-RESULT|UNIT-NOT-A-CREDENTIAL|unit-original-release/);
  assert.equal(fs.readdirSync(fixture.directory).length, 1);
});

test('HTTPS fixture refuses an advanced empty slot instead of reusing its generation', async context => {
  const fixture = httpsRecoveryFixture(context);
  await fixture.journal().withLock(lease => lease.reserve(fixture.config.intent));
  const record = await fixture.journal().load();
  record.generation = 3;
  record.slot = null;
  const filename = fs.readdirSync(fixture.directory).find(name => name.endsWith('.json'));
  fs.writeFileSync(path.join(fixture.directory, filename), JSON.stringify(record));
  const before = fixture.bytes();
  await fixture.plugin.onload();
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
  assert.deepEqual(fixture.bytes(), before);
  assert.equal(fixture.calls.gets, 0);
});

test('HTTPS fixture original GET rejection preserves pending without a receipt or retry', async context => {
  const fixture = httpsRecoveryFixture(context, {
    get: async () => { throw new Error('UNIT-REMOTE-BODY-MUST-NOT-ESCAPE'); },
  });
  await fixture.plugin.onload();
  await fixture.plugin.prepareHttpsRecovery();
  const before = fixture.bytes();
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'refused');
  assert.deepEqual(fixture.bytes(), before);
  assert.equal((await fixture.journal().load()).slot.receipt, null);
  assert.equal(fixture.calls.gets, 1);
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'refused');
  assert.equal(fixture.calls.gets, 1);
  assert.doesNotMatch(JSON.stringify(fixture.plugin.getHttpsRecoveryEvidence()), /UNIT-REMOTE-BODY/);
});

for (const failure of ['tls', 'permission', 'identity', 'secret']) {
  test(`HTTPS fixture ${failure} refusal never prepares or confirms a journal`, async context => {
    const behavior = {
      missingSecret: failure === 'secret', wrongActor: failure === 'identity',
      probe: ['tls', 'permission'].includes(failure) ? async () => {
        const error = new Error('UNIT-SECRET-MUST-NOT-ESCAPE');
        error.status = failure === 'permission' ? 403 : undefined;
        throw error;
      } : undefined,
    };
    const fixture = httpsRecoveryFixture(context, behavior);
    await fixture.plugin.onload();
    assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'refused');
    assert.equal(fixture.bytes(), null);
    assert.equal(fixture.calls.gets, 0);
    assert.doesNotMatch(JSON.stringify(fixture.plugin.getHttpsRecoveryEvidence()), /UNIT-SECRET/);
  });
}

test('HTTPS fixture concurrent preparation and invalidated probe cannot reserve or dispatch late GET', { timeout: 5000 }, async context => {
  let release;
  let started;
  const gate = new Promise(resolve => { release = resolve; });
  const entered = new Promise(resolve => { started = resolve; });
  const fixture = httpsRecoveryFixture(context, { probe: async () => { started(); await gate; } });
  await fixture.plugin.onload();
  const preparation = fixture.plugin.prepareHttpsRecovery();
  await entered;
  assert.equal((await fixture.plugin.prepareHttpsRecovery()).status, 'busy');
  assert.equal((await fixture.plugin.runPairedAction('recover')).status, 'busy');
  fixture.plugin.recoveryRevision++;
  fixture.plugin.runtime.invalidate();
  release();
  assert.equal((await preparation).status, 'refused');
  assert.equal(fixture.bytes(), null);
  assert.equal(fixture.calls.gets, 0);
  assert.equal(fixture.calls.locks, 0);
});

for (const invalidation of ['settings', 'owner', 'unload', 'tuple']) {
  test(`HTTPS fixture ${invalidation} change preserves pending without original GET`, async context => {
    const fixture = httpsRecoveryFixture(context);
    await fixture.plugin.onload();
    await fixture.plugin.prepareHttpsRecovery();
    if (invalidation === 'settings') fixture.plugin.settings.secretRef = 'another-ref';
    if (invalidation === 'owner') fixture.owner.closed = true;
    if (invalidation === 'unload') await fixture.plugin.onunload();
    if (invalidation === 'tuple') {
      const record = await fixture.journal().load();
      record.slot.intent.operation_id = 'unknown-operation';
      const filename = fs.readdirSync(fixture.directory).find(name => name.endsWith('.json'));
      fs.writeFileSync(path.join(fixture.directory, filename), JSON.stringify(record));
    }
    const before = fixture.bytes();
    assert.equal((await fixture.plugin.commands.get('recover-paired-operation').callback()).status, 'refused');
    assert.equal(fixture.calls.gets, 0);
    assert.deepEqual(fixture.bytes(), before);
  });
}

test('HTTPS fixture owner loss during original GET preserves pending and suppresses late result', { timeout: 5000 }, async context => {
  let release;
  let started;
  const gate = new Promise(resolve => { release = resolve; });
  const entered = new Promise(resolve => { started = resolve; });
  const fixture = httpsRecoveryFixture(context, { get: async () => { started(); await gate; } });
  await fixture.plugin.onload();
  await fixture.plugin.prepareHttpsRecovery();
  const before = fixture.bytes();
  const recovery = fixture.plugin.runPairedAction('recover');
  await entered;
  fixture.owner.closed = true;
  release();
  assert.equal((await recovery).status, 'refused');
  assert.deepEqual(fixture.bytes(), before);
  assert.equal(fixture.plugin.getHttpsRecoveryEvidence().tuple_matches, 0);
  assert.equal((await fixture.journal().load()).slot.state, 'pending');
});

test('native fixture owns its default export for the Obsidian plugin loader', () => {
  const vm = require('node:vm');
  const source = fs.readFileSync(path.join(root, 'test/fixtures/paired-host-native-entry.js'), 'utf8');
  class NativeBase {}
  NativeBase.default = NativeBase;
  const initialExports = {};
  const moduleRecord = { exports: initialExports };
  const loadDependency = (specifier) => {
    if (specifier.startsWith('node:')) return require(specifier);
    if (specifier === '../../src/main') return NativeBase;
    if (specifier === 'obsidian') return { Modal: class {}, Notice: class {} };
    if (['../../src/paired-client', '../../src/paired-journal', '../../src/journal-store'].includes(specifier)) return {};
    throw new Error(`Unexpected fixture dependency: ${specifier}`);
  };
  new vm.Script(source, { filename: 'paired-host-native-entry.js' }).runInNewContext({
    module: moduleRecord, exports: initialExports, require: loadDependency,
  });
  const fixture = moduleRecord.exports;
  const selected = (moduleRecord.exports || initialExports).default || moduleRecord.exports;
  assert.equal(Object.hasOwn(fixture, 'default'), true);
  assert.equal(fixture.default, fixture);
  assert.equal(selected, fixture);
  assert.notEqual(selected, NativeBase);
  assert.equal(Object.getPrototypeOf(selected.prototype), NativeBase.prototype);
  assert.equal(NativeBase.default, NativeBase);
});

function resumeFixtureFunctions(timers = { setTimeout, clearTimeout }) {
  const vm = require('node:vm');
  class NativeBase {}
  NativeBase.default = NativeBase;
  const context = vm.createContext({
    Buffer, module: { exports: {} }, ...timers,
    require: specifier => {
      if (specifier.startsWith('node:')) return require(specifier);
      if (specifier === 'obsidian') return { Modal: class {}, Notice: class {} };
      if (specifier === '../../src/main') return NativeBase;
      if (['../../src/paired-client', '../../src/paired-journal', '../../src/journal-store'].includes(specifier)) {
        return require(path.join(root, 'src', path.basename(specifier)));
      }
      throw new Error(`Unexpected fixture dependency: ${specifier}`);
    },
  });
  new vm.Script(fs.readFileSync(path.join(root, 'test/fixtures/paired-host-native-entry.js'), 'utf8'))
    .runInContext(context);
  return new vm.Script('({ journalFactory, readResumePending, requireResumeRejection, createWorkspacePopout, closeWorkspacePopout, SITE, ACTOR, INTENT })')
    .runInContext(context);
}

function workspacePopoutFixture() {
  const { EventEmitter } = require('node:events');
  const events = new EventEmitter();
  const native = new EventEmitter();
  const owner = { open() { assert.fail('Raw popup fallback'); } };
  const manager = {
    async request(key, options, callback) {
      await Promise.resolve();
      return callback({ name: key, mode: options.mode });
    },
  };
  owner.navigator = { locks: manager };
  owner.AbortController = AbortController;
  const witness = { owner, manager, key: 'notepress-paired:' + 'a'.repeat(64) };
  const win = { closed: false };
  const doc = { defaultView: win };
  win.window = win;
  win.document = doc;
  const container = { win, doc };
  const mainContainer = { win: owner };
  const existing = { getContainer: () => mainContainer };
  const leaves = [existing];
  const counters = { created: 0, detached: 0 };
  const leaf = {
    getContainer: () => container,
    getViewState: () => ({ type: 'empty' }),
    detach() {
      counters.detached++;
      leaves.splice(leaves.indexOf(leaf), 1);
      events.emit('window-close', container, win);
      native.emit('closed');
    },
  };
  const workspace = {
    on(name, callback) { events.on(name, callback); return { name, callback }; },
    offref(reference) { events.off(reference.name, reference.callback); },
    iterateAllLeaves(callback) { leaves.forEach(callback); },
    getLeaf(mode) {
      assert.equal(this, workspace);
      assert.equal(mode, 'window');
      counters.created++;
      events.emit('window-open', container, win);
      leaves.push(leaf);
      return leaf;
    },
  };
  Object.defineProperty(workspace, 'activeLeaf', { get() { assert.fail('Active leaf must not select cleanup'); } });
  return { workspace, owner, win, doc, container, leaf, leaves, existing, events, native, counters, witness };
}

function workspaceReleaseFixture() {
  const fixture = workspacePopoutFixture();
  const { createWorkspacePopout } = resumeFixtureFunctions();
  const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
  owned.open();
  fixture.leaf.detach = () => { fixture.counters.detached++; };
  const calls = { requests: 0, aborts: 0, callbacks: 0, released: false };
  let grant;
  let release;
  let rejectRequest;
  const manager = {
    request(key, options, callback) {
      assert.equal(this, manager);
      assert.equal(key, 'notepress-paired:' + 'a'.repeat(64));
      assert.equal(options.mode, 'exclusive');
      assert.equal(Object.hasOwn(options, 'ifAvailable'), false);
      assert.equal(Object.hasOwn(options, 'steal'), false);
      assert.equal(options.signal instanceof AbortSignal, true);
      calls.requests++;
      return new Promise((resolve, reject) => {
        rejectRequest = reject;
        options.signal.addEventListener('abort', () => {
          calls.aborts++;
          if (calls.callbacks === 0) reject(new Error('synthetic pending cancellation'));
        }, { once: true });
        grant = (lock = { name: key, mode: 'exclusive' }) => {
          calls.callbacks++;
          try {
            assert.equal(callback(lock), undefined);
            release = () => { calls.released = true; resolve(); };
          } catch (error) { reject(error); }
        };
      });
    },
  };
  fixture.owner.navigator = { locks: manager };
  fixture.owner.AbortController = AbortController;
  const witness = { owner: fixture.owner, manager, key: 'notepress-paired:' + 'a'.repeat(64) };
  return { ...fixture, owned, witness, calls, grant: lock => grant(lock), release: () => release(),
    reject: () => rejectRequest(new Error('synthetic transport rejection')) };
}

test('native release witness requires a queued grant and its own release after both close events', async context => {
  const { closeWorkspacePopout } = resumeFixtureFunctions();
  const fixture = workspaceReleaseFixture();
  let verified = 0;
  const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async check => {
    check();
    assert.equal(fixture.calls.released, true);
    assert.equal(fixture.witness.state.released, true);
    verified++;
    return 'verified';
  }, fixture.witness);
  pending.catch(() => {});
  context.after(() => fixture.owned.dispose());
  fixture.native.emit('closed');
  fixture.events.emit('window-close', fixture.container, fixture.win);
  await Promise.resolve();
  assert.equal(fixture.calls.requests, 1);
  assert.equal(fixture.witness.state.requested, true);
  assert.equal(fixture.witness.state.pending, true);
  assert.equal(fixture.witness.state.granted, false);
  assert.equal(fixture.witness.state.released, false);
  assert.equal(verified, 0);
  fixture.grant();
  await Promise.resolve();
  assert.equal(fixture.witness.state.pending, false);
  assert.equal(fixture.witness.state.callbacks, 1);
  assert.equal(fixture.witness.state.granted, true);
  assert.equal(fixture.witness.state.released, false);
  assert.equal(verified, 0);
  fixture.release();
  assert.equal(await pending, 'verified');
  assert.equal(verified, 1);
  assert.equal(fixture.calls.aborts, 0);
  assert.equal(fixture.calls.requests, 1);
  assert.equal(fixture.counters.detached, 1);
  fixture.owned.dispose();
});

test('native release witness accepts every ordering of release native and workspace completion without early verification', async () => {
  const { closeWorkspacePopout } = resumeFixtureFunctions();
  for (const order of [
    ['release', 'native', 'workspace'], ['release', 'workspace', 'native'],
    ['native', 'release', 'workspace'], ['native', 'workspace', 'release'],
    ['workspace', 'release', 'native'], ['workspace', 'native', 'release'],
  ]) {
    const fixture = workspaceReleaseFixture();
    let verified = 0;
    const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async () => {
      verified++;
      return 'verified';
    }, fixture.witness);
    for (const [index, event] of order.entries()) {
      if (event === 'release') { fixture.grant(); fixture.release(); }
      if (event === 'native') fixture.native.emit('closed');
      if (event === 'workspace') fixture.events.emit('window-close', fixture.container, fixture.win);
      await Promise.resolve();
      if (index < 2) assert.equal(verified, 0, order.join(','));
    }
    assert.equal(await pending, 'verified');
    assert.equal(verified, 1);
    assert.equal(fixture.calls.requests, 1);
    assert.equal(fixture.calls.callbacks, 1);
    assert.equal(fixture.calls.aborts, 0);
    fixture.owned.dispose();
  }
});

test('native release witness times out once cancels only its pending signal and rejects a late grant', async () => {
  let expire;
  let cleared = 0;
  const { closeWorkspacePopout } = resumeFixtureFunctions({
    setTimeout(callback, milliseconds) {
      assert.equal(milliseconds, 30000);
      assert.equal(expire, undefined);
      expire = callback;
      return 96;
    },
    clearTimeout(timer) { assert.equal(timer, 96); cleared++; },
  });
  const fixture = workspaceReleaseFixture();
  let verified = 0;
  const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async () => {
    verified++;
  }, fixture.witness);
  fixture.native.emit('closed');
  fixture.events.emit('window-close', fixture.container, fixture.win);
  expire();
  await assert.rejects(pending, { code: 'NP96_CHILD_CLOSE_TIMEOUT' });
  assert.equal(fixture.calls.aborts, 1);
  assert.equal(fixture.witness.state.cancel_requested, true);
  assert.equal(fixture.witness.state.released, false);
  fixture.grant();
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(verified, 0);
  assert.equal(fixture.calls.requests, 1);
  assert.equal(fixture.counters.detached, 1);
  assert.equal(fixture.win.closed, false);
  assert.equal(cleared, 1);
  assert.equal(fixture.native.listenerCount('closed'), 0);
  fixture.owned.dispose();
});

test('native release witness disposal after both close events cancels pending observation without a second detach', async () => {
  const { closeWorkspacePopout } = resumeFixtureFunctions();
  const fixture = workspaceReleaseFixture();
  let verified = 0;
  const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async () => {
    verified++;
  }, fixture.witness);
  fixture.native.emit('closed');
  fixture.events.emit('window-close', fixture.container, fixture.win);
  fixture.owned.dispose();
  await assert.rejects(pending, { code: 'NP96_WORKSPACE_DISPOSED' });
  assert.equal(fixture.calls.aborts, 1);
  assert.equal(fixture.calls.requests, 1);
  assert.equal(fixture.counters.detached, 1);
  assert.equal(verified, 0);
  assert.equal(fixture.native.listenerCount('closed'), 0);
  assert.equal(fixture.events.listenerCount('window-close'), 0);
});

test('native release witness never aborts a granted lock and cannot advance after its deadline', async () => {
  let expire;
  const { closeWorkspacePopout } = resumeFixtureFunctions({
    setTimeout(callback, milliseconds) { assert.equal(milliseconds, 30000); expire = callback; return 96; },
    clearTimeout(timer) { assert.equal(timer, 96); },
  });
  const fixture = workspaceReleaseFixture();
  let verified = 0;
  const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async () => {
    verified++;
  }, fixture.witness);
  fixture.native.emit('closed');
  fixture.events.emit('window-close', fixture.container, fixture.win);
  fixture.grant();
  expire();
  await assert.rejects(pending, { code: 'NP96_CHILD_CLOSE_TIMEOUT' });
  fixture.release();
  await new Promise(resolve => setImmediate(resolve));
  assert.equal(fixture.calls.aborts, 0);
  assert.equal(fixture.witness.state.cancel_requested, false);
  assert.equal(fixture.witness.state.released, false);
  assert.equal(fixture.witness.state.rejected, true);
  assert.equal(verified, 0);
  fixture.owned.dispose();
});

test('native release witness rejects an elapsed deadline even before its timer callback runs', async () => {
  let clock = 1000;
  let timers = 0;
  const { closeWorkspacePopout } = resumeFixtureFunctions({
    Date: { now: () => clock },
    setTimeout(callback, milliseconds) { assert.equal(milliseconds, 30000); timers++; return 96; },
    clearTimeout(timer) { assert.equal(timer, 96); },
  });
  const fixture = workspaceReleaseFixture();
  let verified = 0;
  const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async () => {
    verified++;
  }, fixture.witness);
  fixture.native.emit('closed');
  fixture.events.emit('window-close', fixture.container, fixture.win);
  clock = 31000;
  fixture.grant();
  await assert.rejects(pending, { code: 'NP96_WITNESS_RELEASE_FAILED' });
  assert.equal(fixture.witness.state.granted, true);
  assert.equal(fixture.witness.state.released, false);
  assert.equal(fixture.calls.aborts, 0);
  assert.equal(verified, 0);
  assert.equal(timers, 1);
  fixture.owned.dispose();
});

test('native release witness rejects an early synchronous grant or resolution without any grant', async () => {
  const { closeWorkspacePopout } = resumeFixtureFunctions();
  for (const failure of ['early', 'missing']) {
    const fixture = workspaceReleaseFixture();
    const manager = {
      async request(key, options, callback) {
        if (failure === 'early') return callback({ name: key, mode: options.mode });
      },
    };
    fixture.witness.manager = manager;
    fixture.owner.navigator.locks = manager;
    let verified = 0;
    const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {}, async () => {
      verified++;
    }, fixture.witness);
    fixture.native.emit('closed');
    fixture.events.emit('window-close', fixture.container, fixture.win);
    await assert.rejects(pending, { code: 'NP96_WITNESS_RELEASE_FAILED' });
    assert.equal(fixture.witness.state.callbacks, failure === 'early' ? 1 : 0);
    assert.equal(fixture.witness.state.released, false);
    assert.equal(verified, 0);
    assert.equal(fixture.calls.aborts, 0);
    fixture.owned.dispose();
  }
});

test('native release witness refuses null rejection stale and mismatched manager without success', async () => {
  const { closeWorkspacePopout } = resumeFixtureFunctions();
  for (const failure of ['null', 'rejection', 'stale', 'manager']) {
    const fixture = workspaceReleaseFixture();
    let current = true;
    let verified = 0;
    if (failure === 'manager') fixture.owner.navigator.locks = {};
    const pending = closeWorkspacePopout(fixture.owned, fixture.native, () => {
      assert.equal(current, true);
    }, async () => { verified++; }, fixture.witness);
    if (failure !== 'manager') {
      fixture.native.emit('closed');
      fixture.events.emit('window-close', fixture.container, fixture.win);
      if (failure === 'rejection') fixture.reject();
      else {
        if (failure === 'stale') current = false;
        fixture.grant(failure === 'null' ? null : undefined);
      }
    }
    await assert.rejects(pending, {
      code: failure === 'manager' ? 'NP96_WITNESS_IDENTITY' : 'NP96_WITNESS_RELEASE_FAILED',
    });
    assert.equal(verified, 0);
    assert.equal(fixture.calls.requests, failure === 'manager' ? 0 : 1);
    assert.equal(fixture.counters.detached, failure === 'manager' ? 0 : 1);
    assert.equal(fixture.native.listenerCount('closed'), 0);
    fixture.owned.dispose();
  }
});

test('native workspace creates and binds its returned empty leaf despite an early open event and detaches only that leaf', () => {
  const fixture = workspacePopoutFixture();
  const { createWorkspacePopout } = resumeFixtureFunctions();
  const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
  assert.equal(fixture.events.listenerCount('window-open'), 1);
  assert.equal(fixture.events.listenerCount('window-close'), 1);
  assert.equal(owned.open(), fixture.win);
  assert.equal(owned.state.leaf, fixture.leaf);
  assert.equal(owned.state.container, fixture.container);
  assert.equal(owned.state.doc, fixture.doc);
  assert.equal(owned.state.bound, true);
  assert.equal(fixture.counters.created, 1);
  assert.equal(owned.close(), true);
  assert.equal(owned.state.closeEvents, 1);
  assert.equal(owned.close(), false);
  assert.equal(fixture.counters.detached, 1);
  assert.deepEqual(fixture.leaves, [fixture.existing]);
  owned.dispose();
  owned.dispose();
  assert.equal(fixture.events.listenerCount('window-open'), 0);
  assert.equal(fixture.events.listenerCount('window-close'), 0);
});

test('native workspace rejects missing APIs existing leaves wrong window events and changed ownership without cleanup fallback', () => {
  const { createWorkspacePopout } = resumeFixtureFunctions();
  assert.throws(() => createWorkspacePopout({}, {}), { code: 'NP96_WORKSPACE_API' });
  for (const alteration of ['existing', 'existing-window', 'owner', 'wrong-event', 'document', 'additional-leaf', 'content']) {
    const fixture = workspacePopoutFixture();
    if (alteration === 'existing') fixture.workspace.getLeaf = () => fixture.existing;
    if (alteration === 'existing-window') fixture.leaves.push({ getContainer: () => fixture.container });
    if (alteration === 'owner') fixture.container.win = fixture.owner;
    if (alteration === 'wrong-event') {
      fixture.workspace.getLeaf = () => {
        fixture.events.emit('window-open', fixture.container, {});
        fixture.leaves.push(fixture.leaf);
        return fixture.leaf;
      };
    }
    const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
    if (['existing', 'existing-window', 'owner', 'wrong-event'].includes(alteration)) {
      assert.throws(() => owned.open(), error => /^NP96_WORKSPACE_/u.test(error.code));
      assert.equal(owned.close(), false);
    } else {
      owned.open();
      if (alteration === 'document') fixture.win.document = {};
      if (alteration === 'additional-leaf') fixture.leaves.push({ getContainer: () => fixture.container });
      if (alteration === 'content') fixture.leaf.getViewState = () => ({ type: 'markdown' });
      assert.throws(() => owned.close(), error => /^NP96_WORKSPACE_/u.test(error.code));
    }
    assert.equal(fixture.counters.detached, 0);
    assert.equal(owned.state.closeRequested, false);
    owned.dispose();
    assert.equal(fixture.events.listenerCount('window-open'), 0);
    assert.equal(fixture.events.listenerCount('window-close'), 0);
  }
});

test('native workspace close waits for its exact workspace and native events in either order and verifies within the same deadline', async () => {
  const { createWorkspacePopout, closeWorkspacePopout } = resumeFixtureFunctions();
  for (const first of ['native', 'workspace']) {
    const fixture = workspacePopoutFixture();
    const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
    owned.open();
    fixture.leaf.detach = () => { fixture.counters.detached++; };
    let verified = 0;
    const pending = closeWorkspacePopout(owned, fixture.native, () => {}, async check => {
      check();
      verified++;
      return 'verified';
    }, fixture.witness);
    fixture.events.emit('window-close', {}, fixture.win);
    assert.equal(owned.state.closeEvents, 0);
    if (first === 'native') fixture.native.emit('closed');
    else fixture.events.emit('window-close', fixture.container, fixture.win);
    await Promise.resolve();
    assert.equal(verified, 0);
    if (first === 'native') fixture.events.emit('window-close', fixture.container, fixture.win);
    else fixture.native.emit('closed');
    assert.equal(await pending, 'verified');
    assert.equal(verified, 1);
    assert.equal(fixture.counters.detached, 1);
    assert.equal(fixture.native.listenerCount('closed'), 0);
    owned.dispose();
  }
});

test('native workspace refuses an already closed leaf and cancels only its listeners when disposed during close', async () => {
  const { createWorkspacePopout, closeWorkspacePopout } = resumeFixtureFunctions();
  const closed = workspacePopoutFixture();
  const alreadyClosed = createWorkspacePopout(closed.workspace, closed.owner);
  alreadyClosed.open();
  closed.events.emit('window-close', closed.container, closed.win);
  assert.equal(alreadyClosed.close(), false);
  await assert.rejects(closeWorkspacePopout(alreadyClosed, closed.native, () => {}),
    { code: 'NP96_WORKSPACE_IDENTITY' });
  assert.equal(closed.counters.detached, 0);
  alreadyClosed.dispose();
  const fixture = workspacePopoutFixture();
  const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
  owned.open();
  fixture.leaf.detach = () => { fixture.counters.detached++; };
  const pending = closeWorkspacePopout(owned, fixture.native, () => {}, undefined, fixture.witness);
  owned.dispose();
  await assert.rejects(pending, { code: 'NP96_WORKSPACE_DISPOSED' });
  assert.equal(owned.close(), false);
  assert.equal(fixture.counters.detached, 1);
  assert.equal(fixture.native.listenerCount('closed'), 0);
  assert.equal(fixture.events.listenerCount('window-open'), 0);
  assert.equal(fixture.events.listenerCount('window-close'), 0);
});

test('native workspace uses one 30 second deadline and does not verify on a missing workspace event', async () => {
  let expire;
  let cleared = 0;
  const { createWorkspacePopout, closeWorkspacePopout } = resumeFixtureFunctions({
    setTimeout(callback, milliseconds) {
      assert.equal(milliseconds, 30000);
      assert.equal(expire, undefined);
      expire = callback;
      return 96;
    },
    clearTimeout(timer) { assert.equal(timer, 96); cleared++; },
  });
  const fixture = workspacePopoutFixture();
  const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
  owned.open();
  fixture.leaf.detach = () => { fixture.counters.detached++; };
  let verified = 0;
  const pending = closeWorkspacePopout(owned, fixture.native, () => {}, async () => { verified++; }, fixture.witness);
  fixture.native.emit('closed');
  expire();
  await assert.rejects(pending, { code: 'NP96_CHILD_CLOSE_TIMEOUT' });
  fixture.events.emit('window-close', fixture.container, fixture.win);
  assert.equal(verified, 0);
  assert.equal(cleared, 1);
  assert.equal(fixture.counters.detached, 1);
  assert.equal(fixture.native.listenerCount('closed'), 0);
  owned.dispose();
});

test('native workspace deadline also bounds verification and rejects its late continuation', async () => {
  let expire;
  let cleared = 0;
  const { createWorkspacePopout, closeWorkspacePopout } = resumeFixtureFunctions({
    setTimeout(callback, milliseconds) {
      assert.equal(milliseconds, 30000);
      assert.equal(expire, undefined);
      expire = callback;
      return 96;
    },
    clearTimeout(timer) { assert.equal(timer, 96); cleared++; },
  });
  const fixture = workspacePopoutFixture();
  const owned = createWorkspacePopout(fixture.workspace, fixture.owner);
  owned.open();
  let ready;
  let release;
  const started = new Promise(resolve => { ready = resolve; });
  const gate = new Promise(resolve => { release = resolve; });
  let advanced = 0;
  const pending = closeWorkspacePopout(owned, fixture.native, () => {}, async check => {
    ready();
    await gate;
    check();
    advanced++;
  }, fixture.witness);
  await started;
  expire();
  await assert.rejects(pending, { code: 'NP96_CHILD_CLOSE_TIMEOUT' });
  release();
  await Promise.resolve();
  assert.equal(advanced, 0);
  assert.equal(cleared, 1);
  assert.equal(fixture.counters.detached, 1);
  assert.equal(fixture.native.listenerCount('closed'), 0);
  owned.dispose();
});

async function resumeTemporaryJournal(context) {
  const fixture = resumeFixtureFunctions();
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'notepress-resume-'));
  context.after(() => fs.rmSync(directory, { recursive: true, force: true }));
  const counters = { probes: 0, original_gets: 0, requests: 0, native_callbacks: 0,
    null_callbacks: 0, lease_callbacks: 0 };
  const locks = {
    request(key, options, callback) {
      assert.equal(this, locks);
      assert.equal(options.ifAvailable, true);
      counters.requests++;
      counters.native_callbacks++;
      return callback({ name: key });
    },
  };
  const client = {
    async probe() { counters.probes++; return { site: { id: fixture.SITE }, ownerID: fixture.ACTOR }; },
    async getOperation() { counters.original_gets++; throw new Error('Unexpected recovery GET'); },
  };
  const options = { directory, site: fixture.SITE, actor: fixture.ACTOR, locks, client };
  const { createPairedJournal } = require('../src/paired-journal');
  await createPairedJournal(options).withLock(lease =>
    lease.reserve(JSON.parse(JSON.stringify(fixture.INTENT))));
  counters.requests = 0;
  counters.native_callbacks = 0;
  const filename = path.join(directory, fs.readdirSync(directory)[0]);
  const bytes = fs.readFileSync(filename);
  assert.equal(bytes.length, 534);
  assert.equal(crypto.createHash('sha256').update(bytes).digest('hex'),
    '693f1a8d39f835ddafb9a0b32b2228737b8ef7542535fc29504d8ab4321a19a1');
  return { fixture, directory, counters, options, filename, bytes };
}

test('native fixture resumes exact pending through failed binding and a read lease without GET or journal changes', async context => {
  const { fixture, directory, counters, options, filename, bytes } = await resumeTemporaryJournal(context);
  const capture = { phase: 'selected', resumeRequested: true, initialGuardRejected: false, leaseCallbacks: 0 };
  const owner = { closed: false, navigator: { locks: options.locks },
    location: { href: 'app://obsidian.md/index.html' } };
  owner.window = owner;
  owner.document = { defaultView: owner };
  const { createPairedHostRuntime } = require('../src/paired-host-runtime');
  const runtime = createPairedHostRuntime({
    ownerWindow: owner, isOwnerCurrent: current => current === owner,
    getSettings: () => ({ siteUrl: 'https://notepress-96.invalid',
      username: 'SIMULATED-actor', secretRef: 'simulated-notepress-96' }),
    getSecret: async () => 'SIMULATED-NOT-A-CREDENTIAL',
    getDirectory: async () => directory, createClient: () => options.client,
    createJournal: guarded => {
      capture.options = guarded;
      return fixture.journalFactory(guarded, capture);
    },
  });
  context.after(() => runtime.dispose());
  const before = { ...counters };
  const result = await runtime.recover();
  fixture.requireResumeRejection(result, capture.initialGuardRejected, before, counters);
  assert.equal(result.status, 'unresolved');
  assert.equal(capture.initialGuardRejected, true);
  assert.equal(counters.requests, 0);
  assert.equal(capture.leaseCallbacks, 0);
  assert.equal(counters.original_gets, 0);
  const snapshot = await fixture.readResumePending(capture.options, () => {});
  await fixture.journalFactory(capture.options, capture).withLock(async lease => {
    const pending = await fixture.readResumePending(capture.options, () => {}, lease);
    assert.equal(pending.record.generation, 1);
    assert.equal(pending.record.slot.state, 'pending');
    assert.deepEqual(pending.bytes, snapshot.bytes);
  });
  assert.deepEqual(fs.readFileSync(filename), bytes);
  assert.equal(counters.requests, 1);
  assert.equal(capture.leaseCallbacks, 1);
  assert.equal(counters.probes, 1);
  assert.equal(counters.original_gets, 0);
  runtime.invalidate();
  await assert.rejects(fixture.journalFactory(capture.options, capture).withLock(() => {
    assert.fail('Expired binding entered its lease');
  }), { code: 'PAIRED_HOST_STALE' });
  assert.equal(counters.requests, 1);
  assert.deepEqual(fs.readFileSync(filename), bytes);
});

test('native fixture refuses resume without the guard witness or with unexpected binding activity', async context => {
  const { fixture, counters, options, filename, bytes } = await resumeTemporaryJournal(context);
  const before = { ...counters };
  const after = { ...before, probes: 1 };
  let entered = 0;
  for (const [witnessed, observed] of [
    [false, after], [true, { ...after, original_gets: 1 }],
    [true, { ...after, requests: 1 }], [true, { ...after, lease_callbacks: 1 }],
  ]) {
    await assert.rejects(async () => {
      fixture.requireResumeRejection({ status: 'unresolved' }, witnessed, before, observed);
      await fixture.journalFactory(options, { phase: 'selected', leaseCallbacks: 0 })
        .withLock(() => { entered++; });
    }, { code: 'NP96_RESUME_BIND_REJECT' });
  }
  assert.equal(entered, 0);
  assert.equal(counters.requests, 0);
  assert.equal(counters.original_gets, 0);
  assert.deepEqual(fs.readFileSync(filename), bytes);
});

test('native fixture refuses changed pending bytes and a different read-lease record', async context => {
  const { fixture, options, filename, bytes, counters } = await resumeTemporaryJournal(context);
  fs.writeFileSync(filename, Buffer.concat([bytes, Buffer.from(' ')]));
  let loaded = 0;
  await assert.rejects(fixture.readResumePending(options, () => {}, {
    load: async () => { loaded++; return JSON.parse(bytes); },
  }), { code: 'NP96_RESUME_HASH' });
  assert.equal(loaded, 0);
  fs.writeFileSync(filename, bytes);
  await assert.rejects(fixture.readResumePending(options, () => {}, {
    load: async () => ({ ...JSON.parse(bytes), generation: 2 }),
  }), { code: 'NP96_RESUME_RECORD' });
  assert.equal(counters.requests, 0);
  assert.equal(counters.original_gets, 0);
  assert.deepEqual(fs.readFileSync(filename), bytes);
});

test('root plugin packaging inputs retain LF checkout attributes on every platform', () => {
  const { execFileSync } = require('node:child_process');
  const files = ['manifest.json', 'styles.css', 'package.json', 'package-lock.json', 'build.mjs', 'src/main.js', 'test/build.test.js'];
  const output = execFileSync('git', ['check-attr', 'eol', '--', ...files], { cwd: root, encoding: 'utf8' });
  assert.deepEqual(output.trim().split(/\r?\n/), files.map(name => `${name}: eol: lf`));
});

function crc32(bytes) {
  let crc = 0xffffffff;
  for (const byte of bytes) {
    crc ^= byte;
    for (let bit = 0; bit < 8; bit += 1) crc = (crc >>> 1) ^ ((crc & 1) ? 0xedb88320 : 0);
  }
  return (crc ^ 0xffffffff) >>> 0;
}

function readStoredZip(filename) {
  const archive = fs.readFileSync(filename);
  const eocd = archive.lastIndexOf(Buffer.from([0x50, 0x4b, 0x05, 0x06]));
  assert.notEqual(eocd, -1, 'ZIP end-of-central-directory record exists');
  const count = archive.readUInt16LE(eocd + 10);
  const centralOffset = archive.readUInt32LE(eocd + 16);
  const files = new Map();
  let cursor = centralOffset;
  for (let index = 0; index < count; index += 1) {
    assert.equal(archive.readUInt32LE(cursor), 0x02014b50, 'central directory signature');
    const crc = archive.readUInt32LE(cursor + 16);
    const compressedSize = archive.readUInt32LE(cursor + 20);
    const uncompressedSize = archive.readUInt32LE(cursor + 24);
    const nameLength = archive.readUInt16LE(cursor + 28);
    const extraLength = archive.readUInt16LE(cursor + 30);
    const commentLength = archive.readUInt16LE(cursor + 32);
    const localOffset = archive.readUInt32LE(cursor + 42);
    const name = archive.toString('utf8', cursor + 46, cursor + 46 + nameLength);
    assert.equal(archive.readUInt32LE(localOffset), 0x04034b50, 'local file header signature');
    const localNameLength = archive.readUInt16LE(localOffset + 26);
    const localExtraLength = archive.readUInt16LE(localOffset + 28);
    const dataOffset = localOffset + 30 + localNameLength + localExtraLength;
    assert.equal(compressedSize, uncompressedSize, 'ZIP entries use deterministic STORE compression');
    const bytes = archive.subarray(dataOffset, dataOffset + compressedSize);
    assert.equal(crc32(bytes), crc, `${name} CRC-32`);
    files.set(name, Buffer.from(bytes));
    cursor += 46 + nameLength + extraLength + commentLength;
  }
  return files;
}

function sha256(bytes) {
  return crypto.createHash('sha256').update(bytes).digest('hex');
}

test('plugin metadata, npm lock and Obsidian version compatibility stay synchronized', () => {
  const packageJson = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'));
  const packageLock = JSON.parse(fs.readFileSync(path.join(root, 'package-lock.json'), 'utf8'));
  const manifest = JSON.parse(fs.readFileSync(path.join(root, 'manifest.json'), 'utf8'));
  const versions = JSON.parse(fs.readFileSync(path.join(root, 'versions.json'), 'utf8'));

  assert.equal(packageJson.name, 'obsidian-notepress');
  assert.equal(packageJson.version, '0.3.5');
  assert.equal(packageLock.name, packageJson.name);
  assert.equal(packageLock.packages[''].name, packageJson.name);
  assert.equal(manifest.id, 'notepress');
  assert.equal(manifest.name, 'NotePress');
  assert.equal(manifest.version, packageJson.version);
  assert.equal(manifest.minAppVersion, '1.11.4');
  assert.equal(manifest.isDesktopOnly, true);
  assert.deepEqual(versions, { '0.2.0': '1.11.4', '0.3.0': '1.11.4', '0.3.1': '1.11.4', '0.3.2': '1.11.4', '0.3.3': '1.11.4',
    '0.3.4': manifest.minAppVersion,
    '0.3.5': manifest.minAppVersion });
  assert.equal(DEFAULT_OUTPUT, path.join(root, 'dist', 'notepress'));
  assert.equal(path.basename(`${DEFAULT_OUTPUT}.zip`), 'notepress.zip');
  assert.deepEqual(packageLock.packages[''].dependencies, packageJson.dependencies);
  assert.deepEqual(packageLock.packages[''].devDependencies, packageJson.devDependencies);
  assert.equal(packageLock.packages['node_modules/esbuild'].version, '0.28.2');
  assert.equal(packageJson.scripts.build, 'node build.mjs');
});

test('normal paired host bundle includes recovery but excludes the separately built synthetic controls', async context => {
  const candidateID = process.env.NOTEPRESS_PAIRED_BUILD_ID;
  if (candidateID !== undefined) assert.match(candidateID, /^[a-z0-9][a-z0-9-]{0,95}$/u);
  const normal = path.join(distRoot, candidateID ? `${candidateID}-normal` : `.paired-normal-${process.pid}`);
  const synthetic = path.join(distRoot, candidateID ? `${candidateID}-native` : `.paired-native-${process.pid}`);
  if (candidateID) {
    for (const output of [normal, synthetic]) {
      assert.equal(fs.existsSync(output), false, 'candidate output must be new');
      assert.equal(fs.existsSync(`${output}.zip`), false, 'candidate archive must be new');
    }
  }
  context.after(() => {
    if (candidateID) return;
    for (const output of [normal, synthetic]) {
      fs.rmSync(output, { recursive: true, force: true });
      fs.rmSync(`${output}.zip`, { force: true });
    }
  });
  await build({ outputDir: normal });
  await build({ entryFile: path.join(__dirname, 'fixtures', 'paired-host-native-entry.js'), outputDir: synthetic });
  const normalBytes = fs.readFileSync(path.join(normal, 'main.js'), 'utf8');
  const syntheticBytes = fs.readFileSync(path.join(synthetic, 'main.js'), 'utf8');
  for (const marker of ['recover-paired-operation', 'np-desktop-journal-v1', 'paired-controlled']) {
    assert.equal(normalBytes.includes(marker), true, marker);
    assert.equal(syntheticBytes.includes(marker), true, marker);
  }
  for (const marker of ['testonly-paired-host-panel', 'SIMULATED-completion-', 'TESTONLY/SIMULATED fixed network',
    '__notepress96RealmMarker', 'NP96_CHILD_EVIDENCE', 'NP96_ORIGINAL_TUPLE', 'SIMULATED-body-not-for-output']) {
    assert.equal(normalBytes.includes(marker), false, marker);
    assert.equal(syntheticBytes.includes(marker), true, marker);
  }
  assert.notEqual(sha256(normalBytes), sha256(syntheticBytes));
  for (const output of [normal, synthetic]) {
    const entries = readStoredZip(`${output}.zip`);
    assert.deepEqual([...entries.keys()].sort(), ['LICENSE', 'THIRD_PARTY_NOTICES.md', 'main.js', 'manifest.json', 'styles.css']);
    for (const [name, bytes] of entries) assert.deepEqual(bytes, fs.readFileSync(path.join(output, name)));
  }
  const source = fs.readFileSync(path.join(__dirname, 'fixtures', 'paired-host-native-entry.js'), 'utf8');
  const programs = [...source.matchAll(/child\.Function\('lockKey', 'ownerMarker', 'childMarker', `([\s\S]*?)`\)/gu)];
  assert.equal(programs.length, 1, 'one fixed B-realm program');
  const { Script } = require('node:vm');
  assert.doesNotThrow(() => new Script(`(function(lockKey, ownerMarker, childMarker) {${programs[0][1]}})`));
});

test('real build wrapper bundles a synthetic entry and creates a deterministic offline install ZIP', async (t) => {
  const fixture = path.join(__dirname, `.build-fixture-${process.pid}.mjs`);
  const outputDir = path.join(distRoot, `.build-fixture-${process.pid}`);
  const archivePath = `${outputDir}.zip`;
  t.after(() => {
    fs.rmSync(fixture, { force: true });
    fs.rmSync(outputDir, { recursive: true, force: true });
    fs.rmSync(archivePath, { force: true });
    try { fs.rmdirSync(distRoot); } catch (error) { if (error.code !== 'ENOENT' && error.code !== 'ENOTEMPTY') throw error; }
  });

  fs.writeFileSync(fixture, `import { katexCss } from '../src/preview-assets.js';\nexport const syntheticFixture = 'synthetic-build-entry';\nexport const bundledKatexCss = katexCss;\n`);
  const options = { entryFile: fixture, outputDir };
  const first = await build(options);

  assert.deepEqual(first.files.sort(), ['LICENSE', 'THIRD_PARTY_NOTICES.md', 'main.js', 'manifest.json', 'styles.css']);
  assert.equal(first.archivePath, archivePath);
  const bundle = fs.readFileSync(path.join(outputDir, 'main.js'), 'utf8');
  assert.match(bundle, /synthetic-build-entry/);
  assert.match(bundle, /data:font\/(?:woff2|woff|ttf);base64,/);
  assert.doesNotMatch(bundle, /url\(["']?https?:/i);
  assert.doesNotMatch(bundle, /url\(["']?fonts\//i);
  assert.deepEqual(JSON.parse(fs.readFileSync(path.join(outputDir, 'manifest.json'), 'utf8')),
    JSON.parse(fs.readFileSync(path.join(root, 'manifest.json'), 'utf8')));
  assert.equal(fs.readFileSync(path.join(outputDir, 'styles.css'), 'utf8'), fs.readFileSync(path.join(root, 'styles.css'), 'utf8'));

  const entries = readStoredZip(archivePath);
  assert.deepEqual([...entries.keys()].sort(), ['LICENSE', 'THIRD_PARTY_NOTICES.md', 'main.js', 'manifest.json', 'styles.css']);
  for (const name of entries.keys()) assert.deepEqual(entries.get(name), fs.readFileSync(path.join(outputDir, name)));
  const firstHash = sha256(fs.readFileSync(archivePath));
  const second = await build(options);
  assert.equal(second.archiveSha256, firstHash);
  assert.equal(sha256(fs.readFileSync(archivePath)), firstHash);
});

test('build rejects a missing entry before creating output', async (t) => {
  const outputDir = path.join(distRoot, `.missing-entry-${process.pid}`);
  t.after(() => {
    fs.rmSync(outputDir, { recursive: true, force: true });
    fs.rmSync(`${outputDir}.zip`, { force: true });
    try { fs.rmdirSync(distRoot); } catch (error) { if (error.code !== 'ENOENT' && error.code !== 'ENOTEMPTY') throw error; }
  });
  const missing = path.join(__dirname, `.missing-plugin-entry-${process.pid}.mjs`);
  await assert.rejects(build({ entryFile: missing, outputDir }), /entry_missing/);
  assert.equal(fs.existsSync(outputDir), false);
});

test('build refuses output outside its own dist directory without touching it', async (t) => {
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'wordpress-build-boundary-'));
  const sentinel = path.join(scratch, 'protected.txt');
  fs.writeFileSync(sentinel, 'protected bytes');
  t.after(() => fs.rmSync(scratch, { recursive: true, force: true }));
  await assert.rejects(build({ entryFile: path.join(__dirname, 'not-used.mjs'), outputDir: scratch }), /unsafe_output/);
  assert.equal(fs.readFileSync(sentinel, 'utf8'), 'protected bytes');
});

test('build rejects a linked output directory before following it', async (t) => {
  const scratch = fs.mkdtempSync(path.join(os.tmpdir(), 'wordpress-linked-output-'));
  const target = path.join(scratch, 'target');
  const link = path.join(distRoot, `.linked-output-${process.pid}`);
  fs.mkdirSync(target);
  const sentinel = path.join(target, 'protected.txt');
  fs.writeFileSync(sentinel, 'junction target intact');
  try {
    fs.mkdirSync(distRoot, { recursive: true });
    fs.symlinkSync(target, link, process.platform === 'win32' ? 'junction' : 'dir');
  } catch (error) {
    fs.rmSync(scratch, { recursive: true, force: true });
    if (error.code === 'EPERM' || error.code === 'EACCES' || error.code === 'ENOTSUP') return t.skip(`directory link unavailable: ${error.code}`);
    throw error;
  }
  t.after(() => {
    fs.rmSync(link, { recursive: true, force: true });
    fs.rmSync(scratch, { recursive: true, force: true });
    try { fs.rmdirSync(distRoot); } catch (error) { if (error.code !== 'ENOENT' && error.code !== 'ENOTEMPTY') throw error; }
  });
  await assert.rejects(build({ entryFile: path.join(__dirname, 'not-used.mjs'), outputDir: link }), /unsafe_output/);
  assert.equal(fs.readFileSync(sentinel, 'utf8'), 'junction target intact');
});

test('build rejects a hard-linked existing output file before truncating its peer', async (t) => {
  const scratch = path.join(distRoot, `.hardlink-scratch-${process.pid}`);
  const outputDir = path.join(distRoot, `.hardlink-output-${process.pid}`);
  const sentinel = path.join(scratch, 'protected.js');
  fs.mkdirSync(scratch, { recursive: true });
  fs.writeFileSync(sentinel, 'protected hard-link peer');
  try {
    fs.mkdirSync(outputDir, { recursive: true });
    fs.linkSync(sentinel, path.join(outputDir, 'main.js'));
  } catch (error) {
    fs.rmSync(outputDir, { recursive: true, force: true });
    fs.rmSync(scratch, { recursive: true, force: true });
    try { fs.rmdirSync(distRoot); } catch { /* another test may own it */ }
    if (error.code === 'EPERM' || error.code === 'EACCES' || error.code === 'ENOTSUP') return t.skip(`hard link unavailable: ${error.code}`);
    throw error;
  }
  t.after(() => {
    fs.rmSync(outputDir, { recursive: true, force: true });
    fs.rmSync(scratch, { recursive: true, force: true });
    try { fs.rmdirSync(distRoot); } catch (error) { if (error.code !== 'ENOENT' && error.code !== 'ENOTEMPTY') throw error; }
  });
  await assert.rejects(build({ entryFile: path.join(__dirname, 'not-used.mjs'), outputDir }), /unsafe_existing_output_file/);
  assert.equal(fs.readFileSync(sentinel, 'utf8'), 'protected hard-link peer');
});
