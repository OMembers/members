# Auta na akci (doprava typ 4) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Per-event car list (transport type 4) where members enrol themselves, other members, or external people, and race finance can prefill per-person transport amounts from a km × rate formula.

**Architecture:** New tables `race_cars`, `race_car_people`, `settings`; new columns on `zavod`. Pure cost formula in a dependency-free `www/lib/race_cars_calc.php` (PHP CLI test). DB access + permission helpers in `www/common_race_cars.inc.php`. New popup page `race_cars.php` (+ `_exc`), new finance menu page `fin_settings.inc.php`, and a server action + JS fill in race finance.

**Tech Stack:** PHP (legacy procedural, `query_db`, `correct_sql_string`), MariaDB, vanilla JS (`www/finance.js`), Playwright e2e (`tests/playwright`), PHP CLI checks (`tests/php`).

**Spec:** `docs/superpowers/specs/2026-11-26-auta-na-akci-design.md`

## Global Constraints

- New transport value: `zavod.transport = 4`, label „Auta – zápis do konkrétního auta“; types 0–3 behave exactly as before.
- Everything gated by `$g_enable_race_transport`.
- Do not touch `www/version.inc.php` (upstream bumps at release).
- Migration file `www/_SQL/zmeny_3.5.3.680.sql.php` + `AddZmenyFile('3.5.3.680');` (placeholder build number — maintainers may renumber).
- Table defines added to **both** `www/cfg/_tables.php` and `docker/config/autotest/_tables.php`; schema also appended to `docker/db_init/d235220_members_latest.sql` (autotest DB is built from it, migrations are not run).
- Free-text names (`driver_name`, `name`, `note`) escaped with `correct_sql_string()` on write and `htmlspecialchars()` on output.
- Rate setting key `fin_km_rate`, default `4`. Amounts are whole Kč (`round()`), charges negative, credits positive (`finance.amount` convention).
- Run e2e: `docker --context desktop-linux compose -p members-autotest -f docker-compose.autotest.yml exec web npx playwright test <spec>`; PHP checks: `php tests/php/<file>.php` from repo root.
- Commits end with `Co-Authored-By: Claude Opus 5.5 <noreply@anthropic.com>`.

## Review Focus

1. Member enrolled twice (as driver of one car and passenger of another, or in two cars) → second enrol rejected with message; covered in Task 4 test `member cannot be in two cars`.
2. Car full → further enrol rejected server-side even if form is forged; Task 4 test `full car rejects enrol via direct POST`.
3. After registration deadline a plain member's POST to `race_cars_exc.php` is rejected (not just hidden buttons); Task 4 test `closed registration is read-only for member`.
4. XSS in external name (`<script>`) renders escaped on cars page and finance page; Task 4 test `external name is escaped`.
5. Clicking 🚗 prefill twice does not duplicate `zavxus` rows nor double amounts; Task 6 test `prefill is idempotent`.

---

### Task 1: Schema, table defines, settings

**Files:**
- Create: `www/_SQL/zmeny_3.5.3.680.sql.php` (copy structure of `zmeny_3.5.1.673.sql.php`)
- Modify: `www/_SQL/zmeny.sql.php` (append `AddZmenyFile('3.5.3.680');` after `3.5.2.677`)
- Modify: `www/cfg/_tables.php`, `docker/config/autotest/_tables.php`
- Modify: `docker/db_init/d235220_members_latest.sql`

**Interfaces:**
- Produces: constants `TBL_RACE_CARS` (`tst_race_cars`), `TBL_RACE_CAR_PEOPLE` (`tst_race_car_people`), `TBL_SETTINGS` (`tst_settings`); columns `zavod.doprava_km INT NULL`, `zavod.doprava_sazba INT NULL`.

