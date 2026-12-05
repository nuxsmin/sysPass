// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest } from '@playwright/test';

import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('New Field Save creates a custom field definition and reads it back', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E FIELD CREATE ${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  const help = 'Synthetic custom field instructions';
  const moduleId = '101';
  const saveRoute = 'customField/saveCreate';
  const isSave = (request: PlaywrightRequest) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute;
  let saves = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (isSave(request)) saves++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: name });
    await expect(row).toHaveCount(0);
    await panel.locator('[data-onclick="appMgmt/show"][data-action-route="customField/create"]').click();
    const form = page.locator('#box-popup #frmCustomFields');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await form.locator('[name="name"]').fill(name);
    await form.locator('[name="help"]').fill(help);
    await form.locator('#sel-module + .selectize-control input').click();
    await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${moduleId}"]`).click();
    await form.locator('#sel-type + .selectize-control input').click();
    const typeOption = page.locator('.selectize-dropdown:visible [data-selectable]').first();
    const typeId = await typeOption.getAttribute('data-value') ?? '';
    expect(typeId).toMatch(/^[1-9]\d*$/);
    await typeOption.click();
    await form.locator('label[for="required"]').click();
    await form.locator('label[for="encrypted"]').click();
    await expect(form.locator('[name="required"]')).toBeChecked();
    await expect(form.locator('[name="encrypted"]')).toBeChecked();

    page.on('request', onRequest);
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index'),
      page.locator('button[form="frmCustomFields"]').click(),
    ]);
    const request = saved.request();
    expect(new URL(request.url()).pathname).toBe('/index.php');
    expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
    expect(Boolean(request.headers()['x-csrf'])).toBe(true);
    const payload = new URLSearchParams(request.postData() ?? '');
    const expectedPayload = { name, help, module: moduleId, type: typeId, required: 'on', encrypted: 'on', isAjax: '1' };
    for (const [key, value] of Object.entries(expectedPayload)) {
      expect(payload.getAll(key)).toEqual([value]);
    }
    expect(Boolean(payload.get('sk'))).toBe(true);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Field added', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect(row).toHaveCount(1);
    await expect(row.locator('td.cell-data').first()).toHaveText(name);
    const id = await row.getAttribute('data-item-id') ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);

    const read = await page.request.get('/index.php', {
      params: { r: `customField/edit/${id}`, sk, isAjax: '1' },
    });
    expect(read.status()).toBe(200);
    const readback = await read.json();
    expect(readback).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
    const definition = await page.evaluate((html: string) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const form = doc.querySelector('#frmCustomFields');
      return {
        route: form?.getAttribute('data-action-route'),
        name: form?.querySelector<HTMLInputElement>('[name="name"]')?.value,
        help: form?.querySelector<HTMLInputElement>('[name="help"]')?.value,
        module: form?.querySelector<HTMLSelectElement>('[name="module"]')?.value,
        type: form?.querySelector<HTMLSelectElement>('[name="type"]')?.value,
        required: form?.querySelector<HTMLInputElement>('[name="required"]')?.checked,
        encrypted: form?.querySelector<HTMLInputElement>('[name="encrypted"]')?.checked,
      };
    }, readback.data.html);
    expect(definition).toEqual({
      route: `customField/saveEdit/${id}`, name, help, module: moduleId, type: typeId, required: true, encrypted: true,
    });
    expect(saves).toBe(1);
  } finally {
    page.off('request', onRequest);
    tracker.dispose();
  }
});
