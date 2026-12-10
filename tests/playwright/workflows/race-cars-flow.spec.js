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

// Car forms live in collapsed <details>; open them all so tests can fill the forms.
const openDetails = () => document.addEventListener('DOMContentLoaded', () => {
  document.querySelectorAll('details').forEach((d) => { d.open = true; });
});

async function openContext(browser) {
  const context = await browser.newContext();
  await context.addInitScript(openDetails);
  return context;
}

// The describe blocks below share the global km rate (fin_km_rate): "Race cars finance prefill"
// changes it temporarily, while "Race cars flow" compares a race's stored rate with it. Run the
// blocks one after another in one worker (not fully parallel) so they never overlap.
test.describe.configure({ mode: 'default' });

test.beforeEach(async ({ context }) => {
  await context.addInitScript(openDetails);
});

async function readMemberChiefId(page, userId) {
  await page.goto(`./mng_edit.php?id=${userId}`);
  return page.locator('select[name="mng"]').inputValue();
}

const carsUrl = (raceId) => `./race_cars.php?id_zav=${raceId}`;
const carRow = (page, driverName) => page.locator('div.car', { hasText: driverName });

async function addCar(page, { driverName, seats, note = '', departPlace = '', departTime = '' }) {
  const form = page.locator('form#add-car');
  await form.locator('select[name="id_driver"]').selectOption('0');
  await form.locator('input[name="driver_name"]').fill(driverName);
  await form.locator('input[name="seats"]').fill(String(seats));
  await form.locator('input[name="note"]').fill(note);
  await form.locator('input[name="depart_place"]').fill(departPlace);
  await form.locator('input[name="depart_time"]').fill(departTime);
  await form.locator('button[type="submit"]').click();
  await page.waitForLoadState();
}

async function readKmRate(page) {
  await page.goto('./index.php?id=800&subid=8');
  return page.locator('#fin_km_rate').inputValue();
}

