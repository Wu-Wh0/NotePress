# NotePress paired protocol: controlled development candidate

This slice exposes `notepress/v1` through WordPress core REST. It is not the full
paired product. Discovery returns `1-controlled-candidate` and `paired-controlled`;
clients must require the capabilities for every intended operation and must never
fall back to legacy body writes when paired features are unavailable.

## Reading this reference

The [architecture](architecture.md) maps actual modules and data ownership.
This reference records implemented interfaces and their limits; headings that
explicitly say “not implemented” are retained design investigations, collapsed
below for historical context. They are not extra acceptance gates or a roadmap.
Development commands and verification choices belong in
[CONTRIBUTING](../CONTRIBUTING.md).

Authentication uses core cookie sessions with a REST nonce, or core application
passwords over HTTPS. The plugin neither implements authentication nor relaxes
core transport requirements. Anonymous requests return 401; authenticated users
without `edit_posts` return 403. Each article additionally requires current
ownership and underlying core `edit_post` capabilities. Contributors are not granted published-post rights.
Only ordinary `post` objects in `draft` or `publish` without a password are in scope
for content access. The metadata-only original-operation control below deliberately
does not require current access to the article.

## Original existing-post operation control

Discovery requires `features.operation_end=true`, `features.operation_status=true`,
`versions.operation_end_request=np-operation-end-request-v1` and
`versions.operation_terminal=np-operation-terminal-v1`. Cold terminal recovery
independently reads core `users/me?context=edit`, requires a positive safe-integer
actor and primitive `edit_posts=true`, and verifies the configured HTTPS home,
site/actor binding, candidate protocol and these terminal feature/version slots.
It does not require `publish_posts`, `upload_files`, a renderer or unrelated write
features to confirm historical metadata. Its separate cached identity cannot
satisfy ordinary discovery: content/write methods retain the existing native
publish/upload capability checks and full paired service/renderer checks.
Identity changes across either probe are refused; there is no fallback.

`POST /notepress/v1/posts/{id}/operation-end` accepts exactly
`schema=np-operation-end-request-v1`, `site`, `actor`, `post`, `action`,
`operation_id`, `request_hash`. Identity fields keep their primitive JSON types:
actor/post are positive safe integers, operation/action/hash/site are strings.
The post must equal the exact URL ID; site/actor must equal the authenticated
binding. Hash is the original lowercase SHA-256, never a hash of the end request.
Actions are only `adopt-work`, `save-work`, `reconcile-work`, `release-work`,
`publish-work`. Creation and media retain their dedicated protocols.

`GET /notepress/v1/posts/{id}/operation-status` accepts only
`operation_id`, `request_hash`, `action` query fields, plus core `rest_route`.
It derives site/actor from the current authenticated identity and creates nothing.
Both routes enforce the existing direct core application-password or header-nonce
authentication and HTTPS/local boundary, exact original method/request/URL,
no method override, no form/file inputs, no GET body and private no-store responses.
POST requires JSON and permits only core `rest_route` in its query.

Both return exactly nine fields: `schema=np-operation-terminal-v1`, `site`,
`actor`, `post`, `action`, `operation_id`, `request_hash`, `outcome`, `result_schema`.
The server fully verifies the immutable historical result before projection:

| Action | Committed result_schema |
| --- | --- |
| adopt-work, save-work | np-work-result-v1 |
| reconcile-work | np-reconciliation-result-v1 |
| release-work | np-owner-result-v1 |
| publish-work | np-publication-result-v1 or np-qualified-publication-result-v1 |

`not-committed` accepts only `np-operation-refusal-v1`. No body, title, source,
native snapshot, digest, URL, attachment or new result hash is returned. This
proves only the original historical outcome, not a current pointer, read
eligibility, publication eligibility or common checkpoint.

Current core authentication and `edit_posts` remain required. Current article
visibility/ownership/status are not prerequisites for the original actor's
metadata, including after trash, deletion, transfer or password protection.
Other actors' namespaces and all existing content/full-result permissions remain
unchanged. Complete loss of editing capability still blocks this API.

POST uses the existing `(actor_id, operation_id)` unique row on a dedicated
nonreconnecting connection with READ COMMITTED and a three-second InnoDB lock
wait. Only a row actually inserted by this call can become a complete refusal
with `reason=author_ended_operation`, in that same transaction. A delayed writer
then observes the original refusal before effects. Matching complete results win
unchanged. Every preexisting noncomplete row remains unresolved, even without a
live lock, because media filesystem effects may exist. Wrong tuples, unsupported
schemas and damaged version/ticket history refuse without altering existing rows.
After locking the operation, POST locks fresh database permission authority and
compares it with the current user/role objects, explicitly checks `edit_posts`,
then repeats both checks before COMMIT. Cache or identity mismatch refuses;
it never refreshes authority and continues the old intent.

A successful POST requires exact readback after COMMIT using the original
connection. Lock timeout, lost connection, uncertain COMMIT, rollback/cleanup
failure, missing row, forbidden read or malformed response never prove
`not-committed`. After an uncertain POST, query only the original status; do not
automatically repeat ending, replay the original write or allocate another ID.
Client methods are `endOperation(request)` and
`getOperationStatus(post, operationId, originalHash, action)`; they validate all
nine fields and the action/schema/outcome pairing. A dispatched end with any
unverified response remains `indeterminate=true`.

This dependency does not change the dormant paired journal, acknowledge a local
slot, advance a checkpoint or enable host buttons. Host integration must explicitly
acknowledge terminal metadata, retain the previous checkpoint and require explicit
realignment when the full accepted content is unavailable.

Focused shared integration entry:
`NOTEPRESS_TEST_ONLY=1 WP_ROOT=<isolated-root> php wordpress/tests/paired-work.php operation-terminal`.
It follows the existing guarded synthetic fixture runner, requires newly created
actors (no `NOTEPRESS_HTTP_ACTOR`), retains fixtures, and uses actual child PHP
processes for row-lock competition. The end-first and original-writer-rollback
cases require the lock holder to observe the contender's actual original-key
INSERT in the database process list before releasing its lock; missing overlap
or observation failure fails outside the product's catch. Disconnect and rollback
faults independently record verified connection ownership, successful KILL and
arrival at the rollback fault branch, with setup failures checked outside the
product catch. It covers absence/fences, delayed writers,
complete results, persistent pending and incompatible collisions, damaged history,
object loss, permission drift/revocation, SQL/rollback/connection/COMMIT/readback
faults and three-second lock timeout recovery. It is an internal WordPress/database
test; authenticated HTTP and native host acceptance are separate.

The test's child collector drains stdout/stderr without blocking. Its monotonic
I/O deadline is 12 seconds from process creation, including READY; it is checked
while pumping I/O and cannot interrupt synchronous PHP or database calls.
Before the parent's actual original-operation INSERT, a test-only query hook
sets and reads back `SESSION innodb_lock_wait_timeout` on that exact dedicated
transaction connection, verifies its connection ID differs from the original
connection, and caps each InnoDB lock wait at three seconds or less than the
remaining I/O budget minus one second. Insufficient remaining budget refuses
the INSERT. No product writer or global database setting changes. The session
ends when the product closes its dedicated connection. This bounds that
database lock wait, not arbitrary synchronous PHP, network I/O or total runtime.
`parent_wait_proofs` records the actual connection, original INSERT attempt,
read-back limit and remaining budget; setup failures are checked outside the
product catch.

READY failure, I/O timeout and exceptions in the parent test reclaim only the
exact child resource created by that test in finally. Once control returns to
cleanup, it allows at most two seconds to confirm exit after termination;
`proc_close` is called only after exit is confirmed. `child_cleanup` records
PID, exit confirmation, closed pipes, termination and actual exit/close codes.
An unconfirmed exit fails the test. These I/O, lock-wait and cleanup limits are
separate guarantees, not a preemptive 12-second whole-process deadline.

Focused collector checks use the same isolated fixture runner:
`NOTEPRESS_TEST_ONLY=1 WP_ROOT=<isolated-root> NOTEPRESS_TERMINAL_CHILD_CHECK=all php wordpress/tests/paired-work.php operation-terminal`.
Select `success`, `ready-failure`, `hang`, `parent-exception` or `parent-lock-wait`
instead of `all` to run one case. These use a five-second I/O deadline plus the
same separate cleanup limit. `parent-lock-wait` leaves the child holding the
original operation row while the parent actually calls `save_work(..., true)`
on the same operation/hash. It requires a read-back one-second session limit,
database diagnostic code 1205 and a measured wait of 0.75–2.5 seconds before
finally reclaims the child. Timeout diagnostics are collected before another
statement can replace them. The original work must remain unchanged.
Negative cases require the exact expected failure, confirmed child exit,
closed pipes and process handle, absence of the uncommitted row, and successful
ending of that same key after reclamation. The `process_cases` output contains
each case's actual cleanup proof and `parent_wait_proofs` contains database
wait evidence; an expected failure without reclamation cannot pass. All
synthetic fixtures remain in the isolated database.

## Basic article reads

| GET route | Response |
| --- | --- |
| `/capabilities` | Actor ID, site binding, candidate versions and explicit flags; selected work writing, qualified publication and creation-only image upload are available; import and the basic reader's trusted Markdown remain unavailable |
| `/posts?page=1&per_page=20` | Only the current user's editable article metadata, stable ID ascending order, pagination and totals; page >= 1 and per_page 1–100 |
| `/posts/{id}` | Site/actor, stored native `public` data and explicit unavailable work/source/version fields; other owners return 403, unsupported/missing objects 404 |
| `/posts/{id}/changes?base=<fingerprint>` | Fresh accepted Snapshot and optional baseline comparison for one selected article; read-only observation, never write authorization |

Site identity is `np-home-sha256:` plus SHA-256 of the exact core `home_url('/')`.
It is a URL binding, not a secret or installation UUID. A URL change changes it;
a clone at the same URL shares it. Clients must not use it alone to prove identity.

Single reads return stored title, excerpt and HTML without rendering filters or
shortcode execution. Stored HTML is not a sanitized preview: consumers must render
it only in a safe isolated viewer or as text. No trusted Markdown is inferred from
HTML, `post_content_filtered`, private meta or another plugin's store.
`markdown=null` plus `markdown_status=missing-trusted-source` explicitly means that
this slice supplies no trusted source. `work=null` plus `work_status=unavailable`
does not assert that another system has no work draft. `mode=paired-read-only`
describes this API's access mode, not the article's adoption status;
`management=unavailable` makes no claim about NotePress or other plugins' ownership.
The paired reader can read the current author's managed articles using the
underlying core edit capabilities, even when native editing is blocked.

The basic article reader's fingerprint/content/render versions, public fingerprint,
revision/public base and preview receipt remain null/unavailable. The separate
change checker below exposes the existing accepted Snapshot, not a partial hash.
These basic read routes do not save, adopt, import, preview or publish; the
controlled work and qualified-publication routes are specified below.
Creation and selected-image upload use the separately guarded operations below;
there is no import route. Installation does not claim
articles or modify their content. Activation creates empty private tables and
initializes or rotates the private preview signing key.
Core authentication errors retain core behavior, including invalid session nonces.

The complete-work service, transaction/recovery, permission authority, source
correspondence and preview eligibility below are reused by the controlled routes.
Author editing/publishing UI, lifecycle and paired integration remain separate.
The first rendering candidate uses dollar-delimited math with code isolation,
escaped dollars and currency text preserved; the common syntax and resource
budgets require cross-end verification before capability advertisement.
The package includes an internal authoritative renderer. Discovery reports its
`internal_renderer.available/missing` status separately; this does not enable
external feature flags or populate public render versions.

## Read-only selected-post change check

Discovery advertises `features.check_post_changes=true`,
`versions.change_check=np-change-check-v1` and
`versions.change_check_fingerprint=np-public-v1`. These version keys apply only
to this route; the basic reader's versions and unavailable fields do not change.
This change-check route grants no work or publication authority; other route
capabilities must be negotiated independently.

`GET /notepress/v1/posts/{id}/changes` reuses the paired reader's authentication,
current author and underlying core edit capabilities, including its narrowly
scoped managed-article read path. It does not relax native write permissions.
Only one explicitly selected own ordinary draft/published post without a password
is accepted. The existing Snapshot collector rejects unsupported source/owner,
dynamic content, external media and budget failures rather than returning a
partial comparison.

The optional `base` is the complete `np-public-v1:sha256:` fingerprint with exactly
64 lowercase hexadecimal digits. Explicit empty/null, arrays, partial hashes,
other versions, uppercase hashes and trailing bytes return
`notepress_invalid_base` with HTTP 400; they are not treated as an absent baseline.
The same 401/403/404 permission and object errors as the paired reader apply.
Snapshot failures retain their existing errors and return no comparison payload.

A success contains `schema=np-change-check-v1`, current `site`/`actor`/`post`
binding, `mode=paired-read-only`, `current` with the unmodified
`{schema, snapshot, fingerprint}` Snapshot result, `comparison`, and
`write_authorized=false`. Comparison is `baseline-required` when `base` is
absent, `matches` for exact current fingerprint equality, or `changed` otherwise.
The fingerprint includes the site and article identity; a baseline from another
object is not an interchangeable content hash. Stored HTML remains untrusted
display content and must use an isolated viewer or text.

This route neither persists/rebases a baseline nor creates an operation result,
work draft, source mapping or preview receipt. A match describes the observed
accepted state only: it does not prove uninterrupted history, successful handoff,
current ownership eligibility for a writer, or an atomic compare-and-swap.
State can change after collection. Revision IDs and modified timestamps are not
used as substitutes for the complete snapshot.

