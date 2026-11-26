const { test, expect } = require('@playwright/test');
const { TEST_USERS } = require('../constants/users');
const { getCurrentUser } = require('../helpers/api');
const { getFinalMemberBalance } = require('../helpers/finance');
const { loginAs, postFormInSession } = require('../helpers/browser');
const {
  createPaymentRule,
  createRace,
  setMemberFinanceType,
  setMemberSmallManager,
  submitMemberFinanceEntry,
  submitMemberRaceRegistration,
} = require('../helpers/app-actions');
const { financeRow, runRaceFinanceWizard } = require('../helpers/race-finance');
const {
  addUtcDays,
  createWorkflowRun,
  formatCzDate,
} = require('../helpers/workflow-runtime');

// Per-event cars (transport type 4). Tasks 4 and 6 extend this serial flow via `state`.
const state = {};

async function readMemberChiefId(page, userId) {
  await page.goto(`./mng_edit.php?id=${userId}`);
  return page.locator('select[name="mng"]').inputValue();
}

const carsUrl = (raceId) => `./race_cars.php?id_zav=${raceId}`;
const carRow = (page, driverName) => page.locator('tr.car', { hasText: driverName });

async function addCar(page, { driverName, seats, note = '' }) {
  const form = page.locator('form#add-car');
  await form.locator('select[name="id_driver"]').selectOption('0');
  await form.locator('input[name="driver_name"]').fill(driverName);
  await form.locator('input[name="seats"]').fill(String(seats));
  await form.locator('input[name="note"]').fill(note);
  await form.locator('button[type="submit"]').click();
  await page.waitForLoadState();
}

