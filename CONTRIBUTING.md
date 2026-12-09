# Contributing

This repository develops paired NotePress plugins for WordPress and desktop Obsidian, with a single-author workflow. Paired releases start at 0.3.0 and include shared drafts, controlled writes, an author editing interface, restricted preview, same-post publishing, media and operation recovery. The 0.2.0 release remains available for the one-way Obsidian workflow.

The desktop plugin supports article import and association, guarded handback, remote preview and qualified same-ID publication. It can recover the original result of an uncertain write. Start with the [architecture](docs/architecture.md) for module and data ownership, and the [protocol](docs/protocol.md) for implemented behavior and limits. The repository owner reviews contributions.

## Ground rules

- The direction in `README.md` is one NotePress plugin on each platform, without another community plugin, custom theme, second browser approval, CLI/SSH, Composer, Node/Astro, Python, WSL or an always-on bridge as an author requirement. Development tools are not installation prerequisites.
- Use matching paired packages and follow [docs/protocol.md](docs/protocol.md) for implemented server behavior. When paired support is missing or incompatible, stop the paired write and explain what the author needs to update.
- Never commit credentials, application passwords, cookies, nonces, vault absolute paths, databases, generated install files or private runtime evidence. Plugin settings store a secret reference only.
- Do not repeat an indeterminate publication to test it. Unknown create or media outcomes stay blocked until a human checks the exact remote state.

## Working locally

```bash
npm ci --ignore-scripts --no-audit --no-fund
npm test
npm run build
npm run build:wordpress
```

Install dependencies separately on each operating system, including WSL and Windows; do not share `node_modules` across them. Tests need Git, OpenSSL and a Node.js version with `node:test`. `OPENSSL_BIN` and `WORDPRESS_TEST_SCRATCH` can select the OpenSSL binary and transport fixture storage.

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
installation, tests or builds. The allowlist covers the two root READMEs,
`wordpress/README.md`, AGENTS, CONTRIBUTING, SECURITY, Markdown under `docs/`,
and Markdown issue/PR templates.
Unknown files, unavailable diff information and workflow changes run the full
path. Packaged notices, WordPress `readme.txt`, dependencies and build inputs
are product changes. Main pushes and manual runs use the full path when the
workflow is triggered. This classification does not replace a maintainer's
documentation review.

## Licensing and dependencies

NotePress is licensed under `GPL-3.0-or-later`; see [LICENSE](LICENSE). Contributions must be compatible with that license. Third-party material keeps its own license and notices; do not relabel it as project-owned GPL code. Record actual dependencies in [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md) and preserve their required notices in distributions.

The Obsidian build includes `LICENSE` and appends bundled runtime licenses to `THIRD_PARTY_NOTICES.md`. The WordPress build verifies its Composer lock and per-file dependency lock and includes CommonMark, WikiTexVC, their source and applicable licenses and notices. For each distribution, provide access to the corresponding source from the tagged commit and locked dependencies.

## Starting work

1. Fetch `origin`, check the worktree and start from the agreed `main` revision or the existing delivery branch. Preserve unfinished changes and identify who owns them.
2. Agree on the user-visible result, the relevant entry point and how to tell the work is complete. Small fixes can use the task conversation. Features, protocol changes and architecture changes also need a clear data boundary and acceptance examples before implementation.
3. Use the simplest implementation that satisfies those examples. When handing off work, give the implementation owner the baseline, expected result, edit scope and verification. Keep one writer per checkout. Add an independent review when the risk calls for a separate judgment.

Keep shared usage in the README, module and data ownership in [architecture](docs/architecture.md), and interface contracts in [protocol](docs/protocol.md). Use an existing Issue or PR for shared decisions and verification results. The repository root is the source checkout. Local private material and handoffs may live outside it; find the applicable handoff before resuming work and check its date and paths against the current checkout. If used inside a checkout, `Workspace/` and `worktree/` are ignored. Shared commands and builds must work without them.

## Pull requests

- Use one branch and PR per independently reviewable delivery. Reproduce a reported defect and add regression coverage when existing tests would miss it.
- Use the [PR template](.github/PULL_REQUEST_TEMPLATE.md) to record the result, checks and material gaps. Keep the PR in draft while required acceptance is pending. Reuse checks that still apply to the candidate.
- Both `package (ubuntu-24.04)` and `package (windows-2022)` must pass before merging. Verify the merged result before retiring a task branch or worktree.

## Commits and releases

Release tags use bare numeric semantic versions such as `0.3.0`. Keep `build.mjs`, `package.json`, both `package-lock.json` version fields, `manifest.json`, `versions.json`, and the WordPress plugin and readme versions synchronized. The release workflow prepares a new GitHub Draft with both install ZIPs, the standalone Obsidian files, licensing notices and `SHA256SUMS.txt`. It checks the downloaded bytes against the uploaded assets. A maintainer reviews and publishes the Draft separately.

Before tagging a paired release, verify a fresh install of both packages, the Obsidian upgrade from the published version, and the matching WordPress capabilities through an isolated HTTPS site. Moving from `0.2.0` changes the author's publishing entry to the paired article view. A compatible WordPress plugin and a valid work draft are needed for that flow. Keep old release assets intact.
