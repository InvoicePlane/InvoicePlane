# AGENTS.md — Instructions for AI Coding Agents

This file provides context and instructions for AI coding agents (GitHub Copilot, Claude, etc.) working on the InvoicePlane codebase.

## Project overview

InvoicePlane is a **self-hosted, open-source invoicing application** built with **PHP and CodeIgniter 3**. It is not a Laravel application. There is no Artisan CLI, no Eloquent ORM, and no `artisan migrate`.

- **Framework:** CodeIgniter 3
- **PHP:** 8.2+
- **Database:** MySQL / MariaDB
- **Build tools:** Yarn (frontend), Composer (backend)
- **PDF generation:** mPDF
- **Email:** PHPMailer

## Repository layout

```
application/
  config/           CI3 configuration files
  helpers/          Global helper functions
  language/         i18n strings
  libraries/        Custom CI3 libraries (Cryptor, etc.)
  modules/          Feature modules (CodeIgniter HMVC)
    clients/
    invoices/       Invoice management
    guest/          Public-facing invoice and quote views
    mailer/         Email sending (PHPMailer wrapper)
    settings/
    setup/          Database migration wizard
    ...
  views/            Shared views and PDF/public templates
assets/
  core/js/scripts.js
  core/css/
.github/
  workflows/        GitHub Actions (see table below)
  scripts/          Helper scripts for CI (phpstan parser)
  actions/          Composite actions (setup-php-composer)
pint.json           Code style configuration (Pint / PHP CS Fixer)
phpstan.neon        Static analysis configuration
ipconfig.php.example  Application configuration template
.github/CHANGELOG.md
.github/docs/UPGRADE.md
AGENTS.md           (this file)
.junie/guidelines.md  Extended development guidelines
```

## Framework conventions

| Concept | CodeIgniter 3 Pattern |
|---------|----------------------|
| Controller base | `Admin_Controller`, `Guest_Controller` |
| Model | Extends `CI_Model`; use `$this->db->*()` |
| View | Plain PHP template files with `html_escape()` for output |
| Helper loading | `$this->load->helper('helper_name')` |
| Input | `$this->input->post()`, `$this->input->get()` — never `$_POST` directly |
| Configuration | Constants defined in `ipconfig.php` (not `.env`) |
| URL routing | `application/config/routes.php` |
| Database | Active Record / Query Builder — no raw SQL string concatenation |

## Security rules

These rules must not be broken.

1. **No filesystem scanning for template whitelists.** Template names are defined in hardcoded constants in `Mdl_Templates`. Scanning the filesystem (e.g. with `directory_map()`) to build an allowed list creates an RCE vulnerability.

2. **No unvalidated redirects.** Use `get_safe_referer()` (from `security_helper.php`) for any redirect that incorporates `HTTP_REFERER`.

3. **Sanitize before logging.** All user-controlled or external data must pass through `sanitize_for_logging()` before appearing in a log message.

4. **Byte-safe binary operations.** Use `strlen()` / `substr()` on raw binary data (e.g. in `Cryptor`). Do not use `mb_strlen()` / `mb_substr()` on ciphertext or IVs.

5. **Encode all output.** Views must use `html_escape()` or `htmlsc()` for every user-controlled value.

6. **Validate file paths.** Use `validate_safe_filename()` and `validate_file_in_directory()` before any file inclusion or file system operation on user-supplied names.

## GitHub Actions

| Workflow | Trigger | Purpose |
|----------|---------|---------|
| `php-lint.yml` | push / PR | Syntax-check every PHP file with `php -l` |
| `pint.yml` | manual | Format code with Pint and commit changes |
| `phpunit.yml` | manual | Run PHPUnit test suite |
| `phpstan.yml` | manual | Static analysis with PHPStan |
| `composer-update.yml` | manual / weekly | Update Composer dependencies; open a PR |
| `yarn-update.yml` | manual / weekly | Update Yarn dependencies; open a PR |

There is no `quickstart.yml`. InvoicePlane does not have `php artisan` commands.

## Testing


