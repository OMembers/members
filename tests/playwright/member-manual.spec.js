const { test, expect } = require('@playwright/test');
const { loginAs } = require('./helpers/browser');

// Read-only checks of the member manual (index.php?id=5); safe to run in parallel and repeatedly.

const MANUAL_PATH = 'index.php?id=5';
const MANUAL_TITLE = 'Návod pro použití members';

async function expectNoPhpErrors(page) {
  await expect(page.locator('body')).not.toContainText(/(Warning|Notice|Deprecated|Fatal error|Parse error):/);
}

test('member can open the manual from the menu and walk through all chapters', async ({ page }) => {
  await loginAs(page, 'member');

  await page.locator('a.NaviColSm', { hasText: 'Návod' }).click();
  await expect(page).toHaveURL(new RegExp(`${MANUAL_PATH.replace(/[.?]/g, '\\$&')}$`));
  await expect(page.locator('h2')).toHaveText(MANUAL_TITLE);
  await expect(page.locator('span.NaviColSmSel')).toHaveText('Návod');
  await expectNoPhpErrors(page);

  const toc = page.locator('.manual ol').first().locator('a');
  const chapterTitles = await toc.allTextContents();
  expect(chapterTitles.length).toBeGreaterThanOrEqual(6);

  await toc.first().click();
  for (let i = 0; i < chapterTitles.length; i++) {
    await expect(page.locator('h2')).toHaveText(`${MANUAL_TITLE} – ${chapterTitles[i]}`);
    await expect(page.locator('span.NaviColSmSel')).toHaveText('Návod');
    await expectNoPhpErrors(page);

    const pager = page.locator('.manual_pager');
    await expect(pager.getByRole('link', { name: 'Obsah návodu' })).toBeVisible();
    if (i < chapterTitles.length - 1) {
      await pager.getByRole('link', { name: chapterTitles[i + 1] }).click();
    } else {
      await expect(pager.locator('a')).toHaveCount(2); // previous chapter + contents
    }
  }
});

test('anonymous visitor reaches the manual from the login page', async ({ page }) => {
  await page.goto('index.php');
  await page.getByRole('link', { name: MANUAL_TITLE }).click();

  await expect(page.locator('h2')).toHaveText(MANUAL_TITLE);
  await expect(page.locator('input[name^="mbr_l_"]')).toHaveCount(1); // login form stays in the menu
  await expectNoPhpErrors(page);

  await page.locator('.manual ol').first().locator('a').first().click();
  await expect(page.locator('h2')).toHaveText(new RegExp(`^${MANUAL_TITLE} – `));
  await expectNoPhpErrors(page);
});

test('anonymous visitor still cannot open other pages', async ({ page }) => {
  await page.goto('index.php?id=1');
  await expect(page.locator('h2')).toHaveText('Přihlášení do přihláškového systému');
});

test('unknown manual chapter falls back to the table of contents', async ({ page }) => {
  await loginAs(page, 'member');

  await page.goto(`${MANUAL_PATH}&subid=99`);
  await expect(page.locator('h2')).toHaveText(MANUAL_TITLE);
  await expect(page.locator('.manual_pager')).toHaveCount(0);
  await expectNoPhpErrors(page);
});

test('manual texts follow the club config: exact deadlines and visible contact e-mail', async ({ page }) => {
  await loginAs(page, 'member');

  // autotest runs with $g_external_is_exact_registration_deadline = true
  await page.goto(`${MANUAL_PATH}&subid=4`);
  await expect(page.locator('.manual')).toContainText('je termín stejný jako u pořadatele, včetně času');
  await expect(page.locator('.manual')).not.toContainText('Termín v systému je oddílový');

  // the address is readable without a mail client ($g_emailadr = email@eob.cz in autotest)
  await page.goto(`${MANUAL_PATH}&subid=9`);
  const mail = page.locator('.manual a[href="mailto:email@eob.cz"]');
  await expect(mail).toHaveText('email@eob.cz');
  await expectNoPhpErrors(page);
});
