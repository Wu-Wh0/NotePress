# WordPress development candidate

`notepress/` contains the independently installable WordPress half of the paired
development candidate. It implements read routes, shared work storage,
controlled writes, author editing, restricted preview, media, same-post
publication and exact operation-result recovery. It needs no companion theme or
extra plugin. This does not turn the released Obsidian 0.2.0 client into a paired
client. Use the matching desktop candidate for the complete handoff workflow.

From the repository root, run `npm run build:wordpress` to produce
`dist/notepress-wordpress.zip`. The ZIP contains one `notepress/` directory with
the product files, locked renderer dependencies, corresponding source, readme
and required licenses. Node is a developer build tool;
authors upload the ZIP using WordPress's native plugin installer.
The paired release workflow includes this ZIP alongside the desktop Obsidian
ZIP. The published `0.2.0` release still contains only the Obsidian plugin.

The plugin header declares WordPress 7.1.4 / PHP 8.3; the actual verification baseline
is WordPress 7.1.4 / PHP 8.3.36. Other versions are unverified.
See the [architecture](../docs/architecture.md#wordpress-entry-and-dependencies)
for module responsibilities and the [protocol](../docs/protocol.md) for actual
read/write routes, permissions, fingerprints and consistency limits.
Activation, deactivation and uninstall do not adopt articles or delete their data.

The candidate includes an internal PHP Markdown/MathML renderer with locked,
bundled dependencies and licenses. Controlled content, preview and publication
services use this renderer; its presence does not authorize arbitrary writes.
Discovery reports missing `intl`, `dom` or `mbstring` extensions.
See the [rendering contract](../docs/protocol.md#internal-authoritative-rendering-candidate)
for syntax, budgets and limits. ZIP construction verifies the exact dependency
inventory in `dependencies.lock.json` and the Composer lock; authors install
only the ZIP.

## State and permissions

Private work and operation storage, native public snapshots and qualified
publication are distinct. A complete work result or released historical draft
does not by itself establish current public Markdown, current ownership or
permission to publish. Every operation checks the capabilities and bindings
specified in the protocol.

`guards.php` protects managed or invalid ownership and referenced resources
through the supported core entry points. The plugin permits ordinary
enable/disable; it does not require persistent MU code or promise to exclude
every late native write that began without loading NotePress. Do not substitute
an old admission-lock investigation for the accepted consistency contract.

## Integration checks

Scripts in [`tests/`](tests) exercise bounded storage, snapshot, permission,
guard, work, render, preview, media, publication and HTTP-adapter behavior.
They require the exact guarded isolated WordPress/database environment and
script-specific inputs such as `NOTEPRESS_TEST_ONLY=1`, `WP_ROOT` and
`NOTEPRESS_TEST_ACTOR`. They create and retain TESTONLY objects. Inspect the
selected script before running it; never use a normal site or real articles.
These scripts are excluded from the install ZIP.

`npm test` runs Node tests; `npm run build:wordpress` verifies and packages
files. Neither command runs these WordPress-core integration scripts.
Internal REST dispatch, actual HTTPS/application-password authentication,
author UI and native Obsidian behavior are separate layers. Select necessary
checks using [CONTRIBUTING](../CONTRIBUTING.md#verification-by-change), and report
only the layers actually exercised.
