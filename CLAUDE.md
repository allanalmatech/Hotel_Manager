# Hotel Manager — Claude Code handoff

Continue from this working snapshot. Read `progress.md` first, then `README.md`, `toDo.md`, and the relevant sections of `ROADMAP.md`. `CLAUDE_EXECUTION_PROMPT.md` is the original implementation brief; its “start here” instructions predate the work already recorded in this handoff. Update `progress.md` in the same change as each work session, recording what changed, what was actually tested, what remains blocked, and the next step.

## Open the project

The ZIP can be extracted into an empty folder and run on its own. For the original Git history and legacy source, clone the Sauna Manager baseline, check out the revision below in a new development branch, and overlay this ZIP at that checkout's root. If continuing in an existing working copy, inspect `git status` and merge the files without overwriting newer changes. Do not copy legacy PHP routes, data dumps, or hardware binaries into `public/`.

- Upstream baseline: `https://github.com/allanalmatech/sauna_manager.git`, commit `a24b56e1c696d77109ccdafb9578b58db4d417bc`. The local branch was `hms/platform-foundation`; the new HMS files were working-tree additions at handoff time.
- Intended publication target: `https://github.com/allanalmatech/Hotel_Manager.git`, local remote name `hotel-manager`. Do not assume the working snapshot has been published there. Inspect the remote and only commit or push when requested.
- Runtime: Core PHP and MySQLi, with no Composer or Node runtime dependency for the new app. Serve **only** `public/`. The ZIP contains the current runtime source, migrations, test, documentation, and original requirements; it does not contain credentials, server data, or the legacy tree.

## Current implementation

| Area | Files and behavior |
| --- | --- |
| Entry point | `public/index.php`, `app/views.php`, `public/platform.css`; CSRF, session and route authorization checks |
| Core and identity | `app/Core.php`, `app/Platform.php`; MySQLi, setup, role grants, password/session management, audit |
| Work locations | `app/Organization.php`; property, department and outlet assignments and filtered workspaces |
| Demo | `app/Demo.php`, `public/demo-login.js`; dedicated synthetic accounts with read-only, outlet-scoped access, owner-only switch and login autofill |
| Catalog, stock and POS | `app/Catalog.php`, `app/Pos.php`, `app/Money.php`, `app/views/`, `public/pos.js`; orders, payments, receipts, tills, cancellation approval, refunds, sales report |
| Updates from Git | `app/Updates.php` (web request only), `app/Updater.php` and `bin/update.php` (helper outside the web process), `app/maintenance.php`; see `docs/updates.md`. List new tables in `database/runtime-grants.json` and manual server work in `database/server-changes.json` |
| Themes | `app/Themes.php`, `public/themes.css`, `app/views/theme.php`; ten themes with frosted glass, a business default and a personal choice. New styles must use the colour tokens |
| Finance | `app/Books.php` (journal), `app/Finance.php` (expenses, banking, budgets, closing), `app/Reports.php`, `app/Pdf.php` |
| Rooms and bookings | `app/Stays.php`, `app/views/{rooms,bookings,book,stay,roomsetup}.php`; a guest's bill is the orders with that `booking_id`, less the money received for the booking |
| Services booked by time | `app/Visits.php`, `app/views/{times,visit,timesetup}.php`; sauna, massage and meeting rooms, with lockers and things kept |
| Email reports | `app/Mailer.php`, `app/Smtp.php`, `bin/send-reports.php` (cron) |
| Schema | `database/migrations/001_platform.sql`, `002_organization.sql`, `003_demo.sql`, `004_catalog_pos.sql`, `005_finance.sql`, `006_themes.sql`, `007_report_emails.sql`, `008_rooms.sql`, `009_service_times.sql`; checksummed CLI application through `bin/hms.php` |
| Tests | `tests/run.sh` runs `platform-http.php`, `pos-http.php`, `finance-http.php`, `mail-http.php`, `rooms-http.php`, `times-http.php`, `upgrade.php` and `updates.php` against disposable schemas, and `themes.php` for colour contrast |

Keep the numbered migrations immutable. Use a separate disposable schema for testing, and do not pass the hosted demo schema to integration tests. The demo defaults to on only when a fresh `_demo` schema is installed with the explicit demo environment settings. Preserve the demo accounts' read-only boundary as new modules are added.

## Hosted preview

Public URL: `https://hmgr.ecoguard.asutdev.site/`. Hosting is the existing Nginx/PHP-FPM server at `<server-ip>`, with SSH access held by the operator. Cloudflare hosts a DNS-only `A` record for the exact hostname; the origin presents the Let's Encrypt certificate and redirects HTTP. Demo mode was enabled and public sign-in verified. See `docs/deployment.md` for setup and rollout guidance.

The app is installed in `<app-dir>`; Nginx serves `<app-dir>/public` via a dedicated PHP-FPM service. The demo data is in `<demo-database>`. Server-side environment settings and credentials are managed outside the app in the operator's private configuration directory; obtain access through the operator. Do not replace unrelated vhosts, change Cloudflare settings, treat demo data as hotel records, or use the live host to rehearse migrations.

## Next checkpoint

1. Rehearse backup and restore, and run the app with the restricted runtime grants in `docs/deployment.md` on Apache. The platform, POS and `001`-to-current upgrade tests pass locally with `tests/run.sh`; the hosted demo does not have migrations `004` and `005` yet.
2. Build HR (Phase 6). New money events must post through `Books::post` in the same transaction. Take the next free migration number at merge time.
3. Resume the unfinished G0/G1 work. Get a sanitized legacy schema and representative fixtures from the owner before importing legacy data. Keep the public site labeled as a demo and record actual gate results before claiming a release.
