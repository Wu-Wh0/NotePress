# NotePress for WordPress

`notepress/` contains the independently installable WordPress half of the paired
release, available from 0.3.0. It implements read routes, shared work storage,
controlled writes, author editing, restricted preview, media, same-post
publication and exact operation-result recovery. Use the matching desktop
package for the author handoff workflow.

From the repository root, run `npm run build:wordpress` to produce
`dist/notepress-wordpress.zip`. The ZIP contains one `notepress/` directory with
the product files, locked renderer dependencies, corresponding source, readme
and required licenses. Node is a developer build tool;
authors upload the ZIP using WordPress's native plugin installer.
The paired release workflow includes this ZIP alongside the desktop Obsidian
ZIP. The published `0.2.0` release still contains only the Obsidian plugin.

The plugin header declares WordPress 7.1.4 / PHP 8.3. Database compatibility
checks use WordPress 7.1.5 / PHP 8.3.36 with MySQL 8.0.46 and MariaDB 10.11.19.
Controlled writes require a single-site WordPress installation with native
`wpdb`, `mysqli` and InnoDB. Activation requires permission to create the
plugin tables, including when those tables already exist.
See the [architecture](../docs/architecture.md#wordpress-entry-and-dependencies)
for module responsibilities and the [protocol](../docs/protocol.md) for actual
read/write routes, permissions, fingerprints and consistency limits.
Activation, deactivation and uninstall do not adopt articles or delete their data.

## Active Theme Preview

On the NotePress writing page, save and check the current Markdown draft.
Select **使用活动主题预览** and click **检查并预览**. Click it again to read the
saved revision and active theme. The preview displays the reviewed title and Markdown,
with attachment captions for standalone images when available.

Supported templates contain one Post Title and one Post Content block, with
Group, Columns, Column, Paragraph, Heading and active-theme template parts.
Structured Global Styles supply layout, color and typography. Pattern,
navigation, query, shortcode, custom blocks and other unsupported structures
use the built-in preview and show a reason. Theme scripts, font downloads,
custom CSS and other theme resources stay out of the sandbox. The preview
uses the same saved draft and publication confirmation flow in either mode.

In Obsidian, choose **Active theme preview** in the linked article
check, then use **Refresh site preview** after saving site style changes.
The heading identifies the saved work revision. **Built-in site preview**
switches back. Unhanded edits remain available in Obsidian’s local preview.

Twenty Twenty-Five 1.5 renders its stock article area while omitting its
bundled header and footer patterns, featured image, byline, terms, adjacent
post links, comments and more-posts query. The preview displays images and
captions from the reviewed Markdown draft. Other patterns still trigger the
built-in preview.

The classic `Wh0-0_theme` 0.2.0 profile checks the default single-post
template and reference stylesheet hashes. Its bundled article layout covers
the title, body and captions with system light/dark colors. Site navigation,
date and category metadata, excerpt, interactive directory and comments are
outside this article area. Custom single-post templates and other classic
themes show the built-in preview with a reason.

### Custom single-post template

Try this on a test site with Twenty Twenty-Five active. Use an account that
can edit templates. In **Appearance → Editor → Templates**, open **Single
Posts** for editing. In the top-right **Options** menu, choose **Code editor**.
Replace the template markup with this example. Save and confirm the changes.
This edits the shared Single Posts template for posts that use it.

```html
<!-- wp:group {"tagName":"main","style":{"color":{"background":"#e0f2ee","text":"#153b34"},"spacing":{"padding":{"top":"24px","right":"32px","bottom":"24px","left":"32px"}}},"layout":{"type":"constrained"}} -->
<main class="wp-block-group has-text-color has-background" style="color:#153b34;background-color:#e0f2ee;padding-top:24px;padding-right:32px;padding-bottom:24px;padding-left:32px">
<!-- wp:paragraph -->
<p>FIELD NOTES</p>
<!-- /wp:paragraph -->

<!-- wp:post-title {"level":1} /-->

<!-- wp:post-content {"layout":{"type":"constrained"}} /-->
</main>
<!-- /wp:group -->
```

Request the active theme preview again for the same saved draft. The article
shows **FIELD NOTES** above its title in a pale green container. The Post
Content block displays standalone images and their available attachment
captions. For further changes, use the Group block's color and spacing
controls or **Styles** in the Site Editor. Save, then request the preview
again or use **Refresh site preview** in Obsidian. Previewing leaves the work
draft and public article content untouched. Saving the template itself
changes the site's layout.

If the preview falls back, read the reason shown. Check that the active
theme is a block theme and that WordPress selected the expected template.
A dedicated or assigned template can take precedence over Single Posts.
Keep one Post Title and one Post Content block, and remove unsupported
blocks such as Shortcode or Query Loop from the template being previewed.
Use the built-in preview when the site's layout needs unsupported blocks.
Obsidian's Vault CSS is configured separately for [local preview](../README.md#local-preview-css).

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
