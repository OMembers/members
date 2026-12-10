const { test, expect } = require('@playwright/test');
const { loginAs, postFormInSession } = require('./helpers/browser');

const PAGE = 'index.php?id=800&subid=8';

async function saveRate(page, value) {
  await page.goto(PAGE);
  await page.fill('#fin_km_rate', String(value));
  await page.getByRole('button', { name: 'Uložit' }).click();
}

test.describe('Finance settings page', () => {
  test.describe.configure({ mode: 'serial' });

  test.afterAll(async ({ browser }) => {
    const page = await browser.newPage();
    await loginAs(page, 'accountant');
    await saveRate(page, 4);
    await page.close();
  });

  test('accountant sees and changes the km rate', async ({ page }) => {
    await loginAs(page, 'accountant');
    await page.goto(PAGE);
    await expect(page.getByText('Sazba za km (Kč)')).toBeVisible();
    await expect(page.locator('#fin_km_rate')).toHaveValue('4');

    await saveRate(page, 5);
    await expect(page.locator('#fin-settings-msg')).toContainText('uloženo');
    await page.goto(PAGE);
    await expect(page.locator('#fin_km_rate')).toHaveValue('5');
  });

  test('invalid value is rejected', async ({ page }) => {
    await loginAs(page, 'accountant');
    await saveRate(page, 5);
    await page.goto(PAGE);
    const res = await postFormInSession(page, 'fin_settings_exc.php', { fin_km_rate: '101' });
    expect(res.url).toContain('msg=invalid');
    await page.goto(PAGE);
    await expect(page.locator('#fin_km_rate')).toHaveValue('5');
  });

  test('plain member cannot change the value', async ({ page, browser }) => {
    await loginAs(page, 'member');
    await page.goto('index.php');
    const res = await postFormInSession(page, 'fin_settings_exc.php', { fin_km_rate: '7' });
    expect(res.url).toContain('error.php?code=21');

    const other = await browser.newPage();
    await loginAs(other, 'accountant');
    await other.goto(PAGE);
    await expect(other.locator('#fin_km_rate')).toHaveValue('5');
    await other.close();
  });
});
