const { test, expect } = require('@playwright/test');
const { loginAs } = require('./helpers/browser');
const { ensureClubMembers, ensureMemberLogin, setMemberSmallManager } = require('./helpers/app-actions');
const { getCurrentUser } = require('./helpers/api');
const { DEFAULT_PASSWORD } = require('./constants/auth');
const { TEST_USERS } = require('./constants/users');

test('prepare shared members and small manager', async ({ page, browser }) => {
  await loginAs(page, 'clubAdmin');

  const [member, managedMember] = await ensureClubMembers(page, ['7203', '1005'], {
    requireUnique: true,
  });

  expect(member.userId).toBeTruthy();
  await ensureMemberLogin(page, managedMember.userId, {
    login: 'tnov_5_2', password: DEFAULT_PASSWORD,
  });
  const smallManager = await getCurrentUser(browser, TEST_USERS.smallManager);
  const managerContext = await browser.newContext();
  try {
    const managerPage = await managerContext.newPage();
    await loginAs(managerPage, 'manager');
    await setMemberSmallManager(managerPage, managedMember.userId, smallManager.user_id);
  } finally {
    await managerContext.close();
  }
});
