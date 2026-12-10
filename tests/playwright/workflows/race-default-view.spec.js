// "Naše závody" default view on race lists, home page, RSS and the public race API (#78).
// Races are inserted straight into the DB so the spec does not depend on the sync.
// Other specs run in parallel and create races too, so only this spec's races are asserted.
const { test, expect } = require('@playwright/test');
const { loginAs } = require('../helpers/browser');
const { connectMembersDb } = require('../helpers/oris-sync');
const { createWorkflowRun } = require('../helpers/workflow-runtime');

// key -> [oris_level, oris_region, has ext_id]
const RACES = {
  ozJm: [4, 'JM', true],
  ozVy: [4, 'VY', true],
  ozVyEntry: [4, 'VY', true],
  zbC: [3, 'Č', true],
  zbM: [3, 'M', true],
  et: [16, 'P', true],
  ofJm: [14, 'JM', true],
  training: [null, null, false],
};
const SHOWN = ['ozJm', 'ozVyEntry', 'zbM', 'et', 'training'];
const HIDDEN = ['ozVy', 'zbC', 'ofJm'];
const ALL = [...SHOWN, ...HIDDEN];

// Test-only per-request switch understood by docker/config/autotest/_cfg.php.
const FEATURE_OFF_HEADER = 'X-Members-Autotest-Oris-Sync';

// In the no-oris / no-oris-key suites login() replaces the context's extra HTTP headers with the
// suite header, which drops the feature-off header from test.use(); set both again after login.
async function loginWithFeatureOff(page, user) {
  await loginAs(page, user);
  const suite = process.env.MEMBERS_E2E_SUITE;
  await page.context().setExtraHTTPHeaders({
    ...(suite ? { 'X-Members-Autotest-Suite': suite } : {}),
    [FEATURE_OFF_HEADER]: '0',
  });
}

const state = { ids: {}, names: {} };
let db;

async function expectRaces(page, keys, visible) {
  for (const key of keys) {
    const locator = page.getByText(state.names[key], { exact: true });
    if (visible) {
      await expect(locator.first(), `${key} should be listed`).toBeVisible();
    } else {
      await expect(locator, `${key} should not be listed`).toHaveCount(0);
    }
  }
}

async function apiRaceIds(request, path) {
  const response = await request.get(path);
  expect(response.ok()).toBeTruthy();
  const text = await response.text();
  // api_directory.php emits a PHP warning before the JSON for shared transport (pre-existing, not #78).
  const data = JSON.parse(text.slice(text.indexOf('{')));
  return new Set(Object.keys(data.Data || {}));
}

// One worker for the whole file: the races are seeded once and shared by every test.
test.describe.configure({ mode: 'default' });

test.beforeAll(async () => {
  db = await connectMembersDb();
  state.runId = createWorkflowRun('race-default-view').runId;
  const datum = Math.floor(Date.now() / 1000) + 20 * 86400;
  for (const [key, [level, region, hasExtId]] of Object.entries(RACES)) {
    const name = `DV ${key} ${state.runId}`;
    const extId = hasExtId ? `99${Math.floor(100000 + Math.random() * 899999)}` : null;
    const [res] = await db.execute(
      `INSERT INTO tst_zavod (ext_id, datum, datum2, nazev, misto, typ, typ0, vicedenni, zebricek, ranking, prihlasky, prihlasky1, etap, kategorie, poznamka, vedouci, poslano, modify_flag, oris_level, oris_region, visibility)
       VALUES (?, ?, 0, ?, 'Místo', 'ob', ?, 0, 0, '0', 1, ?, 1, '', '', 0, 0, 0, ?, ?, 0)`,
      [extId, datum, name, hasExtId ? 'Z' : 'T', datum - 86400, level, region],
    );
    state.ids[key] = res.insertId;
    state.names[key] = name;
  }
  const [users] = await db.execute('SELECT id FROM tst_users WHERE hidden = 0 ORDER BY id LIMIT 1');
  const [entry] = await db.execute(
    "INSERT INTO tst_zavxus (id_user, id_zavod, kat, termin) VALUES (?, ?, 'H21', 1)",
    [users[0].id, state.ids.ozVyEntry],
  );
  state.entryId = entry.insertId;
});

