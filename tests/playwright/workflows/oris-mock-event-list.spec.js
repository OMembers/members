const { test, expect } = require('@playwright/test');
const {
  callOrisApi,
  createOrisMockRace,
  setOrisMockSettings,
  updateOrisMockRace,
} = require('../helpers/oris-mock');

test.describe('Oris mock getEventList local-only mode', () => {
  test.describe.configure({ mode: 'serial' });

  test.afterAll(async ({ request }) => {
    await setOrisMockSettings(request, { eventListUpstream: true });
  });

  test('serves only stored races with Discipline, Version and sport filter', async ({ request }) => {
    // No reset here: other specs may share the mock in parallel workers.
    await setOrisMockSettings(request, { eventListUpstream: false });

    const ob = await createOrisMockRace(request, { disciplineId: '10', sportId: 'OB', name: 'List OB' });
    const lob = await createOrisMockRace(request, { disciplineId: '11', sportId: 'LOB', name: 'List LOB' });
    const obId = String(ob.race.ID);
    const lobId = String(lob.race.ID);

    const all = await callOrisApi(request, { method: 'getEventList' });
    const ids = all.body.Data.map((e) => String(e.ID));
    expect(ids).toEqual(expect.arrayContaining([obId, lobId]));
    // Local-only: every listed event is a stored mock race (ids from the mock's own range).
    expect(all.body.Data.every((e) => Number(e.ID) >= 25000)).toBe(true);

    const onlyOb = await callOrisApi(request, { method: 'getEventList', sport: '1' });
    const obItems = onlyOb.body.Data;
    expect(obItems.map((e) => String(e.ID))).toContain(obId);
    expect(obItems.map((e) => String(e.ID))).not.toContain(lobId);
    expect(obItems.every((e) => e.Sport.ID === '1')).toBe(true);
    const obItem = obItems.find((e) => String(e.ID) === obId);
    expect(obItem.Discipline.ID).toBe('10');
    const v1 = obItem.Version;
    expect(v1).toBeTruthy();

    await updateOrisMockRace(request, obId, { name: 'List OB renamed' });
    const after = await callOrisApi(request, { method: 'getEventList', sport: '1' });
    expect(after.body.Data.find((e) => String(e.ID) === obId).Version).not.toBe(v1);
  });
});
