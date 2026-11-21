'use strict';

const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const { journalFiles } = require('./journal-store');

const HASH = /^[a-f0-9]{64}$/u;
const SITE = /^np-home-sha256:[a-f0-9]{64}$/u;
const OPERATION = /^[A-Za-z0-9._:-]{1,64}$/u;
const RESULTS = {
  'adopt-work': 'np-work-result-v1', 'save-work': 'np-work-result-v1',
  'reconcile-work': 'np-reconciliation-result-v1', 'release-work': 'np-owner-result-v1',
  'publish-work': 'np-qualified-publication-result-v1', 'create-draft': 'np-draft-result-v1',
  'upload-image': 'np-media-upload-result-v1',
};

function requireState(condition, code = 'PAIRED_JOURNAL_INVALID') {
  if (condition) return;
  const error = new Error(code);
  error.name = 'PairedJournalError';
  error.code = code;
  throw error;
}

function exact(value, fields) {
  return value !== null && typeof value === 'object' && Object.getPrototypeOf(value) === Object.prototype &&
    JSON.stringify(Object.keys(value).sort()) === JSON.stringify([...fields].sort());
}

function positive(value) {
  return Number.isSafeInteger(value) && value > 0;
}

function hash(value) {
  return crypto.createHash('sha256').update(value).digest('hex');
}

function pairedJournalDigest(value) {
  return hash(JSON.stringify(value));
}

function intentValid(value) {
  return exact(value, ['action', 'post', 'operation_id', 'request_hash', 'note_id', 'local_representation_hash']) &&
    typeof value.action === 'string' && Object.hasOwn(RESULTS, value.action) && OPERATION.test(value.operation_id) &&
    typeof value.operation_id === 'string' &&
    [value.request_hash, value.note_id, value.local_representation_hash].every(entry =>
      typeof entry === 'string' && HASH.test(entry)) &&
    (value.action === 'create-draft' ? value.post === 0 : positive(value.post));
}

