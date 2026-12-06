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
    const popup = page.locator('#box-popup');
    const form = popup.locator('#frmItemPreset');
    const save = popup.locator('button[form="frmItemPreset"]');
    const openDraft = async (draftTimeout: string) => {
      await panel.getByRole('button', { name: 'More Actions' }).click();
      await panel.getByRole('menuitem', { name: 'Session Timeout Preset' })
        .and(panel.locator(`[data-onclick="appMgmt/show"][data-action-route="itemPreset/create/${type}"]`)).click();
      await expect(popup.getByRole('heading', { name: /New Value/ })).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await expect(form.locator('[name="type"]')).toHaveValue(type);
      await form.locator('#selUser + .selectize-control input').click();
      await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${userId}"]`).click();
      await form.locator('[name="priority"]').fill(priority);
      await popup.locator('a[href="#presets-panel"]').click();
      await form.locator('[name="ip_address"]').fill(address);
      await form.locator('[name="timeout"]').fill(draftTimeout);
    };

    const assertSaveRequest = (request: PlaywrightRequest, draftTimeout: string) => {
      const url = new URL(request.url());
      expect(url.pathname).toBe('/index.php');
      expect(url.searchParams.getAll('r')).toEqual([saveRoute]);
      expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
      expect(Boolean(request.headers()['x-csrf'])).toBe(true);
      const payload = new URLSearchParams(request.postData() ?? '');
      for (const [key, value] of Object.entries({
        type, user_id: userId, priority, ip_address: address, timeout: draftTimeout, isAjax: '1',
      })) {
        expect(payload.getAll(key)).toEqual([value]);
      }
      expect(Boolean(payload.get('sk'))).toBe(true);
    };

    await expect(row).toHaveCount(0);
    await openDraft(timeout);
    const submittedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse(response => isSave(response.request())),
      page.waitForResponse(response => isRefresh(response.request())),
      save.click(),
    ]);
    assertSaveRequest(saved.request(), timeout);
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

    const readPreset = async () => {
      const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
      const read = await page.request.get('/index.php', {
        params: { r: `itemPreset/edit/${id}`, sk, isAjax: '1' },
      });
      expect(read.status()).toBe(200);
      const readback = await read.json();
      expect(readback).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
      return page.evaluate((html: string) => {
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
    };
    const original = { route: `itemPreset/saveEdit/${id}`, type, userId, priority, address, timeout };
    expect(await readPreset()).toEqual(original);

    await test.step('Duplicate preset Save shows the live rejection and preserves the draft', async () => {
      const rejectedTimeout = '389';
      await openDraft(rejectedTimeout);
      await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
      const attemptedAt = Date.now();
      const [rejected] = await Promise.all([
        page.waitForResponse(response => isSave(response.request())),
        save.click(),
      ]);
      assertSaveRequest(rejected.request(), rejectedTimeout);
      expect(rejected.status()).toBe(200);
      expect(await rejected.json()).toEqual({
        status: 'ERROR', description: 'Integrity constraint', data: expect.stringMatching(/\S/),
      });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText('Integrity constraint');
      await tracker.waitForQuiet(attemptedAt);
      expect(tracker.actionCount(saveRoute, attemptedAt)).toBe(1);
      expect(tracker.actionCount('itemManager/index', attemptedAt)).toBe(0);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await expect(form.locator('[name="type"]')).toHaveValue(type);
      await expect(form.locator('[name="user_id"]')).toHaveValue(userId);
      await expect(form.locator('[name="priority"]')).toHaveValue(priority);
      await expect(form.locator('[name="ip_address"]')).toHaveValue(address);
      await expect(form.locator('[name="timeout"]')).toBeVisible();
      await expect(form.locator('[name="timeout"]')).toHaveValue(rejectedTimeout);
      await expect(save).toBeVisible();
      await expect(save).toBeEnabled();
      await expect(row).toHaveAttribute('data-item-id', id);
      expect(await readPreset()).toEqual(original);
    });
  } finally {
    tracker.dispose();
  }
});
