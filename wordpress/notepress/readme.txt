=== NotePress ===
Requires at least: 7.1.4
Requires PHP: 8.3
Stable tag: 0.3.5
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Paired with the desktop Obsidian NotePress plugin. Use the WordPress writing page
to prepare a Markdown work draft for import, handback, preview and same-ID publication.
Database compatibility verified on WordPress 7.1.5 / PHP 8.3.36 with MySQL
8.0.46 and MariaDB 10.11.19. Controlled writes require single-site WordPress,
native wpdb with mysqli, and InnoDB.

== Changelog ==
= 0.3.5 =
* Find the same linked draft from the current Obsidian note or the article list.
* Preview imported images in the local note and identify unresolved image references.
* Open the WordPress preview from the writing page, see the rendered mode and revision, and read it in a dedicated view on narrow screens.
* Keep author captions and image descriptions in classic previews without adding captions from attachment metadata.
* Publish the original article with its saved images after explicit confirmation.

= 0.3.4 =
* Preview the reviewed Wh0-0_theme 0.2.0 classic article area with responsive images and attachment captions.
* Fall back to the built-in preview when the active classic theme or single-post template is unsupported.

= 0.3.3 =
* Enable activation and controlled writes on MySQL 8.0.46 with native wpdb and InnoDB.
* Refuse a controlled write safely when the MySQL permission recheck conflicts with a concurrent role update.

= 0.3.2 =
* Hand back an Obsidian work draft with pasted PNG or JPEG images to the original article.
* Preview saved work in the active block theme's supported single-post layout in WordPress and Obsidian.
* Refresh the site preview manually after template or style changes. Unsupported templates use the built-in preview with a reason.

The selected-article HTTP media entry creates one request-bound PNG/JPEG image.
It requires current article edit and upload rights, not publication rights.
Original-result lookup never uploads again; explicit original-operation ending
returns the accepted image or confirms no committed attachment, with possible
file remnants. Database rollback does not delete files. No existing image is
replaced or deleted. The writing page accepts one explicitly selected PNG/JPEG;
choosing a file alone does not upload. Confirmed results append a canonical
reference without saving or publishing. Cold recovery or intervening edits require
explicit insertion. Unknown uploads retain the original journal and can be
checked or explicitly ended without uploading again.

== Installation ==
Upload the generated notepress-wordpress.zip through Plugins > Add New > Upload Plugin.
Activate NotePress. Activation creates empty internal InnoDB operation and paired-work tables;
no existing article is adopted or changed.
The WordPress database account requires CREATE permission for the plugin tables
at activation, including when those tables already exist.
Activation also initializes or rotates a private nonautoload preview signing key.

Internal preview qualifications bind filtered HTML, formulas, verified image URLs,
the selected accepted work version and current native state to a short-lived
receipt. The preview response alone is not a consumed publication authorization.

The internal qualified publisher now consumes preview ticket identity in the
same transaction as the real same-post publication and exact result. Historical
recovery remains available after receipt expiry or key rotation. The HTTP
publisher accepts only the qualified request with its original receipt.
A selected-post author editor is provided under NotePress Writing in your own
article's row action. It edits title, excerpt and Markdown while preserving the
selected category/tag settings. An unmanaged article requires author-supplied
Markdown and explicit adoption; native HTML is shown only as comparison text.
Check Changes preserves typed input. Server differences need explicit confirmation;
loading server work retains the replaced input in this page until it is closed.

Save Work does not change the public article. Check and Preview requires the
saved input, and Publish explicitly updates the same article using that displayed
preview's receipt. Input changes and expiry invalidate the old preview. The
sandboxed document disables links and scripts, uses no extra assets and initially
loads only verified image URLs. CSP does not guarantee every redirected image path.

The editor requires browser Web Locks and secure-context cryptography for writes.
It keeps a bounded metadata-only operation journal for this origin/site/actor/post;
no Markdown, nonce, credential or preview receipt is stored there. An unresolved
result blocks replacement writes and is checked by its original operation/hash.
Exact retry is explicit and available only while the original request remains in
this page's memory. Closing the page loses unsaved input and that in-memory request.
Missing results remain unresolved; a historical success does not prove the
currently displayed input or current public state was published.

== Authentication ==
Uses WordPress core cookie sessions with REST nonces, or core application passwords
over HTTPS. No custom login or HTTP application-password bypass is provided.
Only the current user's editable ordinary draft/published posts are readable.
Password-protected posts are excluded. Contributors gain no additional rights.