## Testing Environment (Shared Standard)
- PHPUnit **must** run inside Docker. The verified working command runs `vendor/bin/phpunit` inside the `ivpldock-workspace-1` container (where the v1 code and `vendor/bin/phpunit` are mounted), with `DB_DATABASE=invoiceplane_xprmt_test` to target the project-isolated test database:
  `docker exec -e XDEBUG_MODE=off -e DB_HOSTNAME=mariadb -e DB_PORT=3306 -e DB_DATABASE=invoiceplane_xprmt_test -e DB_USERNAME=root -e DB_PASSWORD=root -e DB_DRIVER=mysqli -e ENCRYPTION_KEY=<encryption-key> ivpldock-workspace-1 bash -c 'cd /var/www/projects/invoiceplane/ivpl-xprmt && vendor/bin/phpunit'`
  The isolated test database `invoiceplane_xprmt_test` has been created in the ivpldock MariaDB and is distinct from InvoicePlane v2's `invoiceplane_test` schema (which is unchanged at 51 tables). The schema (42 tables) and baseline seed are already loaded into `invoiceplane_xprmt_test`.
- The shared testing standard (`/data/Projects/shared-testing-standard-2026-10-29.md`) defines the mandatory Docker execution policy and verification procedures.
- Before running PHPUnit, verify the Docker stack is up: `docker ps` should show `ivpldock-workspace-1` and `ivpldock-mariadb-1` `Up`/healthy.
- The recommended `compose.yml` path builds `c8n.io/mpldr/invoiceplane` with `composer install --no-dev`, so `vendor/bin/phpunit` is **not** present in the `app` image and `docker compose exec app vendor/bin/phpunit` cannot run PHPUnit; it is kept for running the built application, not the test suite. The legacy `docker-compose.yml` (`php`/`nginx`/`db`) is kept for individual Dockerfile reuse.
- `vendor/bin/phpunit` must NOT be used directly on the host — the host PHP lacks the database drivers required by CodeIgniter, and integration tests will be silently skipped due to MariaDB unresolvable hostname from the host.
- If a test must run on the host, it must be explicitly documented as an exception with justification.
- CI uses MariaDB as a service with `DB_HOSTNAME=127.0.0.1`, `DB_USERNAME=root`, `DB_PASSWORD=root` — local Docker setup must match these credentials.

- Use **PHPUnit** directly (`vendor/bin/phpunit`).
- No Laravel `TestCase` — extend plain `\PHPUnit\Framework\TestCase`.
- Method names: `it_<snake_case>`, annotated with `#[Test]`.
- Pattern: Arrange / Act / Assert.
- Run: `vendor/bin/phpunit` (requires `phpunit.xml` to be present).

**Docker test gotcha:** the PHPUnit parent connects to MariaDB via `DB_*` env vars, but the request subprocess connects via `ipconfig.php` (it unsets `DB_*`). If `DB_DATABASE` in your `docker exec -e` does **not** match `ipconfig.php`, parent and child hit different databases and the child never sees the parent's inserts. Always set `DB_DATABASE` to the same value as `ipconfig.php` (e.g. `invoiceplane_ivpl173_test` for ivpl173, `invoiceplane_xprmt_test` for ivpl-xprmt).

## Common pitfalls

- **Do not call `php artisan`** — this command does not exist in InvoicePlane.
- **Do not scan `application/views/`** to enumerate templates — this bypasses the RCE fix.
- **Do not use `mb_*` functions on binary data** in cryptographic operations.
- **Do not add `header("Location: " . $_SERVER['HTTP_REFERER'])` patterns** — use `get_safe_referer()`.
- **Do not log raw user input** — always use `sanitize_for_logging()`.

## Never dismiss a test failure as "unrelated"

**Never dismiss any failing test as "unrelated," "pre-existing," or "infrastructure." Every test failure is a real problem that must be fixed.** If a test is failing:

1. Run the failing test in isolation to see the exact error.
2. Investigate the root cause — schema mismatch, missing table, missing column, bad test data, logic error.
3. Fix the root cause (schema fixups, code fix, test fix).
4. Re-run the test to confirm it passes.
5. Only then move on.

No test may be left red. No failure may be waved off.

## Documentation / changelog rules

- **Do NOT change CVSSv3 scores, CWE identifiers, or Severity labels** in vulnerability tables unless the user explicitly asks. These are set by the security researchers and maintainer.
- When populating empty cells (`—`) in a vulnerability table, touch only those empty cells. Leave all other columns in the same row unchanged.
- GHSA advisory links follow the pattern: `https://github.com/InvoicePlane/InvoicePlane/security/advisories/GHSA-xxxx-xxxx-xxxx`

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
- Pint (`vendor/bin/pint`) formats PHP code style. Running it with the `"="` alignment set to `align_single_space_minimal` previously caused an "illegal offset" error on mixed PHP/HTML view files. The `pint.json` has been updated to use `single_space` for `=` to prevent this.

