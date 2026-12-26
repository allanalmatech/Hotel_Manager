# Hotel Management System — Implementation To-Do

Source: `allanalmatech/sauna_manager` (baseline `master`; tree `a24b56e1c696d77109ccdafb9578b58db4d417bc`)  
Companion: `ROADMAP.md` (requirements, architecture, workflow and acceptance criteria).  
This checklist is a live work log. All boxes start unchecked because this expansion has not been implemented or tested. Existing features become complete only after they pass the new requirements.

## Working rules

- Keep order: Phase 0 -> Phase 1 -> Phase 2 -> Phase 3 -> Phase 4 -> Phase 5 -> Phase 6 -> Phase 7 -> Phase 8. Security/release verification applies continuously, not only at Phase 8.
- Mark a task complete only when working code, migration (if needed), permission protection, tests, and docs are present. Record evidence (path, command, result, commit) beneath each completed item. Do not claim tests that were not run.
- When blocked, write **BLOCKED — reason / required decision / proposed safe alternative** and continue only with independent work. Do not silently skip gates.
- One feature branch or verified worktree; incremental coherent commits. Do not force push, change visibility, publish secrets, deploy to production, destroy data or run destructive migrations without owner's explicit permission.
- Reuse verified useful functionality, not legacy defects. Use synthetic/test records; do not add generated or real production guest/staff/finance data to Git.
- All business transactions require server authorization and a durable audit trail; no destructive edit of posted financial data.

## Phase 0 — Repository audit and baseline

- [ ] P0.01 Clone or inspect actual repository, read git status, available branches, HEAD, commit history and applicable instructions.
- [ ] P0.02 Compare HEAD with documented baseline; record changes and revise assumptions (no blind overwrite).
- [ ] P0.03 Inventory first-party PHP/JS/CSS, layouts, SQL, routes, config, hardware files and Composer dependencies.
- [ ] P0.04 Confirm software/runtime versions, current hosting/base path, PHP extensions and local test environment.
- [ ] P0.05 Attempt a reproducible fresh legacy install with sanitized/synthetic records; document commands and errors.
- [ ] P0.06 Inspect `config/db.php`, `sauna.sql`, empty `database/sauna_system.sql` and actual sanitized deployed schema if supplied. Write a schema/column/status drift matrix.
- [ ] P0.07 Inventory all SELECT/INSERT/UPDATE/DELETE, schema changes and action routes for user, stock, sale, service receipt, expense, banking and reports; note route/permission ownership.
- [ ] P0.08 Inventory role names, account enabled-state conventions, session and direct-URL protection, CSRF, upload, error and logging behavior.
- [ ] P0.09 Review default/demo user setup and config/history exposure. Remove production defaults in feature branch, flag rotation of any exposed actual credentials to owner.
- [ ] P0.10 Verify treatment of MySQLi exceptions, payment spelling, fixed-vs-float money and date handling; identify routes vulnerable to inconsistent totals.
- [ ] P0.11 Trace sale/stock concurrency, reprints, receipts, expenses, edits, banking/declaration approval paths and status behavior.
- [ ] P0.12 Inspect executable/cash-drawer integration; keep disabled pending platform/hardware/provenance verification.
- [ ] P0.13 Write characterization fixtures/tests for current login, sale, service receipt, stock, expense, report and banking declaration where runnable.
- [ ] P0.14 Produce old-to-new entity map, migration strategy, backup/restore requirements and prioritised risk register.
- [ ] P0.15 Confirm decisions that affect schema: deployment topology, hotel/department scopes, currency/business date, account/valuation approach, credit/settlement/cancellation policy.
- [ ] **G0:** Repeatable baseline (or precise blocker log), migration map, security risks and proposed architecture recorded; no production changes.

## Phase 1 — Foundation, installation, identity and UI

