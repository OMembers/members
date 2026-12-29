const { test, expect } = require('@playwright/test');
const { ensureHtmlSubmission, loginAs, postFormInSession } = require('./helpers/browser');

// Issue #107: the internal flag is pointless when nothing is visible without login.
// Dev/test/CI only, do not deploy into the productive web root.

const OPEN_ACCESS = { 'X-Members-Autotest-Suite': 'open-access' };
const INTERNAL_TITLE = 'Issue107 interni novinka';
const REGULAR_TITLE = 'Issue107 bezna novinka';
const NEWS_DATE = '01.01.2036';

async function withRole(browser, role, headers, callback) {
  const context = await browser.newContext({ extraHTTPHeaders: headers });
  const page = await context.newPage();
  try {
    await loginAs(page, role);
    return await callback(page);
  } finally {
    await context.close();
  }
}

function newsLinks(page, title, linkClass) {
  return page.locator(`tr:has(td:text-is("${title}")) + tr a.${linkClass}`);
}

async function deleteNews(page) {
  await page.goto('./index.php?id=0&news=1');
  for (const title of [INTERNAL_TITLE, REGULAR_TITLE]) {
    const hrefs = await newsLinks(page, title, 'NewsErase')
      .evaluateAll((nodes) => nodes.map((node) => node.href));
    for (const href of hrefs) {
      await page.request.get(href);
    }
  }
}

async function openEdit(page, title) {
  await page.goto('./index.php?id=0&news=1');
  await page.goto(await newsLinks(page, title, 'NewsEdit').evaluate((node) => node.href));
}

test.describe('Internal news flag', () => {
  test.describe.configure({ mode: 'serial' });

  test.beforeAll(({ browser }) => withRole(browser, 'administrator', {}, async (page) => {
    await deleteNews(page);
    ensureHtmlSubmission(await postFormInSession(page, 'news_new_exc.php', {
      datum: NEWS_DATE, nadpis: INTERNAL_TITLE, text: 'internal text', internal: 1,
    }), 'Create internal news');
  }));

  test.afterAll(({ browser }) => withRole(browser, 'administrator', {}, deleteNews));

  test('login-only system creates news without the checkbox', async ({ browser }) => {
    await withRole(browser, 'administrator', {}, async (page) => {
      await page.goto('./index.php?id=0');
      await expect(page.locator('#form_news')).toBeVisible();
      await expect(page.getByText('vidí ji pouze přihlášení')).toHaveCount(0);
      await expect(page.locator('#form_news input[type=checkbox][name=internal]')).toHaveCount(0);

      await page.locator('#form_news [name=datum]').fill(NEWS_DATE);
      await page.locator('#form_news [name=nadpis]').fill(REGULAR_TITLE);
      await page.locator('#form_news [name=text]').fill('regular text');
      await page.locator('#form_news input[type=submit]').click();
      await expect(page.getByText(REGULAR_TITLE)).toBeVisible();
    });
  });

  test('login-only system lists regular and internal news in Aktualitky', async ({ browser }) => {
    await withRole(browser, 'member', {}, async (page) => {
      await page.goto('./index.php?id=4');
      await expect(page.getByText('Poslední novinky')).toBeVisible();
      await expect(page.getByText(REGULAR_TITLE)).toBeVisible();
      await expect(page.getByText(INTERNAL_TITLE)).toBeVisible();
    });
  });

  test('login-only edit keeps the stored flag', async ({ browser }) => {
    await withRole(browser, 'administrator', {}, async (page) => {
      for (const title of [INTERNAL_TITLE, REGULAR_TITLE]) {
        await openEdit(page, title);
        await expect(page.locator('#form_news input[type=checkbox][name=internal]')).toHaveCount(0);
        await page.locator('#form_news input[type=submit]').click();
        await expect(page.getByText(title)).toBeVisible();
      }
    });
    // The open-access form shows the stored value as a checkbox.
    await withRole(browser, 'administrator', OPEN_ACCESS, async (page) => {
      await openEdit(page, INTERNAL_TITLE);
      await expect(page.locator('#form_news input[type=checkbox][name=internal]')).toBeChecked();
      await openEdit(page, REGULAR_TITLE);
      await expect(page.locator('#form_news input[type=checkbox][name=internal]')).not.toBeChecked();
    });
  });

  test('open system lists only internal news in Aktualitky', async ({ browser }) => {
    await withRole(browser, 'member', OPEN_ACCESS, async (page) => {
      await page.goto('./index.php?id=4');
      await expect(page.getByText('Poslední interní novinky')).toBeVisible();
      await expect(page.getByText(INTERNAL_TITLE)).toBeVisible();
      await expect(page.getByText(REGULAR_TITLE)).toHaveCount(0);
    });
  });
});
