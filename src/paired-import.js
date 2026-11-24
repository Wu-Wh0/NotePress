'use strict';

const crypto = require('node:crypto');
const fs = require('node:fs/promises');
const path = require('node:path');
const { journalFiles } = require('./journal-store');
const { localizedRemoteBody } = require('./paired-import-media');

const SITE = /^np-home-sha256:[a-f0-9]{64}$/u;
const CONTENT = /^np-content-v2:sha256:[a-f0-9]{64}$/u;
const HASH = /^[a-f0-9]{64}$/u;
const IMPORTED_IMAGE = /^notepress-([a-f0-9]{16})-([0-9]+)-([0-9]+)-([a-f0-9]{64})\.(?:png|jpg|gif|webp|avif)$/u;
const positive = value => Number.isSafeInteger(value) && value > 0;
const digest = text => crypto.createHash('sha256').update(text).digest('hex');

function refuse(code) {
  throw Object.assign(new Error(code), { code });
}

function validPath(value) {
  return typeof value === 'string' && value.split('/').every(part => part &&
    !/^[.]|[. ]$|[\\:*?"<>|\u0000-\u001f\u007f]/u.test(part) &&
    !/^(?:con|prn|aux|nul|com[1-9¹²³]|lpt[1-9¹²³])(?:\.|$)/iu.test(part));
}

function newNotePath(folder, title) {
  const stem = Array.from(title.replace(/[\\/:*?"<>|\u0000-\u001f\u007f]/gu, '-')
    .trim().replace(/^[.]+|[. ]+$/gu, '')).slice(0, 100).join('');
  const target = `${folder ? `${folder}/` : ''}${stem || 'WordPress'}.md`;
  if (!validPath(target)) refuse('IMPORT_TARGET');
  return target;
}

function splitNote(text) {
  const open = /^\uFEFF?---[ \t]*(?:\r?\n|$)/u.exec(text);
  if (!open) {
    const prefix = text.startsWith('\uFEFF') ? '\uFEFF' : '';
    return { prefix, body: text.slice(prefix.length) };
  }
  const boundary = /^(?:---|\.\.\.)[ \t]*(?:\r?\n|$)/gmu;
  boundary.lastIndex = open[0].length;
  const close = boundary.exec(text);
  if (!close) refuse('IMPORT_NOTE');
  const end = close.index + close[0].length;
  return { prefix: text.slice(0, end), body: text.slice(end) };
}

function replaceBody(prefix, body) {
  const separator = prefix.length > 1 && body && !prefix.endsWith('\n') ? '\n' : '';
  const text = prefix + separator + body;
  let represented;
  try { represented = splitNote(text).body; }
  catch { refuse('IMPORT_BODY'); }
  if (represented !== body) refuse('IMPORT_BODY');
  return text;
}

function bindingFor(draft, notePath, body, media = []) {
  return { notePath, site: draft.site, actor: draft.actor, post: draft.post, title: draft.title,
    revision: draft.revision, epoch: draft.epoch, workDigest: draft.digest,
    remoteBody: digest(localizedRemoteBody(draft, media)), localBody: digest(body),
    ...(media.length ? { media } : {}) };
}

function comparison(binding, draft, body) {
  const local = digest(body);
  const baseline = binding.checkpoint ?? binding;
  const remoteChanged = baseline.revision !== draft.revision || baseline.epoch !== draft.epoch ||
    baseline.workDigest !== draft.digest;
  return {
    localChanged: baseline.localBody !== local,
    remoteChanged,
    pending: local !== digest(localizedRemoteBody(draft, binding.media)) &&
      local !== digest(localizedRemoteBody(draft, binding.media, true)),
  };
}

function importedImageDigest(binding, reference) {
  const match = IMPORTED_IMAGE.exec(reference);
  if (!match || match[1] !== binding.site.slice(-16) || match[2] !== String(binding.post) ||
      !binding.media?.some(item => item.target === reference && match[3] === String(item.id))) return null;
  return match[4];
}

function createAssociationStore(directory, locks) {
  const file = path.join(directory, 'bindings.json');
  const lock = `notepress-import:${process.platform === 'win32' ? file.toLowerCase() : file}`;

  async function read() {
    if (!await journalFiles.checkDirectory(directory, false) || !await journalFiles.inspectRegularFile(file)) {
      return { bytes: null, entries: [] };
    }
    const bytes = await journalFiles.readBytes(file);
    const data = JSON.parse(bytes.toString('utf8'));
    if (data?.schema !== 1 || !Array.isArray(data.entries) || !data.entries.every(entry =>
      validPath(entry?.notePath) && entry.notePath.endsWith('.md') && typeof entry.title === 'string' &&
      SITE.test(entry.site) && positive(entry.actor) && positive(entry.post) && positive(entry.revision) &&
      positive(entry.epoch) && CONTENT.test(entry.workDigest) && HASH.test(entry.remoteBody) && HASH.test(entry.localBody) &&
      (entry.checkpoint === undefined || (positive(entry.checkpoint?.revision) && positive(entry.checkpoint.epoch) &&
        CONTENT.test(entry.checkpoint.workDigest) && HASH.test(entry.checkpoint.localBody))) &&
      (entry.uploads === undefined || (entry.uploads && Object.getPrototypeOf(entry.uploads) === Object.prototype &&
        Object.entries(entry.uploads).every(([hash, id]) => HASH.test(hash) && positive(id)))) &&
      (entry.media === undefined || (Array.isArray(entry.media) && entry.media.length <= 32 &&
        new Set(entry.media.map(item => item?.id)).size === entry.media.length &&
        entry.media.every(item => positive(item?.id) && typeof item.target === 'string' &&
          IMPORTED_IMAGE.test(item.target))))) ||
      new Set(data.entries.map(entry => entry.notePath)).size !== data.entries.length ||
      new Set(data.entries.map(entry => `${entry.site}:${entry.post}`)).size !== data.entries.length) {
      refuse('IMPORT_STORAGE');
    }
    return { bytes, entries: data.entries };
  }

  return {
    async list() { return (await read()).entries; },
    async withLock(action) {
      if (typeof locks?.request !== 'function') refuse('IMPORT_STORAGE');
      return locks.request(lock, { mode: 'exclusive', ifAvailable: true }, async lease => {
        if (!lease) refuse('IMPORT_BUSY');
        await journalFiles.checkDirectory(directory, true);
        let prior = await read();
        return action(prior.entries, (binding, replace = null) => {
          const expected = prior;
          if (replace && (!prior.entries.includes(replace) || ['site', 'actor', 'post', 'notePath']
            .some(key => replace[key] !== binding[key]))) refuse('IMPORT_STORAGE');
          const entries = replace ? prior.entries.map(entry => entry === replace ? binding : entry) : [...prior.entries, binding];
          const bytes = Buffer.from(JSON.stringify({ schema: 1, entries }));
          if (bytes.length > journalFiles.maxRecordBytes) refuse('IMPORT_STORAGE');
          return async () => {
            const temp = path.join(directory, `.bindings-${crypto.randomUUID()}.tmp`);
            let handle;
            try {
              handle = await fs.open(temp, 'wx', 0o600);
              await handle.writeFile(bytes);
              await handle.sync();
              await handle.close();
              handle = null;
              const current = (await read()).bytes;
              if (expected.bytes === null ? current !== null : !current?.equals(expected.bytes)) refuse('IMPORT_STORAGE');
              await fs.rename(temp, file);
              const updated = await read();
              if (!updated.bytes?.equals(bytes)) refuse('IMPORT_STORAGE');
              prior = { bytes: updated.bytes, entries };
            } finally {
              if (handle) await handle.close().catch(() => {});
              await fs.unlink(temp).catch(() => {});
            }
          };
        });
      });
    },
  };
}

module.exports = { validPath, newNotePath, splitNote, replaceBody, bindingFor, comparison, digest,
  createAssociationStore, importedImageDigest, refuse };
