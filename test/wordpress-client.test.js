'use strict';

const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const https = require('node:https');
const path = require('node:path');
const { after, before, test } = require('node:test');
const { URL } = require('node:url');
const { createWordPressClient } = require('../src/wordpress-client');
const { createPairedWordPressClient, pairedRequestHash } = require('../src/paired-client');
const crypto = require('node:crypto');

let fixtureDir;
let certPem;

before(() => {
  const scratch = process.env.WORDPRESS_TEST_SCRATCH || process.env.TMPDIR || require('node:os').tmpdir();
  fs.mkdirSync(scratch, { recursive: true });
  fixtureDir = fs.mkdtempSync(path.join(scratch, 'wordpress-client-'));
  const keyPath = path.join(fixtureDir, 'key.pem');
  const certPath = path.join(fixtureDir, 'cert.pem');
  const openssl = process.env.OPENSSL_BIN || 'openssl';
  const result = spawnSync(openssl, [
    'req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', keyPath,
    '-out', certPath, '-days', '2', '-subj', '/CN=127.0.0.1',
    '-addext', 'subjectAltName=IP:127.0.0.1',
  ], { encoding: 'utf8', windowsHide: true });
  assert.equal(result.status, 0, `synthetic TLS certificate generation failed: ${result.stderr}`);
  certPem = fs.readFileSync(certPath);
});

after(() => {
  if (fixtureDir) fs.rmSync(fixtureDir, { recursive: true, force: true });
});

async function startServer(handler) {
  const key = fs.readFileSync(path.join(fixtureDir, 'key.pem'));
  const cert = fs.readFileSync(path.join(fixtureDir, 'cert.pem'));
  const server = https.createServer({ key, cert }, handler);
  await new Promise((resolve, reject) => {
    server.once('error', reject);
    server.listen(0, '127.0.0.1', resolve);
  });
  const address = server.address();
  return {
    server,
    siteUrl: `https://127.0.0.1:${address.port}/subsite`,
    clientOptions: { username: 'synthetic-author', secret: 'synthetic-secret', trustedCa: certPem },
  };
}

async function closeServer(server) {
  await new Promise((resolve) => server.close(resolve));
}

function routeOf(req) {
  return new URL(req.url, 'https://fixture.invalid').searchParams.get('rest_route');
}

function sendJson(res, status, body, headers = {}) {
  const bytes = Buffer.from(JSON.stringify(body), 'utf8');
  res.writeHead(status, { 'Content-Type': 'application/json; charset=utf-8', 'Content-Length': bytes.length, ...headers });
  res.end(bytes);
}

function baseClientOptions(siteUrl, clientOptions) {
  return { siteUrl, ...clientOptions };
}

function pairedDiscovery(home) {
  return {
    site: { kind: 'home-url-bound', home_url: home,
      id: 'np-home-sha256:' + crypto.createHash('sha256').update(home).digest('hex') },
    actor: 23, protocol: { version: '1-controlled-candidate', mode: 'paired-controlled' },
    features: Object.fromEntries(['list_posts', 'operation_read', 'work_read', 'prepare_work', 'adopt_work',
      'operation_end', 'operation_status',
      'save_work', 'reconcile_work', 'release_work', 'create_draft', 'preview', 'preview_receipt', 'publish', 'media_write']
      .map(name => [name, true])),
    versions: {
      fingerprint: null, content: null, render: null,
      work_state: 'np-work-state-v1', work_preparation: 'np-work-preparation-v1',
      work_preparation_request: 'np-work-prepare-request-v1', operation_result: 'np-work-result-v1',
      owner_operation_result: 'np-owner-result-v1', operation_refusal_result: 'np-operation-refusal-v1',
      operation_end_request: 'np-operation-end-request-v1', operation_terminal: 'np-operation-terminal-v1',
      draft_request: 'np-draft-request-v1', draft_operation_result: 'np-draft-result-v1',
      media_upload_request: 'np-media-upload-request-v1', media_upload_result: 'np-media-upload-result-v1',
      media_abandoned_result: 'np-media-abandoned-result-v1', reconciliation_operation_result: 'np-reconciliation-result-v1',
      publication_operation_result: 'np-publication-result-v1',
      http_preview: 'np-http-preview-v1', preview_document: 'np-preview-document-v1',
      preview_qualification: 'np-preview-v1', qualified_publication_operation_result: 'np-qualified-publication-result-v1',
    },
    internal_renderer: { available: true, missing: [] },
  };
}

async function pairedFixture(t, respond, transform = discovery => discovery,
  userCapabilities = { edit_posts: true, publish_posts: true, upload_files: true }, coreActor = () => 23) {
  const requests = [];
  const fixture = await startServer((req, res) => {
    const route = routeOf(req);
    const discovery = pairedDiscovery(`https://${req.headers.host}/subsite/`);
    requests.push({ route, method: req.method, url: req.url, authorization: req.headers.authorization });
    if (route === '/') return sendJson(res, 200, { routes: { '/wp/v2/posts': {}, '/wp/v2/media': {} } });
    if (route === '/wp/v2/users/me') return sendJson(res, 200, {
      id: coreActor(), capabilities: userCapabilities,
    });
    if (route === '/notepress/v1/capabilities') return sendJson(res, 200, transform(discovery));
    const chunks = [];
    req.on('data', chunk => chunks.push(chunk));
    req.on('end', () => {
      const raw = Buffer.concat(chunks).toString('utf8');
      respond({ req, res, route, discovery, body: raw ? JSON.parse(raw) : undefined });
    });
  });
  t.after(() => closeServer(fixture.server));
  return { ...fixture, requests, client: createPairedWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions)) };
}

function workRequest(site, action = 'adopt-work') {
  return {
    schema: 'np-work-request-v1', action, site, actor: 23, post: 41, operation_id: 'synthetic:work',
    expected_epoch: 0, expected_revision: 0, expected_content_digest: 'np-content-v2:sha256:' + 'b'.repeat(64),
    base: 'np-native-state-v1:sha256:' + 'c'.repeat(64),
    content: { markdown: '中文😀\r\n\t"\\\0', title: '标题', excerpt: '', terms: { post_tag: [], category: [2, 3] } },
  };
}

function terminalRequest(site, action = 'adopt-work') {
  return { schema: 'np-operation-end-request-v1', site, actor: 23, post: 41,
    action, operation_id: 'synthetic:terminal', request_hash: 'd'.repeat(64) };
}

