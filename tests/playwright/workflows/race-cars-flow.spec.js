const { test, expect } = require('@playwright/test');
const { loginAs } = require('../helpers/browser');
const { createRace } = require('../helpers/app-actions');
const {
  addUtcDays,
  createWorkflowRun,
  formatCzDate,
} = require('../helpers/workflow-runtime');

// Per-event cars (transport type 4). Tasks 4 and 6 extend this serial flow via `state`.
const state = {};

test.describe.serial('Race cars flow', () => {
  test.beforeAll(async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    try {
      const run = createWorkflowRun('race-cars-flow');
      await loginAs(page, 'registrar');
      state.run = run;
      state.race = await createRace(page, {
        name: `PW cars ${run.runId}`,
        date: formatCzDate(addUtcDays(new Date(), 14)),
        categories: 'H21;D21',
        transport: '4',
        entryDate1: formatCzDate(addUtcDays(new Date(), 3)),
      });
    } finally {
      await context.close();
    }
  });

  test('race with transport 4 shows car link', async ({ page }) => {
    await loginAs(page, 'member');
    await page.goto('./index.php?id=200&subid=2');
    const link = page.locator(`a[title="Auta"][href*="race_cars.php?id_zav=${state.race.id}"]`);
    await expect(link.first()).toBeVisible();
  });

  test('race edit form has transport 4 selected', async ({ page }) => {
    await loginAs(page, 'registrar');
    await page.goto(`./race_edit.php?id=${state.race.id}`);
    await expect(page.locator('input[name="transport"][value="4"]')).toBeChecked();
  });
});
