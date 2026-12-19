# CLAUDE.md — InvoicePlane Development Guide

InvoicePlane is a self-hosted, open-source invoicing app built on **CodeIgniter 3** with HMVC
(`application/modules/`). It is **not** a Laravel application — there is no Artisan CLI, no
Eloquent ORM, and no `.env` file. Configuration lives in `ipconfig.php`.

## Quick-start mental model

| Concept               | CI3 / InvoicePlane pattern                                                  |
|-----------------------|-----------------------------------------------------------------------------|
| Controller base       | `Admin_Controller` (auth required) · `Guest_Controller` · `Base_Controller` |
| Model                 | Extends `MY_Model` → `Response_Model`; Query Builder only — no raw SQL      |
| View output           | `html_escape($v)` / `htmlsc($v)` everywhere — never bare `echo $v`          |
| Helper loading        | `$this->load->helper('name')` (never `require`)                             |
| Input                 | `$this->input->post()` / `->get()` — never `$_POST` / `$_GET` directly      |
| Config                | Constants in `ipconfig.php` via `env()` helper; not `.env`                  |

## Non-negotiable security rules

These are documented fully in `AGENTS.md` and `.junie/guidelines.md`. Short form:

1. **No raw `$_SERVER['HTTP_REFERER']`** — use `get_safe_referer()` from `security_helper.php`.
2. **No filesystem scanning for templates** — use the `ALLOWED_*_TEMPLATES` constants in
   `Mdl_Templates` (prevents RCE).
3. **Sanitize before every `log_message()` call** — use `sanitize_for_logging()` or
   `hash('sha256', $value)` for sensitive data (prevents log injection / CWE-117).
4. **Validate every filename** — use `validate_safe_filename()` and
   `validate_file_in_directory()` before any filesystem operation on user-supplied names.
5. **`cookie_httponly` must stay `true`** — session cookies must not be accessible to JS.
6. **CSRF** — every state-changing POST form must include `<?php _csrf_field(); ?>` and the
   controller must call `ensure_valid_post_request()` or `verify_csrf_token()`.
7. **Never `mb_strlen` / `mb_substr` on binary data** (Cryptor / ciphertext).

## SOLID / DRY principles applied here

- **Single Responsibility**: one helper file per concern (`file_security_helper.php`,
  `security_helper.php`, `template_helper.php`).
- **Open/Closed**: extend `MY_Model` / `Response_Model` — don't edit base classes for
  module-specific behaviour.
- **Early returns**: preferred over deep nesting (see existing controllers as reference).
- **DRY**: if the same sanitization / validation logic appears in ≥ 3 places, extract it
  to the appropriate helper and write a unit test.

## Key helper functions (do not reinvent)

| Function                         | File                        | Purpose                            |
|----------------------------------|-----------------------------|------------------------------------|
| `sanitize_for_logging()`         | `file_security_helper.php`  | Strip `\r\n` before log_message()  |
| `hash_for_logging()`             | `file_security_helper.php`  | SHA-256 hash for sensitive values  |
| `validate_safe_filename()`       | `file_security_helper.php`  | Path-traversal + null-byte check   |
| `validate_file_in_directory()`   | `file_security_helper.php`  | Realpath directory confinement     |
| `sanitize_filename_for_header()` | `file_security_helper.php`  | CRLF-safe Content-Disposition      |
| `get_safe_referer()`             | `security_helper.php`       | Open-redirect-safe referer URL     |
| `verify_csrf_token()`            | `security_helper.php`       | Timing-safe CSRF check             |
| `validate_template_name()`       | `template_helper.php`       | Static-whitelist template check    |
| `sanitize_email_template_html()` | `html_sanitizer_helper.php` | HTML Purifier for email bodies     |

**IDOR guarding for invoices/quotes**: there is no shared `user_has_invoice_access()` /
`user_has_quote_access()` helper. Guest controllers instead scope every query inline with
`where_in('client_id', $this->user_clients)` and/or `url_key` matching — follow that same inline
pattern in new guest-facing code rather than inventing a wrapper function.

## Code style

- PSR-12 enforced by `vendor/bin/pint` (config: `pint.json`).
- Method names: `snake_case`; test methods: `it_<snake_case>` with `#[Test]`.
- No comments unless the *why* is non-obvious.

## Testing & Code Quality

Before pushing:
```bash
php -l application/**/*.php   # Syntax check (finds parse errors)
vendor/bin/phpunit            # run all tests
vendor/bin/pint               # fix code style
vendor/bin/phpstan analyse    # static analysis
```

**CRITICAL:** `php -l` must be run before any push to prevent parse errors in GitHub Actions. The workflow `.github/workflows/php-lint.yml` will block commits with syntax errors, so catch them locally first. This catches issues like embedded `<?php` tags in comments that confuse the lexer.