test.describe.serial('Race cars flow', () => {
  test.beforeAll(async ({ browser }) => {
    const context = await openContext(browser);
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

    const mngContext = await openContext(browser);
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
    const context = await openContext(browser);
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
    await expect(finalRow.locator('.car-driver')).toContainText(state.driver1);
    await expect(finalRow.locator('.car-occupancy')).toHaveText('3/4');
    await expect(finalRow.locator('.car-note')).toContainText('odjezd 7:00');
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
    await expect(row.locator('form.enrol-self')).toHaveCount(0);

    const res = await postFormInSession(page, './race_cars_exc.php', {
      action: 'enrol', id_zav: String(state.race.id), id_car: state.car2Id, who: 'self',
    });
    expect(res.url).toContain('msg=err_dup');
    await page.goto(carsUrl(state.race.id));
    await expect(carRow(page, state.driver2).locator('.car-occupancy')).toHaveText('0/2');
    await expect(carRow(page, state.driver1).locator('.car-occupancy')).toHaveText('3/4');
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
    await expect(row.locator('.car-occupancy')).toHaveText('2/2');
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

  test('driver sets departure place and time, edits it, invalid time is rejected', async ({ page }) => {
    state.driver4 = `PW Řidič4 ${state.run.runId}`;
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.race.id));
    const raceDate = await page.locator('form#add-car input[name="depart_date"]').inputValue();
    expect(raceDate).toMatch(/^\d{4}-\d{2}-\d{2}$/);
    await addCar(page, { driverName: state.driver4, seats: 3, departPlace: 'Brno Tesco', departTime: '06:30' });

    const row = carRow(page, state.driver4);
    state.car4Id = await row.getAttribute('data-car-id');
    const [y, m, d] = raceDate.split('-').map(Number);
    await expect(row.locator('.car-depart')).toContainText(`${d}.${m}. 6:30, Brno Tesco`);

    const edit = row.locator('form.edit-car');
    await expect(edit.locator('input[name="depart_place"]')).toHaveValue('Brno Tesco');
    await expect(edit.locator('input[name="depart_time"]')).toHaveValue('06:30');
    await edit.locator('input[name="depart_place"]').fill('Brno Lesná');
    await edit.locator('input[name="depart_time"]').fill('18:00');
    await edit.locator('button[type="submit"]').click();
    await page.waitForLoadState();
    await expect(page.locator('#cars-msg')).toHaveAttribute('data-msg', 'ok_edit_car');
    await expect(carRow(page, state.driver4).locator('.car-depart')).toContainText('18:00, Brno Lesná');

    await postFormInSession(page, './race_cars_exc.php', {
      action: 'edit_car', id_zav: String(state.race.id), id_car: state.car4Id, seats: '3',
      depart_place: 'X', depart_date: raceDate, depart_time: '25:99',
    });
    await page.goto(carsUrl(state.race.id));
    await expect(carRow(page, state.driver4).locator('.car-depart')).toContainText('18:00, Brno Lesná');
  });

  test('enrol note is shown; only allowed people change it', async ({ page, browser }) => {
    await loginAs(page, 'member');
    await page.goto(carsUrl(state.race.id));
    const row = carRow(page, state.driver4);
    await row.locator('form.enrol-ext input[name="name"]').fill('PW Pozdě');
    await row.locator('form.enrol-ext input[name="note"]').fill('potřebuji jet o 5 minut později');
    await row.locator('form.enrol-ext button[type="submit"]').click();
    await page.waitForLoadState();
    const person = carRow(page, state.driver4).locator('ul.car-people li', { hasText: 'PW Pozdě' });
    await expect(person.locator('.person-note')).toHaveText('potřebuji jet o 5 minut později');
    const personId = await person.getAttribute('data-person-id');

    const smContext = await openContext(browser);
    const smPage = await smContext.newPage();
    try {
      await loginAs(smPage, 'smallManager');
      await smPage.goto(carsUrl(state.race.id));
      const smPerson = carRow(smPage, state.driver4).locator('ul.car-people li', { hasText: 'PW Pozdě' });
      await expect(smPerson.locator('form.set-person-note')).toHaveCount(0);
      await postFormInSession(smPage, './race_cars_exc.php', {
        action: 'set_person_note', id_zav: String(state.race.id), id_person: personId, note: 'hack',
      });
      await smPage.goto(carsUrl(state.race.id));
      await expect(smPerson.locator('.person-note')).toHaveText('potřebuji jet o 5 minut později');
    } finally {
      await smContext.close();
    }

    await page.goto(carsUrl(state.race.id));
    const form = person.locator('form.set-person-note');
    await form.locator('input[name="note"]').fill('o 10 minut později');
    await form.locator('button[type="submit"]').click();
    await page.waitForLoadState();
    await expect(page.locator('#cars-msg')).toHaveAttribute('data-msg', 'ok_person_note');
    await expect(person.locator('.person-note')).toHaveText('o 10 minut později');
  });

  test('cars page is a collapsed card layout usable on a phone', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 800 } });
    const phone = await context.newPage();
    try {
      await loginAs(phone, 'registrar');
      await phone.goto(carsUrl(state.race.id));
      await expect(phone.locator('meta[name="viewport"]')).toHaveCount(1);
      const row = carRow(phone, state.driver4);
      await expect(row.locator('form.enrol-self button[type="submit"]')).toBeVisible();
      await expect(row.locator('form.enrol-ext')).toBeHidden();
      await expect(phone.locator('form#add-car')).toBeHidden();
      const scrollWidth = await phone.evaluate(() => document.documentElement.scrollWidth);
      expect(scrollWidth).toBeLessThanOrEqual(390);

      await phone.locator('details.add-car > summary').click();
      await expect(phone.locator('form#add-car input[name="depart_place"]')).toBeVisible();
    } finally {
      await context.close();
    }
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

    const regContext = await openContext(browser);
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
    await expect(carRow(page, state.driver1).locator('.car-occupancy')).toHaveText('2/4');
  });

  test('car km: creator of external-driver car and registrar can set it, others cannot', async ({ page, browser }) => {
    const kmForm = (p) => carRow(p, state.driver1).locator('form.set-car-km');
    const kmCell = (p) => carRow(p, state.driver1).locator('.car-km');

    await loginAs(page, 'manager');
    await page.goto(carsUrl(state.race.id));
    await expect(kmForm(page)).toHaveCount(0);
    await postFormInSession(page, './race_cars_exc.php', {
      action: 'set_car_km', id_zav: String(state.race.id), id_car: state.car1Id, km: '77',
    });
    await page.goto(carsUrl(state.race.id));
    await expect(kmCell(page)).toContainText('nezadány');
    await expect(page.locator('#cars-missing-km')).toBeVisible();

    const mContext = await openContext(browser);
    const mPage = await mContext.newPage();
    try {
      await loginAs(mPage, 'member');
      await mPage.goto(carsUrl(state.race.id));
      await kmForm(mPage).locator('input[name="km"]').fill('120');
      await kmForm(mPage).locator('button[type="submit"]').click();
      await mPage.waitForLoadState();
      await expect(mPage.locator('#cars-msg')).toHaveAttribute('data-msg', 'ok_km');
      await expect(kmForm(mPage).locator('input[name="km"]')).toHaveValue('120');
    } finally {
      await mContext.close();
    }

    const regContext = await openContext(browser);
    const regPage = await regContext.newPage();
    try {
      await loginAs(regPage, 'registrar');
      await postFormInSession(regPage, './race_cars_exc.php', {
        action: 'set_car_km', id_zav: String(state.race.id), id_car: state.car1Id, km: '55',
      });
      await regPage.goto(carsUrl(state.race.id));
      await expect(kmForm(regPage).locator('input[name="km"]')).toHaveValue('55');
    } finally {
      await regContext.close();
    }

    await page.goto(carsUrl(state.race.id));
    await expect(kmCell(page)).toHaveText('55 km');
  });

  test('set_car_km rejects non-integer and out-of-range values', async ({ page }) => {
    await loginAs(page, 'registrar');
    for (const km of ['12.5', '1e12', '-3', '10001', '0x10']) {
      await postFormInSession(page, './race_cars_exc.php', {
        action: 'set_car_km', id_zav: String(state.race.id), id_car: state.car1Id, km,
      });
      await page.goto(carsUrl(state.race.id));
      await expect(carRow(page, state.driver1).locator('form.set-car-km input[name="km"]')).toHaveValue('55');
    }
  });

  test('new race stores the global rate; only finance/admin change it', async ({ browser }) => {
    const aContext = await openContext(browser);
    const aPage = await aContext.newPage();
    try {
      await loginAs(aPage, 'accountant');
      const globalRate = await readKmRate(aPage);
      await aPage.goto(carsUrl(state.race.id));
      const rateInput = aPage.locator('form#set-rate input[name="rate"]');
      await expect(rateInput).toHaveValue(globalRate);

      for (const role of ['member', 'registrar']) {
        const ctx = await openContext(browser);
        const p = await ctx.newPage();
        try {
          await loginAs(p, role);
          await p.goto(carsUrl(state.race.id));
          await expect(p.locator('form#set-rate')).toHaveCount(0);
          await postFormInSession(p, './race_cars_exc.php', { action: 'set_rate', id_zav: String(state.race.id), rate: '9' });
          await p.goto(carsUrl(state.race.id));
          await expect(p.locator('#cars-rate')).toHaveText(globalRate);
        } finally {
          await ctx.close();
        }
      }

      for (const bad of ['101', '-1', '2.5', 'abc']) {
        await postFormInSession(aPage, './race_cars_exc.php', { action: 'set_rate', id_zav: String(state.race.id), rate: bad });
      }
      await aPage.goto(carsUrl(state.race.id));
      await expect(rateInput).toHaveValue(globalRate);

      const newRate = globalRate === '9' ? '8' : '9';
      await rateInput.fill(newRate);
      await aPage.locator('form#set-rate button[type="submit"]').click();
      await aPage.waitForLoadState();
      await expect(aPage.locator('#cars-msg')).toHaveAttribute('data-msg', 'ok_rate');
      await expect(rateInput).toHaveValue(newRate);
      expect(await readKmRate(aPage)).toBe(globalRate);
    } finally {
      await aContext.close();
    }
  });
});

