(() => {
  const button = document.getElementById('notepress-preview-check');
  const status = document.getElementById('notepress-preview-status');
  const frame = document.getElementById('notepress-preview-frame');
  const title = document.getElementById('notepress-preview-title');
  const excerpt = document.getElementById('notepress-preview-excerpt');
  if (!button || !status || !frame) return;
  let generation = 0;
  let expiry;
  const clear = () => {
    clearTimeout(expiry);
    frame.hidden = true;
    frame.removeAttribute('srcdoc');
  };
  const read = async (path, options = {}) => {
    if (new URL(notePressPreview.rest).origin !== location.origin) throw new Error('origin');
    const response = await fetch(notePressPreview.rest + path, {
      ...options,
      credentials: 'same-origin',
      cache: 'no-store',
      redirect: 'error',
      headers: { 'X-WP-Nonce': notePressPreview.nonce, ...options.headers },
    });
    if (!response.ok) throw new Error('request');
    return response.json();
  };
  button.addEventListener('click', async () => {
    const current = ++generation;
    clear();
    button.disabled = true;
    status.textContent = '正在检查已保存的工作稿…';
    try {
      const path = `posts/${notePressPreview.post}`;
      const state = await read(`${path}/work`);
      if (current !== generation) return;
      if (state.schema !== 'np-work-state-v1' || state.site !== notePressPreview.site ||
          state.actor !== notePressPreview.actor || state.post !== notePressPreview.post ||
          state.authority?.state !== 'active' || state.comparison !== 'matches' || !state.work) {
        throw new Error('state');
      }
      const request = {
        schema: 'np-preview-request-v1',
        site: notePressPreview.site,
        actor: notePressPreview.actor,
        post: notePressPreview.post,
        writer_epoch: state.authority.writer_epoch,
        revision: state.work.revision,
        work_operation: state.work.operation_id,
        base: state.current.fingerprint,
        content_digest: state.work.content_digest,
      };
      const result = await read(`${path}/preview`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(request),
      });
      if (current !== generation) return;
      const claims = result.preview?.claims;
      if (result.schema !== 'np-http-preview-v1' || result.document_version !== 'np-preview-document-v1' ||
          result.write_authorized !== false || result.preview?.write_authorized !== false ||
          typeof result.document !== 'string' || result.document.length > 2097152 ||
          !claims || Object.entries(request).some(([key, value]) => key !== 'schema' && claims[key] !== value) ||
          !Number.isSafeInteger(claims.expires_at) || claims.expires_at * 1000 <= Date.now()) {
        throw new Error('preview');
      }
      frame.setAttribute('sandbox', '');
      title.textContent = state.work.content.title;
      excerpt.textContent = state.work.content.excerpt;
      frame.srcdoc = result.document;
      frame.hidden = false;
      status.textContent = '已核对当前工作稿；此预览不会保存或发布。';
      expiry = setTimeout(() => {
        if (current !== generation) return;
        clear();
        status.textContent = '预览已过期，请重新检查并预览。';
      }, Math.min(claims.expires_at * 1000 - Date.now(), 300000));
    } catch {
      if (current !== generation) return;
      clear();
      status.textContent = '当前工作稿无法预览，可能尚未接入、内容已变化或权限不足。请重新检查。';
    } finally {
      if (current === generation) button.disabled = false;
    }
  });
})();
