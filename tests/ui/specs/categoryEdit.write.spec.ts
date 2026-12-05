/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import { randomUUID } from 'node:crypto';
import type { Request, Route } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test, type SessionPage } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const initialDescription = 'Original synthetic description';

async function openCategoryEdit({ page, session }: SessionPage, tracker: ActionTracker) {
  const suffix = randomUUID().slice(0, 8);
  const initialName = `E2E Category ${suffix}`;

  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
  });
  const created = await page.request.post('/index.php?r=category/saveCreate', {
    headers: { 'X-CSRF': security.csrf },
    form: { name: initialName, description: initialDescription, sk: security.sk, isAjax: '1' },
  });
  expect(created.status()).toBe(200);
  expect((await created.json()).status).toBe('OK');

  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
  const grid = page.locator('#data-table-tblCategories');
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
      && new URL(response.url()).searchParams.get('r') === `category/edit/${id}`),
    row.locator('[data-onclick="appMgmt/show"][data-action-route="category/edit"]').click(),
  ]);
  expect(opened.status()).toBe(200);
  expect((await opened.json()).status).toBe('OK');

  const form = page.locator('#box-popup #frmCategories');
  const saveRoute = `category/saveEdit/${id}`;
  await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
  await expect(form).toHaveAttribute('data-action-route', saveRoute);
  await expect(form.locator('[name="name"]')).toHaveValue(initialName);
  await expect(form.locator('[name="description"]')).toHaveValue(initialDescription);

  return { initialName, suffix, grid, tabIndex, id, form, saveRoute, security };
}

async function readCategoryRows(page: SessionPage['page'], sk: string, name: string) {
  const read = await page.request.get('/index.php', {
    params: { r: 'category/search', sk, isAjax: '1', search: name },
  });
  expect(read.status()).toBe(200);
  const readback = await read.json();
  expect(readback.status).toBe('OK');
  return parseCategoryRows(page, readback.data.html);
}

async function parseCategoryRows(page: SessionPage['page'], html: string) {
  return page.evaluate((html: string) => {
    const parsed = new DOMParser().parseFromString(html, 'text/html');
    return Array.from(parsed.querySelectorAll('tr[data-item-id]'), (row) => ({
      id: row.getAttribute('data-item-id'),
      fields: Array.from(row.querySelectorAll('td.cell-data'), (cell) => cell.textContent?.trim()),
    }));
  }, html);
}

async function readCategoryFields(page: SessionPage['page'], sk: string, id: string, name: string) {
  return (await readCategoryRows(page, sk, name)).find((row) => row.id === id)?.fields;
}