- [ ] **Step 1: Write migration** with `$sql[0..4]`:
  - `CREATE TABLE race_cars (id INT UNSIGNED AI PK, id_zavod INT UNSIGNED NOT NULL, id_driver SMALLINT UNSIGNED NULL, driver_name VARCHAR(100) NULL, seats TINYINT UNSIGNED NOT NULL, note VARCHAR(255) NULL, id_created_by SMALLINT UNSIGNED NOT NULL, KEY(id_zavod))` utf8 czech collation like other tables.
  - `CREATE TABLE race_car_people (id INT UNSIGNED AI PK, id_car INT UNSIGNED NOT NULL, id_user SMALLINT UNSIGNED NULL, name VARCHAR(100) NULL, id_added_by SMALLINT UNSIGNED NOT NULL, KEY(id_car))`.
  - `CREATE TABLE settings (name VARCHAR(64) PK, value VARCHAR(255) NOT NULL)`; `INSERT INTO settings VALUES ('fin_km_rate','4')`.
  - `ALTER TABLE zavod ADD doprava_km INT NULL, ADD doprava_sazba INT NULL`.
- [ ] **Step 2: Add defines** to both `_tables.php` files and the same DDL (with `tst_` names) + seed row to the init SQL.
- [ ] **Step 3: Rebuild autotest DB and verify**
  Run: `docker --context desktop-linux compose -p members-autotest -f docker-compose.autotest.yml down -v && ... up -d --build`, then `exec db mariadb -u appuser -papppass members_test -e "SHOW TABLES LIKE 'tst_%car%'; SELECT * FROM tst_settings; SHOW COLUMNS FROM tst_zavod LIKE 'doprava%';"`
  Expected: 2 car tables, `fin_km_rate|4`, 2 columns.
- [ ] **Step 4: Run full e2e suite** — expect only the 2 known-failing wizard tests failing.
- [ ] **Step 5: Commit** `feat(db): tables for per-event cars and settings`

### Task 2: Cost formula (pure)

**Files:**
- Create: `www/lib/race_cars_calc.php`
- Test: `tests/php/race-cars-calc.php`

**Interfaces:**
- Produces: `race_cars_calc(array $cars, int $km, int $rate): array` where `$cars = [ ['driver_user' => ?int, 'created_by' => int, 'people' => [ ['user' => ?int, 'added_by' => int], ... ] ], ... ]`; returns `[user_id => int amount]` (members only; external driver's credit and every external's share booked to `created_by` / `added_by`).

Algorithm (spec, verbatim intent):
```
total = km * rate * count(cars);  N = count(cars) + sum(count(people))
share = total / N   (float)
for each car: payer = driver_user ?? created_by;  acc[payer] += km*rate - share
for each person: payer = user ?? added_by;        acc[payer] -= share
round each acc to int at the end; return [] if km<=0 or N==0
```

- [ ] **Step 1: Write failing test** (same style as `tests/php/oris-entry-exists.php`, exit 1 on failure). Cases with `rate=4, km=100`:
  - one car, member driver 1 + member passengers 2,3 → `[1 => 267, 2 => -133, 3 => -133]` (total 400, share 133.33; driver 400−133.33=266.67→267)
  - two cars (drivers 1,4), passengers 2,3,5 + external added by 2 → N=6, share 133.33: `1=>267, 4=>267, 2=>-267, 3=>-133, 5=>-133`
  - external driver created by 7, passenger 8 → `7=>200, 8=>-200`
  - km=0 → `[]`; no cars → `[]`
- [ ] **Step 2:** `php tests/php/race-cars-calc.php` → FAIL (file missing).
- [ ] **Step 3: Implement** `race_cars_calc` (no app bootstrap, no DB).
- [ ] **Step 4:** run → PASS.
- [ ] **Step 5: Commit** `feat: car transport cost formula`

### Task 3: Transport type 4 in race forms, registration, race list

**Files:**
- Modify: `www/race_edit.php:305` and the matching radio block in `www/race_new.php` (add `value="4"` radio „Auta – zápis do konkrétního auta“)
- Modify: `www/common_race.inc.php:302-319` (case 4 → `'Auta'`)
- Modify: `www/us_race_regon.php:126-137,188-205` (type 4: text „Doprava: zapiš se do auta“ + link `race_cars.php?id_zav=<id>` via `open_win`; no input)
- Modify: `www/ct_renderer_races.inc.php` `ActivityRenderer::render` — when `$g_enable_race_transport && $row->rec['transport']==4`, append ` / <A HREF="javascript:open_win('./race_cars.php?id_zav=<id>','')" title="Auta">&#x1F697;</A>` to every return branch (ensure the race list query in `us_races.inc.php` selects `transport`).
- Test: `tests/playwright/workflows/race-cars-flow.spec.js` (new; Tasks 4 and 6 extend it)

