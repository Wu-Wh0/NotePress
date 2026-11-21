'use strict';

const crypto = require('node:crypto');
const https = require('node:https');
const MarkdownIt = require('markdown-it');

const MAX_IMAGE = 5 * 1024 * 1024;
const MAX_TOTAL = 20 * 1024 * 1024;
const EXTENSIONS = new Map([['image/png', 'png'], ['image/jpeg', 'jpg'], ['image/gif', 'gif'],
  ['image/webp', 'webp'], ['image/avif', 'avif']]);
const REFERENCE = /^notepress-media:([1-9][0-9]{0,9})$/u;
const parser = new MarkdownIt({ html: true, maxNesting: 32 }).enable('table');
const parseImage = parser.inline.ruler.__rules__.find(rule => rule.name === 'image').fn;
parser.inline.ruler.at('image', (state, silent) => {
  const start = state.pos;
  if (!parseImage(state, silent)) return false;
  if (!silent) {
    const image = state.tokens.at(-1);
    const labelEnd = state.md.helpers.parseLinkLabel(state, start + 1, false);
    image.meta = { start, labelEnd, end: state.pos };
  }
  return true;
});

function imageOccurrences(body) {
  const lines = body.split(/\r\n|\r|\n/u);
  const offsets = [0];
  for (const newline of body.matchAll(/\r\n|\r|\n/gu)) offsets.push(newline.index + newline[0].length);
  const images = [];
  for (const block of parser.parse(body, {})) {
    if (block.type !== 'inline') continue;
    const inlineLines = block.content.split('\n');
    const lineMaps = [];
    let sourceLine = block.map?.[0] ?? 0;
    const stop = block.map?.[1] ?? 0;
    let inlineOffset = 0;
    for (const line of inlineLines) {
      while (sourceLine < stop && !lines[sourceLine].trimEnd().endsWith(line.trimEnd())) sourceLine++;
      const mapped = sourceLine < stop;
      lineMaps.push({ inlineOffset, length: line.length,
        offset: mapped ? offsets[sourceLine] + lines[sourceLine].trimEnd().length - line.trimEnd().length : null });
      sourceLine++;
      inlineOffset += line.length + 1;
    }
    for (const image of block.children ?? []) {
      if (image.type !== 'image') continue;
      const reference = image.attrGet('src');
      const id = Number(REFERENCE.exec(reference)?.[1]) || null;
      const meta = image.meta;
      const line = meta && lineMaps.find(item => item.inlineOffset <= meta.start &&
        meta.end <= item.inlineOffset + item.length);
      const base = line?.offset == null ? null : line.offset - line.inlineOffset;
      images.push({ reference, id, span: base === null || meta.labelEnd < meta.start ? null : {
        start: base + meta.labelEnd + 1, end: base + meta.end,
        title: image.attrGet('title'),
      } });
    }
  }
  return images;
}

function rewriteImages(body, images, mappings) {
  const targets = new Map(mappings.map(({ id, target }) => [id, target]));
  let result = body;
  for (const { id, span } of [...images].reverse()) {
    if (!span || !targets.has(id)) continue;
    const title = span.title ? ` "${span.title.replace(/[\\"]/gu, '\\$&')}"` : '';
    result = `${result.slice(0, span.start)}(${targets.get(id)}${title})${result.slice(span.end)}`;
  }
  return result;
}

function requestImage(url, mime, { signal, trustedCa, timeoutMs, countBytes }) {
  return new Promise((resolve, reject) => {
    const request = https.get(url, { signal, ca: trustedCa,
      headers: { Accept: mime, 'Accept-Encoding': 'identity' } }, response => {
      if (response.statusCode !== 200 || response.headers['content-type']?.split(';')[0].trim() !== mime ||
          (response.headers['content-encoding'] && response.headers['content-encoding'] !== 'identity')) {
        request.destroy(new Error('Image response rejected'));
        response.destroy();
        return;
      }
      let length = 0;
      const chunks = [];
      response.on('data', chunk => {
        length += chunk.length;
        if (length > MAX_IMAGE || !countBytes(chunk.length)) request.destroy(new Error('Image exceeds byte limit'));
        else chunks.push(chunk);
      });
      response.on('error', reject);
      response.on('end', () => resolve(Buffer.concat(chunks)));
    });
    const timer = setTimeout(() => request.destroy(new Error('Image request expired')), timeoutMs ?? 15_000);
    request.on('close', () => clearTimeout(timer));
    request.on('error', reject);
  });
}