function terminalReceipt(request, schema = 'np-operation-refusal-v1') {
  return { ...request, schema: 'np-operation-terminal-v1',
    outcome: schema === 'np-operation-refusal-v1' ? 'not-committed' : 'committed', result_schema: schema };
}

for (const missing of [['publish_posts'], ['upload_files'], ['publish_posts', 'upload_files']]) {
  test(`paired terminal cold recovery with missing ${missing.join(' and ')} preserves ordinary write gates`, async t => {
    const capabilities = { edit_posts: true, publish_posts: true, upload_files: true };
    for (const name of missing) capabilities[name] = false;
    const fixture = await pairedFixture(t, ({ res, body, discovery, route }) => {
      if (!/\/operation-(end|status)$/u.test(route)) return sendJson(res, 500, {});
      sendJson(res, 200, terminalReceipt(body ?? terminalRequest(discovery.site.id)));
    }, discovery => ({ ...discovery,
      features: { operation_end: true, operation_status: true },
      versions: { operation_end_request: 'np-operation-end-request-v1', operation_terminal: 'np-operation-terminal-v1' },
      internal_renderer: { available: false },
    }), capabilities);
    const request = terminalRequest(pairedDiscovery(fixture.siteUrl + '/').site.id);
    assert.deepEqual(await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
      terminalReceipt(request));
    const endClient = createPairedWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
    assert.deepEqual(await endClient.endOperation(request), terminalReceipt(request));
    assert.equal(fixture.requests.length, 6);
    assert.ok(fixture.requests.every(entry => entry.route !== '/'));
    const original = workRequest(request.site);
    const publish = { ...original, schema: 'np-qualified-publication-request-v1', action: 'publish-work',
      content: null, preview_receipt: 'synthetic-bound-receipt' };
    const media = { schema: 'np-media-upload-request-v1', action: 'upload-image', site: request.site, actor: 23, post: 41,
      operation_id: 'synthetic:image', expected_epoch: 0, expected_revision: 0, base: original.base,
      mime: 'image/png', bytes: 'YWJj', length: 3,
      sha256: 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad' };
    for (const client of [fixture.client, endClient]) {
      for (const [method, intent] of [['adoptWork', original], ['publish', publish], ['uploadImage', media]]) {
        await assert.rejects(client[method](intent, pairedRequestHash(intent)),
          error => error.code === 'MISSING_CAPABILITY' && !error.dispatched);
      }
      await assert.rejects(client.probe(), error => error.code === 'MISSING_CAPABILITY');
    }
    assert.deepEqual(fixture.requests.filter(entry => entry.method !== 'GET').map(entry => entry.route),
      ['/notepress/v1/posts/41/operation-end']);
    assert.equal(fixture.requests.filter(entry => entry.route.endsWith('/operation-status')).length, 1);
  });
}

test('paired terminal cold recovery requires primitive current edit_posts and bound core identity', async t => {
  for (const editPosts of [false, undefined, 'true', 1, []]) {
    const fixture = await pairedFixture(t, ({ res }) => sendJson(res, 500, {}),
      discovery => discovery, { edit_posts: editPosts, publish_posts: true, upload_files: true });
    const request = terminalRequest(pairedDiscovery(fixture.siteUrl + '/').site.id);
    await assert.rejects(fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
      error => error.code === 'MISSING_CAPABILITY' && error.capability === 'edit_posts' && !error.dispatched);
    await assert.rejects(fixture.client.endOperation(request),
      error => error.code === 'MISSING_CAPABILITY' && error.capability === 'edit_posts' && !error.dispatched);
    assert.equal(fixture.requests.length, 4);
    assert.ok(fixture.requests.every(entry => entry.method === 'GET' && !entry.route.endsWith('/operation-status')));
  }
  for (const transform of [
    discovery => ({ ...discovery, actor: '23' }),
    discovery => ({ ...discovery, actor: 24 }),
    discovery => ({ ...discovery, site: pairedDiscovery('https://foreign.invalid/').site }),
  ]) {
    const fixture = await pairedFixture(t, ({ res }) => sendJson(res, 500, {}), transform);
    const request = terminalRequest(pairedDiscovery(fixture.siteUrl + '/').site.id);
    await assert.rejects(fixture.client.endOperation(request),
      error => ['PAIRED_IDENTITY_MISMATCH', 'INVALID_RESPONSE'].includes(error.code) && !error.indeterminate);
    assert.equal(fixture.requests.length, 2);
    assert.ok(fixture.requests.every(entry => entry.method === 'GET'));
  }
});

test('paired terminal binding cannot satisfy ordinary service discovery or replace a pinned actor', async t => {
  let ordinaryDiscovery = false;
  let crossed = false;
  const fixture = await pairedFixture(t, ({ res, discovery }) =>
    sendJson(res, 200, terminalReceipt(terminalRequest(discovery.site.id))), discovery => {
    if (!ordinaryDiscovery) return { ...discovery, features: { operation_end: true, operation_status: true } };
    return { ...discovery, actor: crossed ? 24 : 23 };
  });
  const request = terminalRequest(pairedDiscovery(fixture.siteUrl + '/').site.id);
  await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action);
  const original = workRequest(request.site);
  await assert.rejects(fixture.client.adoptWork(original, pairedRequestHash(original)),
    error => error.code === 'PAIRED_PROTOCOL_UNSUPPORTED');
  assert.ok(fixture.requests.every(entry => entry.method === 'GET'));
  ordinaryDiscovery = true;
  crossed = true;
  await assert.rejects(fixture.client.probe(), error => error.code === 'PAIRED_IDENTITY_MISMATCH');
  crossed = false;
  assert.equal((await fixture.client.probe()).ownerID, 23);
  assert.deepEqual(await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
    terminalReceipt(request));
  assert.ok(fixture.requests.every(entry => entry.method === 'GET'));
});

for (const firstBinding of ['terminal', 'ordinary']) {
  test(`paired author pin rejects consistent core and discovery switch after ${firstBinding} binding`, async t => {
    let actor = 23;
    const fixture = await pairedFixture(t, ({ res, discovery }) =>
      sendJson(res, 200, { ...terminalReceipt(terminalRequest(discovery.site.id)), actor }),
    discovery => ({ ...discovery, actor }), undefined, () => actor);
    const request = terminalRequest(pairedDiscovery(fixture.siteUrl + '/').site.id);
    if (firstBinding === 'terminal') {
      assert.equal((await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action)).actor, 23);
    } else {
      assert.equal((await fixture.client.probe()).ownerID, 23);
    }
    actor = 24;
    await assert.rejects(fixture.client.probe(), error => error.code === 'PAIRED_IDENTITY_MISMATCH');
    await assert.rejects(fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
      error => error.code === 'INVALID_RESPONSE' && !error.indeterminate);
    actor = 23;
    assert.equal((await fixture.client.probe()).ownerID, 23);
    assert.equal((await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action)).actor, 23);
    assert.ok(fixture.requests.every(entry => entry.method === 'GET'));
  });
}

