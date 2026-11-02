## What and why

<!-- What changes, and why this is the right slice. Keep it to a few lines. -->

## Scope boundary

- [ ] The change follows the direction in `README.md`: single author, one NotePress plugin on WordPress and one on desktop Obsidian.
- [ ] No extra plugin, custom theme, second browser approval, CLI/SSH, Composer, Node/Astro, Python, WSL or always-on bridge is introduced as an author requirement.


## Verification

Check only what actually ran for this change; name skipped or inapplicable checks. Use focused checks where sufficient. Do not present one verification layer as another.

- [ ] Reproduced a real defect before fixing it (bug fixes only)
- [ ] `npm test`
- [ ] `npm run build` (Obsidian plugin and ZIP)
- [ ] `npm run build:wordpress` (WordPress plugin ZIP)
- [ ] Real WordPress core integration (name the exercised behavior)
- [ ] Real HTTP authentication / native Obsidian GUI / WordPress UI / author click (name the layers actually exercised)
- [ ] Not covered or inapplicable (name it): synthetic TLS / core integration / HTTP / UI / author click / hosted site / production theme

Paste the actual command output or evidence path. New behavior without a matching test is not complete.

## Risk and rollback

- [ ] Publication intent, journal contents, credential handling and readback rules are unchanged, or the change is described here.
- [ ] Failure, indeterminate write and blocked-publication paths stay blocked; nothing new retries, adopts or silently publishes.
- [ ] Rollback or revert is straightforward if this turns out wrong in acceptance.

## Privacy and secrets

- [ ] No credential, application password, cookie, nonce, vault path, database, real article or private runtime evidence is included.
- [ ] No `Authorization` header or password appears in a URL, log, receipt, fixture or test snapshot.