For local import, the desktop client uses the same selected article reads and
requires an active work version whose base matches the observed native state.
The client verifies the complete work content digest before exposing title and
Markdown to the import dialog. Confirmation reads both routes again and compares
the validated work version and fingerprints with those shown in the dialog.
Changing the version or the local original refreshes the comparison. These reads
do not reserve a WordPress version while the desktop saves its local note.

During confirmed import, the attachment candidates are the intersection of
parsed `notepress-media:<ID>` image occurrences in the chosen body and that
work version's complete-content media list. The client checks each selected
ID through core `GET /wp/v2/media/{id}` and matches the author, MIME and source
URL against the article manifest. It retrieves image bytes from the matching
same-origin HTTPS uploads URL without application credentials or redirects.
Download and storage are bounded. Only bytes with the recorded SHA-256 and
matching response MIME can replace an original reference. Code, unrelated
attachments and unrecognized or unavailable image references are preserved.
If downloads succeed, confirmation refreshes the article before changing local
files. The local association retains the site and post identity plus the
attachment-ID-to-filename mapping for comparison and later handback.
The associated-note desktop flow reuses the verified site, author and post
ID for handback, preview, publication and result recovery. It compares the
local body and active work version against the latest checkpoint or the
initial import. With changes on both sides, neither handback nor publication
is offered. The handback request retains the current title, excerpt and term
IDs, restoring canonical image IDs only from the current work manifest and
verified imported image files. It uses server preparation before reserving an
original operation. Publication requires a separate confirmation against the
displayed version and a fresh original preview receipt. The desktop verifies
the original result and current version before storing a new checkpoint and
acknowledging the journal. A committed result with diverged current state
retains the journal for further resolution.

The ordinary plugin can be enabled or disabled normally. Deactivation/uninstall
preserves article/source/work/revision/media data and does not leave persistent
MU protection executing. While disabled, native WordPress editing may continue;
the paired client must refuse unavailable features rather than fall back to
legacy writes. Returning to a selected article requires fresh comparison against
retained baselines, preserving old work and requiring explicit reconciliation
when public state changed. Old Markdown must not be presented as current source
merely because it remains stored after native HTML changes. Existing uncertain
operations must be resolved, not recreated after reactivation.

Core revisions may help explain changes, but can be disabled/trimmed and do not
cover every protected field or media byte. A missing revision or unchanged
timestamp does not establish unchanged state. In-flight operations during
activation/deactivation and read/write races remain separate implementation
gates. This endpoint does not complete lifecycle recovery or enable writers.
`wordpress/tests/changes.php` exercises real registered REST dispatch in the
isolated CLI test site; it is not HTTP authentication or UI acceptance.

## Accepted consistency contract

The confirmed product contract preserves every NotePress-accepted complete
work/source version and exact operation result, and detects divergent native
state for explicit reconciliation. Ordinary enable/disable remains supported.
A native request that never loaded NotePress may commit after reactivation;
its late commit is a new native change, not proof that an earlier NotePress
operation rolled back. The product does not promise to exclude every such
late public overwrite or require persistent MU code, host-wide draining or
additional author runtimes to do so.

On the next selected-article check, compare the complete current native state
with the retained accepted base and publication association. A mismatch revokes
current source correspondence and old preview/publication eligibility, while
preserving their historical versions and operation identities. Show the
divergence for explicit alignment. Do not automatically merge, rebase, replay,
replace an operation or overwrite native content from the retained Markdown.
A committed publication result remains historical evidence, not a statement
that current public state still matches it.

NotePress-controlled writes must still serialize their own competing changes
and enforce current identity/permissions, site/article/owner/epoch,
revision/base, exact request binding and duplicate prevention. Preserve complete
accepted versions and the exact result atomically within the supported database
boundary, classify uncertain commits without blind retry, and accurately read
back before reporting success. Native/resource observations and source/preview
qualification must be freshly checked; repeated reads or a native digest are
not a universal CAS guarantee.

Active plugin guards remain required for their supported native entry points.
They do not establish that a request which skipped the plugin participated in
NotePress locking. File, core-hook and external effects retain their explicit
limits. Shared resource/index maintenance still needs matching implementation
and verification; it cannot infer unused media from incomplete history.

This decision defines the implementation target, not a passed writer or
lifecycle test. Work/adopt/preview/publish capabilities remain closed until
their implementations and acceptance pass. The separate existing-blog
dual-store migration still requires unique responsibility, preserved protection
and a verified cutover; this contract does not relax that migration boundary.

## Desktop selected-article read-only candidate

The desktop's independent article reader negotiates `edit_posts`, `list_posts`,
`check_post_changes`, `work_read`, and the existing change-check and work-state
versions. It does not require publish/upload permissions or renderer availability.
This negotiation neither replaces the operation client's stricter discovery nor
shares its identity cache. HTTPS, application-password authentication, response
budgets and cancellation use the existing transport.

Opening the native article selector reads the first metadata page (20 items).
Navigation between pages remains manual, including filtered empty pages.
Selecting an exact row from the current page probes the identity, then reads
that post's changes without a base and its work. The check does not request
the basic post body, preview, arbitrary media or other articles. A new row
selection supersedes any still-running check. The current-note command
checks an existing association or offers selection when no association
exists. Temporary selection is not persisted, and legacy path/hash records
do not become paired associations.

The reader verifies both complete snapshot digests with the existing canonical
encoding. Public and native fingerprints remain different domains. It projects
only the documented native-state fields from the public snapshot and requires
exact agreement with work.current. Public owner state/epoch must also agree
with work authority; retained work identity, revision, native base and content
digest are checked independently. A visible mismatch refuses the combined
observation with no automatic third read. These checks do not make the two GETs
atomic, exclude ABA or prove that the state remains unchanged afterward.
Media alt metadata retains its exact `{exists, value}` representation in every
snapshot: absence is `false/null`, while a present value is a string, including
the empty string. These states remain distinct in the complete fingerprint.

The article reader has no local common baseline. Import establishes a
baseline through a separate, confirmed note association. The current-note
check compares that baseline, the note and the current work. A verified
handback can load the preview for the newly saved revision. Adopting text,
handback and publication require the author's separate confirmation.

The owner is the fixed workspace main Window. Modal, page/row, settings,
identity, note/leaf and lifetime changes invalidate old results. The reader has
its own abort/revision state, no journal/directory dependency and no write
methods. It neither requires an empty operation slot nor changes ordinary
operation recovery. Closing, reopening and unloading suppress late results.
Core authentication can update usage metadata during these reads.

<details>
<summary>Design reference only: unimplemented external reconciliation workflow</summary>

The following section retains the investigated workflow boundary. It does not
describe an available desktop import or local common-baseline implementation.

## Selected-article reconciliation contract (external workflow not implemented)

The change check above is an observation, not a reconciliation service. This
section defines the external workflow boundary; the internal operation below
implements only explicit server-side work alignment. It adds no route or
local checkpoint. Work/import/trusted-source/preview
and all writer features remain unavailable until their own gates pass.

Reconciliation operates on one explicitly selected article and its actual
referenced media. Keep the current native public snapshot, retained public
baseline, private work revision/base/content and local confirmed checkpoint
separate. A missing work draft is not empty content; an unavailable work reader
is not proof that no draft exists. The internal storage's
`np-internal-row-v1` baseline and the legacy client's journal hashes are not
`np-public-v1` or a paired content/checkpoint version.

Before presenting an actionable comparison, verify the configured HTTPS origin,
site, current actor, article ID, current object permissions and supported
versions. A home-URL binding alone cannot distinguish a restored or cloned site.
An association established elsewhere, an operation result or a matching title
does not authorize silently rebinding a local note. Missing/deleted objects,
changed ownership, missing media, unsupported state or permission errors stop
the selected operation; retain existing local/work/journal data and do not
create another article or fetch arbitrary third-party resources.

### Source correspondence

Retaining Markdown does not establish that it describes current public HTML.
A future trusted public source must have a service-established publication
association to this site/article, its complete validated content and media,
and the content/render versions and accepted public state from that operation.
Reading an arbitrary meta value, successful re-rendering alone, a timestamp,
revision ID, matching body text or an owner marker cannot establish that
association. A future source schema must avoid self-referential fingerprints;
this contract does not extend the current Snapshot schema or its accepted
inputs. In particular, the current collector still refuses
`_notepress_public_source`.

The following representation is a writer prerequisite. The internal native-state
observation below implements only its read-only native component; paired
persistence and source qualification are described by the internal services below.
External reconciliation and writer routes remain unavailable:

| Object | Required meaning |
| --- | --- |
| Immutable complete content | The exact canonical `np-content-v2` manifest and digest, retained with its site/article binding and durable identity. Updating a work pointer cannot replace this historical value. A digest by itself does not preserve the source. |
| Current native state | A separate `np-native-state-v1` domain for the supported native post fields, current category/tag relationships and term state, and verified media state, bound to site/article. Its canonical bytes exclude NotePress owner/source/work/control records; owner and persistent epoch are checked separately. |
| Private work | An explicitly versioned revision pointing to immutable complete content and the native public base accepted for that revision, with site/article/owner/epoch binding. Current work and its public base are separate values; saving work never advances the public source association. |
| Public source association | A service publication result linking immutable complete content to the native state actually accepted by that publication, under the same site/article/actor/epoch and exact original operation/request binding. It is not inferred from the latest work pointer. |

The native-state domain must retain all currently supported native post,
taxonomy and media details collected by Snapshot, rather than reducing a base
to body HTML or modification time. It is a new domain because the current
`np-public-v1` envelope also represents NotePress owner/source state. Do not
remove fields while retaining that old version name. The native-state digest
must not contain its own public source association or any digest derived from
that association. Recording the association must not change the bytes it
asserts; a response can carry native state and source qualification separately.

The publication association must record its schema, site/article/actor,
persistent writer epoch, exact operation ID and versioned request digest,
immutable content identity/digest, render version and accepted native-state
digest. Supported versions and bindings must agree with the immutable content
and the committed publication result. Work-save results, pending/unknown
operations, missing or duplicate records, arbitrary meta and unsupported
versions cannot qualify it. A caller-supplied record or valid-looking hash
does not establish service provenance.

The future writer must atomically preserve the complete content, appropriate
work/public pointers, owner/epoch and exact operation result within its verified
database boundary; media/index and lifecycle gates still apply. Qualification
requires fresh current native/resource and owner/epoch checks as well as that
historical proof. Historical publication success alone is not current
qualification, a CAS guarantee or permission to reuse an old preview.
Unknown commit outcomes retain their original operation identity for exact
recovery; they do not authorize a new association or replacement operation.

The current internal text-only work stores only its latest snapshot and has
empty media/terms; its historical operation result retains a hash, not that
complete snapshot. Neither is this immutable paired representation. Preserve
legacy rows and their request/result bytes; unsupported or incomplete history
requires explicit alignment, not relabeling, default empty fields or automatic
backfill. First alignment may establish an explicitly confirmed private work
base, but cannot manufacture a publication event or current public source.
This correspondence contract does not itself implement migration or external
source/writer routes. The internal same-post publication implementation below
establishes its own operation-backed association.

When the recorded public state no longer matches the current accepted snapshot,
preserve the source and work as historical material, but do not label them the
current public source or silently advance their bases. Unsupported or missing
association/version data requires explicit source alignment. No automatic HTML
reverse conversion or adoption of another store is permitted. First alignment
must show the selected source and current public differences for confirmation;
it must not change the public article as a side effect. How that alignment is
persisted remains part of the gated writer implementation.

### Comparison and confirmation

Only classify the following states when both sides have complete, supported
content and a valid common checkpoint. Compare local representation and remote
content in their respective versioned domains, including title, excerpt,
terms and verified media mappings; raw Markdown equality alone is insufficient.
Published content and effective private work remain separately identified.

| Observed state | Permitted next step after the corresponding feature exists |
| --- | --- |
| Neither side changed | Show aligned; no repeated save or publication |
| Only local changed | Offer explicit save against the freshly observed work revision and public base |
| Only remote changed | Show differences; explicit confirmation may update the original note |
| Both changed and complete effective content is equal | Verify the conversion/media mapping and confirm checkpoint alignment; no new draft or publication |
| Both changed and content differs | Preserve the original note and remote work; offer an explicit comparison copy for manual merge |
| Common checkpoint, trusted source or supported mapping is missing; work is based on older public state | Require explicit alignment/conflict resolution; no inferred unchanged state or automatic rebase |

Confirmation binds the selected site/actor/article/note, exact local editor and
disk state, current public fingerprint, work revision/base, source/content
versions and media mapping. Before local writeback, recheck remote state and
all relevant local buffers, including unsaved/multiple-window edits. A change
cancels that intent and requires a new comparison. Preserve frontmatter,
path and association; do not rename from a remote title. Establish scoped
recovery material before writing and read back before advancing a checkpoint.
User-facing alignment is not a publication receipt or a writer lock. These
checks do not establish atomicity between a remote observation and a local
write, or between a read and a later server write.

### Uncertain operations and returning sessions

Resolve a pending operation before an action that would reuse its intent,
change its association or assume its result. Read-only inspection may continue.
Retain the original journal and operation identity, request digest,
site/actor/article binding and observed results; do not mint a replacement
operation merely because the plugin was disabled, upgraded or re-enabled.
The read-only complete-work recovery API below exposes only validated
`np-work-result-v1` operations. Historical text-only storage remains internal.

Recovery must check an operation result against its original request
and exact objects. A committed result proves that historical operation, not
that the article is still unchanged: independently read current state and
compare it with the committed result before offering further actions.
A missing result, 404, permission/transport failure or absent discovery
capability does not prove rollback or safe replay. A result mismatch remains
unresolved; neither a matching title/body nor a new article search resolves it.
If the recorded exact object can be inspected, retain the findings for explicit
resolution without manufacturing an idempotency guarantee.