test('paired terminal end and status preserve the original tuple and strictly map action outcomes', async t => {
  const sent = [];
  let resultSchema = 'np-operation-refusal-v1';
  const fixture = await pairedFixture(t, ({ req, res, body, route, discovery }) => {
    const request = terminalRequest(discovery.site.id);
    if (route.endsWith('/operation-status')) {
      assert.equal(req.method, 'GET');
      assert.equal(body, undefined);
      const query = new URL(req.url, 'https://fixture.invalid').searchParams;
      assert.deepEqual([...query.keys()].sort(), ['action', 'operation_id', 'request_hash', 'rest_route']);
      request.action = query.get('action');
      assert.equal(query.get('operation_id'), request.operation_id);
      assert.equal(query.get('request_hash'), request.request_hash);
    } else {
      assert.equal(route, '/notepress/v1/posts/41/operation-end');
      assert.equal(req.method, 'POST');
      assert.deepEqual(body, { ...request, action: body.action });
      request.action = body.action;
    }
    sent.push(route);
    sendJson(res, 200, terminalReceipt(request, resultSchema));
  });
  const { site } = await fixture.client.probe();
  for (const [action, schema] of [['adopt-work', 'np-work-result-v1'], ['save-work', 'np-work-result-v1'],
    ['reconcile-work', 'np-reconciliation-result-v1'], ['release-work', 'np-owner-result-v1'],
    ['publish-work', 'np-publication-result-v1'], ['publish-work', 'np-qualified-publication-result-v1'],
    ['save-work', 'np-operation-refusal-v1']]) {
    const request = terminalRequest(site.id, action);
    const before = structuredClone(request);
    resultSchema = schema;
    const expected = terminalReceipt(request, schema);
    assert.deepEqual(await fixture.client.endOperation(request), expected);
    assert.deepEqual(await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, action), expected);
    assert.deepEqual(request, before);
    assert.equal(Object.keys(expected).length, 9);
  }
  assert.equal(sent.length, 14);
  assert.ok(sent.every(route => /\/operation-(end|status)$/u.test(route)));
});

test('paired terminal rejects wrong types identities extra keys and schema outcome pairs after exactly one POST', async t => {
  let mutate = value => value;
  const fixture = await pairedFixture(t, ({ res, body, discovery }) => {
    sendJson(res, 200, mutate(terminalReceipt(body ?? terminalRequest(discovery.site.id))));
  });
  const { site } = await fixture.client.probe();
  const request = terminalRequest(site.id);
  const mutations = [
    value => ({ ...value, actor: '23' }), value => ({ ...value, post: '41' }),
    value => ({ ...value, actor: 24 }), value => ({ ...value, post: 42 }),
    value => ({ ...value, site: 'np-home-sha256:' + 'e'.repeat(64) }),
    value => ({ ...value, operation_id: 1 }), value => ({ ...value, operation_id: 'other' }),
    value => ({ ...value, action: ['adopt-work'] }), value => ({ ...value, action: 'save-work' }),
    value => ({ ...value, request_hash: 'e'.repeat(64) }), value => ({ ...value, request_hash: [] }),
    value => ({ ...value, schema: 'np-work-result-v1' }),
    value => ({ ...value, title: 'must not expose content' }),
    value => { const result = { ...value }; delete result.outcome; return result; },
    value => ({ ...value, outcome: 'committed' }),
    value => ({ ...value, result_schema: 'np-work-result-v1' }),
    value => ({ ...value, outcome: 'committed', result_schema: 'np-owner-result-v1' }),
    value => ({ ...value, outcome: 'committed', result_schema: 'np-draft-result-v1' }),
    value => ({ ...value, outcome: 'committed', result_schema: 'np-media-upload-result-v1' }),
    value => ({ ...value, outcome: 'unknown' }),
  ];
  for (const change of mutations) {
    mutate = change;
    const before = fixture.requests.length;
    await assert.rejects(fixture.client.endOperation(request), error =>
      error.code === 'INVALID_RESPONSE' && error.dispatched && error.indeterminate);
    assert.equal(fixture.requests.length, before + 1);
    await assert.rejects(fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
      error => error.code === 'INVALID_RESPONSE' && error.dispatched && !error.indeterminate);
    assert.equal(fixture.requests.length, before + 2);
  }
  assert.ok(fixture.requests.slice(3).every(request => /\/operation-(end|status)$/u.test(request.route)));
});

test('paired terminal invalid input is rejected before dispatch including boxed actions and numeric identities', async t => {
  const fixture = await pairedFixture(t, ({ res }) => sendJson(res, 500, {}));
  const { site } = await fixture.client.probe();
  const request = terminalRequest(site.id);
  for (const patch of [{ action: ['adopt-work'] }, { action: new String('adopt-work') },
    { action: 'create-draft' }, { action: 'upload-image' }, { actor: '23' }, { post: '41' }, { post: 0 },
    { post: Number.MAX_SAFE_INTEGER + 1 }, { request_hash: 'D'.repeat(64) }, { request_hash: [] },
    { operation_id: 1 }, { operation_id: '' }, { site: 1 }, { actor: 24 }, { extra: true }]) {
    await assert.rejects(fixture.client.endOperation({ ...request, ...patch }),
      error => error.code === 'INVALID_ARGUMENT' && !error.dispatched);
  }
  for (const [post, operation, hash, action] of [[0, request.operation_id, request.request_hash, request.action],
    [41, 1, request.request_hash, request.action], [41, request.operation_id, request.request_hash, ['adopt-work']],
    [41, request.operation_id, request.request_hash, 'abandon-upload']]) {
    await assert.rejects(fixture.client.getOperationStatus(post, operation, hash, action),
      error => error.code === 'INVALID_ARGUMENT' && !error.dispatched);
  }
  assert.equal(fixture.requests.length, 3);
});

