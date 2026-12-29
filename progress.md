# Implementation progress

Update this file in the same change as implementation work. Record what changed, the checks actually run, blockers, and the next step. The roadmap and detailed gate checklist remain in [`ROADMAP.md`](ROADMAP.md) and [`toDo.md`](toDo.md).

## 2026-12-26 — Services booked by time

- **Target:** P2.04, P4.12 and P4.13. Added `009_service_times.sql`, `app/Visits.php` and the **Service times** pages. Sauna Manager's service receipt is covered: guest name and phone, things left at the counter, a printed paper with a barcode, and scanning it when the guest returns. Things kept are now optional, and giving them back is recorded with the staff member's name.
- **Changed on purpose:** Sauna Manager sent every service receipt to an administrator for approval. Here a sale counts at once and only cancellations need approval.
- **Checks run** on PHP 8.3 and MySQL 8.0: the new `times` suite, `rooms`, `pos` and `upgrade`. The suite found that two people could take the last place at the same moment, which is fixed with a locking read. Pages checked in Chromium at 1280 and 390 pixels wide, and the guest's paper as it prints.
- **Not covered:** closed days and holidays, staff assigned to a massage, a price for a whole group, and warnings when time runs out. Old sauna receipts are not imported.
- **Next:** HR.

## 2026-12-26 — Rooms, bookings and guest bills

- **Target:** the front desk part of Phase 4. Added `008_rooms.sql`, `app/Stays.php`, the **Rooms**, **Bookings** and **Room setup** pages, room bills on the till, room payments in tills and reports, and a **Rooms** occupancy report.
- **Checks run** on PHP 8.3 and MySQL 8.0: all eight `tests/run.sh` suites and PHP and JavaScript lint. The new `rooms` suite covers a whole stay, two people booking one room at the same moment, holds, deposits, nights charged once, corrections, moves, repairs and what cleaners can see, and compares the books with the records throughout. Pages checked in Chromium at 1280 and 390 pixels wide, in a light and a dark theme, and the bill as it prints.
- **Decisions to confirm with the owner:** the first night is charged at check-in, one price per night for each kind of room with no seasons, a late guest is not charged for nights nobody added, and deposits are kept or returned by hand.
- **Partly done:** P4.01 (no rule yet for how long ID numbers are kept), P4.05 (changes are in the activity log without the old values), P4.09 (no exception list or automatic no-shows), P4.11 (clean or not only, no assigned tasks), P4.14 (service bookings).
- **Not started:** P4.12 and P4.13, services with time slots, including sauna sessions. No taxes, invoices or credit at check-out.
- **Next:** services booked by time slot, then HR.

## 2026-12-26 — Reports by email

- **Target:** P7.08, P7.11 and the subscription part of Phase 7. Added `007_report_emails.sql`, `app/Mailer.php`, `app/Smtp.php`, `bin/send-reports.php` and the **Reports by email** page.
- **Checks run** on PHP 8.3 and MySQL 8.0: all seven `tests/run.sh` suites after joining finance, themes and the Updates page, and PHP and JavaScript lint. The mail test uses a stand-in mail server on the same machine. Both encrypted connection types were tried by hand against a local server: they work with a trusted certificate and refuse an untrusted one. Screens were checked in Chromium at 1280 and 390 pixels wide.
- **Not checked:** a real mail provider, how real mail apps show the message, and cron on a server.
- **Next:** rooms and bookings.

## 2026-12-26 — Updates from Git

