// Personal race filter "Moje závody" settings (#78): save and reset.
const { test, expect } = require('@playwright/test');
const { loginAs } = require('../helpers/browser');
const { connectMembersDb } = require('../helpers/oris-sync');

test.describe('Personal race filter', () => {
  test.describe.configure({ mode: 'serial' });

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