### Core
- [ ] P1.01 Create incremental folder/module structure, autoloading and shared bootstrap; keep protected legacy adapters where needed.
- [ ] P1.02 Introduce structured local config outside web root and non-secret example; environment dev/test/prod profiles, private storage and error handling.
- [ ] P1.03 Centralize MySQLi prepared operations, result/error handling and transaction boundary; verify strict SQL modes/utf8mb4/InnoDB.
- [ ] P1.04 Add routing/request validation, response/redirect/CSRF utilities, exception logging and request correlation IDs.
- [ ] P1.05 Implement migration registry, version/unique locks, numbered migration runner, reference seeds and separate synthetic development seed.
- [ ] P1.06 Establish money fixed-point utilities, tax/rounding abstraction, business time and date ranges.
- [ ] P1.07 Implement document sequences and unique request-id/idempotency pattern.
- [ ] P1.08 Establish test tooling for unit/integration/browser E2E and repeatable isolated MySQL test schema.

### Installer and settings
- [ ] P1.09 Implement secure install wizard/preflight for Apache/PHP/extensions/MySQL/permissions/storage.
- [ ] P1.10 Validate connection/config; refuse to overwrite unrelated/existing DB; install lock and restartable failure path.
- [ ] P1.11 Create unique first super admin; no hardcoded creds, fixture accounts or runtime DB DDL.
- [ ] P1.12 Write config atomically, run migrations/health check, disable setup route and sample scripts after successful install.
- [ ] P1.13 Configure business name/logo/colors/contact details, timezone/currency/financial periods and business date.
- [ ] P1.14 Build editable departments, properties (single initial property), outlets, stock locations/tills and module toggles.
- [ ] P1.15 Configure payment IDs/aliases, tax codes, receipt settings, numbering, operational workflow defaults.
- [ ] P1.16 Document Apache document root, optional supported subdirectory hosting, rights and PHP CLI/Composer setup.
- [ ] P1.17 Implement backup baseline and provide maintenance/health status; full tested uninstall/upgrade in release phase.

### Authentication, roles, scope
- [ ] P1.18 Introduce users separate from employee records, roles, permissions, user-role mappings and scope assignments.
- [ ] P1.19 Seed configurable starter roles: Super Admin, Admin, Manager, Supervisor, Cashier, Waiter/Waitress, General Staff, Receptionist; optional Finance/HR/Storekeeper/Housekeeping roles.
- [ ] P1.20 Register granular action permissions and explicitly scope to permitted property/department/outlet/till/own or assigned record.
- [ ] P1.21 Build centrally enforced deny-by-default `authorize(action, resource)` checks for all new and retained routes/API/exports/print.
- [ ] P1.22 Create role editor, custom roles, permitted user registration, limited delegation, protected super-admin assignment, last-admin safeguard.
- [ ] P1.23 Secure authentication (password verify/hash/rehash, CSRF, rate limiting, session regeneration, secure flags, idle/absolute timeout, logout).
- [ ] P1.24 Account status/disable/password reset/change, revoke sessions on deactivation and privilege updates; optional MFA/step-up for privileged actions.
- [ ] P1.25 Authorization-aware navigation, dashboards and service access; test module hidden vs direct requests, horizontal/vertical scope denial and self-escalation.
- [ ] P1.26 Implement private file upload/download policy and redacted logs. Ensure config, backup and attachment paths not publicly reachable.
- [ ] P1.27 Define shared audit event model (actor/role, action, object, reason, safe before/after, scope/time, correlation ID); append-only interface.
- [ ] P1.28 Implement common approvals: pending/approved/rejected, target/version/idempotency, reason, thresholds, requester/reviewer separation and notification.
- [ ] P1.29 Build permission-aware notification inbox and acknowledgement, approval queue and history.

### UI
- [ ] P1.30 Establish design tokens, local icon system, readable typography, navigation by area, light theme and optional dark mode, reusable cards/forms/tables/statuses.
- [ ] P1.31 Build touch-friendly simple worker workspace (minimal permitted actions) and role-specific admin shell.
- [ ] P1.32 Implement per-user and business-default accessible tooltips/tour toggle, help text, training/quick-reference.
- [ ] P1.33 Test responsiveness, focus/keyboard, touch targets, contrast, loading/error/empty state, reduced motion.
- [ ] **G1:** Fresh install/locked installer, permission tests, scoped custom role, migrated account sign-in, audit/approval demo, safe config and navigation pass.