Fresh reads and confirmations are required on returning to an operation;
activation hooks, old previews and management markers cannot renew an intent.
Normal enable/disable and retained data do not guarantee that earlier native
or plugin requests have drained. Implement the accepted consistency contract
above for late native changes, and verify controlled-write serialization and
complete media/owner maintenance before enabling external save, adoption,
preview qualification or publication.

</details>

## Exact complete-work operation recovery

`GET /notepress/v1/posts/{id}/operations/{operation_id}?request_hash={hash}`
returns the exact stored `np-work-result-v1`, `np-owner-result-v1`,
`np-publication-result-v1` or `np-reconciliation-result-v1`, after the internal PairedWork
reader validates its original request hash, site/actor/post/operation binding,
complete result schema and immutable version. It does not return the content
manifest, source, preview receipt or current work state. Discovery advertises
`features.operation_read=true` and
`versions.operation_result=np-work-result-v1` and the separately declared
`versions.owner_operation_result=np-owner-result-v1`; this observation does not
renew any current work or publication intent.

The query must contain the original 64 lowercase hexadecimal SHA256
`request_hash`, calculated from the canonical `np-work-request-v1` as described
in complete-work persistence. Missing, empty, array, uppercase or trailing-byte
hashes return `400 notepress_invalid_request_hash`. This is the operation request
digest, not a content digest, revision, native fingerprint or authentication
secret. The selected post and operation come from route parameters, independently
of same-named query or body values.
Decimal post IDs outside PHP's supported integer range return
`400 notepress_invalid_post` rather than truncating to another identity.
Authentication uses the existing core
session/nonce or application-password mechanisms; the service freshly checks
the current author's original object permissions.

The successful response is the original historical result, even after later
accepted work or native changes. It neither rewinds the current pointer nor
claims present public/source alignment. Independently inspect current state
before offering another action. A request/binding/schema/version mismatch
refuses recovery. Missing or incomplete operations return the existing
`503 notepress_internal_pending`; this means unresolved, not rolled back or safe
to recreate. Legacy text-only results return
`409 notepress_internal_operation_schema_unsupported`, with no fallback reader.
Permission failure, missing post, absent capability or transport failure also
leaves the original journal unresolved. This GET performs no target writes,
creates no operation and cannot replay, rebase or renew an intent.

## Internal native-state observation

`NotePress\Snapshot\read_native_state(site, post_id)` reuses the existing
permission-checked, twice-collected public Snapshot. It propagates that reader's
typed failures, including unsupported retained source/owner records and unstable
native/resources. No permissions, source support or current-state guarantees are
expanded by dropping control fields from the new digest.

Success returns `schema=np-native-state-v1`, `snapshot`, `fingerprint` and
`write_authorized=false`. The canonical snapshot has
`domain=notepress-native-state`, `schema=np-native-state-v1`, the observed
`content_rules`, site/article binding and all supported `native`, `terms` and
`media` values. It excludes the old owner's control envelope and source
placeholder. The fingerprint is `np-native-state-v1:sha256:` over those exact
canonical bytes. Existing `np-public-v1` bytes and behavior are unchanged.

This is only an internal observation for the planned source/work bases.
Owner/epoch changes remain separate qualification checks; a native fingerprint
cannot authorize a writer, establish source provenance or renew a preview.
There is no new endpoint, persistent record or discovery version. The full
public reader still checks supported owner/source state, so this is not a
bypass for an invalid control record. No source association is implemented.

`wordpress/tests/native-state.php` is the focused real-core integration entry.
Actual writer freshness/atomicity, lifecycle, HTTP/HTTPS and paired UI remain
separate gates; repeated collection is not CAS.

## Internal authoritative rendering candidate

`NotePress\Render\render(markdown)` returns LF-normalized Markdown, filtered HTML,
formula and validated media manifests, source/HTML SHA-256 values,
`render_version=np-render-v1` and a `np-content-v1` digest, or a `WP_Error`.
The existing canonical encoder binds the exact input, output, manifests and
version. This is not a public fingerprint, preview receipt, authorization,
saved revision or publish result. Failures return no reusable success payload.
Recognized invalid formulas report their one-based formula position.

The ZIP bundles CommonMark 2.10.3, its locked runtime dependencies and WikiTexVC
at `d3b5cf816368cb435a6fe3b1c7f899a87bf45c2f`. `wordpress/composer.lock`
records Composer versions; `wordpress/dependencies.lock.json` fixes the complete
bundled inventory and hashes. Building verifies both locks and includes upstream
licenses and notices. Authors install only the ZIP. PHP needs `intl`, `dom` and
`mbstring`; discovery reports missing extensions without attempting a render.
Already loaded foreign classes in the bundled parser namespaces cause an explicit
dependency conflict instead of accepting another plugin's library version.
This does not claim compatibility with arbitrary third-party Composer plugins.

CommonMark core and tables are enabled; raw HTML is escaped. Inline `$…$` math
stays on one line with non-whitespace edges and no digit after the closer.
Display delimiters are standalone `$$` lines with at most three leading spaces
and optional trailing horizontal whitespace. Code spans, fenced and indented
code are excluded; CommonMark escapes, currency and unmatched dollars remain
literal. The initial command subset is `\frac`, `\sum`,
`\begin{bmatrix}`/`\end{bmatrix}`, scripts, symbols and explicit character/spacing
escapes. Other commands/environments, parser warnings and malformed formulas
are refused. This is not full MathJax, KaTeX or Gutenberg compatibility.
The shared fixtures in `wordpress/tests/fixtures/render-math.json` run against
both PHP and the existing Obsidian renderer, including adjacent formulas and
link-label boundaries. This does not make the old client a paired client.
Dynamic query blocks/inline expressions and registered WordPress shortcodes
are refused rather than executed. Tables have a 10,000-cell document budget;
extra body cells or a budget overflow refuse the result rather than losing rows.

MathML uses a strict element list and enumerated attribute values, a fixed
namespace, no foreign namespace declarations, active attributes, declarations,
entities or comments. Generated HTML5 math omits redundant `xmlns`.
Native `wp_kses_post` must preserve all generated HTML bytes; loss refuses
the result without changing the site's KSES allowlist.

Images accept only `notepress-media:<attachment-ID>` destinations. The existing
snapshot collector checks permissions, metadata, local image bytes and budgets,
then resolves the source URL. Other destinations and note embeds are refused.
Links allow HTTP(S), mailto and fragments without credentials or control
characters. Rendering does not download resources, scan a Vault, upload media
or update an article.

Input is valid UTF-8 without NUL, at most 256 KiB, normalized only to LF.
Recognized math allows 64 formulas, 2 KiB per formula and 32 KiB total.
Markdown nesting is bounded during parsing and the AST is checked to depth 32.
Official AST parser extensions collect formula budgets before TeX conversion;
TeX brace depth is checked before WikiTexVC. TeX/MathML trees are bounded before
serialization; MathML allows 64 KiB, 512 elements and depth 32 including root.
HTML is limited to 1 MiB. A five-second elapsed budget is checked between
conversion stages and before success; it does not preempt a library call or
provide a general CPU/memory guarantee. Host PHP limits remain separate.

`wordpress/tests/render.php` is the real-core integration entry. It requires
the isolated loopback `notepress_test` database and an explicit synthetic
ordinary author, and retains its new synthetic media fixture. HTTP
authentication, installation, browser/Obsidian UI, publication, cold recovery
and migration remain separate verification layers.

## Internal complete-content preparation

`NotePress\Content\prepare(site, post_id, value)` validates one selected current
author's editable ordinary draft/published post without a password. It is an
internal read-only PHP service, not an endpoint, stored work revision, preview
qualification or publication. All external feature flags remain unchanged.

The explicit input has exactly `markdown`, `title`, `excerpt` and `terms`.
Missing fields are invalid rather than defaulted to destructive empty values.
`terms` has exactly `category` and `post_tag`, each a list of unique positive
integer term IDs; empty lists mean an explicit empty selection. At most 128
terms are accepted in total. Current taxonomy and individual assignment
permissions are required. Wrong-taxonomy, missing or ambiguous terms refuse.
The collector binds term ID/taxonomy ID, name, slug, description, parent and
the selected article's existing relationship order (zero for new relationships),
sorted by taxonomy and term-taxonomy ID. It does not assign or create terms.

Text reuses the storage validator's combined 256 KiB input budget and UTF-8,
NUL and LF-only normalization. Markdown uses the existing authoritative renderer;
media are derived from canonical Markdown references and validated by that
renderer, not accepted from a client-provided HTML or media manifest.
No media files are uploaded, downloaded or changed.

Success returns `schema=np-prepared-content-v1`, current site/actor/post binding,
`write_authorized=false`, a complete `content` manifest and `content_digest`.
The manifest contains `domain=notepress-complete-content`, `schema=np-content-v2`,
normalized Markdown/title/excerpt, resolved terms, rendered HTML,
`render_version`, formula manifest and verified media manifest. Its canonical
bytes use the existing Snapshot encoder and are limited to 2 MiB.
`np-content-v2:sha256:` hashes those exact bytes.

The renderer's existing `np-content-v1` digest remains a render-manifest digest.
It omits title/excerpt/terms and cannot stand in for this complete content domain.
Neither digest is a public fingerprint, operation digest or local checkpoint.
Basic reader versions remain unavailable; no persisted legacy work or hash
is silently relabeled as this new schema.

Preparation does not read arbitrary stored Markdown as trusted source, establish
a service publication association, advance a base or grant writer authority.
Inputs can change after observation; a future writer must repeat authorization
and complete resource/version checks within its verified write boundary.
Rendering and preparation success do not close lifecycle in-flight races or CAS.
Unsupported input and render/resource failures return no reusable success.
`wordpress/tests/content.php` is the focused real-core integration entry;
HTTP/HTTPS, source correspondence, lifecycle and paired UI remain separate gates.

## Internal complete-work persistence candidate

The installed candidate contains the `PairedWork` service used by the controlled
HTTP routes below. `adopt-work` is an explicit
initial or explicit re-adoption intent; `save-work` requires active complete work
and its current epoch and revision. `release-work` explicitly releases active
ownership; `reconcile-work` explicitly accepts a changed native base for selected
complete work, as described below. None of these actions changes native public fields or creates public Markdown
provenance. Installation creates empty private tables, without adopting posts.

The `np-work-request-v1` object has exactly `schema`, `action`, `site`, `actor`,
`post`, `operation_id`, `expected_epoch`, `expected_revision`,
`expected_content_digest`, `base` and `content`.
`base` uses `np-native-state-v1`; `content` has the complete preparation input
`markdown/title/excerpt/terms`, except that `release-work` and `publish-work`
require `content=null`.
Integers are PHP integers in this internal call.
`expected_content_digest` pins the previously prepared `np-content-v2` manifest,
including work-only media/term state, and must match the fresh locked preparation
for adoption/saving/reconciliation, or the retained immutable work digest for release/publication.
The original request digest is SHA-256 of the existing canonical serialization
of this object, including nested content and taxonomy objects and its existing
LF normalization. It binds the original request under those canonical rules;
ordinary content requests cannot be reconstructed from a later rendered version.
The release request is reconstructible from its exact result and linked version.
The request digest is distinct from
the complete `np-content-v2` digest. Unknown fields and malformed bindings refuse.

The existing unique operations table is shared, preserving old request/result
bytes. New `np-work-result-v1` records bind the original request digest, action,
site/actor/post/operation, epoch/revision, native base and complete-content digest.
Recovery requires that exact original digest and current object permission.
It verifies the retained immutable version; it never treats a historical result
as evidence that the current work pointer or native state still matches.

Private tables use the actual WordPress prefix:

| Table | Authority |
| --- | --- |
| `notepress_articles` | One current owner/epoch/work pointer and reference completeness hash/count per native post |
| `notepress_versions` | Immutable complete content and accepted native snapshot, uniquely bound to actor/operation and post/epoch/revision |
| `notepress_references` | Exact public/effective-work union per epoch; the current active epoch is authoritative, and released epoch rows remain historical |

All nine participating core/private tables must be InnoDB, with the required
unique operation/version/owner/reference keys. The service uses the existing
dedicated connection with reconnect/retry disabled and request-local READ
COMMITTED isolation, so lock-following collectors do not reuse an older
repeatable-read snapshot. Order is operation, parent/owner metadata and article
authority, then ordered attachment/term/taxonomy resources and relationships.
Fresh complete content and native state are rechecked after resource locks.
Controlled writers serialize on the parent; skipped native requests and file
changes retain the accepted A limitations.
Complete/native JSON payloads are validated UTF-8 bytes in binary large-object
columns. This preserves their exact representation and avoids core wpdb treating
mixed ASCII identifier/Unicode payload columns as an ASCII-only query.

Version, owner marker, current pointer, reference union and exact result commit
together. Updates append versions; old versions/results are not rewritten.
The initial owner epoch is one; the durable authority remains independently
required, so removing its marker cannot turn it into a fresh epoch-zero object.
Explicit release/re-adoption uses the durable monotonic authority below.
Old text-only work or unsupported owner records require explicit reconciliation.
The old text-only writer refuses new writes when either the managed marker or
the durable article authority exists, including a missing/inconsistent marker.
Its original completed-operation replay remains available before that refusal.

