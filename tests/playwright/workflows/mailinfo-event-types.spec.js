const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { runCron } = require('../helpers/cron');
const { waitForEmailTo } = require('../helpers/mail');
const { loginAs } = require('../helpers/browser');

// Bits of mailinfo.typ0: Z=1 T=2 S=4 V=8 N=16 J=32
const TYP0_T_S = 2 | 4;
const TYP0_ALL = 63;
const CH_ADDED = 2;

function fixture(input) {
  return JSON.parse(execFileSync('php', ['-d', 'short_open_tag=1', path.join(__dirname, '../helpers/mailinfo-fixture.php')], {
    input: JSON.stringify(input), encoding: 'utf8', stdio: ['pipe', 'pipe', 'pipe'],
  }));
}

// The cron processes every mailinfo row and clears modify flags globally, so keep these tests serial.
test.describe.configure({ mode: 'serial' });

let tag;
test.beforeEach(() => { tag = `t${Date.now().toString(36)}${Math.floor(Math.random() * 1296).toString(36)}`; });
test.afterEach(() => fixture({ action: 'cleanup', tag }));

async function mailBody(request, email) {
  const message = await waitForEmailTo(request, email, { timeoutMs: 8000 });
  return message.text;
}

async function expectNoMail(request, email) {
  await expect(waitForEmailTo(request, email, { timeoutMs: 1500 })).rejects.toThrow(/No email/);
}

test('training-only user gets the training reminder, not the race', async ({ request }) => {
  const { email, names } = fixture({ action: 'seed', tag, mailinfo: { active_tf: 1, typ0: TYP0_T_S, type: 63, notify_type: 1 } });
  await runCron(request);
  const text = await mailBody(request, email);
  expect(text).toContain(names.T);
  expect(text).not.toContain(names.Z);
});

test('added race is filtered by typ0', async ({ request }) => {
  const { email, names } = fixture({ action: 'seed', tag, mailinfo: { active_ch: 1, ch_data: CH_ADDED, typ0: TYP0_T_S, type: 63, notify_type: 1 } });
  await runCron(request);
  const text = await mailBody(request, email);
  expect(text).toContain(names.T);
  expect(text).not.toContain(names.Z);
});

test('push-only subscriber gets no mail', async ({ request }) => {
  const { email } = fixture({ action: 'seed', tag, mailinfo: { active_news: 1, active_tf: 1, typ0: TYP0_ALL, type: 63, notify_type: 2 } });
  await runCron(request);
  await expectNoMail(request, email);
});

test('existing subscriber default typ0 63 keeps all types', async ({ request }) => {
  const { email, names } = fixture({ action: 'seed', tag, mailinfo: { active_tf: 1, typ0: TYP0_ALL, type: 63, notify_type: 1 } });
  await runCron(request);
  const text = await mailBody(request, email);
  expect(text).toContain(names.T);
  expect(text).toContain(names.Z);
});

// --- notification settings form ---------------------------------------------------------------

const FORM_URL = './index.php?id=200&subid=4';
const ADMIN_URL = './index.php?id=300&subid=8';
const TYP0_LABELS = ['Závod', 'Trénink', 'Soustředění', 'Sportovní vyšetření', 'Nákup oblečení', 'Jiné'];

async function openFormAsMember(page) {
  fixture({ action: 'clear', tag });
  await loginAs(page, 'member');
  await page.goto(FORM_URL);
}

// The mailinfo row is found by id_user, so make the saved row removable by the fixture's email-based cleanup.
async function saveForm(page) {
  await page.locator('input[name="email"]').fill(`pwmi${tag}@example.test`);
  await page.locator('input[type="submit"][value="Změnit údaje"]').click();
  await page.waitForURL(/subid=4/);
}