// Car km after the event: member driver until the end of the 7th day after the event,
// then only finance, admin and the race leader.
const kmState = {};

test.describe.serial('Race cars km deadline', () => {
  const kmForm = (page) => page.locator('div.car').first().locator('form.set-car-km');

  test.beforeAll(async ({ browser }) => {
    const run = createWorkflowRun('race-cars-km');
    kmState.memberUser = await getCurrentUser(browser, TEST_USERS.member);
    kmState.managerUser = await getCurrentUser(browser, TEST_USERS.manager);
    const context = await openContext(browser);
    const page = await context.newPage();
    try {
      await loginAs(page, 'registrar');
      for (const [key, daysAgo] of [['recent', 3], ['old', 10]]) {
        const race = await createRace(page, {
          name: `PW cars km ${key} ${run.runId}`,
          date: formatCzDate(addUtcDays(new Date(), -daysAgo)),
          categories: 'H21;D21',
          transport: '4',
          entryDate1: formatCzDate(addUtcDays(new Date(), -daysAgo - 2)),
        });
        await postFormInSession(page, './race_cars_exc.php', {
          action: 'add_car', id_zav: String(race.id), id_driver: String(kmState.memberUser.user_id), seats: '3',
        });
        kmState[key] = race;
      }
      // manager leads the old race
      await page.goto(`./race_boss_exc.php?id=${kmState.old.id}&boss=${kmState.managerUser.user_id}`);
    } finally {
      await context.close();
    }
  });

  test('driver sets km after registration closed, within 7 days', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto(carsUrl(kmState.recent.id));
    await expect(page.locator('form#add-car')).toHaveCount(0);
    await kmForm(page).locator('input[name="km"]').fill('210');
    await kmForm(page).locator('button[type="submit"]').click();
    await page.waitForLoadState();
    await expect(page.locator('#cars-msg')).toHaveAttribute('data-msg', 'ok_km');
    await expect(kmForm(page).locator('input[name="km"]')).toHaveValue('210');
  });

  test('after 7 days driver and registrar cannot, finance and leader can', async ({ browser }) => {
    const raceId = String(kmState.old.id);
    for (const role of ['member', 'registrar']) {
      const ctx = await openContext(browser);
      const p = await ctx.newPage();
      try {
        await loginAs(p, role);
        await p.goto(carsUrl(raceId));
        await expect(kmForm(p)).toHaveCount(0);
        const carId = await p.locator('div.car').first().getAttribute('data-car-id');
        await postFormInSession(p, './race_cars_exc.php', { action: 'set_car_km', id_zav: raceId, id_car: carId, km: '99' });
        await p.goto(carsUrl(raceId));
        await expect(p.locator('div.car').first().locator('.car-km')).toContainText('nezadány');
      } finally {
        await ctx.close();
      }
    }
    for (const [role, km] of [['accountant', '150'], ['manager', '160']]) {
      const ctx = await openContext(browser);
      const p = await ctx.newPage();
      try {
        await loginAs(p, role);
        await p.goto(carsUrl(raceId));
        await kmForm(p).locator('input[name="km"]').fill(km);
        await kmForm(p).locator('button[type="submit"]').click();
        await p.waitForLoadState();
        await expect(kmForm(p).locator('input[name="km"]')).toHaveValue(km);
      } finally {
        await ctx.close();
      }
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
  // Training: everyone incl. the driver pays the share, the driver gets no credit.
  function expectedAmounts(rate) {
    const share = (100 * rate) / 4;
    return {
      member: Math.round(-share),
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

    const context = await openContext(browser);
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
    const mContext = await openContext(browser);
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
      finState.carId = await mPage.locator('div.car').first().getAttribute('data-car-id');
    } finally {
      await mContext.close();
    }

    // manager: registers, enrols self + one external
    const gContext = await openContext(browser);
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
    const sContext = await openContext(browser);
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

    const aContext = await openContext(browser);
    const aPage = await aContext.newPage();
    try {
      await loginAs(aPage, 'accountant');
      await aPage.goto(`./race_cars.php?id_zav=${raceId}`);
      await postFormInSession(aPage, './race_cars_exc.php', { action: 'set_car_km', id_zav: raceId, id_car: finState.carId, km: '100' });
      finState.originalRate = await readKmRate(aPage);
    } finally {
      await aContext.close();
    }
  });

  test.afterAll(async ({ browser }) => {
    const context = await openContext(browser);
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

    await clickCarPrefill(page);
    const filledUrl = page.url();

    // race rate was stored from the global rate when the race was created
    await page.goto(`./race_cars.php?id_zav=${finState.race.id}`);
    finState.snapshotRate = Number(await page.locator('form#set-rate input[name="rate"]').inputValue());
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

  test('payrule subsidises car payments', async ({ page }) => {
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

  test('global rate change does not change an existing race', async ({ page }) => {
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

  test('race rate change by finance changes the prefill', async ({ page }) => {
    await loginAs(page, 'accountant');
    const raceId = String(finState.race.id);
    const newRate = finState.snapshotRate + 2;
    await page.goto('./');
    await postFormInSession(page, './race_cars_exc.php', { action: 'set_rate', id_zav: raceId, rate: String(newRate) });
    try {
      await clickCarPrefill(page);
      await expectCarAmounts(page, newRate);
    } finally {
      await postFormInSession(page, './race_cars_exc.php', { action: 'set_rate', id_zav: raceId, rate: String(finState.snapshotRate) });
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

    const context = await openContext(browser);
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
      await expect(carRow(page, delState.driver).locator('.car-occupancy')).toHaveText('1/4');
    } finally {
      await context.close();
    }

    const accContext = await openContext(browser);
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

    const regContext = await openContext(browser);
    const regPage = await regContext.newPage();
    const accContext = await openContext(browser);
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

    const accContext = await openContext(browser);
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

// Camps (and other non race/training events): no car cost sharing, prefill gives 0.
test.describe.serial('Race cars camp prefill', () => {
  const campState = {};

  test.beforeAll(async ({ browser }) => {
    const run = createWorkflowRun('race-cars-camp');
    campState.memberUser = await getCurrentUser(browser, TEST_USERS.member);
    campState.memberName = `${campState.memberUser.surname} ${campState.memberUser.name}`;
    const context = await openContext(browser);
    const page = await context.newPage();
    try {
      await loginAs(page, 'registrar');
      campState.race = await createRace(page, {
        name: `PW cars camp ${run.runId}`,
        date: formatCzDate(addUtcDays(new Date(), 14)),
        categories: 'H21;D21',
        transport: '4',
        eventType: 'S',
        entryDate1: formatCzDate(addUtcDays(new Date(), 3)),
      });
      const raceId = String(campState.race.id);
      await postFormInSession(page, './race_cars_exc.php', {
        action: 'add_car', id_zav: raceId, id_driver: String(campState.memberUser.user_id), seats: '3',
      });
      await page.goto(carsUrl(raceId));
      const carId = await page.locator('div.car').first().getAttribute('data-car-id');
      await postFormInSession(page, './race_cars_exc.php', { action: 'set_car_km', id_zav: raceId, id_car: carId, km: '300' });
    } finally {
      await context.close();
    }
  });

  test('cars page says transport is not charged', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto(carsUrl(campState.race.id));
    await expect(page.locator('#cars-no-charge')).toBeVisible();
    await expect(page.locator('#cars-share')).toHaveCount(0);
  });

  test('prefill adds the driver with transport 0', async ({ page }) => {
    await loginAs(page, 'accountant');
    await page.goto(`./race_finance_view.php?race_id=${campState.race.id}`);
    await expect(page.locator('#cars-fin-no-charge')).toBeVisible();
    await Promise.all([
      page.waitForURL(/carfill=1/),
      page.locator('button[title="Předvyplnit dopravu z aut"]').click(),
    ]);
    await page.waitForLoadState();
    const row = financeRow(page, campState.memberName);
    await expect(row.row).toHaveAttribute('data-car-transport', '0');
    await expect(row.amount).not.toHaveValue(/-/);
  });
});