`read_work` compares current complete native state with the retained work base,
returns historical complete work and `baseline-required`, `matches` or `changed`,
with explicit `authority.state`, `authority.writer_epoch` and retained revision.
Released work is retained history, not an active write qualification.
The reader has `public_source=null` unless the internal publication proof below
is available, and always has `write_authorized=false`. Divergence
does not update a base or erase history; a new ordinary save cannot silently
rebase that work. Missing/inconsistent owner, version or index data refuses.
This per-article completeness record does not authorize a global negative
reference decision or destructive media maintenance.

After a commit attempt, failed confirmation is unknown and requires original
operation lookup; it is never reported as rollback or a reason to create a
replacement. Runtime validation must distinguish this internal persistence
slice from publication/source association, media mutation guards, external
HTTP/HTTPS writers, preview, enable/disable and paired UI acceptance.

### Internal explicit complete-work reconciliation

Internal `PairedWork\save_work` accepts `reconcile-work` in
`np-work-request-v1`. It requires complete explicitly selected content, the
current actor/site/post, active authority/epoch and retained revision, a fresh
complete native `base`, and the newly prepared `expected_content_digest`.
The retained epoch/revision identifies the unique immutable input version.
The requested base must equal the locked fresh observation and differ from
that input's base; otherwise refuse with `base_conflict` or
`reconciliation_not_required`. Normal save/publication still refuses an old
work base. A separate deliberate action is required; no caller automatically
retries a failed save as reconciliation.

The existing controlled transaction creates one immutable complete revision
and its accepted native base, advances only current work and the verified
public/work reference union, and records the exact result. Public post fields,
core revisions, public source pointer, media and terms are unchanged. Old work,
publication versions and operation records remain intact. This is neither
HTML reverse conversion nor adoption/backfill of another store or legacy
text-only work.

`np-reconciliation-result-v1` contains exactly the work result fields
`schema,action,site,actor,post,operation_id,request_hash,writer_epoch,revision,base,content_digest`
plus `input_operation,input_base`. The action is `reconcile-work`; the result
links the prior and new immutable versions under the same site/actor/post/epoch,
adjacent revision and different native bases. Recovery strictly checks the
original digest against the completed unique operation and result, then both
version bindings. It does not reconstruct an alternative original request
from normalized content or reordered term IDs. The old `np-work-result-v1`
schema and its action enum remain unchanged. Discovery separately declares
`versions.reconciliation_operation_result=np-reconciliation-result-v1`.

Historical replay returns the original event without moving pointers. A fresh
post-commit read must still find this current work operation and matching native
state. Otherwise return `notepress_reconciliation_current_changed`, with
`outcome=committed` and the exact original operation; preserve history and do
not replay. Later preview or publication requires another fresh check.

The controlled HTTP reconciliation route below delegates this service.
The author UI still must display the selected complete differences
and bind confirmation, local state and unresolved journals. This internal
operation alone is not that author workflow, a preview receipt, HTTPS/nonce or
lifecycle acceptance.

### Internal same-post publication and source

`save_work` accepts `np-work-request-v1` with `action=publish-work` and
`content=null`. It requires active ownership, the exact current work revision,
epoch and complete-content digest, an unchanged accepted native base and current
publish permissions. It re-prepares that work, checks the same manifest and
resources after locks, and calls actual core `wp_update_post` for the same ID.
It does not accept replacement Markdown or implicitly rebase a divergent work.
This unqualified executor has no HTTP entry; only the qualified route below is
exposed. An author editing/publishing UI remains to be implemented.

The native article preflight consumes a one-use, exact actor/object/payload
allowance and preserves another filter's veto. The allowance is gone before
later core hooks; nested updates cannot reuse it. Accepted title, HTML, excerpt,
status and categories/tags are read back exactly. Core default categories,
future-status conversion, substantive filtering or resource drift cannot become
silent success. An empty category selection that core would replace must be
explicitly resolved in a new work version.

Publication requires the core in-memory `WP_Object_Cache`, no external object
cache, active cache invalidation/term counting, and InnoDB for the participating
core/operation/version tables including options. Core SQL errors latch failure
and close the dedicated non-reconnecting connection, even if a hook catches the
error; later SQL cannot commit provenance. Failure to confirm rollback retains
the original unknown-operation outcome. The request's core memory cache is
cleared after a core attempt, including rolled-back revisions/terms/options.
This is not rollback or exactly-once for arbitrary hook external effects.

Within the same transaction, publication retains the input version and creates
a new immutable complete work version with the same content, the native state
actually saved and revision+1. It updates current work and the public/work
reference union, records the exact complete publication result and replaces
only the current `_notepress_published_operation` control pointer. This reserved
meta key is blocked through ordinary metadata paths, including unmanaged posts.
The pointer contains exactly `schema=np-public-source-v1`, integer `actor` and
`operation_id`. It is excluded from native-state digests, preventing a
self-referential base. Legacy `_notepress_public_source` remains unsupported;
the existing basic Snapshot source fields and `np-public-v1` meaning are not
extended or relabeled.

`np-publication-result-v1` has exactly `schema`, `action=publish-work`, `site`,
`actor`, `post`, `operation_id`, `request_hash`, `writer_epoch`, `revision`,
`base`, `content_digest`, `input_operation`, `input_base`, `render_version`,
`status=publish` and `link`. `base` is the committed version's new native-state
fingerprint; `input_base` and `input_operation` identify the retained input.
Validation links the original complete operation and both immutable versions,
checks content/render/native/site/article/actor/epoch/revision identity and
reconstructs the original request digest. A pointer to a work-save result or
an arbitrary valid-looking hash cannot establish publication provenance.
Exact historical recovery does not require old media to remain currently usable.
Discovery declares `versions.publication_operation_result=np-publication-result-v1`;
only the qualified HTTP route may initiate external publication.

Internal `read_work.public_source`, when present, has `schema=np-public-source-v1`,
the exact `operation`, its immutable `version` and boolean `current`. It qualifies
as current only after fresh native/resource agreement and active owner/epoch
agreement. Later private saves do not move the public pointer. Release, a new
epoch or native drift preserves the source as history without renewing its
qualification. Post-commit readback observes current source again; a known
committed publication whose state has already diverged returns
`notepress_publication_current_changed` with `outcome=committed` and the original
operation, rather than reporting current publication success or replaying it.
Lost confirmation instead remains unknown and uses the original operation lookup.

### Supported native attachment preflight

The candidate adds bounded native attachment preflight protection, with every
external writer and `media_write` still unavailable. A negative reference
observation enumerates the union of all non-released durable authorities and
all owner markers, without filtering by the current actor. Both sides must
agree on active ownership, epoch, immutable complete version, and exact
current public/work union with its count and digest. Missing, duplicated,
unsupported, corrupt or stale records refuse. Released historical index rows
do not establish current managed use.

The native public state and work media are freshly observed against their
retained manifests. The integrity collector does not impersonate other authors
or grant access to their work: ordinary selected-post readers and writers keep
their original author authorization. Its internal raw native observation is
not an endpoint. Existing media read permissions still apply; an unreadable
resource makes the global negative observation unavailable. Recursive permission
fallback cannot start another scan: re-entry refuses without bypassing media
read permission, and the scan boundary resets on every exit. At most 128
current owner IDs are considered, with a three-second elapsed budget checked
between owners. These budgets fail closed and do not preempt a library or
filesystem call. Changed owner membership or authority rows during the scan
also refuse; repeated observations are not atomic global permission.

Referenced attachments, or an unavailable completeness observation, refuse
native attachment edit/delete capabilities, REST attachment post updates,
the core post-update preflight, trash/restore preflights and the separate
permanent attachment-delete preflight before row/meta/file deletion. Standard
image editor save/scale/restore checks `edit_post` before invoking image
mutation, so its supported entry is also blocked. New native uploads remain
on their ordinary creation path; no media writer is added.

This is preflight protection at those active-plugin entry points. It does not
wrap arbitrary trusted-PHP metadata/image/file functions, direct SQL, requests
already past a check, or plugin-absent requests. It is not a lock around all
native effects or a universal native/file CAS. Controlled media writers and
publication/source association still need their own serialization, guards,
fresh checks and corresponding acceptance before writers can open.

The real-core test retains older malformed synthetic owners. Its real full-site
scan must refuse negative observations. Healthy branches isolate only the new
fixture owner/authority enumeration; subsequent version/index/resource and
permission checks remain real. Such fixture-scoped allow results are not a
healthy full-site negative proof.

### Internal release and monotonic re-adoption

Release uses `np-work-request-v1` with `action=release-work`, `content=null`,
the active authority's expected epoch/revision, the retained complete-content
digest and a fresh `np-native-state-v1` base. It never replaces Markdown or
rebases retained work. A current native divergence may be explicitly observed
for release without rewriting the old work's native base. Invalid/incomplete
authority or index data still refuses; release is not corruption repair.

In the same controlled transaction, release removes the validated owner marker,
increments durable authority epoch, sets `state=released`, retains the complete
work pointer/revision, immutable versions and old epoch references, and commits
the exact `np-owner-result-v1`. No content, article or media is deleted.
The retained work epoch is exactly one less than the released high-water epoch.
Historical index rows do not establish current native reference completeness.

An explicit `adopt-work` on released authority must provide that persistent
high-water epoch and retained revision, a fresh native base and newly prepared
complete content. It increments epoch again and starts revision one in that
epoch. Active saves retain epoch and increment revision. For example, active
epoch one becomes released epoch two, then explicitly re-adopted epoch three.
Missing markers never reset the durable authority to epoch zero. Exhausted or
unrepresentable counters refuse rather than wrap. A stale unused adoption
intent cannot reacquire ownership, even if native/content bytes later match.

`np-owner-result-v1` has exactly `schema`, `action`, `site`, `actor`, `post`,
`operation_id`, `request_hash`, `writer_epoch`, `state`, `work_epoch`,
`work_operation`, `revision`, `base` and `content_digest`. Here `base` is the
native fingerprint explicitly observed for release; the linked immutable
version retains its original work base. Recovery checks that version, epoch
transition and the reconstructed original release request hash. Historical
release or work replay never moves the current pointer or changes ownership.
Current object permission and original-request binding remain required.

The legacy text-only writer still refuses any durable paired authority,
including released authority without a marker. Native editing is permitted
after explicit release, subject to ordinary core permissions. Normal plugin
activation/deactivation does not invoke release or re-adoption, require per-post
release, delete data, or renew an old intent. No external owner/write route is
enabled by this internal slice; media maintenance, publication/source binding
and actual enable/disable lifecycle acceptance remain separate.

## Internal text storage development slice

`storage.php` provides internal PHP functions, not REST endpoints:
`NotePress\Storage\read_work(site, post)`, `save_work(request)` and
`read_operation(site, post, operation_id, expected_request_hash)`. All advertised write/work features
remain false and the REST reader continues to report work as unavailable.
This is private text custody, not article adoption or trusted rendering.

Activation creates `{prefix}notepress_operations` with unique `(actor_id,
operation_id)`. It does not scan, adopt or change articles. The private
`notepress_work` CPT has no public query, REST, editor UI or export. Neither
deactivation nor uninstall removes the table, work text or existing content.
DDL runs separately from business transactions; unsupported engines or an
already active transaction/autocommit-off context refuse a save.
The session check uses the native `wpdb` mysqli handle directly to avoid
WordPress query filtering and reconnection. MariaDB reports its session
transaction status. On MySQL 8.0, with autocommit enabled, the check creates
and releases a randomly named savepoint. A successful release confirms an
active transaction; only MySQL error 1305 with SQLSTATE `42000` after a
successful `SAVEPOINT` confirms an idle session. Other errors fail closed.
Both permission row locking and preview ticket consumption require a positive
transaction check on the independent business connection.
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
draft/published post without a password is accepted. No managed owner or public Markdown
is written.

The transaction locks the operation record, then the parent post, rechecks
bindings, permissions and versions, and accepts zero or one work object.
Snapshot meta is slashed for core storage and exactly read back before commit.
Operation records contain request digests and result IDs/revision/base/content
hash only, without source text. Same-operation replay returns the original
result, even after a later work revision; changed payloads are conflicts.
Lookup and replay still require the current actor/site/post ownership and rights.
Recovery additionally requires the caller's original expected request digest,
exactly 64 lowercase hexadecimal digits. Its bytes are the existing SHA-256 of
the complete save request after snapshot text is normalized from CRLF/CR to LF,
snapshot keys are reconstructed in `markdown/title/excerpt/media/terms` order,
and top-level request keys are sorted with `SORT_STRING`. Encoding uses
`JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR` without
changing existing request-digest bytes. This digest has no added prefix; it is
not a public/content fingerprint, an internal native-row baseline, the result's
snapshot hash or a legacy client hash. A caller may retain this digest with its
operation identity without persisting source text.

Lookup strictly validates the site-binding shape, positive integer post ID,
the same 1–64-character ASCII operation ID syntax and expected digest before
querying. Missing/invalid/noncanonical digests, including an omitted legacy
fourth argument, return `notepress_internal_invalid_request` (422). A different
valid digest or malformed stored digest returns
`notepress_internal_operation_payload_conflict` (409), without a result payload.
The same safe stored/expected request-hash check is reused during save, replay
and exact result readback. Historical complete results retain their original
bytes and revision even after later work; they do not describe current work.
An absent or pending result returns `notepress_internal_pending` (503). Missing,
mismatching, malformed or unreadable results remain unresolved and never grant
permission to mint a replacement operation or retry a create.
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

## Internal accepted public snapshot

`NotePress\Snapshot\read(site, post_id)` is an internal read-only PHP service.
It returns `schema=np-public-v1`, a complete accepted `snapshot` object and
`np-public-v1:sha256:` plus SHA-256 of its canonical bytes. The separate read-only
change-check route above exposes this result. It does not change the storage
module's internal row baseline or the basic reader's unavailable work/fingerprint
response fields. Article-level native write protection is
available as described below; adoption, resource protection and publication
remain unavailable. This collector is not an atomic cross-table/filesystem CAS.

