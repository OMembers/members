// Personal race filter "Moje závody" settings (#78): save and reset.
const { test, expect } = require('@playwright/test');
const { loginAs } = require('../helpers/browser');
const { login } = require('../components/login');
const {
  connectMembersDb,
  insertMailSubscriber,
  mailpitMessagesTo,
  runCron,
  todayUnix,
  waitForMailTo,
} = require('../helpers/oris-sync');
const { createWorkflowRun } = require('../helpers/workflow-runtime');

// One worker, in order: the describes share the DB and the cron mailbox.
test.describe.configure({ mode: 'serial' });

test.describe('Personal race filter', () => {
  let db;
  let userId;

  test.beforeAll(async () => {
    db = await connectMembersDb();
    // loginAs(page, 'member') logs in as tnov_5; its row is the only one this spec touches.
    const [users] = await db.execute(
      'SELECT id_users FROM tst_accounts WHERE login = ?', ['tnov_5'],
    );
    userId = Number(users[0].id_users);
    await db.execute('DELETE FROM tst_race_filter WHERE id_user = ?', [userId]);
  });

  test.afterAll(async () => {
    if (db) {
      await db.execute('DELETE FROM tst_race_filter WHERE id_user = ?', [userId]);
      await db.end();
    }
  });

  test('member saves and resets personal filter', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto('./index.php?id=200&subid=5');

    // No row yet: prefilled from the club profile (home region, Morava, hide public).
    await expect(page.locator('input[name="zb"][value="1"]')).toBeChecked();
    await expect(page.locator('input[name="hide[]"][value="4"]')).toBeChecked();

    for (const code of ['JM', 'VY']) {
      await page.locator(`input[name="regions[]"][value="${code}"]`).setChecked(code === 'VY');
    }
    await page.locator('input[name="zb"][value="2"]').check();
    await page.locator('input[name="hide[]"][value="1"]').check();
    await page.locator('input[name="hide[]"][value="4"]').uncheck();
    await Promise.all([
      page.waitForURL(/subid=5&saved=1/),
      page.getByRole('button', { name: 'Uložit' }).click(),
    ]);

    const [rows] = await db.execute(
      'SELECT regions, zb, hide_mask FROM tst_race_filter WHERE id_user = ?', [userId],
    );
    expect(rows).toHaveLength(1);
    expect(rows[0].regions).toBe('VY');
    expect(Number(rows[0].zb)).toBe(2);
    expect(Number(rows[0].hide_mask)).toBe(1);

    // Form reflects the stored row.
    await expect(page.locator('input[name="regions[]"][value="VY"]')).toBeChecked();
    await expect(page.locator('input[name="zb"][value="2"]')).toBeChecked();

    await Promise.all([
      page.waitForURL(/saved=reset/),
      page.getByRole('button', { name: 'Obnovit výchozí (klubové)' }).click(),
    ]);
    const [after] = await db.execute('SELECT 1 FROM tst_race_filter WHERE id_user = ?', [userId]);
    expect(after).toHaveLength(0);
  });
});

// Lists, cron emails and login-less endpoints use the personal filter (#78).
// Personal filter of RS8006 (a dump member no other spec logs in as, so parallel specs keep the club view): region VY, Čechy ŽB, hide multi-day (ET). Club view: home region, Morava ŽB.
const DAY = 86400;
const PERSONAL_LOGIN = 'RS8006';
// key -> [oris_level, oris_region]
const PERSONAL_RACES = {
  ozJm: [4, 'JM'],
  ozVy: [4, 'VY'],
  zbC: [3, 'Č'],
  zbM: [3, 'M'],
  et: [16, 'P'],
};
const PERSONAL_SHOWN = ['ozVy', 'zbC'];
const PERSONAL_HIDDEN = ['ozJm', 'zbM', 'et'];
const CLUB_SHOWN = ['ozJm', 'zbM', 'et'];
const CLUB_HIDDEN = ['ozVy', 'zbC'];

