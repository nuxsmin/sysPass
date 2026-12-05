/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import type { Request as PlaywrightRequest } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('User delete reconciles the ERROR outcome', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.users.restricted);
  const name = FIXTURE.names.restrictedProfile;
  const message = 'Synthetic user error';
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'user/delete');
    await expect(control).toHaveAttribute('data-item-id', id);

    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `user/delete/${id}`) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'ERROR', description: message, messages: [], data: null }) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `user/delete/${id}`);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual({ status: 'ERROR', description: message, messages: [], data: null });
    await expect.poll(() => refreshes.length).toBe(1);
    const [refresh] = refreshes;
    expect(refresh).toBeDefined();
    expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toContainText(name);
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=user/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('User delete cancellation preserves the user', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.users.restricted);
  const name = FIXTURE.names.restrictedProfile;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() !== 'GET') return;
    const action = parseActionRoute(request.url());
    if (action === `user/delete/${id}` || action === 'user/delete') deletes++;
    if (action === 'accessManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'user/delete');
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
    const read = await page.request.get(`/index.php?r=user/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('admin user password save displays a synthetic ERROR and keeps the form open', async ({ sessionPage: { page, context, session }, isolatedPage }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.users.restricted);
  const saveRoute = `user/saveEditPass/${id}`;
  const message = 'Synthetic user password error';
  const envelope = { status: 'ERROR', description: message, messages: [], data: null };
  const password = `Synthetic-${Date.now()}-aB1!`;
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const control = grid.locator(`tr[data-item-id="${id}"] [data-onclick="appMgmt/show"][data-action-route="user/editPass"]`);
    await expect(control).toHaveAttribute('data-item-id', id);
    const open = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/editPass/${id}`);
    await control.click();
    expect((await open).status()).toBe(200);
    const form = page.locator('#frmUpdUsrPass');
    await expect(form).toHaveAttribute('data-onsubmit', 'user/savePassword');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await form.locator('[name="password"]').fill(password);
    await form.locator('[name="password_repeat"]').fill(password);
    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute);
    await page.locator('button[form="frmUpdUsrPass"]').click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    const fields = new URLSearchParams(response.request().postData() ?? '');
    // Compare booleans only: neither credentials nor encrypted values belong in reports.
    for (const field of ['password', 'password_repeat']) {
      const value = fields.get(field);
      expect(Boolean(value) && value !== password, `${field} must be encrypted`).toBe(true);
    }
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    // An independent session can still authenticate with the fixture credential.
    // This only checks the intercepted request, not a real backend error.
    await loginThroughUi(isolatedPage.page, FIXTURE.credentials.restricted);
  } finally {
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

test('bulk User delete displays a synthetic ERROR and reloads the active tab', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const ids = [String(FIXTURE.ids.users.demo), String(FIXTURE.ids.users.restricted)];
  const names = [FIXTURE.names.demoProfile, FIXTURE.names.restrictedProfile];
  const message = 'Synthetic bulk user error';
  const envelope = { status: 'ERROR', description: message, messages: [], data: null };
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    for (const [index, id] of ids.entries()) {
      const row = grid.locator(`tr[data-item-id="${id}"]`);
      const expectedName = names[index];
      expect(expectedName).toBeDefined();
      await expect(row).toContainText(expectedName!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblUsers"]');
    await expect(control).toHaveAttribute('data-action-route', 'user/delete');
    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && parseActionRoute(request.url()) === 'user/delete') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await panel.locator('#menu-tblUsers-menu-lower-right').click();
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && parseActionRoute(request.url()) === 'user/delete');
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'user/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    const params = new URL(request.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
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
    const read = await page.request.get(`/index.php?r=user/search&sk=${encodeURIComponent(security)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const id of ids) expect(body.data.html).toContain(`data-item-id="${id}"`);
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

test('User delete removes a disposable user through the rendered row', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = String(Date.now());
  const login = `e2e_delete_${suffix}`;
  const name = `Synthetic Delete ${suffix}`;
  const password = `Synthetic-${suffix}-aB1!`;
  let id: string | null = null;
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config && sysPassApp.config.PKI && sysPassApp.config.PKI.AVAILABLE === true");
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const encrypted = await page.evaluate((secret) => String((0, eval)('sysPassApp').config.PKI.CRYPTO.encrypt(secret) || ''), password);
    expect(Boolean(encrypted) && encrypted !== password).toBe(true);
    const create = await page.request.post('/index.php?r=user/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, login, email: `${login}@example.invalid`, usergroup_id: String(FIXTURE.ids.groups.restricted), userprofile_id: String(FIXTURE.ids.profiles.restricted), isLdap: '0', password: encrypted, password_repeat: encrypted, sk: security.sk, isAjax: '1' },
    });
    expect(create.status()).toBe(200);
    expect((await create.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator('tr', { hasText: login });
    await expect(row).toHaveCount(1);
    id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'user/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('User deleted');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=user/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    expect(body.data.html).not.toContain(login);
    id = null;
  } finally {
    page.off('request', onRequest);
    if (id && security) await page.request.get(`/index.php?r=user/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk User delete cancellation preserves selected users', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const ids = [String(FIXTURE.ids.users.demo), String(FIXTURE.ids.users.restricted)];
  const names = [FIXTURE.names.demoProfile, FIXTURE.names.restrictedProfile];
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() !== 'GET') return;
    const action = parseActionRoute(request.url());
    if (action === 'user/delete') deletes++;
    if (action === 'accessManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const [index, id] of ids.entries()) {
      const row = grid.locator(`tr[data-item-id="${id}"]`);
      await expect(row).toContainText(names[index]!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblUsers"]');
    await expect(control).toHaveAttribute('data-action-route', 'user/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblUsers-menu-lower-right').click();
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
    const read = await page.request.get(`/index.php?r=user/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('bulk User delete removes selected disposable users', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = String(Date.now());
  const logins = [`e2e_bulk_a_${suffix}`, `e2e_bulk_b_${suffix}`];
  const password = `Synthetic-${suffix}-aB1!`;
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config && sysPassApp.config.PKI && sysPassApp.config.PKI.AVAILABLE === true");
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const encrypted = await page.evaluate((secret) => String((0, eval)('sysPassApp').config.PKI.CRYPTO.encrypt(secret) || ''), password);
    expect(Boolean(encrypted) && encrypted !== password).toBe(true);
    for (const login of logins) {
      const create = await page.request.post('/index.php?r=user/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name: login, login, email: `${login}@example.invalid`, usergroup_id: String(FIXTURE.ids.groups.restricted), userprofile_id: String(FIXTURE.ids.profiles.restricted), isLdap: '0', password: encrypted, password_repeat: encrypted, sk: security.sk, isAjax: '1' },
      });
      expect(create.status()).toBe(200);
      expect((await create.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const login of logins) {
      const row = grid.locator('tr', { hasText: login });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblUsers"]');
    await expect(control).toHaveAttribute('data-action-route', 'user/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await panel.locator('#menu-tblUsers-menu-lower-right').click();
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'user/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Users deleted');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=user/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const id of ids) expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    for (const login of logins) expect(body.data.html).not.toContain(login);
    ids.length = 0;
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=user/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('admin user password form displays a synthetic opening error', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.users.restricted);
  const envelope = { status: 'ERROR', description: 'Synthetic password form error', messages: [], data: null };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const control = grid.locator(`tr[data-item-id="${id}"] [data-onclick="appMgmt/show"][data-action-route="user/editPass"]`);
    await expect(control).toHaveAttribute('data-item-id', id);
    await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'GET' && new URL(route.request().url()).searchParams.get('r') === `user/editPass/${id}`) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/editPass/${id}`);
    await control.click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(await response.json()).toEqual(envelope);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await expect(page.locator('#frmUpdUsrPass')).toHaveCount(0);
  } finally {
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

for (const location of ['drawer', 'header'] as const) {
  test(`${location} password control opens the rendered password form`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const id = String(FIXTURE.ids.users.admin);
    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
      if (location === 'drawer') await page.setViewportSize({ width: 800, height: 900 });
      if (location === 'header') await page.locator('#users-menu-lower-right').click();
      else await page.locator('.mdl-layout__drawer-button').click();
      const control = location === 'header' ? page.locator('#btnUserPass') : page.locator('.mdl-layout__drawer [data-onclick="appMgmt/show"][data-action-route="user/editPass"]');
      await expect(control).toHaveAttribute('data-action-route', 'user/editPass');
      await expect(control).toHaveAttribute('data-item-id', id);
      const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/editPass/${id}`);
      await control.click();
      const response = await responsePromise;
      expect(response.status()).toBe(200);
      expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
      expect((await response.json()).status).toBe('OK');
      const form = page.locator('#frmUpdUsrPass');
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'user/savePassword');
      await expect(form).toHaveAttribute('data-action-route', `user/saveEditPass/${id}`);
    } finally {
      tracker.dispose();
    }
  });
}

for (const location of ['drawer', 'header'] as const) {
  test(`${location} password control displays a synthetic opening error`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const id = String(FIXTURE.ids.users.admin);
    const envelope = { status: 'ERROR', description: 'Synthetic password navigation error', messages: [], data: null };
    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
      if (location === 'drawer') await page.setViewportSize({ width: 800, height: 900 });
      if (location === 'header') await page.locator('#users-menu-lower-right').click();
      else await page.locator('.mdl-layout__drawer-button').click();
      const control = location === 'header' ? page.locator('#btnUserPass') : page.locator('.mdl-layout__drawer [data-onclick="appMgmt/show"][data-action-route="user/editPass"]');
      await expect(control).toHaveAttribute('data-action-route', 'user/editPass');
      await expect(control).toHaveAttribute('data-item-id', id);
      await page.route('**/index.php?**', async (route) => {
        if (route.request().method() === 'GET' && new URL(route.request().url()).searchParams.get('r') === `user/editPass/${id}`) {
          await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
        } else await route.continue();
      });
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/editPass/${id}`);
      await control.click();
      const response = await responsePromise;
      expect(response.status()).toBe(200);
      expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
      expect(await response.json()).toEqual(envelope);
      await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
      await expect(page.locator('.toast-success')).toHaveCount(0);
      await expect(page.locator('#frmUpdUsrPass')).toHaveCount(0);
    } finally {
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}
