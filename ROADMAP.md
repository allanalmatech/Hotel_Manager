# Hotel Management System — Product & Engineering Roadmap

**Project:** Expansion of Sauna Manager into a self-hosted hotel management system (HMS)  
**Source:** https://github.com/allanalmatech/sauna_manager  
**Prepared:** 26 December 2026  
**Baseline reviewed:** `master`, repository tree `a24b56e1c696d77109ccdafb9578b58db4d417bc`  
**Status:** Implementation specification; no source changes have been made.

## 1. Product direction

Build one connected operational system for a hotel, lodge, guesthouse or similar hospitality business. A hotel should configure the services it actually provides rather than having its workflow hardcoded around sauna operations. The software must help owners understand where money comes from, where it goes, how resources are used and how staff are performing, while giving everyday workers a much simpler interface.

**Core outcomes**

- A receptionist can manage a guest, reservation, check-in, room account and checkout.
- A cashier or waiter can create an order containing available items and services with a few taps, submit it to the proper location, confirm payment within their permissions and print a receipt.
- A service worker can record or complete assigned services without having access to payroll, management dashboards or unrelated financial records.
- Stock, resource bookings, service fulfillment, revenue, payment, expense and adjustment records are linked.
- A finance-authorized employee can reconcile cash, approve corrections, run ledgers and export accurate reports without re-entering operational data.
- Management can compare performance by department, service, location, period and staff responsibility using explainable metrics, not disconnected totals.
- A super administrator can install, brand, configure, manage permissions, upgrade, back up, restore and safely decommission a business installation.
- Authorized owners can subscribe to selected periodic reports delivered to verified email recipients.

### 1.1 Scope and defaults

**Recommended baseline (a design decision, not an existing feature):** a modular monolith using the existing Core PHP and MySQL approach, with one Apache-hosted installation per business. Support multiple departments, outlets, stock locations, tills and bookable resources in that installation; design property IDs and scoped permissions to enable multiple properties under one business later. Do not introduce SaaS tenancy, microservices, a mandatory cloud dependency or a second database in the initial release.

The setup wizard should allow business name, brand, logo, colors, contacts, business date/timezone, currency, financial year start, tax settings, receipt layout, departments, outlets and enabled modules. For a Ugandan installation, UGX and Africa/Kampala can be offered as editable defaults. Do not assume a specific tax rate, tax-reporting obligation, accounting policy or payroll rule. Confirm those choices with the business before production use.

Examples of bookable or billable services: accommodation, meals, sauna/wellness, laundry, housekeeping services, conference rooms, venue hire, fitness access, swimming facilities, transport arrangements, and other business-created services suitable for their operations. A service is catalog data, not a newly hardcoded page for every department.

## 2. Repository-aware assessment

The reviewed tree contains 307 files, 75 outside `vendor/`. A sample of 20 first-party files was read, including authentication, schema, sales, receipts, service/product management, expenses, financial reports, banking approvals and cash-drawer handling. This is a targeted static review, not a runtime or comprehensive security audit; verify the current branch, deployed database and actual behavior before implementation.

| Existing source | Current capability observed | Recommended evolution |
|---|---|---|
| `config/db.php`, `sauna.sql`, `database/sauna_system.sql` | Core PHP with MySQLi, schema created or altered in application code; root SQL export contains 12 named tables; the database-directory SQL file is empty | Versioned migrations and one authoritative schema; remove runtime DDL from normal requests; create new installer and legacy import tool |
| `includes/auth.php`, `login.php`, `admin/users.php` | Session authentication, password hashing/verification, role checking and login CSRF; current admin/receptionist role checks | Central authentication and deny-by-default RBAC, scoped permissions, session revocation, protected user administration; explicit migration of existing roles |
| `reception/new_sale.php`, `reception/sale_view.php`, `reception/sales_list.php` | Product-first POS with grid/cart, server-side product lookup, sale header and lines, stock decrement inside transaction | Unified product/service order and payment model; keep useful interaction patterns, rework posting, validation, concurrency and correction controls |
| `reception/new_receipt.php`, `reception/receipt_view.php`, `admin/receipts.php`, `admin/services.php` | Service receipt flow separate from product sales; customer, service, payment and sauna-specific tag/valuables information | Unified service catalog and receipt document; optional wellness session/tag/locker workflow and historical mapping |
| `admin/products.php`, `reception/manage_stock.php`, `reception/products_entry.php` | Product catalog, stock quantity, approval and adjustment requests | Multi-location stock movement ledger, stock counts, procurement, transfers, usage, approved adjustments |
| `admin/expenses.php`, expense categories and reception expense pages | Expense registration and edit requests; an admin delete operation exists | Expense approval, evidence, budget attribution, immutable posting and approved reversal; prohibit destructive deletion of financial history |
| `admin/banking.php`, `admin/banking_requests.php`, `admin/declaration_edit_requests.php`, `reception/banking_*.php` | Cash declarations and edit/approval workflows with several naming/status variants | Unified shift reconciliation and bank/cash transfer records; reusable approval engine, versioned adjustments |
| `admin/finance_report.php`, `admin/reports.php`, dashboards | Range-based income/expense aggregation from separate receipt/sale/expense tables | Consistent financial facts and journal; service-level reporting, financial statements, exports and scheduled jobs |
| `includes/audit.php`, `includes/notifications.php`, `admin/audit_trails.php` | Audit and notification infrastructure | Structured, redacted, append-only business/audit events and permission-aware approval inbox |
| `assets/css/`, `assets/js/`, shared includes | Local Bootstrap assets, page templates, desktop/mobile navigation | Original design system, responsive shell, role-based workspaces, accessible iconography and optional help |
| `composer.json`, `composer.lock`, `vendor/`, barcode/QR pages | Composer currently requires Endroid QR Code; bundled libraries and receipt barcode/QR handling | Keep justified, maintained dependencies; rebuild release dependencies from lockfile; audit licenses and versions |
| `pos/open_drawer_secure.php`, `pos/cash_drawer_lib.php`, Windows drawer executables | Existing drawer integration includes a server-side process invocation and binary artifacts | Disable by default; isolate as optional, documented local hardware adapter; verify provenance; avoid arbitrary commands and do not assume Linux/remote host can drive a local till |

