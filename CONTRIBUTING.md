# Contributing

This repository develops paired NotePress plugins for WordPress and desktop Obsidian, with a single-author workflow. The published 0.2.0 release remains the one-way Obsidian plugin. The WordPress development candidate includes shared drafts, controlled writes, an author editing interface, restricted preview, same-post publishing, media and operation recovery.

The desktop development host supports explicit operation recovery and explicit article selection with read-only remote checks. Native window/file protection, real HTTPS recovery, journal recovery in a new application process and the selected-article read path have passed their scoped acceptance. Publication, association, common-baseline and note-writeback paths remain closed; the complete paired workflow is unfinished. See [docs/protocol.md](docs/protocol.md) for implemented behavior and limits. The repository is currently private. Contributions are reviewed by the repository owner; external pull requests are not part of the current workflow.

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
```

Install dependencies separately on each operating system. Tests need Git, OpenSSL and a Node.js version with `node:test`. `OPENSSL_BIN` and `WORDPRESS_TEST_SCRATCH` can select the OpenSSL binary and transport fixture storage.

`npm run build` is intentionally strict: `package.json`, `package-lock.json`, `manifest.json`, `versions.json` and the pinned dependency versions must agree, and `build.mjs` carries the expected version constants. A version bump touches all of them.

Dependabot opens monthly pull requests for npm and GitHub Actions, but a dependency bump is not a version bump: update the matching constants in the `EXPECTED` block of `build.mjs` in the same pull request, otherwise the build fails by design.

The commands above cover the existing Obsidian product. WordPress checks and packaging have their own entry points documented with the implemented server slice; an Obsidian build alone does not verify either the server or cross-platform behavior. Do not use a real author's vault, production site or real articles for synthetic testing.

## Licensing and dependencies

NotePress is licensed under `GPL-3.0-or-later`; see [LICENSE](LICENSE). Contributions must be compatible with that license. Third-party material keeps its own license and notices; do not relabel it as project-owned GPL code. Record actual dependencies in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) and preserve their required notices in distributions.

The notice file records the locked direct JavaScript dependencies and the complete bundled PHP runtime inventory. The WordPress build verifies its Composer lock and per-file dependency lock and includes CommonMark, WikiTexVC, their source and applicable licenses/notices. Before distributing a new package, check everything actually included and provide access to its corresponding source. The current three-file Obsidian packaging does not yet perform that license packaging.

## Pull requests

1. Use the latest accepted `main` as the baseline for a task branch. Keep one independently reviewable and recoverable delivery per branch; internal implementation steps and ordinary fix rounds do not each need a new branch or PR.
2. Reproduce a real defect before fixing it, then add a test that fails without the fix.
3. Fill in `.github/PULL_REQUEST_TEMPLATE.md`. Name the verification layer you actually ran and the layers you did not.
4. Keep a pull request in draft while acceptance required for that delivery is pending. Name any native Obsidian, real WordPress HTTP, hosted or author checks that are required or inapplicable.
5. `package (ubuntu-24.04)` and `package (windows-2022)` must pass; `main` requires them and accepts no force push.

Use an issue for a delivery with explicit completion conditions, and reuse it for implementation, fixes and the acceptance needed for that delivery. Track a different result separately rather than continually expanding the original conditions. A parent issue, when needed, holds a short dependency checklist rather than per-round execution logs. Private workspace maintenance does not require a public issue or PR.

Review follows risk: ordinary changes need focused checks and the maintainer's diff/evidence review; complex persistence, concurrency, security or cross-component contracts may need independent review. Recheck only the affected part after fixes. Moving an already reviewed candidate into a PR does not require the same review again. After merging, inspect the exact branch tip, merged PR and any active worktree before removing the task branch.

## Verification layers

Local checks, synthetic TLS, real WordPress HTTP, the native Obsidian host, an author click, a hosted site and the production theme are separate layers. Report them separately; never present one as evidence for another.

## Commits and releases

Conventional-ish prefixes are used in history (`feat:`, `fix:`, `docs:`, `test:`, `ci:`, `chore:`). Release tags use bare numeric semantic versions such as `0.2.0` (no `v` prefix). Keep `build.mjs`, `package.json`, both `package-lock.json` version fields, `manifest.json` and `versions.json` synchronized. The existing Obsidian workflow prepares a new GitHub Draft only; it never publishes or updates an existing release. It uploads and verifies five assets: `main.js`, `manifest.json`, `styles.css`, `notepress.zip` and `SHA256SUMS.txt`. A maintainer must review and manually publish the Draft as a separate approval step.

Paired releases require both install packages, their metadata, protocol/capability compatibility checks, checksums and exact download readback. Extend the release workflow and license packaging before claiming that paired distribution is supported. Do not change old release assets or publish a development WordPress ZIP as a complete paired product.
