const { defineConfig, devices } = require('@playwright/test');

const rawBaseURL = process.env.PLAYWRIGHT_BASE_URL || 'http://web:10100/members/';
const baseURL = rawBaseURL.endsWith('/') ? rawBaseURL : `${rawBaseURL}/`;
const testSuite = process.env.MEMBERS_E2E_SUITE || '';
const noOrisSuite = testSuite === 'no-oris';
const noOrisKeySuite = testSuite === 'no-oris-key';
const alternateOrisSuite = noOrisSuite || noOrisKeySuite;
const noRaceServicesSuite = testSuite === 'no-race-services';
const applicationHeaders = alternateOrisSuite || noRaceServicesSuite
  ? { 'X-Members-Autotest-Suite': testSuite }
  : undefined;
const regularTestIgnore = [
  '**/bank-connector-errors.spec.js',
  '**/oris-connector-errors.spec.js',
  '**/no-race-services.spec.js',
];
const alternateTestIgnore = [
  ...regularTestIgnore,
  '**/oris-*.spec.js',
];
const testIgnore = noRaceServicesSuite ? [] : alternateOrisSuite ? alternateTestIgnore : regularTestIgnore;
// Specs that run the daily cron (_cron_.php), which syncs every future race with an ORIS id from ORIS.
// They run one at a time before chromium so the sync never rewrites a race another spec is editing
// (e.g. ORIS 9026 moved into the future by oris-public-multistage-race-flow.spec.js).
const dailyCronSpecs = [
  '**/oris-auto-sync-flow.spec.js',
  '**/race-default-view-email.spec.js',
  '**/race-personal-filter.spec.js',
];

module.exports = defineConfig({
  testDir: './tests/playwright',
  testIgnore,
  globalSetup: alternateOrisSuite ? './tests/playwright/setup/oris-suite.js' : undefined,
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 2 : 0,
  workers: process.env.CI ? 1 : undefined,
  reporter: [
    ['list'],
    ['html', { open: 'never' }],
  ],
  use: {
    baseURL,
    extraHTTPHeaders: applicationHeaders,
    trace: 'on-first-retry',
    screenshot: 'only-on-failure',
    video: 'retain-on-failure',
  },
  projects: [
    {
      name: 'member-ensure-setup',
      testMatch: '**/member-ensure.setup.js',
    },
    ...(noRaceServicesSuite ? [] : [{
      name: 'daily-cron',
      testMatch: dailyCronSpecs,
      // One at a time: concurrent cron runs skip the ORIS sync (GET_LOCK) and miss each other's races.
      workers: 1,
      dependencies: ['member-ensure-setup'],
      use: {
        ...devices['Desktop Chrome'],
      },
    }]),
    {
      name: 'chromium',
      ...(noRaceServicesSuite ? { testMatch: '**/no-race-services.spec.js' } : {}),
      testIgnore: [
        ...testIgnore,
        '**/member-ensure.setup.js',
        ...dailyCronSpecs,
      ],
      dependencies: noRaceServicesSuite ? ['member-ensure-setup'] : ['member-ensure-setup', 'daily-cron'],
      use: {
        ...devices['Desktop Chrome'],
      },
    },
  ],
});