### 2.1 Immediate prerequisites and issues

1. **Bootstrap safety:** schema and demo data setup occurs in the database configuration path, including development credential seeding. Remove automatic demo accounts and use unique installer-created credentials. Audit public repository/history for real secrets; rotate anything that may have been exposed. Do not commit credentials or live guest/staff information.
2. **Schema drift:** compare root SQL, runtime `ensure_schema()`, all queries and a sanitized deployed schema. Several fields and statuses have overlapping representations; banking request names differ across pages. An empty `database/sauna_system.sql` is not a schema source. Resolve discrepancies via versioned migrations.
3. **Authorization:** a page check for an exact role is not granular permission enforcement. Some POS/receipt paths use login checks. Inventory, order, finance and staff actions must be checked on the server by action and record scope, not just hidden in navigation.
4. **Financial integrity:** existing reports combine separate receipts, product sales and expenses; payment naming varies. Normalize payment methods and distinguish payment from revenue, especially deposits and internal transfers. Use posted, balanced transactions as the source of financial reports.
5. **Stock concurrency:** `new_sale.php` reads and validates stock before beginning the transaction, then decrements stock without an availability condition. Refactor to lock or atomically reserve/decrement inventory inside the transaction, validating active and approved sellability again.
6. **Money precision:** some current paths cast amounts to PHP floats and format money without decimals. Use fixed-point values and explicit per-currency rounding; never trust client-supplied totals.
7. **Deletion and adjustment controls:** replace direct deletion/edit of posted expenses and any equivalent operations discovered elsewhere with reversible, attributable corrections. Retain original records and approvals.
8. **Packaging:** several first-party placeholder files are empty, including the README and functions/JS/scan pages. Do not count files as completed modules. Complete documentation and a fresh install test; retire or protect unused files and setup scripts.

## 3. Application architecture

### 3.1 Deployment target

Recommended minimum: PHP 8.3+, Apache 2.4, MySQL 8.0+ with InnoDB and utf8mb4, HTTPS in production, PHP CLI for scheduled jobs, Composer for libraries, and locally served HTML/CSS/JavaScript assets. Verify real compatibility on the target server. Do not require Node.js in production; a frontend build step is acceptable only if compiled assets are shipped. Prefer server-rendered views with progressive JavaScript/Fetch for touch POS, dashboards and live search.

Retain MySQLi during the migration unless an explicitly justified, tested data-access change is approved. Centralize prepared statements, database transactions, exception handling and repositories. Use strict PHP types, PSR-4 autoloading, dependency injection or a small container, domain/application services and clear module boundaries. Avoid duplicating SQL/business rules across pages.

Suggested evolving structure (adapt incrementally to existing source; not a requirement to delete legacy folders immediately):

```text
app/
  Core/              # routing, DB, auth, validation, policy, events, money
  Modules/
    Identity/        # users, staff, roles, scopes
    Business/        # property, outlet, department, branding, settings
    Catalog/         # products, services, variants, rates
    Orders/          # POS, fulfillment, payment, receipts, corrections
    Hotel/           # guests, availability, reservations, folios, check-in/out
    Inventory/       # stock movements, counts, sourcing, consumption
    Finance/         # expenses, journals, reconciliation, period close
    Operations/      # housekeeping, assets, maintenance, service bookings
    HR/              # staff, attendance, schedules, leave, performance
    Reporting/       # queries, definitions, PDFs, schedules
    Audit/           # events, approvals, notifications
  Views/             # layouts and shared design components
public/              # Apache document root; index.php, compiled/local assets
config/              # non-public defaults; local env outside docroot
database/
  migrations/        # numbered, versioned, immutable after release
  seeds/             # reference data only; optional synthetic demo seed
  legacy/            # staged import and validation tools
storage/             # private documents, logs, reports, backups; no direct URLs
bin/                 # CLI migrate, worker, health checks, backup/restore
tests/               # unit, integration, security, end-to-end, fixtures
docs/                # architecture, install/upgrade, roles, user guide
composer.json
composer.lock
```