## Phase 2 — Product/services, POS and cancellation

### Catalog and basic stock
- [ ] P2.01 Model unified catalog item with product/service type, category, unit, pricing, tax eligibility, active/approval status and outlet mapping.
- [ ] P2.02 Implement product create/edit/deactivate, SKU/barcode/optional image, stock tracking, unit and price/cost history.
- [ ] P2.03 Implement service registration (fixed/per quantity/per duration/per person/per night/custom approved price); fulfillment team, slot/resource, capacity/configurable options.
- [ ] P2.04 Add generic service categories and optional sauna-specific session metadata (tag/locker/valuables return workflow with restricted access).
- [ ] P2.05 Service/product templates and favorites per outlet; historical snapshots unaffected by future edits.
- [ ] P2.06 Implement location balance and append-only initial movement ledger, opening stock and approved adjustment; no app-side balance overwrite.
- [ ] P2.07 Implement transactional stock validation/decrement/reservation and rollback; re-check sellability/price in the transaction, nonnegative default.
- [ ] P2.08 Test simultaneous orders against last units, multiple lines/lock order, repeated requests and rollback; reconcile movements vs stock balances.

### Order and checkout
- [ ] P2.09 Model orders/order lines with separate order, fulfillment and payment states; scope, source and worker/cashier attribution.
- [ ] P2.10 Implement new touch POS: category tiles, search/scan, favorites, cart, quantity/notes/options, order context, clear total and status.
- [ ] P2.11 Mix catalog products and services in one order; enforce booking requirements or route bookable services to reservation workflow.
- [ ] P2.12 Server calculate price/tax/discount/total precisely; restrict overrides/discounts and snapshot original price/cost.
- [ ] P2.13 Order draft, hold, submit, modify-before-post within policy; avoid double submissions; fulfillment queue and status.
- [ ] P2.14 Add role scopes: waiter take/send order, cashier settle in assigned till, staff complete targeted tasks.
- [ ] P2.15 Model separate payments/allocations and normalized methods; partial/split payment, due/change, payment reference and confirmed/pending state; no sensitive card data.
- [ ] P2.16 Add authorized room-folio charge abstraction (enable full PMS linkage in Phase 4; do not report as immediate cash).
- [ ] P2.17 Open/close till shift and record cash movements with actor and outlet; reject posting cash outside required open shift.
- [ ] P2.18 Transactionally commit order, inventory events, payment/receipt identifiers and financial source events/outbox; no false success.
- [ ] P2.19 Establish Finance posting contract and minimum posting integrity now; require Phase 3 reconciled journal before production launch.
- [ ] P2.20 Generate immutable receipts with business/outlet, lines, references, timestamps, payment breakdown; safe lookup and reprint same number marked COPY with audit.
- [ ] P2.21 Test 58mm/80mm print and A4/PDF layout, barcode/QR lookup permissions, print failures/retry without duplicates.
- [ ] P2.22 Provide optional hardware adapter interface; no arbitrary process execution; test selected physical device only if available.
- [ ] P2.23 Handle disconnected/network failure: don't falsely settle; retry same idempotency key; preserve non-sensitive unposted draft when appropriate.
- [ ] P2.24 Perform low-computer-skill usability trial on synthetic items; simple sale target roughly 3–5 meaningful taps after setup (document actual counts).

### Cancellation and adjustments
- [ ] P2.25 Create order/line cancellation request form: reason, requested quantities and evidence; visible pending status, no deletion.
- [ ] P2.26 Enforce distinct request vs approval permission, scoped reviewer, amount threshold, segregation of duties; no self-approval by default.
- [ ] P2.27 Rejection restores state safely; approval determines unpaid void/paid credit/refund as applicable; original remains.
- [ ] P2.28 Implement partial reversals with financial/physical disposition distinction, safe stock returns only when verified; never return consumed services automatically.
- [ ] P2.29 Separate refund execution/verification; show refund pending or failed until confirmed; no invented settlement.
- [ ] P2.30 Lock target and decision idempotency; prevent two reviewer actions or duplicate refund/reversal.
- [ ] P2.31 Audit request, review, reversal, refund outcomes and receipt status. Notify requesting worker.
- [ ] P2.32 Migrate/adapt legacy sauna service receipts and product sale routes; protect historic lookup and ensure new orders use one flow.
- [ ] **G2:** Mixed order paid once, authorized receipt/reprint, exact totals/stock, authorized fulfillment, pending cancellation and authorized review, concurrent sale safety. Test cashier/waiter direct-call denial.

