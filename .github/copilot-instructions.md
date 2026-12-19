# Copilot Instructions for InvoicePlane

InvoicePlane is a self-hosted, open-source invoicing application written in **PHP with CodeIgniter 3** (legacy v1 codebase). There is no Artisan CLI, no Laravel framework, and no Eloquent ORM. All instructions below are specific to this codebase.

## Project overview

- **Framework:** CodeIgniter 3
- **PHP version:** 8.2+
- **Database:** MySQL / MariaDB (accessed via CI's Active Record / Query Builder)
- **Frontend:** Bootstrap + jQuery, built assets managed by Yarn; PDF rendering via mPDF
- **Module layout:** `application/modules/<module>/` (controllers, models, views, helpers per module)
- **Configuration:** `ipconfig.php` (not `.env`); constants like `BASE_URL`, `DB_HOSTNAME` etc.
- **No Artisan** – database migrations are handled by the Setup module (`application/modules/setup/`)

## Coding conventions

- Follow PSR-12 style (enforced by Laravel Pint via `pint.json`).
- Use early returns over deep nesting.
- Prefer explicit, readable code over clever one-liners.
- Helper functions live in `application/helpers/` and are loaded with `$this->load->helper()`.
- Models extend `CI_Model`; controllers extend the project's base controllers (`Admin_Controller`, `Guest_Controller`).
- All user output in views must go through `html_escape()` or `htmlsc()`.

## Security requirements

- **Never** use `$_SERVER['HTTP_REFERER']` directly for redirects — use `get_safe_referer()`.
- **Never** scan the filesystem to build template whitelists (RCE risk); use the hardcoded `ALLOWED_*_TEMPLATES` constants in `Mdl_Templates`.
- Sanitize all data before logging with `sanitize_for_logging()`.
- Use `validate_safe_filename()` for any user-supplied filename.
- Do not introduce `mb_strlen` / `mb_substr` on raw binary data (Cryptor).

## Documentation / changelog rules

- **Never change CVSSv3 scores, CWE identifiers, or Severity labels** in vulnerability tables unless explicitly instructed. They are set by the researchers and release manager.
- When asked to populate empty cells in a vulnerability table, only fill in cells that currently contain `—`. Do not alter neighbouring columns (score, CWE, severity) as a side-effect.

## Security vulnerability resolution procedure

One vulnerability, one complete, verified change. A vulnerability is **not** completely resolved until all of the following exist:

- **A PR** — tests first (red on the vulnerable code), implementation second (green). Commit messages name the GHSA id. The fork PR carries tests first and the implementation second; the upstream PR carries the implementation only.
- **A changelog entry** — in `.github/CHANGELOG.md`, credited in the `Thank you` section **and** in the place where the vulnerability is shown (its `Security Vulnerability Summary` table row and its detailed `Security fixes` entry).
- **Thanks credit** — the reporter's GitHub handle linked as `[@handle](https://github.com/handle)`, in both the `Thank you` section and the vulnerability's detailed entry.
- **PHPUnit tests** — plain `vendor/bin/phpunit` (no Laravel TestCase), method names `it_<snake_case>` with `#[Test]`, Arrange/Act/Assert — in **all three** branches: `ivpl/xprmt`, `ivpl/testing` and `prep/v180` — **with mutation testing** (hand mutant: replace the guard/condition with `false`/`true`, run only the advisory's tests, expect KILLED; mutants that survive are either a test gap — add a test — or provably equivalent, in which case write down why).
- **Verification on pure develop** — run the same tests against upstream/develop's `application/` with `tests/Support/develop-check.sh`; one test must fail when the guard is deleted, and one must show the feature still works afterwards (positive control).
- **Replace, don't stack** — if an upstream PR for the advisory fails the tests, replace it with a complete change (list the failing cases) rather than stacking a follow-up PR on top.

PR numbers move in lockstep between upstream and fork: read the latest number on both repositories first, open the pair back to back, and never open a second PR on one side while the other lags.

A vulnerability without a PR is **not** a completely resolved vulnerability.

## Testing

- Tests are written with **PHPUnit** (no Laravel TestCase — use plain PHPUnit).
- Test files go in `tests/` when they exist.
- Method names: `it_<snake_case>`, annotated with `#[Test]`.
- Follow Arrange / Act / Assert pattern.
- Run with `vendor/bin/phpunit`.

**Docker test gotcha:** the PHPUnit parent connects to MariaDB via `DB_*` env vars, but the request subprocess connects via `ipconfig.php` (it unsets `DB_*`). If `DB_DATABASE` in your `docker exec -e` does **not** match `ipconfig.php`, parent and child hit different databases and the child never sees the parent's inserts. Always set `DB_DATABASE` to the same value as `ipconfig.php` (e.g. `invoiceplane_ivpl173_test` for ivpl173, `invoiceplane_xprmt_test` for ivpl-xprmt).

## GitHub Actions

| Workflow | Purpose |
|----------|---------|
| `pint.yml` | Format PHP with Pint and commit changes |
| `phpunit.yml` | Run PHPUnit test suite |
| `phpstan.yml` | Static analysis |
| `php-lint.yml` | Syntax check (`php -l`) on every PHP file |
| `composer-update.yml` | Update Composer dependencies and open a PR |
| `yarn-update.yml` | Update Yarn dependencies and open a PR |

There is no `quickstart.yml` and no `setup.yml` that uses `php artisan` — those commands do not exist in InvoicePlane.

## Key files

| Path | Purpose |
|------|---------|
| `ipconfig.php.example` | Configuration template |
| `application/modules/invoices/` | Invoice management |
| `application/modules/guest/` | Public-facing invoice / quote views |
| `application/modules/mailer/helpers/phpmailer_helper.php` | Email sending |
| `application/libraries/Cryptor.php` | Encryption / decryption |
| `application/helpers/security_helper.php` | Security utility functions |
| `application/helpers/template_helper.php` | Template validation |
| `application/modules/invoices/models/Mdl_templates.php` | Template whitelist |
| `pint.json` | Pint / PHP CS Fixer configuration |
| `.junie/guidelines.md` | Full development guidelines |
| `AGENTS.md` | Instructions for AI coding agents |
