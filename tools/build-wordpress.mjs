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
const readSource = (source) => {
  const filename = path.join(root, source);
  const stat = fs.lstatSync(filename);
  assert(stat.isFile() && !stat.isSymbolicLink(), `Unsafe package input: ${source}`);
  assert.equal(fs.realpathSync(filename), filename, `Indirect package input: ${source}`);
  return fs.readFileSync(filename);
};
for (const [entry, source] of Object.entries({
  'notepress/notepress.php': 'wordpress/notepress/notepress.php',
  'notepress/storage.php': 'wordpress/notepress/storage.php',
  'notepress/snapshot.php': 'wordpress/notepress/snapshot.php',
  'notepress/guards.php': 'wordpress/notepress/guards.php',
  'notepress/render.php': 'wordpress/notepress/render.php',
  'notepress/render-math.php': 'wordpress/notepress/render-math.php',
  'notepress/content.php': 'wordpress/notepress/content.php',
  'notepress/paired-work.php': 'wordpress/notepress/paired-work.php',
  'notepress/publication.php': 'wordpress/notepress/publication.php',
  'notepress/drafts.php': 'wordpress/notepress/drafts.php',
  'notepress/media-upload.php': 'wordpress/notepress/media-upload.php',
  'notepress/preview.php': 'wordpress/notepress/preview.php',
  'notepress/http-preview.php': 'wordpress/notepress/http-preview.php',
  'notepress/classic-preview.css': 'wordpress/notepress/classic-preview.css',
  'notepress/preview-viewer.js': 'wordpress/notepress/preview-viewer.js',
  'notepress/author.css': 'wordpress/notepress/author.css',
  'notepress/readme.txt': 'wordpress/notepress/readme.txt',
  'notepress/LICENSE': 'LICENSE',
  'notepress/THIRD_PARTY_NOTICES.md': 'THIRD_PARTY_NOTICES.md',
  'notepress/composer.json': 'wordpress/composer.json',
  'notepress/composer.lock': 'wordpress/composer.lock',
  'notepress/dependencies.lock.json': 'wordpress/dependencies.lock.json',
})) {
  files[entry] = readSource(source);
}
const sha256 = (bytes) => crypto.createHash('sha256').update(bytes).digest('hex');
const lock = JSON.parse(files['notepress/dependencies.lock.json']);
const composer = JSON.parse(files['notepress/composer.lock']);
assert.equal(lock.schema, 'np-php-dependencies-v1', 'Unknown PHP dependency lock');
assert.equal(lock.composer_manifest_sha256, sha256(files['notepress/composer.json']), 'Composer manifest differs from dependency lock');
assert.equal(lock.composer_lock_sha256, sha256(files['notepress/composer.lock']), 'Composer lock differs from dependency lock');
assert.deepEqual(lock.packages, composer.packages.map((dependency) => ({
  name: dependency.name, version: dependency.version, source: dependency.source.url,
  reference: dependency.source.reference, licenses: dependency.license,
})), 'Composer package inventory mismatch');
assert.equal(lock.packages.find((dependency) => dependency.name === 'league/commonmark')?.version, '2.10.3', 'CommonMark version mismatch');
assert.equal(lock.packages.find((dependency) => dependency.name === 'league/commonmark')?.reference, '6efbd9c472b91db0a3350fcd601c8332c2382e1f', 'CommonMark source mismatch');
assert.equal(lock.wikitexvc.reference, 'd3b5cf816368cb435a6fe3b1c7f899a87bf45c2f', 'WikiTexVC source mismatch');
const dependencyNames = [];
function collectDependencies(relative) {
  const directory = path.join(root, 'wordpress/notepress', relative);
  const stat = fs.lstatSync(directory);
  assert(stat.isDirectory() && !stat.isSymbolicLink(), `Unsafe dependency directory: ${relative}`);
  assert.equal(fs.realpathSync(directory), directory, `Indirect dependency directory: ${relative}`);
  for (const entry of fs.readdirSync(directory, { withFileTypes: true })) {
    const name = `${relative}/${entry.name}`;
    if (entry.isDirectory()) collectDependencies(name);
    else {
      const bytes = readSource(`wordpress/notepress/${name}`);
      assert.equal(sha256(bytes), lock.files[name], `PHP dependency hash mismatch: ${name}`);
      dependencyNames.push(name);
      files[`notepress/${name}`] = bytes;
    }
  }
}
collectDependencies('vendor');
collectDependencies('wikitexvc');
assert.deepEqual(dependencyNames.sort(), Object.keys(lock.files).sort(), 'PHP dependency inventory mismatch');
for (const license of [
  'vendor/composer/LICENSE', 'vendor/dflydev/dot-access-data/LICENSE',
  'vendor/league/commonmark/LICENSE', 'vendor/league/config/LICENSE.md',
  'vendor/nette/schema/license.md', 'vendor/nette/utils/license.md',
  'vendor/psr/event-dispatcher/LICENSE', 'vendor/symfony/deprecation-contracts/LICENSE',
  'vendor/symfony/polyfill-php80/LICENSE', 'wikitexvc/COPYING',
  'wikitexvc/Mhchem/LICENSE.mhchemParser-ts.txt',
]) {
  assert(files[`notepress/${license}`]?.length > 0, `PHP dependency license missing: ${license}`);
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