## Phase 3 — Financial platform and intelligent expenses

- [ ] P3.01 Confirm chart-of-accounts template, recognition, cost/valuation and tax policies with finance owner; document assumptions separate from facts.
- [ ] P3.02 Implement accounts, periods, journal header/lines and department/service attribution; ledger balanced invariant and unique source-event ID.
- [ ] P3.03 Implement central posting service accepting order charges, payment allocations, guest advance/deposit, stock consumption, expense payable/settlement, cash transfer, adjustment/reversal.
- [ ] P3.04 Require atomic balanced posting with source events, idempotent retries and error queue; closed-period validation, safe reversal referencing original.
- [ ] P3.05 Replace separate POS/receipt totals with posted facts; prove deposits/transfers/folio settlements not counted twice.
- [ ] P3.06 Implement shift open/expected cash/count/variance and close approval; compute from actual cash receipts/refunds/authorized cash movements; noncash excluded.
- [ ] P3.07 Cash deposits/banking transfer and external reference/reconciliation, audit corrections; map legacy declaration and edit request statuses.
- [ ] P3.08 Expense categories/cost centers/suppliers, draft/submission, private evidence files, approval/rejection and post/pay states; require relevant permissions.
- [ ] P3.09 Replace direct expense deletion/posted edits with request/reversal/adjustment; preserve original amount and history.
- [ ] P3.10 Configure budgets per period/department/category; budget versus actual, trend/threshold, repeat reference and missing evidence flags with reasons and review/disposition.
- [ ] P3.11 Build chart of accounts and journal browse, account drilldown, date/method/department/service filters, permission-aware ledger and export endpoints.
- [ ] P3.12 Build cashbook, bank/cash summary and reconciliation, AR/AP/deposit aging, trial balance and income/balance statements with validated definitions.
- [ ] P3.13 Expense ledger and service revenue/direct-cost/contribution outputs; distinguish net cash, revenue and profit; show missing cost attribution.
- [ ] P3.14 Period close/reopen with pending shift/adjustment checks, explicit reason and authority; protect closed periods.
- [ ] P3.15 Generate printable PDF and CSV for core cash/expense/ledger/reconciliation reports; exact filters, totals, document identity, export audit.
- [ ] P3.16 Write golden financial fixtures: mixed sale, folio receivable and payment, deposit, expense and payment, banking transfer, stock cost, reversal, split settlement; assert debit=credit and reports reconcile exactly.
- [ ] P3.17 Finance authority approves opening balance, legacy/period conversion and illustrative postings before live use; record unresolved assumptions.
- [ ] **G3:** Balanced journal, correction history, shift variance, expense approval/flags and PDF ledger all reconcile with fixtures and finance review.

## Phase 4 — Property Management System and hotel operations