test('Categories search submits the rendered form and replaces the grid with matching rows', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const searchRoute = 'category/search';
  const search = `Category Filter ${randomUUID().slice(0, 8)}`;
  const firstName = `Synthetic ${search} A`;
  const nextName = `Synthetic ${search} B`;
  const description = 'Synthetic category search result';
  const rejectedQuery = `${search} rejected`;
  const pagerError = 'Synthetic Categories pager error';
  const formError = 'Synthetic Categories form error';
  const matchesRejectedSearch = (url: URL) =>
    parseActionRoute(url.href) === searchRoute
    && url.searchParams.get('start') === '0'
    && [search, rejectedQuery].includes(url.searchParams.get('search') ?? '');
  const replyWithError = (route: Route) => route.fulfill({
    status: 200,
    json: {
      status: 'ERROR',
      description: new URL(route.request().url()).searchParams.get('search') === search ? pagerError : formError,
      data: null,
    },
  });

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of [firstName, nextName]) {
      const created = await page.request.post('/index.php?r=category/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name, description, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const gridSelector = '#data-table-tblCategories';
    const grid = page.locator(gridSelector);
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const categoryTab = page.locator(`[data-tab-list] a[href="#${panelId}"]`);
    await categoryTab.click();

    const rows = grid.locator('tr[data-item-id]');
    await expect(grid.locator(`tr[data-item-id="${FIXTURE.ids.categories.primary}"]`)).toBeVisible();
    const categoryId = async (name: string) => {
      const row = rows.filter({ hasText: name });
      await expect(row.locator('td.cell-data')).toHaveText([name, description]);
      const id = await row.getAttribute('data-item-id') ?? '';
      expect(id).toMatch(/^\d+$/);
      return id;
    };
    const firstId = await categoryId(firstName);
    const nextId = await categoryId(nextName);

    const form = panel.locator('#frmSearchCategory');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/search');
    await expect(form).toHaveAttribute('data-action-route', searchRoute);
    await expect(form).toHaveAttribute('data-target', gridSelector);
    const activeTab = await form.locator('input[name="activetab"]').inputValue();
    // Two matching categories exercise the real pager with one result per page.
    await form.locator('input[name="count"]').evaluate((element: HTMLInputElement) => { element.value = '1'; });
    const input = form.locator('input[name="search"]');
    await form.locator('label[for^="search-"]').first().click();
    await input.fill(search);

    const dispatchSearch = async (activate: () => Promise<void>, query: string, start: string) => {
      const [response] = await Promise.all([
        page.waitForResponse((response) => parseActionRoute(response.url()) === searchRoute),
        activate(),
      ]);
      expect(response.request().method()).toBe('GET');
      const params = new URL(response.url()).searchParams;
      expect(params.getAll('search')).toEqual([query]);
      expect(params.getAll('activetab')).toEqual([activeTab]);
      expect(params.getAll('start')).toEqual([start]);
      expect(params.getAll('count')).toEqual(['1']);
      expect(params.getAll('isAjax')).toEqual(['1']);
      expect(response.status()).toBe(200);
      return response.json();
    };

    const verifyPage = async (activate: () => Promise<void>, start: string, id: string, name: string) => {
      const result = await dispatchSearch(activate, search, start);
      expect(result).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
      expect(await parseCategoryRows(page, result.data.html)).toEqual([{ id, fields: [name, description] }]);
      await expect(rows).toHaveCount(1);
      await expect(rows).toHaveAttribute('data-item-id', id);
      await expect(rows.locator('td.cell-data')).toHaveText([name, description]);
      await expect(input).toHaveValue(search);
    };

    await verifyPage(() => input.press('Enter'), '0', firstId, firstName);

    const next = grid.locator('#btn-pager-next[data-onclick="appMgmt/nav"]');
    await expect(next).toHaveAttribute('data-action-form', 'frmSearchCategory');
    await expect(next).toHaveAttribute('data-start', '1');
    await expect(next).toHaveAttribute('data-count', '1');
    await verifyPage(() => next.click(), '1', nextId, nextName);

    const verifyRejection = async (activate: () => Promise<void>, query: string, message: string) => {
      expect(await dispatchSearch(activate, query, '0')).toEqual({ status: 'ERROR', description: message, data: null });
      await expect(grid.locator('p.error.round')).toContainText(message);
      await expect(rows).toHaveCount(0);
      await expect(categoryTab).toHaveAttribute('aria-selected', 'true');
      await expect(input).toHaveValue(query);
    };

    await page.route(matchesRejectedSearch, replyWithError);
    const previous = grid.locator('#btn-pager-prev[data-onclick="appMgmt/nav"]');
    await expect(previous).toHaveAttribute('data-action-form', 'frmSearchCategory');
    await expect(previous).toHaveAttribute('data-start', '0');
    await expect(previous).toHaveAttribute('data-count', '1');
    await verifyRejection(() => previous.click(), search, pagerError);

    await input.fill(rejectedQuery);
    await verifyRejection(() => input.press('Enter'), rejectedQuery, formError);
  } finally {
    await page.unroute(matchesRejectedSearch, replyWithError);
    tracker.dispose();
  }
});

test('New Category Save creates a category and rejects a duplicate without changing it', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `Synthetic Category ${randomUUID().slice(0, 8)}`;
  const description = 'Synthetic admin category description';
  const rejectedDescription = 'Rejected duplicate category description';
  const saveRoute = 'category/saveCreate';
  const isSave = (request: Request) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute;
  const isRefresh = (request: Request) =>
    request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index';
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (isSave(request)) saves++;
    if (isRefresh(request)) refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
    const grid = page.locator('#data-table-tblCategories');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    expect(await readCategoryRows(page, sk, name)).toEqual([]);

    const form = page.locator('#frmCategories');
    const save = page.locator('button[form="frmCategories"]');
    const openCreate = async (value: string) => {
      const [opened] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'GET' && parseActionRoute(response.url()) === 'category/create'),
        panel.locator('[data-onclick="appMgmt/show"][data-action-route="category/create"]').click(),
      ]);
      expect(opened.status()).toBe(200);
      expect((await opened.json()).status).toBe('OK');
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await expect(save).toBeEnabled();
      await form.locator('[name="name"]').fill(name);
      await form.locator('[name="description"]').fill(value);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    };

    await openCreate(description);
    page.on('request', recordRequest);
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      page.waitForResponse((response) => isRefresh(response.request())),
      save.click(),
    ]);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([name]);
    expect(payload.getAll('description')).toEqual([description]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(Boolean(saved.request().headers()['x-csrf'])).toBe(true);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Category added', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    const row = grid.locator('tr[data-item-id]').filter({ hasText: name });
    await expect(row.locator('td.cell-data')).toHaveText([name, description]);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    const persisted = await readCategoryRows(page, sk, name);
    expect(persisted).toEqual([{ id, fields: [name, description] }]);
    expect(saves).toBe(1);
    expect(refreshes).toBe(1);

    await openCreate(rejectedDescription);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      save.click(),
    ]);
    const rejectedPayload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(rejectedPayload.getAll('name')).toEqual([name]);
    expect(rejectedPayload.getAll('description')).toEqual([rejectedDescription]);
    expect(rejected.status()).toBe(400);
    const error = await rejected.json();
    expect(error).toEqual({ status: 'ERROR', description: 'Duplicated category', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(error.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form.locator('[name="name"]')).toHaveValue(name);
    await expect(form.locator('[name="description"]')).toHaveValue(rejectedDescription);
    await expect(save).toBeEnabled();
    expect(saves).toBe(2);
    expect(refreshes).toBe(1);
    expect(await readCategoryRows(page, sk, name)).toEqual(persisted);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
  }
});

