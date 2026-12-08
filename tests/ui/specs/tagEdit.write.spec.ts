/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import { randomUUID } from 'node:crypto';
import type { Locator, Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test, type SessionPage } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

async function prepareTagRow({ page, session }: SessionPage, tracker: ActionTracker) {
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

  return { initialName, suffix, grid, tabIndex, row, id, security };
}

async function clickTagEdit(page: SessionPage['page'], row: Locator, id: string) {
  const [opened] = await Promise.all([
    page.waitForResponse((response) =>
      response.request().method() === 'GET'
      && new URL(response.url()).searchParams.get('r') === `tag/edit/${id}`),
    row.locator('[data-onclick="appMgmt/show"][data-action-route="tag/edit"]').click(),
  ]);
  expect(new URL(opened.url()).searchParams.get('isAjax')).toBe('1');
  return opened;
}

async function openTagEdit(sessionPage: SessionPage, tracker: ActionTracker) {
  const { page } = sessionPage;
  const fixture = await prepareTagRow(sessionPage, tracker);
  const { initialName, row, id } = fixture;
  const opened = await clickTagEdit(page, row, id);
  expect(opened.status()).toBe(200);
  expect(await opened.json()).toEqual({
    status: 'OK',
    description: '',
    data: { html: expect.stringContaining('id="frmTags"') },
  });

  const form = page.locator('#frmTags');
  const saveRoute = `tag/saveEdit/${id}`;
  await expect(form).toBeVisible();
  await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
  await expect(form).toHaveAttribute('data-action-route', saveRoute);
  await expect(form.locator('[name="name"]')).toHaveValue(initialName);

  return { ...fixture, form, saveRoute };
}

test('Tag Edit reports a missing tag from a stale row', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const { initialName, row, id, security } = await prepareTagRow(sessionPage, tracker);
    const removed = await page.request.get('/index.php', {
      headers: { 'X-CSRF': security.csrf },
      params: { r: `tag/delete/${id}`, sk: security.sk, isAjax: '1' },
    });
    expect(removed.status()).toBe(200);
    expect((await removed.json()).status).toBe('OK');

    const rejected = await clickTagEdit(page, row, id);
    expect(rejected.status()).toBe(200);
    const result = await rejected.json();
    expect(result).toEqual({ status: 'ERROR', description: 'Tag not found', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await expect(page.locator('#frmTags')).toHaveCount(0);
    await expect(row).toBeVisible();
    expect(await readTagRows(page, security.sk, initialName)).toEqual([]);
  } finally {
    tracker.dispose();
  }
});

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

async function readTagRows(page: SessionPage['page'], sk: string, name: string) {
  const response = await page.request.get('/index.php', {
    params: { r: 'tag/search', sk, isAjax: '1', search: name },
  });
  expect(response.status()).toBe(200);
  const result = await response.json();
  expect(result.status).toBe('OK');
  return page.evaluate((html: string) => {
    const markup = new DOMParser().parseFromString(html, 'text/html');
    return Array.from(markup.querySelectorAll('tr[data-item-id]'), (row) => ({
      id: row.getAttribute('data-item-id'),
      name: row.querySelector('td.cell-data')?.textContent?.trim(),
    }));
  }, result.data.html);
}

test('New Tag Save creates a tag and rejects a duplicate without changing it', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `Synthetic Tag ${randomUUID().slice(0, 8)}`;
  const saveRoute = 'tag/saveCreate';
  const isRefresh = (request: Request) =>
    request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index';
  let refreshes = 0;
  const recordRefresh = (request: Request) => {
    if (isRefresh(request)) refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const grid = page.locator('#data-table-tblTags');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    expect(await readTagRows(page, security.sk, name)).toEqual([]);

    const form = page.locator('#frmTags');
    const input = form.locator('[name="name"]');
    const save = page.locator('button[form="frmTags"]');
    const openCreate = async () => {
      const [opened] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'GET' && parseActionRoute(response.url()) === 'tag/create'),
        panel.locator('[data-onclick="appMgmt/show"][data-action-route="tag/create"]').click(),
      ]);
      expect(opened.status()).toBe(200);
      expect((await opened.json()).status).toBe('OK');
      expect(new URL(opened.url()).searchParams.get('isAjax')).toBe('1');
      await expect(form).toBeVisible();
      await expect(input).toHaveValue('');
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await input.fill(name);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    };
    const submit = async () => {
      const [response] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'POST' && parseActionRoute(response.url()) === saveRoute),
        save.click(),
      ]);
      const request = response.request();
      const payload = new URLSearchParams(request.postData() ?? '');
      expect(payload.getAll('name')).toEqual([name]);
      expect(payload.getAll('isAjax')).toEqual(['1']);
      expect(Boolean(security.csrf) && request.headers()['x-csrf'] === security.csrf).toBe(true);
      return response;
    };

    await openCreate();
    const [saved, refreshed] = await Promise.all([
      submit(),
      page.waitForResponse((response) => isRefresh(response.request())),
    ]);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Tag added', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    const row = grid.locator('tr[data-item-id]').filter({ has: page.getByText(name, { exact: true }) });
    await expect(row).toHaveCount(1);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    const persisted = await readTagRows(page, security.sk, name);
    expect(persisted).toEqual([{ id, name }]);

    await openCreate();
    page.on('request', recordRefresh);
    const submittedAt = Date.now();
    const rejected = await submit();
    expect(rejected.status()).toBe(200);
    const error = await rejected.json();
    expect(error).toEqual({ status: 'ERROR', description: 'Duplicated tag', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(error.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(input).toHaveValue(name);
    expect(refreshes).toBe(0);
    expect(await readTagRows(page, security.sk, name)).toEqual(persisted);
  } finally {
    page.off('request', recordRefresh);
    tracker.dispose();
  }
});

test('New Tag open shows the error and keeps the Tags grid', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const matchesOpen = (url: URL) => parseActionRoute(url.href) === 'tag/create';
  const message = 'Synthetic admin Tag open error';
  const error = { status: 'ERROR', description: message, data: null };
  const followUps: string[] = [];
  let opens = 0;
  const recordRequest = (request: Request) => {
    const action = parseActionRoute(request.url());
    if (action === 'tag/saveCreate' || action === 'itemManager/index') {
      followUps.push(action);
    }
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblTags');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    await expect(grid).toBeVisible();
    const managerUrl = page.url();

    await page.route(matchesOpen, async (route) => {
      if (route.request().method() === 'GET') {
        opens++;
        await route.fulfill({ status: 200, json: error });
      } else {
        await route.continue();
      }
    });
    page.on('request', recordRequest);
    const openedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && matchesOpen(new URL(response.url()))),
      panel.locator('[data-onclick="appMgmt/show"][data-action-route="tag/create"]').click(),
    ]);
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual(error);
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(message);
    await tracker.waitForQuiet(openedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(page.locator('#box-popup')).toHaveCount(0);
    await expect(page).toHaveURL(managerUrl);
    await expect(grid).toBeVisible();
    expect(opens).toBe(1);
    expect(followUps).toEqual([]);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
    await page.unroute(matchesOpen);
  }
});