test('paired terminal requires explicit feature and version discovery before sending', async t => {
  for (const [group, key] of [['features', 'operation_end'], ['features', 'operation_status'],
    ['versions', 'operation_terminal'], ['versions', 'operation_end_request']]) {
    const fixture = await pairedFixture(t, ({ res }) => sendJson(res, 500, {}),
      discovery => ({ ...discovery, [group]: { ...discovery[group], [key]: group === 'features' ? false : 'future' } }));
    await assert.rejects(fixture.client.endOperation(terminalRequest(pairedDiscovery(fixture.siteUrl + '/').site.id)),
      error => error.code === 'PAIRED_PROTOCOL_UNSUPPORTED' && !error.dispatched);
    assert.equal(fixture.requests.length, 2);
    assert.ok(fixture.requests.every(request => request.method === 'GET'));
  }
});

test('paired terminal unknown POST is never repeated and recovery uses only the original status', async t => {
  let failure = 'disconnect';
  const fixture = await pairedFixture(t, ({ req, res, body, discovery, route }) => {
    if (route.endsWith('/operation-end')) {
      if (failure === 'disconnect') return req.socket.destroy();
      return sendJson(res, 503, { code: 'notepress_internal_pending' });
    }
    assert.equal(route, '/notepress/v1/posts/41/operation-status');
    assert.equal(body, undefined);
    if (failure === 'missing') return sendJson(res, 503, { code: 'notepress_internal_pending' });
    sendJson(res, 200, terminalReceipt(terminalRequest(discovery.site.id)));
  });
  const { site } = await fixture.client.probe();
  const request = terminalRequest(site.id);
  await assert.rejects(fixture.client.endOperation(request), error => error.dispatched && error.indeterminate);
  assert.equal(fixture.requests.filter(request => request.method === 'POST').length, 1);
  assert.deepEqual(await fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
    terminalReceipt(request));
  failure = 'missing';
  await assert.rejects(fixture.client.getOperationStatus(41, request.operation_id, request.request_hash, request.action),
    error => error.code === 'HTTP_ERROR' && !error.indeterminate);
  assert.equal(fixture.requests.filter(request => request.method === 'POST').length, 1);
  await assert.rejects(fixture.client.endOperation({ ...request, operation_id: 'synthetic:explicit-second' }),
    error => error.code === 'HTTP_ERROR' && error.dispatched && error.indeterminate);
  assert.equal(fixture.requests.filter(request => request.method === 'POST').length, 2);
  assert.equal(fixture.requests.length, 7);
});

test('paired discovery pins configured HTTPS home and core actor without trusting legacy version slots', async t => {
  const fixture = await pairedFixture(t, ({ res }) => sendJson(res, 404, {}));
  const identity = await fixture.client.probe();
  assert.equal(identity.ownerID, 23);
  assert.equal(identity.site.home_url, fixture.siteUrl + '/');
  assert.equal(identity.site.id, pairedDiscovery(fixture.siteUrl + '/').site.id);
  assert.equal(fixture.requests.length, 3);
  assert.ok(fixture.requests.every(request => request.url.startsWith('/subsite/index.php?rest_route=')));
  assert.ok(fixture.requests.every(request => request.authorization ===
    `Basic ${Buffer.from('synthetic-author:synthetic-secret').toString('base64')}`));
  for (const request of fixture.requests) assert.ok(!request.url.includes('synthetic-secret'));
});

test('paired discovery refuses unsupported service, renderer, feature, version, site and actor without native writes', async t => {
  const mutations = [
    discovery => ({ ...discovery, protocol: null }),
    discovery => ({ ...discovery, features: { ...discovery.features, publish: false } }),
    discovery => ({ ...discovery, versions: { ...discovery.versions, work_state: 'future' } }),
    discovery => ({ ...discovery, internal_renderer: { available: false } }),
    discovery => ({ ...discovery, actor: 24 }),
    discovery => ({ ...discovery, site: { ...discovery.site, id: 'np-home-sha256:' + '0'.repeat(64) } }),
    discovery => ({ ...discovery, site: pairedDiscovery('https://foreign.invalid/').site }),
  ];
  for (const mutate of mutations) {
    const fixture = await pairedFixture(t, ({ res }) => sendJson(res, 500, {}), mutate);
    await assert.rejects(fixture.client.probe(), error =>
      ['PAIRED_PROTOCOL_UNSUPPORTED', 'PAIRED_IDENTITY_MISMATCH', 'INVALID_RESPONSE'].includes(error.code));
    assert.ok(fixture.requests.every(request => request.method === 'GET'));
  }
});

test('paired prepare preserves the original frozen request and verifies its derived digest and hash', async t => {
  let corrupt = false;
  const fixture = await pairedFixture(t, ({ res, body }) => {
    const request = { ...body, schema: 'np-work-request-v1', expected_content_digest: 'np-content-v2:sha256:' + 'b'.repeat(64) };
    if (corrupt) request.content.title = 'unapproved replacement';
    sendJson(res, 200, { schema: 'np-work-preparation-v1', request, request_hash: pairedRequestHash(request),
      write_authorized: false });
  });
  const { site } = await fixture.client.probe();
  const request = workRequest(site.id);
  request.schema = 'np-work-prepare-request-v1';
  delete request.expected_content_digest;
  const original = JSON.parse(JSON.stringify(request));
  const prepared = await fixture.client.prepareWork(request);
  assert.equal(prepared.request.schema, 'np-work-request-v1');
  assert.equal(prepared.request_hash, pairedRequestHash(prepared.request));
  assert.deepEqual(request, original);
  corrupt = true;
  await assert.rejects(fixture.client.prepareWork(request), error => error.code === 'INVALID_RESPONSE');
  assert.equal(fixture.requests.filter(entry => entry.route.endsWith('/prepare')).length, 2);
  assert.ok(fixture.requests.every(entry => !entry.route.endsWith('/adopt')));
});