- [ ] P4.01 Model guest/reference records, secure private data, search scope, retention and minimal fields; prevent unauthorized guest exports.
- [x] P4.02 Room types/rates, capacity, room inventory, amenities/status, out-of-service periods, room availability calendar.
- [x] P4.03 Booking/reservation for single/multiple rooms, dates, guests, agreed rate, booking status, deposit; expiring tentative holds.
- [x] P4.04 Prevent overlapping confirmed/held room-night allocations transactionally; test concurrent reservation of last room.
- [ ] P4.05 Reservation edits, authorized cancellation/no-show policy, group booking; preserve change history.
- [x] P4.06 Walk-in/check-in: available clean room assignment, check-in date/guest/rate, deposit and folio opening.
- [x] P4.07 Active folio and charge lines, nightly room charges, POS/service charges, balance/pending payment and deposit allocation.
- [x] P4.08 Implement room-charge from POS to valid in-house folio (scoped lookup and approval rules); guest balance increases without cash or duplicate income.
- [ ] P4.09 Night audit job by property/business date; check status, post each eligible charge once, record rerun and exceptions; handle no-shows per policy.
- [x] P4.10 Checkout: review bills and payments, approved credit arrangement if permitted, invoice/receipt, folio close, housekeeping task.
- [ ] P4.11 Housekeeping statuses/tasks and staff assignment, mobile completion, inspection, handover; independent occupancy vs cleanliness.
- [ ] P4.12 Generic resources/services booking (capacity, slot/availability, price units, lead time, conflicts, fulfillment and completion), link to orders/folios.
- [ ] P4.13 Sauna migrated as configurable service with appropriate sessions/optional metadata and privacy controls; verify legacy parity.
- [ ] P4.14 Reception/manager dashboard: arrivals/departures, availability, room status, outstanding folios and service bookings.
- [x] P4.15 Occupancy/room-night, ADR/RevPAR definitions and reports; distinguish sellable room-night vs occupied; handle zero denominator.
- [ ] **G4:** Reserve -> check in -> service/order to folio -> night audit rerun -> pay/checkout -> dirty/clean room. No duplicated booking or revenue. MVP ready for pilot only after applicable P8 tests.

## Phase 5 — Inventory, procurement, assets and service resources

- [ ] P5.01 Develop multiple store/outlet locations, availability/reservation/in-transit/damaged/quarantine states and unit conversion.
- [ ] P5.02 Movement categories, reference events, batch/lot/expiry when needed and documented cost method; reconcile balances.
- [ ] P5.03 Stock transfer request/issue/acceptance, partial receipt, rejected/damaged handling; no availability in destination until accepted.
- [ ] P5.04 Stock counts/count lines and variance approval with expected-vs-counted snapshots; no direct quantity overwrite.
- [ ] P5.05 Supplier registration/contact and history, purchase requests with approval/department, purchase orders quoted/confirmed.
- [ ] P5.06 Partial goods receiving and inspection, PO outstanding terms, accepted stock moves only; supplier invoice/AP or expense link, no duplicate payment.
- [ ] P5.07 Product/service stock recipes/consumables usage with appropriate quantity/unit support; one consumption policy, correction and waste tracking.
- [ ] P5.08 Low-stock alerts, reorder dashboard, stock aging/usage/valuation; explain shortages, surface missing costs.
- [ ] P5.09 Asset/resource registry, custody/location, condition, service intervals, maintenance history and cost attribution.
- [ ] P5.10 Maintenance work order/task with assignment, due, status, evidence and blocked room/resource dates.
- [ ] P5.11 Test concurrent movement, count and sale; transfer/purchase partial and return reconciliation, scope and approval controls.
- [ ] **G5:** Stock ledger and valuation reconcile; accepted receipts/transfer exactly once, counts and asset/resource records scoped.

## Phase 6 — HR, staffing and performance

- [ ] P6.01 Employee profile/ID, department/outlet/job/status, work contact and restricted fields, optional login association, history.
- [ ] P6.02 Staff onboarding/offboarding/role delegation, account revoke, retain historic attribution; staff without accounts supported.
- [ ] P6.03 Schedule shifts/rotas, duty allocation/assigned work, handover; avoid ship of complex payroll calculations unverified.
- [ ] P6.04 Attendance event capture/review, correction requests, leave requests and approval, own-record view.
- [ ] P6.05 Restricted employee docs and pay-related fields with explicit field/record access permissions, privacy-aware export controls.
- [ ] P6.06 Configure performance indicators by role: attributable orders, fulfillment/task completion, workload, attendance with approved leave and reconciliation context; show definition, data gaps and period.
- [ ] P6.07 Add goals, supervisor reviews, staff acknowledgement and correction workflow; no covert monitoring or automatic punitive decisions.
- [ ] P6.08 Optional approved attendance/payroll preparation export with verified field mappings; no fabricated statutory calculations.
- [ ] P6.09 Manager/team dashboards and staff personal workspace; test staff cannot read unrelated employee data, salary or departmental records.
- [ ] **G6:** Employee onboarding -> scoped task/shift -> approved attendance/leave -> review; deny unauthorized records/export.

