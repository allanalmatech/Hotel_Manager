# Implementation progress

Update this file in the same change as implementation work. Record what changed, the checks actually run, blockers, and the next step. The roadmap and detailed gate checklist remain in [`ROADMAP.md`](ROADMAP.md) and [`toDo.md`](toDo.md).

## 2026-12-26 — Updates from Git

- Added an **Updates** page for the Super Admin and `bin/update.php`, a helper that runs outside the web process. It follows one configured repository and branch, makes a database backup before migrations, gives the web account rights to new tables, and puts the previous version and data back if a step fails. See [`docs/updates.md`](docs/updates.md).
- Added `hms.php grants` with `database/runtime-grants.json`, and `database/server-changes.json` for releases that need manual server work. No migration.
- **Checks run** on PHP 8.3 and MySQL 8.0: all four `tests/run.sh` suites passed. The new `updates` suite installs from a throwaway repository, runs the site with the restricted runtime grants, and covers refusals, forged requests, a failed migration, an interrupted update and a failed rollback. Page checked in Chromium at 1280 and 390 pixels wide.
- **Not checked:** the systemd units, the Nginx rule and the separate Linux accounts in `docs/updates.md`, MariaDB, and fetching over HTTPS from GitHub through the helper. The server has not been set up for this.
- **Next:** follow `docs/updates.md` on the server, then try one small update from the page.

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