Use a single authenticated web entry point or consistently guarded routes. Existing URLs may be protected adapters until retired; never leave an alternate route around authorization. Prefer dependency direction UI -> applications -> domain -> repositories. Define events from successful commits (e.g. OrderPosted, ExpensePosted, StockTransferred, ApprovalDecided). Use database-backed outbox/job queue when an external side effect must follow the transaction; do not send email or print while a money transaction is open.

### 3.2 Conceptual data model

Define IDs, foreign keys, uniqueness, indexes, timestamps, business date, property/outlet context and ownership wherever relevant. Keep live objects separate from posting snapshots; preserve historic price, name, tax, cost and attribution on transactions. The table names below are illustrative, not a demand to create them all immediately.

| Domain | Principal entities |
|---|---|
| Identity | users, employees, roles, permissions, role_permissions, user_roles, scope_assignments, sessions, audit_events |
| Configuration | properties, departments, outlets, settings, module_settings, currencies, tax_codes, payment_methods, document_sequences |
| Catalog | catalog_items, product_details, service_details, item_prices, categories, units, availability_rules, stock_recipes |
| Hotel | guests, room_types, rooms, rate_plans, reservations, reservation_rooms, nightly_allocations, stays, folios, folio_charges, deposits |
| Orders | orders, order_lines, fulfillment_tasks, payments, payment_allocations, receipts, cancellation_requests, credit_notes, refunds |
| Stock | warehouses/locations, inventory_balances, stock_movements, counts/count_lines, suppliers, purchase_requests/orders, goods_receipts |
| Finance | accounts, journal_entries, journal_lines, expenses, expense_documents, budgets, till_shifts, cash_movements, reconciliations, financial_periods |
| Services/resources | resources, bookings, resource_allocations, service_sessions, session_metadata, work_orders, housekeeping_tasks, assets, maintenance_events |
| HR | employee_profiles, job_titles, shifts, attendance_events, leave_requests, goals, reviews, employee_records (restricted) |
| Shared | approval_requests, approval_steps, notifications, attachments, report_definitions, report_subscriptions, report_runs, outbox_jobs, migration_runs, legacy_id_map |

Keep the original accounting records linked to their transaction/reversal IDs. Never use cascade delete from an employee, guest or catalog entry to posted transactions. Deactivate master data; ensure records remain readable with historical snapshots. Protect guest and HR PII with least privilege, minimization, retention policy, restricted exports and secure backups.

## 4. Functional workstreams

### A. Business configuration and service catalog

- Setup business identity, location and optional properties; departments and outlets; locale/currency/timezone; business-day rollover, financial years, receipt prefixes, rate/tax settings; brand colors/logo/help defaults; feature toggles.
- Define product/service categories, item visibility and department/outlet eligibility.
- Products: SKU/optional barcode, unit, price, historical costs, stock tracking flag, image, variants, tax category, reorder threshold; inactive products remain on historical receipts.
- Services: flexible pricing (fixed, quantity, duration, per person, per night or custom quote with approval), optional slot/resource requirement, capacity, availability, fulfillment team, duration, lead time, tax category, active/inactive.
- Optional service metadata: sauna/session, locker/tag, items held and return confirmation, confidential notes limited to authorized staff. For other services, use approved typed fields/configurations rather than executing user-entered scripts.
- Support packages composed of priced lines; report revenue attribution with explicit allocation rules. Manage price changes by effective date and authorized approval; historic orders keep snapshots.
- Service registration is configuration, not an engineering task. A configured service becomes available only after its settings are valid and the outlet is authorized.

### B. Touch-first POS and receipts

Keep the existing grid/cart idea, but make orders the central object for both products and services.

1. Sign in and open an authorized till/shift (if cash handling).
2. Tap a category/favorite or scan/search an item, tap the selected tile to add, adjust quantity or service options.
3. Choose fulfillment context only when needed: walk-in, guest/room, table, department or booking. Default to walk-in when appropriate.
4. Confirm order; route required work to assigned staff and show order number/status.
5. Cashier selects configured payment method (or charge to authorized active folio), confirms amount; calculate due/change on the server.
6. Print a receipt from successful posting, or save/hold an unpaid order where permitted.

Quick-sale target: after login and till setup, a simple item sale should be completable in roughly 3–5 meaningful taps, without needless form entries. Actual payment confirmation is never skipped. Waiter can take/send orders without seeing private finance or settling payments unless granted. Cashier can collect payment without editing pricing or approval policies unless granted.

Provide favorites, big text/icon tiles with names, understandable statuses, keyboard/barcode input, touch target at least 44px, clear focus, large total, plain errors, offline/connection status and reduced motion. Repeated clicks/network retries must not duplicate orders, stock decrements, payment or numbering. On connection loss, retain an unposted cart locally when appropriate without sensitive guest data; never claim offline payment success or authoritative stock.

Support open orders, add-ons, quantity limits, authorized discount/price override, notes, service schedules, split payments with separate persisted records, part payment, balance due and folio posting. Distinguish order state from payment state and fulfillment state.