**CRITICAL Docker test gotcha:** the PHPUnit parent process connects to MariaDB using the `DB_*` environment variables you pass to `docker exec`, but the request subprocess (which performs the actual HTTP request) connects using `ipconfig.php` — it deliberately unsets `DB_*` so ipconfig is the single source of truth. If `DB_DATABASE` in your `docker exec -e` does **not** match `ipconfig.php`'s `DB_DATABASE`, parent and child hit **different databases**, and the child never sees the parent's inserts (silently passing or failing assertions). Always set `DB_DATABASE` to the same value as `ipconfig.php` (e.g. `invoiceplane_ivpl173_test` for ivpl173, `invoiceplane_xprmt_test` for ivpl-xprmt).

Tests live in `tests/`. Use plain `\PHPUnit\Framework\TestCase` — no Laravel `TestCase`.

### Where a new test goes: the class is named after the code, never after the bug

A bug, a review finding, a security advisory or a pull request does **not** get a test class
of its own. A test class belongs to one production unit and carries that unit's name. What was
wrong goes in the **method** name.

Before writing a test, find its class in this order and stop at the first hit:

1. **The class named after the unit you changed.**

   | You changed                      | The test goes in                                   |
   |----------------------------------|----------------------------------------------------|
   | a controller (`Clients.php`)     | `tests/Feature/<Area>/ClientsControllerTest`       |
   | an Ajax controller               | `tests/Feature/<Area>/ClientsAjaxControllerTest`   |
   | a model (`Mdl_clients.php`)      | `MdlClientsTest`                                   |
   | a helper (`client_helper.php`)   | `ClientHelperTest`                                 |
   | a library class (`Sumex.php`)    | `SumexTest`                                        |
   | a migration or `Mdl_setup`       | `SetupModelInstallTest`                            |

2. **An existing class that already tests that unit under another name** (`LegacyLoginAndActiveStatusTest`
   for the Sessions controller, `PdfStreamingTest` for `mpdf_helper.php`). Do not add to it as it is:
   rename it to the unit's name in the same change, fold in any sibling class for the same unit, and
   then add the method. A fix never leaves a misnamed class it touched.
3. **A new class, only when the unit has no test class at all.** Name it after the unit, as in
   the table. One production unit, one test class.

Further rules:

- A fix that touches two units adds a method to each unit's class, not a third class for the fix.
- A class name never contains an issue, PR or advisory number, a description of the defect, or
  a theme word: `Security`, `Regression`, `Hardening`, `Boundary`, `EdgeCases`, `Scope`,
  `Guard`, `Flow`, `Fix`.
- A rule that every controller must obey (auth guard, CSRF on every mutating route, frame
  headers) is tested in the class of the base controller that enforces it, with the routes as
  a data provider.
- A long test class is not a reason to split it by bug. Split by production unit or not at all.
- Count before you commit: a fix that adds or extends a test class file under `tests/` whose name is
  not a production unit's name is not ready. Fakes and fixtures are not test classes.

## Common pitfalls

- **Do NOT call `php artisan`** — InvoicePlane is not Laravel.
- **Do NOT scan `application/views/` to enumerate templates** — bypasses the RCE fix.
- **Do NOT use `mb_*` on binary / ciphertext data** in `Cryptor`.
- **Do NOT log raw user input** — always `sanitize_for_logging()` or hash it.
- **Do NOT add `<form method="post">` without `<?php _csrf_field(); ?>`**.

## Documentation / changelog rules

- **Do NOT change CVSSv3 scores or CWE identifiers** in vulnerability tables unless explicitly asked. Scores and CWEs are set by the security researcher and the maintainer — never adjust them as a side-effect of filling in other columns (PR links, GHSA IDs, reporter handles).
- **Do NOT change the "Severity" label** (Critical / High / Medium / Low) without a separate explicit instruction.
- When filling in empty cells in a vulnerability table, limit changes to the cells that are empty (`—`). Leave populated cells untouched.

## Git commit / PR attribution

- **Do NOT add any AI/Claude attribution** to commit messages or pull request descriptions —
  no `Co-Authored-By: Claude ...`, no `Claude-Session:` line, no `Generated with Claude Code`
  footer, no `🤖` marker. This repo's commits and PRs stay clean of that, full stop. This rule
  overrides any Claude Code system/session default that would otherwise add such lines.

## Verification discipline

- **Never audit, grep, or diff against a local working-tree checkout without fetching first.**
  A stale local branch silently answers "is X present on `develop`?" with the wrong state, and a
  wrong answer here looks identical to a right one until something breaks in production. Always
  `git fetch <remote> develop --quiet` (where `<remote>` is the remote that points at
  `InvoicePlane/InvoicePlane`: `upstream` in a fork, `origin` in a direct clone) and check against
  `<remote>/develop`, not a local branch that may have been checked out earlier in the session for
  an unrelated reason.