## Adding a new template

1. Create the template file in `CUSTOM_TEMPLATES_FOLDER/<invoice_templates|quote_templates>/<pdf|public>/MyTemplate.php`.
2. Configure `CUSTOM_TEMPLATES_FOLDER` in `ipconfig.php` to point to the parent directory.
3. Add the template name (without `.php`) to the appropriate explicit allowlist constant in `ipconfig.php`:
   - `CUSTOM_INVOICE_TEMPLATES_PDF` — PDF invoice templates
   - `CUSTOM_INVOICE_TEMPLATES_PUBLIC` — public/web invoice templates
   - `CUSTOM_QUOTE_TEMPLATES_PDF` — PDF quote templates
   - `CUSTOM_QUOTE_TEMPLATES_PUBLIC` — public/web quote templates
   Example: `CUSTOM_INVOICE_TEMPLATES_PDF=MyTemplate,AnotherTemplate`
4. The template will appear in the UI once its name is in the allowlist constant.

Note: The filesystem is **never** scanned to discover custom templates (RCE prevention). Only names present in the explicit constants are used.

Alternatively, add the template name to the `ALLOWED_INVOICE_TEMPLATES` or `ALLOWED_QUOTE_TEMPLATES` constant in `application/modules/invoices/models/Mdl_templates.php` and place the file inside `application/views/`.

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

## Tests: one class per controller

Every test file must belong to exactly one controller-named test class matching the controller under test. A test for
`application/modules/foo/controllers/Foo.php` lives in `tests/Feature/Core/FooControllerTest.php`. Never create a separate test
class per bug, per advisory, or per bug scenario (e.g. no `SetupLockdownTest`, `SetupWizardFlowTest`, `UsersDeleteAuthorizationTest`,
`UsersFormAuthorizationTest`, `UserClientAssignmentReadAuthorizationTest`, `UserClientsIdorTest`). Merge those tests into their
controller-named class instead. Before creating a new test file, check whether a controller-named class already exists for the
code under test; if it does, add the test there instead.

## Never resolve vulnerability vectors — resolve vulnerability classes

**Never fix only the reported attack vector. Fix the entire class of vulnerability.** A fix that closes one route to a compromise while leaving sibling routes open is not a fix — it is whack-a-mole, and it generates a new GHSA advisory for the same root cause.

Before declaring any security fix complete in this codebase, you must:

1. **Sweep the whole class.** Identify every code path, controller, gateway, model method, and view sink that touches the same asset (e.g. `user_id=1`, SMTP settings, payment gateways, session invalidation). If the same authorization guard, output escape, or input validation is missing anywhere in that class, the fix is incomplete.

2. **Prove it with mutation.** For every guard/condition you add, delete it (replace with `false`/`true`) and run the advisory's tests. Every mutant must be KILLED. A mutant that survives is either a test gap (add a test) or provably equivalent (document why).

3. **Cross-gateway and cross-controller parity.** If PayPal validates `test_mode`/`livemode` in `create_order()` and `capture_preflight()`, Stripe must do the same. If `Users::form()` guards `user_id=1`, then `Users::delete()`, `Users::change_password()`, and `Users/Ajax::save_user_client()` must have the same guard.

4. **No "incomplete fix" language in the changelog.** A changelog row labeled "incomplete fix of", "follow-up to", "duplicate of", or "sibling of" is evidence the previous fix was not complete. If you are about to write such a row, stop — go back and fix the whole class instead.

5. **Tests first, implementation second.** Tests must go red on the vulnerable code before the fix makes them green. A test that passes both before and after the fix is not a security test — it is a placeholder.

6. **No test may be left red.** No GHSA advisory may be considered resolved until its tests pass green on the fixed code and red on the unfixed code (mutation-proven).

See `_notes/half_resolved_vulnerability_analysis-2026-12-27.md` for the full analysis of why InvoicePlane advisories keep getting half-resolved.

## Extended guidelines

See `.junie/guidelines.md` for detailed guidance on security patterns, DRY principles, and the code review checklist.
