# Contributing

This repository develops paired NotePress plugins for WordPress and desktop Obsidian, with a single-author workflow. The published 0.2.0 release remains the one-way Obsidian plugin. The WordPress development candidate includes shared drafts, controlled writes, an author editing interface, restricted preview, same-post publishing, media and operation recovery.

The desktop development host supports explicit operation recovery and explicit article selection with read-only remote checks. Publication, association, common-baseline and note-writeback paths remain closed; the complete paired workflow is unfinished. Start with the [architecture](docs/architecture.md) for module and data ownership, and the [protocol](docs/protocol.md) for implemented behavior and limits. The repository is currently private. Contributions are reviewed by the repository owner; external pull requests are not part of the current workflow.

## Ground rules

- The direction in `README.md` is one NotePress plugin on each platform, without another community plugin, custom theme, second browser approval, CLI/SSH, Composer, Node/Astro, Python, WSL or an always-on bridge as an author requirement. Development tools are not installation prerequisites.
- Keep the published Obsidian release and incomplete paired implementation clearly distinguished. Follow [docs/protocol.md](docs/protocol.md) for implemented server behavior; do not silently fall back to old body overwrites when paired support is missing or incompatible.
- Never commit credentials, application passwords, cookies, nonces, vault absolute paths, databases, generated install files or private runtime evidence. Plugin settings store a secret reference only.
- Do not repeat an indeterminate publication to test it. Unknown create or media outcomes stay blocked until a human checks the exact remote state.

## Working locally

```bash
npm ci --ignore-scripts --no-audit --no-fund
npm test
npm run build
npm run build:wordpress
```

Install dependencies separately on each operating system. Tests need Git, OpenSSL and a Node.js version with `node:test`. `OPENSSL_BIN` and `WORDPRESS_TEST_SCRATCH` can select the OpenSSL binary and transport fixture storage.

`npm run build` is intentionally strict: `package.json`, `package-lock.json`, `manifest.json`, `versions.json` and the pinned dependency versions must agree, and `build.mjs` carries the expected version constants. A version bump touches all of them.

Dependabot opens monthly pull requests for npm and GitHub Actions, but a dependency bump is not a version bump: update the matching constants in the `EXPECTED` block of `build.mjs` in the same pull request, otherwise the build fails by design.

The commands above run Node tests and build both install packages. They do not run the guarded WordPress-core integration scripts in [wordpress/tests](wordpress/tests); see the [WordPress development guide](wordpress/README.md). An Obsidian build alone does not verify the server or cross-platform behavior. Do not use a real author's vault, production site or real articles for synthetic testing.

## Verification by change

Choose checks for the changed behavior and its risks before implementing. Keep
acceptance conditions fixed for a delivery; later product goals do not become
new requirements for an already accepted result.

| Change | Necessary checks |
| --- | --- |
| Documentation only | Local links/anchors, accurate source references and `git diff --check`; no product rebuild or native rerun |
| Localized JS fix | Reproduce the defect, run the affected tests; reuse unchanged integration evidence |
| Cross-module behavior or packaging | One matching regression/build after the candidate stabilizes; required Linux/Windows CI |
| Persistence, concurrency, protocol or security | Target the new failure risk, review the contract, then run only the real integration needed to establish it |
| WordPress runtime behavior | Applicable guarded core integration; actual HTTPS/native UI only when those boundaries changed or remain materially uncertain |

Once matching checks pass, stop. Repeat or broaden only for changed inputs, an
actual failure or a specific unresolved risk. Do not add a diagnostic framework
or require every possible native race as a prerequisite for ordinary work.
Official APIs and their supported limits are the starting point; local probes
answer a concrete gap rather than replace the documented contract.

The two required `package` jobs keep their names for every PR. A nonempty
documentation-only merge diff takes a lightweight patch check without dependency
installation, tests or builds. The allowlist covers the two READMEs,
CONTRIBUTING, SECURITY, Markdown under `docs/`, and Markdown issue/PR templates.
Unknown files, unavailable diff information and workflow changes run the full
path. Packaged notices, WordPress `readme.txt`, dependencies and build inputs
are product changes. Main pushes and manual runs use the full path when the
workflow is triggered. This classification does not replace a maintainer's
documentation review.

## Licensing and dependencies

NotePress is licensed under `GPL-3.0-or-later`; see [LICENSE](LICENSE). Contributions must be compatible with that license. Third-party material keeps its own license and notices; do not relabel it as project-owned GPL code. Record actual dependencies in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) and preserve their required notices in distributions.

The notice file records the locked direct JavaScript dependencies and the complete bundled PHP runtime inventory. The WordPress build verifies its Composer lock and per-file dependency lock and includes CommonMark, WikiTexVC, their source and applicable licenses/notices. Before distributing a new package, check everything actually included and provide access to its corresponding source. The current three-file Obsidian packaging does not yet perform that license packaging.

## Starting work

1. Fetch `origin`, check the worktree and start from the agreed `main` revision or the existing delivery branch. Preserve unfinished changes and identify who owns them.
2. Agree on the user-visible result, the relevant entry point and how to tell the work is complete. Small fixes can use the task conversation. Features, protocol changes and architecture changes also need a clear data boundary and acceptance examples before implementation.
3. Use the simplest implementation that satisfies those examples. When handing off work, give the implementation owner the baseline, expected result, edit scope and verification. Keep one writer per checkout. Add an independent review when the risk calls for a separate judgment.

Keep shared usage, architecture and protocol knowledge in their existing documents. Use an existing Issue or PR for shared decisions and verification results. `.local/CURRENT.md` can hold the current owner, decisions and next action when work spans sessions. Shared commands and builds must work without local files.

## Pull requests

- Use one branch and PR per independently reviewable delivery. Reproduce a reported defect and add regression coverage when existing tests would miss it.
- Use the [PR template](.github/PULL_REQUEST_TEMPLATE.md) to record the result, checks and material gaps. Keep the PR in draft while required acceptance is pending. Reuse checks that still apply to the candidate.
- Both `package (ubuntu-24.04)` and `package (windows-2022)` must pass before merging. Verify the merged result before retiring a task branch or worktree.

## Commits and releases

Conventional-ish prefixes are used in history (`feat:`, `fix:`, `docs:`, `test:`, `ci:`, `chore:`). Release tags use bare numeric semantic versions such as `0.2.0` (no `v` prefix). Keep `build.mjs`, `package.json`, both `package-lock.json` version fields, `manifest.json` and `versions.json` synchronized. The existing Obsidian workflow prepares a new GitHub Draft only; it never publishes or updates an existing release. It uploads and verifies five assets: `main.js`, `manifest.json`, `styles.css`, `notepress.zip` and `SHA256SUMS.txt`. A maintainer must review and manually publish the Draft as a separate approval step.

Paired releases require both install packages, their metadata, protocol/capability compatibility checks, checksums and exact download readback. Extend the release workflow and license packaging before claiming that paired distribution is supported. Do not change old release assets or publish a development WordPress ZIP as a complete paired product.
