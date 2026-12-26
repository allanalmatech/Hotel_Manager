# Updates from Git

The Super Admin can install new versions under **Updates**. The web page never runs Git and cannot change program files. It leaves a request in a folder, and a helper on the server, `bin/update.php`, does the work once a minute under a separate account.

## What an update does

1. **Check for updates** fetches one configured branch of one configured repository and lists what is new.
2. **Update now** asks for the Super Admin's password, records `install-update` in the activity log, and requests exactly the version that was shown.
3. The helper refuses the update, and changes nothing, if the installed files were edited on the server, the version does not follow on from the installed one, an applied migration was altered, a PHP file does not parse, the database is not healthy, or the release needs a server change first.
4. It closes the site, so everyone sees a "please wait" page.
5. If the release has migrations, it dumps the database, runs `hms.php upgrade` with the migration account, and gives the web account rights to new tables with `hms.php grants`.
6. It runs `hms.php health` and reopens the site. If any step fails, it puts the previous code and the dump back first. If the server stops partway, the next run does the same.

The helper cannot tell whether every page of a new version works. Test releases before merging them to the branch the server follows. **Anyone who can merge to that branch can run code on the server**, so protect the branch and use two-factor sign-in on GitHub.

The last 10 dumps are kept in `private/backups`. They are on the same machine, so they do not replace off-site backups.

## Set up the server

These steps are for Linux. Replace `<app-dir>`, `<php-group>` (the group PHP-FPM runs as) and `<schema>`. The server needs `git`, `mysql`, `mysqldump` and the PHP command line with `mysqli` and `mbstring`. The app must be a full clone, not a shallow one or an unpacked ZIP. The release that contains this helper has to be installed by hand once.

1. Create the account that owns the code. PHP-FPM must not run as this account.

   ```bash
   sudo useradd --system --home-dir /var/lib/hms-update --shell /usr/sbin/nologin hms-deploy
   sudo chown -R hms-deploy: <app-dir>
   sudo chmod -R go-w <app-dir>
   sudo install -d -o hms-deploy -g hms-deploy -m 755 /var/lib/hms-update /var/lib/hms-update/status
   sudo install -d -o hms-deploy -g hms-deploy -m 700 /var/lib/hms-update/private
   sudo install -d -o hms-deploy -g <php-group> -m 2770 /var/lib/hms-update/requests
   ```

   From now on, run manual Git commands as that account, for example `sudo -u hms-deploy git -C <app-dir> status`. As any other user, Git stops with "dubious ownership".

2. Create the migration database account. Its password must never be in PHP-FPM's settings.

   ```sql
   CREATE USER 'hms_migrate'@'localhost' IDENTIFIED BY '<long random password>';
   GRANT ALL PRIVILEGES ON `<schema>`.* TO 'hms_migrate'@'localhost' WITH GRANT OPTION;
   ```

3. Save the helper's settings as `/etc/hms-update.env`, owned by root with mode `600`. `HMS_RUNTIME_ACCOUNT` must match the web account exactly, including its host: `@localhost` and `@127.0.0.1` are different accounts. `SELECT user, host FROM mysql.user` lists them.

   ```ini
   HMS_DB_HOST=127.0.0.1
   HMS_DB_PORT=3306
   HMS_DB_NAME=<schema>
   HMS_DB_USER=hms_migrate
   HMS_DB_PASSWORD="<long random password>"
   HMS_RUNTIME_ACCOUNT=<web-db-user>@localhost
   HMS_UPDATE_DIR=/var/lib/hms-update
   HMS_UPDATE_REPOSITORY=https://github.com/allanalmatech/Hotel_Manager.git
   HMS_UPDATE_BRANCH=main
   ```

4. Create `/etc/systemd/system/hms-update.service`:

   ```ini
   [Unit]
   Description=Hotel Manager update helper
   After=network-online.target mysql.service

   [Service]
   Type=oneshot
   User=hms-deploy
   EnvironmentFile=/etc/hms-update.env
   ExecStart=/usr/bin/php <app-dir>/bin/update.php
   TimeoutStartSec=30min
   ```

   and `/etc/systemd/system/hms-update.timer`:

   ```ini
   [Unit]
   Description=Run the Hotel Manager update helper every minute

   [Timer]
   OnBootSec=1min
   OnUnitInactiveSec=1min
   AccuracySec=5s

   [Install]
   WantedBy=timers.target
   ```

   Then run `sudo systemctl daemon-reload && sudo systemctl enable --now hms-update.timer`.

5. Give PHP-FPM the folder, and nothing else from the helper's settings. Also make PHP notice replaced files at once. Add these lines to the hotel's own pool, which leaves other sites alone:

   ```ini
   env[HMS_UPDATE_DIR] = /var/lib/hms-update
   php_admin_value[opcache.validate_timestamps] = 1
   php_admin_value[opcache.revalidate_freq] = 0
   ```

   Reload PHP-FPM, or restart it if its service has no reload command. If PHP would keep old files for more than two seconds, the Updates page says so and refuses to install.

6. Let the web server serve any static file in `public/` by type instead of by name. Otherwise a release that adds a script, font or theme installs correctly but its new files return 404. For Nginx, with `root <app-dir>/public;`:

   ```nginx
   location ~ ^/[A-Za-z0-9][A-Za-z0-9/_-]*\.(?:css|js|woff2|svg|png|webp|ico|webmanifest)$ {
       try_files $uri =404;
   }
   ```

   Keep passing only `index.php` to PHP-FPM and returning 404 for everything else. Hidden files, other file types and names with an extra dot, such as `chart.min.js`, do not match this rule, so name public files without extra dots. Run `sudo nginx -t` before reloading. Apache already serves `public/` as a whole.

Open **Updates** as the Super Admin. Within a minute it shows the installed version, with no warning about the service or about writable program files. Then select **Check for updates**.

## When a release needs a server change

Developers: if a release needs something a pull cannot do, such as a web server rule, a PHP extension or a new setting, add it to `database/server-changes.json` in the same change:

```json
[{"id": "nginx-static-types", "what": "Let Nginx serve static files by type, as in docs/updates.md step 6."}]
```

The Updates page shows the text and will not install the release. After making the change, the operator confirms it, and the Super Admin checks again:

```bash
sudo systemd-run --pipe --wait -p User=hms-deploy -p EnvironmentFile=/etc/hms-update.env /usr/bin/php <app-dir>/bin/update.php confirm nginx-static-types
```

A release that adds a table must also list it in `database/runtime-grants.json`. The upgrade test fails if it does not.

## If the site stays closed

This happens only when an update failed and the previous version could not be put back. Read `/var/lib/hms-update/private/update.log`, fix the cause (often a full disk or a stopped database), and run the command above with `recover` in place of `confirm nginx-static-types`. It repeats the rollback and reopens the site. `private/journal.json` names the previous version and the dump if you need to restore by hand.
