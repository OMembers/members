const { test, expect } = require('@playwright/test');
const { TEST_USERS } = require('./constants/users');
const { getCurrentUser, getRaceDetail } = require('./helpers/api');
const { loginAs, postFormInSession } = require('./helpers/browser');
const { createRace } = require('./helpers/app-actions');
const {
  addUtcDays,
  createWorkflowRun,
  formatCzDate,
} = require('./helpers/workflow-runtime');

// Issue #103: a small manager may enter / change / cancel race entries via race_regs_1_exc.php
// only for themself and their own members (chief_id); registrar and manager may enter anyone.

const SMALL_MANAGER_GROUP_ID = 600;
const REGISTRATOR_GROUP_ID = 400;

function regsAction(raceId, groupId) {
  return `./race_regs_1_exc.php?gr_id=${groupId}&id=${raceId}&show_ed=0`;
}

function entryFields(userId, kateg = 'H21') {
  return {
    user_id: String(userId),
    kateg,
    pozn: '',
    pozn2: '',
  };
}

async function withRole(browser, role, callback) {
  const context = await browser.newContext();
  const page = await context.newPage();
  try {
    await loginAs(page, role);
    await page.goto('./');
    return await callback(page);
  } finally {
    await context.close();
  }
}

function entryOf(detail, userId) {
  return detail.everyone.find((entry) => entry.user_id === userId);
}

test.describe('Small manager race entry authorization', () => {
  test.describe.configure({ mode: 'serial' });

  const state = {};

  test.beforeAll(async ({ browser }) => {
    state.run = createWorkflowRun('race-coach-entry-auth');
    state.coach = await getCurrentUser(browser, TEST_USERS.smallManager);
    // tnov_5 has chief_id = tnov_4 in the autotest data, tnov_3 has no chief
    state.ownMember = await getCurrentUser(browser, TEST_USERS.member);
    state.foreign = await getCurrentUser(browser, TEST_USERS.clubAdmin);

    const today = new Date();
    state.race = await withRole(browser, 'registrar', (page) => createRace(page, {
      name: `Playwright coach entry auth ${state.run.runId}`,
      date: formatCzDate(addUtcDays(today, 10)),
      entryDate1: formatCzDate(addUtcDays(today, 5)),
      eventType: 'T',
      categories: 'H21;D21;',
    }));
  });

  test('small manager cannot enter a member who is not theirs', async ({ browser }) => {
    await withRole(browser, 'smallManager', async (page) => {
      const result = await postFormInSession(
        page,
        regsAction(state.race.id, SMALL_MANAGER_GROUP_ID),
        entryFields(state.foreign.user_id),
      );
      expect(result.url).toContain('error.php?code=21');
    });

    expect(entryOf(await getRaceDetail(browser, state.race.id), state.foreign.user_id)).toBeUndefined();
  });

  test('small manager can enter themself and their own member', async ({ browser }) => {
    await withRole(browser, 'smallManager', async (page) => {
      for (const userId of [state.coach.user_id, state.ownMember.user_id]) {
        const result = await postFormInSession(
          page,
          regsAction(state.race.id, SMALL_MANAGER_GROUP_ID),
          entryFields(userId),
        );
        expect(result.url).not.toContain('error.php');
      }
    });

    const detail = await getRaceDetail(browser, state.race.id);
    expect(entryOf(detail, state.coach.user_id)?.category).toBe('H21');
    expect(entryOf(detail, state.ownMember.user_id)?.category).toBe('H21');
  });

  test('small manager cannot change or cancel an entry of a member who is not theirs', async ({ browser }) => {
    await withRole(browser, 'registrar', async (page) => {
      const result = await postFormInSession(
        page,
        regsAction(state.race.id, REGISTRATOR_GROUP_ID),
        entryFields(state.foreign.user_id),
      );
      expect(result.url).not.toContain('error.php');
    });
    expect(entryOf(await getRaceDetail(browser, state.race.id), state.foreign.user_id)?.category).toBe('H21');

    await withRole(browser, 'smallManager', async (page) => {
      const change = await postFormInSession(
        page,
        regsAction(state.race.id, SMALL_MANAGER_GROUP_ID),
        entryFields(state.foreign.user_id, 'D21'),
      );
      expect(change.url).toContain('error.php?code=21');

      const cancel = await postFormInSession(
        page,
        regsAction(state.race.id, SMALL_MANAGER_GROUP_ID),
        entryFields(state.foreign.user_id, ''),
      );
      expect(cancel.url).toContain('error.php?code=21');
    });

    expect(entryOf(await getRaceDetail(browser, state.race.id), state.foreign.user_id)?.category).toBe('H21');
  });

  test('small manager can still cancel their own member\'s entry', async ({ browser }) => {
    await withRole(browser, 'smallManager', async (page) => {
      const cancel = await postFormInSession(
        page,
        regsAction(state.race.id, SMALL_MANAGER_GROUP_ID),
        entryFields(state.ownMember.user_id, ''),
      );
      expect(cancel.url).not.toContain('error.php');
    });

    expect(entryOf(await getRaceDetail(browser, state.race.id), state.ownMember.user_id)).toBeUndefined();
  });
});
