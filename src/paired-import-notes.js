'use strict';

const fs = require('node:fs/promises');
const path = require('node:path');
const crypto = require('node:crypto');
const { refuse, validPath } = require('./paired-import');

function createImportNotes({ vault, workspace, TFile, MarkdownView, ownerWindow, safeEntry, root, resolveImage }) {
  const samePath = (left, right) => process.platform === 'win32'
    ? left.toLowerCase() === right.toLowerCase() : left === right;

  function target(filePath) {
    if (!validPath(filePath) || !filePath.endsWith('.md')) refuse('IMPORT_TARGET');
    const file = vault.getAbstractFileByPath(filePath);
    if (!(file instanceof TFile) || file.path !== filePath) refuse('IMPORT_NOTE');
    return file;
  }

  function editorFor(file) {
    if (typeof workspace.iterateAllLeaves !== 'function') refuse('IMPORT_VIEW');
    const leaves = [];
    workspace.iterateAllLeaves(leaf => {
      const state = leaf.getViewState();
      if (state.type !== 'markdown' && !(leaf.view instanceof MarkdownView)) return;
      const knownPath = leaf.view?.file?.path ?? state.state?.file;
      if (typeof knownPath === 'string' && samePath(knownPath, file.path)) leaves.push(leaf);
      else if (typeof knownPath !== 'string') refuse('IMPORT_VIEW');
    });
    if (!leaves.length) return null;
    const leaf = leaves[0];
    const view = leaf.view;
    if (leaves.length !== 1 || leaf !== workspace.activeLeaf || !(view instanceof MarkdownView) ||
        view.file !== file || view.containerEl?.ownerDocument?.defaultView !== ownerWindow ||
        view.getMode() !== 'source' || typeof view.editor?.transaction !== 'function' ||
        typeof view.save !== 'function') refuse('IMPORT_VIEW');
    return view;
  }

  async function read(filePath) {
    const file = target(filePath);
    if (!root || !(await safeEntry(path.join(root, filePath), root))?.isFile()) refuse('IMPORT_NOTE');
    const disk = await vault.read(file);
    if (target(filePath) !== file) refuse('IMPORT_CHANGED');
    const view = editorFor(file);
    return { file, disk, text: view ? view.editor.getValue() : disk };
  }

  async function confirm(filePath, original, output, requireCurrent, beginWrite) {
    const latest = await read(filePath);
    const file = latest.file;
    requireCurrent();
    if (file !== original.file || latest.text !== original.text || latest.disk !== original.disk) refuse('IMPORT_CHANGED');
    const view = editorFor(file);
    if (view) {
      const editor = view.editor;
      if (editor.getValue() !== original.text) refuse('IMPORT_CHANGED');
      if (output === original.text) return;
      if (original.text !== original.disk) refuse('IMPORT_VIEW');
      const end = editor.offsetToPos(original.text.length);
      beginWrite();
      editor.transaction({ changes: [{ from: { line: 0, ch: 0 }, to: end, text: output }] });
      await view.save();
      if (target(filePath) !== file || await vault.read(file) !== output || editor.getValue() !== output) {
        refuse('IMPORT_WRITE');
      }
      return;
    }
    if (typeof vault.process !== 'function') refuse('IMPORT_VIEW');
    await vault.process(file, text => {
      requireCurrent();
      if (target(filePath) !== file || editorFor(file)) refuse('IMPORT_VIEW');
      if (text !== original.text) refuse('IMPORT_CHANGED');
      if (output !== text) beginWrite();
      return output;
    });
    if (output !== original.text && (target(filePath) !== file || await vault.read(file) !== output)) refuse('IMPORT_WRITE');
  }

  async function createFile(filePath, bytes, beginWrite, reuse) {
    if (!validPath(filePath)) refuse('IMPORT_TARGET');
    if (!root || !path.isAbsolute(root)) refuse('IMPORT_STORAGE');
    const absolute = path.join(root, filePath);
    const parent = path.dirname(absolute);
    if (!(await safeEntry(parent, parent === root ? path.dirname(root) : root))?.isDirectory()) refuse('IMPORT_TARGET');
    if (!reuse && vault.getAbstractFileByPath(filePath)) refuse('IMPORT_EXISTS');
    const temporary = path.join(parent, `.notepress-${crypto.randomUUID()}.tmp`);
    try {
      const handle = await fs.open(temporary, 'wx', 0o600);
      try {
        await handle.writeFile(bytes);
        await handle.sync();
      } finally {
        await handle.close();
      }
      beginWrite();
      try { await fs.link(temporary, absolute); }
      catch (error) {
        if (error?.code !== 'EEXIST') throw error;
        if (!reuse || !(await safeEntry(absolute, root))?.isFile()) refuse('IMPORT_EXISTS');
        const info = await fs.stat(absolute);
        if (info.size !== bytes.length) refuse('IMPORT_EXISTS');
      }
      if (!(await fs.readFile(absolute)).equals(bytes)) refuse(reuse ? 'IMPORT_EXISTS' : 'IMPORT_WRITE');
    } finally {
      await fs.unlink(temporary).catch(() => {});
    }
  }

  return {
    read, confirm, samePath,
    create: (filePath, text, beginWrite) => createFile(filePath, Buffer.from(text), beginWrite, false),
    saveImage: (notePath, image, requireCurrent) => {
      const imagePath = path.posix.join(path.posix.dirname(notePath), image.target);
      return createFile(imagePath, image.bytes, requireCurrent, true);
    },
    async verifyImage(notePath, name, hash) {
      if (!root || !validPath(name) || name.includes('/')) return false;
      try {
        const absolute = path.join(root, path.posix.dirname(notePath), name);
        const info = await safeEntry(absolute, root);
        if (!info?.isFile() || info.size > 5 * 1024 * 1024) return false;
        return crypto.createHash('sha256').update(await fs.readFile(absolute)).digest('hex') === hash;
      } catch { return false; }
    },
    async readHandbackImage(notePath, reference) {
      const extension = path.posix.extname(reference).toLowerCase();
      const mime = extension === '.png' ? 'image/png' :
        ['.jpg', '.jpeg'].includes(extension) ? 'image/jpeg' : null;
      if (!mime) return { reason: 'unsupported' };
      let file;
      if (reference.includes('/')) {
        const relative = path.posix.normalize(path.posix.join(path.posix.dirname(notePath), reference));
        const candidates = [relative, reference].filter(validPath).map(candidate => vault.getAbstractFileByPath(candidate));
        const matches = [...new Set(candidates.filter(candidate => candidate instanceof TFile))];
        if (matches.length > 1) return { reason: 'ambiguous' };
        [file] = matches;
      } else {
        if (!validPath(reference)) return { reason: 'unsupported' };
        const matches = vault.getFiles().filter(candidate => samePath(candidate.name, reference));
        if (matches.length > 1) return { reason: 'ambiguous' };
        file = resolveImage(reference, notePath);
        if (file !== matches[0]) return { reason: 'missing' };
      }
      if (!(file instanceof TFile) || !root || !validPath(file.path)) return { reason: 'missing' };
      const absolute = path.join(root, file.path);
      try {
        const before = await safeEntry(absolute, root);
        if (!before?.isFile()) return { reason: 'missing' };
        if (before.size > 5 * 1024 * 1024) return { reason: 'limit' };
        const handle = await fs.open(absolute, 'r');
        try {
          const opened = await handle.stat();
          const matches = info => info?.isFile() && info.ino === before.ino && info.dev === before.dev &&
            info.size === before.size && info.mtimeMs === before.mtimeMs;
          if (!matches(opened)) return { reason: 'changed' };
          const bytes = Buffer.alloc(before.size);
          let offset = 0;
          while (offset < bytes.length) {
            const { bytesRead } = await handle.read(bytes, offset, bytes.length - offset, offset);
            if (!bytesRead) return { reason: 'changed' };
            offset += bytesRead;
          }
          if (!matches(await safeEntry(absolute, root)) || vault.getAbstractFileByPath(file.path) !== file) {
            return { reason: 'changed' };
          }
          if (!(mime === 'image/png' ? bytes.subarray(0, 8).toString('hex') === '89504e470d0a1a0a' :
            bytes.subarray(0, 3).toString('hex') === 'ffd8ff')) return { reason: 'unsupported' };
          return { path: file.path, bytes, mime };
        } finally {
          await handle.close();
        }
      } catch {
        return { reason: 'missing' };
      }
    },
  };
}

module.exports = { createImportNotes };
