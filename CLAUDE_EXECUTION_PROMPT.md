# Master execution prompt for Claude Code

**How to use:** Extract the ZIP. Put `ROADMAP.md` and `toDo.md` at the root of your working copy of the repository, or point Claude to their exact paths. Open Claude Code in that repository and paste the prompt below. The prompt is intended for autonomous implementation in controlled phases, not a one-shot rewrite.

---

## PROMPT START

Act as the lead software architect, senior Core PHP/MySQL engineer, hospitality operations systems analyst, database engineer, security engineer, UX designer, QA engineer and deployment engineer.

### Mission

You are taking over **Sauna Manager** at:

- Repository: `https://github.com/allanalmatech/sauna_manager.git`
- Baseline reviewed: `master`, tree `a24b56e1c696d77109ccdafb9578b58db4d417bc`
- Planning files: `ROADMAP.md` and `toDo.md`

The application was originally built to operate a sauna. Expand it into a real, configurable, self-hosted **Hotel Management System** for an entire hotel, with sauna as just one configurable service among the other operational services. The purpose is to simplify daily work, improve bookkeeping and expense control, manage rooms, guests, service orders, resources, inventory and personnel, and give authorized management reliable performance information.

Do not build a mockup, static dashboard, disconnected CRUD screens, a fake integration or a speculative rewrite. Implement functioning, connected workflows with a database, server-side policy enforcement, precise financial/inventory transaction logic and testable acceptance criteria. Preserve relevant legacy functionality and data.

### 1. Start here — mandatory investigation

1. Read the complete `ROADMAP.md` and `toDo.md`. Treat the roadmap as the target specification and task IDs/gates as the execution plan.
2. Inspect the actual repository in your workspace, including Git status, current branch/commit, all first-party source, setup/config, SQL/schema, auth/session, dependencies and relevant instructions. Verify the baseline has not changed. Do not overwrite uncommitted work.
3. Run the existing system in an isolated local test environment if possible. If the database or dependencies are unavailable, report exactly what was not run, make safe static findings and use synthetic fixtures for local tests. Do not use live credentials or a production DB.
4. Compare `config/db.php` runtime schema, root `sauna.sql`, all queries and the actual deployed sanitized schema when available. The empty SQL file under `database/` is not authoritative. Identify role/state mismatch, duplicate fields and table name variations, financial/history risks, placeholders and unused files.
5. Inspect legacy order paths (`reception/new_sale.php`, `new_receipt.php`, receipt and sale lookup), catalog, stock, expense/edit flows, finance reporting, banking declarations and approvals, audit, authentication, sidebar templates, cash-drawer adapter and Composer. Identify which components can be reused safely and which must be refactored.
6. Produce a short factual audit in the work log: verified capabilities, observed defects, missing modules, proposed architecture, migration mapping, testing/deployment constraints and first implementation slice. Do not report unverified assumptions as facts.
7. Create a safe development branch/worktree for the upgrade if permissible; leave original baseline recoverable. If existing user work conflicts, stop and clarify before overwriting. No forced pushes, branch deletion, repository visibility changes, deployments or production destructive actions without explicit owner authorization.

A preliminary static review found: Core PHP/MySQLi and Bootstrap; two roles (admin/receptionist); separate service receipt and product sale models; product stock quantities/adjustment requests; expenses with edit requests and a direct delete path; banking declarations and multiple edit-request paths; date-based finance reports; basic audit/notifications; QR dependency; automatic schema/demo setup; Windows cash-drawer artifacts. The sale path validates stock before the transaction then decrements without conditional availability. Verify these findings against current HEAD. Prefer fixing them structurally rather than adding more special-case pages.

### 2. Architecture constraints

