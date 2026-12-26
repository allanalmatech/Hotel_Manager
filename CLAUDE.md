# Hotel Manager — Claude Code handoff

Continue from this working snapshot. Read `progress.md` first, then `README.md`, `toDo.md`, and the relevant sections of `ROADMAP.md`. `CLAUDE_EXECUTION_PROMPT.md` is the original implementation brief; its “start here” instructions predate the work already recorded in this handoff. Update `progress.md` in the same change as each work session, recording what changed, what was actually tested, what remains blocked, and the next step.

## Open the project

The ZIP can be extracted into an empty folder and run on its own. For the original Git history and legacy source, clone the Sauna Manager baseline, check out the revision below in a new development branch, and overlay this ZIP at that checkout's root. If continuing in an existing working copy, inspect `git status` and merge the files without overwriting newer changes. Do not copy legacy PHP routes, data dumps, or hardware binaries into `public/`.

- Upstream baseline: `https://github.com/allanalmatech/sauna_manager.git`, commit `a24b56e1c696d77109ccdafb9578b58db4d417bc`. The local branch was `hms/platform-foundation`; the new HMS files were working-tree additions at handoff time.
- Intended publication target: `https://github.com/allanalmatech/Hotel_Manager.git`, local remote name `hotel-manager`. Do not assume the working snapshot has been published there. Inspect the remote and only commit or push when requested.
- Runtime: Core PHP and MySQLi, with no Composer or Node runtime dependency for the new app. Serve **only** `public/`. The ZIP contains the current runtime source, migrations, test, documentation, and original requirements; it does not contain credentials, server data, or the legacy tree.

## Current implementation

| Area | Files and behavior |
| --- | --- |
| Entry point | `public/index.php`, `app/views.php`, `public/platform.css`; CSRF, session and route authorization checks |
| Core and identity | `app/Core.php`, `app/Platform.php`; MySQLi, setup, role grants, password/session management, audit |
| Work locations | `app/Organization.php`; property, department and outlet assignments and filtered workspaces |
| Demo | `app/Demo.php`, `public/demo-login.js`; dedicated synthetic accounts with read-only, outlet-scoped access, owner-only switch and login autofill |
| Schema | `database/migrations/001_platform.sql`, `002_organization.sql`, `003_demo.sql`; checksummed CLI application through `bin/hms.php` |
| Tests | `tests/platform-http.php`; disposable HTTP fixture and regression cases, including scope and authorization denials |

Keep the numbered migrations immutable. Use a separate disposable schema for testing, and do not pass the hosted demo schema to integration tests. The demo defaults to on only when a fresh `_demo` schema is installed with the explicit demo environment settings. Preserve the demo accounts' read-only boundary as new modules are added.

## Hosted preview

Public URL: `https://hmgr.ecoguard.asutdev.site/`. Hosting is the existing Nginx/PHP-FPM server at `<server-ip>`, with SSH access held by the operator. Cloudflare hosts a DNS-only `A` record for the exact hostname; the origin presents the Let's Encrypt certificate and redirects HTTP. Demo mode was enabled and public sign-in verified. See `docs/deployment.md` for setup and rollout guidance.

The app is installed in `/srv/hms-demo`; Nginx serves `/srv/hms-demo/public` via `hms-demo-fpm.service`. The demo data is in `hotel_manager_demo`. Server-side environment settings and credentials are managed outside the app in the operator's private configuration directory; obtain access through the operator. Do not replace unrelated vhosts, change Cloudflare settings, treat demo data as hotel records, or use the live host to rehearse migrations.

## Next checkpoint

1. Start a clean disposable schema using [README.md](README.md), apply the latest migrations, and run the full HTTP integration test. Rehearse upgrade from an installed `001` fixture, check that role assignments and audit history survive, rerun the CLI, and document backup/restore evidence. Hosted fresh installation, demo smoke testing, and the earlier `001` integration run passed; the latest full standalone regression and earlier-release-to-current upgrade were not verified end-to-end.
2. Resume the unfinished G0/G1 work in `toDo.md`. Get a sanitized legacy schema and representative fixtures from the owner; characterize legacy workflows and finish account mapping, shared approvals, and authorization/installation checks. Work on independent fixtures while waiting for deployed-schema access.
3. Continue to catalog/POS, finance, and PMS in roadmap order. No live POS, reservation, accounting, or inventory workflow is implemented yet. Keep the public site labeled as a demo and record actual gate results before claiming a release.