Receipts: unique immutable number, business identity, outlet, timestamp/business date, responsible cashier, line items, quantities, price, tax if configured, payment breakdown, optional reference, balances, cancellation/reversal indication. Printable 58mm/80mm and A4; PDF where appropriate. Reprint same document marked COPY and audit it; never create a sale again on print failure. QR may encode opaque receipt identifier for authorized lookup rather than PII. Browser print first; optional hardware adapter only after testing.

### C. Cancellation, correction and approval policy

**Never allow operational workers to erase a posted transaction.** Provide a plain-language **Request cancellation** action that captures affected lines/quantities, reason and optional evidence.

| State | Meaning and rules |
|---|---|
| Draft | Editable before formal submission; abandoned draft logged/expired, not counted as a sale |
| Submitted / In progress | Order exists, fulfillment may have begun; changes follow policy |
| Cancellation requested | Visible pending badge; original order/payment/stock/ledger retained; stop affected new fulfillment safely where possible |
| Rejected | Original state restored (without silently overwriting any valid intervening changes); reviewer gives reason |
| Approved | Authorized reviewer creates documented void/cancellation or reversal plan; original remains |
| Reversal/refund pending | Money or inventory correction still requires execution/verification; cannot be reported as already refunded |
| Reversed / Cancelled | Corrections actually posted; receipt shows original and reversal link; refund outcome recorded |

Approval must verify `orders.cancel.approve` (and separate `refund.execute`, `stock.adjust.approve` or finance rights where needed), record scope, status, amount thresholds and segregation of duties. Requester cannot approve their own request by default. No hidden override based on role name. Require reason, reviewer, timestamps and audit event; notify original staff member. Partial cancellation reverses only affected lines/amounts; physical stock returns require actual disposition. An unpaid unfulfilled order has a different reversal from a paid and consumed service; never automatically add consumed items back to stock. Separate obvious draft corrections from submitted records. Lock approval targets and idempotency keys within the transaction; concurrent reviewers cannot apply twice. Similar workflow applies to refunds, stock variances, expense changes, deposits, write-offs and period re-opening.

### D. Rooms, reception and guest accounts

- Room types, inventory, physical room numbers, capacities, availability, rates and rate plans, out-of-service periods.
- Reservation calendar/list, date range, guests, group room allocations, sources, corporate account reference, deposits, booking changes, cancellation/no-show policies and occupancy.
- Prevent conflicting room-night allocations with transactional locking or unique room-night constraints; distinguish tentative holds (expiring) from confirmed bookings.
- Check-in: identify reservation or walk-in, allocate an available clean room, record agreed rate and deposit; securely collect only guest details necessary for the business.
- One or more folios per stay: nightly room charges, authorized POS/service charges, payments and credits; post each event once. Charges to the room are balances receivable, not cash received at the POS.
- Checkout: verify charges/payments, settlement or approved credit arrangement, issue final invoice/receipt, close folio, set room dirty and create housekeeping task. Reopen/correct with controlled approval only.
- Night audit/business date: apply each approved nightly charge once by stay/date, process no-shows per policy, surface open balances, track run/checklist and audit, avoid duplicate revenue when rerun.
- Housekeeping statuses independent of occupancy: dirty, cleaning, clean, inspected, out of service. Mobile task list and handover; maintenance blocking availability.
- Optional future integrations: public reservation website, channels/OTA and payment-provider adapters, only after core PMS is stable and approved.

### E. Inventory, procurement and resources

- Multiple stores/outlets, stock item hierarchy/units, conversion, cost method confirmed by finance; physical, available, reserved, in-transit, damaged/quarantined quantities.
- Append-only movement ledger: opening stock, purchase receipt, transfer issue/receipt, order consumption, service usage, verified return, spoilage/waste, count variance and reversal; every movement references its source and actor.
- Transactional stock posting; no negative stock by default; ordered bulk locking; avoid double consumption on payment/fulfillment (choose and document one fulfillment policy).
- Suppliers, purchase requests, approval, purchase order, receiving (including partial delivery), invoice/expense or payable linkage, accepted/rejected quantity; no stock increase on purchase order alone.
- Stocktake worksheet, approval and variance reconciliation. Capture reorder thresholds, days-of-cover when data allows, stale stock and waste; do not invent forecasts.
- Assets/resources: registration, condition, serial or asset tag, location, custodian, maintenance and service schedule; room/venue/resource availability; booking conflict and capacity checks; resource use and cost allocation.
- Track consumables usage per service/department and tasks/work orders. Authorized tool/asset issuance and return history; replacement/maintenance expense link.
- Service fulfillment tasks can be routed to kitchen, laundry, housekeeping, wellness or any configured operational department with a simple queue and completion action.

### F. Finance and bookkeeping

Implement operational double-entry bookkeeping with accountant-approved account mappings. Provide a simple workflow; users should not need to manually understand debits/credits for ordinary checkout.

