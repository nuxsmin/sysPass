/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import { randomUUID } from 'node:crypto';
import type { Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test, type SessionPage } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

async function openTagEdit({ page, session }: SessionPage, tracker: ActionTracker) {
  const suffix = randomUUID().slice(0, 8);
  const initialName = `E2E Tag ${suffix}`;

  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
  });
  const created = await page.request.post('/index.php?r=tag/saveCreate', {
    headers: { 'X-CSRF': security.csrf },
    form: { name: initialName, sk: security.sk, isAjax: '1' },
  });
  expect(created.status()).toBe(200);
  expect((await created.json()).status).toBe('OK');

  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
  const grid = page.locator('#data-table-tblTags');
  const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
  const panelId = await panel.getAttribute('id');
  const tabIndex = await panel.getAttribute('data-tab-index');
  expect(tabIndex).toBeTruthy();
  await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

  const row = grid.locator('tr[data-item-id]').filter({ hasText: initialName });
  await expect(row).toHaveCount(1);
  const id = await row.getAttribute('data-item-id') ?? '';
  expect(id).toMatch(/^\d+$/);
  const [opened] = await Promise.all([
    page.waitForResponse((response) =>
      response.request().method() === 'GET'
      && new URL(response.url()).searchParams.get('r') === `tag/edit/${id}`),
    row.locator('[data-onclick="appMgmt/show"][data-action-route="tag/edit"]').click(),
  ]);
  expect(opened.status()).toBe(200);

  const form = page.locator('#frmTags');
  const saveRoute = `tag/saveEdit/${id}`;
  await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
  await expect(form).toHaveAttribute('data-action-route', saveRoute);
  await expect(form.locator('[name="name"]')).toHaveValue(initialName);

  return { initialName, suffix, grid, tabIndex, id, form, saveRoute, security };
}

async function readTagName(page: SessionPage['page'], sk: string, id: string) {
  const read = await page.request.get('/index.php', {
    params: { r: `tag/edit/${id}`, sk, isAjax: '1' },
  });
  expect(read.status()).toBe(200);
  const readback = await read.json();
  expect(readback.status).toBe('OK');
  return page.evaluate((html: string) => {
    const markup = new DOMParser().parseFromString(html, 'text/html');
    return markup.querySelector<HTMLInputElement>('#frmTags [name="name"]')?.value;
  }, readback.data.html);
}

test('Tag Save refreshes the active tab and persists the renamed tag', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const { suffix, grid, tabIndex, id, form, saveRoute, security } = await openTagEdit(sessionPage, tracker);
    const updatedName = `E2E Updated Tag ${suffix}`;
    await form.locator('[name="name"]').fill(updatedName);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index'),
      page.locator('button[form="frmTags"]').click(),
    ]);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([updatedName]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Tag updated', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    const updatedRow = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(updatedRow).toContainText(updatedName);

    expect(await readTagName(page, security.sk, id)).toBe(updatedName);
  } finally {
    tracker.dispose();
  }
});

test('Tag Save shows a duplicate-name rejection and preserves the tag', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const duplicateName = FIXTURE.names.tag;
  let refreshes = 0;
  const recordRefresh = (request: Request) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') {
      refreshes++;
    }
  };
  try {
    const { initialName, id, form, saveRoute, security } = await openTagEdit(sessionPage, tracker);
    expect(await readTagName(page, security.sk, id)).toBe(initialName);
    const duplicateId = String(FIXTURE.ids.tags.primary);
    expect(await readTagName(page, security.sk, duplicateId)).toBe(duplicateName);
    await form.locator('[name="name"]').fill(duplicateName);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRefresh);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[form="frmTags"]').click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([duplicateName]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(rejected.status()).toBe(200);
    const result = await rejected.json();
    expect(result).toEqual({ status: 'ERROR', description: 'Duplicated tag', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await expect(form.locator('[name="name"]')).toHaveValue(duplicateName);
    expect(refreshes).toBe(0);
    expect(await readTagName(page, security.sk, id)).toBe(initialName);
    expect(await readTagName(page, security.sk, duplicateId)).toBe(duplicateName);
  } finally {
    page.off('request', recordRefresh);
    tracker.dispose();
  }
});