The root object includes domain/schema/content-rules, URL-bound site and post ID,
NotePress ownership, protected native fields, explicit trusted-source absence,
sorted category/tag relationships and the referenced media list. Native fields
include type/status/author/title, stored HTML and untrusted
`post_content_filtered`, excerpt/slug/guid/core permalink, local/GMT creation and
modification dates, parent/menu order, comment/ping policy, password presence and
featured-media presence/ID. Password-protected posts are rejected before output.
Comment count, pinged/to_ping, unrelated meta, work revisions and global term
counts are excluded. Terms include numeric IDs/parent/order and full
name/slug/description, sorted by taxonomy then term-taxonomy ID.

Canonical encoding is separate from Storage encoding. `stdClass` is an explicit
map (including `{}`); PHP lists are ordered lists (including `[]`). Map keys must
be ASCII and sort ascending. Integers encode as canonical decimal JSON strings;
bool/null remain JSON types. UTF-8 strings normalize CRLF/CR only to LF, preserve
other whitespace and Unicode, escape quote/backslash and encode U+0000–001F as
lowercase `\u00xx`. Slashes and other Unicode are not escaped. Float, associative
PHP array, unknown object/resource, invalid UTF-8 or depth above 32 is rejected.
Missing fields, null, empty strings, maps and lists remain distinct.

`NotePress\Snapshot\owner(post_id)` returns a `stdClass` with
`managed/writer/epoch/state/schema`, or throws `NotePress\Snapshot\Failure`.
The only recognized owner key is one `_notepress_owner` JSON-text record:
`{"schema":"np-owner-v1","writer":"notepress","epoch":1,"state":"active"}`.
Epoch is a positive JSON integer; state is `active` or `frozen`. Keys may be
reordered and separator whitespace is allowed, but duplicate keys, escaped
alternative spellings, unknown fields/writers/versions/states or duplicate meta
records are rejected. Absence means NotePress-unmanaged, null writer, epoch 0
and state `unmanaged`; it does not prove that other plugins have no store.
This slice never writes ownership.

No trusted publisher exists yet. `_notepress_public_source` must be absent;
any present version/shape is refused as `source_version_unavailable`.
Accepted source is explicitly `{exists:false,markdown:null,content_version:null}`.
Legacy filtered content remains a protected native field, not trusted Markdown.
No Markdown regex, renderer or other plugin's private metadata is consulted.

Media discovery is limited to stored HTML `img` src/srcset, `picture` source
srcset and featured attachment. A `wp-image-ID` class or exact canonical
attachment URL identifies an attachment; size-only URLs without an explicit ID
are not guessed. Picture sources share their unique image identity. Only
same-origin uploads URLs without query/fragment are supported. File paths come
from the selected attachment's core metadata and must resolve within the local
uploads root. There is no directory/media-library enumeration or network fetch.
Unknown/ambiguous IDs, URL variants, missing/escaping files or unsupported image
MIME are rejected. CDN/offloaded/dynamic/plugin-rendered resources are outside
this accepted snapshot scope.
Every srcset candidate must include an explicit positive `w` or `x` descriptor;
descriptor-free segments and ambiguous raw comma-containing URLs are rejected.

The current accepted body is a static HTML subset, not general Gutenberg/theme
compatibility. Core HTML5 tokenization screens tags and resource attributes;
inline style, active/unsupported resource tags and attributes (including video
poster, SVG image and legacy background) are rejected. Ordinary `a href` remains
allowed. Registered unescaped core shortcodes are rejected even inside
code/pre, because core still processes them there; encoded bracket literals and
core `[[shortcode]]` escaping remain text. Actual WordPress block comments are
unsupported, while encoded comment examples remain text. No total content filter,
block renderer or shortcode is executed. Incomplete tokens and HTML5/DOM
image/source/picture sequence or attribute mismatches are refused. When any
stored `img` tag contains a core-recognized `wp-image-N` marker, images without
explicit srcset are refused if their attachment metadata lists size variants.
This conservative check accounts for responsive variants core could add.
Without such a marker, a canonical source URL can be snapshotted even when
the attachment has size variants. Explicit srcsets still require each
candidate to pass media validation. Featured media records its canonical
source plus any explicitly referenced variants, not arbitrary theme-chosen
thumbnail output.

At most 32 attachment identities, 5 MiB per file and 20 MiB of distinct selected
file bytes are allowed per collection. Source means core `_wp_attached_file`;
only that file and actual referenced variants are hashed, not every metadata
size or `original_image`. Used registered-size names sort in ASCII order;
metadata-known original-image variants without a size name use their canonical
URL as identity. Media includes owner/status/MIME/title/caption/description/alt,
source and actual variant URLs, dimensions and byte digests, never local paths.
Source/variant dimension and MIME metadata must agree with real image headers;
no GD/Imagick is needed. Stored HTML is limited to 1 MiB.

Database post/meta/term reads bypass object caches. Each file is opened with
bounded reads and handle/path stats are compared before/after reading; two full
collections must then produce identical canonical bytes. Detected drift is
rejected, but changes outside these observations are not an atomicity guarantee.
`wordpress/tests/snapshot.php` uses the same explicit TESTONLY CLI/site guards,
creates only its own synthetic objects/files and retains fixtures. The old
storage integration evidence is separate and is not rerun by this test.

## Article-level native write guards

`guards.php` registers article guards from the plugin entry point. Only ordinary
`post` objects are in scope. A recognized active/frozen NotePress owner or a
present invalid/duplicate owner record blocks native `edit_post`/`delete_post`
and associated post-meta capability checks. A missing owner remains unmanaged.
The guards use the same strict owner parser as the snapshot collector and never
write an owner record or adopt an article.

Native REST dispatch normally rejects these edits at permission checking with
403. A separate `rest_pre_insert_post` gate returns a NotePress 409 if reached.
The core empty-content short circuit rejects lower-level native post updates
with core failure (`0` or `WP_Error`), and trash/untrash/delete short circuits
return false. This does not silently retain old values while reporting success.

Native metadata APIs cannot add, change or remove `_notepress_owner` or
`_notepress_public_source` on ordinary posts. `_thumbnail_id` is protected only
for managed/invalid ownership. Normal, meta-ID, old/new rename keys and global
`delete_all` entry points are checked against the actual affected rows and
core value-selection semantics. Key aliases use the metadata column's actual
collation; lookup failures reject the mutation. Unrelated metadata, unmanaged
featured metadata and the private work CPT remain outside this metadata gate.

`NotePress\Guards\can_edit_post(post_id)` scopes only a core permission check to
the current actor/post and restores its context in `finally`. It preserves core
capability requirements, including contributor restrictions. The paired
read/list handlers and internal Storage authorization use it; it is not an
exemption for native post, metadata or lifecycle writes.

These article gates do not protect media, resource indexes or arbitrary raw SQL,
and do not eliminate races with future adoption or cross-entry writes. No
adoption/save/publish API, internal ownership writer or general write bypass
is introduced. All existing advertised write/work/preview capabilities remain
false. Focused core integration is in `wordpress/tests/guards.php`; its raw SQL
owner fixtures simulate future internal ownership only on newly marked TESTONLY
posts. It does not establish HTTP authentication, HTTPS or UI acceptance.

## Referenced category and tag capability guards

The same guard module denies `edit_term` and `delete_term` for `category` and
`post_tag` resources referenced by an ordinary post with a recognized
active/frozen owner or any present invalid owner record. It does not change
`assign_term`, taxonomy-wide primitive capabilities or the advertised API flags.
An unmanaged article can still share an existing protected category or tag.

The lookup reads term/taxonomy identity, hierarchy and relationships directly
from the database, then calls the strict owner parser for each potentially
managed referring post. It does not inspect article bodies or build an index.
Category checks include the target's descendant subtree, protecting a used
category's ancestors from renaming, moving or deletion that would reparent
children. Parent links use term IDs, not term-taxonomy IDs. Parent-chain and
subtree validation together allow at most 128 distinct category nodes; at most
512 distinct referring ordinary posts with owner markers are checked. Cycles,
missing/ambiguous/shared identities, lookup errors and exceeded budgets deny
the operation. Completely unmanaged referring posts do not consume that post
budget. A fresh indexed owner-marker existence query skips traversal when no
ordinary post has any owner record; an empty or malformed record is not absence.

Core REST term update/delete and the standard single-edit, single-delete and
AJAX quick-edit/delete paths check these object capabilities before writing.
The standard term-list bulk delete instead checks a primitive capability, so
`load-edit-tags.php` performs a separate preflight using the real core list
table's `current_action()`. Every selected ID and its taxonomy are verified
before any deletion; a protected or unverifiable item rejects the entire batch
with 403. Unrelated batches keep the core path.

This is not a lower-level `wp_update_term`/`wp_delete_term`/
`wp_set_object_terms` veto or a cross-entry/adoption lock. Trusted PHP writes
that bypass these capability/screen entry points remain outside the guarantee.
Media protection, ownership writing, adoption and publication remain unavailable.
`wordpress/tests/terms.php` uses new TESTONLY objects and minimal term-editor
permissions. It separates real core capability/REST dispatch checks from a
synthetic admin screen/list-table hook test; neither is HTTP/nonce or GUI acceptance.

<details>
<summary>Historical investigation only: unimplemented admission and media maintenance</summary>

This stronger model predates the accepted ordinary enable/disable contract.
It is not an implementation requirement or an additional release gate.

## Investigated admission and media-maintenance candidate: not implemented

The following records a conditional admission/media approach investigated before
the normal enable/disable lifecycle direction above was confirmed. It is not a
requirement to install MU code, retain executing protection after deactivation,
or stop a host for ordinary plugin activation. Its technical observations remain
limited to admitted requests and the stated runtime conditions. The stronger
exclusion guarantee below is a conditional investigation, not a requirement of
the accepted consistency contract above. Its shared/exclusive admission and
cutover/drain rules do not become ordinary plugin writer prerequisites.
It is not an additional implemented endpoint or protection claim. The shipped candidate has no request
admission or media reverse index. Its external write, work, preview and publish
flags stay false. A private fixture proof cannot authorize those flags.

### Native request boundaries

The inspected baseline is WordPress 7.1.4. The target boundary starts before the
first article, metadata, taxonomy or selected attachment-file effect and ends
after the last such effect, including failure cleanup and shutdown work.
Checking a post capability, locking its database row, and retaining a PHP
permission context each provide different guarantees.

| Core entry | First relevant effects and required tail |
| --- | --- |
| REST ordinary post create/update/delete, autosave/revision | Check actual object capability after admission; `wp_insert_post`/`wp_update_post` can write posts, terms and meta. Controller term/meta/additional-field handling and hooks must finish before admission ends. |
| Classic `post.php`, new-post screen, quick/bulk edit and autosave | `edit_post` can change formats/meta before `wp_update_post`; afterward it fixes attachment links and writes the edit lock. A GET new-post screen can create an auto-draft. HTTP verb alone does not establish read-only work. |
| Standard category/tag REST and admin single/AJAX/bulk operations | Enter before object or batch preflight; term/term-taxonomy updates, hierarchy repair, relationship/count changes and their hooks remain in the request boundary. Existing capability/batch guards do not become low-level taxonomy vetoes. |
| REST media create, classic/async/AJAX upload | Upload directory creation and file movement precede attachment insertion. REST calls `wp_after_insert_post` before generating image sub-sizes and storing attachment metadata. |
| Media metadata/alt/association updates, image edit/restore/crop/sub-size retry | Reject protected or unverifiable resources before the first file/metadata change. Image save can precede sub-size generation and metadata writes; failure cleanup can delete another file afterward. |
| Attachment trash/delete and article lifecycle | Metadata, relationships and post deletion can precede physical file deletion. Neither `deleted_post` nor `wp_after_insert_post` is a release point. |
| Core background requests | A separate cron/AJAX/REST request must enter independently; a parent PHP context does not protect a child request. |

This table is a source-inspected boundary inventory. It is not a claim that
every listed HTTP/nonce, browser or failure path has passed runtime acceptance.
Raw SQL, direct filesystem writers and arbitrary trusted PHP that bypasses
the declared gate/resource checks are outside the guarantee. Earlier MU plugins,
drop-ins, other stores and custom themes require their own explicit integration;
plugin names and an empty Markdown value do not establish ownership.

### Candidate request admission and failure rules

The narrow candidate uses one stable site control-file inode. Eligible native
requests take shared `flock` at the beginning of the active NotePress plugin
bootstrap, before target checks or effects. Native requests may overlap each
other. A NotePress writer takes exclusive admission on that same inode before
any target effect. This conservatively includes public/GET native requests;
one observed read-only request does not prove a route cannot later write.

The native handle retains a strong reference until PHP request teardown. Do not
unlock in `finally` around `wp_insert_post`, `wp_after_insert_post`, WordPress
`shutdown`, or an early PHP shutdown callback. Actual Web SAPI tail ordering,
fatal/process exit and file effects need independent proof. Database disconnect
must not release this gate while the native process can continue.

There is no implicit shared-to-exclusive upgrade, lock on a second inode, or
writer exception based only on actor identity. The HTTP candidate below selects
exclusive admission at bootstrap; it does not drop and reacquire a shared gate.
A private CLI fixture cannot establish HTTP admission, and observing HTTP
admission cannot establish a business transaction or publication.