- Chart of accounts by type: asset, liability, equity, income and expense. Accounts have codes, names, status and optional control account restrictions. Default template editable via authorized setup.
- Journal header/lines: balanced debit and credit amounts for each posted entry; references to source/order/receipt/payment/expense/stock event, period, property, cost center/department and service when attributable. Atomic posting, unique source-event keys, currency/rounding and traceable reversals. Journals cannot be edited or deleted after posting.
- Keep invoice/charge and payment distinct. Illustrative entries (account names and recognition policy must be validated):
  - Ordinary sale: debit cash/receivable, credit appropriate revenue and tax liability when applicable.
  - Payment against existing guest folio: debit payment account, credit receivable; do not credit revenue again.
  - Advance deposit: debit payment account, credit customer deposits liability; allocation/recognition when charge is due.
  - Expense: debit expense or asset, credit cash/payable; settlement of payable reduces payable, not a second expense.
  - Stock consumption: debit cost of sales/usage, credit inventory when cost is known and applicable.
  - Banking/float transfer: debit receiving account and credit source account; not new revenue or an expense.
  - Approved reversal: post offsetting entries linked to original, with amount/period/currency checks.
- Cash tills: opening float, expected cash from real payments/refunds, documented cash paid-in/out, deposits, cashier closing count, variance, manager review. Expected cash = opening + cash inflows - cash outflows, with non-cash methods excluded. Reconcile multiple shifts/outlets independently.
- Payment methods as stable IDs with aliases for legacy strings. Record reference and settlement state; no stored full card details or payment credentials. Do not mark an external payment settled merely because client UI says so; integrate verification only when explicitly designed/tested.
- Day/period close: show unreconciled shifts, unmatched entries, pending adjustments, unpaid balances, inventory exceptions; authorized close/reopen with reason; closed period protected from backdating.
- Expenses: category, description, amount/date/currency, department/service/cost center, supplier, payment/account, evidence attachment, approval, status, reference, budget association and recurring marker. Draft -> submitted -> approved/rejected -> posted/paid as applicable. Paid/posted changes use corrections, not overwrites.
- Intelligence: configurable budget-versus-actual and thresholds, repeat/possible duplicate invoice reference, unusual expense relative to comparable baseline, category concentration and missing documents. Explain each flag with period, data and rule; allow authorized staff to confirm/dismiss with note. No automatic accusation or rejection.
- Expose cashbook, general ledger by account, detailed journal, trial balance, income statement, balance sheet, receivables/payables summaries, expense ledger and service contribution reports. Clearly distinguish operational cash summary and accounting profit. Include reconciled period, filter and currency. Validate accounting outputs with synthetic fixtures and an authorized finance reviewer before launch.

### G. HR and staff management

- User account identity separate from employee record; employee code, department/team, role/job title, employment status, contacts and allowable personnel fields. Employees without login are supported.
- Onboard staff and assign roles/scopes with explicit authorization. Deactivate/terminate account and revoke sessions without deleting historical work.
- Shifts/rotas, assigned duties, attendance capture and supervisor approval, exceptions, leave requests/approvals, task handovers.
- Restricted personnel records, performance goals, reviews and employee acknowledgement. Sensitive salary details visible only to explicitly authorized HR/finance. Optional payroll preparation and export, with jurisdiction-specific payroll calculations deferred until independently confirmed.
- Staff performance based on real operational events: orders handled, fulfillment quality/completion, shift reconciliation variance (with context), attendance/leave-approved exceptions, task workload, service feedback where collected legitimately. Distinguish person who took an order, fulfilled it and received payment. Do not rank employees solely by revenue; compare like duties/shift lengths, show missing data and allow correction/review. No covert tracking, invasive monitoring or automated punitive decisions.
- Managers see only assigned departments, supervisors see own team, staff see own shifts/tasks and authorized personal record data.

### H. RBAC, permission scopes and governance

Use role templates as starting assignments, not hardcoded page checks. Permission evaluator must verify active user + action permission + relevant object scope + workflow constraints. Default-deny, including API calls, exports, print routes, reports, direct URLs and background jobs. Menus hide ungranted modules for simplicity but do not replace backend protection. Keep permission changes audited, update/revoke existing sessions when privileges change, prohibit self-escalation/delegating permissions beyond one's authority. Only protected super-admin management can grant super-admin-equivalent privileges, with step-up authentication. Never remove the last active super administrator.

| Role template | Intended default scope and privileges |
|---|---|
| Super Admin | Business-level setup, user/role and system management, security/configuration, approval and emergency actions with full audit |
| Admin | Delegated system and business operations; no automatic access to protected super-admin reset, all HR records or refund approval |
| Manager | Assigned property/departments, performance, expense/operational approval within limits; optional finance permission |
| Supervisor | Assigned team/outlet tasks, schedule/quality review; limited approval if separately granted |
| Cashier | Authorized till, sale collection, shift close, receipt/reprint, own order/cancellation request; no self-approval |
| Waiter/Waitress | Assigned outlet, order entry, fulfillment status, request cancellation; no payment or cash access unless specifically delegated |
| General Staff | Own tasks/shift and permitted service workflow |
| Receptionist | As a custom/default role: reservations, check-in/out, guest folios, services; limited payment if assigned |
| Finance / HR / Storekeeper / Housekeeping | Optional starter role templates; tightly scoped actions and sensitive field restrictions |
| Custom | Admin creates named role from allowed permissions; configurable by scope and assignment |