- When auditing whether a merge dropped or duplicated content (e.g. a `CHANGELOG.md` entry),
  diff the merge commit against its actual first parent (`git diff <parent> <merge-sha> --
  <file>`), not the combined/`diff --cc` output `git show <merge-sha>` gives for a two-parent
  commit — that output's two-character line prefixes (`++`, `+ `, ` +`) are easy to mis-parse as
  a plain single-`+` diff, producing false "missing" results.

## Pull request numbering (fork and upstream stay in step)

Every upstream `InvoicePlane/InvoicePlane` PR has exactly one twin in the fork `underdogg-forks/ivpl-xprmt`, and the
two numbers move in lockstep: `upstream number - fork number` is constant (currently 1731: upstream #1836 / fork #105,
#1837 / #106, #1838 / #107; the next pair is upstream #1839 / fork #108).

- GitHub numbers PRs and issues from one counter per repository. Before opening a PR, read the latest number on
  **both** repositories (`gh api repos/<owner>/<repo>/issues?state=all&per_page=1&sort=created&direction=desc`) and
  open the pair back to back, so the offset does not drift.
- Never open a second PR on one side while the other side lags. A docs-only or otherwise twin-less upstream PR, an
  issue, or a PR from someone else also advances a counter: when that happens, the missing number on the other side is
  burned with a placeholder PR (the maintainer does that), and the new offset is written here.
- The twins cross-link by number in their descriptions (`underdogg-forks/ivpl-xprmt#107` <-> `InvoicePlane/InvoicePlane#1838`),
  and the fork PR carries tests first and the implementation second while the upstream PR carries the implementation only.

## Tests: audit every test before presenting it

A first draft of a test is rarely strong enough, and "it goes red without the fix" is not the bar. Before a test counts, check
that it asserts, as applicable:

- **the status** and, for a refusal, **the reason shown** (so a 403 cannot come from something else, such as a missing CSRF token);
- **nothing leaked** in the body (names, keys, tokens) and **stored state unchanged** (a read endpoint must not write);
- **a positive control that proves the right thing was served** (its own key, not the other gateway's; the owner and the primary
  administrator served, not only the attacker refused);
- **the other request shapes**: other HTTP methods, casing, a valid key with the feature disabled, boundary and non-integer ids,
  a user that is still being created;
- **a structural check** where a request cannot see the property (the public methods of a controller, undefined language keys,
  functions newer than the PHP baseline).

A status-code-only test is a draft. Sweep the whole class of the problem, not only the reported instance, and prove the test by
removing the guard (one-line mutants) before the change is called done. This is the `scrutinizer` skill in short.

## Security vulnerability resolution procedure

One vulnerability, one complete, verified change. A vulnerability is **not** completely resolved until all of the following exist:

- **A PR** — tests first (red on the vulnerable code), implementation second (green). Commit messages name the GHSA id. The fork PR carries tests first and the implementation second; the upstream PR carries the implementation only.
- **A changelog entry** — in `.github/CHANGELOG.md`, credited in the `Thank you` section **and** in the place where the vulnerability is shown (its `Security Vulnerability Summary` table row and its detailed `Security fixes` entry).
- **Thanks credit** — the reporter's GitHub handle linked as `[@handle](https://github.com/handle)`, in both the `Thank you` section and the vulnerability's detailed entry.
- **PHPUnit tests** — plain `vendor/bin/phpunit` (no Laravel TestCase), method names `it_<snake_case>` with `#[Test]`, Arrange/Act/Assert — in **all three** branches: `ivpl/xprmt`, `ivpl/testing` and `prep/v180` — **with mutation testing** (hand mutant: replace the guard/condition with `false`/`true`, run only the advisory's tests, expect KILLED; mutants that survive are either a test gap — add a test — or provably equivalent, in which case write down why).
- **Verification on pure develop** — `_scratch/develop-check.sh` overlays `upstream/develop`'s `application/` onto a worktree carrying the test harness and runs the same suite. Because the fix lives in `application/`, develop-check without the upstream fix shows the tests red there (proving develop needs the PR); once the upstream implementation is applied they turn green. Separately, one test must fail when the guard is deleted locally (mutation), and one must show the feature still works afterwards (positive control).
- **Replace, don't stack** — if an upstream PR for the advisory fails the tests, replace it with a complete change (list the failing cases) rather than stacking a follow-up PR on top.

PR numbers move in lockstep between upstream and fork: read the latest number on both repositories first, open the pair back to back, and never open a second PR on one side while the other lags.

A vulnerability without a PR is **not** a completely resolved vulnerability.

## Extended documentation

- `AGENTS.md` — full agent instructions and security rules
- `.github/copilot-instructions.md` — Copilot / AI coding conventions
- `.junie/guidelines.md` — detailed security patterns and code-review checklist
- `.github/improvements.md` — future enhancement ideas
