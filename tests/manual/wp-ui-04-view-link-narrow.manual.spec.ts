// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('managed View Link shows localized lifetime visits at desktop and narrow widths in both themes', async ({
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
    await page.addStyleTag({
      content: '#frmPublickLink tr:nth-child(8) .valField, '
        + '#frmPublickLink tr:has(.valField > a[target="_blank"]) .valField { visibility: hidden !important; }',
    });
    const detail = page.waitForResponse(response => parseActionRoute(response.url()) === 'publicLink/view');
    await row.locator('[data-action-route="publicLink/view"]').click();
    const response = await detail;
    expect(response.status()).toBe(200);
    expect((await response.json()).status).toBe('OK');

    const lifetime = dialog.locator('tr').filter({
      has: page.locator('td.descField').filter({ hasText: /^Besuche insgesamt$/ }),
    });
    const current = dialog.locator('tr').filter({
      has: page.locator('td.descField').filter({ hasText: /^Besuche$/ }),
    });
    const accountField = dialog.locator('#accountId + .selectize-control > .selectize-input');
    const accountValue = accountField.locator('[data-value]');
    await expect(accountValue).toContainText(FIXTURE.names.parentAccount);

    for (const mode of ['light', 'dark'] as const) {
      await page.evaluate(value => (0, eval)('sysPassApp').theme.setAppearanceMode(value), mode);
      const body = page.locator('body.sp-app');
      await expect(body).toHaveAttribute('data-theme', mode);
      await expect(body).toHaveCSS('color-scheme', mode);

      for (const width of [1440, 390, 320]) {
        await page.setViewportSize({ width, height: width === 1440 ? 900 : 700 });
        const scenario = `German View Link, ${mode}, ${width} CSS pixels`;
        await expect(current.locator('td.descField')).toBeVisible();
        await expect(current.locator('td.valField')).toHaveText(`0 / ${limit}`, { useInnerText: true });
        await expect(lifetime.locator('td.descField')).toBeVisible();
        await expect(lifetime.locator('td.valField')).toHaveText('0', { useInnerText: true });
        await lifetime.scrollIntoViewIfNeeded();
        await expect.soft(current, scenario).toBeInViewport({ ratio: 0.99 });
        await expect.soft(lifetime, scenario).toBeInViewport({ ratio: 0.99 });

        const lastRow = dialog.locator('.popup-data > tbody > tr').last();
        await lastRow.scrollIntoViewIfNeeded();
        await expect.soft(lastRow, `${scenario}: last metadata row`).toBeInViewport({ ratio: 0.99 });

        const geometry = await dialog.evaluate(element => {
          const box = element.getBoundingClientRect();
          const overlay = element.closest('.mfp-wrap');
          const overflowingRows = Array.from(element.querySelectorAll('.popup-data > tbody > tr'))
            .flatMap(row => {
              const label = row.querySelector('td.descField')?.textContent?.trim();
              const value = row.querySelector('td.valField');
              const overflow = value ? value.scrollWidth - value.clientWidth : 0;
              return label && overflow > 0 ? [{ label, overflow }] : [];
            });
          return {
            viewport: window.innerWidth,
            left: box.left,
            right: box.right,
            dialogOverflow: element.scrollWidth - element.clientWidth,
            overlayOverflow: overlay ? overlay.scrollWidth - overlay.clientWidth : null,
            overflowingRows,
          };
        });
        console.log(JSON.stringify({ scenario, current: `0 / ${limit}`, lifetime: 0, ...geometry }));
        expect.soft(geometry.viewport, scenario).toBe(width);
        expect.soft(geometry.left, scenario).toBeGreaterThanOrEqual(0);
        expect.soft(geometry.right, scenario).toBeLessThanOrEqual(width);
        expect.soft(geometry.dialogOverflow, `${scenario}: dialog horizontal overflow`).toBe(0);
        expect.soft(geometry.overlayOverflow, `${scenario}: modal horizontal overflow`).toBe(0);
        expect.soft(geometry.overflowingRows, `${scenario}: overflowing metadata rows`).toEqual([]);
        const accountOverflow = await accountField.evaluate(element => element.scrollWidth - element.clientWidth);
        expect.soft(accountOverflow, `${scenario}: clipped selected account`).toBe(0);
      }
    }
  } finally {
    tracker.dispose();
    expect(publicVisitAttempts).toBe(0);
  }
});