Example stable permission codes: `users.create`, `users.disable`, `roles.manage`, `catalog.manage`, `orders.create`, `orders.submit`, `orders.cancel.request`, `orders.cancel.approve`, `payments.collect`, `refund.execute`, `receipts.print`, `cash.close`, `cash.reconcile`, `inventory.receive`, `inventory.adjust.request`, `inventory.adjust.approve`, `rooms.manage`, `reservations.manage`, `folios.post`, `expenses.submit`, `expenses.approve`, `finance.journal.post`, `finance.period.close`, `finance.ledger.export`, `hr.employee.manage`, `hr.pay_sensitive.view`, `reports.view`, `reports.export`, `reports.schedule`, `system.backup`, `system.restore`, `system.uninstall`. Implement a documented permission registry and policy tests for every route; scope by property, outlet, department, till, assigned task or own record as applicable.

### I. Dashboards, reports, email delivery

Design role-specific dashboards from shared reporting services: owner overview, operations manager, reception, cashier/waiter, stock, finance, HR and supervisor. Minimal relevant KPIs with drilldown; no false zeros when calculation is unavailable. Use date/business-date, service/category, outlet/property/department, staff and payment method filters with row-level scopes.

| Area | Reports and measures |
|---|---|
| Accommodation | Occupancy = occupied room-nights / sellable room-nights; ADR = room revenue / paid occupied room-nights (confirm exclusions); RevPAR = room revenue / sellable room-nights; arrivals/departures, no-shows, folio balances |
| Sales & service | Gross/net revenue after explicit discounts/credits, quantities/usage, revenue mix, service bookings and utilization, average order value, service contribution where direct costs exist |
| Cash & finance | Receipts/payment method totals, unallocated deposits, cashier shift movement/variance, banking transfers, cashbook, ledgers, trial balance, P&L, balance sheet, overdue balances |
| Expenses | Spending by category/service/department and period, budgets and variance, evidence status, duplicate flags, trends |
| Inventory/resources | Movements and valuation, available stock, reorder queue, variance/waste, purchase commitments, assets/utilization/maintenance |
| HR | Approved attendance, workload, completion, goal progress, staff-attributable metrics with role/shift context |
| Audit | Order corrections/cancellations, expense approvals, stock adjustments, permission and configuration changes, report distribution |

Every report specifies definition, included states, period basis, currency and calculation; prevent double counting. Store a stable report snapshot for expensive/scheduled reports. Provide A4 print styles, true downloadable PDFs (server-side rendering with a suitable maintained library) and CSV exports with safe formatting; repeated page headers/totals/pagination, logo and generation time, selected filters, privacy labels, permission-aware drilldown. Preview/export totals must agree. No spreadsheet formulas introduced by untrusted CSV cells.

Report subscriptions: authorized user selects actual report(s), specific services/outlets or business scope, frequency daily/weekly/monthly/quarterly/annual or custom schedule, reporting period, timezone, recipients, format, enable/pause and test preview. Recipients must be verified/approved and changes audited; send only authorized scope. Prefer a protected download link for sensitive detail and explicitly configured PDF attachment for appropriate aggregate reports. Never send raw HR/guest data by default. SMTP configurable with secrets encrypted/restricted, mail test, cron-triggered CLI worker, run history, locking, dedup key (schedule + period + recipient), retry/backoff, delivery failure alert and no claims of successful send without recorded outcome. Reports should use completed periods, not an ambiguous run date.

### J. Experience design and tooltips

Original hotel-branded interface with clear typography, balanced whitespace, calm color palette, consistent icons and meaningful status colors with text. Admin desktop shell: concise navigation by business area plus modular dashboard and search; provide breadcrumb/context. Avoid giant sidebars and crowded dashboards. Mobile/tablet support for POS, reception, work orders, housekeeping. User home displays only permitted modules and simple next actions.

Use locally packaged coherent icon library, labels under icons, accessible contrasts, visible focus, touch/keyboard operation, clear empty states, error recovery, predictable back navigation and fast feedback. Light/dark theme optional; printable output remains light and legible. Use transitions sparingly so low-end devices work.

Guidance: help icons/tooltips on unfamiliar fields, first-login guided tour, contextual examples and plain explanations of states. Per-user `help_enabled` preference plus business default; toggle from accessible header/settings. Tooltips never contain the only essential instruction; support keyboard/touch and don't hijack every tap. Let users replay onboarding. Include a dedicated help/quick-reference area, operator guides and synthetic training mode with unmistakable label (no production impact).

### K. Installer, upgrades, uninstall, backups

Target ordinary Apache/PHP/MySQL hosting without root access. Application wizard cannot provision Apache or MySQL server from a restricted web process; operator installs/provisions these and points Apache document root to `public/` (document supported subdirectory hosting or reject it clearly).