test('paired prepare refuses numeric operation IDs that collide with the original string canonical hash', async t => {
  let numeric = false;
  const fixture = await pairedFixture(t, ({ res, body }) => {
    const request = { ...body, schema: 'np-work-request-v1',
      operation_id: numeric ? 1 : body.operation_id, expected_content_digest: 'np-content-v2:sha256:' + 'b'.repeat(64) };
    sendJson(res, 200, { schema: 'np-work-preparation-v1', request,
      request_hash: pairedRequestHash(request), write_authorized: false });
  });
  const { site } = await fixture.client.probe();
  const request = { ...workRequest(site.id), schema: 'np-work-prepare-request-v1', operation_id: '1' };
  delete request.expected_content_digest;
  const prepared = await fixture.client.prepareWork(request);
  assert.equal(prepared.request.operation_id, '1');
  assert.equal(pairedRequestHash(prepared.request), pairedRequestHash({ ...prepared.request, operation_id: 1 }));
  numeric = true;
  await assert.rejects(fixture.client.prepareWork(request), error =>
    error.code === 'INVALID_RESPONSE' && error.indeterminate === false);
  assert.equal(fixture.requests.filter(entry => entry.route.endsWith('/prepare')).length, 2);
  assert.ok(fixture.requests.every(entry => !entry.route.endsWith('/adopt')));
});

test('paired writes reject changed intent before dispatch and classify mismatched acknowledgements as unknown', async t => {
  let wire;
  const fixture = await pairedFixture(t, ({ res, body, req }) => {
    wire = body;
    assert.equal(req.method, 'POST');
    sendJson(res, 200, { ...body, schema: 'np-work-result-v1',
      post: 42, request_hash: pairedRequestHash(body) });
  });
  const { site } = await fixture.client.probe();
  const request = workRequest(site.id);
  const hash = pairedRequestHash(request);
  await assert.rejects(fixture.client.adoptWork({ ...request, actor: '23' }, hash),
    error => error.code === 'INVALID_ARGUMENT' && error.dispatched === false);
  await assert.rejects(fixture.client.adoptWork({ ...request, content: { ...request.content, title: 'changed' } }, hash),
    error => error.code === 'INVALID_ARGUMENT' && error.dispatched === false);
  const promise = fixture.client.adoptWork(request, hash);
  request.content.title = 'changed after call';
  await assert.rejects(promise, error => error.code === 'INVALID_RESPONSE' && error.dispatched && error.indeterminate);
  assert.equal(wire.content.title, '标题');
  assert.equal(fixture.requests.filter(entry => entry.method === 'POST').length, 1);
});

test('paired recovery uses the original operation and hash after one uncertain write without replay', async t => {
  let original;
  const fixture = await pairedFixture(t, ({ res, req, route, body }) => {
    if (req.method === 'POST') {
      original = { schema: 'np-work-result-v1', action: body.action, site: body.site, actor: body.actor, post: body.post,
        operation_id: body.operation_id, request_hash: pairedRequestHash(body), revision: 1 };
      return req.socket.destroy();
    }
    assert.equal(route, '/notepress/v1/posts/41/operations/synthetic:work');
    assert.equal(new URL(req.url, 'https://fixture.invalid').searchParams.get('request_hash'), original.request_hash);
    sendJson(res, 200, original);
  });
  const { site } = await fixture.client.probe();
  const request = workRequest(site.id);
  const hash = pairedRequestHash(request);
  await assert.rejects(fixture.client.adoptWork(request, hash), error =>
    error.code === 'TRANSPORT_ERROR' && error.dispatched && error.indeterminate);
  assert.deepEqual(await fixture.client.getOperation(41, request.operation_id, hash), original);
  assert.equal(fixture.requests.filter(entry => entry.method === 'POST').length, 1);
  assert.equal(fixture.requests.filter(entry => entry.route.includes('/operations/')).length, 1);
});

test('paired list and selected-work reads preserve pagination and reject crossed object identity', async t => {
  let crossed = false;
  const fixture = await pairedFixture(t, ({ req, res, route, discovery }) => {
    if (route === '/notepress/v1/posts') {
      const query = new URL(req.url, 'https://fixture.invalid').searchParams;
      assert.equal(query.get('page'), '2');
      assert.equal(query.get('per_page'), '1');
      return sendJson(res, 200, { site: discovery.site, actor: 23, page: 2, per_page: 1,
        total: 2, total_pages: 2, items: [{ id: 41, title: 'selected', owner: 23, type: 'post', status: 'draft' }] });
    }
    sendJson(res, 200, { schema: 'np-work-state-v1', site: discovery.site.id, actor: 23, post: crossed ? 42 : 41,
      authority: { state: 'unmanaged', writer_epoch: 0, revision: 0 }, work: null, comparison: 'baseline-required',
      current: { schema: 'np-native-state-v1', fingerprint: 'np-native-state-v1:sha256:' + 'c'.repeat(64),
        snapshot: { native: { post_type: 'post', post_author: 23 } } }, public_source: null, write_authorized: false });
  });
  const listing = await fixture.client.listPosts({ page: 2, perPage: 1 });
  assert.deepEqual(listing.items.map(item => item.id), [41]);
  const state = await fixture.client.getWork(41);
  assert.equal(state.work, null);
  assert.equal(state.comparison, 'baseline-required');
  crossed = true;
  await assert.rejects(fixture.client.getWork(41), error => error.code === 'INVALID_RESPONSE');
});

test('paired canonical rejects non-JSON, unsafe numbers, invalid Unicode and sparse or deep structures', () => {
  const request = workRequest('np-home-sha256:' + 'a'.repeat(64));
  for (const value of [1.5, Number.MAX_SAFE_INTEGER + 1, NaN, undefined, new Date(), '\ud800',
    { '中文': 'invalid key' }, [1, , 3]]) {
    assert.throws(() => pairedRequestHash({ ...request, content: value }), error => error.code === 'INVALID_ARGUMENT');
  }
  let deep = null;
  for (let index = 0; index < 33; index += 1) deep = [deep];
  assert.throws(() => pairedRequestHash({ ...request, content: deep }), error => error.code === 'INVALID_ARGUMENT');
  assert.equal(pairedRequestHash(request), pairedRequestHash({ ...request, actor: '23',
    content: { ...request.content, markdown: request.content.markdown.replace(/\r\n/gu, '\n') } }));
});

