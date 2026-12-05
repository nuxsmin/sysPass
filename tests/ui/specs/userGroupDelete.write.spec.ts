/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import type { Request as PlaywrightRequest } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('User Group delete reconciles the ERROR outcome', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E GROUP DELETE ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const outcome = 'ERROR';
  const message = 'Synthetic user group error';
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const created = await page.request.post('/index.php?r=userGroup/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');

    // Reload the actual manager so the newly created synthetic User Group is rendered.
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const row = grid.locator('tr').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'userGroup/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);

    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `userGroup/delete/${id}`) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: outcome, description: message, messages: [], data: null }) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `userGroup/delete/${id}`);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `userGroup/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual({ status: outcome, description: message, messages: [], data: null });
    await expect.poll(() => refreshes.length).toBe(1);
    const [refresh] = refreshes;
    expect(refresh).toBeDefined();
    expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator('tr').filter({ hasText: name })).toHaveCount(1);
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=userGroup/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).toContain(`data-item-id="${id}"`);
    expect(body.data.html).toContain(name);
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

test('User Group delete cancellation preserves the group', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.groups.restricted);
  const name = FIXTURE.names.restrictedGroup;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() !== 'GET') return;
    const route = new URL(request.url()).searchParams.get('r');
    if (route === `userGroup/delete/${id}` || route === 'userGroup/delete') deletes++;
    if (parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'userGroup/delete');
    await expect(control).toHaveAttribute('data-item-id', id);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const cancel = dialog.locator('#negative');
    const label = await cancel.innerText();
    expect(label.trim().length).toBeGreaterThan(0);
    const since = Date.now();
    await cancel.click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(label);
    await tracker.waitForQuiet(since);
    expect(deletes).toBe(0);
    expect(refreshes).toBe(0);
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await expect(row).toContainText(name);
    const read = await page.request.get(`/index.php?r=userGroup/search&sk=${encodeURIComponent(security)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).toContain(`data-item-id="${id}"`);
    expect(body.data.html).toContain(name);
  } finally {
    page.off('request', onRequest);
    tracker.dispose();
  }
});

test('bulk User Group delete displays a synthetic ERROR and reloads the active tab', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const prefix = `E2E BULK GROUP ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`${prefix} A`, `${prefix} B`];
  const message = 'Synthetic bulk user group error';
  const envelope = { status: 'ERROR', description: message, messages: [], data: null };
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=userGroup/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const ids: string[] = [];
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblGroups"]');
    await expect(control).toHaveAttribute('data-action-route', 'userGroup/delete');
    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && parseActionRoute(request.url()) === 'userGroup/delete') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await panel.locator('#menu-tblGroups-menu-lower-right').click();
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && parseActionRoute(request.url()) === 'userGroup/delete');
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'userGroup/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    const params = new URL(request.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual(ids.sort());
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    // This records current client behaviour, not a server rollback guarantee.
    await expect.poll(() => refreshes.length).toBe(1);
    const [refresh] = refreshes;
    expect(refresh).toBeDefined();
    expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=userGroup/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const id of ids) expect(body.data.html).toContain(`data-item-id="${id}"`);
    for (const name of names) expect(body.data.html).toContain(name);
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

test('User Group delete removes a disposable group through the rendered row', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E DELETE GROUP ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let id: string | null = null;
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const created = await page.request.post('/index.php?r=userGroup/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator('tr').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'userGroup/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `userGroup/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Group deleted');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=userGroup/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    expect(body.data.html).not.toContain(name);
    id = null;
  } finally {
    page.off('request', onRequest);
    if (id && security) await page.request.get(`/index.php?r=userGroup/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk User Group delete cancellation preserves selected groups', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const ids = [String(FIXTURE.ids.groups.demo), String(FIXTURE.ids.groups.restricted)];
  const names = [FIXTURE.names.demoGroup, FIXTURE.names.restrictedGroup];
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() !== 'GET') return;
    const action = parseActionRoute(request.url());
    if (action === 'userGroup/delete') deletes++;
    if (action === 'accessManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const [index, id] of ids.entries()) {
      const row = grid.locator(`tr[data-item-id="${id}"]`);
      await expect(row).toContainText(names[index]!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblGroups"]');
    await expect(control).toHaveAttribute('data-action-route', 'userGroup/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblGroups-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const cancel = dialog.locator('#negative');
    const label = await cancel.innerText();
    expect(label.trim().length).toBeGreaterThan(0);
    const since = Date.now();
    await cancel.click();
    await expect(dialog).toBeHidden();
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(label);
    await tracker.waitForQuiet(since);
    expect(deletes).toBe(0);
    expect(refreshes).toBe(0);
    await expect(page.locator('.toast-success')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveClass(/is-selected/);
    const read = await page.request.get(`/index.php?r=userGroup/search&sk=${encodeURIComponent(security)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    tracker.dispose();
  }
});

test('bulk User Group delete removes selected disposable groups', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = String(Date.now());
  const names = [`e2e_group_bulk_a_${suffix}`, `e2e_group_bulk_b_${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const create = await page.request.post('/index.php?r=userGroup/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(create.status()).toBe(200);
      expect((await create.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const login of names) {
      const row = grid.locator('tr', { hasText: login });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblGroups"]');
    await expect(control).toHaveAttribute('data-action-route', 'userGroup/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await panel.locator('#menu-tblGroups-menu-lower-right').click();
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'userGroup/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Groups deleted');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=userGroup/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const id of ids) expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    for (const login of names) expect(body.data.html).not.toContain(login);
    ids.length = 0;
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=userGroup/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});
