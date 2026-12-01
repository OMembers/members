// Waiting ORIS entries are sent automatically when ORIS entries open (#78):
// www/cron_oris_entries.php, run by the hosting scheduler every 5 minutes (a run ends within ~4:50).
//
// Timing is shortened per request with the autotest-only headers
// X-Members-Autotest-Oris-Entry-{Delay,Retry-Interval,Retry-Window,Run-Budget}.
// A small run budget keeps a run from waiting for openings of other specs' races.
// entry_start strings are Czech local time (app/ORIS timezone) while containers and MySQL run in UTC.
// The retry test (ORIS down at first) lives in oris-connector-errors.spec.js (serial suite),
// since switching the mock to service_down would break ORIS specs running in parallel here.
const { execSync } = require('node:child_process');
const { test, expect } = require('@playwright/test');
const { TEST_USERS } = require('../constants/users');
const { getCurrentUser } = require('../helpers/api');
const { loginAs } = require('../helpers/browser');
const { submitMemberRaceRegistration } = require('../helpers/app-actions');
const {
  clearOrisApiLog,
  createOrisApiEntry,
  createOrisMockRace,
  createOrisMockUser,
  getOrisApiEvent,
  getOrisApiLog,
  getOrisMockRaceEntries,
  updateOrisMockRace,
} = require('../helpers/oris-mock');
const { ensureOrisRace } = require('../helpers/oris-race-workflow');
const {
  APP_TIMEZONE,
  appDateTimeIn,
  connectMembersDb,
  runEntriesCron,
  todayUnix,
  waitForMailTo,
} = require('../helpers/oris-sync');
const { addUtcDays, createWorkflowRun } = require('../helpers/workflow-runtime');

const MARKER = 'playwright-oris-entry-opening-78';
// Local users (reg 9961-9965, ids assigned on insert) with ORIS club users 39961-39965.
const USERS = [1, 2, 3, 4, 5].map((n) => ({
  id: null,
  reg: String(9960 + n),
  clubUserId: String(39960 + n),
  email: `oris-entry-${n}@example.test`,
}));
const MEMBER = { regNo: 'ZBM9952', orisUserId: '29952', clubUserId: '39952', category: 'D21C' };
const FAST = {
  'X-Members-Autotest-Oris-Entry-Run-Budget': '20',
  'X-Members-Autotest-Oris-Entry-Retry-Window': '0',
};

function orisDate(days) {
  return addUtcDays(new Date(), days).toISOString().slice(0, 10);
}

/** 'YYYY-MM-DD HH:MM:SS' in Czech local time (how ORIS and members store it), whole seconds from now. */
const orisDateTimeIn = appDateTimeIn;