test('paired request hashes match independent PHP vectors for Unicode, control bytes, integers and media metadata', () => {
  const site = 'np-home-sha256:' + 'a'.repeat(64);
  const request = { ...workRequest(site), operation_id: 'synthetic:001' };
  assert.equal(pairedRequestHash(request), '61a1bbb56a12ce78d857e3fbca9972d2170aa6e3947b1c2ee8e6d00b03e65851');
  assert.equal(pairedRequestHash({ schema: 'np-draft-request-v1', action: 'create-draft', site,
    actor: 23, post: 0, operation_id: 'synthetic:draft', title: '新文章\r标题' }),
  '4a331094bda19a3c506ea6f2b2e2098a61b25f686600739047ae8b3db7ae7f57');
  const media = { schema: 'np-media-upload-request-v1', action: 'upload-image', site, actor: 23, post: 41,
    operation_id: 'synthetic:image', expected_epoch: 1, expected_revision: 2,
    base: request.base, mime: 'image/png', length: 3,
    sha256: 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad', bytes: 'YWJj' };
  assert.equal(pairedRequestHash(media), '797494b28722e32220021f713a6331c80493b6ab64123104a62ab334f629cbaf');
  assert.equal(pairedRequestHash(media), pairedRequestHash({ ...media, bytes: 'ZGlmZmVyZW50' }));
});

test('paired explicit write actions use their controlled routes, methods and original hashes', async t => {
  const schemas = { adopt: 'np-work-result-v1', work: 'np-work-result-v1', reconcile: 'np-reconciliation-result-v1',
    release: 'np-owner-result-v1', publish: 'np-qualified-publication-result-v1', media: 'np-media-upload-result-v1',
    'media-abandon': 'np-media-abandoned-result-v1', posts: 'np-draft-result-v1' };
  const sent = [];
  const fixture = await pairedFixture(t, ({ req, res, body, route }) => {
    const endpoint = route.split('/').at(-1);
    sent.push({ endpoint, method: req.method, body });
    const hash = endpoint === 'media-abandon' ? body.request_hash : pairedRequestHash(body);
    sendJson(res, 200, { schema: schemas[endpoint], site: body.site, actor: body.actor,
      post: endpoint === 'posts' ? 51 : body.post, action: body.action ?? 'abandon-upload',
      operation_id: body.operation_id, request_hash: hash });
  });
  const { site } = await fixture.client.probe();
  for (const [method, action] of [['adoptWork', 'adopt-work'], ['saveWork', 'save-work'],
    ['reconcileWork', 'reconcile-work'], ['releaseWork', 'release-work'], ['publish', 'publish-work']]) {
    const request = workRequest(site.id, action);
    if (['release-work', 'publish-work'].includes(action)) request.content = null;
    if (action === 'publish-work') {
      request.schema = 'np-qualified-publication-request-v1';
      request.preview_receipt = 'synthetic-bound-receipt';
    }
    const hash = pairedRequestHash(request);
    const result = await fixture.client[method](request, hash);
    assert.equal(result.request_hash, hash);
    assert.equal(result.action, action);
  }
  const draft = { schema: 'np-draft-request-v1', action: 'create-draft', site: site.id, actor: 23,
    post: 0, operation_id: 'synthetic:draft', title: 'SIMULATED' };
  assert.equal((await fixture.client.createDraft(draft, pairedRequestHash(draft))).post, 51);
  const media = { schema: 'np-media-upload-request-v1', action: 'upload-image', site: site.id, actor: 23, post: 41,
    operation_id: 'synthetic:image', expected_epoch: 0, expected_revision: 0, base: workRequest(site.id).base,
    mime: 'image/png', bytes: 'YWJj', length: 3,
    sha256: 'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad' };
  const hash = pairedRequestHash(media);
  await fixture.client.uploadImage(media, hash);
  const before = sent.length;
  await assert.rejects(fixture.client.uploadImage({ ...media, bytes: 'ZGVm' }, hash),
    error => error.code === 'INVALID_ARGUMENT' && !error.dispatched);
  assert.equal(sent.length, before);
  const abandoned = await fixture.client.abandonImage({ schema: 'np-media-abandon-request-v1', site: site.id, actor: 23,
    post: 41, operation_id: media.operation_id, request_hash: hash });
  assert.equal(abandoned.operation_id, media.operation_id);
  assert.equal(abandoned.request_hash, hash);
  assert.deepEqual(sent.map(({ endpoint, method }) => [endpoint, method]), [
    ['adopt', 'POST'], ['work', 'PUT'], ['reconcile', 'POST'], ['release', 'POST'], ['publish', 'POST'],
    ['posts', 'POST'], ['media', 'POST'], ['media-abandon', 'POST'],
  ]);
});

test('paired preview checks frozen claims and HTML hash and abort never dispatches a following write', async t => {
  let corrupt = false;
  const fixture = await pairedFixture(t, ({ res, body }) => {
    const html = '<p>SIMULATED</p>';
    sendJson(res, 200, { schema: 'np-http-preview-v1', document_version: 'np-preview-document-v1',
      document: '<!doctype html><html></html>', write_authorized: false, preview: {
        schema: 'np-preview-v1', receipt: 'synthetic', html, claims: { ...body,
          post: corrupt ? 42 : body.post, html_hash: crypto.createHash('sha256').update(html).digest('hex') },
      } });
  });
  const { site } = await fixture.client.probe();
  const request = { schema: 'np-preview-request-v1', site: site.id, actor: 23, post: 41, writer_epoch: 1,
    revision: 1, work_operation: 'synthetic:work', base: workRequest(site.id).base,
    content_digest: workRequest(site.id).expected_content_digest };
  assert.equal((await fixture.client.getPreview(request)).preview.html, '<p>SIMULATED</p>');
  corrupt = true;
  await assert.rejects(fixture.client.getPreview(request), error => error.code === 'INVALID_RESPONSE');
  const abort = new AbortController();
  const abortedClient = createPairedWordPressClient({ ...baseClientOptions(fixture.siteUrl, fixture.clientOptions),
    signal: abort.signal });
  await abortedClient.probe();
  abort.abort();
  const before = fixture.requests.length;
  const input = workRequest(site.id);
  await assert.rejects(abortedClient.adoptWork(input, pairedRequestHash(input)), error =>
    error.code === 'ABORTED' && !error.dispatched && !error.indeterminate);
  assert.equal(fixture.requests.length, before);
});

test('probe authenticates only in the header and verifies native REST routes/capabilities', async (t) => {
  const seen = [];
  const fixture = await startServer((req, res) => {
    seen.push({ url: req.url, authorization: req.headers.authorization, route: routeOf(req) });
    if (seen.at(-1).route === '/') {
      return sendJson(res, 200, { routes: { '/wp/v2/posts': {}, '/wp/v2/media': {} } });
    }
    if (seen.at(-1).route === '/wp/v2/users/me') {
      return sendJson(res, 200, {
        id: 23,
        capabilities: { publish_posts: true, upload_files: true },
      });
    }
    sendJson(res, 404, { code: 'rest_no_route' });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  const result = await client.probe();

  assert.equal(result.ownerID, 23);
  assert.deepEqual(result.capabilities, { publish_posts: true, upload_files: true });
  assert.equal(seen.length, 2);
  assert.ok(seen.every((item) => item.url.startsWith('/subsite/index.php?rest_route=')));
  assert.ok(seen.every((item) => item.authorization === `Basic ${Buffer.from('synthetic-author:synthetic-secret').toString('base64')}`));
  assert.ok(seen.every((item) => !item.url.includes('synthetic-secret')));
});

test('createPost defaults to a native draft and sends UTF-8 JSON once', async (t) => {
  const requests = [];
  const fixture = await startServer((req, res) => {
    const chunks = [];
    req.on('data', (chunk) => chunks.push(chunk));
    req.on('end', () => {
      requests.push({ method: req.method, route: routeOf(req), body: Buffer.concat(chunks).toString('utf8'), contentType: req.headers['content-type'] });
      sendJson(res, 201, { id: 41, status: 'draft', title: { raw: '你好' }, content: { raw: '正文' } });
    });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  const post = await client.createPost({ title: '你好', content: '正文' });

  assert.equal(post.id, 41);
  assert.equal(requests.length, 1);
  assert.equal(requests[0].method, 'POST');
  assert.equal(requests[0].route, '/wp/v2/posts');
  assert.equal(requests[0].contentType, 'application/json; charset=utf-8');
  assert.deepEqual(JSON.parse(requests[0].body), { title: '你好', content: '正文', status: 'draft' });
});

test('create and update serialize only an explicit validated slug', async (t) => {
  const requests = [];
  const fixture = await startServer((req, res) => {
    const chunks = [];
    req.on('data', chunk => chunks.push(chunk));
    req.on('end', () => {
      requests.push({ route: routeOf(req), body: JSON.parse(Buffer.concat(chunks).toString('utf8')) });
      sendJson(res, 200, { id: 41 });
    });
  });
  t.after(() => closeServer(fixture.server));
  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  await client.createPost({ title: 'Title', content: '', status: 'draft', slug: `obsidian-create-${'a'.repeat(32)}` });
  await client.updatePost(41, { title: 'Title', content: 'Body', status: 'draft', slug: '' });
  assert.deepEqual(requests, [
    { route: '/wp/v2/posts', body: { title: 'Title', content: '', status: 'draft', slug: `obsidian-create-${'a'.repeat(32)}` } },
    { route: '/wp/v2/posts/41', body: { title: 'Title', content: 'Body', status: 'draft', slug: '' } },
  ]);
  for (const slug of [42, '', 'a'.repeat(201), 'bad\nslug']) {
    await assert.rejects(client.createPost({ title: 'Title', content: '', slug }));
  }
  assert.equal(requests.length, 2);
});

test('uploadMedia sends the exact binary Buffer with a validated content-hash filename', async (t) => {
  const crypto = require('node:crypto');
  const binary = Buffer.from([0, 255, 1, 128, 10, 13]);
  const filename = `${crypto.createHash('sha256').update(binary).digest('hex')}.png`;
  let received;
  const fixture = await startServer((req, res) => {
    const chunks = [];
    req.on('data', (chunk) => chunks.push(chunk));
    req.on('end', () => {
      received = { method: req.method, route: routeOf(req), headers: req.headers, body: Buffer.concat(chunks) };
      sendJson(res, 201, { id: 55, source_url: 'https://media.example.invalid/image.png' });
    });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  const media = await client.uploadMedia(binary, 'image/png', filename);

  assert.equal(media.id, 55);
  assert.equal(received.method, 'POST');
  assert.equal(received.route, '/wp/v2/media');
  assert.equal(received.headers['content-type'], 'image/png');
  assert.equal(received.headers['content-disposition'], `attachment; filename="${filename}"`);
  assert.deepEqual(received.body, binary);
});

test('updatePost publishes a known positive ID without creating another post', async (t) => {
  const requests = [];
  const fixture = await startServer((req, res) => {
    const chunks = [];
    req.on('data', (chunk) => chunks.push(chunk));
    req.on('end', () => {
      requests.push({ method: req.method, route: routeOf(req), body: Buffer.concat(chunks).toString('utf8') });
      sendJson(res, 200, { id: 41, status: 'publish', link: 'https://fixture.invalid/post/41' });
    });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  const updated = await client.updatePost(41, { status: 'publish' });

  assert.equal(updated.id, 41);
  assert.equal(updated.status, 'publish');
  assert.equal(requests.length, 1);
  assert.equal(requests[0].method, 'POST');
  assert.equal(requests[0].route, '/wp/v2/posts/41');
  assert.deepEqual(JSON.parse(requests[0].body), { status: 'publish' });
});

test('getPost reads a known native post ID', async (t) => {
  let request;
  const fixture = await startServer((req, res) => {
    request = { method: req.method, route: routeOf(req) };
    sendJson(res, 200, { id: 41, status: 'publish', title: { rendered: 'Hello' } });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  const post = await client.getPost(41);

  assert.equal(post.id, 41);
  assert.equal(request.method, 'GET');
  assert.equal(request.route, '/wp/v2/posts/41');
});

test('findPosts queries native posts with edit context', async (t) => {
  let received;
  const fixture = await startServer((req, res) => {
    const url = new URL(req.url, 'https://fixture.invalid');
    received = { method: req.method, route: url.searchParams.get('rest_route'), search: url.searchParams.get('search'), context: url.searchParams.get('context') };
    sendJson(res, 200, [{ id: 41, status: 'draft' }]);
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  const posts = await client.findPosts({ search: 'Draft title' });

  assert.deepEqual(posts, [{ id: 41, status: 'draft' }]);
  assert.equal(received.method, 'GET');
  assert.equal(received.route, '/wp/v2/posts');
  assert.equal(received.search, 'Draft title');
  assert.equal(received.context, 'edit');
});

test('untrusted TLS certificate rejects a write before HTTP dispatch', async (t) => {
  let handlerCalls = 0;
  const fixture = await startServer((_req, res) => {
    handlerCalls += 1;
    sendJson(res, 201, { id: 88 });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient({
    siteUrl: fixture.siteUrl,
    username: 'synthetic-author',
    secret: 'synthetic-secret',
    timeoutMs: 2000,
  });
  await assert.rejects(client.createPost({ title: 'x', content: 'y' }), (error) => {
    assert.equal(error.code, 'TLS_ERROR');
    assert.equal(error.dispatched, false);
    assert.equal(error.indeterminate, false);
    return true;
  });
  assert.equal(handlerCalls, 0);
});

test('siteUrl rejects even empty query and fragment delimiters', () => {
  const base = {
    username: 'synthetic-author',
    secret: 'synthetic-secret',
  };
  assert.throws(() => createWordPressClient({ ...base, siteUrl: 'https://example.invalid/blog?' }), { code: 'INVALID_SITE_URL' });
  assert.throws(() => createWordPressClient({ ...base, siteUrl: 'https://example.invalid/blog#' }), { code: 'INVALID_SITE_URL' });
});

test('write redirect is rejected as indeterminate and never followed', async (t) => {
  let calls = 0;
  const fixture = await startServer((_req, res) => {
    calls += 1;
    sendJson(res, 307, { code: 'redirect' }, { Location: '/subsite/other' });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  await assert.rejects(client.createPost({ title: 'x', content: 'y' }), (error) => {
    assert.equal(error.code, 'REDIRECT_REJECTED');
    assert.equal(error.dispatched, true);
    assert.equal(error.indeterminate, true);
    return true;
  });
  assert.equal(calls, 1);
});

test('malformed JSON is rejected without exposing response text', async (t) => {
  const fixture = await startServer((_req, res) => {
    const body = Buffer.from('{"secret":"synthetic-secret",', 'utf8');
    res.writeHead(200, { 'Content-Type': 'application/json', 'Content-Length': body.length });
    res.end(body);
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  await assert.rejects(client.getPost(41), (error) => {
    assert.equal(error.code, 'INVALID_RESPONSE');
    assert.equal(error.dispatched, true);
    assert.equal(error.indeterminate, false);
    assert.equal(error.message.includes('synthetic-secret'), false);
    return true;
  });
});

test('oversized response body is rejected at the configured byte bound', async (t) => {
  const fixture = await startServer((_req, res) => sendJson(res, 200, { id: 41, payload: 'x'.repeat(256) }));
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient({ ...baseClientOptions(fixture.siteUrl, fixture.clientOptions), maxResponseBytes: 64 });
  await assert.rejects(client.getPost(41), (error) => {
    assert.equal(error.code, 'RESPONSE_TOO_LARGE');
    assert.equal(error.dispatched, true);
    return true;
  });
});

test('an already-aborted write is rejected before dispatch', async (t) => {
  let calls = 0;
  const fixture = await startServer((_req, res) => {
    calls += 1;
    sendJson(res, 201, { id: 99 });
  });
  t.after(() => closeServer(fixture.server));
  const controller = new AbortController();
  controller.abort();

  const client = createWordPressClient({ ...baseClientOptions(fixture.siteUrl, fixture.clientOptions), signal: controller.signal });
  await assert.rejects(client.createPost({ title: 'x', content: 'y' }), (error) => {
    assert.equal(error.code, 'ABORTED');
    assert.equal(error.dispatched, false);
    assert.equal(error.indeterminate, false);
    return true;
  });
  assert.equal(calls, 0);
});

test('write disconnect after dispatch is indeterminate and is not retried', async (t) => {
  let calls = 0;
  const fixture = await startServer((req) => {
    calls += 1;
    req.resume();
    req.on('end', () => req.socket.destroy());
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient({ ...baseClientOptions(fixture.siteUrl, fixture.clientOptions), timeoutMs: 2000 });
  await assert.rejects(client.createPost({ title: 'x', content: 'y' }), (error) => {
    assert.equal(error.code, 'TRANSPORT_ERROR');
    assert.equal(error.dispatched, true);
    assert.equal(error.indeterminate, true);
    return true;
  });
  assert.equal(calls, 1);
});

test('createPost rejects unknown fields before dispatch', async (t) => {
  let calls = 0;
  const fixture = await startServer((_req, res) => {
    calls += 1;
    sendJson(res, 201, { id: 91, status: 'draft' });
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  await assert.rejects(client.createPost({ title: 'x', content: 'y', unexpected: true }), (error) => {
    assert.equal(error.code, 'INVALID_ARGUMENT');
    assert.equal(error.dispatched, false);
    return true;
  });
  assert.equal(calls, 0);
});

test('truncated response is rejected rather than parsed as complete JSON', async (t) => {
  const fixture = await startServer((_req, res) => {
    const body = Buffer.from('{"id":41}', 'utf8');
    res.writeHead(200, {
      'Content-Type': 'application/json',
      'Content-Length': String(body.length + 20),
      Connection: 'close',
    });
    res.end(body);
  });
  t.after(() => closeServer(fixture.server));

  const client = createWordPressClient({ ...baseClientOptions(fixture.siteUrl, fixture.clientOptions), timeoutMs: 3000 });
  await assert.rejects(client.getPost(41), (error) => {
    assert.equal(error.code, 'TRUNCATED_RESPONSE');
    assert.equal(error.dispatched, true);
    return true;
  });
});

test('empty userinfo delimiter is rejected before creating the client', () => {
  assert.throws(() => createWordPressClient({ siteUrl: 'https://@example.invalid', username: 'author', secret: 'synthetic-secret' }), { code: 'INVALID_SITE_URL' });
});

test('a colon in a Basic authentication username is rejected', () => {
  assert.throws(() => createWordPressClient({ siteUrl: 'https://example.invalid', username: 'author:other', secret: 'synthetic-secret' }), { code: 'INVALID_ARGUMENT' });
});

test('site URL rejects Unicode whitespace rather than silently encoding it', () => {
  assert.throws(() => createWordPressClient({ siteUrl: 'https://example.invalid/\u00a0', username: 'author', secret: 'synthetic-secret' }), { code: 'INVALID_SITE_URL' });
});

test('a dispatched write with HTTP 400 does not imply rollback or permit automatic retry', async (t) => {
  let writes = 0;
  const fixture = await startServer((req, res) => {
    req.resume();
    req.on('end', () => { writes += 1; sendJson(res, 400, { code: 'rest_after_write_failure' }); });
  });
  t.after(() => closeServer(fixture.server));
  const client = createWordPressClient(baseClientOptions(fixture.siteUrl, fixture.clientOptions));
  await assert.rejects(client.createPost({ title: 'x', content: 'y' }), error => {
    assert.equal(error.code, 'HTTP_ERROR');
    assert.equal(error.dispatched, true);
    assert.equal(error.indeterminate, true);
    return true;
  });
  assert.equal(writes, 1);
});