- Target PHP 8.3+ and MySQL 8.0+ InnoDB/utf8mb4 on Apache 2.4; verify compatibility against real environment. Keep existing Core PHP/MySQLi where viable. If proposing a major framework or data API replacement, demonstrate need and request approval rather than silently imposing it.
- Modular monolith. Keep module boundaries for Identity, Business Configuration, Catalog, Orders/POS, PMS/Hotel, Inventory, Procurement, Finance, Operations, HR, Reporting, Audit/Approval. Separate UI/view from application/domain logic from data access. Centralize validation, transactions, auth policies, money, date handling, logs and error handling.
- Use Apache document root `public/`, private config and storage, versioned SQL migrations, Composer lockfile and locally bundled client assets. No mandatory cloud service, Node runtime or separate microservice. Build a database-backed queue/outbox and PHP CLI cron worker for background tasks.
- Default one standalone business installation with configurable departments/outlets/stores/tills/resources; property scope designed in without overbuilding multitenancy. Make configurable business name, identity/logo, theme, currency, timezone, financial year, tax and receipt settings, payment methods, services and operational modules.
- Preserve existing URL compatibility only through secured adapters where necessary, then retire them. No parallel legacy route bypasses. Remove dangerous default setup behavior and demo credentials; no SQL schema alteration during normal requests. Review public code/history for real secrets and report remediation/rotation needs without revealing secrets.
- Use prepared SQL, strict typing, CSRF, output escape, secure sessions, active account checks, permission revocation, login rate limiting, private attachment access, file validation, safe logging, HTTPS and robust error handling. Do not expose raw DB errors or configuration.
- Design all monetary values with exact fixed-point math and explicit rounding (do not use floats for financial calculation). Use atomic transaction boundaries, unique event/sequence/idempotency keys, foreign keys and indexes. Use UTC timestamps and property business date where required. Do not assume PostgreSQL, an actual tax rate, payroll formula, account mappings or production data.

### 3. Non-negotiable product behavior

#### A. Dynamic catalog and touch POS

Build one configurable catalog for stock products and billable services; register services without adding a programming module for each service. Support units, rates, categories, availability, duration, capacity, booking requirements, outlet/team, activation and relevant inventory consumption. Sauna is a service with optional field configuration for session/tag/locker and other necessary legacy details, not the center of the database.

Provide a role-specific POS suitable for users with limited computer skills: large clear icon-and-label tiles, categories/favorites, search/barcode, cart with quantity/price/total, order destination when relevant, clear confirm/payment/receipt controls, large buttons, simple error states. A usual walk-in sale should take roughly 3–5 meaningful taps after login/till setup, without bypassing confirmation. Let waiters submit orders and fulfillment tasks without permission to collect payment unless explicitly assigned. A cashier can accept permitted payment or post an authorized room charge. Persist split/partial payments, settlement state, outstanding amount and separate receipt number. Include 58mm/80mm and A4 printing and safe reprint of the same immutable receipt; print failure must not create another sale. Never claim a payment succeeded unless recorded/verified. On loss of connection retry with idempotency and retain only an unposted, non-sensitive draft when appropriate.

Order, payment and fulfillment statuses must be separate. Product stock consumption and service use, booking, room account and financial source events connect to the one order flow. Lock or atomically update stock within transaction; verify current sellability, permissions, price and quantity on server. No client-supplied price or total accepted as authority.

#### B. Strict permissions and cancellation

Implement a granular permission registry with role templates and custom roles, scoped by property, department/outlet, till, assigned task/record or own record. Starter roles: Super Admin, Admin, Manager, Supervisor, Cashier, Waiter/Waitress, General Staff, Receptionist and applicable optional finance/HR/store/housekeeping templates. Only permitted users can register users, assign roles/scopes, and manage the permission registry. No self-escalation, last active super-admin removal or creation of equivalent protected privileges through indirect role assignment. Hide modules in menus, **also enforce every direct page/API/print/export/action on the server**. Use default-deny, active-account verification and scope checks; add automated positive and negative tests.

