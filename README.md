# Hotel Management System

Core PHP and MySQLi expansion of Sauna Manager. The current milestone is the **installation and account-management foundation**: set up a property, manage departments and outlets, assign staff access, revoke sessions, and review activity. It is not yet an operational hotel release.

- [Setup and deployment](docs/deployment.md), including XAMPP and the planned Cloudflare host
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

For a repeatable test, create a **separate empty schema ending in `_test`** and start the server with that configuration. Set `HMS_TEST_TOKEN` in a second shell along with matching DB environment, then run `php tests/platform-http.php`. It uses disposable data and consumes the setup token.

## Access in this milestone

| Permission | Scope | Default holders |
| --- | --- | --- |
| `workspace.view` | Entire property, one department, or one outlet | All starter roles |
| `property.manage` | Property-wide only; includes departments and outlets | Super Admin, Admin; delegable to custom roles |
| `audit.view` | Own property activity | Super Admin, Admin; delegable to custom roles |
| `accounts.manage` | Assignable roles and non-protected accounts at own property | Super Admin |
| `roles.create` | Own property; delegated grants are capped | Super Admin |

Create departments and their outlets under **Departments & outlets**, then select a work scope when creating a staff account. Scoped staff see only their assigned locations, even if their role has property-wide permissions. Account creation, scope changes, disable/reset, custom role creation and password change require the actor’s current password. Disabling or changing the scope or password of an account invalidates existing sessions. Property-wide access to the bootstrap Super Admin cannot be changed through the staff directory. There is no self-service password recovery or owner succession workflow in this milestone. Till and task scopes are pending.
