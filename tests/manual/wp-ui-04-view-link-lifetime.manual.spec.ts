// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('managed View Link shows localized lifetime visits in both themes', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(60_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  let publicVisitAttempts = 0;
  await context.route(
    url => parseActionRoute(url.href) === 'account/viewLink' || url.pathname.includes('/account/viewLink/'),
    async route => {
      publicVisitAttempts++;
      await route.abort();
    },
  );
  const grid = page.locator('#data-table-tblLinks');
  const dialog = page.locator('#box-popup:has(#frmPublickLink)');
  const accessManager = TIER_B_INDEX_CASES.accessManager;
  const openLinks = async () => {
    const pending = page.waitForResponse(response => parseActionRoute(response.url()) === accessManager.route);
    await page.locator(accessManager.trigger).first().click();
    expect((await pending).status()).toBe(200);
    const panel = grid.locator('xpath=ancestor::*[@role="tabpanel"][1]');
    await page.locator(`[data-tab-list] [aria-controls="${await panel.getAttribute('id')}"]`).click();
    await expect(grid).toBeVisible();
    return panel;
  };

  try {
    await page.setViewportSize({ width: 1440, height: 900 });
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
    await page.getByRole('tab', { name: 'Accounts', exact: true }).click();
    const configSave = page.waitForResponse(response => parseActionRoute(response.url()) === 'configAccount/save');
    await page.locator('#frmAccounts #publiclinks_enabled-label').click();
    await page.locator('button[form="frmAccounts"][type="submit"]').click();
    expect((await (await configSave).json()).status).toBe('OK');

    const panel = await openLinks();
    await expect(grid.getByRole('columnheader', { name: 'Visits (current / limit / lifetime)' })).toBeVisible();
    await panel.locator('[data-action-route="publicLink/create"]').click();
    await expect(dialog.locator('#accountId + .selectize-control')).toBeVisible();
    await dialog.locator('#accountId').evaluate((element, value) => {
      (element as HTMLSelectElement & { selectize: { setValue(value: string): void } })
        .selectize.setValue(String(value));
    }, FIXTURE.ids.accounts.parent);
    const linkSave = page.waitForResponse(response => parseActionRoute(response.url()) === 'publicLink/saveCreate');
    await dialog.locator('button[form="frmPublickLink"][type="submit"]').click();
    expect((await (await linkSave).json()).status).toBe('OK');
    await expect(dialog).toHaveCount(0);

    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const preferences = await page.request.post('/index.php?r=userSettingsGeneral/save', {
      headers: { 'X-CSRF': security.csrf },
      form: { userlang: 'de_DE', usertheme: 'material-blue', sk: security.sk, isAjax: '1' },
    });
    expect((await preferences.json()).status).toBe('OK');
    await page.goto('/index.php', { waitUntil: 'domcontentloaded' });
    await openLinks();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: FIXTURE.names.parentAccount });
    const counters = row.locator('td').filter({ hasText: /^0\/\d+\/0$/ });
    await expect(counters).toHaveCount(1);
    const limit = (await counters.innerText()).split('/')[1];
    const heading = grid.getByRole('columnheader', { name: 'Besuche (aktuell / Limit / insgesamt)' });
    const setTheme = async (mode: 'light' | 'dark') => {
      await page.evaluate(value => (0, eval)('sysPassApp').theme.setAppearanceMode(value), mode);
      const body = page.locator('body.sp-app');
      await expect(body).toHaveAttribute('data-theme', mode);
      await expect(body).toHaveCSS('color-scheme', mode);
    };
    const sizes = [{ width: 1440, height: 900 }, { width: 320, height: 700 }];
    for (const mode of ['light', 'dark'] as const) {
      await setTheme(mode);
      for (const size of sizes) {
        await page.setViewportSize(size);
        for (const cell of [heading, counters]) {
          await cell.scrollIntoViewIfNeeded();
          await expect(cell).toBeInViewport();
          expect(await cell.evaluate(element => element.scrollWidth <= element.clientWidth + 1)).toBe(true);
        }
      }
    }
    await page.setViewportSize(sizes[0]);
    await page.addStyleTag({
      content: '#frmPublickLink tr:nth-child(8) .valField, '
        + '#frmPublickLink tr:has(.valField > a[target="_blank"]) .valField { visibility: hidden !important; }',
    });
    const detail = page.waitForResponse(response => parseActionRoute(response.url()) === 'publicLink/view');
    await row.locator('[data-action-route="publicLink/view"]').click();
    const response = await detail;
    expect(response.status()).toBe(200);
    expect((await response.json()).status).toBe('OK');

    for (const mode of ['light', 'dark'] as const) {
      await setTheme(mode);
      const lifetime = dialog.locator('tr').filter({
        has: page.locator('td.descField').filter({ hasText: /^Besuche insgesamt$/ }),
      });
      const current = dialog.locator('tr').filter({
        has: page.locator('td.descField').filter({ hasText: /^Besuche$/ }),
      });
      for (const size of sizes) {
        await page.setViewportSize(size);
        await expect(lifetime.locator('td.descField')).toBeVisible();
        await expect(lifetime.locator('td.valField')).toHaveText('0', { useInnerText: true });
        await expect(current.locator('td.descField')).toBeVisible();
        await expect(current.locator('td.valField')).toHaveText(`0 / ${limit}`, { useInnerText: true });
        for (const cell of [current, lifetime]) {
          await cell.scrollIntoViewIfNeeded();
          await expect(cell).toBeInViewport();
        }
      }
      console.log(`German managed View Link in ${mode}: current 0 / ${limit}, lifetime 0`);
    }
  } finally {
    tracker.dispose();
    expect(publicVisitAttempts).toBe(0);
  }
});