test.describe('ORIS entries sent when entries open', () => {
  test.describe.configure({ mode: 'serial' });

  const state = { raceIds: [] };
  let db;

  async function createRace(request, key, entryStartIn) {
    const entryStart = entryStartIn === null ? '' : orisDateTimeIn(entryStartIn);
    const name = `ORIS entries ${key} ${state.runId}`;
    const created = await createOrisMockRace(request, {
      name, place: `Místo ${key}`, date: orisDate(30), entryStart, entryDate1: orisDateTimeIn(20 * 86400),
    });
    const extId = String(created.race.ID);
    const [insert] = await db.execute(
      `INSERT INTO tst_zavod (ext_id, datum, nazev, misto, typ, typ0, kategorie, poznamka, vedouci, poslano, modify_flag, transport, ubytovani, entry_start)
       VALUES (?, ?, ?, ?, 'ob', 'Z', 'H21C;D21C', '', 0, 0, 0, 0, 0, ?)`,
      [extId, todayUnix() + 30 * 86400, name, `Místo ${key}`, entryStart || null],
    );
    state.raceIds.push(insert.insertId);
    return { id: insert.insertId, extId, name };
  }

  async function addPending(raceId, user, kat = 'H21C') {
    const [insert] = await db.execute(
      "INSERT INTO tst_zavxus (id_user, id_zavod, kat, sync_status) VALUES (?, ?, ?, 'PENDING_CREATE')",
      [user.id, raceId, kat],
    );
    return insert.insertId;
  }

  async function entryRows(raceId) {
    const [rows] = await db.execute(
      'SELECT id, id_user, kat, sync_status, entry_id FROM tst_zavxus WHERE id_zavod = ? ORDER BY id',
      [raceId],
    );
    return rows;
  }

  async function remoteClubUsers(request, extId) {
    const { entries } = await getOrisMockRaceEntries(request, extId);
    return entries.map((entry) => String(entry.ClubUserID)).sort();
  }

  async function removeMarkedUsers() {
    await db.execute('DELETE FROM tst_zavxus WHERE id_user IN (SELECT id FROM tst_users WHERE sort_name = ?)', [MARKER]);
    await db.execute('DELETE FROM tst_users WHERE sort_name = ?', [MARKER]);
  }

  test.beforeAll(async ({ request, browser }) => {
    db = await connectMembersDb();
    state.runId = createWorkflowRun('oris-entry-opening').runId;

    await removeMarkedUsers();
    for (const user of USERS) {
      const [insert] = await db.execute(
        'INSERT INTO tst_users (prijmeni, jmeno, reg, sort_name, hidden, mesto, psc, rc, email) VALUES (?, ?, ?, ?, 1, ?, ?, ?, ?)',
        ['Opening', `Entry${user.reg}`, user.reg, MARKER, '', '', '', user.email],
      );
      user.id = insert.insertId;
      await createOrisMockUser(request, {
        userId: `2${user.reg}`,
        clubUserId: user.clubUserId,
        regNo: `ZBM${user.reg}`,
        firstName: `Entry${user.reg}`,
        lastName: 'Opening',
      });
    }

    state.memberUser = await getCurrentUser(browser, TEST_USERS.member);
    await createOrisMockUser(request, {
      userId: MEMBER.orisUserId,
      clubUserId: MEMBER.clubUserId,
      regNo: MEMBER.regNo,
      firstName: state.memberUser.name || 'Zuzana',
      lastName: state.memberUser.surname || 'Novakova',
      si: state.memberUser.chip_number || '1341431',
      licence: 'C',
    });
  });

  test.afterAll(async () => {
    if (!db) return;
    try {
      await removeMarkedUsers();
      for (const raceId of state.raceIds) {
        await db.execute('DELETE FROM tst_zavxus WHERE id_zavod = ?', [raceId]);
        await db.execute('DELETE FROM tst_zavod WHERE id = ?', [raceId]);
      }
    } finally {
      await db.end();
    }
  });

  test('mock refuses entries before the entry start', async ({ request }) => {
    const created = await createOrisMockRace(request, {
      name: `ORIS entries closed ${state.runId}`, date: orisDate(30), entryStart: orisDateTimeIn(86400),
    });
    const event = await getOrisApiEvent(request, created.race.ID);
    const classId = String(event.Classes.find((cls) => cls.Name === 'H21C').ID);

    const refused = await createOrisApiEntry(request, { clubuser: USERS[0].clubUserId, class: classId });
    expect(refused.body.Status).toBe('Mimo termín přihlášek');

    await updateOrisMockRace(request, created.race.ID, { entryStart: orisDateTimeIn(-60) });
    const accepted = await createOrisApiEntry(request, { clubuser: USERS[0].clubUserId, class: classId });
    expect(accepted.body.Status).toBe('OK');
  });

  test('open race: waiting entries are sent in sign-up order', async ({ request }) => {
    const race = await createRace(request, 'open', -3600);
    state.openRace = race;
    // Sign-up order differs from user/club-user order on purpose.
    const order = [USERS[2], USERS[0], USERS[1]];
    for (const user of order) {
      await addPending(race.id, user);
    }
    await clearOrisApiLog(request);

    const run = await runEntriesCron(request, FAST);
    expect(run.enabled).toBe(true);
    expect(run.ok).toBeGreaterThanOrEqual(3);

    const rows = await entryRows(race.id);
    expect(rows.map((row) => row.sync_status)).toEqual(['SYNCED', 'SYNCED', 'SYNCED']);
    rows.forEach((row) => expect(row.entry_id).toBeTruthy());
    expect(await remoteClubUsers(request, race.extId)).toEqual(order.map((u) => u.clubUserId).sort());

    const ours = new Set(order.map((u) => u.clubUserId));
    const createOrder = String(await getOrisApiLog(request)).split('\n')
      .filter((line) => / method=createEntry /.test(line))
      .map((line) => (line.match(/clubuser=(\d+)/) || [])[1])
      .filter((clubUser) => ours.has(clubUser));
    expect(createOrder).toEqual(order.map((u) => u.clubUserId));
  });

  test('an edit left as PENDING_UPDATE (made while the entry was being sent) is sent as an update', async ({ request }) => {
    const race = state.openRace;
    const [first] = await entryRows(race.id);
    await db.execute("UPDATE tst_zavxus SET kat = 'D21C', sync_status = 'PENDING_UPDATE' WHERE id = ?", [first.id]);
    await clearOrisApiLog(request);

    const run = await runEntriesCron(request, FAST);
    expect(run.ok).toBeGreaterThanOrEqual(1);
    const [after] = await entryRows(race.id);
    expect(after.sync_status).toBe('SYNCED');
    expect(String(after.entry_id)).toBe(String(first.entry_id));
    const { entries } = await getOrisMockRaceEntries(request, race.extId);
    expect(entries.filter((entry) => String(entry.ID) === String(first.entry_id)).map((entry) => entry.ClassDesc)).toEqual(['D21C']);
    expect(entries).toHaveLength(3);
    const log = String(await getOrisApiLog(request));
    expect(log).toMatch(/ method=updateEntry /);
    expect(log).not.toMatch(/ method=createEntry /);
  });

  test('entry_start in Czech local time opens at the right absolute moment (containers and MySQL in UTC)', async ({ request }) => {
    // The environment really is UTC while the app timezone is not: a UTC reading would be off by hours.
    const [[clock]] = await db.execute('SELECT TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS mysqlOffset');
    expect(Number(clock.mysqlOffset)).toBe(0);
    // PHP itself defaults to UTC here (Playwright runs in the web container); only the app sets Prague.
    expect(execSync('php -r "echo date_default_timezone_get();"').toString().trim()).toBe('UTC');
    expect(APP_TIMEZONE).toBe('Europe/Prague');
    const race = await createRace(request, 'soon', 5);
    await addPending(race.id, USERS[3]);

    const startedAt = Date.now();
    const run = await runEntriesCron(request, {
      'X-Members-Autotest-Oris-Entry-Delay': '2',
      'X-Members-Autotest-Oris-Entry-Run-Budget': '60',
      'X-Members-Autotest-Oris-Entry-Retry-Interval': '1',
      'X-Members-Autotest-Oris-Entry-Retry-Window': '10',
    });
    const elapsed = Date.now() - startedAt;

    // Opens at local entry_start + 2 s, i.e. ~7 s from now - not an hour off, not immediately.
    expect(run.ok).toBeGreaterThanOrEqual(1);
    expect(elapsed).toBeGreaterThanOrEqual(5000);
    expect(elapsed).toBeLessThan(30000);
    const [row] = await entryRows(race.id);
    expect(row.sync_status).toBe('SYNCED');
    expect(await remoteClubUsers(request, race.extId)).toEqual([USERS[3].clubUserId]);
  });

  test('a run stops at its budget and leaves later openings to the next run', async ({ request }) => {
    // Locally open (entry_start 5 s ago) but ORIS still closed: retried every second until the budget.
    const stale = await createRace(request, 'budget', -5);
    await updateOrisMockRace(request, stale.extId, { entryStart: orisDateTimeIn(86400) });
    await addPending(stale.id, USERS[0]);
    // Opens in 40 s: target beyond the budget minus 30 s, so the run does not wait for it.
    const later = await createRace(request, 'later', 40);
    await addPending(later.id, USERS[1]);

    try {
      const startedAt = Date.now();
      const run = await runEntriesCron(request, {
        'X-Members-Autotest-Oris-Entry-Delay': '0',
        'X-Members-Autotest-Oris-Entry-Run-Budget': '8',
        'X-Members-Autotest-Oris-Entry-Retry-Interval': '1',
        'X-Members-Autotest-Oris-Entry-Retry-Window': '600',
      });
      const elapsed = Date.now() - startedAt;

      // ORIS calls stop 5 s before the deadline (each call is capped to end by it).
      expect(run.budgetHit).toBe(true);
      expect(elapsed).toBeGreaterThanOrEqual(2000);
      expect(elapsed).toBeLessThan(12000);
      expect((await entryRows(stale.id))[0].sync_status).toBe('PENDING_CREATE');
      expect((await entryRows(later.id))[0].sync_status).toBe('PENDING_CREATE');
      expect(await remoteClubUsers(request, later.extId)).toEqual([]);
    } finally {
      // Clean up so later runs do not keep retrying them.
      await db.execute('DELETE FROM tst_zavxus WHERE id_zavod IN (?, ?)', [stale.id, later.id]);
    }
  });


  test('feature off: the run does nothing', async ({ request }) => {
    const race = await createRace(request, 'off', -3600);
    await addPending(race.id, USERS[4]);

    const run = await runEntriesCron(request, { ...FAST, 'X-Members-Autotest-Oris-Sync': '0' });
    expect(run.enabled).toBe(false);
    expect(run.races).toBe(0);
    const [row] = await entryRows(race.id);
    expect(row.sync_status).toBe('PENDING_CREATE');
    expect(await remoteClubUsers(request, race.extId)).toEqual([]);

    // Clean up so later runs do not send it.
    await db.execute('DELETE FROM tst_zavxus WHERE id_zavod = ?', [race.id]);
  });

  test('definite failure: row FAILED_CREATE and a failure email', async ({ request }) => {
    const race = await createRace(request, 'fail', -3600);
    const entryId = await addPending(race.id, USERS[4], 'X99');

    const run = await runEntriesCron(request, FAST);
    expect(run.failed).toBeGreaterThanOrEqual(1);
    const [[row]] = await db.execute('SELECT sync_status FROM tst_zavxus WHERE id = ?', [entryId]);
    expect(row.sync_status).toBe('FAILED_CREATE');

    const mail = await waitForMailTo(request, USERS[4].email, (m) => m.text.includes(race.name));
    expect(mail.subject).toBe('Přihláška do ORISu se nezdařila');
    expect(mail.text).toContain('Kategorie: X99');
    expect(mail.text).toContain("Nelze spárovat kategorii 'X99'");
  });

  test('member sign-up before ORIS opens is kept and sent by the cron; a later edit updates it', async ({ page, request, browser }) => {
    const created = await createOrisMockRace(request, {
      name: `ORIS entries member ${state.runId}`,
      place: `Místo member ${state.runId}`,
      date: orisDate(31),
      entryStart: orisDateTimeIn(86400),
      entryDate1: orisDateTimeIn(20 * 86400),
      classes: [{ Name: 'D21C', Fee: 150 }, { Name: 'H21C', Fee: 150 }],
    });
    const extId = String(created.race.ID);
    const registrarContext = await browser.newContext();
    const registrarPage = await registrarContext.newPage();
    let race;
    try {
      await loginAs(registrarPage, 'registrar');
      race = await ensureOrisRace(registrarPage, extId);
    } finally {
      await registrarContext.close();
    }
    state.raceIds.push(race.id);
    // Local entry start unknown (e.g. not yet published when imported); ORIS is still closed.
    await db.execute('UPDATE tst_zavod SET entry_start = NULL WHERE id = ?', [race.id]);

    await loginAs(page, 'member');
    await page.goto(`./us_race_regon.php?id_zav=${race.id}&id_us=${state.memberUser.user_id}`);
    const signup = await submitMemberRaceRegistration(page, { kat: MEMBER.category, pozn: `opening ${state.runId}` }, { expectedOutcome: 'message' });
    expect(signup.text).toContain('Přihláška uložena. Do ORISu bude odeslána automaticky po otevření přihlášek.');

    const memberRow = async () => {
      const [[row]] = await db.execute(
        'SELECT id, kat, sync_status, entry_id FROM tst_zavxus WHERE id_zavod = ? AND id_user = ?',
        [race.id, state.memberUser.user_id],
      );
      return row;
    };
    expect((await memberRow()).sync_status).toBe('PENDING_CREATE');

    // ORIS opens; the local entry start is still unknown -> sent in the next run.
    await updateOrisMockRace(request, extId, { entryStart: orisDateTimeIn(-60) });
    await runEntriesCron(request, FAST);
    const sent = await memberRow();
    expect(sent.sync_status).toBe('SYNCED');
    expect(sent.entry_id).toBeTruthy();

    // Member changes the category: updateEntry, never a second createEntry.
    await clearOrisApiLog(request);
    await page.goto(`./us_race_regon.php?id_zav=${race.id}&id_us=${state.memberUser.user_id}`);
    await submitMemberRaceRegistration(page, { kat: 'H21C', pozn: `opening edit ${state.runId}` });

    const edited = await memberRow();
    expect(edited.kat).toBe('H21C');
    expect(edited.sync_status).toBe('SYNCED');
    expect(String(edited.entry_id)).toBe(String(sent.entry_id));
    const { entries } = await getOrisMockRaceEntries(request, extId);
    const mine = entries.filter((entry) => String(entry.ClubUserID) === MEMBER.clubUserId);
    expect(mine).toHaveLength(1);
    expect(mine[0].ClassDesc).toBe('H21C');
    const log = String(await getOrisApiLog(request));
    expect(log).toMatch(new RegExp(` method=updateEntry .*clubuser=${MEMBER.clubUserId}`));
    expect(log).not.toMatch(new RegExp(` method=createEntry .*clubuser=${MEMBER.clubUserId}`));
  });
});