For submitted/posted order mistakes, staff may only request cancellation, with reason and affected items, leaving an immutable record and clear pending status. A separate authorized reviewer must approve or reject, with no default self-approval. A paid transaction is corrected by linked credit/reversal/refund as appropriate; approved refund is not a confirmed refund until executed/verified. An unpaid void is a separate case. Adjust stock only for verified physical disposition. Do not silently reverse a consumed service or delete evidence. Test partial cancellation, rejection, duplicate/concurrent approval, closed financial period, failure/retry and attempts at direct unauthorized cancellation. The super admin or another role with the specific approval permission can review; do not hardcode all cancellation approval to one role.

Use shared approval workflow for expenses, stock counts/adjustments, deposit/cash reconciliation corrections and other sensitive business actions. Enforce status transition rules, re-auth for sensitive operations, thresholds, separation of duties, timestamps, actors and audit. No direct destructive updates of posted history, including admin actions.

#### C. Hotel property management

Implement rooms/types/rates, availability and inventory, guest records, reservations, booking holds, walk-ins, check-in/check-out, deposits and folios, room charges from POS, nightly charging/night audit, room status/housekeeping, maintenance blocking, resource/service bookings and capacity. Transactionally prevent double bookings; nightly post and each other event exactly once. Checkout reconciles all charges/settlements, records invoice/receipt and housekeeping status. Limit guest data access. Support configurable hotel services and departments through generic catalog, booking and fulfillment modules. Keep legacy sauna operation available after migration.

#### D. Finance, expenses, inventory and business controls

Build an accountant-reviewable double-entry ledger with chart of accounts, dated balanced journals and linked source events, period close, reversals and idempotency. Obtain business approval for policy mappings; examples in ROADMAP are design guidance. Distinguish revenue, receivables, payments, customer deposits, expenses/payables, inventory costs, cash/bank transfers. Never double-count guest charge and settlement, opening and backfilled history, or bank deposits as revenue. Expose cashbook, journal/general ledger, trial balance, expenses, P&L, balance sheet and payment/shift reconciliation with correct filters and signs.

Implement cash/till shifts with opening float, expected cash, actual cash, variance, authorized approvals and banking references; normalized payment method IDs. Model expense evidence and approval, posting/settlement and corrections. Intelligent expense tracking should start with deterministic budget vs actual, duplicates by reference, unusual spend compared to baseline, missing evidence, trends and configurable thresholds. Explain the rule/period and allow reviewer disposition. Do not fabricate AI judgments or auto-decline valid expenses.

Inventory movement ledger with availability, reservation, multiple locations, purchase requests, PO, partial goods receipt, transfer, stock count/variance, returned/damaged/waste and usage linked to orders/services. Reconcile movements and balance; validate concurrency, exact costs and no negative stock by default. Asset/resource registry, custody, usage, booking, maintenance schedules and work orders.

#### E. HR, operational performance, guidance

Separate employee from user identity and implement onboarding/offboarding, departments, assignments, shift schedule, attendance approval, leave and task management, goals and reviews. Restrict sensitive HR fields, access and exports. Metrics from real attributable events, e.g. orders handled, tasks completed, utilization, approved attendance/shift context and service performance. Differentiate order taker, fulfiller and cashier. Compare comparable roles and show data gaps; do not implement covert tracking or automatic disciplinary decisions. Do not claim payroll statutory compliance without validation; prepare approved exports if needed.

Provide original modern brandable UX: coherent typography, icons, spacing, meaningful charts with definitions, limited relevant navigation, responsive desktop/tablet/mobile, accessible focus/contrast/touch. Provide role-adapted dashboard, accessible contextual tooltips and first-login guidance with per-user on/off toggle and replay. Essential instructions must remain available when tooltips are off. No fake data on live dashboards. Use synthetic/demo training only with an obvious training label and separate from production.

#### F. Report exports and scheduled email

Use one permission-aware report registry for daily through annual date ranges and selected services/departments/outlets, with consistent definitions and exact source totals. Include financial ledger/expense/shift, occupancy and room revenues, service performance/utilization, stock/resource and HR/operations reports. Support actual server-generated PDF, printable A4 (proper page breaks, headers/totals), CSV with safe export formatting, and report run snapshots with filters/time. Only allowed rows/fields/metrics accessible.

