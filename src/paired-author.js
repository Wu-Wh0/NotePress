'use strict';

const crypto = require('node:crypto');
const { pairedRequestHash } = require('./paired-client');
const { pairedJournalDigest } = require('./paired-journal');
const { comparison, digest, replaceBody, splitNote } = require('./paired-import');
const { hasObsidianSyntax, localizedRemoteBody, restoreWorkImages, unresolvedWorkImages } = require('./paired-import-media');

function workDraft(response) {
  const { work, authority, current } = response;
  if (authority.state !== 'active' || response.comparison !== 'matches' || !work ||
      current.fingerprint !== work.base) return null;
  return { site: work.site, actor: work.actor, post: work.post, revision: work.revision,
    epoch: work.writer_epoch, digest: work.content_digest, title: work.content.title,
    body: work.content.markdown, base: work.base, operation: work.operation_id,
    media: work.content.media.map(item => ({ id: item.id, ...item.source })) };
}

function inspection(binding, draft, body) {
  const matches = comparison(binding, draft, body);
  const localPending = matches.localChanged || (!binding.checkpoint && binding.localBody !== binding.remoteBody);
  const status = matches.remoteChanged ? (localPending ? 'conflict' : 'remote') :
    (localPending && matches.pending ? 'local' : 'aligned');
  return { status, version: draft, localBody: body, mismatches: matches };
}

function requestBase(draft, action, operation_id) {
  return { action, site: draft.site, actor: draft.actor, post: draft.post, operation_id,
    expected_epoch: draft.epoch, expected_revision: draft.revision, base: draft.base };
}

function sameBinding(entry, binding) {
  return entry?.notePath === binding.notePath && entry.site === binding.site &&
    entry.actor === binding.actor && entry.post === binding.post;
}

