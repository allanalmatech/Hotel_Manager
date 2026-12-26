# Hotel Management System

Core PHP and MySQLi expansion of Sauna Manager. Working today: installation, staff and roles, departments and outlets, products and services, stock per outlet, the point of sale, receipts, tills, cancellation approval, refunds and a sales report. Bookings, expenses, ledgers, emailed reports and HR are still to come, so it is not yet a full hotel release.

- [Setup and deployment](docs/deployment.md), including XAMPP and the planned Cloudflare host
- [Updates from Git](docs/updates.md), installed by the Super Admin from the **Updates** page
- [Baseline audit and migration decisions](docs/baseline-audit.md)
- [Implementation progress](progress.md) · [Detailed checklist](toDo.md) · [Product roadmap](ROADMAP.md)

## Run locally

Start MySQL or MariaDB, create a **new, empty** schema, and provision a database account for setup. In PowerShell, from this checkout:

```powershell
$php = 'C:\xampp4\php\php.exe'
$env:HMS_DB_HOST = '127.0.0.1'
$env:HMS_DB_PORT = '3306'
$env:HMS_DB_NAME = 'hotel_manager_dev'
$env:HMS_DB_USER = 'hms_dev'
# Set HMS_DB_PASSWORD in the session using your local secret-handling method.
$env:HMS_ALLOW_LOOPBACK_HTTP = '1'
& $php bin/hms.php prepare
& $php -S 127.0.0.1:8187 -t public
```

Open `http://127.0.0.1:8187/`, use the short-lived setup token displayed by `prepare`, and create the owner account. `prepare` can rotate an unused token and cannot reopen a completed setup. Run `php bin/hms.php health` to check the installation state. The development server must bind to loopback and serve `public/` only.

PHP needs `mysqli`, `mbstring` and `gd` (for product pictures).

To run the tests, give a local MySQL account rights on schemas called `hms_%`, set `HMS_DB_USER` and `HMS_DB_PASSWORD`, then run `tests/run.sh` from Bash. It drops and creates `hms_platform_test`, `hms_pos_test`, `hms_upgrade_test` and `hms_updates_test`. The `updates` test also creates and drops the database account `hms_updates_web`, so it needs `CREATE USER` and the grant option. Name one to run it alone, for example `tests/run.sh pos`. Never point it at a server that holds real data.

## Access in this milestone

| Permission | Scope | Default holders |
| --- | --- | --- |
| `workspace.view` | Entire property, one department, or one outlet | All starter roles |
| `property.manage` | Property-wide only; includes departments and outlets | Super Admin, Admin; delegable to custom roles |
| `audit.view` | Own property activity | Super Admin, Admin; delegable to custom roles |
| `accounts.manage` | Assignable roles and non-protected accounts at own property | Super Admin |
| `roles.create` | Own property; delegated grants are capped | Super Admin |

Create departments and their outlets under **Departments & outlets**, then select a work scope when creating a staff account. Scoped staff see only their assigned locations, even if their role has property-wide permissions. Account creation, scope changes, disable/reset, custom role creation and password change require the actor’s current password. Disabling or changing the scope or password of an account invalidates existing sessions. Property-wide access to the bootstrap Super Admin cannot be changed through the staff directory. There is no self-service password recovery or owner succession workflow in this milestone. Task scopes are pending.

Giving someone `accounts.manage` or `roles.create` lets them register staff and custom roles, but never with more permissions than they hold themselves.

| Selling and stock permission | What it allows | Default holders besides Super Admin |
| --- | --- | --- |
| `orders.create` | Take orders. Without `payments.collect`, staff see only their own orders | Admin, Manager, Supervisor, Receptionist, Cashier, Waiter |
| `payments.collect` | Open a till and take payment | Manager, Receptionist, Cashier |
| `orders.cancel.request` | Ask for a cancellation | Everyone who takes orders |
| `orders.cancel.approve` | Agree to or refuse a cancellation someone else asked for | Admin, Manager |
| `refunds.execute` | Pay out a refund that is due | Manager, Finance |
| `tills.review` | See every till shift and its difference | Admin, Manager, Finance |
| `reports.view` | Sales and profit | Admin, Manager, Finance |
| `stock.request` / `stock.adjust` | Ask for stock / receive, count and approve it | Supervisor, Receptionist, Cashier / Admin, Manager, Storekeeper |
| `catalog.propose` / `catalog.manage` | Suggest a product / approve, price and edit products | Manager, Supervisor, Receptionist, Cashier, Storekeeper / Admin |

## How selling works

1. Tap items, **Take payment**, **Confirm**. The receipt prints. Staff without a till use **Send order** instead.
2. Orders are never deleted. Staff choose **Ask to cancel**; the order, payment and stock stay as they are until someone with permission decides. Nobody decides their own request, except the protected Super Admin, who may be the only reviewer. That is logged as `cancel.approved.own`.
3. Refunds are separate records. Closing a till hides the expected cash until the count is entered, and a difference needs a note.
4. The system records mobile money, card and bank payments. It does not collect or verify them.
