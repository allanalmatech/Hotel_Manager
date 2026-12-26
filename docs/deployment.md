# Installation and deployment

## Release targets

| Component | Target |
| --- | --- |
| GitHub | `https://github.com/allanalmatech/Hotel_Manager.git` (local remote: `hotel-manager`) |
| Browser | `https://hmgr.ecoguard.asutdev.site` |
| Cloudflare record | `A` for `hmgr.ecoguard.asutdev.site` → `<server-ip>` |
| Server administration | `<ssh-user>@<server-ip>` |

Keep the SSH identity file on the operator’s workstation, outside the checkout and web root. Use your local key path and compare the first SSH host-key fingerprint with a trusted copy from the hosting console:

```powershell
ssh -i "<path-to-your-key>" <ssh-user>@<server-ip>
```

## Provision the release environment

1. Confirm the origin OS, Apache configuration, free disk space, and IP persistence. Use supported PHP 8.3+ with `mysqli`/mysqlnd, `mbstring`, `gd`, sessions and OpenSSL; provision MySQL 8+ with InnoDB and utf8mb4. The first slice was tested locally with XAMPP PHP 8.0.30 and MariaDB 10.4.32; this does not verify the target environment.
2. Install a reviewed release into a directory such as `/srv/hotel-manager`. Set the site's document root to `/srv/hotel-manager/public` and do not alias the checkout root into any other vhost. Configure Apache/PHP to serve `index.php` and static assets; disable directory listings and CGI for the application. Keep deploy credentials, PHP logs, DB backups and the TLS private key outside public directories. If GitHub is private, grant the host a dedicated read-only deploy credential, not a workstation SSH identity or personal write token.
3. Create a dedicated empty database with `utf8mb4_unicode_ci`. Supply `HMS_DB_HOST`, `HMS_DB_PORT`, `HMS_DB_NAME`, `HMS_DB_USER`, `HMS_DB_PASSWORD` through the shell for CLI or a private server configuration for PHP. For local database access, prefer `127.0.0.1` and keep port 3306 off the public interface. Ensure runtime PHP really receives the environment values. Do not set `HMS_ALLOW_LOOPBACK_HTTP` on the origin.
4. With migration credentials, run `php bin/hms.php prepare` in a private terminal. The CLI operates only on the named schema and refuses a non-empty database without the HMS migration registry. The setup token lasts 30 minutes and must be entered over HTTPS. It is stored as a hash and cleared after use. Do not copy it into support tickets, command arguments or logs.
5. Use a restricted DB identity for PHP without DDL rights. During initial setup it also needs temporary `INSERT` rights on `properties`, `permissions`, `roles` and `role_permissions`, plus `UPDATE` on `installation`. After sign-in succeeds, revoke `INSERT` on `properties` and `permissions`, and revoke `UPDATE` on `installation`. Normal runtime rights for this milestone are:

   | Table | Rights |
   | --- | --- |
   | `installation`, `permissions`, `schema_migrations` | `SELECT` (`schema_migrations` needed only for CLI health) |
   | `properties` | `SELECT`, `UPDATE` |
   | `roles`, `audit_events` | `SELECT`, `INSERT` |
   | `role_permissions` | `SELECT`, `INSERT`, `DELETE` |
   | `users` | `SELECT`, `INSERT`, `UPDATE` |
   | `login_limits` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` |
   | `departments`, `outlets`, `document_sequences`, `catalog_categories`, `till_shifts`, `orders`, `order_lines`, `receipts`, `cancellation_requests`, `cancellation_lines` | `SELECT`, `INSERT`, `UPDATE` |
   | `catalog_items`, `catalog_images`, `catalog_item_outlets`, `stock_balances`, `stock_requests` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` |
   | `catalog_prices`, `stock_movements` | `SELECT`, `INSERT`, `DELETE` (deleted only when a suggestion that was never approved is withdrawn) |
   | `payments`, `refunds`, `journal_entries`, `journal_lines`, `expense_files`, `report_schedule_recipients` | `SELECT`, `INSERT` |
   | `accounts`, `expenses`, `money_moves`, `report_recipients`, `report_schedules`, `report_sends`, `room_types`, `rooms`, `bookings`, `room_closures`, `service_times`, `visits` | `SELECT`, `INSERT`, `UPDATE` |
   | `room_nights` | `SELECT`, `INSERT`, `UPDATE`, `DELETE` |

   The same list is in `database/runtime-grants.json`. With migration credentials that hold the grant option, `HMS_RUNTIME_ACCOUNT=<web-db-user>@<host> php bin/hms.php grants` applies it. It never removes rights, so still revoke the setup-only ones.

   Normal requests do not alter the schema. The migration identity needs DDL and migration registry write access for the dedicated schema and should not be configured in PHP's runtime environment. If initial DDL fails partway through, inspect the errors and use a fresh dedicated schema for a first install. Do not drop the current schema or reuse a live legacy database as a recovery step.
6. Run `php bin/hms.php health`. Verify HTTPS, owner sign-in, staff permission denial, and that `/?page=setup` returns 404 after setup. Requests for source paths (`/config/db.php`, `/sauna.sql`, `/.git/config`, `/bin/hms.php`) must not serve those files. Confirm setup-only DB grants have been revoked.

## Upgrade an installed HMS schema

Once [updates from Git](updates.md) are set up, the Super Admin can do this from the **Updates** page, including the backup and database rights. The steps below are the manual way.

