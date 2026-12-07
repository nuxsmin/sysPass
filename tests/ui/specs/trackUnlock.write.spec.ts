// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Locator, Page } from '@playwright/test';

import { getSecurityContext } from '../src/account-manager-fixtures';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const unlockControl = '[data-onclick="track/unlock"]';
const unlockSource = 'E2E-Track-Unlock';
const staleSource = 'E2E-Track-Stale';

async function clickUnlock(page: Page, row: Locator, csrf: string, status: 'OK' | 'ERROR') {
  const control = row.locator(unlockControl);
  const id = await row.getAttribute('data-item-id');
  expect(id).toMatch(/^\d+$/);
  await expect(control).toHaveAttribute('data-action-route', 'track/unlock');
  await expect(control).toHaveAttribute('data-item-id', id!);

  const [response, refresh] = await Promise.all([
    page.waitForResponse((response) =>
      response.request().method() === 'GET'
      && new URL(response.url()).searchParams.get('r') === `track/unlock/${id}`),
    page.waitForResponse((response) =>
      response.request().method() === 'GET' && parseActionRoute(response.url()) === 'securityManager/index'),
    control.click(),
  ]);
  const query = new URL(response.url()).searchParams;
  expect(query.get('isAjax')).toBe('1');
  expect(Boolean(csrf) && response.request().headers()['x-csrf'] === csrf,
    'Unlock sends the current CSRF header').toBe(true);
  expect(response.status()).toBe(200);
  const result = await response.json();
  expect(result).toEqual({ status, description: expect.any(String), data: null });
  const feedback = status === 'OK' ? '.toast-success' : '.toast-error';
  await expect(page.locator(`#toast-container ${feedback} .toast-message`).filter({
    hasText: result.description,
  })).toBeVisible();
  expect(refresh.status()).toBe(200);
  return { id, description: result.description };
}

test('rendered Track Unlock persists and a stale row reports real rejection', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.securityManager);
    const grid = page.locator('#data-table-tblTracks');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: unlockSource });
    const unlockedDate = row.locator('td.cell-data').nth(1);
    await expect(unlockedDate).toHaveText(/^\s*$/);
    const { csrf } = await getSecurityContext(page);
    const { id } = await clickUnlock(page, row, csrf, 'OK');
    await expect(row).toHaveAttribute('data-item-id', id!);
    await expect(unlockedDate).toHaveText(/\S/);
    await expect(row.locator(unlockControl)).toHaveCount(0);

    const search = await page.request.get('/index.php', {
      headers: { 'X-CSRF': csrf },
      params: { r: 'track/search', search: unlockSource, isAjax: '1' },
    });
    expect(search.status()).toBe(200);
    const result = await search.json();
    expect(result.status).toBe('OK');
    const stored = await page.evaluate(({ html, id, unlockControl }) => {
      const document = new DOMParser().parseFromString(html, 'text/html');
      const row = document.querySelector(`tr[data-item-id="${id}"]`);
      return {
        unlockedDate: row?.querySelectorAll('td.cell-data')[1]?.textContent?.trim(),
        hasUnlockControl: Boolean(row?.querySelector(unlockControl)),
      };
    }, { html: result.data.html, id, unlockControl });
    expect(stored.unlockedDate).toBe((await unlockedDate.innerText()).trim());
    expect(stored.hasUnlockControl).toBe(false);

    const stale = grid.locator('tr[data-item-id]').filter({ hasText: staleSource });
    await expect(stale.locator(unlockControl)).toBeVisible();
    // Clear the disposable server's tracks independently, leaving the rendered row stale.
    const clear = await page.request.post('/index.php?r=track/clear', {
      headers: { 'X-CSRF': csrf },
      form: { isAjax: '1' },
    });
    expect(clear.status()).toBe(200);
    expect((await clear.json()).status).toBe('OK');
    await expect(stale.locator(unlockControl)).toBeVisible();
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const rejection = await clickUnlock(page, stale, csrf, 'ERROR');
    expect(rejection.description).toBe('Track not found');
    await expect(stale).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
  } finally {
    tracker.dispose();
  }
});
