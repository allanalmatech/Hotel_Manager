# Hotel Management System

Core PHP and MySQLi expansion of Sauna Manager. Working today: installation, staff and roles, departments and outlets, products and services, stock per outlet, the point of sale, receipts, tills, cancellation approval, refunds, expenses, banking, budgets, and reports and ledgers with PDF, print and spreadsheet output, which can also go out by email on a schedule. Rooms, bookings, check-in and guest bills work too. HR is still to come, so it is not yet a full hotel release.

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

To run the tests, give a local MySQL account rights on schemas called `hms_%`, set `HMS_DB_USER` and `HMS_DB_PASSWORD`, then run `tests/run.sh` from Bash. It drops and creates `hms_platform_test`, `hms_pos_test`, `hms_finance_test`, `hms_mail_test`, `hms_rooms_test`, `hms_times_test`, `hms_upgrade_test` and `hms_updates_test`. The `updates` test also creates and drops the database account `hms_updates_web`, so it needs `CREATE USER` and the grant option. Name one to run it alone, for example `tests/run.sh pos`. Never point it at a server that holds real data.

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

| Finance permission | What it allows |
| --- | --- |
| `expenses.record` | Record spending and add its receipt |
| `expenses.approve` | Agree to, refuse or correct spending and money moves |
| `money.move` | Record banking and moves between cash, mobile money and the bank |
| `ledgers.view` | Cash book, ledgers, profit and loss, balance sheet, trial balance |
| `books.close` | Close the books up to a date, set budgets, expense kinds and the spending limit |
| `reports.send` | Send reports by email. People can only send reports they may open themselves |

| Room permission | What it allows |
| --- | --- |
| `bookings.manage` | Bookings, check-in, moves and check-out, including guest phone and ID details |
| `sessions.manage` | Book services by time, start and finish visits, and see what is kept for guests |
| `rooms.clean` | See which rooms need cleaning and mark them clean, without guest names |
| `rooms.manage` | Room types, prices, rooms and repairs, and agreeing another price for a guest |

Default holders are listed in `Platform::TEMPLATES`.

## How rooms work

Set up the kinds of room, their prices and the rooms under **Room setup**. Each kind belongs to the outlet that sells it, usually a front desk, and staff see the rooms of the outlets in their work scope.

- One booking is one room with its own bill. The database cannot give one room to two guests on the same night.
- A held room goes back on sale when its time runs out. A deposit makes it a firm booking. A deposit is money owed to the guest until check-in.
- The first night goes on the bill at check-in. Each later night goes on once it is over. This happens when anyone next opens a page, so it needs no scheduled job, and it is safe to repeat.
- The till can put an order on the bill of a guest who is in the hotel. It counts as a sale when it is ordered and as money only when the bill is paid.
- Wrong charges use the normal cancellation request. Check-out needs a settled bill and no open requests, and then sends the room to be cleaned.
- When a booking is cancelled, its deposit stays until someone with `refunds.execute` gives it back or someone with `orders.cancel.approve` keeps it as income.

## How service times work

Any service in the catalog can be booked by time, such as a sauna, a massage or a meeting room. Someone who manages products sets its places, length and opening hours under **Service times**. It then leaves the item buttons on the till, which links to its times instead, so it cannot be overbooked.

- A booking is charged when the guest arrives, or earlier if they pay ahead. The charge is an ordinary order: price times people times the number of times booked. It goes on the room bill for a room guest.
- Staff can note a locker or tag and the things kept for the guest. Both are printed on the receipt, and scanning that receipt opens the visit. A visit cannot finish until staff confirm that everything was given back.
- Cancelling a visit frees the places. A charge already made still needs the normal cancellation approval.

## How selling works

1. Tap items, **Take payment**, **Confirm**. The receipt prints. Staff without a till use **Send order** instead.
2. Orders are never deleted. Staff choose **Ask to cancel**; the order, payment and stock stay as they are until someone with permission decides. Nobody decides their own request, except the protected Super Admin, who may be the only reviewer. That is logged as `cancel.approved.own`.
3. Refunds are separate records. Closing a till hides the expected cash until the count is entered, and a difference needs a note.
4. The system records mobile money, card and bank payments. It does not collect or verify them.

## How the books work

1. Every order, payment, refund, stock change, till difference, expense and money move posts a balanced entry in the same database transaction as the event itself. Nobody types into the ledger, and nothing in it is edited or deleted. A correction is a second entry.
2. Sales count on the day of the order. Expenses count on their own date once agreed, even if paid later.
3. Spending is recorded, agreed, then paid. Nobody agrees to their own request except the protected Super Admin, and that is logged. Spending within the limit under **Budgets & closing** skips approval; the limit starts at zero.
4. Stock bought for selling is not a cost until it is sold. Stock is valued at the item's current cost price. A service's cost price shows in **Services and items** but is not posted to the ledger.
5. Closing the books blocks entries dated on or before the chosen day.

## Reports by email

Under **Reports by email**, choose a report, how often it goes out (daily to yearly) and who gets it. A new address must confirm first, and every email has a link to stop. Each report covers a finished period and is made with the permissions of the person who set it up, so it stops when they leave or lose access. Failed emails are tried five times over about 17 hours. The server needs the mail settings and the cron job in [Setup and deployment](docs/deployment.md#email-reports).
