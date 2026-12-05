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
    {
      // fin-settings.spec.js changes the global km rate (fin_km_rate); it runs before chromium
      // so it never overlaps with race-cars-flow.spec.js, which snapshots that rate.
      name: 'fin-settings',
      testMatch: '**/fin-settings.spec.js',
      use: {
        ...devices['Desktop Chrome'],
      },
    },
    {
      name: 'chromium',
      ...(noRaceServicesSuite ? { testMatch: '**/no-race-services.spec.js' } : {}),
      testIgnore: [
        ...testIgnore,
        '**/member-ensure.setup.js',
        '**/fin-settings.spec.js',
      ],
      dependencies: ['member-ensure-setup', 'fin-settings'],
      use: {
        ...devices['Desktop Chrome'],
      },
    },
  ],
});