test('member saves event types', async ({ page }) => {
  await openFormAsMember(page);
  await page.locator('#atf').check();
  const reminders = page.locator('#race_type0');
  await page.locator("a[onclick*=\"setTyp0('race_type0',false)\"]").click();
  await reminders.getByLabel('Trénink').check();
  await reminders.getByLabel('Soustředění').check();
  await saveForm(page);
  expect(fixture({ action: 'read', tag }).typ0).toBe(String(TYP0_T_S));
  // reload shows the saved selection in both the reminders and the changes sets
  await page.goto(FORM_URL);
  for (const container of ['#race_type0', '#race_type0_ch']) {
    for (const label of TYP0_LABELS) {
      const box = page.locator(container).getByLabel(label, { exact: true });
      if (label === 'Trénink' || label === 'Soustředění') await expect(box).toBeChecked();
      else await expect(box).not.toBeChecked();
    }
  }
});

test('changes section selection is stored in the same typ0 column', async ({ page }) => {
  await openFormAsMember(page);
  await page.locator('#ach').check();
  const changes = page.locator('#race_type0_ch');
  await page.locator("a[onclick*=\"setTyp0('race_type0_ch',false)\"]").click();
  await changes.getByLabel('Jiné').check();
  await saveForm(page);
  expect(fixture({ action: 'read', tag }).typ0).toBe('32');
});

test('new row defaults to all event types', async ({ page }) => {
  await openFormAsMember(page);
  for (const container of ['#race_type0', '#race_type0_ch']) {
    for (const label of TYP0_LABELS) await expect(page.locator(container).getByLabel(label, { exact: true })).toBeChecked();
  }
});

test('new row defaults to all sports', async ({ page }) => {
  await openFormAsMember(page);
  const boxes = page.locator('#race_type input[type="checkbox"]');
  await expect(boxes).toHaveCount(5);
  for (let i = 0; i < 5; i++) await expect(boxes.nth(i)).toBeChecked();
  await saveForm(page);
  expect(fixture({ action: 'read', tag }).type).toBe('31');
});

test('admin overview shows the event types of a subscription', async ({ page }) => {
  const { email } = fixture({ action: 'seed', tag, mailinfo: { typ0: TYP0_T_S } });
  await loginAs(page, 'administrator');
  await page.goto(ADMIN_URL);
  await expect(page.getByText('Typ akce', { exact: true })).toBeVisible();
  await expect(page.locator('tr:not(:has(tr))').filter({ hasText: email })).toContainText('Trénink, Soustředění');
});

// A form opened before the event types release has no typ0 fields; saving it must not reset the stored types.
test('saving an old open form without typ0 keeps the stored event types', async ({ page }) => {
  const { email } = fixture({ action: 'seed', tag, mailinfo: { active_tf: 1, typ0: TYP0_T_S, type: 63, notify_type: 1 } });
  await loginAs(page, 'member');
  const userId = fixture({ action: 'read', tag }).id_user;
  const response = await page.request.post(`./us_mailinfo_exc.php?id=${userId}`, {
    form: { email, daysbefore: '5', notify_type: '1', active_tf: '1' },
  });
  expect(response.ok()).toBe(true);
  const row = fixture({ action: 'read', tag });
  expect(row.typ0).toBe(String(TYP0_T_S));
  expect(row.daysbefore).toBe('5');
});

test('old open form without typ0 creates a new row with all event types', async ({ page }) => {
  fixture({ action: 'clear', tag });
  await loginAs(page, 'member');
  const userId = fixture({ action: 'seed', tag, mailinfo: {} }) && fixture({ action: 'read', tag }).id_user;
  fixture({ action: 'clear', tag });
  const response = await page.request.post(`./us_mailinfo_exc.php?id=${userId}`, {
    form: { email: `pwmi${tag}@example.test`, daysbefore: '3', notify_type: '1', active_tf: '1' },
  });
  expect(response.ok()).toBe(true);
  expect(fixture({ action: 'read', tag }).typ0).toBe(String(TYP0_ALL));
});