- Added an **Updates** page for the Super Admin and `bin/update.php`, a helper that runs outside the web process. It follows one configured repository and branch, makes a database backup before migrations, gives the web account rights to new tables, and puts the previous version and data back if a step fails. See [`docs/updates.md`](docs/updates.md).
- Added `hms.php grants` with `database/runtime-grants.json`, and `database/server-changes.json` for releases that need manual server work. No migration.
- **Checks run** on PHP 8.3 and MySQL 8.0, together with finance and themes: all six `tests/run.sh` suites passed. The new `updates` suite installs from a throwaway repository, runs the site with the restricted runtime grants, and covers refusals, forged requests, a failed migration, an interrupted update and a failed rollback. Page checked in Chromium at 1280 and 390 pixels wide.
- The systemd units pass `systemd-analyze verify` and the Nginx rule passes `nginx -t` in a standalone configuration, but neither is installed.
- **Not checked:** the separate Linux accounts in `docs/updates.md`, MariaDB, and fetching over HTTPS from GitHub through the helper. The server has not been set up for this.
- **Next:** follow `docs/updates.md` on the server, then try one small update from the page.

## 2026-12-26 — Ten themes and frosted glass

- Added ten themes (seven light, three dark) in `public/themes.css` and `app/Themes.php`, and a **Look and colours** page. Each person can pick their own; anyone with `property.manage` sets the business default, which the sign-in page also uses. Migration `006_themes.sql` stores both choices.
- Large panels are frosted glass. Tiles and buttons are see-through without blur to keep slow tills quick. Browsers without support, and devices set to reduce transparency, get solid panels. Paper always uses the light colours.
- `platform.css` now has `--solid`, `--on-brand` and `--on-accent`. Use tokens, not `#fff` or `#000`, in new styles, or the dark themes break.
- **Checks run** on PHP 8.3 and MySQL 8.0: `tests/run.sh`, including the new `themes` check (4.5:1 text contrast in every theme on glass, solid panels and backdrop) and theme permissions in the platform test. Looked at the till in all ten themes and at payment, receipt, print, order and phone screens in Chromium.
- **Not checked:** Safari, Firefox, a real low-powered till. The hosted demo is not updated by this change; it needs `php bin/hms.php upgrade`.

## 2026-12-26 — Expenses, banking, books and reports

- **Target:** the core of P3. Added `005_finance.sql`, `app/Books.php`, `app/Finance.php`, `app/Reports.php`, `app/Pdf.php` and their screens. Sales, stock, tills, expenses and banking now post balanced entries with the event that caused them.
- Nine reports with date and department filters, each as PDF, print and spreadsheet: business, services, tills, cancellations, expenses, cash book and ledgers, profit and loss, balance sheet, trial balance.
- **Checks run** on PHP 8.3 and MySQL 8.0: `tests/run.sh` (platform, POS, finance, upgrade) and PHP and JavaScript lint. Screens checked in Chromium at 1280×800, with expenses and the ledger also at 390×844. Four PDFs were rendered and read.
- **Choices to confirm:** the spending limit starts at zero, stock bought for selling is a cost only when sold, service cost prices are not posted, and sales made before the upgrade become one opening entry. No accountant has reviewed the accounts or statements, so P3.01, P3.17 and G3 stay open.
- **Not built yet:** emailed reports, supplier balances and aging, bank statement reconciliation, tax. Apache, restricted DB grants and backup/restore are still untested.
- **Next:** emailed daily to annual reports, then rooms and bookings.

## 2026-12-26 — Catalog, stock and point of sale

- **Target:** the "Next checkpoint" verification, then the core of P2 (catalog, stock, POS, till, cancellation, receipts).
- Added `004_catalog_pos.sql`, `app/Catalog.php`, `app/Pos.php`, `app/Money.php`, the screens in `app/views/`, self-hosted fonts and icons, and per-person help tips. Staff and role registration can now be delegated, capped to the giver's own permissions. Screens follow the draft Doop designs, which the owner has not signed off.
- Read the Sauna Manager sales, product, stock and receipt code at `a24b56e`. Kept: product tiles, code scanning, stock caps, product approval, restock requests, cost and profit, receipt barcode, sales search. Changed on purpose: every payment amount is stored, stock drops conditionally so it cannot go negative, an approved restock adds to current stock instead of overwriting it, and named approvers replace the shared PIN.
- **Checks run** on PHP 8.3 and MySQL 8.0 with `tests/run.sh`: platform regression, POS rules (including simultaneous sales of the last unit and repeated submissions) and the upgrade from `001` all passed. Checked in Chromium at 1280×800 and 390×844. A decoder read the receipt barcode from a screenshot.
- **Not checked:** a real receipt printer or barcode scanner, Apache, the restricted runtime DB grants, and backup/restore. The hosted demo has not been updated.
- **Not built yet:** note counting at till close, kitchen queue, room bills, sauna guest details and tag numbers, bulk product switches, expenses, banking, ledger PDF, emailed reports, legacy data import (needs a sanitized copy from the owner).
- **Next:** finance (P3): expenses, cash book, ledgers with PDF, and scheduled reports.

