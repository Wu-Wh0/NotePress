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
Core authentication errors retain core behavior, including invalid session nonces.

Later slices must implement the complete public/work snapshot and version schema,
explicit adoption, transaction/operation recovery, permissions and locked rechecks,
trusted-source rendering and expiring preview eligibility before enabling writes.
The first rendering candidate uses dollar-delimited math with code isolation,
escaped dollars and currency text preserved; the common syntax and resource
budgets require cross-end verification before capability advertisement.
No renderer or parser dependency is included in this read-only package.
