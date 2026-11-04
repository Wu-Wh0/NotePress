=== NotePress ===
Requires at least: 7.1.4
Requires PHP: 8.3
Stable tag: 0.2.0
License: GPL-3.0-or-later
License URI: https://www.gnu.org/licenses/gpl-3.0.html

Private development candidate: read-only paired-plugin discovery.
This is not the paired publishing product or a new public release.
Verified environment baseline: WordPress 7.1.4 / PHP 8.3.36.
Older and newer environments have not been verified.

== Installation ==
Upload the generated notepress-wordpress.zip through Plugins > Add New > Upload Plugin.
Activate NotePress. Activation creates an empty internal InnoDB operations table;
no existing article is adopted or changed.
Use only a separate test site until the paired product is accepted.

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
It provides no external render/write route, preview eligibility or publication.
Only GET capabilities, paginated post metadata and single-post reading are provided.
Trusted Markdown, work drafts, fingerprints, preview eligibility, imports, media
writes and publishing are unavailable through the API. An internal development
service can retain private text-only work without adopting the article, validating
its content for publication or changing public content. Its private CPT has no
REST/UI/export access. Internal baselines are not complete fingerprints.
An additional internal collector can fingerprint accepted native article state,
terms and actual local image references. This is not exposed by the REST API,
does not create trusted Markdown, and does not enable adoption or publishing.
Unsupported source/owner records or remote/unknown image resources are rejected.
Article-level guards reject native post updates, trash/untrash/delete and protected
metadata writes for active/frozen or invalid NotePress owner records. Owner/source
metadata cannot be written through native metadata APIs on ordinary posts.
Paired article reads retain the author's original core permissions and report a
read-only mode without claiming the article is unmanaged. No ownership writer,
adoption API, media protection or adoption-race lock is implemented.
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

== License ==
GPL-3.0-or-later. See LICENSE included in this package.