## 2026-12-26 — Claude Code handoff

- Added [`CLAUDE.md`](CLAUDE.md) with takeover instructions, baseline revision, source map, deployed demo details, verification gaps, and the next engineering checkpoint.
- Prepared a source-only handoff of the current app, migrations, tests, and planning/deployment documentation. Use the upstream baseline for legacy source and Git history; no credentials, legacy SQL dumps, or live data are needed or packaged.

## 2026-12-26 — Hosted demo preview

- Added `003_demo.sql`, an owner-only **Demo mode** switch, and login-page autofill for the synthetic reception and cashier accounts. Demo accounts are outlet-scoped and read-only. Switching off hides the accounts, blocks sign-in, and revokes existing demo sessions.
- Staged the current milestone on `<server-ip>` using dedicated PHP-FPM, an isolated `<demo-database>` schema, and Nginx bound to a loopback-only port. Migration health passed and demo mode is **on**. Host smoke checks passed for both account cards, demo sign-in, scope and management-route denial, owner switch, session revocation, setup lock, and private source-path denial. PHP lint and JavaScript syntax check passed locally.
- Reclaimed about 79 MiB from a local temp folder by removing this project's disposable local MariaDB instance. Rechecked fresh migrations on the hosted isolated demo rather than reusing the interrupted local schema.
- **Public demo live:** created the DNS-only Cloudflare `A` record for `hmgr.ecoguard.asutdev.site` → `<server-ip>`. Installed a Let's Encrypt certificate on the dedicated Nginx virtual host and configured automatic renewal with an Nginx reload hook. Verified the public HTTPS login page, both demo choices, secure session cookies, demo sign-in and outlet scoping, HTTP-to-HTTPS redirect, and `404` for the setup and private source paths. Demo mode remains enabled.

## 2026-12-26 — Organization and staff scopes

- **Target:** P1.14 and P1.18–P1.25, organization and account-scope subset. Add departments/outlets and enforce property, department and outlet access in the workspace and administration routes.
- Implemented department/outlet creation and renaming, scoped workspace access, account reassignment and session revocation, plus `002_organization.sql` and explicit CLI upgrades with interrupted-migration detection. PHP lint passed. A full local database initially interrupted fresh-install and upgrade checks; the CLI refused to replay the interrupted migration. Fresh installation with the new schema passed at the hosted demo. Upgrade from an earlier release has not yet passed end-to-end.
- **Open gates:** G0 and G1 remain partial. No sanitized deployed legacy schema or representative fixture has been supplied. POS, PMS, finance, inventory and later milestones remain pending.

## 2026-12-26 — Initial platform slice

- Added migration `001_platform.sql`, CLI preparation, a one-time token-gated web installer, property settings, staff accounts and custom roles, account session revocation, and a property audit log.
- PHP lint, disposable MariaDB HTTP integration, and Apache subdirectory access checks passed. The installer locked after use and Apache denied legacy source, configuration and SQL routes. See [`docs/baseline-audit.md`](docs/baseline-audit.md) for evidence.
- Release targets are recorded in [`docs/deployment.md`](docs/deployment.md).
