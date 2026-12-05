// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

for (const outcome of ['ERROR', 'WARNING', 'transport'] as const) {
  test(`Tag delete reconciles the ${outcome} outcome`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const name = `E2E TAG DELETE ${Date.now()}-${Math.random().toString(36).slice(2)}`;
    const message = `Synthetic tag ${outcome}`;
    const refreshes: PlaywrightRequest[] = [];
    const onRequest = (request: PlaywrightRequest) => {
      if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
    };

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const security = await page.evaluate(() => {
        const app = (0, eval)('sysPassApp');
        return { sk: app.sk.get(), csrf: app.config.CSRF };
      });
      const created = await page.request.post('/index.php?r=tag/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');

      // Reload the actual manager so the newly created synthetic Tag is rendered.
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const grid = page.locator('#data-table-tblTags');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const panelId = await panel.getAttribute('id');
      const tabIndex = await panel.getAttribute('data-tab-index');
      await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      const control = row.locator('[data-onclick="appMgmt/delete"]');
      await expect(control).toHaveAttribute('data-action-route', 'tag/delete');
      await expect(control).toHaveAttribute('data-item-id', id!);

      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `tag/delete/${id}`) {
          if (outcome === 'transport') await route.abort('failed');
          else await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: outcome, description: message, messages: [], data: null }) });
        } else await route.continue();
      });
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      await control.click();
      await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
      page.on('request', onRequest);
      const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `tag/delete/${id}`);
      const responsePromise = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `tag/delete/${id}`);
      const refreshPromise = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
      await page.locator('#orrsDiag #positive').click();
      const request = await requestPromise;
      expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual({ status: outcome, description: message, messages: [], data: null });
        await expect.poll(() => refreshes.length).toBe(1);
        const [refresh] = refreshes;
        expect(refresh).toBeDefined();
        expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
        expect((await refreshPromise!).status()).toBe(200);
        await expect(grid.locator('tr').filter({ hasText: name })).toHaveCount(1);
        await expect(page.locator(outcome === 'ERROR' ? '.toast-error' : '.toast-warning').filter({ hasText: message })).toBeVisible();
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
        await page.waitForTimeout(1000);
        expect(refreshes).toHaveLength(0);
      }
      await expect(page.locator('.toast-success')).toHaveCount(0);
      const read = await page.request.get(`/index.php?r=tag/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      expect(read.status()).toBe(200);
      expect(await read.text()).toContain(name);
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}
test('Client delete displays a synthetic ERROR and reloads the active tab', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.clients.primary);
  const name = FIXTURE.names.client;
  const envelope = { status: 'ERROR', description: 'Synthetic client delete error', messages: [], data: null };
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblClients');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'client/delete');
    await expect(control).toHaveAttribute('data-item-id', id);

    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `client/delete/${id}`) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `client/delete/${id}`);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `client/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    // This records current client behaviour, not a server rollback guarantee.
    await expect.poll(() => refreshes.length).toBe(1);
    const [refresh] = refreshes;
    expect(refresh).toBeDefined();
    expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=client/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('Category delete displays a synthetic ERROR and reloads the active tab', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.categories.primary);
  const name = FIXTURE.names.category;
  const envelope = { status: 'ERROR', description: 'Synthetic category delete error', messages: [], data: null };
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblCategories');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'category/delete');
    await expect(control).toHaveAttribute('data-item-id', id);

    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `category/delete/${id}`) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `category/delete/${id}`);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `category/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    // Record current refresh behavior; interception says nothing about server rollback.
    await expect.poll(() => refreshes.length).toBe(1);
    const [refresh] = refreshes;
    expect(refresh).toBeDefined();
    expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=category/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('Custom field delete displays a synthetic ERROR and reloads the active tab', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E FIELD DELETE ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let cleanupId: string | null = null;
  let cleanupSk = '';
  const envelope = { status: 'ERROR', description: 'Synthetic custom field delete error', messages: [], data: null };
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    cleanupSk = security.sk;
    const formResponse = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(formResponse.status()).toBe(200);
    const formBody = await formResponse.json();
    expect(formBody.status).toBe('OK');
    const choices = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const value = (selector: string) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find((option) => Number(option.value) > 0)?.value;
      const type = value('#sel-type');
      return { type, module: value('#sel-module'), typeName: doc.querySelector<HTMLOptionElement>(`#sel-type option[value="${type}"]`)?.textContent?.trim() };
    }, formBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    const created = await page.request.post('/index.php?r=customField/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, type: choices.type!, module: choices.module!, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const tabHrefs = await page.locator('[data-tab-list] a[href^="#tabs-"]').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
    expect(new Set(tabHrefs).size).toBe(tabHrefs.length);
    expect(tabHrefs.length).toBeGreaterThan(0);
    for (const href of tabHrefs) await expect(page.locator(href!)).toHaveCount(1);
    await expect(page.locator('body')).not.toContainText('Internal Server Error');
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const row = grid.locator('tr').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row.locator('td.cell-data').nth(2)).toHaveText(choices.typeName!);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    cleanupId = id;
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'customField/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);

    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `customField/delete/${id}`) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `customField/delete/${id}`);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `customField/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const request = await requestPromise;
    expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    // Record current refresh behavior; interception does not establish server rollback.
    await expect.poll(() => refreshes.length).toBe(1);
    const [refresh] = refreshes;
    expect(refresh).toBeDefined();
    expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=customField/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).toContain(`data-item-id="${id}"`);
    expect(body.data.html).toContain(name);
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    if (cleanupId) {
      const cleanup = await page.request.get(`/index.php?r=customField/delete/${cleanupId}&sk=${encodeURIComponent(cleanupSk)}&isAjax=1`);
      expect((await cleanup.json()).status).toBe('OK');
    }
    tracker.dispose();
  }
});

for (const [index, outcome] of (['OK', 'ERROR', 'WARNING', 'transport', 'cancel'] as const).entries()) {
  test(`Item preset delete reconciles the ${outcome} outcome`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const priority = String(111 + index);
    const message = `Synthetic item preset ${outcome}`;
    const refreshes: PlaywrightRequest[] = [];
    let deletes = 0;
    const onRequest = (request: PlaywrightRequest) => {
      if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemPreset/delete') deletes++;
      if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
    };
    let createdId: string | null = null;
    let security: { sk: string; csrf: string } | null = null;

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      security = await page.evaluate(() => {
        const app = (0, eval)('sysPassApp');
        return { sk: app.sk.get(), csrf: app.config.CSRF };
      });
      const created = await page.request.post('/index.php?r=itemPreset/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: {
          type: 'session.timeout',
          user_id: String(FIXTURE.ids.users.admin),
          ip_address: '127.0.0.1',
          timeout: '300',
          priority,
          sk: security.sk,
          isAjax: '1',
        },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');

      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const grid = page.locator('#data-table-tblItemPreset');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const panelId = await panel.getAttribute('id');
      const tabIndex = await panel.getAttribute('data-tab-index');
      await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
      const row = grid
        .locator('tr')
        .filter({ hasText: 'session.timeout' })
        .filter({ has: page.locator('td.cell-data', { hasText: new RegExp(`^${priority}$`) }) });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      createdId = id;
      const control = row.locator('[data-onclick="appMgmt/delete"]');
      await expect(control).toHaveAttribute('data-action-route', 'itemPreset/delete');
      await expect(control).toHaveAttribute('data-item-id', id!);

      if (outcome !== 'OK' && outcome !== 'cancel') {
        await page.route('**/index.php?**', async (route) => {
          const request = route.request();
          if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `itemPreset/delete/${id}`) {
            if (outcome === 'transport') await route.abort('failed');
            else await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: outcome, description: message, messages: [], data: null }) });
          } else await route.continue();
        });
      }

      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      await grid.evaluate((element) => element.setAttribute('data-test-stale-grid', 'true'));
      if (outcome === 'cancel') page.on('request', onRequest);
      await control.click();
      await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
      if (outcome === 'cancel') {
        const dialog = page.locator('#orrsDiag');
        const cancel = dialog.locator('#negative');
        const label = await cancel.innerText();
        expect(label.trim().length).toBeGreaterThan(0);
        const since = Date.now();
        await cancel.click();
        await expect(dialog).toBeHidden();
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(label);
        await tracker.waitForQuiet(since);
        expect(deletes).toBe(0);
        expect(refreshes).toHaveLength(0);
        await expect(page.locator('.toast-success')).toHaveCount(0);
        await expect(row).toHaveAttribute('data-item-id', id!);
        const read = await page.request.get(`/index.php?r=itemPreset/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
        expect(read.status()).toBe(200);
        const body = await read.json();
        expect(body.status).toBe('OK');
        expect(body.data.html).toContain(`data-item-id="${id}"`);
        return;
      }
      page.on('request', onRequest);
      const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `itemPreset/delete/${id}`);
      const responsePromise = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `itemPreset/delete/${id}`);
      const refreshPromise = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
      await page.locator('#orrsDiag #positive').click();
      const request = await requestPromise;
      expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');

      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        const envelope = await response.json();
        if (outcome === 'OK') {
          expect(envelope.status).toBe('OK');
          expect(envelope.description).toBe('Value deleted');
        } else {
          expect(envelope).toEqual({ status: outcome, description: message, messages: [], data: null });
        }
        await expect.poll(() => refreshes.length).toBe(1);
        const [refresh] = refreshes;
        expect(refresh).toBeDefined();
        expect(new URL(refresh!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
        expect((await refreshPromise!).status()).toBe(200);
        await expect(grid).not.toHaveAttribute('data-test-stale-grid', 'true');

        if (outcome === 'OK') {
          await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
          const successToast = page.locator('#toast-container .toast-success .toast-message');
          await expect(successToast).toBeVisible();
          await expect(successToast).toHaveText(envelope.description);
          await expect(page.locator('.toast-error')).toHaveCount(0);
          await expect(page.locator('.toast-warning')).toHaveCount(0);
        } else {
          await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(1);
          await expect(page.locator(outcome === 'ERROR' ? '.toast-error' : '.toast-warning').filter({ hasText: message })).toBeVisible();
          await expect(page.locator('.toast-success')).toHaveCount(0);
        }
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
        await expect(page.locator('.toast-success')).toHaveCount(0);
        await page.waitForTimeout(1000);
        expect(refreshes).toHaveLength(0);
        await expect(grid).toHaveAttribute('data-test-stale-grid', 'true');
      }

      const searchRead = await page.request.get(`/index.php?r=itemPreset/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      expect(searchRead.status()).toBe(200);
      const searchBody = await searchRead.json();
      expect(searchBody.status).toBe('OK');

      const viewRead = await page.request.get(`/index.php?r=itemPreset/view/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      expect(viewRead.status()).toBe(200);
      const viewBody = await viewRead.json();

      if (outcome === 'OK') {
        expect(searchBody.data.html).not.toContain(`data-item-id="${id}"`);
        expect(viewBody.status).toBe('ERROR');
        createdId = null;
      } else {
        expect(searchBody.data.html).toContain(`data-item-id="${id}"`);
        expect(viewBody.status).toBe('OK');
      }
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      if (createdId && security) {
        await page.request.get(`/index.php?r=itemPreset/delete/${createdId}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      }
      tracker.dispose();
    }
  });
}

for (const outcome of ['cancel', 'ERROR', 'OK'] as const) {
  test(`bulk Item preset delete reconciles the ${outcome} outcome`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const priorities = ['191', '192'];
    const ids: string[] = [];
    const refreshes: PlaywrightRequest[] = [];
    let deletes = 0;
    let security: { sk: string; csrf: string } | null = null;
    const message = 'Synthetic bulk item preset error';
    const onRequest = (request: PlaywrightRequest) => {
      if (request.method() !== 'GET') return;
      const action = parseActionRoute(request.url());
      if (action === 'itemPreset/delete') deletes++;
      if (action === 'itemManager/index') refreshes.push(request);
    };
    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      security = await page.evaluate(() => {
        const app = (0, eval)('sysPassApp');
        return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
      });
      for (const priority of priorities) {
        const created = await page.request.post('/index.php?r=itemPreset/saveCreate', {
          headers: { 'X-CSRF': security.csrf },
          form: { type: 'session.timeout', user_id: String(FIXTURE.ids.users.admin), ip_address: '127.0.0.1', timeout: '300', priority, sk: security.sk, isAjax: '1' },
        });
        expect(created.status()).toBe(200);
        expect((await created.json()).status).toBe('OK');
      }
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const grid = page.locator('#data-table-tblItemPreset');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const panelId = await panel.getAttribute('id');
      const tabIndex = await panel.getAttribute('data-tab-index');
      expect(tabIndex).toBeTruthy();
      await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
      for (const priority of priorities) {
        const row = grid.locator('tr').filter({ hasText: 'session.timeout' }).filter({ has: page.locator('td.cell-data', { hasText: new RegExp(`^${priority}$`) }) });
        await expect(row).toHaveCount(1);
        const id = await row.getAttribute('data-item-id');
        expect(id).toMatch(/^\d+$/);
        ids.push(id!);
        await row.locator('label.mdl-checkbox').click();
        await expect(row).toHaveClass(/is-selected/);
      }
      const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblItemPreset"]');
      await expect(control).toHaveAttribute('data-action-route', 'itemPreset/delete');
      if (outcome === 'ERROR') await page.route('**/index.php?**', async (route) => {
        if (route.request().method() === 'GET' && parseActionRoute(route.request().url()) === 'itemPreset/delete') {
          await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'ERROR', description: message, messages: [], data: null }) });
        } else await route.continue();
      });
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      page.on('request', onRequest);
      await panel.locator('#menu-tblItemPreset-menu-lower-right').click();
      await control.click();
      const dialog = page.locator('#orrsDiag');
      await expect(dialog.locator('#alert-text')).toBeVisible();
      if (outcome === 'cancel') {
        const button = dialog.locator('#negative');
        const label = await button.innerText();
        expect(label.trim().length).toBeGreaterThan(0);
        const since = Date.now();
        await button.click();
        await expect(dialog).toBeHidden();
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(label);
        await tracker.waitForQuiet(since);
        expect(deletes).toBe(0);
        expect(refreshes).toHaveLength(0);
        for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveClass(/is-selected/);
      } else {
        const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemPreset/delete');
        const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
        await dialog.locator('#positive').click();
        const response = await responsePromise;
        const params = new URL(response.url()).searchParams;
        expect(params.get('isAjax')).toBe('1');
        expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
        expect(response.status()).toBe(200);
        const result = await response.json();
        if (outcome === 'OK') {
          expect(result.status).toBe('OK');
          expect(result.description).toBe('Values deleted');
        } else {
          expect(result).toEqual({ status: 'ERROR', description: message, messages: [], data: null });
        }
        await expect.poll(() => refreshes.length).toBe(1);
        expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
        expect((await refreshPromise).status()).toBe(200);
        if (outcome === 'OK') {
          const toast = page.locator('#toast-container .toast-success .toast-message');
          await expect(toast).toBeVisible();
          await expect(toast).toHaveText(result.description);
          await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
          for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
        } else {
          await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
        }
      }
      if (outcome !== 'OK') await expect(page.locator('.toast-success')).toHaveCount(0);
      const read = await page.request.get(`/index.php?r=itemPreset/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      expect(read.status()).toBe(200);
      const body = await read.json();
      expect(body.status).toBe('OK');
      for (const id of ids) expect(body.data.html.includes(`data-item-id="${id}"`)).toBe(outcome !== 'OK');
      if (outcome === 'OK') ids.length = 0;
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      if (security) for (const id of ids) await page.request.get(`/index.php?r=itemPreset/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      tracker.dispose();
    }
  });
}

test('Category delete cancellation preserves the category', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.categories.primary);
  const name = FIXTURE.names.category;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() !== 'GET') return;
    const route = new URL(request.url()).searchParams.get('r');
    if (route === `category/delete/${id}` || route === 'category/delete') deletes++;
    if (parseActionRoute(request.url()) === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblCategories');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'category/delete');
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
    const read = await page.request.get(`/index.php?r=category/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('Category delete removes a disposable category through the rendered row', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E DELETE CATEGORY ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let id: string | null = null;
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const created = await page.request.post('/index.php?r=category/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCategories');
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
    await expect(control).toHaveAttribute('data-action-route', 'category/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `category/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Category deleted');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=category/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    expect(body.data.html).not.toContain(name);
    id = null;
  } finally {
    page.off('request', onRequest);
    if (id && security) await page.request.get(`/index.php?r=category/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

for (const outcome of ['cancel', 'OK', 'ERROR'] as const) {
test(outcome === 'cancel' ? 'bulk Category delete cancellation preserves selected categories' : outcome === 'OK' ? 'bulk Category delete removes selected categories' : 'bulk Category delete reconciles a synthetic ERROR outcome', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E CAT A ${suffix}`, `E2E CAT B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() !== 'GET') return;
    const action = parseActionRoute(request.url());
    if (action === 'category/delete') deletes++;
    if (action === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=category/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCategories');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblCategories"]');
    await expect(control).toHaveAttribute('data-action-route', 'category/delete');
    const message = 'Synthetic bulk category error';
    if (outcome === 'ERROR') await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'GET' && parseActionRoute(route.request().url()) === 'category/delete') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: 'ERROR', description: message, messages: [], data: null }) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblCategories-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    if (outcome === 'cancel') {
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
    } else {
      const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'category/delete');
      const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
      await dialog.locator('#positive').click();
      const response = await responsePromise;
      const params = new URL(response.url()).searchParams;
      expect(params.get('isAjax')).toBe('1');
      expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
      expect(response.status()).toBe(200);
      const result = await response.json();
      if (outcome === 'OK') {
        expect(result.status).toBe('OK');
        expect(result.description).toBe('Categories deleted');
      } else {
        expect(result).toEqual({ status: 'ERROR', description: message, messages: [], data: null });
      }
      const refreshed = await refreshPromise;
      expect(refreshed.status()).toBe(200);
      expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
      await expect.poll(() => refreshes).toBe(1);
      if (outcome === 'OK') {
        const toast = page.locator('#toast-container .toast-success .toast-message');
        await expect(toast).toBeVisible();
        await expect(toast).toHaveText(result.description);
        await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
        for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
      } else {
        await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
        await expect(page.locator('.toast-success')).toHaveCount(0);
      }
    }
    const read = await page.request.get(`/index.php?r=category/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html.includes(`data-item-id="${id}"`)).toBe(outcome !== 'OK');
      expect(body.data.html.includes(names[index]!)).toBe(outcome !== 'OK');
    }
    if (outcome === 'OK') ids.length = 0;
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    if (security) for (const id of ids) await page.request.get(`/index.php?r=category/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});
}

test('Client delete cancellation preserves the client', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.clients.primary);
  const name = FIXTURE.names.client;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    const route = new URL(request.url()).searchParams.get('r');
    if (route === `client/delete/${id}` || route === 'client/delete') deletes++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblClients');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'client/delete');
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
    const read = await page.request.get(`/index.php?r=client/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('Client delete removes a disposable client through the rendered row', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E DELETE CLIENT ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let id: string | null = null;
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const created = await page.request.post('/index.php?r=client/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblClients');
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
    await expect(control).toHaveAttribute('data-action-route', 'client/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `client/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Client deleted');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=client/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    expect(body.data.html).not.toContain(name);
    id = null;
  } finally {
    page.off('request', onRequest);
    if (id && security) await page.request.get(`/index.php?r=client/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Client delete cancellation preserves selected clients', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E CLIENT A ${suffix}`, `E2E CLIENT B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (action === 'client/delete') deletes++;
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=client/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblClients');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblClients"]');
    await expect(control).toHaveAttribute('data-action-route', 'client/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblClients-menu-lower-right').click();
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
    const read = await page.request.get(`/index.php?r=client/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=client/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Client delete removes selected clients', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E CLIENT A ${suffix}`, `E2E CLIENT B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=client/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblClients');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblClients"]');
    await expect(control).toHaveAttribute('data-action-route', 'client/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblClients-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'client/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Clients deleted');
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=client/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).not.toContain(`data-item-id="${id}"`);
      expect(body.data.html).not.toContain(names[index]!);
    }
    ids.length = 0;
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=client/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Client delete reconciles a synthetic ERROR outcome', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E CLIENT A ${suffix}`, `E2E CLIENT B ${suffix}`];
  const ids: string[] = [];
  const envelope = { status: 'ERROR', description: 'Synthetic bulk client delete error', messages: [], data: null };
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=client/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblClients');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblClients"]');
    await expect(control).toHaveAttribute('data-action-route', 'client/delete');
    await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'GET' && parseActionRoute(route.request().url()) === 'client/delete') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblClients-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'client/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result).toEqual(envelope);
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(1);
    const read = await page.request.get(`/index.php?r=client/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    if (security) for (const id of ids) await page.request.get(`/index.php?r=client/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('Custom field delete cancellation preserves the custom field', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E FIELD DELETE ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let cleanupId: string | null = null;
  let cleanupSk = '';
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (action === 'customField/delete') deletes++;
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    cleanupSk = security.sk;
    const formResponse = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(formResponse.status()).toBe(200);
    const formBody = await formResponse.json();
    expect(formBody.status).toBe('OK');
    const choices = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const value = (selector: string) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find((option) => Number(option.value) > 0)?.value;
      const type = value('#sel-type');
      return { type, module: value('#sel-module'), typeName: doc.querySelector<HTMLOptionElement>(`#sel-type option[value="${type}"]`)?.textContent?.trim() };
    }, formBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    const created = await page.request.post('/index.php?r=customField/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, type: choices.type!, module: choices.module!, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const tabHrefs = await page.locator('#tabsHeader a[href^="#tabs-"]').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
    expect(new Set(tabHrefs).size).toBe(tabHrefs.length);
    expect(tabHrefs.length).toBeGreaterThan(0);
    for (const href of tabHrefs) await expect(page.locator(href!)).toHaveCount(1);
    await expect(page.locator('body')).not.toContainText('Internal Server Error');
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator('tr').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row.locator('td.cell-data').nth(2)).toHaveText(choices.typeName!);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    cleanupId = id;
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'customField/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);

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
    await expect(row).toHaveCount(1);
    const read = await page.request.get(`/index.php?r=customField/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).toContain(`data-item-id="${id}"`);
    expect(body.data.html).toContain(name);
  } finally {
    page.off('request', onRequest);
    if (cleanupId) {
      const cleanup = await page.request.get(`/index.php?r=customField/delete/${cleanupId}&sk=${encodeURIComponent(cleanupSk)}&isAjax=1`);
      expect((await cleanup.json()).status).toBe('OK');
    }
    tracker.dispose();
  }
});

test('Custom field delete removes a disposable field through the rendered row', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E FIELD DELETE ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let cleanupId: string | null = null;
  let cleanupSk = '';
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    cleanupSk = security.sk;
    const formResponse = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(formResponse.status()).toBe(200);
    const formBody = await formResponse.json();
    expect(formBody.status).toBe('OK');
    const choices = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const value = (selector: string) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find((option) => Number(option.value) > 0)?.value;
      const type = value('#sel-type');
      return { type, module: value('#sel-module'), typeName: doc.querySelector<HTMLOptionElement>(`#sel-type option[value="${type}"]`)?.textContent?.trim() };
    }, formBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    const created = await page.request.post('/index.php?r=customField/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, type: choices.type!, module: choices.module!, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const tabHrefs = await page.locator('#tabsHeader a[href^="#tabs-"]').evaluateAll((links) => links.map((link) => link.getAttribute('href')));
    expect(new Set(tabHrefs).size).toBe(tabHrefs.length);
    expect(tabHrefs.length).toBeGreaterThan(0);
    for (const href of tabHrefs) await expect(page.locator(href!)).toHaveCount(1);
    await expect(page.locator('body')).not.toContainText('Internal Server Error');
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator('tr').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    await expect(row.locator('td.cell-data').nth(2)).toHaveText(choices.typeName!);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    cleanupId = id;
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'customField/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);

    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `customField/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Field deleted');
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=customField/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    expect(body.data.html).not.toContain(name);
    cleanupId = null;
  } finally {
    page.off('request', onRequest);
    if (cleanupId) {
      const cleanup = await page.request.get(`/index.php?r=customField/delete/${cleanupId}&sk=${encodeURIComponent(cleanupSk)}&isAjax=1`);
      expect((await cleanup.json()).status).toBe('OK');
    }
    tracker.dispose();
  }
});

test('bulk Custom field delete cancellation preserves selected fields', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E FIELD A ${suffix}`, `E2E FIELD B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (action === 'customField/delete') deletes++;
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const formResponse = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(formResponse.status()).toBe(200);
    const formBody = await formResponse.json();
    expect(formBody.status).toBe('OK');
    const choices = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const value = (selector: string) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find((option) => Number(option.value) > 0)?.value;
      return { type: value('#sel-type'), module: value('#sel-module') };
    }, formBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    for (const name of names) {
      const created = await page.request.post('/index.php?r=customField/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, type: choices.type!, module: choices.module!, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblCustomFields"]');
    await expect(control).toHaveAttribute('data-action-route', 'customField/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblCustomFields-menu-lower-right').click();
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
    const read = await page.request.get(`/index.php?r=customField/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=customField/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Custom field delete removes selected fields', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E FIELD A ${suffix}`, `E2E FIELD B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const formResponse = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(formResponse.status()).toBe(200);
    const formBody = await formResponse.json();
    expect(formBody.status).toBe('OK');
    const choices = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const value = (selector: string) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find((option) => Number(option.value) > 0)?.value;
      return { type: value('#sel-type'), module: value('#sel-module') };
    }, formBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    for (const name of names) {
      const created = await page.request.post('/index.php?r=customField/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, type: choices.type!, module: choices.module!, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblCustomFields"]');
    await expect(control).toHaveAttribute('data-action-route', 'customField/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblCustomFields-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'customField/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Fields deleted');
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=customField/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).not.toContain(`data-item-id="${id}"`);
      expect(body.data.html).not.toContain(names[index]!);
    }
    ids.length = 0;
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=customField/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Custom field delete reconciles a synthetic ERROR outcome', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E FIELD A ${suffix}`, `E2E FIELD B ${suffix}`];
  const ids: string[] = [];
  const envelope = { status: 'ERROR', description: 'Synthetic bulk custom field delete error', messages: [], data: null };
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const formResponse = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(formResponse.status()).toBe(200);
    const formBody = await formResponse.json();
    expect(formBody.status).toBe('OK');
    const choices = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const value = (selector: string) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find((option) => Number(option.value) > 0)?.value;
      return { type: value('#sel-type'), module: value('#sel-module') };
    }, formBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    for (const name of names) {
      const created = await page.request.post('/index.php?r=customField/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, type: choices.type!, module: choices.module!, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblCustomFields"]');
    await expect(control).toHaveAttribute('data-action-route', 'customField/delete');
    await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'GET' && parseActionRoute(route.request().url()) === 'customField/delete') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblCustomFields-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'customField/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result).toEqual(envelope);
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(1);
    const read = await page.request.get(`/index.php?r=customField/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    if (security) for (const id of ids) await page.request.get(`/index.php?r=customField/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('Tag delete cancellation preserves the tag', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.tags.primary);
  const name = FIXTURE.names.tag;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (parseActionRoute(request.url()) === 'tag/delete') deletes++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const grid = page.locator('#data-table-tblTags');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(row).toContainText(name);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'tag/delete');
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
    const read = await page.request.get(`/index.php?r=tag/search&sk=${encodeURIComponent(security)}&isAjax=1`);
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

test('Tag delete removes a disposable tag through the rendered row', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E DELETE TAG ${Date.now()}-${Math.random().toString(36).slice(2)}`;
  let id: string | null = null;
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const created = await page.request.post('/index.php?r=tag/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name, sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblTags');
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
    await expect(control).toHaveAttribute('data-action-route', 'tag/delete');
    await expect(control).toHaveAttribute('data-item-id', id!);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    page.on('request', onRequest);
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `tag/delete/${id}`);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Tag removed');
    await expect.poll(() => refreshes.length).toBe(1);
    expect(new URL(refreshes[0]!.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    expect((await refreshPromise).status()).toBe(200);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=tag/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    expect(body.data.html).not.toContain(`data-item-id="${id}"`);
    expect(body.data.html).not.toContain(name);
    id = null;
  } finally {
    page.off('request', onRequest);
    if (id && security) await page.request.get(`/index.php?r=tag/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Tag delete cancellation preserves selected tags', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E TAG A ${suffix}`, `E2E TAG B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  let deletes = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (action === 'tag/delete') deletes++;
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes++;
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=tag/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblTags');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblTags"]');
    await expect(control).toHaveAttribute('data-action-route', 'tag/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblTags-menu-lower-right').click();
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
    const read = await page.request.get(`/index.php?r=tag/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=tag/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Tag delete removes selected tags', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E TAG A ${suffix}`, `E2E TAG B ${suffix}`];
  const ids: string[] = [];
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=tag/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblTags');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblTags"]');
    await expect(control).toHaveAttribute('data-action-route', 'tag/delete');
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblTags-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'tag/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Tags deleted');
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(page.locator('.toast-error, .toast-warning')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(0);
    const read = await page.request.get(`/index.php?r=tag/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).not.toContain(`data-item-id="${id}"`);
      expect(body.data.html).not.toContain(names[index]!);
    }
    ids.length = 0;
  } finally {
    page.off('request', onRequest);
    if (security) for (const id of ids) await page.request.get(`/index.php?r=tag/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});

test('bulk Tag delete reconciles a synthetic ERROR outcome', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2)}`;
  const names = [`E2E TAG A ${suffix}`, `E2E TAG B ${suffix}`];
  const ids: string[] = [];
  const envelope = { status: 'ERROR', description: 'Synthetic bulk tag delete error', messages: [], data: null };
  let security: { sk: string; csrf: string } | null = null;
  const refreshes: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'itemManager/index') refreshes.push(request);
  };
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    for (const name of names) {
      const created = await page.request.post('/index.php?r=tag/saveCreate', {
        headers: { 'X-CSRF': security.csrf }, form: { name, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblTags');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const name of names) {
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      ids.push(id!);
      await row.locator('label.mdl-checkbox').click();
      await expect(row).toHaveClass(/is-selected/);
    }
    const control = panel.locator('[data-onclick="appMgmt/delete"][data-selection="#data-table-tblTags"]');
    await expect(control).toHaveAttribute('data-action-route', 'tag/delete');
    await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'GET' && parseActionRoute(route.request().url()) === 'tag/delete') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', onRequest);
    await panel.locator('#menu-tblTags-menu-lower-right').click();
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'tag/delete');
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await dialog.locator('#positive').click();
    const response = await responsePromise;
    const params = new URL(response.url()).searchParams;
    expect(params.get('isAjax')).toBe('1');
    expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
    expect(response.status()).toBe(200);
    const result = await response.json();
    expect(result).toEqual(envelope);
    const refreshed = await refreshPromise;
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect.poll(() => refreshes.length).toBe(1);
    await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(1);
    const read = await page.request.get(`/index.php?r=tag/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const body = await read.json();
    expect(body.status).toBe('OK');
    for (const [index, id] of ids.entries()) {
      expect(body.data.html).toContain(`data-item-id="${id}"`);
      expect(body.data.html).toContain(names[index]!);
    }
  } finally {
    page.off('request', onRequest);
    await page.unroute('**/index.php?**');
    if (security) for (const id of ids) await page.request.get(`/index.php?r=tag/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    tracker.dispose();
  }
});
