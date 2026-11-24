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
const handbackParser = new MarkdownIt({ html: true, maxNesting: 32 }).enable('table');
const parseImage = parser.inline.ruler.__rules__.find(rule => rule.name === 'image').fn;
function trackImage(state, silent) {
  const start = state.pos;
  if (!parseImage(state, silent)) return false;
  if (!silent) {
    const image = state.tokens.at(-1);
    const labelEnd = state.md.helpers.parseLinkLabel(state, start + 1, false);
    image.meta = { start, labelEnd, end: state.pos };
  }
  return true;
}
parser.inline.ruler.at('image', trackImage);
handbackParser.inline.ruler.at('image', trackImage);
handbackParser.inline.ruler.before('image', 'obsidian_image', (state, silent) => {
  const start = state.pos;
  if (!state.src.startsWith('![[', start)) return false;
  const match = /^!\[\[([^\]\r\n]*)\]\]/u.exec(state.src.slice(start));
  if (!match) return false;
  const [reference, ...options] = match[1].split('|');
  state.pos += match[0].length;
  if (!silent) {
    const token = state.push('obsidian_image', 'img', 0);
    token.attrSet('src', reference.trim());
    token.meta = { start, labelEnd: start, end: state.pos, options };
  }
  return true;
});

function imageOccurrences(body, markdown = parser) {
  const lines = body.split(/\r\n|\r|\n/u);
  const offsets = [0];
  for (const newline of body.matchAll(/\r\n|\r|\n/gu)) offsets.push(newline.index + newline[0].length);
  const images = [];
  for (const block of markdown.parse(body, {})) {
    if (block.type !== 'inline') continue;
    const inlineLines = block.content.split('\n');
    const lineMaps = [];
    let sourceLine = block.map?.[0] ?? 0;
    const stop = block.map?.[1] ?? 0;
    let inlineOffset = 0;
    for (const line of inlineLines) {
      while (sourceLine < stop && !lines[sourceLine].trimEnd().endsWith(line.trimEnd())) sourceLine++;
      const mapped = sourceLine < stop;
      lineMaps.push({ inlineOffset, length: line.length, sourceLine,
        offset: mapped ? offsets[sourceLine] + lines[sourceLine].trimEnd().length - line.trimEnd().length : null });
      sourceLine++;
      inlineOffset += line.length + 1;
    }
    for (const image of block.children ?? []) {
      if (!['image', 'obsidian_image'].includes(image.type)) continue;
      const reference = image.attrGet('src');
      const id = Number(REFERENCE.exec(reference)?.[1]) || null;
      const meta = image.meta;
      const line = meta && lineMaps.find(item => item.inlineOffset <= meta.start &&
        meta.end <= item.inlineOffset + item.length);
      const base = line?.offset == null ? null : line.offset - line.inlineOffset;
      const wiki = image.type === 'obsidian_image';
      images.push({ reference, id, line: (line?.sourceLine ?? block.map?.[0] ?? 0) + 1, wiki,
        options: meta?.options, span: base === null || meta.labelEnd < meta.start ? null : {
        start: base + (wiki ? meta.start : meta.labelEnd + 1), end: base + meta.end,
        title: image.attrGet('title'),
      } });
    }
  }
  return images;
}

