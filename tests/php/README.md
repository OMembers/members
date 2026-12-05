These standalone PHP checks are for development and CI only and must not be
deployed into the production web root. They require PHP but no running database,
ORIS service, or browser.

Run from the repository root:

```sh
php tests/php/oris-entry-exists.php
```

The check uses `require_once` to load the dependency-free runtime helper from
`www/lib/oris_entry_lookup.php` without bootstrapping the legacy application. It verifies confirmed presence and absence, lookup
failures, associative entry lists, and malformed responses that must preserve
the local registration.

```sh
php tests/php/race-visibility.php
```

Covers the dependency-free race visibility and ORIS import rules in
`www/lib/race_visibility.php`.

```sh
php tests/php/race-store-limits.php
```

Covers cutting ORIS strings to the `TBL_RACE` column widths in
`www/lib/race_store.inc.php`.

```sh
docker compose -p members-oris-sync -f docker-compose.autotest.yml exec web php tests/php/oris-entry-lock.php
```

Unlike the checks above, this one needs the autotest database (run it in the web
container). It drives `processEntry` in `www/lib/oris_sync.inc.php` with a stub ORIS
service and a second DB connection: the per-entry lock (timeout, row deleted before the
lock, create switched to update), an edit made during a send ending as `PENDING_UPDATE`,
cancelling the ORIS entry of a row removed during its send, the sign-off helper and the
once-per-pass club entries lookup.

```sh
php tests/php/timezone.php
```

Covers the app timezone helpers in `www/timezone.inc.php`: ORIS / members local
datetimes are parsed in `$g_timezone` (default `Europe/Prague`) even when the server
default timezone is UTC. `race-store-limits.php` also checks that `OrisDeadlineToDb` follows `RegistrationDeadline` (#72).

```sh
php tests/php/oris-service-deadline.php
```

Covers the entries cron run budget cap in `OrisIntegrationService`: no ORIS call is
started with fewer than 5 s left before the deadline; without a deadline nothing changes.
(It writes to `www/logs/oris_sync.log`, so run it where that directory exists, e.g. the web container.)