**Web installer:** verify PHP/extensions (MySQLi/mysqlnd, session, mbstring, openssl, fileinfo, GD or relevant PDF requirements), DB permission/version, writable private storage, HTTPS warning, Apache configuration and base URL; connect using least-privilege DB account; run reference data + numbered migrations under exclusive install lock; create business/profile and first unique super admin; write private env/config atomically, random application secret; check final health, lock/disable installer and strip setup privileges from runtime DB user. Do not leave publicly callable install or sample user scripts. Support retry/resume after failure with cleanup of only created artifacts, no silent overwrite of existing data. Never display secrets or raw DB errors.

**Upgrade:** maintenance mode, verified backup, compatibility check, migration lock, unapplied migrations, post-upgrade health check; rollback to backup with explicit documented steps if migration fails. Separate privileged migration credentials from runtime access; no auto-DDL per page.

**Uninstall:** behind protected system permission and recent re-authentication, maintenance lock, show exactly installation-owned components, cancel jobs/cron, offer verified export/backup first. Default preserve business data and downloadable backup. Explicit separate destructive option only after confirmation and successful backup; do not remove unrelated databases, shared directories or system packages. Revoke installation secrets/session access, disable web routes. Where the hosting account cannot remove files/databases, produce precise manual cleanup instructions instead of claiming uninstall succeeded.

**Backup/restore:** backup DB plus private attachments/settings needed for restore, checksum/manifest, encryption/key handling, retention and off-host copy configured by owner. Authorized restore goes to sandbox/maintenance, validate checksum/schema/version and sample report reconciliation; document and test recovery. Do not store exposed backups within web root. Log backup/restore status without secrets. Configure cron through hosting panel/CLI with a documented fallback and health warning if scheduler inactive.

## 5. Phased delivery roadmap

Estimates are planning ranges for a small team, not commitments. Progress by exit gates, not by file count. Preserve working workflows on a dedicated branch; use migration fixtures and synthetic data for every phase. The target is a safe operational MVP before moving to advanced breadth.

| Phase | Indicative effort | Build focus | Exit gate |
|---|---:|---|---|
| 0 — Audit and stabilization | 3–5 days | Clone, baseline run, route/query/schema inventory, identify secrets and placeholders, characterization tests; sanitized migration sample | Reproducible baseline + signed-off data map and risk list |
| 1 — Platform and security | 1–2 weeks | App bootstrap, routing/config/migrations, installer, business settings, authentication, RBAC/scopes, audit, approvals and design shell | Fresh install; migrated login; negative permission tests; installer locked; no default demo account |
| 2 — Catalog and unified POS | 2–3 weeks | Product/service catalog, outlets, stock movement minimum, orders/payment/receipt, fulfillment, shifts, cancel/approval workflow, legacy sauna parity | Mixed order -> payment -> receipt -> stock/ledger events, reprint, cancellation and concurrency tests |
| 3 — Finance foundation | 2–3 weeks | Double-entry posting, deposits/receivables, expenses/evidence, cash/banking, budget flags, finance reports and corrections | Posting/reversal balances; till reconciliation; trial balance and report reconciliation; finance reviewer validates mappings |
| 4 — PMS & hotel operations | 2–3 weeks | Guests, rooms/rates, reservations/holds, folio, check-in/out, nightly posting, housekeeping, generic bookable services/resources | Full guest stay with POS-to-room, nightly posting, no double booking, checkout and housekeeping |
| 5 — Stores, procurement & assets | 1–2 weeks | Stock transfers/counts, PO/receipts, cost/usage, maintenance/resource queue | Movement ledger reconciles; partial receipts and transfers correct; resource conflicts prevented |
| 6 — HR and staff performance | 1–2 weeks | Employee profiles/roles, schedules, attendance, leave/tasks, goals and explainable metrics | Department/individual scope tests and review workflow; no unauthorized personnel exports |
| 7 — Business intelligence & automation | 1–2 weeks | Shared reporting definitions, dashboards, PDF/CSV, report schedules, mail worker, alert rules | Reports match source ledger; tested print/PDF; verified scheduled delivery, retry and no duplicate sends |
| 8 — Migration, security, release & UAT | 1–2 weeks + pilot | End-to-end migration rehearsal, performance, accessibility, backup/restore, upgrade/uninstall, documentation and release package | Acceptance by hotel operator and finance reviewer; production checklist passed; rollback rehearsal complete |

**MVP:** Phases 0–4 with essential inventory movements, core reporting, at least basic PDF receipts/finance export, and safe migration. Deploy only after the Phase 8 checks relevant to the MVP. Procurement, HR and report schedules are part of the full release, not optional omissions. Do not label the application complete after the MVP.

## 6. Legacy migration and rollout

