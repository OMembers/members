// Per-race visibility override on race edit (#78): automatic / always show / always hide.
// Races are inserted straight into the DB so the spec does not depend on the sync.
const { test, expect } = require('@playwright/test');
const { loginAs } = require('../helpers/browser');
const { connectMembersDb } = require('../helpers/oris-sync');
const { createWorkflowRun } = require('../helpers/workflow-runtime');

test.describe('Race visibility override', () => {
  test.describe.configure({ mode: 'serial' });

  const state = { ids: {} };
  let db;

  async function insertRace(key, level, region) {
    const now = Math.floor(Date.now() / 1000) + 60 * 86400;
    const [res] = await db.execute(
      `INSERT INTO tst_zavod (datum, datum2, nazev, misto, typ, typ0, vicedenni, zebricek, ranking, prihlasky, prihlasky1, etap, kategorie, poznamka, vedouci, poslano, modify_flag, oris_level, oris_region, visibility)
       VALUES (?, 0, ?, 'Místo', 'ob', 'Z', 0, 0, '0', 1, ?, 1, '', '', 0, 0, 0, ?, ?, 0)`,
      [now, `Visibility ${key} ${state.runId}`, now - 86400, level, region],
    );
    state.ids[key] = res.insertId;
  }

  async function visibilityOf(key) {
    const [rows] = await db.execute('SELECT visibility FROM tst_zavod WHERE id = ?', [state.ids[key]]);
    return Number(rows[0].visibility);
  }

  async function submitEdit(page, key, label) {
    await page.goto(`./race_edit.php?id=${state.ids[key]}`);
    if (label) {
      await page.getByLabel(label, { exact: true }).check();
    }
    await Promise.all([
      page.waitForURL(/race_edit_exc\.php/),
      page.getByRole('button', { name: 'Aktualizovat údaje' }).click(),
    ]);
  }

  test.beforeAll(async () => {
    db = await connectMembersDb();
    state.runId = createWorkflowRun('race-visibility-override').runId;
    await insertRace('hide', 4, 'JM');
    await insertRace('show', 4, 'VY');
  });

  test.afterAll(async () => {
    if (db) {
      await db.execute('DELETE FROM tst_zavod WHERE id IN (?, ?)', [state.ids.hide, state.ids.show]);
      await db.end();
    }
  });

  test('registrator can force-hide and force-show', async ({ page }) => {
    await loginAs(page, 'registrar');

    await page.goto(`./race_edit.php?id=${state.ids.hide}`);
    await expect(page.getByLabel('automaticky', { exact: true })).toBeChecked();
    await submitEdit(page, 'hide', 'vždy skrýt');
    expect(await visibilityOf('hide')).toBe(2);

    await submitEdit(page, 'show', 'vždy zobrazit');
    expect(await visibilityOf('show')).toBe(1);

    // The form reflects the stored value and a plain save keeps it.
    await page.goto(`./race_edit.php?id=${state.ids.hide}`);
    await expect(page.getByLabel('vždy skrýt', { exact: true })).toBeChecked();
    await submitEdit(page, 'hide', null);
    expect(await visibilityOf('hide')).toBe(2);

    await submitEdit(page, 'hide', 'automaticky');
    expect(await visibilityOf('hide')).toBe(0);
  });

  test('missing or out-of-range value does not change or overflow the column', async ({ page }) => {
    await loginAs(page, 'registrar');
    const res = await page.request.post(`./race_edit_exc.php?rtype=0&id=${state.ids.show}&refresh_parent=0`, {
      form: { datum: '01.01.2030', nazev: 'Visibility show', typ0: 'Z', typ: 'ob', zebricek: '0', ranking: '0', visibility: '9' },
    });
    expect(res.ok()).toBeTruthy();
    expect(await visibilityOf('show')).toBe(2);

    await db.execute('UPDATE tst_zavod SET visibility = 1 WHERE id = ?', [state.ids.show]);
    await page.request.post(`./race_edit_exc.php?rtype=0&id=${state.ids.show}&refresh_parent=0`, {
      form: { datum: '01.01.2030', nazev: 'Visibility show', typ0: 'Z', typ: 'ob', zebricek: '0', ranking: '0' },
    });
    expect(await visibilityOf('show')).toBe(1);
  });
});
