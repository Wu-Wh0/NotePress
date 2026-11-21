# NotePress architecture

This document maps the current source and its boundaries. The [protocol](protocol.md)
defines wire formats and consistency rules; [CONTRIBUTING](../CONTRIBUTING.md)
owns development commands and verification. Unimplemented investigations are
marked and collapsed in the protocol, not treated as runtime requirements.

## Product boundaries

The Obsidian 0.2.0 release is a one-way native REST publisher. The paired
release, available from 0.3.0, provides WordPress and desktop Obsidian plugins
from this repository:

| Surface | Current behavior | Boundary |
| --- | --- | --- |
| Desktop host | Local preview, original-operation recovery, and the associated-note import, handback, remote preview and publication flow | Each write targets a confirmed note or the original WordPress article. |
| WordPress plugin | Article reads, controlled work storage, author editing, preview qualification, media, same-post publication and exact operation results | Operations require their own capabilities, bindings and guards; a read is not writing permission |
| Release workflow | Builds both install packages and verifies a GitHub Draft's downloads | Final publication is a separate maintainer action |

The paired product needs one NotePress plugin on each platform. Its runtime
does not depend on a custom theme, another plugin or a persistent bridge.
Developer tools and isolated integration fixtures are not author prerequisites.

### Optional site renderer

Obsidian edits the local note, WordPress owns the work revision and publish
decision, and the optional site renderer would show that revision in the
site's presentation layer. The paired plugins currently ship a built-in
preview. Vault CSS changes refresh the local preview.

For issue #17, isolated probes confirmed that WordPress resolves a block
template, its template part and global styles on the server. Updating the
part and styles changed the preview while the work revision and content
digest stayed the same. A missing template used the built-in preview in the
probe. An isolated Astro development endpoint also picked up a component
edit on the next request without restarting the server.

For a product integration, WordPress would qualify the selected revision
before any render request and check the returned revision and renderer
version. A WordPress renderer would resolve the active theme on its own
server. An external renderer such as Astro would require site-admin
configuration and server-to-server authorization for unpublished content.
Display output would use a restricted preview surface, private uncached
responses and a built-in fallback when the renderer is unavailable. Publish
qualification and operation recovery remain separate. Site renderer
integration, classic theme compatibility and live updates in an open
preview remain unimplemented.

## Desktop entry and dependencies

`src/main.js` is the Obsidian entry. It registers native commands, settings,
preview views, lifecycle invalidation and the article dialog.

| Modules | Responsibility |
| --- | --- |
| [`main.js`](../src/main.js), [`i18n.js`](../src/i18n.js) | Host composition, native UI and localized messages |
| [`host-controller.js`](../src/host-controller.js), [`article.js`](../src/article.js), `preview-*` | Selected editor source and referenced images, safe local rendering, preview lifetime and invalidation |
| [`paired-article-runtime.js`](../src/paired-article-runtime.js), [`paired-article-view.js`](../src/paired-article-view.js) | Explicit pagination, selection, checks and confirmed import |
| [`paired-import.js`](../src/paired-import.js), [`paired-import-notes.js`](../src/paired-import-notes.js) | Initial comparison state, durable local association, exclusive note creation and guarded local edits |
| [`paired-import-media.js`](../src/paired-import-media.js) | Detects image references, fetches and verifies selected attachment bytes, and rewrites only migrated image uses |
| [`paired-author.js`](../src/paired-author.js) | Compares the linked note and work version, confirms one-sided updates, qualifies preview and publication, and verifies the original write before advancing the association checkpoint |
| [`paired-host-runtime.js`](../src/paired-host-runtime.js), [`paired-journal.js`](../src/paired-journal.js) | Exact original-operation recovery under the main Window's Web Lock; retain confirmed records |
| [`paired-client.js`](../src/paired-client.js) | Capability negotiation, site/actor/post bindings, complete fingerprints and paired operation contracts |
| [`wordpress-client.js`](../src/wordpress-client.js) | Bounded HTTPS transport, native REST client, transport errors and response limits |
| [`publisher.js`](../src/publisher.js), [`journal-store.js`](../src/journal-store.js) | Existing native REST publication/recovery machinery, retained with tests; not an enabled publication path in the paired desktop host |

The desktop host constructs its preview controller with `readOnly: true` and
closed publisher/client factories. In the paired host, the article dialog owns
handback and publication through `paired-author.js`.

