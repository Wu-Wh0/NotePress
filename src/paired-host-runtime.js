'use strict';

const { createPairedWordPressClient } = require('./paired-client');
const { createPairedJournal } = require('./paired-journal');

function settingsKey(settings) {
  return JSON.stringify([settings.siteUrl, settings.username, settings.secretRef]);
}

function createPairedHostRuntime({
  ownerWindow, getSettings, getSecret, getDirectory, isOwnerCurrent,
  createClient = createPairedWordPressClient, createJournal = createPairedJournal, trustedCa,
}) {
  let generation = 0;
  let disposed = false;
  let active = null;
  let locks;
  try { locks = ownerWindow?.navigator?.locks; } catch {}
  const siteCa = trustedCa === undefined ? null : {
    siteUrl: trustedCa.siteUrl,
    certificate: Buffer.isBuffer(trustedCa.certificate) ? Buffer.from(trustedCa.certificate) : trustedCa.certificate,
  };

  function ownerAvailable() {
    try {
      return !disposed && ownerWindow?.closed === false && ownerWindow.window === ownerWindow &&
        ownerWindow.document?.defaultView === ownerWindow &&
        ownerWindow.location?.href === 'app://obsidian.md/index.html' &&
        isOwnerCurrent(ownerWindow) === true && ownerWindow.navigator.locks === locks;
    } catch {
      return false;
    }
  }

  function invalidate() {
    generation += 1;
    active?.controller.abort();
  }

  async function run(recover) {
    if (active) return { status: 'busy' };
    if (!ownerAvailable()) return { status: 'unavailable' };
    if (typeof locks?.request !== 'function') return { status: 'lock-unavailable' };
    const settings = { ...getSettings() };
    if (!settings.siteUrl || !settings.username || !settings.secretRef) return { status: 'settings-missing' };
    const token = generation;
    const key = settingsKey(settings);
    const operation = { controller: new AbortController() };
    active = operation;
    const current = () => token === generation && ownerAvailable() &&
      settingsKey(getSettings()) === key && !operation.controller.signal.aborted;
    const requireCurrent = () => {
      if (current()) return;
      operation.controller.abort();
      const error = new Error('PAIRED_HOST_STALE');
      error.code = 'PAIRED_HOST_STALE';
      throw error;
    };
    try {
      const directory = await getDirectory();
      requireCurrent();
      if (!directory) return { status: 'storage-unavailable' };
      const secret = await getSecret(settings.secretRef);
      requireCurrent();
      if (typeof secret !== 'string' || !secret) return { status: 'secret-missing' };
      if (siteCa && (siteCa.siteUrl !== settings.siteUrl ||
          !(Buffer.isBuffer(siteCa.certificate) || typeof siteCa.certificate === 'string'))) {
        return { status: 'unavailable' };
      }
      const client = createClient({
        siteUrl: settings.siteUrl, username: settings.username, secret,
        signal: operation.controller.signal,
        ...(siteCa ? { trustedCa: siteCa.certificate } : {}),
      });
      const identity = await client.probe();
      requireCurrent();
      if (!recover) return { status: 'connected' };
      const guarded = method => async (...args) => {
        requireCurrent();
        const value = await client[method](...args);
        requireCurrent();
        if (method === 'probe' && (value?.site?.id !== identity.site.id || value.ownerID !== identity.ownerID)) {
          const error = new Error('PAIRED_IDENTITY_MISMATCH');
          error.code = 'PAIRED_IDENTITY_MISMATCH';
          throw error;
        }
        return value;
      };
      const journal = createJournal({
        directory, site: identity.site.id, actor: identity.ownerID,
        locks: { request: (...args) => {
          requireCurrent();
          return locks.request.call(locks, ...args);
        } },
        client: {
          probe: guarded('probe'), getOperation: guarded('getOperation'),
          getCreationResult: guarded('getCreationResult'),
        },
      });
      const record = await journal.load();
      requireCurrent();
      if (record.slot === null) return { status: 'empty' };
      await journal.withLock(async lease => {
        requireCurrent();
        await lease.recover();
      });
      requireCurrent();
      return { status: 'confirmed' };
    } catch (error) {
      if (!current() || error?.code === 'PAIRED_HOST_STALE') return { status: 'stale' };
      if (error?.code === 'PAIRED_JOURNAL_BUSY') return { status: 'busy' };
      if (error?.code === 'PAIRED_PROTOCOL_UNSUPPORTED') return { status: 'incompatible' };
      if (error?.code === 'MISSING_CAPABILITY' || error?.status === 401 || error?.status === 403) {
        return { status: 'permission-denied' };
      }
      return { status: 'unresolved' };
    } finally {
      if (active === operation) active = null;
    }
  }

  return Object.freeze({
    recover: () => run(true),
    testConnection: () => run(false),
    invalidate,
    dispose: () => { disposed = true; invalidate(); },
  });
}

module.exports = { createPairedHostRuntime };
