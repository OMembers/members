# Playwright tests

This directory contains browser end-to-end tests for local development, CI, and debugging.
These files are not part of the PHP runtime and must not be deployed to the productive web root.

## Local usage

1. Start the development stack so the application is reachable, for example on `http://web:10100/members`.
2. Install test dependencies:
   ```bash
   npm install
   ```
3. Run all regular tests:
   ```bash
   npm run test:e2e
   ```
4. Repeat the non-ORIS workflows with ORIS fully disabled or with only its club key omitted:
   ```bash
   npm run test:e2e:no-oris
   npm run test:e2e:no-oris-key
   ```
   These command-line-only suites send a test header understood only by the committed Docker autotest configuration. They keep the ORIS mock process and health endpoint running, temporarily select the required mock mode, and restore its exact previous mode, status code, and delay after the run.
5. Run the manual-only bank connector error suite:
   ```bash
   npm run test:e2e:bank-errors
   npm run test:e2e:oris-errors
   ```
   These suites are intentionally excluded from the default `npm run test:e2e` run because they toggle global mock failure modes and can interfere with other workflows.
6. Write new specs using shared constants instead of hardcoded usernames:
   ```js
   const { TEST_USERS } = require('./constants/users');
   const user = TEST_USERS.member;
   ```

## Configuration

- `PLAYWRIGHT_BASE_URL` overrides the application URL. Default: `http://web:10100/members/`
- `MAILPIT_BASE_URL` overrides the local mail catcher API URL. Default: `http://mailpit:8025`
- `member-account-email.spec.js` creates a temporary member, selects "Vygenerovat a zaslat emailem" in `user_login_edit.php`, checks the email delivered by `user_login_edit_exc.php`, and logs in with the generated credentials. It requires PHP mail delivery configured to Mailpit and removes its member/account and captured message afterward. Run it with `npx playwright test tests/playwright/member-account-email.spec.js --project=chromium --workers=1`.
- `MEMBERS_E2E_SUITE=no-oris` disables all ORIS configuration for application requests and makes mock `/API` return HTTP 503
- `MEMBERS_E2E_SUITE=no-oris-key` leaves ORIS enabled but omits `$g_oris_club_key` for application requests
- `MAILPIT_URL` overrides the Mailpit API base URL used by `tests/playwright/helpers/mail.js`. Default: `http://mailpit:8025`
- Captured outgoing email can be inspected/asserted on via `tests/playwright/helpers/mail.js` (`clearMailbox`, `waitForEmailTo`)
- The reusable login helper lives in `tests/playwright/components/login.js`
- Shared auth constants live in `tests/playwright/constants/auth.js`
  - `DEFAULT_PASSWORD` = `54321`
- Shared seeded test users live in `tests/playwright/constants/users.js`
  - `TEST_USERS.administrator` = `admin`
  - `TEST_USERS.registrar` = `tnov_1`
  - `TEST_USERS.manager` = `tnov_2`
  - `TEST_USERS.clubAdmin` = `tnov_3`
  - `TEST_USERS.smallManager` = `tnov_4`
  - `TEST_USERS.member` = `tnov_5`
  - `TEST_USERS.accountant` = `tnov_6`
- Shared reusable member fixtures keyed by registration id live in `tests/playwright/constants/members.js`
- The test-only `member-7203-setup` project ensures the shared `7203` fixture before parallel workflow projects start and fails if that registration is already duplicated
- Shared group IDs, route maps, and per-role login expectations live in `tests/playwright/constants/routes.js`
- Prefer importing `TEST_USERS` in specs instead of hardcoding seeded usernames
- Reusable workflow helpers live under `tests/playwright/helpers/`
- Shared multi-step workflow specs can live under `tests/playwright/workflows/`
- `workflows/oris-relay-race-flow.spec.js` covers imported relay races, whose registrations stay local and do not create individual ORIS entries
- `workflows/race-default-view.spec.js` covers the "Naše závody" default view (#78) on race lists, the home page, `rss.php`, `api_racelist.php` and `api_directory.php`. It seeds its own races straight into `tst_zavod` and asserts only on them.
  - Feature-off checks: the committed Docker autotest configuration turns `$g_oris_auto_sync` off for a single request carrying the header `X-Members-Autotest-Oris-Sync: 0` (the spec sets it with `test.use({ extraHTTPHeaders })`), so parallel specs are unaffected. `MEMBERS_ORIS_AUTO_SYNC=0` in the web container environment turns it off for the whole stack. Neither exists in production configuration.
- Manual-only suites can use a dedicated Playwright config when they must stay out of the default parallel run
  - Bank connector error checks: `npm run test:e2e:bank-errors`
  - Config: `playwright.bank-errors.config.js`
  - ORIS connector error checks: `npm run test:e2e:oris-errors`
  - Config: `playwright.oris-errors.config.js`
  - Deletion checks cover hung/closed connections and HTTP 503, including when
    the organiser has already removed the ORIS entry. They verify that the local
    entry survives the failure and that retrying after recovery removes it.
    Run those organiser-removal cases with:
    ```bash
    npm run test:e2e:oris-errors -- --grep 'registration deletion preserves the local entry after organiser removal'
    ```

## Finance authorization regression

`finance-claim-orphan-auth.spec.js` covers PR #87 (`08dcd65`): claim ownership,
finance permissions, rejected writes, POST-only mutations, hidden/invalid assignment
targets, HTML escaping, and successful claim and orphan-payment operations.
Run it with:

```bash
npx playwright test tests/playwright/finance-claim-orphan-auth.spec.js --project=chromium --workers=1
```

This dev/test-only spec reads the local PHP `www/cfg/_cfg.php` database settings
and uses `tst_` tables. For a remote test stack, override them with
`PLAYWRIGHT_DB_HOST`, `PLAYWRIGHT_DB_PORT`, `PLAYWRIGHT_DB_USER`,
`PLAYWRIGHT_DB_PASSWORD`, and `PLAYWRIGHT_DB_NAME` as needed. Use a development
or autotest database. It reserves payment/bank transaction ID `870001` and hidden
user ID `5987`, resets its fixtures before each test, and removes them afterward.
Payments have zero amounts to avoid affecting shared member balances. It does
not modify bank mock settings. Like all files in this directory, it must not be
deployed into the productive web root.
