---
name: exact-evidence
description: >-
  Makes every claim about test results, "fails without the fix", "pre-existing
  failure", "renders the same", "safe" or "CI is green" rest on the exact
  artifact it is about, never on a trimmed, retyped or approximated copy, and
  never on a run that did not use the tree under test. Use it before writing or
  editing any PR body, commit message, changelog entry or reply that states
  what a test, a version or a browser did, and whenever you are about to say
  "the old code fails N of M tests" or "this also fails on the base".
---

# exact-evidence

## Why this exists

A pull request body said "the 1.7.2 function fails six of its seven tests". That number came from
a hand-trimmed copy of the old function, a few lines shorter than the released one. The released
code was never run. It happened to be right, and it was checked properly only after a reviewer
pushed back. Another time a test "failed on the base too" and was reported as a pre-existing bug;
the cause was two worktrees sharing one `vendor/` directory, so the HTTP subprocess had run a
different checkout and written its log lines there. A claim is not evidence because it sounds
right, or because the result came out as expected.

Both are the same mistake: the claim described an artifact that was not the one measured.

## The rules

1. **Measure the artifact itself.** For anything about an old or released version, take it from git
   (`git show <tag>:<path>`), whole and unedited. Do not retype, trim, paraphrase, reformat or
   "simplify" it, not even to make a harness easier. If the harness cannot run the real code, fix
   the harness. `run-against-ref.sh` (below) swaps the real file in and restores it.
2. **Run in the tree under test.** One worktree per branch, each with its own `vendor/` (never a
   symlink or shared directory), and its own `ipconfig.php`. Confirm that a failure's file paths
   point into the worktree you meant. A result from another tree proves nothing about this one.
3. **Isolate before you blame the environment.** "Pre-existing" and "environmental" are claims
   too: reproduce on a clean checkout of the base with its own dependencies, or do not say it.
4. **Watch it fail for the stated reason.** Read the failure message, not only the red count. A
   test that fails because a stub threw is not the same claim as "the bug is detected".
5. **A number needs its command.** "Fails six of seven", "four failures", "CI green" are each
   backed by an output you saw in this session, for this commit. After any amend, rebase, reword or
   force-push, the earlier numbers are stale: rerun or drop them.
6. **Say what was checked, and no more.** "Checked in Chromium 1xx with this markup" is a claim you
   can keep. "Safe" is not. State what a mechanism blocks and what it does not (a sandbox blocks
   DOM access and scripts; it does not block requests or navigation inside the frame).
7. **Words in the PR are as binding as code.** Changelog entries, commit messages and PR bodies are
   reviewed like code. A reviewer correcting a sentence is a defect to fix in every place the
   sentence was copied (changelog, commit message, every twin PR), then re-verified.

## Procedure before you write the claim

1. List each factual statement you are about to make (counts, "same as", "fails without", "does not
   block", versions, who authored what).
2. For each, name the artifact and the command that measures it.
3. Run it now, in the tree under test. Paste the evidence header and the decisive output lines
   into your notes.
4. Write the claim with the numbers from that output and the scope that was checked.
5. After any later change to the branch, redo steps 3 and 4 for the claims it can affect.

## run-against-ref.sh

Runs a command with one file replaced by its exact content at a git ref, then restores it. The first
line it prints is the evidence header: ref, path, commit, sha256, and whether the file really differs.

```bash
# the released function against the new tests, from the repository root
.claude/skills/exact-evidence/run-against-ref.sh \
  --ref v1.7.2 --file resources/assets/core/js/scripts.js --ref-file assets/core/js/scripts.js \
  -- node --test tests/js/email-template-preview.test.js
```

It refuses a file with uncommitted changes, refuses an unknown ref or path, and says plainly when
the swap changed nothing. Swapping a whole file can break unrelated code in it; if the tests fail
for that reason, say so rather than counting them as detection.

## Evidence block for PR bodies

Keep it short and tied to commands:

```
Verified against: <ref or commit>, <tool and version>
- old code: run-against-ref.sh --ref v1.7.2 ... -> 1 pass, 6 fail (tests 1-5 and 7 fail; test 6 passes)
- fixed code: <command> -> OK (7 tests)
- not checked: <what you did not run>
```

## When a claim turns out wrong or imprecise

Say so in the same message, name the correct figure, fix every copy (body, changelog, commit message,
twins), and rerun the check that exposed it. Do not defend the earlier wording.