test.describe('Personal filter drives lists and emails', () => {
  const state = { ids: {}, names: {}, emails: [] };
  let db;
  let personalUserId;
  let clubUserId;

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

  function textOf(messages) {
    return messages.map((m) => m.text).join('\n');
  }

  test.beforeAll(async ({ request }) => {
    db = await connectMembersDb();
    state.runId = createWorkflowRun('race-personal-filter-lists').runId;
    const [users] = await db.execute('SELECT id_users FROM tst_accounts WHERE login = ?', [PERSONAL_LOGIN]);
    personalUserId = Number(users[0].id_users);
    // a different visible member without a stored filter row
    const [others] = await db.execute(
      `SELECT u.id FROM tst_users u
       WHERE u.hidden = 0 AND u.id <> ? AND NOT EXISTS (SELECT 1 FROM tst_race_filter f WHERE f.id_user = u.id)
         AND NOT EXISTS (SELECT 1 FROM tst_xmailinfo m WHERE m.id_user = u.id)
       ORDER BY u.id LIMIT 1`,
      [personalUserId],
    );
    clubUserId = Number(others[0].id);
    await db.execute('DELETE FROM tst_race_filter WHERE id_user = ?', [personalUserId]);
    await db.execute(
      'INSERT INTO tst_race_filter (id_user, regions, zb, hide_mask) VALUES (?, ?, ?, ?)',
      [personalUserId, 'VY', 2, 1],
    );

    const datum = todayUnix() + 20 * DAY;
    for (const [key, [level, region]] of Object.entries(PERSONAL_RACES)) {
      const name = `PF ${key} ${state.runId}`;
      const extId = `97${Math.floor(100000 + Math.random() * 899999)}`;
      const [res] = await db.execute(
        `INSERT INTO tst_zavod (ext_id, datum, datum2, nazev, misto, typ, typ0, vicedenni, zebricek, ranking, prihlasky, prihlasky1, etap, kategorie, poznamka, vedouci, poslano, modify_flag, oris_level, oris_region, visibility)
         VALUES (?, ?, 0, ?, 'Místo', 'ob', 'Z', 0, 0, '0', 1, ?, 1, '', '', 0, 0, 0, ?, ?, 0)`,
        [extId, datum, name, todayUnix() + 3 * DAY, level, region],
      );
      state.ids[key] = res.insertId;
      state.names[key] = name;
    }

    state.personalEmail = `pf-personal-${state.runId}@example.test`;
    state.clubEmail = `pf-club-${state.runId}@example.test`;
    state.emails = [state.personalEmail, state.clubEmail];
    const sub = { active_tf: 1, daysbefore: 3, type: 31, sub_type: 0 };
    await insertMailSubscriber(db, state.personalEmail, { ...sub, id_user: personalUserId });
    await insertMailSubscriber(db, state.clubEmail, { ...sub, id_user: clubUserId });
    await runCron(request);
    await waitForMailTo(request, state.personalEmail, (m) => m.text.includes(state.names.ozVy));
    await waitForMailTo(request, state.clubEmail, (m) => m.text.includes(state.names.ozJm));
  });

  test.afterAll(async () => {
    if (db) {
      for (const email of state.emails) {
        await db.execute('DELETE FROM tst_xmailinfo WHERE email = ?', [email]);
      }
      await db.execute('DELETE FROM tst_race_filter WHERE id_user = ?', [personalUserId]);
      const ids = Object.values(state.ids);
      if (ids.length) {
        await db.query(`DELETE FROM tst_zavod WHERE id IN (${ids.map(Number).join(',')})`);
      }
      await db.end();
    }
  });

  test('member list follows the personal filter', async ({ page }) => {
    await login(page, PERSONAL_LOGIN);
    await page.goto('./index.php?id=200&subid=2');
    await expectRaces(page, PERSONAL_SHOWN, true);
    await expectRaces(page, PERSONAL_HIDDEN, false);
    // "Všechny závody" still shows everything
    await page.goto('./index.php?id=200&subid=2&fE=1');
    await expectRaces(page, Object.keys(PERSONAL_RACES), true);
  });

  test('member without a stored filter still sees the club view', async ({ page }) => {
    await loginAs(page, 'registrar');
    await page.goto('./index.php?id=400&subid=1');
    await expectRaces(page, CLUB_SHOWN, true);
    await expectRaces(page, CLUB_HIDDEN, false);
  });

  test('cron email follows the personal filter', async ({ request }) => {
    const text = textOf(await mailpitMessagesTo(request, state.personalEmail));
    for (const key of PERSONAL_SHOWN) expect(text, key).toContain(state.names[key]);
    for (const key of PERSONAL_HIDDEN) expect(text, key).not.toContain(state.names[key]);
  });

  test('cron email without a stored filter follows the club view', async ({ request }) => {
    const text = textOf(await mailpitMessagesTo(request, state.clubEmail));
    for (const key of CLUB_SHOWN) expect(text, key).toContain(state.names[key]);
    for (const key of CLUB_HIDDEN) expect(text, key).not.toContain(state.names[key]);
  });

  test('rss and api_racelist stay on the club view', async ({ page }) => {
    // logged in as the member with a personal filter, the login-less endpoints must ignore it
    await login(page, PERSONAL_LOGIN);
    const rss = await (await page.request.get('./rss.php')).text();
    for (const key of CLUB_SHOWN) expect(rss, `rss ${key}`).toContain(state.names[key]);
    for (const key of CLUB_HIDDEN) expect(rss, `rss ${key}`).not.toContain(state.names[key]);

    const response = await page.request.get('./api_racelist.php');
    expect(response.ok()).toBeTruthy();
    const data = JSON.parse(await response.text());
    const ids = new Set(Object.keys(data.Data || {}));
    for (const key of CLUB_SHOWN) expect(ids.has(`Race_${state.ids[key]}`), `api ${key}`).toBe(true);
    for (const key of CLUB_HIDDEN) expect(ids.has(`Race_${state.ids[key]}`), `api ${key}`).toBe(false);
  });
});