The control file belongs in stable plugin-managed application storage beneath
`WP_CONTENT_DIR`, outside uploads, temporary storage and the replaceable plugin
directory. It contains no credential or article content. Creation, permissions,
canonical path, regular-file type, link count and handle/path inode identity
must be checked; ordinary upgrade, deactivation and uninstall must not replace
or delete a live control inode. An inode left on disk does not by itself keep
inactive plugin code running.

The candidate waits at most three monotonic seconds using nonblocking attempts.
Open/identity/lock failure or timeout refuses admission before target effects;
it does not bypass the gate, silently change engines or retry business writes.
A busy public reader can cause a safe writer timeout; writer fairness is not
promised. A hung holder prevents admission until it exits or the request times
out. Process exit releases its OS lock; it does not prove a business transaction
committed. A disconnected client is not evidence that PHP has already ended.

Inside exclusive admission, retain the existing lock order: unique operation
record, parent/ownership state, then verified resource IDs in ascending order.
Use the non-reconnecting `TransactionDatabase` connection for every protected
business SQL statement. Freshly read identity, core capabilities, unique writer,
persistent epoch, revision/base and referenced resource state from storage after
admission and row locking. Do not use old capability results or object caches.
Hold admission through exact commit/readback or rollback/outcome classification
and the rest of the request's protected tail.

The admission lock is not a database transaction or filesystem transaction.
It protects against cooperating admitted writers only. Native wpdb reconnect
may continue while its shared OS lock remains held; a NotePress transaction must
never reconnect/retry a business statement. Connection loss or an uncertain
COMMIT keeps operation recovery pending until an independent exact read proves
the outcome. An observation that a connection vanished is not a rollback receipt.

### Candidate direct HTTP writer entry

A controlled HTTP operation uses original method `POST` and the exact
`X-NotePress-Admission: exclusive-v1` header. The earliest eligible NotePress
bootstrap selects exclusive admission only for that combination; other native
requests, including ordinary POST, retain shared admission. The marker expresses
public lock intent, not identity, capability, author approval or a write bypass.
It contains no secret and adds no browser approval step.

Missing, stripped, unknown or combined duplicate marker values cannot admit a
controlled writer. Such requests must fail before target work; never upgrade
their shared admission, fall back to native content overwrite or replay a write.
An anonymous request with the correct marker still needs ordinary WordPress
authentication and object capabilities. A proxy that removes the marker causes
safe refusal, not weaker protection.

Admission must precede identity/role initialization. In the supported default
local object cache, core may already have loaded role definitions in `alloptions`
before plugin bootstrap. Refresh that per-request runtime cache after acquisition
and before normal authentication and role initialization. Do not flush a shared
persistent cache as a substitute. Earlier initialized identity/roles, drop-ins
and persistent caches require separately verified handling; otherwise controlled
writing remains unavailable.

Normal core REST authentication runs unchanged. Its completion filter can capture
the canonical main route from core's parsed `rest_route`; the first subsequent
matching `rest_pre_dispatch` identifies the actual primary request object. A
successful authentication-filter result alone does not prove a logged-in actor.
The permission callback and controlled service must both require original POST,
no `_method` or `X-HTTP-Method-Override`, retained exclusive admission, the exact
declared route and the same primary request object, then check the real user and
fresh object permissions. Core batch subrequests and different internal/cloned
request objects cannot borrow that primary context. Passing the same object back
through trusted PHP is not rejected by identity comparison alone; inspect and
constrain that reentry before enabling the controlled service. No raw-URL
heuristic or REST server boolean is evidence of primary request identity.

Making every native POST exclusive would break core synchronous loopbacks:
`wp_edit_theme_plugin_file` waits for same-site GET requests, and Site Health
uses a same-site POST. Their parent requests must remain shared so their native
children can enter shared admission too. A controlled exclusive writer must not
make synchronous PHP loopbacks to this site or forward its exclusive marker to
children; neither path receives a lock-inheritance bypass. Inspect the complete
controlled call chain before enabling it.

An HTTP observation route can prove mode selection, acquisition before core
authentication, primary-context refusal and ordinary loopback compatibility.
It does not prove ownership changes, atomic storage, browser nonce handling,
HTTPS, a write endpoint or the lifecycle/deployment readiness described below.

### Atomic owner and media relationship

The minimal reverse relationship is `(post_id, writer_epoch, attachment_id)`,
unique on all three fields and indexed by attachment ID. IDs come only from
fresh accepted Snapshot/Render results, including the selected featured image.
Never accept a caller's unverified ID list, scan unrelated uploads/articles,
download external images, or infer references from arbitrary Markdown regexes.

In one controlled InnoDB operation under exclusive admission, maintain:

- One authoritative owner and persistent generation for the post.
- Its effective work/public versions and their verified media-ID union.
- The exact reverse rows and an owner/epoch completeness record bound to those
  versions, the sorted union, its count and digest.
- The unique operation result needed to recover that same change.

A work replacement removes only references absent from both effective work and
public versions. Ownership transfer/freeze/release and epoch transitions update
or invalidate the matching effective relationships in that same operation.
History and source are retained. Failure before commit must not leave a new
owner without its complete index or a completed operation with partial state.
No adopt-first/background-backfill window is allowed.

A positive reference may immediately deny native mutation. A negative answer
requires proving coverage of **all current managed owner/epoch pairs**, not only
owners found by the attachment query. Missing, malformed, duplicate, stale or
inconsistent ownership/completeness data refuses the mutation. Empty/unbuilt
tables and unmatched rows do not establish “unreferenced”; historical managed
objects without an index remain unavailable until explicitly reconciled.
Counts/digests alone cannot replace provenance from the verified snapshots.

The handoff epoch is monotonic and survives release as an authoritative
tombstone/high-water record. Re-adoption cannot reuse generation zero or a prior
generation, even if the article bytes have returned to an old baseline. Otherwise
an old adoption intent can match again after release. The current owner-v1
snapshot's absent-marker `epoch: 0` is only its read-only representation;
it is not a persistent epoch authority. Product schema, discovery and write
requests must resolve this distinction before external ownership writing.

### Limits of the investigated stronger guarantee

This candidate is limited to an explicitly verified single-host local filesystem
with one shared control inode, an active eligible NotePress bootstrap, the
inspected native entry points and the supported database/cache configuration.
CLI `function_exists('flock')`, a successful local lock or a container name does
not establish that topology. NFS/multiple web nodes and unknown deployment modes
must not advertise this write guarantee.

Ordinary plugin loading cannot retroactively admit requests that loaded before
first activation/upgrade, or requests that skip NotePress while it is disabled,
missing, paused in recovery mode or bypassed by early trusted PHP. Before a
writer could claim this stronger exclusion guarantee, it would need a concrete
supported cutover/drain and lifecycle proof; waiting `max_execution_time` alone
is not such proof. The accepted product contract instead preserves versions
and detects divergent native state. Retaining data on
deactivation is separate from maintaining native write protection. Do not claim
protection while the responsible code is absent.

Activation/deactivation hooks alone cannot certify readiness. Core's
`activate_plugin` and `deactivate_plugins` have silent modes, and
`Plugin_Upgrader` can suppress deactivation hooks during upgrade. The activation
request also begins before the new plugin joins normal active-plugin bootstrap.
An unchanged activation option or an uncalled hook is not proof that every
in-flight request entered the current gate.

Recovery-mode pause storage is keyed by recovery session. Outside an active
recovery session, `WP_Paused_Extensions_Storage::get_option_name` cannot resolve
that session's storage. An empty `wp_paused_plugins()->get_all()` in a normal
request therefore does not establish that no other request can skip NotePress.
Do not treat that observation, plugin activation or a successful local flock
probe as automatic deployment admission. A concrete lifecycle support and
reconciliation mechanism is still required; no hook-only ready flag is defined.

The private controlled-runtime proof, if passing, establishes only its recorded
Apache/CLI overlap, failure and fixture-transaction cases. General-host detection,
live activation/upgrade/recovery behavior, the product HTTP writer and its whole
call chain, actual product schema/index guards and media entry coverage remain
separate implementation/acceptance gates. External writes remain closed until
the accepted controlled-write and reconciliation requirements are implemented
and verified. Do not make this investigation's stronger exclusion guarantee a
product prerequisite or fill its gaps with a generic lock framework.

</details>

## Internal bound preview qualification

The internal `Preview\issue` and `Preview\verify` services use
`np-preview-request-v1`: exact `schema`, `site`, `actor`, `post`,
`writer_epoch`, `revision`, `work_operation`, `base` (`np-native-state-v1`),
and complete `content_digest` (`np-content-v2`). The caller explicitly selects
an accepted active work version. Current object and publication permissions,
authority/version, native alignment, freshly prepared full content, terms and
referenced media must still agree across observations. Preview never saves,
adopts, reconciles, uploads, publishes or creates operation records.

`np-preview-v1` returns filtered HTML, native MathML/formula records, display
configuration, claims and a receipt. Claims (`np-preview-claims-v1`) bind the
request, random `ticket_id`, `key_id`, exact HTML/formula/configuration SHA256
hashes, rendering/configuration versions, planned
`/notepress/v1/posts/{id}/publish` route and integer issue/expiry times.
The lifetime is exactly 300 seconds; future-issued and expired receipts refuse.
The token is `np-preview-v1.<unpadded-base64url-JSON>.<lowercase-HMAC-SHA256>`,
bounded to 8192 bytes, with strict fields, typed values, encoding roundtrip and
constant-time MAC comparison. JSON uses the existing JSON encoder, preserving
integer claims; it does not use Snapshot's string-normalizing canonical digest
encoding. Verification repeats fresh permission/content/state/configuration
checks and does not renew a stale receipt. Success remains `write_authorized=false`.

Display configuration `np-preview-display-v1` denies scripts, frames, connections
and navigation, including ordinary links retained in the HTML; no extra assets
are required. Images are limited to the exact verified source URLs in the
accepted content manifest. This explicitly permits those image requests.
The receipt binds this configuration but does not prove a viewer enforced it
or that the author saw the pixels. Actual restricted-viewer and author
interaction acceptance remain required.

A dedicated nonautoload `notepress_preview_signing` option stores a private
`np-preview-key-v1` record with a random key ID and 32-byte secret. Activation
creates the first key or rotates an existing valid one; an internal
administrator-only rotation can revoke existing receipts. Raw database reads,
strict unique record validation, conditional rotation and pre/post key equality
avoid stale cached keys or silently winning competing rotations. Signing and
verification never recreate a missing/corrupt key. Secret values are absent
from responses and sanitized errors. Activation hooks may be skipped while
inactive, so rotation never substitutes for fresh state checking.

This slice has no preview HTTP route, receipt consumption table or external
write capability. A valid receipt alone is not publication intent, a single-use
guarantee or CAS. The next publication gate must recheck under the controlled
writer transaction and atomically consume the ticket identity bound to the
original publication operation/request. Accurate completed-operation recovery
must survive later receipt expiry or key rotation. Existing internal publication
tests are not a qualified external publication entry point.

## Controlled selected-post HTTP writes

Discovery uses `1-controlled-candidate` / `paired-controlled`. It advertises
`prepare_work`, `adopt_work`, `save_work`, `reconcile_work`, `release_work` and
qualified `publish`; `import` remains false. Creation-only `media_write` is
described in the selected-image section. This is an API
development candidate, not a complete author editing/publishing UI or paired
product. Basic article observations retain their read-only response semantics.

These routes reuse the direct core-authentication, local-or-HTTPS, primary REST
request, physical method, canonical route, header nonce and no-store rules of
the work/preview HTTP section. They reject query overrides, form data and files.
The raw request is bounded before JSON parsing: 2 MiB for prepare/adopt/reconcile
POST and work PUT, 16 KiB for publication, and 8192 bytes for other selected
operations. Existing complete-text and manifest limits still apply.

| Method and selected-post suffix | Exact action/schema |
| --- | --- |
| `POST /prepare` | `np-work-prepare-request-v1`; adopt-work, save-work or reconcile-work only |
| `POST /adopt` | `adopt-work` / `np-work-request-v1` |
| `PUT /work` | `save-work` / `np-work-request-v1` |
| `POST /reconcile` | `reconcile-work` / `np-work-request-v1` |
| `POST /release` | `release-work` / `np-work-request-v1`, content=null |
| `POST /publish` | `publish-work` / `np-qualified-publication-request-v1`, content=null and original preview receipt |

Preparation has exactly the work request's fields except
`expected_content_digest`, with its own schema value. The caller supplies and
retains site, actor, selected post, operation ID, action, current observed
epoch/revision/native base and the full chosen content. The route checks that
state and action, prepares complete content twice and compares fresh work/native
observations before returning `np-work-preparation-v1`: `request`,
`request_hash` and `write_authorized=false`. `request` changes only schema to
`np-work-request-v1` and adds the freshly computed complete-content digest;
all original intent fields are preserved. The hash uses the existing canonical
request rules, including LF normalization. Preparation has no business writes,
does not refresh an old base, and grants no transaction or publication permission.
It provides the PHP-rendered content/media binding a new Markdown client cannot
infer from a saved-work observation alone.

Writing callbacks check JSON, fixed action/schema and actual site/actor/route
binding, then pass the complete original request directly to `PairedWork`.
They do not run a new current-state preparation first or substitute a newer
intent. Thus the same completed request can return its exact historical result
after later work changes without rewinding the pointer. A changed payload under
the same operation ID refuses. Current transaction permission authority, owner
epoch/revision/base/content/resource checks, serialization, qualification
consumption and accurate readback remain mandatory in the shared service.