test('Category Save refreshes the active tab and persists the edited fields', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const { suffix, grid, tabIndex, id, form, saveRoute, security } = await openCategoryEdit(sessionPage, tracker);
    const updatedName = `E2E Updated Category ${suffix}`;
    const updatedDescription = 'Updated synthetic category description';
    await form.locator('[name="name"]').fill(updatedName);
    await form.locator('[name="description"]').fill(updatedDescription);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index'),
      page.locator('button[form="frmCategories"]').click(),
    ]);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([updatedName]);
    expect(payload.getAll('description')).toEqual([updatedDescription]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Category updated', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    const updatedRow = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(updatedRow).toContainText(updatedName);
    await expect(updatedRow).toContainText(updatedDescription);

    expect(await readCategoryFields(page, security.sk, id, updatedName)).toEqual([updatedName, updatedDescription]);
  } finally {
    tracker.dispose();
  }
});

test('Category Save shows a duplicate-name rejection and preserves the category', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const duplicateName = FIXTURE.names.category;
  const rejectedDescription = 'Description from rejected category edit';
  let refreshes = 0;
  const recordRefresh = (request: Request) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') {
      refreshes++;
    }
  };
  try {
    const { initialName, id, form, saveRoute, security } = await openCategoryEdit(sessionPage, tracker);
    const before = await readCategoryFields(page, security.sk, id, initialName);
    expect(before).toEqual([initialName, initialDescription]);
    await form.locator('[name="name"]').fill(duplicateName);
    await form.locator('[name="description"]').fill(rejectedDescription);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRefresh);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[form="frmCategories"]').click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([duplicateName]);
    expect(payload.getAll('description')).toEqual([rejectedDescription]);
    expect(rejected.status()).toBe(400);
    const result = await rejected.json();
    expect(result).toEqual({ status: 'ERROR', description: 'Duplicated category name', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await expect(form.locator('[name="name"]')).toHaveValue(duplicateName);
    await expect(form.locator('[name="description"]')).toHaveValue(rejectedDescription);
    expect(refreshes).toBe(0);
    expect(await readCategoryFields(page, security.sk, id, initialName)).toEqual(before);
  } finally {
    page.off('request', recordRefresh);
    tracker.dispose();
  }
});

for (const kind of ['create', 'edit'] as const) {
  const label = kind === 'create' ? 'New Category' : 'Edit Category';
  test(`${label} open shows the rejection and keeps the Categories grid`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const id = FIXTURE.ids.categories.primary;
    const actionRoute = `category/${kind}`;
    const matchesOpen = (url: URL) => kind === 'create'
      ? parseActionRoute(url.href) === actionRoute
      : url.searchParams.get('r') === `${actionRoute}/${id}`;
    const message = 'Synthetic admin Category open error';
    const error = { status: 'ERROR', description: message, data: null };
    let opens = 0;
    let followUps = 0;
    const recordRequest = (request: Request) => {
      const action = parseActionRoute(request.url());
      if ((request.method() === 'GET' && action === 'itemManager/index')
        || (request.method() === 'POST' && (action === 'category/saveCreate' || action === 'category/saveEdit'))) {
        followUps++;
      }
    };

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const grid = page.locator('#data-table-tblCategories');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
      const row = grid.locator(`tr[data-item-id="${id}"]`);
      await expect(row).toContainText(FIXTURE.names.category);
      const managerUrl = page.url();
      const controlScope = kind === 'create' ? panel : row;

      await page.route(matchesOpen, async route => {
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
        page.waitForResponse(response =>
          response.request().method() === 'GET' && matchesOpen(new URL(response.url()))),
        controlScope.locator(`[data-onclick="appMgmt/show"][data-action-route="${actionRoute}"]`).click(),
      ]);
      expect(rejected.status()).toBe(200);
      expect(await rejected.json()).toEqual(error);
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(message);
      await tracker.waitForQuiet(openedAt);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(page.locator('#box-popup')).toHaveCount(0);
      await expect(page).toHaveURL(managerUrl);
      await expect(row).toBeVisible();
      await expect(row).toContainText(FIXTURE.names.category);
      expect(opens).toBe(1);
      expect(followUps).toBe(0);
    } finally {
      page.off('request', recordRequest);
      tracker.dispose();
      await page.unroute(matchesOpen);
    }
  });
}
