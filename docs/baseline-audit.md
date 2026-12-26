# Legacy baseline audit and work log

## Verified baseline

- The supplied archive contained the execution prompt, roadmap, and checklist only. The workspace had no Git repository. `allanalmatech/sauna_manager` was cloned as `sauna_manager/`; `master` commit `a24b56e1c696d77109ccdafb9578b58db4d417bc` matches the reviewed revision. Actual Git tree object: `34532e7804a3ade3bf6634947841da9a4ed0bdfe`. Implementation branch: `hms/platform-foundation`.
- XAMPP reports PHP 8.0.30, Apache 2.4.58, and MariaDB 10.4.32. PHP CLI has MySQLi, mysqlnd, cURL, session, OpenSSL, and mbstring. Composer's launcher could not find `php` on PATH; the foundation has no Composer runtime dependency. Legacy Composer manifest pins Endroid QR Code 5.0.
- `php -d mysqli.default_port=33317 -d display_errors=0 config/db.php` bootstrapped **15** tables on an isolated, loopback-only MariaDB server initialized under a disposable temporary directory. `sauna.sql` declares **12** tables; `database/sauna_system.sql` is empty. No deployed legacy schema or data was supplied or used. The legacy bootstrap check is not a legacy workflow test.

## Schema and workflow deltas

| Legacy domain / entry points | Verified difference or risk | Destination / reconciliation |
| --- | --- | --- |
| `config/db.php`, `login.php`, `includes/auth.php`, `admin/users.php` | Runtime schema initialization, hard-coded DB connection and demo seeding. Dump has enum status/role; bootstrap uses varchar. Existing page guard uses session role. | Preserve `source_id` mapping. Start with separately created protected owner; review role assignments and provision fresh passwords rather than importing demo users. If any old values were used outside development, rotate them. |
| `admin/services.php`, product admin and `reception/products_entry.php` | `is_active` and `status` overlap; product approvals and actor columns are patched during bootstrap. Dump stores narrower price/cost and SKU fields. | Map products and services into one catalog; preserve name/SKU/source ID, active and approval states. Validate actual sellability and opening stock separately. |
| `reception/new_sale.php`, sale list/lookup | Stock quantity validated before the sale transaction; decrement is unconditional. Prices and total are cast to float. Dump `sale_items` uses `total_price`; bootstrap has both `line_total` and `total_price`. | Order+line snapshots, linked payments and durable stock movement on new operations. Reconcile differences before choosing a canonical historical line total. Do not replay stock consumption against current balances. |
| `reception/new_receipt.php`, receipt and admin lookup | Receipts use a separate flow from product sales. Runtime adds actor aliases and valuables/barcode columns, with different approval defaults depending on table origin. | Preserve receipt identifier, service, recorded payment, approval and restricted session metadata. Archive instead of posting where payment/status meaning cannot be proven. |
| Stock and adjustment routes | Direct quantity updates and destructive removal of some request history exist. | Count and approve opening quantity; append movements with references and corrections. |
| `admin/expenses.php`, `reception/expenses.php` | Added `created_by` beside `recorded_by`; some paths directly delete expenses. | Preserve actor ambiguity, original expense and decision. Post through approval and reverse through linked entries. |
| Banking declaration/edit routes | `amount_banked`/`banked_amount` and cash aliases; routes also expect different edit request table names and columns (`requested_data`, `request_note`, `payload_json`). | Preserve aliases and audit mismatches; reconcile actual transfers without assuming revenue or settled correction. |
| `admin/finance_report.php`, dashboards | Aggregate receipts, sales and expenses separately; mixed payment strings and state filtering warrant reconciliation. | New reports from posted facts. Compare source totals by date/method/status. Confirm accounting policy before replay or opening balances. |
| `includes/audit.php`, audit/notifications | Legacy admin routes can delete audit history. Some receipt/reception endpoints call only login guard. | Property-scoped events and permission checks on the new entry point; record-level import review before any compatibility adapter. |
| Cash-drawer widget and `pos/` | Native executables and a process-based adapter are present. No provenance or physical-device test. | Keep outside web root; no executable deployment or invocation. |

## Gate status

- **G0 partial:** baseline revision verified, disposable schema bootstrap reproduced, targeted risk/drift audit recorded. Full route/query/column inventory, legacy workflow characterization, and comparison with a sanitized deployed schema are outstanding.
- **G1 partial:** core prepared DB access, versioned schema/CLI preparation, token-gated web setup, property profile, audited identity operations and property-scoped authorization delivered as a standalone vertical slice. No migration account parity, granular department/outlet scopes, approvals, file storage workflow, backups or upgrade recovery verified yet. Legacy source remains recoverable and is not served by the new entry point.
- **G2–G8 pending.** No order, reservation, payment, accounting or stock transactions were posted. Before cutover, obtain a sanitized schema and fixtures, enumerate records and unknowns, rehearse read-only migration, and reconcile source and target totals with an authorized reviewer. Do not deploy with live data before the applicable release gates.

## Verification recorded

- PHP lint passed for `app/Core.php`, `app/Platform.php`, `app/views.php`, `bin/hms.php`, `public/index.php`, and `tests/platform-http.php`.
- `php tests/platform-http.php` passed against the disposable schema: invalid setup token created no data, setup became unavailable after installation, CSRF and direct unauthorized actions were denied, custom role grant worked, protected role assignment/disable were denied, profile output escaped, password reset and deactivation revoked sessions, audit reflected changes, and login attempts were throttled.
- `php bin/hms.php health` reported installed; `php bin/hms.php prepare` reported already installed without a new token, and refused the separate legacy schema. Apache 2.4.58 local subdirectory check served login/CSS, returned 404 for completed setup, and denied legacy config, SQL, `.git`, sample user setup and cash-drawer routes.
- Target MySQL 8+, public HTTPS, deployment, production schema and operator UAT have not been run. At the local deployment-readiness check, `git ls-remote` for the release repository returned success with no advertised refs, and the planned hostname had no DNS record.