**Interfaces:**
- Consumes: Task 1 schema. Produces: page link `./race_cars.php?id_zav=<race_id>`.

- [ ] **Step 1: Failing test** `race with transport 4 shows car link`: `createRace(page,{transport:'4', entryDate1:+3 days, ...})`, login as `member`, go to member race list, expect a link with `title="Auta"` whose href contains `race_cars.php?id_zav=${race.id}`; open `race_edit.php?id=` as registrar → radio value 4 checked.
- [ ] **Step 2:** run → FAIL.
- [ ] **Step 3: Implement** edits above.
- [ ] **Step 4:** run → PASS; run `race-regs-all-transport-focus.spec.js` → still PASS.
- [ ] **Step 5: Commit** `feat: transport type 4 (cars) in race forms and list`

### Task 4: Cars page (list, add car, enrol, remove, permissions, deadline)

**Files:**
- Create: `www/common_race_cars.inc.php`, `www/race_cars.php`, `www/race_cars_exc.php`
- Test: extend `tests/playwright/workflows/race-cars-flow.spec.js`

**Interfaces:**
- Consumes: `TBL_*` from Task 1; `raceterms::GetActiveRegDateArr`, `GetTimeToReg`, `GetCurrentDate` (same "finished" rule as `ActivityRenderer`: `($t==-1 && $d[0]!=0) || ($d[0]==0 && datum <= today)`).
- Produces (in `common_race_cars.inc.php`):
  - `race_cars_load(int $race_id): array` → shape accepted by `race_cars_calc` plus display fields (`id`, `driver_label`, `seats`, `note`, people with `id`, `label`).
  - `race_cars_is_open(array $race): bool`
  - `race_cars_is_admin(array $race): bool` — `IsLoggedAdmin()||IsLoggedRegistrator()||IsLoggedFinance()||IsLoggedManager()||$race['vedouci']==$usr->user_id`
  - `race_cars_can_edit_car(array $race, array $car): bool` — open && (driver or creator), or admin
  - `race_cars_can_remove_person(array $race, array $car, array $person): bool` — open && (that member, adder, or car's driver/creator), or admin, or `IsLoggedSmallManager()` and person's `users.chief_id == $usr->user_id`
  - `race_cars_member_in_race(int $race_id, int $user_id): bool` (driver or passenger anywhere)
  - `settings_get(string $name, ?string $default=null): ?string`, `settings_set(string $name, string $value): void`

`race_cars_exc.php` actions (POST, `IsLoggedUser()` required, race must have `transport==4`, else error redirect): `add_car` (driver = self | member id | external name, seats 1–8, note), `edit_car`, `del_car` (deletes people too), `enrol` (self | member id | external name, into `id_car`), `unenrol`, `set_km` (admin only). Each rejects: closed & not admin, permission false, member already in race, car full (`count(people) >= seats`). Redirect back to `race_cars.php?id_zav=..&msg=<code>`.

`race_cars.php`: popup page (header/footer like `race_reg_view.php`), shows race name, km field (editable for admin), indicative share via `race_cars_calc` for the current user, each car as table row: driver, `obsazeno/seats`, note, people list with ✖ where permitted, enrol form (self button, member `<select>` of `hidden=0` users by `sort_name`, external text). Form to add a car at bottom. All read-only when `!race_cars_is_open && !race_cars_is_admin`.

- [ ] **Step 1: Failing tests** in the spec (serial; race with `entryDate1` +3 days unless noted):
  - `member adds car and enrols self, other member, external` → page lists driver name, `3/4`, names.
  - `member cannot be in two cars` → second enrol shows error msg, count unchanged.
  - `full car rejects enrol via direct POST` (`postFormInSession` to exc) → people count stays = seats.
  - `external name is escaped` → enrol name `<script>x</script>`; page HTML contains `&lt;script&gt;`.
  - `closed registration is read-only for member` → race with `entryDate1` −1 day: no add-car form; direct POST `add_car` as member → no car created; as registrar → created.
  - `small manager can remove own group member only`.
- [ ] **Step 2:** run → FAIL.
- [ ] **Step 3: Implement** helpers, page, exc.
- [ ] **Step 4:** run → PASS.
- [ ] **Step 5: Commit** `feat: per-event cars page`

### Task 5: Finance settings page

**Files:**
- Create: `www/fin_settings.inc.php`, `www/fin_settings_exc.php`
- Modify: `www/nav.inc.php:139` (`DrawMenuItem('Nastavení',_FINANCE_GROUP_ID_,8);`), `www/index.php` finance switch (`case 8: require_once "fin_settings.inc.php";`)
- Test: `tests/playwright/fin-settings.spec.js`

**Interfaces:** Consumes `settings_get/settings_set` (Task 4). Access: `IsLoggedFinance() || IsLoggedAdmin()`; value must be integer 0–100, else error msg.

- [ ] **Step 1: Failing test**: as `accountant`, open `index.php?id=800&subid=8`, field shows `4`; save `5` → reload shows `5`; as `member` POST to exc → value unchanged; restore `4` in `afterAll`.
- [ ] **Step 2:** FAIL. **Step 3:** implement. **Step 4:** PASS.
- [ ] **Step 5: Commit** `feat: finance settings page with km rate`

### Task 6: Race finance prefill from cars

**Files:**
- Modify: `www/race_finance_view.php` (new `payment == "cars"` branch)
- Modify: `www/race_finance.inc.php` (button, per-row `data-car-transport`, transport cell `data-fill`)
- Modify: `www/finance.js` (`fillCarTransport()`, payrule exemption)
- Test: extend `race-cars-flow.spec.js`

**Interfaces:** Consumes `race_cars_load`, `race_cars_calc`, `settings_get`.

Behaviour:
- Button „🚗“ (title „Předvyplnit dopravu z aut“) shown only when race `transport==4`; it POSTs `?payment=cars&race_id=`.
- Server branch: rate = `zavod.doprava_sazba` if set else `settings_get('fin_km_rate')`, store it to `doprava_sazba` (snapshot); for every member id returned by `race_cars_calc` without a `zavxus` row for the race, INSERT `zavxus` like `api_race_entry.php` `entryByFin` (`kat=''`, `participated=1`, `add_by_fin=1`, `transport=0`); skip existing rows (idempotent). Redirect to the finance page with `&carfill=1`. Nothing written to `finance`.
- Rendering: for rows whose `u_id` is in the calc result, add row attr `data-car-transport="<amount>"` and render transport cell with `data-fill='1'`.
- `finance.js` `fillCarTransport()`: for each `tr[data-car-transport]` call `fillFinanceRow(row,'overwrite',{transport:Number(row.dataset.carTransport)},false)`; run on load when URL has `carfill=1`.
- Payrule (`fillFinanceRow` with `perform==='payrule'`): when `row.dataset.carTransport` is set, use it as the transport value; if it is `>= 0` (driver credit) exclude `transport` from rule application (keep value); if negative, apply rules normally.

- [ ] **Step 1: Failing tests**:
  - `prefill fills car amounts`: race transport 4, `doprava_km=100`, car driver `member`, passengers `manager` + one external added by `manager`, plus unregistered `smallManager` in the car → as `accountant` click 🚗; N=4, share 100: transport cells `member +300`, `manager -200`, `smallManager -100`; `smallManager` row shows `F`; `finance` table unchanged until „Změnit platby“ submitted.
  - `prefill is idempotent`: click 🚗 again → same values, one `zavxus` row per member (`getRaceDetail`).
  - `payrule does not cut driver credit`: with a `C` 50 % rule for passenger's finance type (`createPaymentRule`), give `manager` that finance type, 🪄 → driver `member` still `+300`, `manager` `-200` → `-100`.
  - `rate change does not change snapshotted race`: set rate 5 in settings, click 🚗 again → still 100/km×4 amounts; restore rate.
- [ ] **Step 2:** FAIL. **Step 3:** implement. **Step 4:** PASS, plus `financial-flow.spec.js` still PASS.
- [ ] **Step 5: Commit** `feat: prefill race finance transport from cars`

### Task 7: Full regression

- [ ] Run `php tests/php/*.php` and full `npm run test:e2e` in the autotest container. Expected: all pass except the 2 known upstream wizard failures.
- [ ] Commit any fixes.

---

## Addendum 2026-11-27: per-car km, no driver credit

Spec: section „Změna 2026-11-27“ in `docs/superpowers/specs/2026-11-26-auta-na-akci-design.md`.

### Task 8: per-car km + new calculation

**Files:** `www/_SQL/zmeny_3.5.3.680.sql.php`, `docker/db_init/d235220_members_latest.sql`, `www/lib/race_cars_calc.php`, `tests/php/race-cars-calc.php`, `www/common_race_cars.inc.php`, `www/race_cars.php`, `www/race_cars_exc.php`, `www/race_finance_view.php`, `www/race_finance.inc.php`, `tests/playwright/workflows/race-cars-flow.spec.js`.

**Interfaces:**
- `race_cars_calc(array $cars, int $rate, bool $charge): array` — car shape gains `'km' => ?int`. Returns `[user_id => int]` for **every** member payer (driver-member, created_by of external driver, passenger-member, added_by of externals), value 0 when `!$charge` or car has no km. Pure, `round()` at end.
- `race_cars_charges(array $race): bool` — `typ0` in `['Z','T']`.
- `race_cars_km_deadline(array $race): int` — timestamp end of 7th day after `datum2 ?: datum`.
- `race_cars_can_set_car_km(array $race, array $car): bool`.
- exc action `set_car_km` (`id_car`, `km`); `set_km` removed.
- exc action `set_rate` (`rate` 0–100), allowed `race_cars_can_set_rate(): bool` = finance || admin.
- `race_cars_ensure_rate(array &$race): void` — fills NULL `doprava_sazba` from settings; called from race_cars.php, and race_new/race_edit exc when transport=4.

- [ ] Calc tests (RED then GREEN): race 2 cars (100 km, 50 km, rate 4, 3+2 people) → everyone −240; external driver charged to creator; car without km → its people 0, others share only km cars; `charge=false` → all members 0; external passenger doubles adder's share.
- [ ] Migration: replace `zavod.doprava_km` with `race_cars.km INT NULL`; same in db_init dump.
- [ ] Page: per-car km cell (input form when allowed), warning „U N aut chybí km.“, own share line; remove race km form.
- [ ] Rate: ensure on race save (transport=4) + page load; rate form on page for finance/admin; finance prefill no longer snapshots, render computes amounts whenever rate set.
- [ ] Finance prefill + render use new calc; zavxus insert for all member payers.
- [ ] E2E: driver sets km after registration deadline; driver blocked after deadline+7, finance allowed, leader allowed; soustředění prefill gives 0; update existing set_km tests to set_car_km; rate: new race gets global rate, finance changes race rate, member cannot, global change does not touch existing race.
- [ ] Full regression, commit.

### Task 9: departure + enrol note (spec „Změna 2026-11-30“)

**Files:** migration 3.5.3.680 + `docker/db_init/d235220_members_latest.sql`; `www/lib/race_cars_calc.php`
(`race_cars_parse_depart(string $date, string $time): int|null|false`, `race_cars_format_depart(?int $ts, string $place): string`);
`www/common_race_cars.inc.php` (load `depart_place`, `depart_time`, person `note`); `www/race_cars.php`; `www/race_cars_exc.php`
(`add_car`/`edit_car` fields, `enrol` note, `set_person_note`); members_api `endpoints/cars.php` + `openapi.yaml`.

- [ ] PHP test `tests/php/race-cars-depart.php`: parse (empty time → null; bad date/time → false; valid → ts in Europe/Prague), format (`So 14.3. 6:30, Brno`, place only, time only, nothing → '').
- [ ] E2E in `race-cars-flow.spec.js`: driver adds car with departure → shown in `td.car-depart`; edit changes it; enrol with note → shown; `set_person_note` by self ok, by unrelated member `err_perm`.
- [ ] Implement, run PHP tests + race-cars-flow, commit. API: lint (`php -l`), commit on `feature/race-cars`.
