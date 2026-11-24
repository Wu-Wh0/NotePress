(() => {
  const element = (id) => document.getElementById(`notepress-${id}`);
  const status = element('preview-status');
  const frame = element('preview-frame');
  const previewTheme = element('preview-theme');
  const previewOpen = element('preview-open');
  const reader = element('preview-reader');
  const readerFrame = element('reader-frame');
  const fields = ['title', 'excerpt', 'markdown'].map((name) => element(`author-${name}`));
  if (!status) return;
  const binding = { site: notePressPreview.site, actor: notePressPreview.actor, post: notePressPreview.post };
  if (!Number.isSafeInteger(binding.actor) || binding.actor < 1 ||
      !Number.isSafeInteger(binding.post) || binding.post < 0 ||
      typeof binding.site !== 'string' || !/^np-home-sha256:[a-f0-9]{64}$/.test(binding.site)) {
    status.textContent = '文章或身份无法准确表示，已停止读取和写入。';
    return;
  }
  const refuse = (message) => { throw new Error(message); };
  const canonical = (value, depth = 0) => {
    if (depth > 32) refuse('内容结构过深。');
    if (value === null || typeof value === 'boolean') return String(value);
    if (typeof value === 'number') {
      if (!Number.isSafeInteger(value)) refuse('版本或身份无法准确表示。');
      value = String(value);
    }
    if (typeof value === 'string') {
      if (new TextDecoder().decode(new TextEncoder().encode(value)) !== value) refuse('文字编码无效。');
      return `"${value.replace(/\r\n?/g, '\n').replace(/[\x00-\x1f"\\]/g, (character) =>
        character === '"' ? '\\"' : character === '\\' ? '\\\\' :
          `\\u${character.charCodeAt(0).toString(16).padStart(4, '0')}`)}"`;
    }
    if (Array.isArray(value)) return `[${value.map((entry) => canonical(entry, depth + 1)).join(',')}]`;
    if (value && Object.getPrototypeOf(value) === Object.prototype) {
      const keys = Object.keys(value).sort();
      if (keys.some((key) => !/^[\x20-\x7e]*$/.test(key))) refuse('内容字段无效。');
      return `{${keys.map((key) => `${canonical(key, depth + 1)}:${canonical(value[key], depth + 1)}`).join(',')}}`;
    }
    refuse('内容类型无效。');
  };
  const hash = async (value) => [...new Uint8Array(await crypto.subtle.digest('SHA-256',
    typeof value === 'string' ? new TextEncoder().encode(value) : value))]
    .map((byte) => byte.toString(16).padStart(2, '0')).join('');
  const read = async (route, options = {}) => {
    if (new URL(notePressPreview.rest).origin !== location.origin) refuse('站点绑定不匹配。');
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), 30000);
    try {
      const response = await fetch(notePressPreview.rest +
        route.replace('?', notePressPreview.rest.includes('?') ? '&' : '?'), {
        ...options, signal: controller.signal, credentials: 'same-origin', cache: 'no-store', redirect: 'error',
        headers: { 'X-WP-Nonce': notePressPreview.nonce, ...options.headers },
      });
      const result = await response.json();
      if (!response.ok) {
        const failure = new Error('服务器未确认操作，请检查变化或核查原操作。');
        failure.code = result?.code;
        failure.status = response.status;
        throw failure;
      }
      return result;
    } finally {
      clearTimeout(timer);
    }
  };
  const send = (route, body, method = 'POST', headers = {}) => read(route, {
    method, headers: { 'Content-Type': 'application/json', ...headers }, body: JSON.stringify(body),
  });
  if (binding.post === 0) {
    const title = element('draft-title');
    const create = element('draft-create');
    const recoverButton = element('draft-recover');
    const another = element('draft-another');
    const open = element('draft-open');
    if (!title || !create || !recoverButton || !another || !open) return;
    const slot = `notepress-author-v1:${location.origin}:${binding.site}:${binding.actor}:0`;
    let pending;
    let completed;
    let busy = false;
    let unavailable = false;
    let generation = 0;
    const controls = () => {
      const blocked = busy || unavailable || !navigator.locks || !crypto.subtle;
      title.disabled = !!blocked || !!pending;
      create.disabled = !!blocked || !!pending;
      recoverButton.disabled = !!blocked || !pending || !!completed;
      element('draft-recovery').hidden = !pending || !!completed;
      element('draft-next').hidden = !completed;
      another.disabled = !!blocked || !completed;
      open.hidden = !completed;
    };
    const slotRead = () => {
      try {
        const raw = localStorage.getItem(slot);
        if (raw === null) return null;
        if (raw.length > 2048) refuse('操作记录不可用。');
        const record = JSON.parse(raw);
        if (Object.keys(record).sort().join(',') !==
            'action,actor,operation_id,origin,post,request_hash,schema,site' ||
            record.schema !== 'np-author-journal-v1' || record.origin !== location.origin ||
            Object.entries(binding).some(([key, value]) => record[key] !== value) ||
            record.action !== 'create-draft' || typeof record.operation_id !== 'string' ||
            record.operation_id.length < 1 || record.operation_id.length > 64 ||
            /[^A-Za-z0-9._:-]/.test(record.operation_id) ||
            typeof record.request_hash !== 'string' || record.request_hash.length !== 64 ||
            /[^a-f0-9]/.test(record.request_hash)) refuse('操作记录不可用。');
        return record;
      } catch {
        unavailable = true;
        refuse('新建记录无法核实，已阻止重复新建；请保留此页面。');
      }
    };
    const same = (record) => {
      if (Object.entries(binding).some(([key, value]) => notePressPreview[key] !== value) ||
          canonical(slotRead()) !== canonical(record)) refuse('身份或新建记录已变化，请核查原操作。');
    };
    const clear = (record) => {
      same(record);
      try {
        localStorage.removeItem(slot);
        if (localStorage.getItem(slot) !== null) refuse('记录未清除。');
      } catch {
        unavailable = true;
        refuse('新建记录无法安全更新，请保留原记录。');
      }
      pending = null;
      completed = null;
    };
    const locked = async (action) => {
      if (!navigator.locks || !crypto.subtle) refuse('此浏览器无法安全保留操作状态，请使用支持的浏览器。');
      return navigator.locks.request(slot, { ifAvailable: true }, async (lock) => {
        if (!lock) refuse('另一标签页正在处理新建，请稍后核查。');
        return action();
      });
    };
    const recover = async (record, navigate = false) => {
      const result = await read(`operations/${encodeURIComponent(record.operation_id)}?request_hash=${record.request_hash}`);
      same(record);
      if (result?.action !== 'create-draft' || result.site !== binding.site || result.actor !== binding.actor ||
          result.operation_id !== record.operation_id || result.request_hash !== record.request_hash) {
        refuse('原新建结果无法核实，请保留记录。');
      }
      if (result.schema === 'np-operation-refusal-v1') {
        if (Object.keys(result).sort().join(',') !==
            'action,actor,operation_id,outcome,post,reason,request_hash,schema,site' ||
            result.post !== 0 || result.outcome !== 'not-committed' ||
            typeof result.reason !== 'string' || !/^[a-z][a-z0-9_]{0,95}$/.test(result.reason)) {
          refuse('原新建结果无法核实，请保留记录。');
        }
        clear(record);
        status.textContent = '已核实上次没有创建文章，可以修改标题后重新新建。';
        return;
      }
      const initial = result.initial;
      const snapshot = initial?.snapshot;
      const native = snapshot?.native;
      const original = { schema: 'np-draft-request-v1', action: 'create-draft', ...binding,
        operation_id: record.operation_id, title: result.title };
      if (Object.keys(result).sort().join(',') !==
          'action,actor,initial,operation_id,post,request_hash,schema,site,title,write_authorized' ||
          result.schema !== 'np-draft-result-v1' || result.write_authorized !== false ||
          !Number.isSafeInteger(result.post) || result.post < 1 || typeof result.title !== 'string' ||
          initial?.schema !== 'np-native-state-v1' || initial.write_authorized !== false ||
          snapshot?.schema !== 'np-native-state-v1' || snapshot.domain !== 'notepress-native-state' ||
          snapshot.site !== binding.site || snapshot.post_id !== result.post ||
          native?.ID !== result.post || native.post_author !== binding.actor || native.post_type !== 'post' ||
          native.post_status !== 'draft' || native.post_title !== result.title ||
          native.post_content !== '' || native.post_excerpt !== '' || native.post_parent !== 0 ||
          native.post_password_present !== false || native.post_content_filtered !== '' ||
          native.featured_media?.exists !== false || !Array.isArray(snapshot.media) || snapshot.media.length ||
          await hash(canonical(original)) !== record.request_hash ||
          initial.fingerprint !== `np-native-state-v1:sha256:${await hash(canonical(snapshot))}`) {
        refuse('原新建结果无法核实，请保留记录。');
      }
      same(record);
      if (typeof notePressPreview.editor !== 'string') refuse('写作入口无法核实。');
      const target = new URL(notePressPreview.editor, location.origin);
      if (target.origin !== location.origin) refuse('写作入口与本站不匹配。');
      target.searchParams.set('post', String(result.post));
      completed = result;
      open.href = target.href;
      status.textContent = '已核实草稿创建结果，可继续写作；它不会恢复或覆盖后续修改。';
      controls();
      if (navigate) location.assign(target.href);
    };
    const run = async (action) => {
      if (busy || unavailable) return;
      busy = true;
      controls();
      try { await locked(action); }
      catch (failure) {
        status.textContent = pending ? '新建结果尚未确认，请核查原操作，不要重复新建。' : failure.message;
      } finally { busy = false; controls(); }
    };
    title.addEventListener('input', () => { generation++; });
    create.addEventListener('click', () => {
      const source = title.value;
      const current = generation;
      return run(async () => {
        pending = slotRead();
        if (pending) return recover(pending);
        const normalized = source.replace(/\r\n?/g, '\n');
        if (!normalized.trim() || normalized.includes('\0') || new TextEncoder().encode(normalized).length > 1024) {
          refuse('请输入较短且有效的标题。');
        }
        const operation = 'ui-' + [...crypto.getRandomValues(new Uint8Array(16))]
          .map((byte) => byte.toString(16).padStart(2, '0')).join('');
        const body = { schema: 'np-draft-request-v1', action: 'create-draft', ...binding,
          operation_id: operation, title: normalized };
        const record = { schema: 'np-author-journal-v1', origin: location.origin, ...binding,
          action: 'create-draft', operation_id: operation, request_hash: await hash(canonical(body)) };
        if (current !== generation || title.value !== source ||
            Object.entries(binding).some(([key, value]) => notePressPreview[key] !== value) || slotRead()) {
          refuse('标题、身份或新建记录已变化，请重新检查。');
        }
        try {
          localStorage.setItem(slot, JSON.stringify(record));
          same(record);
        } catch {
          unavailable = true;
          refuse('无法安全保留新建记录，未发送请求。');
        }
        pending = record;
        controls();
        status.textContent = '正在新建草稿，请勿重复提交。';
        try { await send('posts', body); } catch {}
        await recover(record, true);
      });
    });
    recoverButton.addEventListener('click', () => run(async () => {
      pending = slotRead();
      if (!pending) refuse('没有可核查的新建记录。');
      await recover(pending);
    }));
    another.addEventListener('click', () => run(async () => {
      if (!completed || !pending) refuse('请先核查上次的新建结果。');
      clear(pending);
      generation++;
      title.value = '';
      status.textContent = '请输入另一篇草稿的标题，再明确点击新建。';
    }));
    window.addEventListener('storage', (event) => {
      if (event.key !== slot && event.key !== null) return;
      generation++;
      completed = null;
      try {
        const current = slotRead();
        if (pending && !current) unavailable = true;
        pending = current;
      } catch {}
      controls();
      status.textContent = '另一标签页的新建记录已变化，请核查原操作。';
    });
    run(async () => {
      pending = slotRead();
      if (pending) await recover(pending);
      else status.textContent = '填写标题并明确新建；草稿不会公开发布。';
    });
    return;
  }
  if (!frame || fields.some((field) => !field)) return;
  const path = `posts/${binding.post}`;
  const slot = `notepress-author-v1:${location.origin}:${binding.site}:${binding.actor}:${binding.post}`;
  const actions = ['adopt-work', 'save-work', 'reconcile-work', 'release-work', 'publish-work', 'upload-image'];
  let observed;
  let checkpoint;
  let initialInput;
  let terms = { category: [], post_tag: [] };
  let termNames = [];
  let previousInput;
  let pending;
  let original;
  let uploaded;
  let missing = false;
  let journalUnavailable = false;
  let needsCheck = true;
  let busy = false;
  let generation = 0;
  let qualification;
  let confirmation;
  let expiry;
  const input = () => ({ title: fields[0].value, excerpt: fields[1].value, markdown: fields[2].value,
    terms: structuredClone(terms) });
  const version = (state) => canonical(state);
  const contentInput = (content) => ({
    title: content.title, excerpt: content.excerpt, markdown: content.markdown,
    terms: Object.fromEntries(['category', 'post_tag'].map((taxonomy) =>
      [taxonomy, content.terms.filter((term) => term.taxonomy === taxonomy).map((term) => term.term_id)])),
  });
  const bound = (value) => Object.entries(binding).every(([key, entry]) => value?.[key] === entry);
  const saved = () => observed?.authority.state === 'active' && observed.comparison === 'matches' &&
    canonical(input()) === canonical(contentInput(observed.work.content));
  const slotRead = () => {
    try {
      const raw = localStorage.getItem(slot);
      if (raw === null) return null;
      if (raw.length > 2048) refuse('操作记录不可用。');
      const record = JSON.parse(raw);
      if (Object.keys(record).sort().join(',') !==
          'action,actor,operation_id,origin,post,request_hash,schema,site' ||
          record.schema !== 'np-author-journal-v1' || record.origin !== location.origin || !bound(record) ||
          !actions.includes(record.action) || !/^[A-Za-z0-9._:-]{1,64}$/.test(record.operation_id) ||
          !/^[a-f0-9]{64}$/.test(record.request_hash)) refuse('操作记录不可用。');
      return record;
    } catch {
      journalUnavailable = true;
      refuse('操作记录无法核实，已阻止写入；请保留此页面。');
    }
  };
  const locked = async (action) => {
    if (!navigator.locks || !crypto.subtle) refuse('此浏览器无法安全保留操作状态，请使用支持的浏览器。');
    return navigator.locks.request(slot, { ifAvailable: true }, async (lock) => {
      if (!lock) refuse('另一标签页正在处理这篇文章，请稍后核查。');
      return action();
    });
  };
  const controls = () => {
    const blocked = busy || !observed || needsCheck || pending || journalUnavailable || !navigator.locks || !crypto.subtle;
    element('author-check').disabled = busy;
    element('author-load').disabled = busy || !observed?.work || !!pending;
    element('author-save').disabled = !!blocked;
    element('author-save').textContent = observed?.authority.state === 'active' ?
      (observed.comparison === 'changed' ? '确认对账并保存' : '保存工作稿') : '明确接入并保存';
    element('author-release').disabled = !!blocked || observed.authority.state !== 'active';
    element('preview-check').disabled = busy || !observed || needsCheck || !!pending || !saved();
    previewTheme.disabled = busy;
    element('author-publish').disabled = !!blocked || !qualification || !saved();
    element('author-recover').disabled = busy;
    element('author-retry').disabled = busy || !pending || !original || !missing ||
      pending.action === 'upload-image' || original.record.request_hash !== pending.request_hash || !navigator.locks;
    element('author-image').disabled = !!blocked || notePressPreview.canUpload !== true;
    element('author-upload').disabled = !!blocked || notePressPreview.canUpload !== true ||
      element('author-image').files?.length !== 1;
    element('author-image-recovery').hidden = pending?.action !== 'upload-image';
    element('author-insert').disabled = busy || !uploaded || pending?.action !== 'upload-image' || !navigator.locks;
    element('author-abandon').disabled = busy || pending?.action !== 'upload-image' ||
      !!uploaded || !navigator.locks || notePressPreview.canUpload !== true;
    element('author-image-reference').textContent = uploaded ? `已核实图片：${uploaded.reference}` : '';
  };
  const clearPreview = () => {
    clearTimeout(expiry);
    qualification = null;
    frame.hidden = true;
    frame.removeAttribute('srcdoc');
    if (reader.open) reader.close();
    readerFrame.removeAttribute('srcdoc');
    previewOpen.hidden = true;
  };
  const invalidate = () => {
    generation++;
    confirmation = null;
    element('author-confirm').checked = false;
    clearPreview();
    element('public-link').hidden = true;
    controls();
  };
  const describe = (content, names = []) => content ?
    `${content.title}\n\n摘要：${content.excerpt}\n\n分类/标签：${names.join('、')}\n\n${content.markdown}` : '没有服务器工作稿。';
  const compare = () => {
    element('comparison-local').textContent = describe(input(), termNames);
    element('comparison-work').textContent = describe(observed?.work && contentInput(observed.work.content),
      observed?.work?.content.terms.map((term) => term.name));
    const native = observed?.current.snapshot.native;
    element('comparison-native').textContent = native ?
      `${native.post_title}\n\n摘要：${native.post_excerpt}\n\n${native.post_content}\n\n分类/标签：` +
        observed.current.snapshot.terms.map((term) => term.name).join('、') : '当前状态尚未核实。';
    element('author-terms').textContent = '分类/标签保留当前选定工作稿的设置：' +
      termNames.join('、');
  };
  const state = async () => {
    const result = await read(`${path}/work`);
    if (!bound(result) || result.schema !== 'np-work-state-v1' || result.write_authorized !== false ||
        !['unmanaged', 'active', 'released'].includes(result.authority?.state) ||
        !Number.isSafeInteger(result.authority.writer_epoch) || !Number.isSafeInteger(result.authority.revision) ||
        result.authority.writer_epoch < 0 || result.authority.revision < 0 ||
        !['baseline-required', 'matches', 'changed'].includes(result.comparison) ||
        (result.work && (!bound(result.work) || result.work.schema !== 'np-work-version-v1')) ||
        (result.authority.state !== 'unmanaged' && !result.work) ||
        !/^np-native-state-v1:sha256:[a-f0-9]{64}$/.test(result.current?.fingerprint) ||
        result.current.snapshot?.native?.ID !== binding.post ||
        result.current.snapshot.native.post_author !== binding.actor) refuse('文章身份或当前状态无法核实。');
    version(result);
    return result;
  };
  const fill = (value) => {
    const content = value.work ? contentInput(value.work.content) : {
      title: value.current.snapshot.native.post_title, excerpt: value.current.snapshot.native.post_excerpt,
      markdown: '', terms: contentInput({ terms: value.current.snapshot.terms }).terms,
    };
    fields.forEach((field, index) => { field.value = content[['title', 'excerpt', 'markdown'][index]]; });
    terms = content.terms;
    termNames = (value.work?.content.terms ?? value.current.snapshot.terms).map((term) => term.name);
    initialInput = canonical(input());
    checkpoint = version(value);
    element('editor').disabled = false;
  };
  const run = async (action, failureMessage) => {
    if (busy) return;
    busy = true;
    controls();
    try { await action(); } catch (failure) {
      status.textContent = pending?.action === 'upload-image' ?
        '图片原操作尚未完成核查；请确认仍有文章编辑与上传权限，再核查或明确结束。' :
        pending ? '原操作尚未确认；保留记录，请核查结果，不要另行保存或发布。' :
        (failure instanceof Error && /[\u3400-\u9fff]/.test(failure.message) ?
          failure.message : failureMessage ?? '无法核实内容、权限或服务器状态，请重新检查。');
    } finally {
      busy = false;
      controls();
    }
  };
  const clearRecord = (record) => {
    if (canonical(slotRead()) !== canonical(record)) refuse('操作记录已改变，请重新核查。');
    localStorage.removeItem(slot);
    if (localStorage.getItem(slot) !== null) refuse('操作记录未能完成核查。');
    pending = null;
    original = null;
    uploaded = null;
  };
  const insertImage = (record) => {
    if (!uploaded || pending?.action !== 'upload-image' ||
        canonical(slotRead()) !== canonical(record)) refuse('请先准确核查这次图片上传。');
    const markdown = `![](${uploaded.reference})`;
    invalidate();
    if (!fields[2].value.includes(markdown)) fields[2].value += `\n\n${markdown}\n`;
    compare();
    clearRecord(record);
    element('author-image').value = '';
    status.textContent = '已插入核实后的图片引用，尚未保存或发布。';
  };
  const mediaResult = async (record, result) => {
    const abandoned = result.schema === 'np-media-abandoned-result-v1';
    const keys = abandoned ?
      'action,actor,attachment,files_may_remain,operation_id,post,request_hash,schema,site' :
      'action,actor,attachment,media,media_digest,operation_id,post,reference,request,request_hash,schema,site';
    if (!bound(result) || Object.keys(result).sort().join(',') !== keys ||
        result.operation_id !== record.operation_id || result.request_hash !== record.request_hash ||
        result.action !== (abandoned ? 'abandon-upload' : 'upload-image') ||
        result.schema !== (abandoned ? 'np-media-abandoned-result-v1' : 'np-media-upload-result-v1')) {
      refuse('图片原操作结果无法准确核实。');
    }
    if (abandoned) {
      if (result.attachment !== null || result.files_may_remain !== true) refuse('结束结果无法准确核实。');
      return true;
    }
    const metadata = result.request;
    if (!metadata || Object.keys(metadata).sort().join(',') !==
        'action,actor,base,expected_epoch,expected_revision,length,mime,operation_id,post,schema,sha256,site' ||
        !bound(metadata) || metadata.action !== 'upload-image' || metadata.schema !== 'np-media-upload-request-v1' ||
        !['image/png', 'image/jpeg'].includes(metadata.mime) ||
        !Number.isSafeInteger(metadata.length) || metadata.length < 1 || metadata.length > 5242880 ||
        !['expected_epoch', 'expected_revision'].every((key) => Number.isSafeInteger(metadata[key]) && metadata[key] >= 0) ||
        !/^np-native-state-v1:sha256:[a-f0-9]{64}$/.test(metadata.base) || !/^[a-f0-9]{64}$/.test(metadata.sha256) ||
        metadata.operation_id !== record.operation_id || await hash(canonical(metadata)) !== record.request_hash ||
        !Number.isSafeInteger(result.attachment) || result.attachment < 1 || result.attachment > 9999999999 ||
        result.reference !== `notepress-media:${result.attachment}` || result.media?.id !== result.attachment ||
        result.media.owner !== binding.actor || result.media.mime !== metadata.mime ||
        result.media_digest !== `np-media-upload-v1:sha256:${await hash(canonical(result.media))}`) {
      refuse('图片身份、原输入或媒体结果无法核实。');
    }
    return false;
  };
  const recover = async (record) => {
    missing = false;
    let result;
    try {
      result = await read(`${path}/operations/${record.operation_id}?request_hash=${record.request_hash}`);
    } catch (failure) {
      missing = failure.code === 'notepress_pending';
      throw failure;
    }
    if (record.action === 'upload-image') {
      const abandoned = await mediaResult(record, result);
      let fresh;
      try { fresh = await state(); } catch {}
      if (canonical(slotRead()) !== canonical(record)) refuse('操作记录已改变，请重新核查。');
      const insertNow = !abandoned && original?.record.request_hash === record.request_hash &&
        original.generation === generation && original.content === canonical(input());
      invalidate();
      observed = fresh ?? observed;
      needsCheck = !fresh;
      original = null;
      compare();
      if (abandoned) {
        clearRecord(record);
        needsCheck = true;
        status.textContent = '这次上传已明确结束，没有已提交的附件；文件可能残留。请重新检查文章。';
      } else {
        uploaded = result;
        if (insertNow) insertImage(record);
        else status.textContent = '已核实原图片；当前输入保留，请明确插入已上传图片。';
      }
      return;
    }
    const schema = { 'adopt-work': 'np-work-result-v1', 'save-work': 'np-work-result-v1',
      'reconcile-work': 'np-reconciliation-result-v1', 'release-work': 'np-owner-result-v1',
      'publish-work': 'np-qualified-publication-result-v1' }[record.action];
    const refused = result.schema === 'np-operation-refusal-v1';
    const refusalValid = refused && result.outcome === 'not-committed' &&
      typeof result.reason === 'string' && /^[a-z][a-z0-9_]{0,95}$/.test(result.reason) &&
      Object.keys(result).sort().join(',') === 'action,actor,operation_id,outcome,post,reason,request_hash,schema,site';
    if (!bound(result) || (refused ? !refusalValid : result.schema !== schema) || result.action !== record.action ||
        result.operation_id !== record.operation_id || result.request_hash !== record.request_hash) {
      refuse('原操作结果无法准确核实。');
    }
    let fresh;
    try { fresh = await state(); } catch {}
    clearRecord(record);
    invalidate();
    observed = fresh;
    needsCheck = !fresh;
    if (refused) {
      needsCheck = true;
      compare();
      status.textContent = '原操作已确认未提交；当前输入保留，请重新检查并确认差异。';
      return;
    }
    if (!fresh) {
      status.textContent = '原操作已准确确认；当前状态未能读取，请重新检查。';
      return;
    }
    const current = record.action === 'release-work' ?
      fresh.authority.state === 'released' && fresh.authority.writer_epoch === result.writer_epoch &&
        fresh.authority.revision === result.revision :
      fresh.authority.state === 'active' && fresh.work?.operation_id === result.operation_id &&
        fresh.work.writer_epoch === result.writer_epoch && fresh.work.revision === result.revision &&
        fresh.work.content_digest === result.content_digest && fresh.current.fingerprint === result.base;
    if (current) checkpoint = version(fresh);
    compare();
    status.textContent = current ? '原操作已准确确认；当前输入保留，编辑不会自动保存。' :
      '原操作已准确确认，但服务器已有其他变化；请查看差异。';
    if (current && record.action === 'publish-work') {
      const source = fresh.public_source;
      const native = fresh.current.snapshot.native;
      const content = source?.version.content;
      if (source?.current && canonical(source.operation) === canonical(result) && native.post_status === 'publish' &&
          native.permalink === result.link && native.post_title === content.title &&
          native.post_excerpt === content.excerpt && native.post_content === content.html &&
          canonical(fresh.current.snapshot.terms) === canonical(content.terms)) {
        const link = new URL(result.link);
        if (!['http:', 'https:'].includes(link.protocol) || link.username || link.password) refuse('公开链接无法核实。');
        element('public-link').href = link.href;
        element('public-link').hidden = false;
        status.textContent = saved() ? '已准确读回同一篇公开文章。' :
          '原发布已准确读回；当前输入仍有未发布修改。';
      } else {
        status.textContent = '原发布操作已确认，但当前公开对应已变化；请核对。';
      }
    }
  };
  const execute = async (record, body, route, method) => {
    pending = record;
    localStorage.setItem(slot, JSON.stringify(record));
    if (canonical(slotRead()) !== canonical(record)) refuse('操作记录未能安全保留，已阻止写入。');
    original = { record, body: record.action === 'upload-image' ? null : body, route, method,
      generation, content: canonical(input()) };
    try { await send(route, body, method); } catch {}
    await recover(record);
  };
  element('author-image').addEventListener('change', () => {
    invalidate();
    status.textContent = '已选择图片；明确点击上传并插入后才会上传。';
  });
  element('author-upload').addEventListener('click', () => run(async () => {
    const file = element('author-image').files?.[0];
    if (notePressPreview.canUpload !== true || !observed || needsCheck || pending || journalUnavailable ||
        element('author-image').files?.length !== 1 || !file || !['image/png', 'image/jpeg'].includes(file.type) ||
        !Number.isSafeInteger(file.size) || file.size < 1 || file.size > 5242880) {
      refuse('请选择不超过 5 MiB 的 PNG/JPEG，并确认当前文章及上传权限。');
    }
    const before = version(observed);
    invalidate();
    const current = generation;
    const content = canonical(input());
    const bytes = new Uint8Array(await file.arrayBuffer());
    if (bytes.length !== file.size) refuse('图片读取不完整，已停止上传。');
    const metadata = { schema: 'np-media-upload-request-v1', action: 'upload-image', ...binding,
      operation_id: `ui-${[...crypto.getRandomValues(new Uint8Array(16))]
        .map((byte) => byte.toString(16).padStart(2, '0')).join('')}`,
      expected_epoch: observed.authority.writer_epoch, expected_revision: observed.authority.revision,
      base: observed.current.fingerprint, mime: file.type, length: bytes.length, sha256: await hash(bytes) };
    const requestHash = await hash(canonical(metadata));
    let binary = '';
    for (let offset = 0; offset < bytes.length; offset += 32768) {
      binary += String.fromCharCode(...bytes.subarray(offset, offset + 32768));
    }
    const body = { ...metadata, bytes: btoa(binary) };
    await locked(async () => {
      pending = slotRead();
      if (pending) refuse('请先核查原操作。');
      if (notePressPreview.canUpload !== true || current !== generation || before !== version(observed) ||
          content !== canonical(input()) || element('author-image').files?.[0] !== file) {
        refuse('读取期间图片、内容、权限或版本已变化，请重新检查。');
      }
      const record = { schema: 'np-author-journal-v1', origin: location.origin, ...binding,
        action: 'upload-image', operation_id: metadata.operation_id, request_hash: requestHash };
      await execute(record, body, `${path}/media`, 'POST');
    });
  }));
  element('author-insert').addEventListener('click', () => run(() => locked(async () => {
    const record = slotRead();
    if (!record || record.action !== 'upload-image') refuse('没有待确认的图片操作。');
    await recover(record);
    if (uploaded) insertImage(record);
  })));
  element('author-abandon').addEventListener('click', () => run(() => locked(async () => {
    const record = slotRead();
    if (!record || record.action !== 'upload-image' || uploaded || notePressPreview.canUpload !== true) {
      refuse('请核查原图片操作及当前上传权限。');
    }
    try {
      await send(`${path}/media-abandon`, { schema: 'np-media-abandon-request-v1', ...binding,
        operation_id: record.operation_id, request_hash: record.request_hash });
    } catch {}
    await recover(record);
  })));
  const confirmationRequired = () => observed.comparison === 'changed' || checkpoint !== version(observed);
  const confirmed = () => confirmation === canonical({ state: observed, content: input() });
  const mutate = async (action) => {
    if (!observed || needsCheck || journalUnavailable) refuse('请先检查当前文章。');
    if (confirmationRequired() && !confirmed()) {
      element('comparison').open = true;
      refuse('服务器状态已有变化，请查看差异并明确确认。');
    }
    const content = input();
    const before = version(observed);
    const preview = qualification;
    if (action === 'publish-work' && (!preview || !saved() ||
        preview.preview.claims.expires_at * 1000 <= Date.now())) refuse('请先保存当前输入，并重新检查预览。');
    const body = { schema: action === 'publish-work' ? 'np-qualified-publication-request-v1' : 'np-work-request-v1',
      action, ...binding, operation_id: `ui-${[...crypto.getRandomValues(new Uint8Array(16))]
        .map((byte) => byte.toString(16).padStart(2, '0')).join('')}`,
      expected_epoch: observed.authority.writer_epoch, expected_revision: observed.authority.revision,
      base: observed.current.fingerprint, content: ['release-work', 'publish-work'].includes(action) ? null : content };
    if (body.content === null) body.expected_content_digest = observed.work.content_digest;
    if (action === 'publish-work') body.preview_receipt = preview.preview.receipt;
    invalidate();
    const current = generation;
    let prepared = body;
    if (body.content !== null) {
      const response = await send(`${path}/prepare`, { ...body, schema: 'np-work-prepare-request-v1' });
      const digest = response.request?.expected_content_digest;
      prepared = { ...body, expected_content_digest: digest };
      if (response.schema !== 'np-work-preparation-v1' || response.write_authorized !== false ||
          !/^np-content-v2:sha256:[a-f0-9]{64}$/.test(digest) ||
          canonical(response.request) !== canonical(prepared) ||
          response.request_hash !== await hash(canonical(prepared))) refuse('准备结果改变了原输入，已停止写入。');
    }
    const requestHash = await hash(canonical(prepared));
    await locked(async () => {
      pending = slotRead();
      if (pending) refuse('请先核查原操作。');
      if (current !== generation || before !== version(observed) || canonical(content) !== canonical(input()) ||
          (preview && preview.preview.claims.expires_at * 1000 <= Date.now())) refuse('确认期间内容或版本已变化，请重新检查。');
      const record = { schema: 'np-author-journal-v1', origin: location.origin, ...binding, action,
        operation_id: body.operation_id, request_hash: requestHash };
      const route = { 'adopt-work': 'adopt', 'save-work': 'work', 'reconcile-work': 'reconcile',
        'release-work': 'release', 'publish-work': 'publish' }[action];
      await execute(record, prepared, `${path}/${route}`, action === 'save-work' ? 'PUT' : 'POST');
    });
  };
  element('author-check').addEventListener('click', () => run(async () => {
    invalidate();
    needsCheck = true;
    observed = await state();
    needsCheck = false;
    if (checkpoint === undefined) fill(observed);
    pending = slotRead();
    compare();
    status.textContent = pending ? '发现未确认操作，请先核查原结果。' :
      '已检查当前文章；服务器内容只作对照，没有替换输入。';
  }));
  element('author-load').addEventListener('click', () => run(async () => {
    const before = canonical(input());
    const previous = version(observed);
    invalidate();
    const current = generation;
    const fresh = await state();
    if (current !== generation || previous !== version(fresh) || before !== canonical(input()) || !fresh.work) {
      refuse('确认期间内容或服务器版本已变化，请重新比较。');
    }
    previousInput = { content: input(), names: termNames, checkpoint };
    element('local-previous').textContent = describe(previousInput.content, previousInput.names);
    element('local-recovery').hidden = false;
    observed = fresh;
    fill(fresh);
    compare();
    status.textContent = '已明确载入服务器工作稿；尚未保存或发布。';
  }));
  element('author-restore').addEventListener('click', () => {
    if (!previousInput || busy) return;
    fields.forEach((field, index) => { field.value = previousInput.content[['title', 'excerpt', 'markdown'][index]]; });
    terms = previousInput.content.terms;
    termNames = previousInput.names;
    checkpoint = previousInput.checkpoint;
    invalidate();
    compare();
    status.textContent = '已恢复刚才的页面输入，尚未保存；请核对服务器差异。';
  });
  element('author-confirm').addEventListener('change', () => {
    confirmation = element('author-confirm').checked && observed ? canonical({ state: observed, content: input() }) : null;
  });
  fields.forEach((field) => field.addEventListener('input', () => {
    invalidate();
    compare();
    status.textContent = '输入已变化，尚未保存；旧预览已失效。';
  }));
  element('author-save').addEventListener('click', () => run(() => mutate(observed?.authority.state !== 'active' ?
    'adopt-work' : observed.comparison === 'changed' ? 'reconcile-work' : 'save-work')));
  element('author-publish').addEventListener('click', () => run(() => mutate('publish-work')));
  element('author-release').addEventListener('click', () => run(() => mutate('release-work')));
  element('author-recover').addEventListener('click', () => run(() => locked(async () => {
    pending = slotRead();
    if (!pending) refuse('没有待核查的操作，请检查当前文章。');
    await recover(pending);
  })));
  element('author-retry').addEventListener('click', () => run(() => locked(async () => {
    pending = slotRead();
    if (!pending || pending.action === 'upload-image' || !original ||
        original.record.request_hash !== pending.request_hash) refuse('没有可重试的原请求。');
    try { await recover(pending); return; } catch { if (!missing) throw new Error('原结果尚无法核实。'); }
    await execute(original.record, original.body, original.route, original.method);
  })));
  element('preview-check').addEventListener('click', () => run(async () => {
    if (!observed || needsCheck || pending || !saved()) refuse('请先保存当前输入，再检查预览。');
    const wantsTheme = previewTheme.checked;
    const requestedMode = wantsTheme ? '活动主题预览' : '内置预览';
    const before = version(observed);
    invalidate();
    const current = generation;
    status.textContent = `正在读取 WordPress 工作稿，准备${requestedMode}…`;
    const fresh = await state().catch(() => null);
    if (current !== generation) return;
    if (!fresh) refuse('未能核实工作稿状态，请重新检查并预览。');
    if (version(fresh) !== before || !saved()) refuse('内容或版本已变化，请重新检查。');
    const request = { schema: 'np-preview-request-v1', ...binding, writer_epoch: fresh.authority.writer_epoch,
      revision: fresh.work.revision, work_operation: fresh.work.operation_id,
      base: fresh.current.fingerprint, content_digest: fresh.work.content_digest };
    const displayHeaders = wantsTheme ? { 'X-NotePress-Preview': 'theme' } : {};
    let result;
    try {
      result = await send(`${path}/preview`, request, 'POST', displayHeaders);
    } catch (failure) {
      if (current !== generation) return;
      if (failure.code === 'notepress_render_timeout') {
        refuse('工作稿预览渲染超时。请再次点击检查并预览。');
      }
      if (failure.code === 'notepress_snapshot_media_missing_or_outside') {
        refuse('工作稿预览暂时无法读取引用图片。请确认附件可用，再点击检查并预览。');
      }
      if (failure.status === 422) {
        refuse('工作稿无法通过预览校验。请检查正文、图片引用或公式，再点击检查并预览。');
      }
      refuse('未能加载工作稿预览。请重新检查并预览。');
    }
    if (current !== generation) return;
    const claims = result.preview?.claims;
    if (result.schema !== 'np-http-preview-v1' || result.document_version !== 'np-preview-document-v1' ||
        result.write_authorized !== false || result.preview?.write_authorized !== false ||
        typeof result.document !== 'string' || result.document.length > 2097152 || !claims ||
        Object.entries(request).some(([key, value]) => key !== 'schema' && claims[key] !== value) ||
        typeof result.preview.receipt !== 'string' ||
        !Number.isSafeInteger(claims.expires_at) || claims.expires_at * 1000 <= Date.now()) refuse('预览无法核实，请重新检查。');
    qualification = result;
    frame.setAttribute('sandbox', '');
    element('preview-title').textContent = fresh.work.content.title;
    element('preview-excerpt').textContent = fresh.work.content.excerpt;
    frame.srcdoc = result.document;
    frame.hidden = false;
    const notice = typeof result.display_notice === 'string' ? result.display_notice : '内置预览';
    status.textContent = `WordPress 工作稿 #${binding.post} · r${fresh.work.revision} · 当前显示：${notice}`;
    previewOpen.hidden = false;
    expiry = setTimeout(() => {
      if (current !== generation) return;
      invalidate();
      status.textContent = '预览已过期，请重新检查并预览。';
    }, Math.min(claims.expires_at * 1000 - Date.now(), 300000));
  }, '未能加载工作稿预览。请重新检查并预览。'));
  previewOpen.addEventListener('click', () => {
    if (!qualification || reader.open) return;
    element('reader-heading').textContent = status.textContent;
    readerFrame.srcdoc = qualification.document;
    reader.showModal();
  });
  reader.addEventListener('close', () => {
    if (reader.open) return;
    readerFrame.removeAttribute('srcdoc');
    if (qualification && previewOpen.getClientRects().length) previewOpen.focus();
    else element('work-preview-heading').focus();
  });
  window.addEventListener('storage', (event) => {
    if (event.key !== slot) return;
    needsCheck = true;
    uploaded = null;
    invalidate();
    try { pending = slotRead(); } catch {}
    controls();
    status.textContent = '另一标签页的操作状态已变化，请检查当前文章；输入未替换。';
  });
  window.addEventListener('beforeunload', (event) => {
    if (observed && (pending || canonical(input()) !==
        (observed.work ? canonical(contentInput(observed.work.content)) : initialInput))) {
      event.preventDefault();
      event.returnValue = '';
    }
  });
  run(async () => {
    observed = await state();
    fill(observed);
    needsCheck = false;
    pending = slotRead();
    compare();
    if (pending) await locked(() => recover(pending));
    else status.textContent = observed.work ? '已载入选定文章的工作稿，编辑后请明确保存。' :
      '此文章尚无共享原文；请提供并确认 Markdown，明确接入不会修改公开稿。';
  });
})();
