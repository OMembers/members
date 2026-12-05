// Daily cron digest follows the "Naše závody" default view in every race section (#78).
// Races and the subscriber are inserted straight into the DB; only this spec's races are asserted
// because other specs run in parallel.
const { test, expect } = require('@playwright/test');
const {
  connectMembersDb,
  insertMailSubscriber,
  mailpitMessagesTo,
  runCron,
  todayUnix,
  waitForMailTo,
} = require('../helpers/oris-sync');
const { createWorkflowRun } = require('../helpers/workflow-runtime');

const DAY = 86400;
// key -> [oris_level, oris_region, deadline offset in days, modify_flag]
const RACES = {
  ozJm: [4, 'JM', 3, 7],
  ozVy: [4, 'VY', 3, 7],
  ozVyEntry: [4, 'VY', 3, 7],
  rgJm: [4, 'JM', -1, 0],
  rgVy: [4, 'VY', -1, 0],
  rgVyEntry: [4, 'VY', -1, 0],
};

test.describe.configure({ mode: 'serial' });

const state = { ids: {}, names: {} };
let db;
let digest;

test.beforeAll(async ({ request }) => {
  db = await connectMembersDb();
  state.runId = createWorkflowRun('race-default-view-email').runId;
  state.email = `dv-mail-${state.runId}@example.test`;
  const datum = todayUnix() + 20 * DAY;
  for (const [key, [level, region, offset, flag]] of Object.entries(RACES)) {
    const name = `DVMAIL ${key} ${state.runId}`;
    const extId = `98${Math.floor(100000 + Math.random() * 899999)}`;
    const [res] = await db.execute(
      `INSERT INTO tst_zavod (ext_id, datum, datum2, nazev, misto, typ, typ0, vicedenni, zebricek, ranking, prihlasky, prihlasky1, etap, kategorie, poznamka, vedouci, poslano, modify_flag, oris_level, oris_region, visibility)
       VALUES (?, ?, 0, ?, 'Místo', 'ob', 'Z', 0, 0, '0', 1, ?, 1, '', '', 0, 0, ?, ?, ?, 0)`,
      [extId, datum, name, todayUnix() + offset * DAY, flag, level, region],
    );
    state.ids[key] = res.insertId;
    state.names[key] = name;
  }
  const [users] = await db.execute('SELECT id FROM tst_users WHERE hidden = 0 ORDER BY id LIMIT 1');
  state.entryIds = [];
  for (const key of ['ozVyEntry', 'rgVyEntry']) {
    const [entry] = await db.execute(
      "INSERT INTO tst_zavxus (id_user, id_zavod, kat, termin) VALUES (?, ?, 'H21', 1)",
      [users[0].id, state.ids[key]],
    );
    state.entryIds.push(entry.insertId);
  }
  await insertMailSubscriber(db, state.email, {
    active_tf: 1, active_ch: 1, ch_data: 7, active_rg: 1, daysbefore: 3, type: 31, sub_type: 0,
  });
  await runCron(request);
  digest = await waitForMailTo(request, state.email, (m) => m.text.includes(state.names.ozJm));
});

test.afterAll(async () => {
  if (db) {
    await db.execute('DELETE FROM tst_xmailinfo WHERE email = ?', [state.email]);
    for (const id of state.entryIds || []) {
      await db.execute('DELETE FROM tst_zavxus WHERE id = ?', [id]);
    }
    const ids = Object.values(state.ids);
    if (ids.length) {
      await db.query(`DELETE FROM tst_zavod WHERE id IN (${ids.map(Number).join(',')})`);
    }
    await db.end();
  }
});

test.describe('Cron email default view', () => {
  test('cron email skips hidden races', async ({ request }) => {
    const messages = await mailpitMessagesTo(request, state.email);
    const text = messages.map((m) => m.text).join('\n');
    for (const key of ['ozJm', 'rgJm']) {
      expect(text, `${key} should be mentioned`).toContain(state.names[key]);
    }
    for (const key of ['ozVy', 'rgVy']) {
      expect(text, `${key} should not be mentioned`).not.toContain(state.names[key]);
    }
    // the flagged race shows up in the deadline and change sections alike; a cron run of a parallel
    // spec may reset modify_flag first and send the change section in its own digest, so count all mails
    expect(text.split(state.names.ozJm).length - 1).toBeGreaterThanOrEqual(2);
  });

  test('entered hidden race still emailed', async ({ request }) => {
    const text = (await mailpitMessagesTo(request, state.email)).map((m) => m.text).join('\n');
    expect(text).toContain(state.names.ozVyEntry);
    expect(text).toContain(state.names.rgVyEntry);
  });
});
