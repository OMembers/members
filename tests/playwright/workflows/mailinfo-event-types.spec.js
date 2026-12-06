const { test, expect } = require('@playwright/test');
const { execFileSync } = require('node:child_process');
const path = require('node:path');
const { runCron } = require('../helpers/cron');
const { waitForEmailTo } = require('../helpers/mail');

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