test.describe.serial('Race cars flow', () => {
  test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      const run = createWorkflowRun('race-cars-flow');
      await loginAs(page, 'registrar');
      state.run = run;
      state.race = await createRace(page, {
        name: `PW cars ${run.runId}`,
        date: formatCzDate(addUtcDays(new Date(), 14)),
        categories: 'H21;D21',
        transport: '4',
        entryDate1: formatCzDate(addUtcDays(new Date(), 3)),
      });
      state.closedRace = await createRace(page, {
        name: `PW cars closed ${run.runId}`,
        date: formatCzDate(addUtcDays(new Date(), 14)),
        categories: 'H21;D21',
        transport: '4',
        entryDate1: formatCzDate(addUtcDays(new Date(), -2)),
      });
    } finally {
      await context.close();
    }

    state.memberUser = await getCurrentUser(browser, TEST_USERS.member);
    state.smallManagerUser = await getCurrentUser(browser, TEST_USERS.smallManager);
    // other member outside the small manager's group
    state.otherUser = await getCurrentUser(browser, TEST_USERS.clubAdmin);

    const mngContext = await browser.newContext();
    const mngPage = await mngContext.newPage();
    try {
      await loginAs(mngPage, 'manager');
      state.memberOriginalChiefId = await readMemberChiefId(mngPage, state.memberUser.user_id);
      if (state.memberOriginalChiefId !== String(state.smallManagerUser.user_id)) {
        await setMemberSmallManager(mngPage, state.memberUser.user_id, state.smallManagerUser.user_id);
        state.memberChiefChanged = true;
      }
    } finally {
      await mngContext.close();
    }
  });

  test.afterAll(async ({ browser }) => {
    if (!state.memberChiefChanged) {
      return;
    }
    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      await loginAs(page, 'manager');
      await page.goto('./');
      await postFormInSession(page, `./mng_edit_exc.php?id=${state.memberUser.user_id}`, {
        mng: state.memberOriginalChiefId,
      });
    } finally {
      await context.close();
    }
  });

  test('race with transport 4 shows car link', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto('./index.php?id=200&subid=2');
    const link = page.locator(`a[title="Auta"][href*="race_cars.php?id_zav=${state.race.id}"]`);
    await expect(link.first()).toBeVisible();
  });

  test('race edit form has transport 4 selected', async ({ page }) => {
    await loginAs(page, 'registrar');
    await page.goto(`./race_edit.php?id=${state.race.id}`);
    await expect(page.locator('input[name="transport"][value="4"]')).toBeChecked();
  });

  test('member adds car and enrols self, other member, external', async ({ page }) => {
    state.driver1 = `PW Řidič ${state.run.runId}`;
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.race.id));
    await addCar(page, { driverName: state.driver1, seats: 4, note: 'odjezd 7:00' });

    const row = carRow(page, state.driver1);
    await expect(row).toHaveCount(1);
    state.car1Id = await row.getAttribute('data-car-id');

    await row.locator('form.enrol-self button[type="submit"]').click();
    await page.waitForLoadState();
    await carRow(page, state.driver1).locator('form.enrol-member select[name="id_user"]')
      .selectOption(String(state.otherUser.user_id));
    await carRow(page, state.driver1).locator('form.enrol-member button[type="submit"]').click();
    await page.waitForLoadState();
    await carRow(page, state.driver1).locator('form.enrol-ext input[name="name"]').fill('PW Host');
    await carRow(page, state.driver1).locator('form.enrol-ext button[type="submit"]').click();
    await page.waitForLoadState();

    const finalRow = carRow(page, state.driver1);
    await expect(finalRow.locator('td.car-driver')).toContainText(state.driver1);
    await expect(finalRow.locator('td.car-occupancy')).toHaveText('3/4');
    await expect(finalRow.locator('td.car-note')).toContainText('odjezd 7:00');
    const people = finalRow.locator('ul.car-people');
    await expect(people).toContainText(state.memberUser.surname);
    await expect(people).toContainText(state.otherUser.surname);
    await expect(people).toContainText('PW Host');
  });

  test('member cannot be in two cars', async ({ page }) => {
    state.driver2 = `PW Řidič2 ${state.run.runId}`;
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.race.id));
    await addCar(page, { driverName: state.driver2, seats: 2 });
    const row = carRow(page, state.driver2);
    state.car2Id = await row.getAttribute('data-car-id');

    await row.locator('form.enrol-self button[type="submit"]').click();
    await page.waitForLoadState();

    await expect(page.locator('#cars-msg')).toHaveAttribute('data-msg', 'err_dup');
    await expect(carRow(page, state.driver2).locator('td.car-occupancy')).toHaveText('0/2');
    await expect(carRow(page, state.driver1).locator('td.car-occupancy')).toHaveText('3/4');
  });

  test('full car rejects enrol via direct POST', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.race.id));
    for (const name of ['PW Ext A', 'PW Ext B', 'PW Ext C']) {
      await postFormInSession(page, './race_cars_exc.php', {
        action: 'enrol',
        id_zav: String(state.race.id),
        id_car: state.car2Id,
        who: 'ext',
        name,
      });
    }
    await page.goto(carsUrl(state.race.id));
    const row = carRow(page, state.driver2);
    await expect(row.locator('td.car-occupancy')).toHaveText('2/2');
    await expect(row.locator('ul.car-people li')).toHaveCount(2);
    await expect(row.locator('ul.car-people')).not.toContainText('PW Ext C');
  });

  test('external name is escaped', async ({ page }) => {
    state.driver3 = `PW Řidič3 ${state.run.runId}`;
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.race.id));
    await addCar(page, { driverName: state.driver3, seats: 3 });
    const row = carRow(page, state.driver3);
    await row.locator('form.enrol-ext input[name="name"]').fill('<script>x</script>');
    await row.locator('form.enrol-ext button[type="submit"]').click();
    await page.waitForLoadState();

    const response = await page.goto(carsUrl(state.race.id));
    const html = await response.text();
    expect(html).toContain('&lt;script&gt;x&lt;/script&gt;');
    expect(html).not.toContain('<script>x</script>');
  });

  test('closed registration is read-only for member', async ({ page, browser }) => {
    const driver = `PW Closed ${state.run.runId}`;
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.closedRace.id));
    await expect(page.locator('form#add-car')).toHaveCount(0);
    await postFormInSession(page, './race_cars_exc.php', {
      action: 'add_car',
      id_zav: String(state.closedRace.id),
      id_driver: '0',
      driver_name: driver,
      seats: '3',
    });
    await page.goto(carsUrl(state.closedRace.id));
    await expect(carRow(page, driver)).toHaveCount(0);

    const regContext = await browser.newContext();
    const regPage = await regContext.newPage();
    try {
      await loginAs(regPage, 'registrar');
      await regPage.goto(carsUrl(state.closedRace.id));
      await expect(regPage.locator('form#add-car')).toHaveCount(1);
      await postFormInSession(regPage, './race_cars_exc.php', {
        action: 'add_car',
        id_zav: String(state.closedRace.id),
        id_driver: '0',
        driver_name: driver,
        seats: '3',
      });
      await regPage.goto(carsUrl(state.closedRace.id));
      await expect(carRow(regPage, driver)).toHaveCount(1);
    } finally {
      await regContext.close();
    }
  });

  test('small manager can remove own group member only', async ({ page }) => {
    await loginAs(page, 'smallManager');
    await page.goto(carsUrl(state.race.id));
    const people = carRow(page, state.driver1).locator('ul.car-people li');
    const own = people.filter({ hasText: state.memberUser.surname }).filter({ hasText: state.memberUser.name });
    const other = people.filter({ hasText: state.otherUser.surname }).filter({ hasText: state.otherUser.name });
    await expect(own.locator('form.unenrol')).toHaveCount(1);
    await expect(other.locator('form.unenrol')).toHaveCount(0);

    const otherPersonId = await other.getAttribute('data-person-id');
    await postFormInSession(page, './race_cars_exc.php', {
      action: 'unenrol',
      id_zav: String(state.race.id),
      id_person: otherPersonId,
    });
    await page.goto(carsUrl(state.race.id));
    await expect(other).toHaveCount(1);

    await own.locator('form.unenrol button[type="submit"]').click();
    await page.waitForLoadState();
    await expect(page.locator('#cars-msg')).toHaveAttribute('data-msg', 'ok_unenrol');
    await expect(own).toHaveCount(0);
    await expect(other).toHaveCount(1);
    await expect(carRow(page, state.driver1).locator('td.car-occupancy')).toHaveText('2/4');
  });

  test('only leader/registrar/finance/admin can set km', async ({ page, browser }) => {
    await loginAs(page, 'manager');
    await page.goto(carsUrl(state.race.id));
    await expect(page.locator('form#set-km')).toHaveCount(0);
    await postFormInSession(page, './race_cars_exc.php', {
      action: 'set_km',
      id_zav: String(state.race.id),
      km: '77',
    });
    await page.goto(carsUrl(state.race.id));
    await expect(page.locator('#cars-km')).toHaveText('–');

    const regContext = await browser.newContext();
    const regPage = await regContext.newPage();
    try {
      await loginAs(regPage, 'registrar');
      await regPage.goto(carsUrl(state.race.id));
      await expect(regPage.locator('form#set-km input[name="km"]')).toHaveValue('');
      await postFormInSession(regPage, './race_cars_exc.php', {
        action: 'set_km',
        id_zav: String(state.race.id),
        km: '55',
      });
      await regPage.goto(carsUrl(state.race.id));
      await expect(regPage.locator('form#set-km input[name="km"]')).toHaveValue('55');
    } finally {
      await regContext.close();
    }

    await page.goto(carsUrl(state.race.id));
    await expect(page.locator('#cars-km')).toHaveText('55');
  });

  test('set_km rejects non-integer and out-of-range values', async ({ page }) => {
    await loginAs(page, 'registrar');
    for (const km of ['12.5', '1e12', '-3', '10001', '0x10']) {
      await postFormInSession(page, './race_cars_exc.php', {
        action: 'set_km',
        id_zav: String(state.race.id),
        km,
      });
      await page.goto(carsUrl(state.race.id));
      await expect(page.locator('form#set-km input[name="km"]')).toHaveValue('55');
    }
  });
});