== Limits ==
The internal PHP renderer bundles locked CommonMark/WikiTexVC dependencies and
licenses. It validates a bounded Markdown/formula subset and canonical media
references, emits strict MathML and refuses substantive native KSES loss.
PHP intl/dom/mbstring are required; discovery reports missing extensions.
GET capabilities, paginated metadata, single-post reading, exact complete-work
operation recovery and a selected-post change check are provided.
Operation recovery requires the original request hash and current object
permissions, and returns only a validated historical np-work-result-v1,
np-owner-result-v1 or np-publication-result-v1. Missing
or refused results do not prove rollback or safe retry. Old text-only operation
schemas are not exposed. Recovery never saves, replays or renews a write intent.
The change check compares an optional complete
np-public-v1 baseline against a fresh accepted snapshot. Its result is only an
observation and always reports write_authorized=false; it cannot rebase work,
grant publishing rights or prevent later concurrent changes.
The selected-post work endpoint exposes complete retained work and freshly
checked public-source correspondence; the explicit preview endpoint returns a
qualification and an inert display document. These require direct core-authenticated
requests, with cookie authentication using a REST header nonce. HTTPS is required
outside WordPress's explicit local development environment.
The basic reader's trusted Markdown/fingerprint remain unavailable. Separate
selected-post APIs prepare complete content without writes, explicitly adopt,
save, reconcile or release work, and publish only with a bound preview receipt.
They reuse the same transaction, current permission authority and exact operation
results. Preparation never changes the caller's base/epoch/revision/operation
or grants permission; uncertainty requires checking the original operation.
The controlled native-draft API creates one empty native draft for a fixed
original operation and title. It does not adopt work or publish. Original result
recovery works before the caller knows the assigned article ID, including a
durable original noncommit after confirmed rollback. Missing or uncertain results
never authorize a replacement create. Current creation permission is sufficient;
publishing permission is not required. The NotePress writing submenu provides
a title-only new-draft entry. It retains the original operation across navigation
and checks it before creating again; unknown results cannot trigger replacement.
Confirmed creation opens that same article's writing page. Returning to the
new-draft entry offers the verified original article and an explicit separate
action to begin another draft. No title or source is stored in the journal.
There is no import API. The selected-image upload API is described above. An internal development
service can retain private text-only work without adopting the article, validating
its content for publication or changing public content. Its private CPT has no
REST/UI/export access. Internal baselines are not complete fingerprints.
The accepted snapshot collector fingerprints native article state, terms and
actual local image references; the change-check route exposes that observation.
It does not create trusted Markdown or enable adoption or publishing.
Unsupported source/owner records or remote/unknown image resources are rejected.
Article-level guards reject native post updates, trash/untrash/delete and protected
metadata writes for active/frozen or invalid NotePress owner records. Owner/source
metadata cannot be written through native metadata APIs on ordinary posts.
Paired article reads retain the author's original core permissions and report a
read-only mode without claiming the article is unmanaged. Controlled work writes
use the shared serialized owner/epoch/version service; they do not provide
universal exclusion of skipped-plugin native requests.
Bounded attachment preflight checks the full current managed reference set.
Referenced media or incomplete/stale observations refuse supported edit/delete
capabilities, REST/post updates and attachment lifecycle entry points.
New native uploads retain their normal creation path. These preflights do not
wrap arbitrary trusted-PHP metadata/image/file functions or provide universal
native/file CAS. External media writing remains unavailable.
The internal paired service can release ownership while retaining complete
work/history and a durable epoch tombstone; explicit re-adoption advances the
epoch and validates newly confirmed content. Ordinary plugin enable/disable
never requires a per-post release.
Its internal same-ID publication executor uses core wp_update_post, an exact
one-use native allowance, immutable before/after versions and a protected pointer
to the completed publication. Saved work alone is not a public source.
Current source qualification requires fresh native and active owner/epoch
agreement. Only the verified core in-memory object cache and transactional core
tables (including options) are eligible. Core SQL failure closes the dedicated
connection; arbitrary hook external effects are not transactionally reversible.
The HTTP publisher delegates the qualified transaction. The selected-post
author editing candidate uses the native Writing page and qualified preview.
An admitted rolled-back HTTP request may retain an exact terminal noncommit
result; only that bound result can clear its original browser journal.
HTTP errors or missing results alone remain unresolved.
An explicit internal reconciliation action can accept a freshly observed native
base and selected complete work as a new revision after divergence. It preserves
old versions and public source and does not alter the public article. Ordinary
save/publish still refuses the old base; no automatic rebase or HTML conversion
occurs. Historical reconciliation results are separately versioned and do not
prove current alignment. HTTP reconciliation requires an explicit bound action;
the author candidate requires confirmation of the exact compared server state
and typed input.
Referenced category/tag edit_term/delete_term capabilities are guarded, including
category ancestors. Standard term-list bulk delete checks the entire selection
before deleting; assignment and unrelated resource edits remain native.
These bounded entry gates do not veto trusted-PHP taxonomy functions or provide
cross-entry locks. Hierarchy/reference limits and exact scope are in the protocol.
HTML is returned as stored, without executing
shortcodes or applying display filters; clients must not treat it as trusted HTML.
The home-URL hash is URL-bound, not a secret or globally unique installation identity:
URL changes change the binding; clones at the same URL share it.
Disabling or uninstalling the plugin leaves all existing content and data intact.
No persistent MU component continues enforcing protection after deactivation.
Native changes while disabled must be reconciled on return; stored old Markdown
does not automatically become trusted source for changed public HTML.

== License ==
GPL-3.0-or-later. See LICENSE included in this package.
