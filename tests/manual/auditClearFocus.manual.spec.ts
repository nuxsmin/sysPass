// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { ActionTracker } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('Audit Clear returns focus to the invoking button on dismissal', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.securityManager);
  } finally {
    tracker.dispose();
  }

  const clears: string[] = [];
  page.on('request', request => {
    const route = new URL(request.url()).searchParams.get('r');
    if (route === 'eventlog/clear' || route === 'track/clear') clears.push(route);
  });
  const dialog = page.locator('dialog.sp-confirmation');
  const cancel = dialog.locator('#negative');
  for (const theme of ['light', 'dark']) {
    await page.locator('body.sp-app').evaluate((body, value) => { body.dataset.theme = value; }, theme);
    for (const area of ['eventlog', 'track']) {
      const clear = page.locator(`button[data-onclick="${area}/clear"]`);
      const panel = await clear.locator('xpath=ancestor::*[@role="tabpanel"][1]').getAttribute('id');
      await page.locator(`[role="tab"][aria-controls="${panel}"]`).click();
      const filter = page.locator(`form[data-action-route="${area}/search"] input[name=search]`);
      await filter.fill('audit-no-match');
      const search = page.waitForResponse(response =>
        new URL(response.url()).searchParams.get('r') === area + '/search');
      await page.locator(`button[data-onclick="${area}/refresh"]`).click();
      const response = await search;
      expect(response.status()).toBe(200);
      expect((await response.json()).status).toBe('OK');

      for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const method of ['pointer', 'keyboard']) {
          if (method === 'pointer') await clear.click();
          else await clear.press('Enter');
          await expect(cancel).toBeFocused();
          if (method === 'pointer') await cancel.click();
          else await page.keyboard.press('Escape');
          await expect(dialog).toBeHidden();
          const scenario = [theme, area, width, method].join(' ');
          await expect.soft(clear, scenario).toBeFocused({ timeout: 1000 });
          await expect(filter).toHaveValue('audit-no-match');
          await expect(page.locator('.toast-error')).toHaveCount(0);
          expect(clears).toEqual([]);
        }
      }
    }
  }
});
