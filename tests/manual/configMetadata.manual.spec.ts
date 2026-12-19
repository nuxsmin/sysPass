// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { ActionTracker } from '../ui/src/readiness';
import { test, expect } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('configuration metadata remains readable in both themes', async ({ sessionPage }) => {
  const { page, context, session } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
  } finally {
    tracker.dispose();
  }
  for (const mode of ['light', 'dark'] as const) {
    await page.evaluate(value => (0, eval)('sysPassApp').theme.setAppearanceMode(value), mode);
    await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', mode);
    for (const size of [{ width: 1440, height: 900 }, { width: 320, height: 700 }]) {
      await page.setViewportSize(size);
      for (const [name, label] of [['Information', 'PHP script owner'], ['Encryption', 'Failed attempts / limit']]) {
        await page.getByRole('tab', { name, exact: true }).click();
        const panel = page.getByRole('tabpanel', { name, exact: true });
        const term = panel.locator('dt').filter({ hasText: label });
        const value = term.locator('xpath=following-sibling::dd[1]');
        await expect(term).toBeVisible();
        expect(await value.evaluate(el => !!el.textContent?.trim())).toBe(true);
        if (name === 'Encryption') {
          await expect(value).toHaveText('Unavailable/50');
          await expect(panel.locator('#encryption-temporary')).toContainText('Not generated');
        }
        for (const cell of [term, value]) {
          await cell.scrollIntoViewIfNeeded();
          expect(await cell.evaluate(el => {
            const rect = el.getBoundingClientRect();
            return rect.left >= 0 && rect.right <= innerWidth && rect.top >= 0 && rect.bottom <= innerHeight
              && el.scrollWidth <= el.clientWidth + 1 && el.scrollHeight <= el.clientHeight + 1;
          })).toBe(true);
        }
      }
    }
  }
});