function createPairedJournal({ directory, site, actor, locks, client } = {}) {
  requireState(typeof directory === 'string' && path.isAbsolute(directory) &&
    typeof site === 'string' && SITE.test(site) && positive(actor));
  const absoluteDirectory = path.resolve(directory);
  const filePath = path.join(absoluteDirectory, `paired-journal-${hash(JSON.stringify([site, actor]))}.json`);
  const empty = () => ({ schema: 'np-desktop-journal-v1', site, actor, generation: 0, slot: null });

  function valid(record) {
    if (!exact(record, ['schema', 'site', 'actor', 'generation', 'slot']) ||
        record.schema !== 'np-desktop-journal-v1' || record.site !== site || record.actor !== actor ||
        !Number.isSafeInteger(record.generation) || record.generation < 0) return false;
    const slot = record.slot;
    if (slot === null) return true;
    if (!exact(slot, ['state', 'intent', 'receipt']) || !intentValid(slot.intent)) return false;
    if (slot.state === 'pending') return slot.receipt === null;
    if (slot.state !== 'confirmed' ||
        !exact(slot.receipt, ['schema', 'post', 'outcome', 'result_hash']) ||
        typeof slot.receipt.result_hash !== 'string' || !HASH.test(slot.receipt.result_hash)) return false;
    const receipt = slot.receipt;
    const creation = slot.intent.action === 'create-draft';
    if (receipt.outcome === 'not-committed') {
      return receipt.schema === 'np-operation-refusal-v1' && slot.intent.action !== 'upload-image' &&
        receipt.post === slot.intent.post;
    }
    if (receipt.outcome === 'abandoned') {
      return slot.intent.action === 'upload-image' && receipt.schema === 'np-media-abandoned-result-v1' &&
        receipt.post === slot.intent.post;
    }
    return receipt.outcome === 'committed' && receipt.schema === RESULTS[slot.intent.action] &&
      (creation ? positive(receipt.post) : receipt.post === slot.intent.post);
  }

  async function read() {
    if (!await journalFiles.checkDirectory(absoluteDirectory, false) ||
        !await journalFiles.inspectRegularFile(filePath)) return { bytes: null, record: empty() };
    const bytes = await journalFiles.readBytes(filePath);
    let record;
    try { record = JSON.parse(bytes.toString('utf8')); }
    catch { requireState(false, 'PAIRED_JOURNAL_CORRUPT'); }
    requireState(valid(record));
    return { bytes, record };
  }

  async function replace(prior, slot) {
    requireState(prior.record.generation < Number.MAX_SAFE_INTEGER);
    const record = { ...prior.record, generation: prior.record.generation + 1, slot };
    requireState(valid(record));
    const bytes = Buffer.from(JSON.stringify(record), 'utf8');
    const temporary = path.join(absoluteDirectory, `.paired-${crypto.randomBytes(16).toString('hex')}.tmp`);
    let handle;
    try {
      handle = await fs.open(temporary, 'wx', 0o600);
      await handle.writeFile(bytes);
      await handle.sync();
      await handle.close();
      handle = undefined;
      await journalFiles.checkDirectory(absoluteDirectory, false);
      requireState(await journalFiles.inspectRegularFile(temporary), 'PAIRED_JOURNAL_RACE');
      const current = await read();
      requireState(prior.bytes === null ? current.bytes === null :
        current.bytes !== null && current.bytes.equals(prior.bytes), 'PAIRED_JOURNAL_RACE');
      await fs.rename(temporary, filePath);
      requireState((await read()).bytes?.equals(bytes), 'PAIRED_JOURNAL_READBACK_FAILED');
      return record;
    } finally {
      if (handle) await handle.close().catch(() => {});
      await fs.unlink(temporary).catch(() => {});
    }
  }

  async function recover() {
    const prior = await read();
    requireState(prior.record.slot !== null, 'PAIRED_JOURNAL_EMPTY');
    const intent = prior.record.slot.intent;
    const identity = await client.probe();
    requireState(identity?.site?.id === site && identity.ownerID === actor, 'PAIRED_JOURNAL_IDENTITY');
    const result = intent.action === 'create-draft' ?
      await client.getCreationResult(intent.operation_id, intent.request_hash) :
      await client.getOperation(intent.post, intent.operation_id, intent.request_hash);
    requireState(result?.site === site && result.actor === actor &&
      result.operation_id === intent.operation_id && result.request_hash === intent.request_hash,
    'PAIRED_JOURNAL_RESULT');
    let outcome = 'committed';
    if (result.schema === 'np-operation-refusal-v1') {
      requireState(intent.action !== 'upload-image' && result.action === intent.action &&
        result.post === intent.post && result.outcome === 'not-committed', 'PAIRED_JOURNAL_RESULT');
      outcome = 'not-committed';
    } else if (result.schema === 'np-media-abandoned-result-v1') {
      requireState(intent.action === 'upload-image' && result.action === 'abandon-upload' &&
        result.post === intent.post && result.attachment === null && result.files_may_remain === true,
      'PAIRED_JOURNAL_RESULT');
      outcome = 'abandoned';
    } else {
      requireState(result.schema === RESULTS[intent.action] && result.action === intent.action &&
        (intent.action === 'create-draft' ? positive(result.post) : result.post === intent.post),
      'PAIRED_JOURNAL_RESULT');
    }
    const receipt = { schema: result.schema, post: result.post, outcome, result_hash: pairedJournalDigest(result) };
    if (prior.record.slot.state === 'confirmed') {
      requireState(JSON.stringify(receipt) === JSON.stringify(prior.record.slot.receipt), 'PAIRED_JOURNAL_RESULT');
      return { record: prior.record, result };
    }
    return { record: await replace(prior, { ...prior.record.slot, state: 'confirmed', receipt }), result };
  }

  async function withLock(callback) {
    requireState(typeof callback === 'function' && typeof locks?.request === 'function', 'PAIRED_LOCK_UNAVAILABLE');
    await journalFiles.checkDirectory(absoluteDirectory, true);
    let canonicalDirectory = await fs.realpath(absoluteDirectory);
    if (process.platform === 'win32') canonicalDirectory = canonicalDirectory.toLowerCase();
    const key = 'notepress-paired:' + hash(JSON.stringify([canonicalDirectory, site, actor]));
    return locks.request(key, { mode: 'exclusive', ifAvailable: true }, async lock => {
      requireState(lock !== null && lock !== undefined, 'PAIRED_JOURNAL_BUSY');
      let accepting = true;
      let reservation = null;
      let tail = Promise.resolve();
      const started = [];
      function enqueue(task) {
        requireState(accepting, 'PAIRED_LEASE_EXPIRED');
        const pending = tail.then(task);
        tail = pending.catch(() => {});
        started.push(pending);
        return pending;
      }
      const lease = Object.freeze({
        load: () => enqueue(async () => (await read()).record),
        reserve: intent => {
          requireState(intentValid(intent));
          const frozen = JSON.parse(JSON.stringify(intent));
          return enqueue(async () => {
            const prior = await read();
            requireState(prior.record.slot === null, 'PAIRED_OPERATION_UNRESOLVED');
            const record = await replace(prior, { state: 'pending', intent: frozen, receipt: null });
            reservation = pairedJournalDigest(record);
            return record;
          });
        },
        cancelUnsent: expectedDigest => enqueue(async () => {
          const prior = await read();
          requireState(prior.record.slot?.state === 'pending' && reservation === expectedDigest &&
            pairedJournalDigest(prior.record) === expectedDigest, 'PAIRED_CONFIRMATION_STALE');
          reservation = null;
          return replace(prior, null);
        }),
        recover: () => enqueue(recover),
        acknowledge: expectedDigest => enqueue(async () => {
          const prior = await read();
          requireState(prior.record.slot?.state === 'confirmed' &&
            typeof expectedDigest === 'string' && HASH.test(expectedDigest) &&
            pairedJournalDigest(prior.record) === expectedDigest, 'PAIRED_CONFIRMATION_STALE');
          return replace(prior, null);
        }),
      });
      let value;
      let failure;
      try { value = await callback(lease); }
      catch (error) { failure = error; }
      accepting = false;
      const completed = await Promise.allSettled(started);
      if (failure) throw failure;
      const rejected = completed.find(entry => entry.status === 'rejected');
      if (rejected) throw rejected.reason;
      return value;
    });
  }

  return { load: async () => (await read()).record, withLock };
}

module.exports = { createPairedJournal, pairedJournalDigest };