function rewriteImages(body, images, mappings, legacy = false) {
  const targets = new Map(mappings.map(({ id, target }) => [id, legacy ? target : `./${target}`]));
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

function localizedRemoteBody(draft, mappings, legacy = false) {
  if (!mappings?.length) return draft.body;
  const manifest = new Map((draft.media ?? []).map(image => [image.id, image]));
  const current = mappings.filter(({ id, target }) => manifest.has(id) &&
    imageTarget(draft, manifest.get(id)) === target);
  return rewriteImages(draft.body, imageOccurrences(draft.body), current, legacy);
}

function hasObsidianSyntax(body) {
  return handbackParser.parse(body, {}).some(block => (block.children ?? []).some(token =>
    token.type === 'text' && /%%|\[\[/u.test(token.content)));
}

async function planHandbackImages(body, draft, binding, notes) {
  const manifest = new Map(draft.media.map(image => [image.id, image]));
  const imported = new Map((binding.media ?? []).map(({ target, id }) => [target, id]));
  const uploaded = new Map(Object.entries(binding.uploads ?? {}));
  const assets = new Map();
  const resolved = new Map();
  const replacements = [];
  const issues = [];
  const attached = new Set();
  const verifiedImports = new Map();
  let readBytes = 0;
  for (const image of imageOccurrences(body, handbackParser)) {
    const { reference, wiki, span, line, id } = image;
    const issue = reason => issues.push({ reference, line, reason });
    if (!wiki && id && manifest.has(id)) { attached.add(id); continue; }
    if (/^(?:https?:)?\/\//iu.test(reference)) { issue('remote'); continue; }
    if (!span) { issue('unsupported'); continue; }
    const importedName = reference.startsWith('./') ? reference.slice(2) : reference;
    if (id || (!wiki && imported.has(importedName))) {
      const mapped = imported.get(importedName);
      const source = manifest.get(mapped);
      if (!verifiedImports.has(importedName)) {
        verifiedImports.set(importedName, Boolean(source && imageTarget(draft, source) === importedName &&
          await notes.verifyImage(binding.notePath, importedName, source.sha256)));
      }
      if (!verifiedImports.get(importedName)) { issue('missing'); continue; }
      attached.add(mapped);
      replacements.push({ ...image, attachment: mapped });
      continue;
    }
    let target;
    try { target = wiki ? reference : decodeURIComponent(reference); } catch { issue('unsupported'); continue; }
    if (!target || /^(?:[a-z][a-z\d+.-]*:|\/)|[\\#?]/iu.test(target) ||
        (wiki && image.options.length > 1)) { issue('unsupported'); continue; }
    if (!resolved.has(target)) {
      if (resolved.size >= 64) { issue('limit'); break; }
      const read = notes.readHandbackImage ? await notes.readHandbackImage(binding.notePath, target) : { reason: 'missing' };
      if (read.reason) resolved.set(target, read);
      else {
        readBytes += read.bytes.length;
        if (readBytes > MAX_TOTAL) { issue('limit'); break; }
        const sha256 = crypto.createHash('sha256').update(read.bytes).digest('hex');
        if (!assets.has(sha256)) assets.set(sha256, { ...read, sha256, attachment: uploaded.get(sha256) });
        resolved.set(target, { sha256 });
      }
    }
    const file = resolved.get(target);
    if (file.reason) { issue(file.reason); continue; }
    replacements.push({ ...image, sha256: file.sha256 });
  }
  if (new Set([...attached, ...[...assets.values()].map(asset => asset.attachment ?? asset.sha256)]).size > 32) {
    issues.push({ reason: 'limit' });
  }
  return { assets: [...assets.values()], replacements, issues };
}

function renderHandbackImages(body, plan, uploads) {
  for (const image of [...plan.replacements].sort((left, right) => right.span.start - left.span.start)) {
    const { span, wiki, options } = image;
    const reference = `notepress-media:${image.attachment ?? uploads[image.sha256]}`;
    const title = span.title ? ` "${span.title.replace(/[\\"]/gu, '\\$&')}"` : '';
    const option = options?.[0]?.trim();
    const label = option && !/^\d+(?:x\d+)?$/iu.test(option) ? option : image.reference.split('/').at(-1);
    const alt = label.replace(/[\\[\]`*_!<>]/gu, '\\$&');
    const replacement = wiki ? `![${alt}](${reference})` : `(${reference}${title})`;
    body = body.slice(0, span.start) + replacement + body.slice(span.end);
  }
  return body;
}

function unresolvedWorkImages(body) {
  return [...new Set(imageOccurrences(body).filter(image => image.id).map(image => image.reference))];
}

module.exports = { prepareImages, rewriteImages, localizedRemoteBody,
  hasObsidianSyntax, unresolvedWorkImages, planHandbackImages, renderHandbackImages };