async function runAuthorAction({ action, previous, binding, client, notes, association, journal,
  requireCurrent, origin, now = Date.now }) {
  const response = () => client.getWork(binding.post, { verifyContent: true });
  const note = async () => {
    const current = await notes.read(binding.notePath);
    requireCurrent();
    return current;
  };
  const readAuthor = async currentBinding => {
    const remote = await response();
    const draft = workDraft(remote);
    const local = await note();
    if (!draft || draft.site !== binding.site || draft.actor !== binding.actor || draft.post !== binding.post) {
      return { state: { status: 'unavailable' }, remote, local, draft: null };
    }
    const state = inspection(currentBinding, draft, splitNote(local.text).body);
    return { state, remote, local, draft };
  };
  const noteID = digest(binding.notePath);

  if (action === 'author-check') {
    const pending = (await journal.load()).slot;
    requireCurrent();
    if (pending) return { state: { status: 'recover', recoverable: pending.intent.note_id === noteID &&
      pending.intent.post === binding.post && ['save-work', 'publish-work'].includes(pending.intent.action) }, binding };
    return { state: (await readAuthor(binding)).state, binding };
  }

  return association.withLock(async (entries, stage) => {
    requireCurrent();
    const stored = entries.find(entry => sameBinding(entry, binding));
    if (!stored) return { state: { status: 'unavailable' }, binding };
    let recovering = false;
    try { return await journal.withLock(async lease => {
      const envelope = await lease.load();
      requireCurrent();
      const pending = envelope.slot;
      const recoverable = pending?.intent.note_id === noteID && pending.intent.post === binding.post &&
        ['save-work', 'publish-work'].includes(pending.intent.action);
      if (pending && (action !== 'author-recover' || !recoverable)) {
        return { state: { status: 'recover', recoverable }, binding: stored };
      }

      async function finish(intent, expected) {
        recovering = true;
        const { record, result } = await lease.recover();
        requireCurrent();
        if (record.slot.receipt.outcome === 'not-committed') {
          await lease.acknowledge(pairedJournalDigest(record));
          return { state: { status: 'refused' }, binding: stored };
        }
        const remote = await response().catch(() => null);
        requireCurrent();
        if (!remote) return { state: { status: 'verify-failed', recoverable: true }, binding: stored };
        const draft = workDraft(remote);
        const published = intent.action === 'publish-work';
        const source = remote.public_source;
        if (!draft || draft.site !== binding.site || draft.actor !== binding.actor || draft.post !== binding.post ||
            draft.operation !== intent.operation_id || draft.epoch !== result.writer_epoch ||
            draft.revision !== result.revision || draft.base !== result.base || draft.digest !== result.content_digest ||
            (published && (result.status !== 'publish' || remote.current.snapshot.native.post_status !== 'publish' ||
              source?.current !== true || source.schema !== 'np-public-source-v1' ||
              source.operation?.operation_id !== intent.operation_id || source.operation?.request_hash !== intent.request_hash ||
              source.version?.operation_id !== intent.operation_id || source.version?.content_digest !== draft.digest ||
              remote.current.snapshot.native.permalink !== result.link)) ||
            (expected && (draft.revision !== expected.expected_revision + 1 || draft.epoch !== expected.expected_epoch ||
              draft.digest !== expected.expected_content_digest || (published ?
                result.input_base !== expected.base || result.input_operation !== previous.version.operation ||
                  result.preview_receipt_hash !== digest(expected.preview_receipt) ||
                  result.preview_ticket !== previous.preview.ticket : draft.base !== expected.base)))) {
          return { state: { status: 'verify-failed', recoverable: true }, binding: stored };
        }
        const updated = { ...stored, checkpoint: { revision: draft.revision, epoch: draft.epoch,
          workDigest: draft.digest, localBody: intent.local_representation_hash } };
        try {
          await stage(updated, stored)();
          await lease.acknowledge(pairedJournalDigest(record));
        } catch {
          requireCurrent();
          return { state: { status: 'verify-failed', recoverable: true }, binding: stored };
        }
        return { state: { status: published ? 'published' : 'saved', version: draft,
          localBody: previous?.localBody, link: published ? result.link : null }, binding: updated };
      }

      if (action === 'author-recover') {
        return pending ? finish(pending.intent) : { state: { status: 'empty' }, binding: stored };
      }
      const { state, remote, local, draft } = await readAuthor(stored);
      const result = (next = state, entry = stored) => ({ state: next, binding: entry });
      if (!draft || !previous || previous.version?.operation !== draft.operation ||
          previous.version?.digest !== draft.digest || previous.version?.base !== draft.base ||
          previous.version?.revision !== draft.revision || previous.version?.epoch !== draft.epoch ||
          previous.localBody !== state.localBody) return result(state);

      if (action === 'author-adopt' && state.status === 'remote') {
        const body = localizedRemoteBody(draft, stored.media);
        const output = replaceBody(splitNote(local.text).prefix, body);
        const updated = { ...stored, checkpoint: { revision: draft.revision, epoch: draft.epoch,
          workDigest: draft.digest, localBody: digest(splitNote(output).body) } };
        const save = stage(updated, stored);
        await notes.confirm(binding.notePath, local, output, requireCurrent, requireCurrent);
        await save();
        return result({ status: 'adopted', version: draft, localBody: body, missingImages: unresolvedWorkImages(body) }, updated);
      }

      if (action === 'author-preview' && state.status === 'aligned') {
        const preview = await client.getPreview({ schema: 'np-preview-request-v1', site: draft.site, actor: draft.actor,
          post: draft.post, writer_epoch: draft.epoch, revision: draft.revision, work_operation: draft.operation,
          base: draft.base, content_digest: draft.digest });
        if ((await note()).text !== local.text) return result({ status: 'changed' });
        const { ticket_id: ticket, expires_at: expires } = preview.preview.claims;
        if (typeof ticket !== 'string' || !/^[a-f0-9]{64}$/u.test(ticket) ||
            !Number.isSafeInteger(expires) || expires * 1000 <= now()) return result({ status: 'expired' });
        const imageUrls = draft.media.map(item => item.url).filter(url => typeof url === 'string' &&
          /^https:\/\/[a-zA-Z0-9.:[\]-]+\/[a-zA-Z0-9/._%~-]*$/u.test(url) && new URL(url).origin === origin);
        return result({ ...state, status: 'preview', preview: { html: preview.preview.html,
          imageUrls, receipt: preview.preview.receipt, ticket, expires } });
      }

      const publish = action === 'author-publish' && state.status === 'aligned' && previous.status === 'preview';
      if (!publish && (action !== 'author-save' || state.status !== 'local')) return result();
      const operation = crypto.randomUUID();
      let request;
      let hash;
      if (publish) {
        if (previous.preview.expires * 1000 <= now()) return result({ ...state, status: 'expired' });
        request = { schema: 'np-qualified-publication-request-v1', ...requestBase(draft, 'publish-work', operation),
          expected_content_digest: draft.digest, content: null, preview_receipt: previous.preview.receipt };
        hash = pairedRequestHash(request);
      } else {
        if (hasObsidianSyntax(state.localBody)) return result({ ...state, status: 'unsupported-body' });
        const markdown = await restoreWorkImages(state.localBody, draft, stored.media,
          (name, expected) => notes.verifyImage(binding.notePath, name, expected));
        if (markdown === null) return result({ ...state, status: 'unsupported-image' });
        const { title, excerpt, terms } = remote.work.content;
        const content = { markdown, title, excerpt, terms: Object.fromEntries(['category', 'post_tag'].map(taxonomy =>
          [taxonomy, terms.filter(term => term.taxonomy === taxonomy).map(term => term.term_id)])) };
        let prepared;
        try {
          prepared = await client.prepareWork({ schema: 'np-work-prepare-request-v1',
            ...requestBase(draft, 'save-work', operation), content });
        } catch (error) {
          if ([400, 413, 422].includes(error?.status)) return result({ ...state, status: 'unsupported-body' });
          throw error;
        }
        request = prepared.request;
        hash = prepared.request_hash;
      }
      if ((await note()).text !== local.text) return result({ status: 'changed' });
      const intent = { action: request.action, post: draft.post, operation_id: operation, request_hash: hash,
        note_id: noteID, local_representation_hash: digest(state.localBody) };
      const reservation = await lease.reserve(intent);
      let finalNote;
      try {
        finalNote = await note();
        requireCurrent();
      } catch (error) {
        await lease.cancelUnsent(pairedJournalDigest(reservation));
        throw error;
      }
      if (finalNote.text !== local.text) {
        await lease.cancelUnsent(pairedJournalDigest(reservation));
        return result({ status: 'changed' });
      }
      const dispatched = publish ? client.publish(request, hash) : client.saveWork(request, hash);
      await dispatched.catch(() => {});
      return finish(intent, request);
    }); } catch (error) {
      if (!recovering) throw error;
      requireCurrent();
      return { state: { status: 'recover', recoverable: true }, binding: stored };
    }
  });
}

module.exports = { runAuthorAction };
