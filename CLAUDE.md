# loaner-kiosk
<!-- Layered context: small plain-PHP repo, so everything lives in this one file; README.md is the
     on-demand reference. To update: rerun the context-layering skill. -->

Plain PHP + SQLite, no framework or Composer; Bootstrap 5.3 and vanilla JS from CDN, no build step.
Must run on macOS Catalina's built-in **PHP 7.3**: no typed properties, arrow functions, `??=`,
`match`, `?->`, union types, constructor promotion, `str_contains`/`str_starts_with`. Local `php`
is 8.x, so `php -l` won't catch these.

## Deployment
- Kiosks `git pull` `main` at every login and run it as-is: anything pushed to `main` ships to them.
- Kiosks run Chrome in `--kiosk` mode with a barcode scanner that types the tag and presses Enter.
  The kiosk page must work without a mouse; keep focus on the right input.

## Commands
- Serve locally: `php -S localhost:8080 router.php` (kiosk `/`, admin `/admin.php`; set the admin
  password with `php bin/set_admin_password.php`)
- Run background jobs now: `php bin/notify_overdue.php --force`, `php bin/sync_directory.php --force`
- No test suite. Check with `php -l <file>` and `node --check <file>.js`, then render the page.

## Rules
- One class per file in `src/`, no namespaces; `src/bootstrap.php` autoloads `Foo` from `src/Foo.php`.
- Only `public/` is served. Its entry scripts wire up `src/` classes and `require` a view from `templates/`.
- `private/` holds the live database, student verification photos and the Google service account
  key: never commit, print or copy its contents.
- Schema changes go in `Database::connect()` as idempotent `CREATE ... IF NOT EXISTS` /
  `addColumnIfMissing()`: deployed databases upgrade in place on the next page load.
- `KioskState` messages are rendered as raw HTML, so escape user data with `htmlspecialchars` when
  building them. Admin `Alert` messages are escaped by the template: pass plain text.
- `README.md` documents user-facing features and setup; update it when either changes.

## Navigation
- Symbol questions (class shape, definition, callers): load the LSP tool first
  (`ToolSearch select:LSP`), then use documentSymbol, goToDefinition, findReferences. Don't grep for callers.
- grep only for what LSP doesn't index: `templates/`, `public/assets/` JS/CSS, SQL strings, shell scripts.
- Read whole files only before editing them or copying a pattern; otherwise read the symbol's range.
  Read `README.md` by `##` section.

## Where to look
Read only when the task needs it; not preloaded.
| Doc | Read when |
|---|---|
| `README.md` → Architecture & MDM Deployment Guide | Changing `bootstrap_env.sh`, `run_at_login.sh` or `scripts/kiosk_worker.sh` |
| `README.md` → Overdue Email Notifications / Usage Report Emails | Changing email jobs, `SmtpMailer` or `templates/emails/` |
| `README.md` → Google Directory Names | Changing directory sync, autocomplete or record linking |
| `README.md` → Security & Verification Storage | Touching `private/`, photos, admin auth or what is served |