function imageTarget(draft, { id, sha256, mime }) {
  return `notepress-${draft.site.slice(-16)}-${draft.post}-${id}-${sha256}.${EXTENSIONS.get(mime)}`;
}

async function prepareImages(body, draft, { siteUrl, checkMedia, ...requestOptions }, requireCurrent) {
  const images = imageOccurrences(body);
  const manifest = new Map((draft.media ?? []).map(image => [image.id, image]));
  const unavailable = new Set();
  const files = new Map();
  const attempted = new Set();
  const deadline = Date.now() + 30_000;
  let bytesRead = 0;
  for (const { id, span, reference } of images) {
    if (!span || !manifest.has(id)) { unavailable.add(reference); continue; }
    if (attempted.has(id)) continue;
    attempted.add(id);
    const source = manifest.get(id);
    try {
      requireCurrent();
      const url = new URL(source.url);
      if (url.origin !== new URL(siteUrl).origin || url.protocol !== 'https:' || url.username || url.password ||
          url.search || url.hash || !EXTENSIONS.has(source.mime) || bytesRead >= MAX_TOTAL || Date.now() >= deadline) {
        throw new Error('Image source rejected');
      }
      await checkMedia(id);
      requireCurrent();
      if (Date.now() >= deadline) throw new Error('Image batch expired');
      const bytes = await requestImage(url, source.mime, { ...requestOptions,
        timeoutMs: Math.min(15_000, deadline - Date.now()),
        countBytes: length => { bytesRead += length; return bytesRead <= MAX_TOTAL; },
      });
      if (!bytes.length || bytesRead > MAX_TOTAL ||
          crypto.createHash('sha256').update(bytes).digest('hex') !== source.sha256) throw new Error('Image digest mismatch');
      files.set(id, { id, target: imageTarget(draft, source), bytes });
    } catch {
      requireCurrent();
      unavailable.add(reference);
    }
  }
  return { images, files: [...files.values()], unavailable };
}

function localizedRemoteBody(draft, mappings) {
  if (!mappings?.length) return draft.body;
  const manifest = new Map((draft.media ?? []).map(image => [image.id, image]));
  const current = mappings.filter(({ id, target }) => manifest.has(id) &&
    imageTarget(draft, manifest.get(id)) === target);
  return rewriteImages(draft.body, imageOccurrences(draft.body), current);
}

async function restoreWorkImages(body, draft, mappings, verify) {
  const manifest = new Map((draft.media ?? []).map(image => [image.id, image]));
  const targets = new Map((mappings ?? []).map(item => [item.target, item.id]));
  const verified = new Set();
  const images = imageOccurrences(body);
  const restored = [];
  for (const image of images) {
    if (image.id && manifest.has(image.id)) continue;
    const id = targets.get(image.reference);
    const source = manifest.get(id);
    if (!image.span || !source || imageTarget(draft, source) !== image.reference) return null;
    if (!verified.has(id) && !await verify(image.reference, source.sha256)) return null;
    verified.add(id);
    restored.push({ ...image, id });
  }
  return rewriteImages(body, restored, [...verified].map(id => ({ id, target: `notepress-media:${id}` })));
}

function hasObsidianSyntax(body) {
  return parser.parse(body, {}).some(block => (block.children ?? []).some(token =>
    token.type === 'text' && /%%|\[\[/u.test(token.content)));
}

function unresolvedWorkImages(body) {
  return [...new Set(imageOccurrences(body).filter(image => image.id).map(image => image.reference))];
}

module.exports = { prepareImages, rewriteImages, localizedRemoteBody, restoreWorkImages,
  hasObsidianSyntax, unresolvedWorkImages };
