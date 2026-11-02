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
Activate NotePress. No data is adopted or changed on activation.
Use only a separate test site until the paired product is accepted.

== Authentication ==
Uses WordPress core cookie sessions with REST nonces, or core application passwords
over HTTPS. No custom login or HTTP application-password bypass is provided.
Only the current user's editable ordinary draft/published posts are readable.
Password-protected posts are excluded. Contributors gain no additional rights.

== Limits ==
Only GET capabilities, paginated post metadata and single-post reading are provided.
Trusted Markdown, work drafts, fingerprints, preview eligibility, imports, media
writes and publishing are unavailable. HTML is returned as stored, without executing
shortcodes or applying display filters; clients must not treat it as trusted HTML.
The home-URL hash is URL-bound, not a secret or globally unique installation identity:
URL changes change the binding; clones at the same URL share it.
Disabling or uninstalling the plugin leaves all existing content and data intact.

== License ==
GPL-3.0-or-later. See LICENSE included in this package.