test.afterAll(async () => {
  if (db) {
    const ids = Object.values(state.ids);
    if (state.entryId) {
      await db.execute('DELETE FROM tst_zavxus WHERE id = ?', [state.entryId]);
    }
    if (ids.length) {
      await db.query(`DELETE FROM tst_zavod WHERE id IN (${ids.map(Number).join(',')})`);
    }
    await db.end();
  }
});

test.describe('Race default view', () => {
  test('member list shows Naše závody by default', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto('./index.php?id=200&subid=2');
    await expect(page.locator('select[name="fE"]')).toHaveValue('0');
    await expect(page.locator('select[name="fE"] option:checked')).toHaveText('Naše závody');
    await expectRaces(page, SHOWN, true);
    await expectRaces(page, HIDDEN, false);
  });

  test('Všechny závody shows everything', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto('./index.php?id=200&subid=2&fA=1&fC=0');
    await Promise.all([
      page.waitForURL(/fE=1/),
      page.locator('select[name="fE"]').selectOption('1'),
    ]);
    // switching the view keeps the other filters
    expect(page.url()).toMatch(/fA=1/);
    await expectRaces(page, ALL, true);

    // switching another filter keeps the view
    await Promise.all([
      page.waitForURL(/fA=0/),
      page.locator('select[name="fA"]').selectOption('0'),
    ]);
    expect(page.url()).toMatch(/fE=1/);
    await expect(page.locator('select[name="fE"]')).toHaveValue('1');
    await expectRaces(page, ALL, true);
  });

  for (const [role, path] of [
    ['registrar', './index.php?id=400&subid=1'],
    ['manager', './index.php?id=500&subid=2'],
    ['smallManager', './index.php?id=600&subid=2'],
  ]) {
    test(`${role} race list has the toggle and default view`, async ({ page }) => {
      await loginAs(page, role);
      await page.goto(path);
      await expectRaces(page, SHOWN, true);
      await expectRaces(page, HIDDEN, false);
      await page.goto(`${path}&fE=1`);
      await expectRaces(page, ALL, true);
    });
  }

  test('lists without the toggle stay unfiltered', async ({ page }) => {
    await loginAs(page, 'registrar');
    await page.goto('./index.php?id=400&subid=4');
    await expect(page.locator('select[name="fE"]')).toHaveCount(0);
    await expectRaces(page, ALL, true);
  });

  test('home page and API follow the default view', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto('./index.php?id=4');
    await expect(page.getByText('Naše závody')).toHaveCount(0);
    await expectRaces(page, SHOWN, true);
    await expectRaces(page, HIDDEN, false);

    for (const api of ['api_racelist.php', 'api_directory.php']) {
      const ids = await apiRaceIds(page.request, `./${api}`);
      for (const key of SHOWN) expect(ids.has(`Race_${state.ids[key]}`), `${api} ${key}`).toBe(true);
      for (const key of HIDDEN) expect(ids.has(`Race_${state.ids[key]}`), `${api} ${key}`).toBe(false);

      const all = await apiRaceIds(page.request, `./${api}?all=1`);
      for (const key of ALL) expect(all.has(`Race_${state.ids[key]}`), `${api}?all=1 ${key}`).toBe(true);
    }

    const rss = await (await page.request.get('./rss.php')).text();
    for (const key of SHOWN) expect(rss, `rss ${key}`).toContain(state.names[key]);
    for (const key of HIDDEN) expect(rss, `rss ${key}`).not.toContain(state.names[key]);
  });
});

test.describe('Race default view with the feature off', () => {
  test.use({ extraHTTPHeaders: { [FEATURE_OFF_HEADER]: '0' } });

  test('feature off shows everything and no toggle', async ({ page }) => {
    await loginWithFeatureOff(page, 'member');
    await page.goto('./index.php?id=200&subid=2');
    await expect(page.getByText('Naše závody')).toHaveCount(0);
    await expect(page.locator('select[name="fE"]')).toHaveCount(0);
    await expectRaces(page, ALL, true);

    await page.goto('./index.php?id=4');
    await expectRaces(page, ALL, true);

    const ids = await apiRaceIds(page.request, './api_racelist.php');
    for (const key of ALL) expect(ids.has(`Race_${state.ids[key]}`), key).toBe(true);
  });
});