// Task 6: race finance prefill of the transport column from cars.
// The global km rate is also changed by fin-settings.spec.js; that spec runs as a dependency project
// (see playwright.config.js), so it never overlaps with this file.
const finState = {};

async function payruleIds(page) {
  await page.goto('./index.php?id=800&subid=5');
  const hrefs = await page.locator('a[href*="fin_payrule_del_exc.php?id="]')
    .evaluateAll((links) => links.map((link) => link.getAttribute('href') || ''));
  return new Set(hrefs.map((href) => href.match(/id=(\d+)/)?.[1]).filter(Boolean));
}

async function readKmRate(page) {
  await page.goto('./index.php?id=800&subid=8');
  return page.locator('#fin_km_rate').inputValue();
}

async function readRaceEntries(page, raceId) {
  await page.goto('./');
  return page.evaluate(async (id) => {
    const res = await fetch(`./api_race_entry.php?id_race=${id}`, { credentials: 'same-origin' });
    return res.json();
  }, raceId);
}

test.describe.serial('Race cars finance prefill', () => {
  const financeUrl = () => `./race_finance_view.php?race_id=${finState.race.id}`;
  const carButton = (page) => page.locator('button[title="Předvyplnit dopravu z aut"]');
  const fmt = (value) => (value >= 0 ? `+${value}` : String(value));

  async function clickCarPrefill(page, { reload = true } = {}) {
    if (reload) {
      await page.goto(financeUrl());
    }
    await Promise.all([
      page.waitForURL(/carfill=1/),
      carButton(page).click(),
    ]);
    await page.waitForLoadState();
  }

  // N = 4 people (driver member, manager + his external, smallManager), 1 car, km 100.
  function expectedAmounts(rate) {
    const share = (100 * rate) / 4;
    return {
      member: Math.round(100 * rate - share),
      manager: Math.round(-2 * share),
      small: Math.round(-share),
    };
  }

  async function expectCarAmounts(page, rate) {
    const exp = expectedAmounts(rate);
    for (const [key, name] of [['member', finState.memberName], ['manager', finState.managerName], ['small', finState.smallName]]) {
      const row = financeRow(page, name);
      await expect(row.transport).toHaveText(`✔${fmt(exp[key])}`);
      await expect(row.amount).toHaveValue(String(exp[key]));
    }
  }

  test.beforeAll(async ({ browser }) => {
    const run = createWorkflowRun('race-cars-finance');
    finState.run = run;
    finState.memberUser = await getCurrentUser(browser, TEST_USERS.member);
    finState.managerUser = await getCurrentUser(browser, TEST_USERS.manager);
    finState.smallUser = await getCurrentUser(browser, TEST_USERS.smallManager);
    const sortName = (u) => `${u.surname} ${u.name}`;
    finState.memberName = sortName(finState.memberUser);
    finState.managerName = sortName(finState.managerUser);
    finState.smallName = sortName(finState.smallUser);

    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      await loginAs(page, 'registrar');
      finState.race = await createRace(page, {
        name: `PW cars fin ${run.runId}`,
        date: formatCzDate(addUtcDays(new Date(), 14)),
        categories: 'H21;D21',
        transport: '4',
        eventType: 'T',
        entryDate1: formatCzDate(addUtcDays(new Date(), 3)),
      });
    } finally {
      await context.close();
    }
    const raceId = String(finState.race.id);

    // member: registers, drives own car
    const mContext = await browser.newContext();
    const mPage = await mContext.newPage();
    try {
      await loginAs(mPage, 'member');
      await mPage.goto(`./us_race_regon.php?id_zav=${raceId}&id_us=${finState.memberUser.user_id}`);
      await submitMemberRaceRegistration(mPage, {
        id_us: String(finState.memberUser.user_id), id_zav: raceId, novy: '1', kat: 'D21',
      });
      await mPage.goto(`./race_cars.php?id_zav=${raceId}`);
      await postFormInSession(mPage, './race_cars_exc.php', {
        action: 'add_car', id_zav: raceId, id_driver: 'self', seats: '4',
      });
      await mPage.goto(`./race_cars.php?id_zav=${raceId}`);
      finState.carId = await mPage.locator('tr.car').first().getAttribute('data-car-id');
    } finally {
      await mContext.close();
    }

    // manager: registers, enrols self + one external
    const gContext = await browser.newContext();
    const gPage = await gContext.newPage();
    try {
      await loginAs(gPage, 'manager');
      await gPage.goto(`./us_race_regon.php?id_zav=${raceId}&id_us=${finState.managerUser.user_id}`);
      await submitMemberRaceRegistration(gPage, {
        id_us: String(finState.managerUser.user_id), id_zav: raceId, novy: '1', kat: 'H21',
      });
      await gPage.goto(`./race_cars.php?id_zav=${raceId}`);
      for (const fields of [{ who: 'self' }, { who: 'ext', name: 'PW Fin Host' }]) {
        await postFormInSession(gPage, './race_cars_exc.php', {
          action: 'enrol', id_zav: raceId, id_car: finState.carId, ...fields,
        });
      }
    } finally {
      await gContext.close();
    }

    // small manager: NOT registered, only in the car
    const sContext = await browser.newContext();
    const sPage = await sContext.newPage();
    try {
      await loginAs(sPage, 'smallManager');
      await sPage.goto(`./race_cars.php?id_zav=${raceId}`);
      await postFormInSession(sPage, './race_cars_exc.php', {
        action: 'enrol', id_zav: raceId, id_car: finState.carId, who: 'self',
      });
    } finally {
      await sContext.close();
    }

    const aContext = await browser.newContext();
    const aPage = await aContext.newPage();
    try {
      await loginAs(aPage, 'accountant');
      await aPage.goto(`./race_cars.php?id_zav=${raceId}`);
      await postFormInSession(aPage, './race_cars_exc.php', { action: 'set_km', id_zav: raceId, km: '100' });
      finState.originalRate = await readKmRate(aPage);
    } finally {
      await aContext.close();
    }
  });

  test.afterAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      await loginAs(page, 'accountant');
      await page.goto('./');
      if (finState.managerFinTypeChanged) {
        await setMemberFinanceType(page, finState.managerUser.user_id, finState.managerOriginalFinType);
      }
      for (const id of finState.createdRuleIds || []) {
        await page.goto(`./fin_payrule_del_exc.php?id=${id}`);
      }
      if (finState.originalRate !== undefined && (await readKmRate(page)) !== finState.originalRate) {
        await postFormInSession(page, './fin_settings_exc.php', { fin_km_rate: finState.originalRate });
      }
    } finally {
      await context.close();
    }
  });

  test('prefill fills car amounts', async ({ page }) => {
    await loginAs(page, 'accountant');
    await page.goto(financeUrl());
    await expect(carButton(page)).toBeVisible();
    // before prefill smallManager is not among registered rows
    await expect(financeRow(page, finState.smallName).transport).toHaveCount(0);

    // GET must not trigger the prefill (no zavxus rows created)
    await page.goto(`./race_finance_view.php?payment=cars&race_id=${finState.race.id}`);
    expect(page.url()).not.toContain('carfill=1');
    await expect(financeRow(page, finState.smallName).transport).toHaveCount(0);

    // km set but rate not snapshotted yet: no car amounts may be offered to the wizard
    for (const name of [finState.memberName, finState.managerName]) {
      await expect(financeRow(page, name).row).toBeVisible();
      await expect(financeRow(page, name).row).not.toHaveAttribute('data-car-transport', /.*/);
    }

    await clickCarPrefill(page);
    const filledUrl = page.url();

    // rate snapshot stored on the race at first prefill
    await page.goto(`./race_cars.php?id_zav=${finState.race.id}`);
    const rateText = await page.locator('p', { hasText: 'Sazba:' }).first().textContent();
    finState.snapshotRate = Number(rateText.match(/Sazba:\s*(\d+)/)[1]);
    expect(finState.snapshotRate).toBe(Number(finState.originalRate));

    await page.goto(filledUrl);
    await expectCarAmounts(page, finState.snapshotRate);
    for (const name of [finState.memberName, finState.managerName]) {
      await expect(financeRow(page, name).row).toHaveAttribute('data-car-transport', /\d+/);
    }
    await expect(financeRow(page, finState.smallName).row.locator('td').last()).toContainText('F');

    // nothing written to finance until "Změnit platby"
    await page.goto(financeUrl());
    for (const name of [finState.memberName, finState.managerName, finState.smallName]) {
      const row = financeRow(page, name);
      await expect(row.amount).toHaveValue('');
      await expect(row.transport).toHaveText('✔');
    }
  });

  test('prefill is idempotent', async ({ page }) => {
    await loginAs(page, 'accountant');
    await clickCarPrefill(page);
    await expectCarAmounts(page, finState.snapshotRate);

    const entries = await readRaceEntries(page, finState.race.id);
    for (const user of [finState.memberUser, finState.managerUser, finState.smallUser]) {
      const rows = entries.filter((entry) => Number(entry.id_user) === user.user_id && entry.id !== null);
      expect(rows).toHaveLength(1);
    }
    const small = entries.find((entry) => Number(entry.id_user) === finState.smallUser.user_id);
    expect(Number(small.add_by_fin)).toBe(1);
  });

  test('payrule does not cut driver credit', async ({ page }) => {
    await loginAs(page, 'accountant');
    const before = await payruleIds(page);
    await createPaymentRule(page, {
      sport: 'ob', eventType: 'T', financeType: '5', paymentType: 'C', amount: '50', chargedItems: ['2'],
    });
    const after = await payruleIds(page);
    finState.createdRuleIds = [...after].filter((id) => !before.has(id));
    expect(finState.createdRuleIds.length).toBe(1);

    await page.goto(`./user_finance_type.php?user_id=${finState.managerUser.user_id}`);
    const checked = page.locator('input[name="type"]:checked');
    finState.managerOriginalFinType = (await checked.count()) ? await checked.getAttribute('value') : '0';
    await setMemberFinanceType(page, finState.managerUser.user_id, 5);
    finState.managerFinTypeChanged = true;

    // 🚗 then 🪄 on the same page
    const exp = expectedAmounts(finState.snapshotRate);
    await clickCarPrefill(page);
    await expect(financeRow(page, finState.managerName).transport).toHaveText(`✔${fmt(exp.manager)}`);
    await runRaceFinanceWizard(page);
    const subsidised = Math.floor(exp.manager * 50 / 100);
    const member = financeRow(page, finState.memberName);
    const manager = financeRow(page, finState.managerName);
    const small = financeRow(page, finState.smallName);
    await expect(member.transport).toHaveText(`✔${fmt(exp.member)}`);
    await expect(member.amount).toHaveValue(String(exp.member));
    await expect(manager.transport).toHaveText(`✔${fmt(subsidised)}`);
    await expect(manager.amount).toHaveValue(String(subsidised));
    await expect(manager.note).toHaveValue(`${fmt(subsidised)} doprava`);
    // no rule for smallManager's finance type → pays full car amount
    await expect(small.transport).toHaveText(`✔${fmt(exp.small)}`);
    await expect(small.amount).toHaveValue(String(exp.small));
  });

  test('rate change does not change snapshotted race', async ({ page }) => {
    await loginAs(page, 'accountant');
    await page.goto('./');
    const otherRate = finState.snapshotRate === 5 ? '6' : '5';
    await postFormInSession(page, './fin_settings_exc.php', { fin_km_rate: otherRate });
    try {
      expect(await readKmRate(page)).toBe(otherRate);
      await clickCarPrefill(page);
      await expectCarAmounts(page, finState.snapshotRate);
    } finally {
      await postFormInSession(page, './fin_settings_exc.php', { fin_km_rate: finState.originalRate });
    }
  });

  test('prefill after saved payments does not double the amount', async ({ page }) => {
    const exp = expectedAmounts(finState.snapshotRate);
    await loginAs(page, 'accountant');
    await setMemberFinanceType(page, finState.managerUser.user_id, finState.managerOriginalFinType);
    finState.managerFinTypeChanged = false;
    await clickCarPrefill(page);
    // save only manager + smallManager (member's balance is checked by financial-flow.spec.js)
    await financeRow(page, finState.memberName).amount.fill('');
    const saved = [finState.managerUser, finState.smallUser];
    try {
      await Promise.all([
        page.waitForURL(/status=ok/),
        page.locator('input[type="submit"][value="Změnit platby"]').click(),
      ]);
      await expect(financeRow(page, finState.managerName).amount).toHaveValue(String(exp.manager));
      await expect(financeRow(page, finState.managerName).note).toHaveValue(`${fmt(exp.manager)} doprava`);

      await clickCarPrefill(page, { reload: false });
      for (const [key, name] of [['manager', finState.managerName], ['small', finState.smallName]]) {
        const row = financeRow(page, name);
        await expect(row.transport).toHaveText(`✔${fmt(exp[key])}`);
        await expect(row.amount).toHaveValue(String(exp[key]));
        await expect(row.note).toHaveValue(`${fmt(exp[key])} doprava`);
      }
    } finally {
      for (const user of saved) {
        await page.goto(`./user_finance_view.php?user_id=${user.user_id}`);
        const link = page.locator('tr', { hasText: finState.race.name }).locator('a', { hasText: 'Storno' });
        const href = await link.first().getAttribute('href').catch(() => null);
        const trnId = href?.match(/trn_id=(\d+)/)?.[1];
        if (trnId) {
          await postFormInSession(page, `./user_finance_view.php?payment=storno&trn_id=${trnId}&user_id=${user.user_id}`, {
            storno_note: 'pw cleanup',
          });
        }
      }
    }
  });
});