Unqualified internal publication is never callable through HTTP. Qualified
publication requires the exact accepted saved version and original valid receipt,
then consumes its ticket atomically with the same-ID native update and exact
operation result. Observation or a previous successful result cannot renew it.
Responses use the existing exact work/owner/reconciliation/qualified-publication
result schemas. Errors or lost responses do not prove rollback; retain the
original journal, operation ID and request hash and use the existing result route.
Do not prepare a replacement operation, blindly resend or create another post.

New-post creation, image upload, author editing/difference-confirmation UI,
HTTPS, full lifecycle, paired-client integration and blog migration acceptance
remain separate. Existing bounded native guards and the accepted A limitations
are unchanged; these routes do not introduce universal native/file CAS.

## Internal qualified publication and atomic preview consumption

`np-qualified-publication-request-v1` has the exact existing work-request
fields plus `preview_receipt`. Only `publish-work` with `content=null` is
valid. Its original request hash includes the original receipt bytes; an
accepted operation cannot replace its receipt. Existing internal
`np-work-request-v1` publication and its historical result retain their meaning.
Neither request is exposed as an external writer by this slice.

The dedicated InnoDB `notepress_preview_tickets` ledger has a global unique
ticket identity and a unique `(actor_id,operation_id)` binding, retaining
site/post/actor/operation/request hash and exact receipt. New publication uses
the existing no-reconnect transaction, operation/parent/authority/resource
locking and complete-state checks. On that same connection it locks the private
signing-key option row before reading and freshly verifying the receipt,
holding the lock until transaction completion. Concurrent rotation waits for
that row; no pre-wait key or qualification is reused. The options unique index
and both table engines are checked.

Consumption precedes the target core write and is committed atomically with
the article, immutable output version, references, source pointer and operation
result. A used ticket refuses another operation, including another signed
representation. Failure rolls all SQL participants back; no separate committed
reservation exists. Immediately before passing `COMMIT` to the database helper,
the application checks expiry and current publication permission again. This
does not guarantee that the database's actual commit instant precedes expiry.
Existing supported-core/cache and late-native-change limits continue to apply.

`np-qualified-publication-result-v1` adds `preview_ticket` and
`preview_receipt_hash` to the publication result. Exact recovery validates the
committed operation, ticket record, strict original receipt encoding/claims,
immutable input/output correspondence and reconstructed original request hash.
It does not authenticate a new write using a historical decoder. Later expiry,
key rotation or native divergence never turn an accepted historical result
into an uncommitted operation. Old receipts and ticket records are retained;
there is no automatic cleanup.

Postcommit current-state divergence remains a committed result requiring
reconciliation. Unknown confirmation requires the original operation/hash
lookup, preserving the journal rather than substituting a new operation or
receipt. Source readers recognize qualified historical publication while
keeping current source qualification separate. This remains an internal
service: external publication routes, actual restricted display and author
intent/UI, HTTPS/nonce, complete lifecycle and paired installation acceptance
are still required.

## Selected-work observation and restricted HTTP preview candidate

`GET /notepress/v1/posts/{id}/work` exposes the existing `np-work-state-v1`
for the current original author: complete retained work, a fresh native state,
comparison and separately validated public-source correspondence. Historical
work is not automatically current source or new publication qualification.
The basic article reader remains unchanged.

`POST /notepress/v1/posts/{id}/preview` accepts only the exact existing
`np-preview-request-v1` JSON object, referring to an already accepted version.
The original HTTP method, primary core REST request, canonical URL post,
current site and actor must agree. Method overrides, business query parameters,
form/file inputs and route identity overrides refuse. Raw bodies over 8192
bytes refuse before core JSON validation. Core application-password
authentication or core cookie authentication with a REST header nonce is
required; URL/body nonces are unsupported. HTTPS is required outside the
explicit core `local` environment. Private/no-store headers apply to success
and errors, including core envelope responses.

The `np-http-preview-v1` response contains the same issue's original preview
and a separately versioned `np-preview-document-v1` inert document. The receipt
continues to bind the original filtered HTML and display configuration; the
derived document does not claim their original HTML hash or pixel equivalence.
An authenticated caller may send `X-NotePress-Preview: theme` without changing
the qualification request. WordPress returns `display_mode` (`theme` or
`builtin`) and `display_notice` for this optional display. An older server
can omit those fields. The Obsidian viewer uses the original filtered HTML
for a built-in fallback, with the server reason when available. Theme results
are sanitized again in Obsidian with the same reviewed, same-origin HTTPS
image URLs. Only bounded inline theme CSS is accepted. For the reviewed
classic article profile, the server checks the active theme, default template
and reference file digests, then uses its own static markup and CSS. It does
not invoke classic templates, content filters, shortcodes or theme assets
to generate the preview. Unsupported classic templates fall back to built-in.
A second work read
checks that the displayed revision and digest are still current. Work
previews with unhanded local edits do not show a publication action.

The core HTML processor removes link navigation without reparsing MathML.
Every initial image source must occur in the signed configuration; unsafe CSP
source expressions or additional image candidates refuse. A restrictive
early CSP disables scripts, connections, extra assets, frames, objects, base
changes and forms. Image redirect path matching remains subject to browser
CSP rules; this is not universal network or filesystem isolation.

The selected-post author page reuses this observation and preview API and the
controlled writes above. Its comparison panels use text only; the iframe
retains an empty sandbox and clears on changed input, checks, expiry or stale
responses. Previewing never adopts, saves, uploads, publishes or consumes a
ticket. Explicit Publish uses the displayed original receipt; no second
publication approval is introduced.

`work_read`, `preview` and `preview_receipt` remain read-only observations.
The controlled write features are described above; `import` remains false.
Creation-only media operations are described below. Core authentication may update its own usage state; read-only
protection covers article/work/version/index/operation/ticket and media
business state. This is not complete P1, paired integration or HTTPS proof.

### Selected-post author editing candidate

The author selects their own existing ordinary draft/published post from its
NotePress Writing row action. Opening reads only that object and loads accepted
work, or current title/excerpt/terms with empty Markdown when unmanaged.
Untrusted native HTML is never reversed into source. Title/excerpt/Markdown
are editable; current selected category/tag settings are visibly retained.
Subsequent Check Changes never replaces typed input. Explicit Use Server Work
rechecks the compared server state and local input before replacing them; the
old input remains available in this page's memory with its original checkpoint.
Closing the page does not preserve unsaved text.

Remote work changes and native divergence require explicit comparison
confirmation bound to the exact observed state and input. Input/check/storage
events invalidate it. Native divergence selects reconcile-work; ordinary saves
do not renew the base. Preparation must preserve the complete original request,
adding only its content digest and final schema. Publication requires unchanged
input equal to accepted work and a currently displayed matching preview.
Exact historical result recovery and fresh current-state readback are separate:
an old success cannot qualify newer work or current publication.

Before sending a mutation, the page stores an at-most-2048-character
`np-author-journal-v1` record for the exact origin/site/actor/post. Its only
fields are schema, origin, site, actor, post, action, operation_id and request_hash.
It contains no Markdown, credential, nonce or preview receipt. The request hash
uses the existing Snapshot canonical domain, including LF normalization,
integer-string representation, sorted ASCII object keys and control escaping.
Unsafe JavaScript identity integers refuse before reading another object.

The bound HTTP writer can durably settle an admitted failed request as
`np-operation-refusal-v1`. Exact fields are schema, outcome (`not-committed`),
action, site, actor, post, operation_id, request_hash and reason (a bounded error
code, never raw exception text). Discovery exposes `versions.operation_refusal_result`.
Only a newly inserted, continuously locked original operation row is eligible.
A savepoint precedes every target write; successful rollback to it and required
cache cleanup precede committing the terminal result in the same unique row.
Existing pending rows, completed results and binding conflicts cannot be
converted. Exact retries remain refused even if the old base later returns.
Internal callers retain their existing full-rollback contract unless they
explicitly select this HTTP settlement policy.

A failed rollback, disconnected database or unconfirmed COMMIT produces no
client certificate. A committed refusal can still be recovered after a lost
acknowledgement or later connection-close failure. The lookup validates its
original row/site/actor/post/hash; neither HTTP 4xx nor a missing operation proves
noncommit. A valid refusal clears only the identical journal under its Web Lock,
preserves typed input and requires a new check and explicit intent. It never
qualifies work or publication.

Browser Web Locks exclusively cover this slot's journal changes and recovery.
Missing capability/storage, a corrupt record or another tab's held lock refuses
new writes. A storage notification invalidates old comparison/preview rather than
replacing input. Server authority/version/unique-operation checks still serialize
business writes; browser locks are not server CAS.

An unread or unverified response retains the original record. Recovery reads only
that operation/hash; absence remains unresolved and blocks replacement writes.
After checking a missing result, an explicit retry can reuse only the exact
original request still held in this page's memory, never reconstruct it from
newer input. Reload retains metadata-only recovery, not the original body or
receipt. Clearing a journal requires a validated original result and the same
slot lock; inability to read current state cannot manufacture current success.
New-post creation, taxonomy management and media import/upload are separate.

## Original-operation native draft creation

`POST /notepress/v1/posts` creates one ordinary native draft. It accepts JSON with
exact keys `schema`, `action`, `site`, `actor`, `post`, `operation_id`, `title`.
The schema is `np-draft-request-v1`, action is `create-draft`, and post is the
integer zero, reserved only for this domain. Site/actor must match the current
core identity; operation IDs use the existing 1–64-character operation grammar.
Title must be nonblank valid UTF-8 without NUL and at most 1024 bytes, normalized
to LF. The hash is the existing canonical representation of this complete
request. There is no additional preparation endpoint or PHP-derived media digest.

Creation uses current post-type `create_posts` permission, not publication
permission. It fixes the current author, ordinary post type, draft status, empty
native content/excerpt, no password or parent. Core default taxonomy assignments
are observed, not a client taxonomy write. The service neither adopts work nor
creates a public-source association. Existing linked objects must continue
through their known ID; creating a draft does not migrate or replace that binding.

The existing unique operation row starts with post_id zero. The dedicated
non-reconnecting InnoDB transaction holds it while core `wp_insert_post()` runs,
checks the actual native output and current permission authority, and atomically
commits the assigned ID and result. Exact repeats return the original result;
changed requests refuse. New target writes and original-result persistence cannot
commit separately. The supported default-core-cache context and existing core
hook/side-effect limits apply. A core exception before returning an ID still
requires full necessary cache cleanup.

`np-draft-result-v1` has exact keys schema, action, site, actor, post,
operation_id, request_hash, title, initial, write_authorized. Post is the assigned
positive JavaScript-safe integer. Initial is the complete `np-native-state-v1`
readback; write_authorized is false. Validation reconstructs the original request
with post zero and title, checks its hash and the initial snapshot/fingerprint,
and enforces the fixed creation policy. The result records creation history,
not current publication eligibility. Later native edits do not replay creation
or restore the original title. JSON result storage escapes Unicode to avoid
mixed-column character classification; this does not change decoded content.

`GET /notepress/v1/operations/{operation_id}?request_hash=...` reads only the
current actor/site's original draft result or refusal. It requires core
application-password or header-nonce authentication under the existing direct
request/transport gate, an exact route/method, no GET body, no files, aliases,
method override or unrelated query parameters. Positive recovery also requires
current access to the assigned own ordinary post. Deleted/inaccessible targets
refuse; they never authorize creating another article. The existing selected-ID
operation reader also recognizes positive draft results after the ID is known.

Only a newly inserted original pending row can settle `np-operation-refusal-v1`
after rollback to its pre-target savepoint and necessary cleanup. Such a draft
refusal has action create-draft and post zero; existing selected-post actions
retain their positive-ID domain. Existing pending rows, disconnect, failed
rollback/cleanup and uncertain COMMIT cannot become false noncommit proofs.
Lost positive or negative commit confirmation is resolved by the original lookup.
Missing results remain unknown. No automatic replacement request is permitted.

Discovery advertises create_draft plus separately versioned draft_request and
draft_operation_result. The NotePress admin writing submenu without a selected
post presents a native-styled title and explicit draft creation action. An
invalid supplied post parameter still refuses instead of opening a creation
shortcut. Creation itself provides no Markdown/body/media upload, import,
publication shortcut or Obsidian integration.

The author client reuses its canonical/hash and nonce HTTP code. A post-zero
branch runs before selected-article initialization; its eight-field
`np-author-journal-v1` record has action create-draft, post zero, and the same
origin/site/actor slot with suffix `:0`. One outstanding creation is retained per
bound author/site/origin. The record contains no title, source or credentials.
Web Locks serialize this slot; the exact metadata is persisted and read back
before sending, with input/identity/storage rechecked after hashing. Unavailable
browser facilities or corrupt/unwritable records stop creation.

Every creation response is followed by original-result lookup. A timeout, error
or absent result never authorizes another POST. Positive recovery reconstructs
the original request/hash from the historical result and validates its complete
initial native fingerprint and fixed draft policy. It opens the assigned
positive ID in this site's writing page, retaining the creation record across
navigation. Loading the new-draft page with a retained record only reads that
original result and offers the verified article link. An explicit New another
draft action may clear only the exact already-verified record under its lock,
reset the form and wait for a separate fresh Create click. Exact terminal
noncommit may clear its own record; unknown or mismatched results cannot.
Cross-tab changes invalidate prior recovery. This workflow does not restore
historical title/body or renew publication eligibility.

## Current permission authority for controlled writers

The complete-work and retained internal-text writers establish permission
authority on the same non-reconnecting transaction connection. Their lock order
is operation/post, permission authority, article/owner/resources, then preview
key where applicable. Permission authority consists of the core site's
`user_roles` option, the actor's existing user ID and exactly one site-specific
`capabilities` metadata row, locked in that order until the transaction ends.
All three tables must use InnoDB. No password or session fields are selected.
The returned capability metadata key must equal the core site's key byte for
byte; case or trailing-space equivalence in a database collation is insufficient.