1. Record current branch, schema snapshot, table row counts, payment/status aliases and actual deployed column definitions. Use sanitized sample data. Full backup with checksum; no direct production experiment.
2. Write numbered migrations and a dry-run legacy reader. Maintain source table + source ID -> destination ID in unique mapping. Re-run safely; source rows remain immutable. Report orphan references and ambiguities.
3. `users`: preserve password hashes only if supported/secure; invalidate unsafe/demo credentials, force reset if needed. Map old admin to delegated admin after explicit owner approval; owner establishes first super admin. Receptionist maps to scoped receptionist/cashier only as authorized.
4. `services` and `products`: create catalog records with historical stable references; assign sauna/default department, prices and tax unknowns explicitly. Product quantity becomes approved opening stock after verifying count/cost. Keep original SKU and source IDs.
5. `receipts`: import into service orders/line snapshots and payments or legacy archive depending on semantic certainty. Carry old receipt numbers, statuses, dates, creator, approvals and optional sauna metadata. Do not infer payments beyond recorded amounts.
6. `sales` + `sale_items`: import product orders/lines, preserved line values/cost where known and legacy payment method. Do not auto-decrement already counted current stock for historical imports. Do not reconstruct missing split-payment details as fact.
7. `expenses` / expense categories and adjustment requests, banking declarations/edit requests and status variants: preserve originals and decisions; distinguish pending and posted/approved legacy data and identify banking transfers. Import audit/notifications/settings with appropriate privacy/scopes.
8. Accounting cutover: finance reviewer signs off opening balances and historical treatment. Either backfill demonstrably correct posted events once, or declare a cutover date with legacy read-only archive/opening balances; never count both opening balances and replayed history. Explicitly identify unknown tax, cost, payment, expense or approval status.
9. Compare legacy totals by date/method/service, row counts, duplicate IDs, unmatched rows, current stock positions, receipts and audit. Any discrepancy gets a reconciliation report; never silently drop or coerce. Rehearse restore and fallback.
10. Pilot on a staging clone, train roles with fake data, observe simple operations, incorporate fixes. Freeze legacy writes during final migration; verify signed totals/stock/users. Activate revised app only after health checks and stakeholder signoff. Retain protected read-only legacy data/backups per policy. Provide cutover rollback criteria and manual fallback process for downtime.

## 7. Definition of done and quality gates

- Every page/action tied to a documented permission and scope. Direct URL/API/record ID substitution tests deny unauthorized access; unauthorized exports/printing denied. Active session permissions refreshed/revoked.
- Server-side validation/prepared statements; secure sessions, CSRF, output escaping, CSP and relevant headers, login throttling, secure password reset/change, optional MFA for privileged roles, password hash upgrades, no demo secrets. Secure file uploads (type/size checks and randomized private storage), signed/authorized download. Log security events without credentials/PII. Do not echo stack traces in production.
- Financial invariants: exact fixed-point calculations; every posted journal balanced; single source references and idempotency; reversals linked; closed periods enforced; deposit, folio, settlement, transfer not double counted; reports reproduce trial balance and reconciliation.
- Stock invariants: movements sum to on-hand; atomic nonnegative default; concurrency on same item tested; no silent adjustment or double return. Reservation concurrency and idempotent nightly/job processing verified.
- Cancellation: waiter/cashier request only, cannot self-approve or delete; authorized approver/reviewer handles partial/full cancellation; precise stock, payment and journal outcomes; test rejection/refund failure/concurrent decisions.
- Functional cases: plain walk-in mixed order; service requiring booking; guest stay with room charge and split payments; cash shift with variance; stock receipt/transfer/count; maintenance blocks availability; staff scoped tasks/leave; expense evidence plus approved reversal; PDF/report subscription success/failure.
- Performance: representative seed with realistic outlet/item/transaction counts; indexed filters, pagination, avoid N+1 and long-running web requests; measure POS and report response times on target low-cost hardware. Agree baseline before setting hard SLA. Test tablet/phone/desktop and keyboard navigation, tooltips on/off, 58/80mm receipt and A4 report.
- Release: fresh Apache/MySQL install from ZIP, upgrade from prior version, migration dry-run/re-run, backup/restore, clean uninstall preserving backup/data by default, scheduler setup, security scans and dependency audit. Installer inaccessible when installed. Document operational limitations.
- Deliver user/admin guides, permission catalog, workflow states, schema/ERD, migration/reconciliation guide, backup/recovery guide, environment example without secrets, test reports and release notes. No mock reports, dead buttons, placeholder features, or claims of readiness without verification.

## 8. Decisions to confirm with owner/finance before production

- Product/application name, logo, deployment model, property/outlet list and actual modules enabled.
- Supported PHP/MySQL versions and hosting capabilities, local network vs public HTTPS, printer models and POS hardware adapter need.
- Actual service catalog, booking/rate policies, room types, checkout/folio rules, invoice/tax/currency rules, payment methods/verification, receipt numbering.
- Approval hierarchy, segregation and amount thresholds, interdepartmental scopes, expense budgets and report recipients.
- Revenue recognition, chart of accounts, inventory valuation and opening balances with finance reviewer.
- Employee data/retention, access to sensitive HR information, payroll integration if needed, assessment criteria.
- Migration cutover date, real database backup, expected record volumes, historical reporting needs, authorized pilot and signoff.

All suggested names, architecture defaults, effort ranges, accounting examples and role templates may be refined after the repository and actual hotel's operations are reviewed. Do not treat them as facts about a deployed business.

