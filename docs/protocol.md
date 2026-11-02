# NotePress paired protocol: first read-only candidate

This slice exposes `notepress/v1` through WordPress core REST. It is not the full
paired protocol. Discovery returns `1-readonly-candidate` and `paired-read-only`;
clients must require the capabilities for every intended operation and must never
fall back to legacy body writes when paired features are unavailable.

Authentication uses core cookie sessions with a REST nonce, or core application
passwords over HTTPS. The plugin neither implements authentication nor relaxes
core transport requirements. Anonymous requests return 401; authenticated users
without `edit_posts` return 403. Each article additionally requires current
ownership and `edit_post`. Contributors are not granted published-post rights.
Only ordinary `post` objects in `draft` or `publish` without a password are in scope.

| GET route | Response |
| --- | --- |
| `/capabilities` | Actor ID, site binding, candidate protocol/plugin versions and explicit feature flags; all write/preview/import/trusted-Markdown features are false |
| `/posts?page=1&per_page=20` | Only the current user's editable article metadata, stable ID ascending order, pagination and totals; page >= 1 and per_page 1–100 |
| `/posts/{id}` | Site/actor, stored native `public` data and explicit unavailable work/source/version fields; other owners return 403, unsupported/missing objects 404 |

Site identity is `np-home-sha256:` plus SHA-256 of the exact core `home_url('/')`.
It is a URL binding, not a secret or installation UUID. A URL change changes it;
a clone at the same URL shares it. Clients must not use it alone to prove identity.

Single reads return stored title, excerpt and HTML without rendering filters or
shortcode execution. Stored HTML is not a sanitized preview: consumers must render
it only in a safe isolated viewer or as text. No trusted Markdown is inferred from
HTML, `post_content_filtered`, private meta or another plugin's store.
`markdown=null` plus `markdown_status=missing-trusted-source` explicitly means that
this slice supplies no trusted source. `work=null` plus `work_status=unavailable`
does not assert that another system has no work draft. `mode=unmanaged-read-only`
means NotePress has not adopted the object; `management=unavailable` makes no
claim about other plugins' ownership.

Fingerprint/content/render versions, public fingerprint, revision/public base
and preview receipt are null/unavailable. No partial hash is presented as a full
fingerprint. There are no create, save, adopt, import, preview, publish or media
routes. Installation does not claim articles, save secrets or modify their data.
Activation creates an empty InnoDB operations table for the internal service.
Core authentication errors retain core behavior, including invalid session nonces.

Later slices must implement the complete public/work snapshot and version schema,
explicit adoption, transaction/operation recovery, permissions and locked rechecks,
trusted-source rendering and expiring preview eligibility before enabling writes.
The first rendering candidate uses dollar-delimited math with code isolation,
escaped dollars and currency text preserved; the common syntax and resource
budgets require cross-end verification before capability advertisement.
No renderer or parser dependency is included in this read-only package.

## Internal text storage development slice

`storage.php` provides internal PHP functions, not REST endpoints:
`NotePress\Storage\read_work(site, post)`, `save_work(request)` and
`read_operation(site, post, operation_id)`. All advertised write/work features
remain false and the REST reader continues to report work as unavailable.
This is private text custody, not article adoption or trusted rendering.

Activation creates `{prefix}notepress_operations` with unique `(actor_id,
operation_id)`. It does not scan, adopt or change articles. The private
`notepress_work` CPT has no public query, REST, editor UI or export. Neither
deactivation nor uninstall removes the table, work text or existing content.
DDL runs separately from business transactions; unsupported engines or an
already active transaction/autocommit-off context refuse a save.
Business saves require a single-site native `wpdb` configuration (no database
drop-in), use a separate core connection with reconnection/retry disabled, and
always restore the caller's connection. A lost transaction cannot turn a retried
business statement into an automatic commit. Connection errors expose no database
credentials or server details.

A save request contains exactly `action=save-internal-work`, current integer
`actor`, URL-bound `site`, integer `post`, ASCII `operation_id` (1–64 characters,
letters/digits/period/underscore/colon/hyphen), `expected_revision`, `base` and
`snapshot`. The complete snapshot has string `markdown/title/excerpt` and
explicit empty `media/terms` arrays; nonempty reference metadata is unsupported,
not discarded. The three strings together are limited to 256 KiB of input bytes,
must be UTF-8 without NUL and are normalized only from CRLF/CR to LF.
They are opaque private text: math, images, links and HTML are not parsed,
validated for publishing or treated as trusted output.

The baseline domain `np-internal-row-v1:sha256:` hashes the sorted raw native post
row and site binding. It excludes term/media/meta state and is not `np-public-v1`,
a complete fingerprint or protection against native writers. Both the supplied
base and original work base must match the locked current row; a stale work draft
cannot silently acquire a newer base. Only the current owner's editable ordinary
draft/published unprotected post is accepted. No managed owner or public Markdown
is written.

The transaction locks the operation record, then the parent post, rechecks
bindings, permissions and versions, and accepts zero or one work object.
Snapshot meta is slashed for core storage and exactly read back before commit.
Operation records contain request digests and result IDs/revision/base/content
hash only, without source text. Same-operation replay returns the original
result, even after a later work revision; changed payloads are conflicts.
Lookup and replay still require the current actor/site/post ownership and rights.
Affected caches are invalidated after commit/rollback, including an inserted work
ID recovered from the transaction if a core hook throws before returning it.
Cleanup errors are recorded and cannot mask a pending outcome. Hooks and other external
effects cannot be rolled back by SQL. COMMIT errors or failed post-commit readback
return `notepress_internal_pending`; lookup the original operation and do not
create a replacement. A missing lookup alone is not proof of a safe retry.

The standalone integration script `wordpress/tests/storage.php` requires CLI,
`NOTEPRESS_TEST_ONLY=1`, explicit `WP_ROOT`, the `notepress_test` database and a
loopback home URL. It creates and retains its own TESTONLY accounts/posts/table;
it must never run against an author site or vault.
