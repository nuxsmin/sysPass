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

const initialDescription = 'Original synthetic description';

async function openClientEdit({ page, session }: SessionPage, tracker: ActionTracker) {
  const suffix = randomUUID().slice(0, 8);
  const initialName = `E2E Client ${suffix}`;

  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
  });
  const created = await page.request.post('/index.php?r=client/saveCreate', {
    headers: { 'X-CSRF': security.csrf },
    form: { name: initialName, description: initialDescription, sk: security.sk, isAjax: '1' },
  });
  expect(created.status()).toBe(200);
  expect((await created.json()).status).toBe('OK');

  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
  const grid = page.locator('#data-table-tblClients');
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
      && new URL(response.url()).searchParams.get('r') === `client/edit/${id}`),
    row.locator('[data-onclick="appMgmt/show"][data-action-route="client/edit"]').click(),
  ]);
  expect(opened.status()).toBe(200);

  const form = page.locator('#frmClients');
  const saveRoute = `client/saveEdit/${id}`;
  await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
  await expect(form).toHaveAttribute('data-action-route', saveRoute);
  await expect(form.locator('[name="name"]')).toHaveValue(initialName);
  await expect(form.locator('[name="description"]')).toHaveValue(initialDescription);
  await expect(form.locator('[name="isglobal"]')).not.toBeChecked();

  return { initialName, suffix, grid, tabIndex, id, form, saveRoute, security };
}

async function readClientFields(page: SessionPage['page'], sk: string, id: string) {
  const read = await page.request.get('/index.php', {
    params: { r: `client/edit/${id}`, sk, isAjax: '1' },
  });
  expect(read.status()).toBe(200);
  const result = await read.json();
  expect(result.status).toBe('OK');
  return page.evaluate((html: string) => {
    const form = new DOMParser().parseFromString(html, 'text/html').querySelector('#frmClients');
    return {
      name: form?.querySelector<HTMLInputElement>('[name="name"]')?.value,
      description: form?.querySelector<HTMLInputElement>('[name="description"]')?.value,
      global: form?.querySelector<HTMLInputElement>('[name="isglobal"]')?.checked,
    };
  }, result.data.html);
}

test('Client Save refreshes the active tab and persists the edited fields and Global flag', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const { suffix, grid, tabIndex, id, form, saveRoute, security } = await openClientEdit(sessionPage, tracker);
    const name = `E2E Updated Client ${suffix}`;
    const description = 'Updated synthetic client description';
    await form.locator('[name="name"]').fill(name);
    await form.locator('[name="description"]').fill(description);
    await form.locator('label[for="isglobal"]').click();
    await expect(form.locator('[name="isglobal"]')).toBeChecked();
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index'),
      page.locator('button[form="frmClients"]').click(),
    ]);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([name]);
    expect(payload.getAll('description')).toEqual([description]);
    expect(payload.getAll('isglobal')).toEqual(['on']);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Client updated', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toContainText(name);
    expect(await readClientFields(page, security.sk, id)).toEqual({ name, description, global: true });
  } finally {
    tracker.dispose();
  }
});

test('Client Save shows a duplicate-name rejection and preserves the client', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const duplicateName = FIXTURE.names.client;
  const description = 'Description from rejected client edit';
  let refreshes = 0;
  const recordRefresh = (request: Request) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') {
      refreshes++;
    }
  };
  try {
    const { initialName, id, form, saveRoute, security } = await openClientEdit(sessionPage, tracker);
    const before = await readClientFields(page, security.sk, id);
    expect(before).toEqual({ name: initialName, description: initialDescription, global: false });
    await form.locator('[name="name"]').fill(duplicateName);
    await form.locator('[name="description"]').fill(description);
    await form.locator('label[for="isglobal"]').click();
    await expect(form.locator('[name="isglobal"]')).toBeChecked();
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRefresh);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[form="frmClients"]').click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([duplicateName]);
    expect(payload.getAll('description')).toEqual([description]);
    expect(payload.getAll('isglobal')).toEqual(['on']);
    expect(rejected.status()).toBe(400);
    const result = await rejected.json();
    expect(result).toEqual({ status: 'ERROR', description: 'Duplicated client', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await expect(form.locator('[name="name"]')).toHaveValue(duplicateName);
    await expect(form.locator('[name="description"]')).toHaveValue(description);
    await expect(form.locator('[name="isglobal"]')).toBeChecked();
    expect(refreshes).toBe(0);
    expect(await readClientFields(page, security.sk, id)).toEqual(before);
  } finally {
    page.off('request', recordRefresh);
    tracker.dispose();
  }
});