This supports single-site core database roles and ordinary core user objects.
Runtime `$wp_user_roles` overrides, wrong site/key, missing or duplicate
authority, oversized definitions and inconsistent role objects refuse. The
current `WP_User` caps must match the stored metadata, and `WP_Roles.roles`
and its capability objects must match the stored definitions. A local clone's
core `get_role_caps()` must reproduce the original user's roles and allcaps,
including role order, personal overrides and explicit false capabilities.
Every role consumed by that core calculation must have a persisted definition.
Authorization still uses the normal core capability checks and filters.

A mismatch refuses the request; the writer does not refresh identity and resume
the old intention. The completed-operation branch also establishes this current
authority before returning its exact historical result. Before a new COMMIT,
the writer compares the same locked authority snapshot and current core objects
again, then checks current object and, for publication, publication capabilities.
On MySQL 8.0 the capability recheck uses `FOR UPDATE NOWAIT`. A conflicting
lock refuses with `permission_authority_busy`, so a concurrent core role update
can finish after NotePress rolls back its business changes. The writer still
requires the original authority snapshot for a commit.
Failure rolls back the article/work/version/reference/operation/ticket changes.
An uncertain commit retains the existing original-operation recovery contract.

The shared role row serializes controlled writers in this initial single-author
scope. The row locks order ordinary core updates to the observed permission
sources; they do not establish global cookie/session validity until COMMIT,
arbitrary trusted-PHP policy isolation or a uniqueness guarantee against
nonstandard insertion of duplicate authority. Independent read-only GET routes
continue to use their ordinary core authentication/object permissions and do
not claim this transaction authority guarantee. This gate does not enable an
external writer or complete the author workflow.

## Selected-article image uploads

`POST /notepress/v1/posts/{id}/media` accepts one explicit PNG or JPEG upload
under the same primary-request, real-method, site/actor/route, core application
password or header nonce, HTTPS-outside-local and no-store gate as work writes.
It accepts JSON only, at most 7,000,000 raw body bytes before parsing. Other
endpoint limits remain unchanged. `media_write=true` means this creation-only
operation and its original-operation settlement; it does not authorize replacing,
deleting or updating an existing image.

The exact `np-media-upload-request-v1` fields are `schema`, `action=upload-image`,
`site`, `actor`, positive selected `post`, `operation_id`, `expected_epoch`,
`expected_revision`, complete native `base`, `mime`, `length`, `sha256` and
canonical base64 `bytes`. The original SHA256 request hash is Snapshot canonical
encoding of the validated metadata object with only `bytes` omitted. Actual
decoded bytes must match that length/SHA256/MIME. Unknown fields, filenames,
paths, URLs and noncanonical base64 refuse. No original filename or Vault path
is sent or stored. Input is at most 5 MiB or the smaller current core upload
limit, at most 8,192 pixels per dimension and 4,194,304 total pixels.

Current original-article edit permission and `upload_files` are required;
publication permission is not. The existing transaction permission authority,
original author, persistent epoch/revision and current full native base are
rechecked. Unmanaged supported posts use epoch/revision zero. Uploading never
adopts work, changes the parent body, publishes, renews source correspondence or
consumes a preview ticket. Creating a new image makes no global negative
reference decision and does not bypass existing media-maintenance guards.

The existing actor/operation unique row is committed as pending before any
upload-directory/file/attachment effect. If that commit is uncertain, file work
does not begin. Only the request which inserted that reservation may enter the
second transaction. It locks the same row, rechecks pending/current authority
and holds the lock throughout file work and final COMMIT/ROLLBACK, using the
non-reconnecting connection. Repeated requests return the original completed
media result or pending; they never repeat a file stage.

Core `wp_upload_bits` uses a generated server filename. The actual original
file length/SHA256 are checked before transformations and the core image editor
must decode it. Core attachment/metadata APIs may create, scale or rotate image
files. Snapshot then verifies every declared candidate and original-image file,
with its existing per-file and aggregate budgets. The full resulting manifest
is independently bound; the primary resulting image is not claimed to preserve
the original input bytes after a core transformation.

`np-media-upload-result-v1` contains `schema`, `action=upload-image`, `site`,
`actor`, `post`, `operation_id`, `request_hash`, original metadata `request`,
assigned `attachment`, `reference=notepress-media:<ID>`, complete `media` and
`media_digest=np-media-upload-v1:sha256:<digest>`. A unique exact
`_notepress_upload` provenance record on that attachment cross-links the
site/actor/parent/operation/hash/assigned ID and manifest. Original-operation GET
reconstructs the request digest and checks that independent link under current
article/upload permissions; missing, duplicate or corrupt provenance refuses.
It returns historical accepted media, not a claim that those files are still
currently usable. Work preparation and preview validate current media afresh.

Filesystem effects are not rolled back by SQL. A failed or interrupted file
stage retains the original pending reservation and any orphan/partial files.
An error or missing response is not permission to upload again or create a
replacement. `GET /posts/{id}/operations/{operation_id}?request_hash=...` stays
read-only and is the original-result lookup.

An author may explicitly end that original intent using
`POST /posts/{id}/media-abandon` with exact `np-media-abandon-request-v1` fields
`schema`, `site`, `actor`, `post`, `operation_id`, `request_hash`. Under current
article/upload permissions it locks the same unique row. If completed, it
returns the same validated original media success or abandoned result. Existing
pending requires a valid original metadata projection/hash before settlement.
If absent, it first inserts that identity/hash and commits an irreversible
same-operation fence; a delayed original POST must observe it before file work.
Absence alone never proves closure. A corrupt or unrelated operation refuses.

The independent `np-media-abandoned-result-v1` fields are `schema`,
`action=abandon-upload`, `site`, `actor`, `post`, `operation_id`, `request_hash`,
`attachment=null`, `files_may_remain=true`. It means this operation has no
committed attachment and cannot later create one. It does not assert receipt or
validation of missing upload metadata, no file effects, deleted files or generic
filesystem rollback. It is not the existing `not-committed` result. Settlement
is repeatable without a new operation ID or second journal. COMMIT confirmation
loss and lock timeout remain unknown until the original GET confirms a result.
There is no automatic retry, orphan deletion, replacement or author CLI
requirement.

### Author image controls

The existing selected-post writing page offers a single-file PNG/JPEG picker and
explicit upload-and-insert action. Selection alone has no upload effect. The
page supplies the current actor's `upload_files` observation separately from
service availability; missing permission disables upload and refuses before
reading a file or persisting a new journal. The server remains authoritative for
permission changes after page load.

The selected article's existing eight-field journal/Web Lock now accepts
`upload-image`. Image bytes, metadata bodies, names and paths are not persisted
in it. Every upload or explicit settlement is resolved through the original GET;
media never uses the generic original-request resend button. Unknown outcomes
retain that original record and block competing article writes.

An unchanged live upload-and-insert intent appends only the verified canonical
reference to current Markdown after exact result lookup. Intervening edits or
cold recovery retain the current input and require explicit insertion of the
verified image. The exact confirmed record is then cleared under the same lock;
an already-present exact Markdown reference is not appended again if local
record removal previously failed. This does not save or publish the text, and
it invalidates old preview eligibility. Completed attachment data remains in
WordPress before its reference is saved.

Explicit ending uses the original identity/hash and still requires GET
confirmation. A completed upload remains available for explicit insertion; an
abandoned result clears only its exact record and requires a fresh article check.
There is no automatic re-upload, orphan cleanup, replacement or extra journal.

The associated-note handback lists local PNG/JPEG files before the author
confirms upload and save. The desktop uses the same selected-article media
endpoint and journal slot for each unique image digest. It records the verified
attachment ID by original image digest in the note association before
acknowledging each upload. Uploads use the reviewed draft revision and leave it
unchanged. Only the guarded work save advances the revision. The desktop
rewrites the outgoing Markdown while preserving the note and attachment files.
A partial failure stops before save. Original-operation lookup can recover the
attachment, and a new handback confirmation reuses verified attachments. If the
author explicitly ends the pending upload, the original settlement must be
verified before another confirmation can start a new upload.

## Desktop paired transport

The desktop paired client verifies the core authenticated author against the
NotePress actor, the controlled protocol and required capability/version fields,
and the available internal renderer. The configured HTTPS origin and installation
path remain fixed. For this first client slice, `site.home_url` must exactly equal
that configured base with one trailing slash, and `site.id` must match the SHA-256
of the original home URL string. Split home/API installation paths are refused.
Legacy null `fingerprint`, `content` and `render` discovery slots do not replace
the dedicated work, preparation, preview and operation versions.

Request hashing follows the server's Snapshot canonical encoding, including
quoted integer values, LF normalization, explicit control-byte escapes and
ASCII object-key ordering. Field types are checked separately before writes;
canonical equality between a number and its string representation does not
authorize a different typed request. Media request hashing excludes `bytes`,
while upload dispatch separately verifies canonical base64, length and SHA-256.

Preparation may derive only the work schema and complete-content digest. The
returned request must preserve the original frozen input, and its computed
request hash must match. Its operation ID must retain both its type and value
before canonical comparison. Every controlled write requires that original request
and its expected hash; the client does not recalculate a changed request into a
newly authorized intent. Responses and recovery reads remain bound to the original
site, actor, post, operation and hash. An unverified write acknowledgement is an
unknown outcome, never a rollback receipt or an automatic retry.

This transport module alone does not supply a host writing workflow, migrate
associations or journals, import notes, or grant preview/publication eligibility.
The limited host recovery integration below does not enable those workflows.

### Desktop paired operation journal

The paired desktop journal uses a separate `np-desktop-journal-v1` metadata
file for each exact site ID and actor, within the Vault's plugin journal
directory. Legacy journal files and hashes are not migrated into a shared
baseline. The envelope has `schema`, `site`, `actor`, monotonic local
`generation`, and `slot`. A null slot permits a new explicitly authorized intent.

An occupied slot has `state`, `intent`, and `receipt`. Its intent contains only
`action`, `post`, `operation_id`, `request_hash`, hashed `note_id`, and
`local_representation_hash`. No source, request body, title, credentials or raw
Vault path is stored. The caller must await durable reservation before sending
the original paired write; a pending or confirmed slot cannot be replaced by
another note or operation.

`withLock` holds an exclusive Web Lock for the canonical local directory,
site and actor across the caller's operation. Contention refuses immediately.
Lease calls serialize, and every started asynchronous call drains before lock
release, even when the caller omits an await or throws. Further calls after the
callback settles refuse. Missing Web Locks disables mutation. Files use an
exclusive same-directory temporary file, fsync, prior-byte recheck, atomic
rename and exact readback; unsafe directories/files, corruption or incompatible
schemas refuse. The lock covers one Obsidian application profile, not separate
profiles, machines or synchronized copies.

Recovery freshly verifies the configured identity and performs only the original
operation GET, or the original global creation GET for post zero. There is no
write/replay method in this journal. Missing results, errors and mismatched
bindings remain pending. Results must match the action-specific current result
schema. Successful creation returns a positive post ID; a not-committed creation
keeps post zero. An abandoned upload retains its original upload intent while
accepting only the original operation's `np-media-abandoned-result-v1` with
`action=abandon-upload`, null attachment and `files_may_remain=true`.

A confirmed receipt contains only `schema`, actual `post`, `outcome`
(`committed`, `not-committed`, or `abandoned`) and the SHA-256 of the verified
result's JSON encoding. The complete result is returned transiently, not stored.
It is a historical result, not current work or preview qualification. The caller
must finish and verify its checkpoint/association before acknowledging the exact
confirmed-envelope digest. Acknowledgement writes a null slot with a new local
generation. It cannot clear a pending or changed record.

The desktop host now constructs a main-Window-owned paired runtime without
network activity on load. An explicit pending-operation command or preview
button probes the configured site/actor and reads this separate journal; an
occupied slot is recovered under its Web Lock through the original operation
GET. Recovery does not depend on an active Markdown note. Full results remain
transient; the UI reports only a short outcome. The standalone recovery
command retains the confirmed record. The associated-note flow completes the
verified save or publication checkpoint before acknowledging its own record.

The candidate's old publishing, status-reconciliation and association-restoration
entry points refuse, including direct controller calls; local preview remains
available. No unavailable paired capability falls back to the old writer.
Settings, selection, owner-window invalidation and unload abort or invalidate
the host call and prevent later recovery dispatch/UI results. An already-started
journal confirmation can still settle durably; cancellation is not rollback.
The paired associated-note flow is documented with the selected-article
contract. Isolated native acceptance of the standalone recovery covers
multiple-window lock/file protection with a SIMULATED network, and separately
real WordPress HTTPS original-operation recovery and repeated reads with
restricted site trust. A further new application process loaded the retained
confirmed journal through the ordinary runtime and journal, recovered the
original operation once, and preserved the exact record bytes and receipt.
This journal cold-recovery check used a newly configured test credential; it
does not establish secret persistence across restarts, a user checkpoint or the
complete paired author workflow.

Selection invalidation also applies to changing the active workspace leaf.
An action started while focus changes into a preview leaf may become stale;
select the intended leaf before starting, or use the ordinary recovery command
without switching leaves. A stale read does not authorize a new write; keep the
existing journal intact.

The separate `test/fixtures/paired-host-native-entry.js` build adds isolated
SIMULATED controls around the same runtime and journal for native acceptance.
The HTTPS fixture factory supports separately bound test builds. Neither is the
normal entry or a release package. Synthetic completion records and
acknowledgement cannot serve as a user checkpoint, and test credentials,
certificates, machine paths and runtime evidence are not part of the normal
build.
