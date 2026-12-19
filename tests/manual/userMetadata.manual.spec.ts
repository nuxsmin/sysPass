// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('View User distinguishes empty metadata from zero logins across tabs', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.accessManager);
    const id = FIXTURE.ids.users.restricted;
    const read = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === `user/view/${id}`);
    await page.locator(`#data-table-tblUsers tr[data-item-id="${id}"] [data-action-route="user/view"]`).click();
    const response = await read;
    expect(response.status()).toBe(200);
    expect((await response.json()).status).toBe('OK');
    const popup = page.locator('#box-popup');
    const email = popup.locator('#email');
    const details = popup.locator('#details-panel');
    const value = (label: string) => details.locator('tr').filter({
      has: page.getByText(label, { exact: true }),
    }).locator('td.valField');
    await expect(popup.locator('[type="submit"]')).toHaveCount(0);
    for (const theme of ['light', 'dark'] as const) {
      await page.emulateMedia({ colorScheme: theme });
      await page.locator('body.sp-app').evaluate((body, mode) => body.setAttribute('data-theme', mode), theme);
      await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', theme);
      for (const width of [1440, 320]) {
        await page.setViewportSize({ width, height: width === 320 ? 700 : 900 });
        await expect(email).toBeVisible();
        await expect(email).not.toBeEditable();
        await expect(email).toHaveValue('');
        await expect(email).toHaveAttribute('placeholder', '—');
        expect(await email.evaluate(input => input.matches(':placeholder-shown'))).toBe(true);
        await popup.locator('a[href="#details-panel"]').click();
        await expect(details).toBeVisible();
        await expect(value('Logins')).toHaveText('0');
        await expect(value('Last login')).toHaveText('—');
        await expect(value('Used in')).toHaveText('—');
        await expect(value('User master password updated (UTC)')).toHaveText(/\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}/);
        expect(await details.evaluate(panel => panel.scrollWidth <= panel.clientWidth + 1)).toBe(true);
        await popup.locator('a[href="#user-panel"]').click();
        await expect(email).toHaveValue('');
      }
    }
  } finally {
    tracker.dispose();
  }
});
