const { test, expect } = require('@playwright/test');
const { DEFAULT_PASSWORD, login } = require('../components/login');
const { ensureHtmlSubmission, loginAs, postFormInSession, readFormState } = require('../helpers/browser');
const { ensureClubMember, ensureMemberLogin } = require('../helpers/app-actions');
const {
  clearOrisApiLog,
  createOrisMockRace,
  createOrisMockUser,
  getOrisApiEventEntries,
  getOrisApiLog,
} = require('../helpers/oris-mock');
const {
  ensureOrisRace,
  ensureRaceParticipants,
} = require('../helpers/oris-race-workflow');
const { createWorkflowRun } = require('../helpers/workflow-runtime');

// Issue #86: saving the bulk registration form must only send to ORIS the entries whose
// ORIS-visible data changed. The browser posts only changed rows; a whole-form post (no JS)
// sends everything as before and warns the user.
const MEMBERS = [
  { reg: '9741', surname: 'Nezmeneny', name: 'Norbert', orisUserId: '719741', clubUserId: '619741', kateg: 'H21' },
  { reg: '9742', surname: 'Zmeneny', name: 'Zdenek', orisUserId: '719742', clubUserId: '619742', kateg: 'H21' },
];
const SELF_ENTRY_LOGIN = 'oris_9741';

// The ORIS mock log is global, so scope mutations to our members or the entry being edited.
function entryMutations(log, clubUserIds, entryId) {
  return log.split('\n').filter(Boolean).filter((line) => {
    if (!/ method=(createEntry|updateEntry|deleteEntry) /.test(line)) {
      return false;
    }
    const params = new URLSearchParams(line.split(' params=')[1] || '');
    return clubUserIds.includes(params.get('clubuser')) || params.get('entryid') === entryId;
  });
}

