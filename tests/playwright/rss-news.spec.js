const { test, expect } = require('@playwright/test');
const { ensureHtmlSubmission, loginAs, postFormInSession } = require('./helpers/browser');

// rss.php is served without a session, so it must not publish news that need a login.
// Dev/test/CI only, do not deploy into the productive web root.

const OPEN_ACCESS = { 'X-Members-Autotest-Suite': 'open-access' };
const INTERNAL = { title: 'RSS interni novinka', text: 'rss-internal-secret-text' };
const PUBLIC = { title: 'RSS verejna novinka', text: 'rss-public-text' };
// Far-future date keeps the fixtures among the five newest news in the feed.
const NEWS_DATE = '01.01.2037';

async function asEditor(browser, callback) {
  const context = await browser.newContext();
  const page = await context.newPage();
  try {
    await loginAs(page, 'administrator');
    await callback(page);
  } finally {
    await context.close();
  }
}

async function deleteNews(page) {
  await page.goto('./index.php?id=0&news=1');
  for (const { title } of [INTERNAL, PUBLIC]) {
    const links = page.locator(`tr:has(td:text-is("${title}")) + tr a.NewsErase`);
    const hrefs = await links.evaluateAll((nodes) => nodes.map((node) => node.href));
    for (const href of hrefs) {
      await page.request.get(href);
    }
  }
}

test.describe('RSS news visibility', () => {
  test.describe.configure({ mode: 'serial' });

  test.beforeAll(({ browser }) => asEditor(browser, async (page) => {
    await deleteNews(page);
    for (const [news, internal] of [[INTERNAL, 1], [PUBLIC, undefined]]) {
      ensureHtmlSubmission(await postFormInSession(page, 'news_new_exc.php', {
        datum: NEWS_DATE, nadpis: news.title, text: news.text, internal,
      }), `Create ${news.title}`);
    }
  }));

  test.afterAll(({ browser }) => asEditor(browser, deleteNews));

  test('login-only system publishes no news', async ({ request }) => {
    const response = await request.get('./rss.php');
    expect(response.ok()).toBe(true);
    const feed = await response.text();
    expect(feed).toContain('Seznam závodů');
    expect(feed).not.toContain('Seznam posledních novinek');
    for (const { title, text } of [INTERNAL, PUBLIC]) {
      expect(feed).not.toContain(title);
      expect(feed).not.toContain(text);
    }
  });

  test('open system hides only the text of internal news', async ({ request }) => {
    const response = await request.get('./rss.php', { headers: OPEN_ACCESS });
    expect(response.ok()).toBe(true);
    const feed = await response.text();
    expect(feed).toContain(PUBLIC.title);
    expect(feed).toContain(PUBLIC.text);
    expect(feed).toContain(INTERNAL.title);
    expect(feed).toContain('interní novinka / po přihlášení');
    expect(feed).not.toContain(INTERNAL.text);
  });
});
