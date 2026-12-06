// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('New Session Timeout Preset Save creates a preset and reads it back', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const saveRoute = 'itemPreset/saveCreate';
  const type = 'session.timeout';
  const userId = String(FIXTURE.ids.users.demo);
  const priority = '127';
  const address = '192.0.2.84/255.255.255.255';
  const timeout = '347';
  const isSave = (request: PlaywrightRequest) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute;
  const isRefresh = (request: PlaywrightRequest) =>
    request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index';

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblItemPreset');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    const tab = page.locator('[data-tab-list]').getByRole('tab', { name: 'Preset Values', exact: true });
    await tab.click();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: type }).filter({
      has: page.locator('td.cell-data', { hasText: new RegExp(`^${priority}$`) }),
    });
    await expect(row).toHaveCount(0);
    await panel.getByRole('button', { name: 'More Actions' }).click();
    await panel.getByRole('menuitem', { name: 'Session Timeout Preset' })
      .and(panel.locator(`[data-onclick="appMgmt/show"][data-action-route="itemPreset/create/${type}"]`)).click();
    const popup = page.locator('#box-popup');
    const form = popup.locator('#frmItemPreset');
    await expect(popup.getByRole('heading', { name: /New Value/ })).toBeVisible();
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await expect(form.locator('[name="type"]')).toHaveValue(type);
    await form.locator('#selUser + .selectize-control input').click();
    await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${userId}"]`).click();
    await form.locator('[name="priority"]').fill(priority);
    await popup.locator('a[href="#presets-panel"]').click();
    await form.locator('[name="ip_address"]').fill(address);
    await form.locator('[name="timeout"]').fill(timeout);

    const submittedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse(response => isSave(response.request())),
      page.waitForResponse(response => isRefresh(response.request())),
      popup.locator('button[form="frmItemPreset"]').click(),
    ]);
    const request = saved.request();
    expect(new URL(request.url()).pathname).toBe('/index.php');
    expect(new URL(request.url()).searchParams.getAll('r')).toEqual([saveRoute]);
    expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
    expect(Boolean(request.headers()['x-csrf'])).toBe(true);
    const payload = new URLSearchParams(request.postData() ?? '');
    for (const [key, value] of Object.entries({
      type, user_id: userId, priority, ip_address: address, timeout, isAjax: '1',
    })) {
      expect(payload.getAll(key)).toEqual([value]);
    }
    expect(Boolean(payload.get('sk'))).toBe(true);
    expect(saved.status()).toBe(200);
    expect(await saved.json()).toEqual({ status: 'OK', description: 'Value created', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Value created');
    await expect(popup).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.getAll('tabIndex')).toEqual([tabIndex]);
    await expect(tab).toHaveAttribute('aria-selected', 'true');
    await expect(row).toBeVisible();
    const id = await row.getAttribute('data-item-id') ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);
    await tracker.waitForQuiet(submittedAt);
    expect(tracker.actionCount(saveRoute, submittedAt)).toBe(1);
    expect(tracker.actionCount('itemManager/index', submittedAt)).toBe(1);

    const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
    const read = await page.request.get('/index.php', {
      params: { r: `itemPreset/edit/${id}`, sk, isAjax: '1' },
    });
    expect(read.status()).toBe(200);
    const readback = await read.json();
    expect(readback).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
    const stored = await page.evaluate((html: string) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const form = doc.querySelector('#frmItemPreset');
      return {
        route: form?.getAttribute('data-action-route'),
        type: form?.querySelector<HTMLInputElement>('[name="type"]')?.value,
        userId: form?.querySelector<HTMLSelectElement>('[name="user_id"]')?.value,
        priority: form?.querySelector<HTMLInputElement>('[name="priority"]')?.value,
        address: form?.querySelector<HTMLInputElement>('[name="ip_address"]')?.value,
        timeout: form?.querySelector<HTMLInputElement>('[name="timeout"]')?.value,
      };
    }, readback.data.html);
    expect(stored).toEqual({ route: `itemPreset/saveEdit/${id}`, type, userId, priority, address, timeout });
  } finally {
    tracker.dispose();
  }
});
