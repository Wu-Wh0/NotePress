## What and why

<!-- Describe the concrete trigger and resulting behavior. Link the delivery issue when one exists. A PR covers an independently reviewable and recoverable delivery, not each internal task or fix round. -->

## Verification

State the candidate checked, the commands and outcomes, and any missing or inapplicable checks. For bug fixes, identify the reproduction and regression. Reuse valid checks on unchanged inputs; rerun only for changed inputs, failures or specific unresolved concerns.

Distinguish local tests, synthetic TLS, real WordPress core/HTTP, native Obsidian windows, WordPress UI and author acceptance. A build or static review does not prove runtime acceptance. Summarize results and link repository checks; keep private runtime evidence and machine paths out of the PR.

## Boundaries and recovery

- [ ] The change follows the single-author paired product boundary in `README.md`; ordinary authors need no extra plugin, custom theme, browser approval or external runtime.
- [ ] Changes to publication intent, journals, permissions, conflict/unknown-result handling and recovery are described; remaining limitations and a practical revert/recovery path are stated.
- [ ] No credential, application password, cookie/nonce, private Vault path, real article, database or private runtime evidence is included.