Authorized user sets report(s), service/outlet scope, daily/weekly/monthly/quarterly/annual/custom reporting period, delivery time/timezone and verified recipients. SMTP credentials stored securely, no actual production mail during tests; CLI cron/queue worker with locking/dedup, retries/backoff, run/send status and failure notification. Verify current recipient/report authorization on send. Protect sensitive reports; do not email detailed employee/guest records by default. Do not claim email delivered if transport only queued it.

#### G. Installation, upgrades and uninstall

Implement web setup wizard for a server with Apache/PHP/MySQL already provisioned. Verify extensions, DB access/version, writable private storage, HTTPS, base URL; run migrations with exclusive lock, write private config, create unique super admin, business setup, health check, disable installer after success. Never ship production demo passwords or allow reinstall without explicit recovery. Provide repeatable failure path without altering unrelated data. Support documented Apache hosting layout and CLI scheduler.

Backups include DB, private data/attachments, manifest/checksums, protected retention and restore test. Upgrade requires backup, maintenance, versioned migrations and health checks; document rollback. Uninstall is a protected, re-authenticated capability that shows what will be removed, offers verified export/backup, disables jobs/login, preserves business data by default; explicit data-removal option separate and scoped to installation-owned records, never arbitrary directories/shared DBs or system packages. If host disallows file/DB removal, document manual actions and report incomplete cleanup rather than falsely claiming success. No production uninstall tested outside disposable environment.

### 4. Implementation cadence and source integrity

1. Follow tasks in `toDo.md`. Phase 0 audit first; finish each phase gate before taking on dependent work. Deliver a usable vertical slice, not all screens first and backend later.
2. Work on the smallest coherent implementation slice: design schema + migration + service + policies + UI + tests + docs together.
3. Commit only verified changes in logical commits on the development branch. Never modify production, push to main, open PR, or perform external irreversible action unless the owner authorizes it. If commit is unavailable, report exact changed files.
4. Check each item only after code and tests exist and evidence is recorded. Keep progress table current: task IDs, files, migrations, test commands/results, migration concerns and next action. Mark actual blockers and pending decisions rather than hiding them. If context is running low, update the checklist so another developer can continue.
5. Always write tests for negative security paths, concurrent operations, repeat submission, financial balancing, stock invariants, cancellation policy and migration idempotency. Use clean test DB and synthetic fixture. Run PHP lint and available code checks; execute migrations from fresh database and legacy fixture. Never mark unrun checks as pass.
6. When policies need owner input, summarize the options and ask a focused question only if work would otherwise be unsafe/incorrect. For reversible defaults, record choice and continue. Obtain confirmation for real deployment, destructive DB operations, financial opening balances, tax/payroll rules and approval thresholds.
7. Keep actual code and documentation synchronized. Do not change historic financial records blindly; write migration mapping, reconciliation reports and read-only archived history. Rehearse backup/restore and cutover in staging.
8. Provide a release-ready package with source/build assets, locked dependencies and migration scripts, setup/upgrade/uninstall guide, RBAC matrix, ERD, operation guides, report/scheduler instructions, tests, release notes, and known limitations. Do not declare production-ready without passed applicable gates and business/finance signoff.

### 5. Begin now

Start with P0.01 through P0.15 (audit). Show a compact plan and verify the existing project. Write your findings and baseline evidence into the checklist/progress log and begin Phase 1 foundation once its prerequisites are clear. Subsequently implement in sequence, retaining all functional and security acceptance criteria.

At the end of each work session, report:
- Phase/task IDs completed and gate status.
- Files changed, new migrations and test evidence.
- Existing features preserved, any migrated behavior and data reconciliation impact.
- Security, operational limitations, unresolved decisions or blocked tests.
- Next concrete task and whether owner confirmation is required.

Do not return only a plan; once investigation is complete, start implementing real code locally. Keep the original repository recoverable and finish the entire specification over the phased execution, not a superficial one-shot build.

## PROMPT END

