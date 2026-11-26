const { test, expect } = require('@playwright/test');
const { TEST_USERS } = require('../constants/users');
const { getCurrentUser } = require('../helpers/api');
const { loginAs, postFormInSession } = require('../helpers/browser');
const { createRace, setMemberSmallManager } = require('../helpers/app-actions');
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
});