Take the HMS site offline and verify a restorable database backup before changing code or schema. With the new release and migration credentials, run `php bin/hms.php upgrade`, apply any added runtime grants, then run `php bin/hms.php health`. Verify sign-in and scoped access before reopening the site. Migration `002_organization.sql` leaves existing accounts property-scoped; review and explicitly narrow staff assignments as appropriate. Migration `004_catalog_pos.sql` adds the selling tables and gives the new permissions to the matching starter roles; review those roles and add the runtime grants above. Migration `005_finance.sql` adds the books, posts one opening entry for sales made before the upgrade, and gives the finance permissions to the matching starter roles. Migration `008_rooms.sql` adds rooms and bookings and gives their permissions to the matching starter roles. Migration `009_service_times.sql` adds services booked by time. Pictures and expense papers need `file_uploads` on, `upload_max_filesize` of at least 5M and `post_max_size` above it. `prepare` will not upgrade a live installation. If `upgrade` fails partway through, it records an interrupted migration and refuses to replay it. Restore the pre-upgrade backup and matching application code before retrying. This process applies only to HMS schemas; it does not import the Sauna Manager schema.

## Email reports

Migration `007_report_emails.sql` adds the tables. Set these for PHP **and** for the cron job, in the same private configuration as the database settings:

| Setting | Meaning |
| --- | --- |
| `HMS_MAIL_HOST`, `HMS_MAIL_PORT` | The mail server. The port is 587 by default, or 465 with `tls` |
| `HMS_MAIL_SECURITY` | `starttls` (default) or `tls`. `none` works only for a mail server on the same machine |
| `HMS_MAIL_USER`, `HMS_MAIL_PASSWORD` | Mail sign-in. Leave both out if the server needs none |
| `HMS_MAIL_FROM` | The address reports come from. Its domain should allow this mail server (SPF and DKIM), or reports land in spam |
| `HMS_APP_URL` | The public HTTPS address of this installation, used for links in the emails |

Run the sender every five minutes as the same user as PHP. It sends only what is due, and a second copy started at the same time does nothing:

```cron
*/5 * * * * . /path/to/private/hms.env && php /srv/hotel-manager/bin/send-reports.php
```

The file must `export` each setting. If the server uses [Updates from Git](updates.md), include `HMS_UPDATE_DIR` too, so that nothing is sent halfway through an update. **Reports by email** shows a warning when the settings are missing or the sender has not run for an hour. The links to confirm and stop carry a private key in the address, so keep web server access logs private.

## Cloudflare and Apache

- If the Cloudflare zone is `asutdev.site`, the DNS record name is `hmgr.ecoguard`; if the delegated zone is `ecoguard.asutdev.site`, the name is `hmgr`. Check that the **edge certificate actually covers** `hmgr.ecoguard.asutdev.site` before enabling the proxy. A wildcard for `*.asutdev.site` does not match this nested hostname. Use a certificate covering the exact name (e.g. an appropriate Cloudflare certificate option) or the appropriate delegated zone. DNS-only service requires a publicly trusted origin certificate.
- Configure an origin certificate for the exact hostname and set Cloudflare SSL/TLS to **Full (strict)** when proxied. Use Apache TLS with `ServerName hmgr.ecoguard.asutdev.site`, and redirect HTTP to that canonical HTTPS address at the edge or origin. Example directory block for the TLS vhost:

  ```apache
  DocumentRoot /srv/hotel-manager/public
  <Directory /srv/hotel-manager/public>
      AllowOverride None
      Options -Indexes -ExecCGI
      DirectoryIndex index.php
      Require all granted
  </Directory>
  ```

  Use the host's standard PHP handler and load private environment configuration separately. If enabling visitor-IP restoration for rate limiting, accept `CF-Connecting-IP` only from trusted Cloudflare addresses, and ensure the origin cannot be reached by arbitrary clients supplying that header. The app itself does not trust forwarding headers.
- Restrict SSH to operator networks, keep DB access private, and restrict origin HTTPS to Cloudflare where appropriate. Do not activate production access until the applicable roadmap release gates and operational sign-off pass.

## Hosted demo preview

The current milestone is live at [hmgr.ecoguard.asutdev.site](https://hmgr.ecoguard.asutdev.site/). The Cloudflare record is DNS-only. Nginx serves HTTPS with an exact-host Let's Encrypt certificate, redirects public HTTP, and retains the ACME challenge path for renewal. The origin files are in `<app-dir>`, with dedicated PHP-FPM and a separate loopback preview on a loopback-only port. The database `<demo-database>` holds sample data only. Choose a demo account to fill the login form and select **Sign in**.

On a fresh demo installation only, set `HMS_DEMO_MODE=1`, use a schema name ending in `_demo`, and supply a private random `HMS_DEMO_SECRET` of at least 32 bytes. Installation creates the sample locations and low-privilege accounts and enables the preview. The bootstrap Super Admin can change visibility under **Demo mode**, using their current password. Turning it off also prevents demo logins and revokes demo sessions. Do not use this configuration on a real hotel database. Keep `HMS_ALLOW_LOOPBACK_HTTP` unset on publicly accessible application instances.

## XAMPP subdirectory hosting

For local XAMPP development with `AllowOverride All`, the checked-in Apache rules deny direct access to the checkout and allow only its `public/` subtree. Set the DB environment and `HMS_ALLOW_LOOPBACK_HTTP=1` in a **local Apache config outside the checkout**, restart Apache, and visit `http://127.0.0.1/Hotel_Manager/sauna_manager/public/`. If `.htaccess` is ignored or the web server is not Apache, these rules do not protect the legacy tree: use a dedicated site whose document root is `public/`.