## Phase 7 — Reports, dashboards, automatic email and UX polish

- [ ] P7.01 Establish a report registry with metric definitions, allowed dimensions, source facts, filters, time/currency basis and permission scopes.
- [ ] P7.02 Owner dashboard: actual revenue, cash flow, expense trends, occupancy, service mix, controls/alerts; differentiate metrics and states.
- [ ] P7.03 Operations, reception, stock, finance, cashier, supervisor and HR role-specific dashboards; drilldown to source evidence only if allowed.
- [ ] P7.04 Implement date/service/department/outlet/property/staff/payment/report-state filter model and accessible result tables/charts.
- [ ] P7.05 Report inventory: accommodation, service/product performance, receipts/payments, cancellations/refunds, expenses/budgets, movements/valuation, resource utilization/maintenance, finance statements, HR/shift metrics and audit.
- [ ] P7.06 Export real generated PDFs, printable A4 pages, safe CSV with stable columns/numbering and consistent totals; receipt print size retained. Use local assets.
- [ ] P7.07 Report run snapshots with scope, filters, generated time, run actor/scheduled job, file checksum/reference, privacy/TTL.
- [ ] P7.08 SMTP configuration and secret storage, safe test send to verified recipient, failure handling; no production emails in test.
- [ ] P7.09 Authorized report subscriptions: selected report/services, scopes, daily/weekly/monthly/quarterly/annual schedule, timezone, period, approved recipients, format, enabled state.
- [ ] P7.10 Validate recipient authorization/scope at schedule and send time; verify changes, audit runs, safe default no sensitive personnel/guest attachments.
- [ ] P7.11 Background job queue/outbox + CLI cron worker, exclusive job lock, dedup by recipient/period/subscription, retries/backoff, schedule-run log, failed-send alert.
- [ ] P7.12 Verify complete periods/timezone, duplicate job rerun, failure/retry without duplicates as far as delivery acknowledgement allows, role revocation and pause.
- [ ] P7.13 PDF/report totals reconcile with journal/stock/source views; reports explain missing data, no misleading KPI default.
- [ ] P7.14 UI polish: typography/icons/status, consistent empty/loading/error states, mobile/tablet/admin layouts, tooltip/tour enable/disable, accessible keyboard/touch.
- [ ] **G7:** Actual report PDF/CSV and matching visible totals, verified scheduled aggregate report in test mail, duplicate-run prevention, scope/privacy checks.

## Phase 8 — Migration, security, testing and release

### Migration and resilience
- [ ] P8.01 Versioned migration/import CLI with dry-run and unique legacy mapping; source backups and read-only import.
- [ ] P8.02 Normalize old users/roles/statuses/permissions with owner-reviewed mapping; invalidate demo credentials.
- [ ] P8.03 Import services/products, historical receipts/sales/lines and expense/banking adjustments, audit/settings with original IDs and timestamps; track unknowns/orphans.
- [ ] P8.04 Reconcile historical counts/totals by service/date/payment/status, duplicate/missing records; record discrepancies and obtain finance signoff.
- [ ] P8.05 Import current stock as verified opening balances or explicit historical movement strategy (not both); don't consume historical sales against current balances.
- [ ] P8.06 Finance opening balance strategy and cutover reconciliation; protect legacy archive read-only.
- [ ] P8.07 Re-run importer safely, compare results, test failure/resume and rollback to backup; publish migration report.
- [ ] P8.08 Backup and restore DB+files with private storage, manifest/checksum, encryption/retention and documented off-host setup; validate restored reports and attachment access.
- [ ] P8.09 Upgrade flow with preflight, verified backup, maintenance lock, migration runner and post-health; rehearse previous-version upgrade and restore rollback.
- [ ] P8.10 Uninstall authorization + recent re-auth, list installation-owned artifacts, verified data backup/export, default preserve business data, stop/suspend scheduled jobs, revoke secrets/session; separate explicit destructive mode; manual instructions for hosting limits.
- [ ] P8.11 Test install/uninstall on disposable Apache/MySQL target; no unrelated file/database deletion; installer unavailable once configured.
- [ ] P8.12 Prepare release ZIP with locked dependencies/locally served assets, installation instructions, config example, license/attribution, version and checksum; no credentials/production backups.

