// Automatic ORIS race sync (#78): daily cron import/update and the registrator button.
//
// IMPORTANT: the "first run" test needs a database where no race has oris_version set
// (only this sync writes it). Run this spec first/alone on a fresh stack:
//   docker compose -p members-oris-sync -f docker-compose.autotest.yml down -v
//   docker compose -p members-oris-sync -f docker-compose.autotest.yml up -d --build
//   ... exec web npx playwright test oris-auto-sync-flow
// In a later run (e.g. the full suite after a previous sync) that test skips itself.
//
// Isolation: the ORIS mock and members DB are shared with parallel workers and the
// local-only getEventList returns every stored mock race in the window, so assertions
// target this spec's own ORIS IDs and mail recipients, never global totals.
// The ORIS-down cron test lives in oris-connector-errors.spec.js (serial suite), since
// switching the mock to service_down would break ORIS specs running in parallel here.
const fs = require('node:fs');
const { test, expect } = require('@playwright/test');
const { loginAs } = require('../helpers/browser');
const {
  createOrisMockRace,
  createOrisMockUser,
  getOrisMockRaceEntries,
  setOrisMockSettings,
  updateOrisMockRace,
} = require('../helpers/oris-mock');
const {
  appDateTime,
  connectMembersDb,
  insertMailSubscriber,
  mailpitMessagesTo,
  runCron,
  SEEDING_MARKER,
  todayUnix,
  waitForMailTo,
} = require('../helpers/oris-sync');
const { addUtcDays, createWorkflowRun } = require('../helpers/workflow-runtime');

const FLUSH_USER_ID = 5971;
const FLUSH_REG = '9971';
const FLUSH_MARKER = 'playwright-oris-auto-sync-78';

function orisDate(days) {
  return addUtcDays(new Date(), days).toISOString().slice(0, 10);
}

function orisDateTime(days) {
  return appDateTime(addUtcDays(new Date(), days).getTime()); // ORIS: Czech local time
}