// Deleting a race removes its cars and stornos its payments.
const delState = {};

test.describe.serial('Race delete cleanup', () => {
  const financeUrl = () => `./user_finance_view.php?user_id=${delState.managerUser.user_id}`;

  test.beforeAll(async ({ browser }) => {
    const run = createWorkflowRun('race-delete');
    delState.run = run;
    delState.managerUser = await getCurrentUser(browser, TEST_USERS.manager);
    delState.memberUser = await getCurrentUser(browser, TEST_USERS.member);

    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      await loginAs(page, 'registrar');
      delState.race = await createRace(page, {
        name: `PW del ${run.runId}`,
        date: formatCzDate(addUtcDays(new Date(), 14)),
        categories: 'H21;D21',
        transport: '4',
        entryDate1: formatCzDate(addUtcDays(new Date(), 3)),
      });
      const raceId = String(delState.race.id);
      delState.driver = `PW Del Řidič ${run.runId}`;
      await page.goto(`./race_cars.php?id_zav=${raceId}`);
      await addCar(page, { driverName: delState.driver, seats: 4 });
      const row = carRow(page, delState.driver);
      await expect(row).toHaveCount(1);
      await row.locator('form.enrol-ext input[name="name"]').fill('PW Del Host');
      await row.locator('form.enrol-ext button[type="submit"]').click();
      await page.waitForLoadState();
      await expect(carRow(page, delState.driver).locator('td.car-occupancy')).toHaveText('1/4');
    } finally {
      await context.close();
    }

    const accContext = await browser.newContext();
    const accPage = await accContext.newPage();
    try {
      await loginAs(accPage, 'accountant');
      delState.balanceBefore = await getFinalMemberBalance(accPage, financeUrl());
      await submitMemberFinanceEntry(accPage, delState.managerUser.user_id, 'out', {
        amount: '123',
        note: `PW del payment ${run.runId}`,
        raceId: String(delState.race.id),
      });
      delState.balanceWithPayment = await getFinalMemberBalance(accPage, financeUrl());
    } finally {
      await accContext.close();
    }
  });

  test('payment lowers the balance before deletion', async ({ page }) => {
    await loginAs(page, 'accountant');
    expect(delState.balanceWithPayment).not.toBe(delState.balanceBefore);
    await page.goto(financeUrl());
    await expect(page.locator('body')).toContainText(`PW del payment ${delState.run.runId}`);
  });

  test('non-registrar cannot delete the race', async ({ page, browser }) => {
    await loginAs(page, 'member');
    await page.goto(`./race_del_exc.php?id=${delState.race.id}`);
    await page.goto(`./race_cars.php?id_zav=${delState.race.id}`);
    await expect(carRow(page, delState.driver)).toHaveCount(1);

    const regContext = await browser.newContext();
    const regPage = await regContext.newPage();
    const accContext = await browser.newContext();
    const accPage = await accContext.newPage();
    try {
      await loginAs(regPage, 'registrar');
      await regPage.goto(`./race_edit.php?id=${delState.race.id}`);
      expect(await regPage.content()).toContain(delState.race.name);
      await loginAs(accPage, 'accountant');
      expect(await getFinalMemberBalance(accPage, financeUrl())).toBe(delState.balanceWithPayment);
      await expect(accPage.locator('body')).toContainText(`PW del payment ${delState.run.runId}`);
    } finally {
      await regContext.close();
      await accContext.close();
    }
  });

  test('registrar deletes race: cars gone, payments stornoed', async ({ page, browser }) => {
    await loginAs(page, 'registrar');
    await page.goto(`./race_del_exc.php?id=${delState.race.id}`);

    await page.goto(`./race_cars.php?id_zav=${delState.race.id}`);
    await expect(carRow(page, delState.driver)).toHaveCount(0);
    await expect(page.locator('body')).not.toContainText('PW Del Host');
    await page.goto(`./race_edit.php?id=${delState.race.id}`);
    expect(await page.content()).not.toContain(delState.race.name);

    const accContext = await browser.newContext();
    const accPage = await accContext.newPage();
    try {
      await loginAs(accPage, 'accountant');
      expect(await getFinalMemberBalance(accPage, financeUrl())).toBe(delState.balanceBefore);
      // stornoed rows are hidden from the member's finance view
      await expect(accPage.locator('body')).not.toContainText(`PW del payment ${delState.run.runId}`);
    } finally {
      await accContext.close();
    }
  });
});