### Security and product test
- [ ] P8.13 Route/permission inventory matches actual routes including legacy PHP paths, exports/print, API endpoints, scheduled jobs; deny direct scope bypass and privilege escalation.
- [ ] P8.14 Validate inputs/prepared queries, output escape, CSRF on mutations, headers/session/rate limits, sensitive log redaction and attachment access/type/size.
- [ ] P8.15 Verify no direct config/storage/vendor/setup exposure, backups secured, production error handling, no unsafe default/sample users or shell execution by web requests.
- [ ] P8.16 Run dependency audit and available static checks/tests; assess bundled executables/assets and licenses. Remove only obsolete components verified unused.
- [ ] P8.17 Unit/integration/E2E run on clean DB; concurrency/idempotency, transaction rollback, period close, partial cancellation/refund failure and reservation collision tests.
- [ ] P8.18 Cross-check journals balance, receipt order totals, deposits/settlements, shifts, stock, booking and PDF report output; compare historical reconciliation.
- [ ] P8.19 Measure POS and report performance with representative synthetic dataset, indexes/pagination, reliable behavior on low-end tablets/PC and network loss.
- [ ] P8.20 Accessibility/usability test with worker tasks; print on representative 58/80mm and A4 hardware or disclose if physical hardware unavailable; check layout/page breaks.
- [ ] P8.21 Test scheduled reports and SMTP failure/cron health; ensure deployment guide states how to set up actual scheduler.
- [ ] P8.22 Conduct pilot UAT for staff roles and owner/finance; document acceptance outcomes and open risks honestly.
- [ ] P8.23 Deliver ERD/architecture, installer/admin guide, POS/worker quick guide, security/permissions matrix, report definitions, migration/backup/uninstall guide, release notes and test evidence.
- [ ] P8.24 Create production cutover checklist with owner-authorized maintenance window, backup, legacy write freeze, reconciliation, signoff and rollback criteria.
- [ ] **G8:** Fresh install, upgrade, backup/restore, safe uninstall, migration reconciliation, workflow/negative-permission tests and operational/finance signoff passed. No claim of production readiness if any essential gate is blocked.

## Progress record — append after each work session

| Date | Phase/task IDs | Changed files/commit | Checks actually run + result | Decisions, risks or blockers | Next task |
|---|---|---|---|---|---|
| 2026-12-26 | Planning only | No source changes | Targeted static repository review; not an app runtime test | Confirm actual deployed DB and business rules | P0.01 |
| 2026-12-26 | G0 partial; first G1 slice | `app/`, `bin/hms.php`, `public/`, `database/migrations/001_platform.sql`, `tests/platform-http.php`, `docs/` | Matching baseline cloned; legacy schema bootstrapped on isolated MariaDB; new setup and identity HTTP tests passed; Apache blocked private and legacy routes | **BLOCKED — full legacy parity**: no sanitized deployed schema or fixture; verify target PHP/MySQL and accounting policies with owner. See `docs/baseline-audit.md` for evidence. | Finish legacy characterization and remaining G1 permissions/scopes, approvals, and installation hardening before POS work. |
| 2026-12-26 | Checkpoint; P2 core | `app/Catalog.php`, `app/Pos.php`, `app/Money.php`, `app/views/`, `public/`, `004_catalog_pos.sql`, `tests/` | `tests/run.sh`: platform, POS and 001-to-current upgrade passed on PHP 8.3 / MySQL 8.0; Chromium screen check | Backup/restore, restricted grants, printer and scanner not yet tested. G1 and G2 remain open. | P3 finance |