test.describe('ORIS automatic race sync', () => {
  test.describe.configure({ mode: 'serial' });

  const state = { ids: {}, names: {} };
  let db;

  async function racesByExtId(extId) {
    const [rows] = await db.execute(
      'SELECT id, nazev, transport, ubytovani, visibility, modify_flag, entry_start, oris_level, oris_region, oris_version FROM tst_zavod WHERE ext_id = ?',
      [String(extId)],
    );
    return rows;
  }

  async function createMockRace(request, key, overrides) {
    const name = `ORIS sync ${key} ${state.runId}`;
    const created = await createOrisMockRace(request, { name, place: `Místo ${key}`, ...overrides });
    state.ids[key] = String(created.race.ID);
    state.names[key] = name;
    return state.ids[key];
  }

  async function syncCron(request) {
    // Re-assert the local-only list right before each run: a parallel spec may have restored upstream.
    await setOrisMockSettings(request, { eventListUpstream: false });
    const result = await runCron(request);
    expect(result.sync, `cron output must contain the ORIS sync summary:\n${result.text.slice(0, 2000)}`).not.toBeNull();
    return result.sync;
  }

  test.beforeAll(async ({ request }) => {
    db = await connectMembersDb();
    state.runId = createWorkflowRun('oris-auto-sync').runId;
    state.subA = `oris-sync-a-${state.runId}@example.test`;
    state.subOff = `oris-sync-off-${state.runId}@example.test`;

    const [[{ cnt }]] = await db.execute('SELECT COUNT(*) AS cnt FROM tst_zavod WHERE oris_version IS NOT NULL');
    // Fresh = never synced and no unfinished seeding (marker) left by another run.
    state.fresh = Number(cnt) === 0 && !fs.existsSync(SEEDING_MARKER);

    await setOrisMockSettings(request, { eventListUpstream: false });

    await createMockRace(request, 'ozJM', { levelId: 'OŽ', regionIds: 'JM', date: orisDate(40) });
    await createMockRace(request, 'ozVY', { levelId: 'OŽ', regionIds: 'VY', date: orisDate(41) });
    await createMockRace(request, 'sem', { levelId: 'SEM', regionIds: 'JM', date: orisDate(42) });
    await createMockRace(request, 'discZ', { levelId: 'OŽ', regionIds: 'JM', disciplineId: '10', date: orisDate(43) });
    await createMockRace(request, 'mcr', { levelId: 'MČR', regionIds: 'ČR', date: orisDate(44) });
    await createMockRace(request, 'etStage2', { levelId: 'E', regionIds: 'JM', date: orisDate(46) });
    await createMockRace(request, 'et', {
      levelId: 'ET', regionIds: 'JM', date: orisDate(45), stages: 2, stage2: state.ids.etStage2,
    });

    // Subscriber listed twice: the seeding email must still arrive only once.
    // active_ch with all change kinds (incl. 2 = "Závod přidán"): a flagged ("Přidáno") race
    // would produce a digest, and only such subscribers get the seeding email.
    for (let i = 0; i < 2; i++) {
      await insertMailSubscriber(db, state.subA, { active_ch: 1, ch_data: 7 });
    }
    // Change notifications switched off: no seeding email.
    await insertMailSubscriber(db, state.subOff, { active_ch: 0, ch_data: 7 });
  });

  test.afterAll(async ({ request }) => {
    await setOrisMockSettings(request, { eventListUpstream: true, mode: 'normal' });
    if (db) {
      try {
        await db.execute('DELETE FROM tst_xmailinfo WHERE email IN (?, ?)', [state.subA, state.subOff]);
        await db.execute('DELETE FROM tst_zavxus WHERE id_user = ?', [FLUSH_USER_ID]);
        if (state.ids.sem) {
          await db.execute('DELETE FROM tst_zavod WHERE ext_id = ?', [state.ids.sem]);
        }
        await db.execute('DELETE FROM tst_users WHERE id = ? AND sort_name = ?', [FLUSH_USER_ID, FLUSH_MARKER]);
      } finally {
        await db.end();
      }
    }
  });

  test('imports importable races only', async ({ request }) => {
    state.sync1 = await syncCron(request);

    for (const key of ['ozJM', 'ozVY', 'mcr', 'et']) {
      const rows = await racesByExtId(state.ids[key]);
      expect(rows, `${key} imported once`).toHaveLength(1);
      expect(rows[0].nazev).toBe(state.names[key]);
      expect(rows[0].oris_version).toBeTruthy();
    }
    for (const key of ['sem', 'discZ', 'etStage2']) {
      expect(await racesByExtId(state.ids[key]), `${key} not imported`).toHaveLength(0);
    }
  });

  test('first run is silent and sends one seeding email', async ({ request }) => {
    test.skip(!state.fresh, 'Needs a fresh DB with no race carrying oris_version and no seeding marker; run this spec first on a new stack (down -v, up -d --build).');

    expect(state.sync1.seeded).toBe(true);
    expect(state.sync1.seedingCompleted).toBe(true);
    expect(state.sync1.added).toBeGreaterThanOrEqual(4);
    expect(state.sync1.seededTotal).toBe(state.sync1.added);

    // _cron_.php clears all modify flags after mailing, so silence is observed in the mail:
    // a flagged race would reach this active_ch subscriber in a "Přidáno" digest. Digests about
    // races flagged elsewhere (dump data, parallel specs) may exist, but never list our races.
    const seeding = await waitForMailTo(request, state.subA, (m) => m.text.includes('z ORISu'));
    const messages = await mailpitMessagesTo(request, state.subA);
    expect(messages.filter((m) => m.text.includes('z ORISu'))).toHaveLength(1);
    for (const message of messages) {
      for (const key of ['ozJM', 'ozVY', 'mcr', 'et']) {
        expect(message.text).not.toContain(state.names[key]);
      }
    }

    const lines = seeding.text.split(/\r?\n/);
    const match = lines[0].match(/^Importováno (\d+) závodů z ORISu/);
    expect(match).not.toBeNull();
    expect(Number(match[1])).toBe(state.sync1.seededTotal);
    expect(lines[1]).toMatch(/^https?:\/\//);
    expect(seeding.text).not.toContain('Přidáno do kalendáře');
    expect(seeding.text).toContain('Změnu a případné zrušení zasílaných informací');

    // Opted out of change notifications (active_ch = 0): no seeding email.
    const offMessages = await mailpitMessagesTo(request, state.subOff);
    expect(offMessages.filter((m) => m.text.includes('z ORISu'))).toHaveLength(0);
  });

  test('insert defaults', async () => {
    const [ozVY] = await racesByExtId(state.ids.ozVY);
    expect([ozVY.transport, ozVY.ubytovani]).toEqual([0, 0]);

    const [ozJM] = await racesByExtId(state.ids.ozJM);
    expect([ozJM.transport, ozJM.ubytovani]).toEqual([1, 0]);
    expect(ozJM.oris_level).toBe(4);
    expect(ozJM.oris_region).toBe('JM');
    expect(ozJM.visibility).toBe(0);

    const [et] = await racesByExtId(state.ids.et);
    expect([et.transport, et.ubytovani]).toEqual([1, 1]);
  });

  test('second run adds nothing and flags nothing', async ({ request }) => {
    const versions = {};
    for (const key of ['ozJM', 'ozVY', 'mcr', 'et']) {
      versions[key] = (await racesByExtId(state.ids[key]))[0].oris_version;
    }
    const before = (await mailpitMessagesTo(request, state.subA)).map((m) => m.id);

    const sync = await syncCron(request);
    expect(sync.seeded).toBe(false);

    for (const key of ['ozJM', 'ozVY', 'mcr', 'et']) {
      const rows = await racesByExtId(state.ids[key]);
      expect(rows, `${key} still a single row`).toHaveLength(1);
      expect(rows[0].oris_version).toBe(versions[key]);
    }
    // Parallel specs may flag their own races; none of ours may appear in a digest.
    const fresh = (await mailpitMessagesTo(request, state.subA)).filter((m) => !before.includes(m.id));
    for (const message of fresh) {
      for (const key of ['ozJM', 'ozVY', 'mcr', 'et']) {
        expect(message.text).not.toContain(state.names[key]);
      }
    }
  });

  test('later new race is flagged', async ({ request }) => {
    await createMockRace(request, 'later', { levelId: 'OŽ', regionIds: 'JM', date: orisDate(50) });

    const sync = await syncCron(request);
    expect(sync.added).toBeGreaterThanOrEqual(1);
    expect(await racesByExtId(state.ids.later)).toHaveLength(1);

    // modify_flag "Závod přidán" -> the change digest lists the race (flags are cleared afterwards).
    const digest = await waitForMailTo(request, state.subA, (m) => m.text.includes(state.names.later));
    expect(digest.text).toContain('Přidáno do kalendáře závodů');
  });

  test('update keeps local fields', async ({ request }) => {
    const [race] = await racesByExtId(state.ids.ozJM);
    await db.execute('UPDATE tst_zavod SET transport = 3, visibility = 2 WHERE id = ?', [race.id]);
    const renamed = `${state.names.ozJM} přejmenován`;
    await updateOrisMockRace(request, state.ids.ozJM, { name: renamed });

    await syncCron(request);

    const [after] = await racesByExtId(state.ids.ozJM);
    expect(after.id).toBe(race.id);
    expect(after.nazev).toBe(renamed);
    expect(after.transport).toBe(3);
    expect(after.visibility).toBe(2);
    expect(after.oris_version).not.toBe(race.oris_version);
  });

  test('race outside the importable list is still updated', async ({ request }) => {
    // A manually imported race of an excluded level (SEM) never appears in the importable
    // list, yet as a future race with an ORIS ID it is refreshed via getRaceInfo.
    const [insert] = await db.execute(
      `INSERT INTO tst_zavod (ext_id, datum, nazev, misto, typ, typ0, kategorie, poznamka, vedouci, poslano, modify_flag, transport, ubytovani)
       VALUES (?, ?, ?, ?, 'ob', 'Z', '', '', 0, 0, 0, 3, 0)`,
      [state.ids.sem, todayUnix() + 42 * 86400, state.names.sem, 'Místo sem'],
    );
    const renamed = `${state.names.sem} přejmenován`;
    await updateOrisMockRace(request, state.ids.sem, { name: renamed });

    await syncCron(request);

    const rows = await racesByExtId(state.ids.sem);
    expect(rows, 'never inserted a second row').toHaveLength(1);
    expect(rows[0].id).toBe(insert.insertId);
    expect(rows[0].nazev).toBe(renamed);
    expect(rows[0].transport).toBe(3);
    expect(rows[0].oris_version).toBeNull();
  });

  test('entries open flushes pending entries', async ({ request }) => {
    await createOrisMockUser(request, {
      userId: `2${FLUSH_REG}`,
      clubUserId: `3${FLUSH_REG}`,
      regNo: `ZBM${FLUSH_REG}`,
      firstName: 'Sync',
      lastName: 'Pending',
    });
    await db.execute('DELETE FROM tst_users WHERE id = ? AND sort_name = ?', [FLUSH_USER_ID, FLUSH_MARKER]);
    await db.execute(
      'INSERT INTO tst_users (id, prijmeni, jmeno, reg, sort_name, hidden, mesto, psc, rc) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?)',
      [FLUSH_USER_ID, 'Pending', 'Sync', FLUSH_REG, FLUSH_MARKER, '', '', ''],
    );

    const orisId = await createMockRace(request, 'entryStart', {
      levelId: 'OŽ', regionIds: 'JM', date: orisDate(55), entryStart: orisDateTime(5), entryDate1: orisDateTime(30),
    });
    await syncCron(request);
    const [race] = await racesByExtId(orisId);
    expect(race.entry_start).toBeTruthy();

    await db.execute(
      "INSERT INTO tst_zavxus (id_user, id_zavod, kat, sync_status) VALUES (?, ?, 'H21C', 'PENDING_CREATE')",
      [FLUSH_USER_ID, race.id],
    );

    await updateOrisMockRace(request, orisId, { entryStart: orisDateTime(-1) });
    await syncCron(request);

    const [[entry]] = await db.execute('SELECT sync_status, entry_id FROM tst_zavxus WHERE id_user = ? AND id_zavod = ?', [FLUSH_USER_ID, race.id]);
    expect(entry.sync_status).toBe('SYNCED');
    expect(entry.entry_id).toBeTruthy();
    const remote = await getOrisMockRaceEntries(request, orisId);
    expect(JSON.stringify(remote)).toContain(`3${FLUSH_REG}`);
  });

  test('manual button', async ({ page, request }) => {
    await createMockRace(request, 'button', { levelId: 'OŽ', regionIds: 'JM', date: orisDate(60) });
    await setOrisMockSettings(request, { eventListUpstream: false });

    await loginAs(page, 'registrar');
    await page.goto(`./race_imports.php?from=${orisDate(0)}&to=${orisDate(365)}`);
    await Promise.all([
      page.waitForURL(/race_imports_sync_exc\.php/),
      page.getByRole('button', { name: 'Synchronizovat teď' }).click(),
    ]);

    const body = page.locator('body');
    await expect(body).toContainText('Přidáno:');
    await expect(body).toContainText('Aktualizováno:');
    await expect(body).toContainText('Beze změny:');
    const added = Number((await body.textContent()).match(/Přidáno:\s*(\d+)/)[1]);
    expect(added).toBeGreaterThanOrEqual(1);

    const rows = await racesByExtId(state.ids.button);
    expect(rows).toHaveLength(1);
    // The button does not run the mailer, so the "Závod přidán" flag is still visible.
    expect(rows[0].modify_flag & 2).toBe(2);
  });
});
