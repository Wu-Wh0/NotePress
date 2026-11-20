# NotePress architecture

This document maps the current source and its boundaries. The [protocol](protocol.md)
defines wire formats and consistency rules; [CONTRIBUTING](../CONTRIBUTING.md)
owns development commands and verification. Unimplemented investigations are
marked and collapsed in the protocol, not treated as runtime requirements.

## Product boundaries

The published Obsidian 0.2.0 release is a one-way native REST publisher. The
development branch builds paired WordPress and desktop Obsidian plugins from
this repository. These are different installation and capability boundaries:

| Surface | Current development behavior | Boundary |
| --- | --- | --- |
| Desktop host | Local preview, explicit original-operation recovery, explicit article selection and read-only checks | Old publication and association writes are closed; no paired note import, common local baseline or complete handoff |
| WordPress plugin | Article reads, controlled work storage, author editing, preview qualification, media, same-post publication and exact operation results | Operations require their own capabilities, bindings and guards; a read is not writing permission |
| Release workflow | Builds and verifies an Obsidian GitHub Draft | Does not distribute the paired WordPress package or publish the Draft |

The paired product needs one NotePress plugin on each platform. Its runtime
does not depend on a custom theme, another plugin or a persistent bridge.
Developer tools and isolated integration fixtures are not author prerequisites.

## Desktop entry and dependencies

`src/main.js` is the Obsidian entry. It registers native commands, settings,
preview views, lifecycle invalidation and the article dialog.

| Modules | Responsibility |
| --- | --- |
| [`main.js`](../src/main.js), [`i18n.js`](../src/i18n.js) | Host composition, native UI and localized messages |
| [`host-controller.js`](../src/host-controller.js), [`article.js`](../src/article.js), `preview-*` | Selected editor source and referenced images, safe local rendering, preview lifetime and invalidation |
| [`paired-article-runtime.js`](../src/paired-article-runtime.js), [`paired-article-view.js`](../src/paired-article-view.js) | Explicit pagination, selection and read-only checking; suppress stale results after context changes or close |
| [`paired-host-runtime.js`](../src/paired-host-runtime.js), [`paired-journal.js`](../src/paired-journal.js) | Exact original-operation recovery under the main Window's Web Lock; retain confirmed records |
| [`paired-client.js`](../src/paired-client.js) | Capability negotiation, site/actor/post bindings, complete fingerprints and paired operation contracts |
| [`wordpress-client.js`](../src/wordpress-client.js) | Bounded HTTPS transport, native REST client, transport errors and response limits |
| [`publisher.js`](../src/publisher.js), [`journal-store.js`](../src/journal-store.js) | Existing native REST publication/recovery machinery, retained with tests; not an enabled publication path in the paired desktop host |

The desktop host constructs its preview controller with `readOnly: true` and
closed publisher/client factories. File presence and exported low-level writer
methods do not mean that ordinary desktop writing is enabled.

The article path is `main → article runtime/view → paired reader → HTTPS`.
The recovery path is `main → host runtime → paired journal/client → HTTPS`.
They serve different purposes: a selected article observation neither creates
an association nor advances an operation journal or a common baseline.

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
| Note text and editor buffer | Obsidian Vault/user; the paired desktop paths currently do not import or overwrite them |
| Plugin settings | Vault configuration; stores a secret reference, with the value supplied by native SecretStorage |
| Paired operation journal | Desktop plugin data under `journal/paired`; durable recovery evidence, not a note association or common baseline |
| Legacy publication journal | Separate native REST recovery state; must not be repurposed as paired import state |
| Work text, versions, owner and exact results | WordPress private plugin storage; published post state remains a separate core object |
| Local association/common baseline | Not implemented; no current file format is promised |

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

Follow the dependency boundary involved in a change rather than splitting files
by line count. Host wiring stays in `main`; read-only orchestration stays in the
article runtime; protocol validation stays in the client; server persistence and
HTTP adapters remain distinct. New persistent import state needs its own agreed
contract before implementation, not a reuse of the operation journal by accident.

Update this map when actual responsibilities change. Keep pending designs,
machine paths, acceptance logs and temporary runtime procedures out of it.
