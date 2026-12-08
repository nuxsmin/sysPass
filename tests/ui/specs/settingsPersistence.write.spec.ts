// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { test, expect } from '../src/session';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

test('configuration and preference saves preserve settings and layout', async ({
  sessionPage: { page, context, session },
  isolatedPage,
}) => {
  test.setTimeout(120_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
    await page.setViewportSize({ width: 375, height: 900 });
    const configTabs = page.locator('#content [data-tab-set]');
    const configRow = configTabs.locator('#frmConfig .sp-cfg-row').first();
    const originalTabsId = await configTabs.evaluate(element => element.id);
    const assertStackedRow = async (): Promise<void> => {
      const box = await configRow.evaluate(row => {
        const label = row.querySelector('.sp-cfg-label')?.getBoundingClientRect();
        const control = row.querySelector('.sp-cfg-control')?.getBoundingClientRect();
        return {
          display: getComputedStyle(row).display,
          labelBottom: label?.bottom ?? 0,
          controlTop: control?.top ?? 0,
        };
      });
      expect(box.display).toBe('grid');
      expect(box.labelBottom).toBeLessThanOrEqual(box.controlTop + 1);
    };
    await assertStackedRow();
    const theme = page.locator('#sel-sitetheme');
    const themeValue = await theme.inputValue();
    const debug = page.getByRole('checkbox', { name: 'Enable debug' });
    const originalDebug = await debug.isChecked();
    await debug.focus();
    await debug.press('Space');
    const configResponse = page.waitForResponse(r => r.request().method() === 'POST' && parseActionRoute(r.url()) === 'configGeneral/save');
    await page.locator('button[form="frmConfig"]').click();
    const configSaved = await configResponse;
    const configFields = new URLSearchParams(configSaved.request().postData() ?? '');
    expect(configFields.get('site_theme')).toBe(themeValue);
    expect(configFields.get('site_lang')).toBeTruthy();
    expect((await configSaved.json()).status).toBe('OK');
    await expect(configTabs).not.toHaveAttribute('id', originalTabsId);
    await expect(configTabs.getByRole('tab', { selected: true })).toHaveCount(1);
    await expect(configTabs.locator('#frmConfig')).toBeVisible();
    await assertStackedRow();
    await expect(debug).toBeChecked({ checked: !originalDebug });
    expect(await page.locator('#sel-sitetheme').inputValue()).toBe(themeValue);

    await page.setViewportSize({ width: 1280, height: 720 });
    await page.locator('#users-menu-lower-right').click();
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.userSettingsManager);
    const preference = page.locator('#account_link');
    const original = await preference.isChecked();
    await preference.focus();
    await preference.press('Space');
    const pageErrors: string[] = [];
    page.on('pageerror', error => pageErrors.push(error.message));
    const reload = page.waitForEvent('framenavigated', frame => frame === page.mainFrame());
    const prefsResponse = page.waitForResponse(r => r.request().method() === 'POST' && parseActionRoute(r.url()) === 'userSettingsGeneral/save');
    await page.locator('button[form="frmPreferences"]').click();
    const saved = await prefsResponse;
    expect(new URLSearchParams(saved.request().postData() ?? '').has('account_link')).toBe(!original);
    expect(saved.ok()).toBe(true);
    const result = await saved.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBeTruthy();
    await expect(page.locator('#toast-container .toast-success')
      .getByText(result.description, { exact: true })).toBeVisible();
    await reload;
    await expect(page.locator('#content')).toBeVisible();
    expect(pageErrors).toEqual([]);

    // The settings view reads session preferences, so sign in again without
    // the writer's cookies to read the preferences loaded from storage.
    const readTracker = new ActionTracker(isolatedPage.page, isolatedPage.context, { sessionEstablished: false });
    try {
      await openSeededShell(isolatedPage.page, readTracker, { cookies: [], authenticated: false });
      await isolatedPage.page.locator('#users-menu-lower-right').click();
      await navigateTierBIndex(isolatedPage.page, readTracker, TIER_B_INDEX_CASES.userSettingsManager);
      await expect(isolatedPage.page.locator('#frmPreferences #account_link')).toBeChecked({ checked: !original });
    } finally {
      readTracker.dispose();
    }
  } finally {
    tracker.dispose();
  }
});