test.describe('ORIS sync of unchanged entries', () => {
  test.describe.configure({ mode: 'serial' });

  const state = {};

  test.beforeAll(async ({ request }) => {
    state.run = createWorkflowRun('oris-unchanged-entry-flow');
    for (const member of MEMBERS) {
      await createOrisMockUser(request, {
        userId: member.orisUserId,
        clubUserId: member.clubUserId,
        regNo: `ZBM${member.reg}`,
        firstName: member.name,
        lastName: member.surname,
      });
    }
    state.mockRace = await createOrisMockRace(request, {
      name: `Playwright ORIS unchanged entries ${state.run.runId}`,
      place: 'Playwright unchanged arena',
      classes: [
        { Name: 'H21', Fee: 150 },
        { Name: 'H35', Fee: 150 },
      ],
    });
    state.orisId = String(state.mockRace.race.ID);
  });

  test('members are registered and synced to ORIS', async ({ page, request }) => {
    await loginAs(page, 'clubAdmin');
    for (const member of MEMBERS) {
      const localMember = await ensureClubMember(page, {
        reg: member.reg,
        surname: member.surname,
        name: member.name,
        updateExisting: true,
      });
      if (member === MEMBERS[0]) {
        await ensureMemberLogin(page, localMember.userId, {
          login: SELF_ENTRY_LOGIN,
          password: DEFAULT_PASSWORD,
        });
      }
    }

    await page.context().clearCookies();

    await loginAs(page, 'registrar');
    state.race = await ensureOrisRace(page, state.orisId);
    state.participants = await ensureRaceParticipants(
      page, state.race.id, MEMBERS.map((m) => ({ [m.reg]: { kateg: m.kateg } })),
    );

    const entries = await getOrisApiEventEntries(request, state.orisId);
    for (const member of MEMBERS) {
      expect(entries.find((entry) => entry.RegNo === `ZBM${member.reg}`)).toBeTruthy();
    }
  });

  test('bulk form submits only changed rows', async ({ page }) => {
    await page.context().clearCookies();
    await loginAs(page, 'registrar');
    await page.goto(`./race_regs_all.php?gr_id=400&id=${state.race.id}`);
    const row = page.locator('tr').filter({ has: page.locator('td', { hasText: /^9742$/ }) });
    const katInput = row.locator('input[name^="kateg["]');
    const changedName = await katInput.getAttribute('name');
    await katInput.fill('H35');
    await katInput.fill(MEMBERS[1].kateg); // reverted - still unchanged

    const [submitted] = await Promise.all([
      page.waitForRequest((req) => req.url().includes('race_regs_all_exc.php') && req.method() === 'POST'),
      page.locator('input[type="submit"][value="Proveď změny"]').click(),
    ]);
    const body = new URLSearchParams(submitted.postData() || '');
    expect([...body.keys()].filter((key) => key.startsWith('kateg['))).toEqual([]);
    expect(body.get('only_changed')).toBe('1');

    await page.goto(`./race_regs_all.php?gr_id=400&id=${state.race.id}`);
    await page.locator(`input[name="${changedName}"]`).fill('H35');
    const [changed] = await Promise.all([
      page.waitForRequest((req) => req.url().includes('race_regs_all_exc.php') && req.method() === 'POST'),
      page.locator('input[type="submit"][value="Proveď změny"]').click(),
    ]);
    const changedBody = new URLSearchParams(changed.postData() || '');
    expect([...changedBody.keys()].filter((key) => key.startsWith('kateg['))).toEqual([changedName]);
    await page.waitForLoadState();

    // restore for the next test
    await ensureRaceParticipants(page, state.race.id, MEMBERS.map((m) => ({ [m.reg]: { kateg: m.kateg } })));
  });

  test('re-saving the bulk form sends only the changed entry to ORIS', async ({ page, request }) => {
    const clubUserIds = MEMBERS.map((m) => m.clubUserId);
    await page.context().clearCookies();
    await loginAs(page, 'registrar');

    // whole form posted (no JS row selection): everything goes to ORIS as before, with a warning
    await page.goto(`./race_regs_all.php?gr_id=400&id=${state.race.id}`);
    const form = await readFormState(page, 'form[name="form1"]');
    expect(form.fields.only_changed).toBe('0');
    await clearOrisApiLog(request);
    const posted = await postFormInSession(page, form.action, form.fields);
    expect(posted.ok).toBe(true);
    expect(posted.text).toContain('Formulář byl odeslán celý');
    const fullFormMutations = entryMutations(await getOrisApiLog(request), clubUserIds);
    expect(fullFormMutations).toHaveLength(2);
    expect(fullFormMutations.every((line) => line.includes('method=updateEntry'))).toBe(true);

    // the server still skips unchanged entries posted by the browser row selection
    await clearOrisApiLog(request);
    const selected = await postFormInSession(page, form.action, {
      ...form.fields,
      only_changed: '1',
    });
    expect(selected.ok).toBe(true);
    expect(selected.text).not.toContain('Formulář byl odeslán celý');
    expect(entryMutations(await getOrisApiLog(request), clubUserIds)).toEqual([]);

    await clearOrisApiLog(request);
    await ensureRaceParticipants(page, state.race.id, MEMBERS.map((m) => ({ [m.reg]: { kateg: m.kateg } })));
    expect(entryMutations(await getOrisApiLog(request), clubUserIds)).toEqual([]);

    // local-only fields (internal note) do not count as an ORIS change either
    await clearOrisApiLog(request);
    await ensureRaceParticipants(page, state.race.id, MEMBERS.map((m) => ({
      [m.reg]: { kateg: m.kateg, noteInternal: `internal ${state.run.runId}` },
    })));
    expect(entryMutations(await getOrisApiLog(request), clubUserIds)).toEqual([]);

    await clearOrisApiLog(request);
    await ensureRaceParticipants(page, state.race.id, [
      { [MEMBERS[0].reg]: { kateg: MEMBERS[0].kateg } },
      { [MEMBERS[1].reg]: { kateg: 'H35' } },
    ]);
    const mutations = entryMutations(await getOrisApiLog(request), clubUserIds);
    expect(mutations).toHaveLength(1);
    expect(mutations[0]).toContain('method=updateEntry');
    expect(mutations[0]).toContain(`clubuser=${MEMBERS[1].clubUserId}`);
  });

  for (const { role, member, endpoint, categoryField } of [
    { role: 'registrar', member: MEMBERS[1], endpoint: 'race_regs_1', categoryField: 'kateg' },
    { role: 'member', member: MEMBERS[0], endpoint: 'us_race_regon', categoryField: 'kat' },
  ]) {
    test(`${role} syncs an individual entry only when ORIS-visible data changes`, async ({ page, request }) => {
      const registrar = role === 'registrar';
      const { userId } = state.participants[member.reg];
      const formPath = registrar
        ? `./race_regs_1.php?gr_id=400&id=${state.race.id}&show_ed=1`
        : `./us_race_regon.php?id_zav=${state.race.id}&id_us=${userId}`;
      const categoryBefore = registrar ? 'H35' : member.kateg;
      const categoryAfter = registrar ? member.kateg : 'H35';
      const internalNote = `Individual edit ${state.run.runId}`;
      const getEntry = async () => {
        const entries = await getOrisApiEventEntries(request, state.orisId);
        const matches = entries.filter((entry) => entry.RegNo === `ZBM${member.reg}`);
        expect(matches).toHaveLength(1);
        return matches[0];
      };
      const originalEntry = await getEntry();
      expect(originalEntry.ClassDesc).toBe(categoryBefore);

      const readEntryForm = async () => {
        await page.goto(formPath);
        if (registrar) {
          await page.locator('select[name="user_id"]').selectOption(userId);
        }
        return readFormState(page, 'form[name="form1"]');
      };

      await (registrar ? loginAs(page, role) : login(page, SELF_ENTRY_LOGIN));
      const form = await readEntryForm();
      expect(form.fields[categoryField]).toBe(categoryBefore);
      expect(new URL(form.action, page.url()).pathname.split('/').pop()).toBe(`${endpoint}_exc.php`);

      const readMutations = async () => entryMutations(
        await getOrisApiLog(request), [member.clubUserId], String(originalEntry.ID),
      );
      const previousMutations = new Set(await readMutations());
      const newMutations = async () => (await readMutations()).filter((line) => !previousMutations.has(line));

      await test.step('unchanged save skips ORIS', async () => {
        ensureHtmlSubmission(await postFormInSession(page, form.action, form.fields), 'Save unchanged entry');
        expect(await getEntry()).toMatchObject({ ID: originalEntry.ID, ClassDesc: categoryBefore });
        expect(await newMutations()).toEqual([]);
      });

      await test.step('internal note saves locally and skips ORIS', async () => {
        ensureHtmlSubmission(await postFormInSession(page, form.action, {
          ...form.fields, pozn2: internalNote,
        }), 'Save internal note');
        expect((await readEntryForm()).fields.pozn2).toBe(internalNote);
        expect(await getEntry()).toMatchObject({ ID: originalEntry.ID, ClassDesc: categoryBefore });
        expect(await newMutations()).toEqual([]);
      });

      await test.step('category change updates the existing ORIS entry once', async () => {
        ensureHtmlSubmission(await postFormInSession(page, form.action, {
          ...form.fields, pozn2: internalNote, [categoryField]: categoryAfter,
        }), 'Save changed category');
        expect((await readEntryForm()).fields[categoryField]).toBe(categoryAfter);
        expect(await getEntry()).toMatchObject({ ID: originalEntry.ID, ClassDesc: categoryAfter });
        await expect.poll(newMutations).toEqual([expect.stringContaining('method=updateEntry')]);
      });
    });
  }
});