The article path is `main → article runtime/view → paired reader → HTTPS`.
The recovery path is `main → host runtime → paired journal/client → HTTPS`.
Import refreshes the selected work through the article path. Explicit
confirmation then writes the selected note if needed and records the association.

## WordPress entry and dependencies

[`wordpress/notepress/notepress.php`](../wordpress/notepress/notepress.php)
loads the modules, registers discovery/read routes and installs hooks. The
plugin uses WordPress core authentication and permissions; it does not implement
another identity service.

| Modules | Responsibility |
| --- | --- |
| `storage.php` | Private work and operation persistence, schema installation and bounded database operations |
| `snapshot.php`, `guards.php` | Canonical native-state fingerprints, ownership and supported native-edit/resource guards |
| `render.php`, `render-math.php`, `content.php` | Bounded Markdown/MathML rendering and complete-content qualification |
| `paired-work.php` | Work versions, ownership epochs, reconciliation and exact operation results |
| `publication.php`, `media-upload.php` | Qualified same-post publication and operation-bound media handling |
| `drafts.php` | Author work editing and WordPress UI integration |
| `preview.php`, `http-preview.php`, `preview-viewer.js` | Preview qualification/viewing and controlled HTTP adapters, including work/write/operation routes |

`http-preview.php` is broader than its filename: it is also a controlled HTTP
adapter. Route schemas, permission checks and failure behavior belong in the
[protocol](protocol.md), not a second API specification here.

Locked renderer dependencies, their source and licenses are bundled in the
WordPress ZIP. No Composer process runs on an author's site.

## Data ownership and write boundaries

| Data | Owner and meaning |
| --- | --- |
| Note text and editor buffer | Obsidian Vault/user. Import preserves existing frontmatter and rechecks the complete original at the write boundary. An existing target uses a single saved active editor or a `Vault.process` callback with no target editor view. |
| Plugin settings | Vault configuration; stores a secret reference, with the value supplied by native SecretStorage |
| Paired operation journal | Desktop plugin data under `journal/paired`; durable recovery evidence, not a note association or common baseline |
| Legacy publication journal | Separate native REST recovery state; must not be repurposed as paired import state |
| Work text, versions, owner and exact results | WordPress private plugin storage; published post state remains a separate core object |
| Local association/initial comparison | `association/bindings.json` under the Vault plugin directory. Vault-relative path, site, actor, article and title identify the association. Revision, writer epoch and work/local/remote digests preserve the first comparison. Migrated attachment IDs map to filenames beside the note. |

Exclusive creation installs a completed file without overwriting an existing
path. Obsidian discovers this file through its normal Vault indexing. If a note
write succeeds and association persistence fails, the author can explicitly
select the indexed note and repeat comparison and confirmation. The note,
images and binding have separate persistence boundaries, so a failed import
can leave verified image files in the note folder. Matching image bytes are
reused on retry.

Checks do not reserve, acknowledge or clear journal records. Unknown dispatched
writes are recovered by their exact operation identity, not blindly repeated.
WordPress public snapshots and retained work are separate observations; released
historical work is not automatically current public Markdown.

## Builds and verification boundaries

[`build.mjs`](../build.mjs) bundles the desktop entry and creates a deterministic
three-file install ZIP. [`tools/build-wordpress.mjs`](../tools/build-wordpress.mjs)
packages the independent WordPress plugin with dependency/source/license checks.
The WordPress builder currently imports ZIP support from `build.mjs`; this is an
existing build coupling, not a separate shared runtime package.

The Node tests exercise clients, host composition, rendering and persistence
with bounded fixtures. `wordpress/tests/` contains guarded WordPress-core
integration scripts which create and retain synthetic data. They are not run
by `npm test`, and building the WordPress ZIP does not execute them.

CI runs the required Linux and Windows package jobs. Documentation-only PRs
take the lightweight path described in [CONTRIBUTING](../CONTRIBUTING.md#verification-by-change).
Native UI, actual WordPress HTTPS, author intent and hosted-site behavior remain
separate verification layers.

## Where changes belong

Host wiring stays in `main`, article selection and import confirmation in the
article runtime, and remote protocol validation in the client. Server persistence
and HTTP adapters remain distinct. The local association and the original-operation
journal have separate storage.

Update this map when actual responsibilities change. Keep pending designs,
machine paths, acceptance logs and temporary runtime procedures out of it.
