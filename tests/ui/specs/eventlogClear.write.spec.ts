// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Page } from '@playwright/test';

import { getSecurityContext } from '../src/account-manager-fixtures';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const fixtureAction = 'e2e.eventlog.clear';

async function readFixtureEventIds(page: Page, csrf: string): Promise<string[]> {
  const response = await page.request.get('/index.php', {
    headers: { 'X-CSRF': csrf },
    params: { r: 'eventlog/search', search: fixtureAction, isAjax: '1' },
  });
  expect(response.status()).toBe(200);
  const result = await response.json();
  expect(result.status).toBe('OK');
  return page.evaluate(({ html, action }) => {
    const document = new DOMParser().parseFromString(html, 'text/html');
    return Array.from(document.querySelectorAll('tr[data-item-id]'))
      .filter((row) => row.querySelector('td:nth-child(4)')?.textContent?.trim() === action)
      .map((row) => row.getAttribute('data-item-id')!);
  }, { html: result.data.html, action: fixtureAction });
}

test('rendered Event Log clear removes the synthetic event', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.securityManager);
    const grid = page.locator('#data-table-tblEventLog');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

    const { csrf } = await getSecurityContext(page);
    const originalIds = await readFixtureEventIds(page, csrf);
    expect(originalIds).toEqual([expect.stringMatching(/^\d+$/)]);
    const fixtureRow = grid.locator(`tr[data-item-id="${originalIds[0]}"]`).filter({
      has: page.getByText(fixtureAction, { exact: true }),
    });
    await expect(fixtureRow).toBeVisible();

    const clear = panel.locator('button[data-onclick="eventlog/clear"]');
    await expect(clear).toHaveAttribute('data-action-route', 'eventlog/clear');
    await clear.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();

    const [response, refresh] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST'
        && new URL(response.url()).searchParams.get('r') === 'eventlog/clear'),
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && parseActionRoute(response.url()) === 'securityManager/index'),
      dialog.locator('#positive').click(),
    ]);
    expect(Boolean(csrf) && response.request().headers()['x-csrf'] === csrf,
      'Clear sends the current CSRF header').toBe(true);
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result).toEqual({ status: 'OK', description: expect.any(String), data: null });
    expect(result.description.trim()).not.toBe('');
    await expect(page.locator('#toast-container .toast-success .toast-message').filter({
      hasText: result.description,
    })).toBeVisible();
    expect(refresh.status()).toBe(200);
    await expect(grid).toBeVisible();
    await expect(fixtureRow).toHaveCount(0);
    expect(await readFixtureEventIds(page, csrf)).toEqual([]);
  } finally {
    tracker.dispose();
  }
});
