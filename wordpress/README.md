# WordPress development candidate

`notepress/` contains the first read-only slice of the paired WordPress plugin.
It is independently installable, with no extra plugins, theme or runtime dependencies.
It does not enable the existing Obsidian 0.2.0 client to use the paired protocol.

From the repository root, run `npm run build:wordpress` to produce
`dist/notepress-wordpress.zip`. The ZIP contains one `notepress/` directory with
the product PHP, readme and repository GPL license. Node is a developer build tool;
authors upload the ZIP using WordPress's native plugin installer.
The existing Obsidian build and release workflow remain separate; this candidate
has not been added to release assets. No package version or dependency is changed.

The plugin header declares WordPress 7.1.4 / PHP 8.3; the actual verification baseline
is WordPress 7.1.4 / PHP 8.3.36. Other versions are unverified.
See [protocol](../docs/protocol.md) for the current read-only response contract.
Activation, deactivation and uninstall do not adopt articles or delete their data.
