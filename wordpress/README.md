# WordPress development candidate

`notepress/` contains the first read-only slice of the paired WordPress plugin.
It is independently installable, with no extra plugins, theme or runtime dependencies.
It does not enable the existing Obsidian 0.2.0 client to use the paired protocol.

From the repository root, run `npm run build:wordpress` to produce
`dist/notepress-wordpress.zip`. The ZIP contains one `notepress/` directory with
the product PHP files, readme and repository GPL license. Node is a developer build tool;
authors upload the ZIP using WordPress's native plugin installer.
The existing Obsidian build and release workflow remain separate; this candidate
has not been added to release assets. The package version remains unchanged.

The plugin header declares WordPress 7.1.4 / PHP 8.3; the actual verification baseline
is WordPress 7.1.4 / PHP 8.3.36. Other versions are unverified.
See [protocol](../docs/protocol.md) for the current read-only response contract.
Activation, deactivation and uninstall do not adopt articles or delete their data.

The candidate includes an internal PHP Markdown/MathML renderer with locked,
bundled dependencies and licenses. It adds no public rendering or write route.
Discovery reports missing `intl`, `dom` or `mbstring` extensions.
See the [rendering contract](../docs/protocol.md#internal-authoritative-rendering-candidate)
for syntax, budgets and limits. ZIP construction verifies the exact dependency
inventory in `dependencies.lock.json` and the Composer lock; authors install
only the ZIP. `wordpress/tests/render.php` uses `NOTEPRESS_TEST_ONLY=1`,
`WP_ROOT` and `NOTEPRESS_TEST_ACTOR` to check a synthetic ordinary author in the
guarded isolated database. It retains one new synthetic attachment.

The current candidate includes internal text storage without opening write
routes or changing the advertised read-only capabilities. Activation creates
an empty InnoDB operations table; the private work CPT is hidden from REST/UI
and export. Its text snapshots and internal row-only baseline are not an
article adoption, complete fingerprint or trusted renderer.

The focused integration script is `wordpress/tests/storage.php`. It requires
`NOTEPRESS_TEST_ONLY=1` and `WP_ROOT` for the explicitly guarded, independent
loopback test database. It creates new TESTONLY fixtures and retains them;
do not run it on a normal WordPress site. It is excluded from the installation ZIP.

`snapshot.php` adds an internal accepted public-state collector and deterministic
`np-public-v1` digest, independently of the storage baseline. The REST API still
advertises no fingerprint or write capability. The collector accepts only
supported native post state and bounded, referenced local upload images; it
rejects unknown source/owner markers and never adopts or publishes an article.
Its canonical encoding, precise owner JSON contract and unsupported resource
boundaries are documented in the protocol. Focused TESTONLY integration lives in
`wordpress/tests/snapshot.php`; it does not run the storage suite.

`guards.php` rejects native edits, protected metadata changes and lifecycle
operations on ordinary posts with active/frozen or invalid NotePress ownership.
The paired read/list API and internal storage still check the author's original
core permissions through a narrow read context. Their read-only responses do
not claim an article is unmanaged. No ownership writer or adoption API exists.
Media/resource indexes and adoption-race handling remain unimplemented;
this is an article-level gate, not a cross-entry lock. The focused test
`wordpress/tests/guards.php` creates new TESTONLY fixtures and distinguishes
core REST dispatch from actual HTTP authentication and author UI acceptance.

The guard also rejects category/tag `edit_term` and `delete_term` checks when
managed/invalid articles reference the resource, including category ancestors.
Standard term-list bulk deletion has an all-selected-items preflight. Assignment
to an unmanaged article and unrelated resource edits remain native. These are
bounded capability/screen gates, not trusted-PHP taxonomy function vetoes or
adoption locks. Limits and exact entry points are in the protocol;
`wordpress/tests/terms.php` provides the focused TESTONLY integration.
