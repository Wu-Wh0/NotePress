import assert from 'node:assert/strict';
import crypto from 'node:crypto';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { makeZip } from '../build.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const dist = path.join(root, 'dist');
const output = path.join(dist, 'notepress-wordpress.zip');
const files = {};
for (const [entry, source] of Object.entries({
  'notepress/notepress.php': 'wordpress/notepress/notepress.php',
  'notepress/storage.php': 'wordpress/notepress/storage.php',
  'notepress/snapshot.php': 'wordpress/notepress/snapshot.php',
  'notepress/guards.php': 'wordpress/notepress/guards.php',
  'notepress/readme.txt': 'wordpress/notepress/readme.txt',
  'notepress/LICENSE': 'LICENSE',
})) {
  const filename = path.join(root, source);
  const stat = fs.lstatSync(filename);
  assert(stat.isFile() && !stat.isSymbolicLink(), `Unsafe package input: ${source}`);
  assert.equal(fs.realpathSync(filename), filename, `Indirect package input: ${source}`);
  files[entry] = fs.readFileSync(filename);
}
const version = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8')).version;
assert(files['notepress/notepress.php'].toString('utf8').split(/\r?\n/u).includes(` * Version: ${version}`), 'WordPress version mismatch');
assert(files['notepress/readme.txt'].toString('utf8').split(/\r?\n/u).includes(`Stable tag: ${version}`), 'WordPress readme version mismatch');
assert(files['notepress/LICENSE'].includes(Buffer.from('GNU GENERAL PUBLIC LICENSE')), 'GPL license missing');
for (const unsafe of ['../escape.php', '/absolute.php', 'notepress/../escape.php', 'notepress//empty.php', 'notepress\\escape.php']) {
  assert.throws(() => makeZip({ [unsafe]: Buffer.alloc(0) }), /zip_entry_name_invalid/);
}
const archive = makeZip(files);
assert(archive.equals(makeZip(files)), 'Non-deterministic WordPress archive');
fs.mkdirSync(dist, { recursive: true });
assert.equal(fs.realpathSync(dist), dist, 'Indirect output directory');
if (fs.existsSync(output)) {
  const stat = fs.lstatSync(output);
  assert(stat.isFile() && !stat.isSymbolicLink() && stat.nlink === 1, 'Unsafe existing archive');
}
const temporary = `${output}.${process.pid}.${crypto.randomBytes(8).toString('hex')}.tmp`;
try {
  fs.writeFileSync(temporary, archive, { flag: 'wx', mode: 0o600 });
  fs.renameSync(temporary, output);
} finally {
  if (fs.existsSync(temporary)) fs.unlinkSync(temporary);
}
assert(fs.readFileSync(output).equals(archive), 'WordPress archive readback mismatch');
console.log(JSON.stringify({
  archivePath: output, packageVersion: version, files: Object.keys(files),
  archiveBytes: archive.length, archiveSha256: crypto.createHash('sha256').update(archive).digest('hex'),
}));
