// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { randomUUID } from 'node:crypto';
import type { Request as PlaywrightRequest, Route } from '@playwright/test';

import { DEMO_CREDENTIALS, FIXTURE } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

// WARNING is a simulated client contract, not an outcome emitted by DeleteController.
for (const outcome of ['OK', 'ERROR', 'WARNING', 'transport'] as const) {
  test(`notification delete reconciles a received ${outcome} outcome`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const name = `E2E-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const message = `Synthetic notification ${outcome}`;
    const requests: string[] = [];
    const onRequest = (request: PlaywrightRequest) => {
      const action = parseActionRoute(request.url());
      if (request.method() === 'GET' && (action === 'notification/index' || action === 'items/notifications')) requests.push(action);
    };

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
      const security = await page.evaluate(() => {
        const app = (0, eval)('sysPassApp');
        return { sk: app.sk.get(), csrf: app.config.CSRF };
      });
      const created = await page.request.post('/index.php?r=notification/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { notification_type: 'notice', notification_component: 'test', notification_description: name, notification_user: '1', notification_checkout: '1', sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
      const grid = page.locator('#data-table-tblNotifications');
      const row = grid.locator('tr').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      const control = row.locator('[data-onclick="notification/delete"]');
      await expect(control).toHaveAttribute('data-action-route', 'notification/delete');
      await expect(control).toHaveAttribute('data-action-next', 'notification/index');
      await expect(control).toHaveAttribute('data-item-id', id!);
      const badgeLocator = page.locator('.notifications-badge');
      await expect(badgeLocator.first()).toBeAttached();
      await grid.evaluate((element) => element.setAttribute('data-test-stale-list', 'true'));
      await badgeLocator.evaluateAll((elements) => elements.forEach((element) => element.setAttribute('data-badge', 'stale')));

      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `notification/delete/${id}`) {
          if (outcome === 'transport') await route.abort('failed');
          else await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: outcome, description: message, messages: [], data: null }) });
        } else await route.continue();
      });
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      await control.click();
      await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
      page.on('request', onRequest);
      const dispatch = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `notification/delete/${id}`);
      const badge = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'items/notifications');
      await page.locator('#orrsDiag #positive').click();
      const request = await dispatch;
      expect(new URL(request.url()).searchParams.get('isAjax')).toBe('1');
      if (badge) {
        const badgeResponse = await badge;
        expect(badgeResponse.status()).toBe(200);
        const badgeData = await badgeResponse.json();
        expect(badgeData.status).toBe('OK');
        await expect(grid).not.toHaveAttribute('data-test-stale-list', 'true');
        await expect(grid.locator('tr').filter({ hasText: name })).toHaveCount(1);
        await expect.poll(() => badgeLocator.evaluateAll((elements) => elements.map((element) => element.getAttribute('data-badge'))))
          .toEqual(Array(await badgeLocator.count()).fill(String(badgeData.data.count)));
        expect(requests).toEqual(['notification/index', 'items/notifications']);
        const toast = outcome === 'OK' ? '.toast-success' : outcome === 'ERROR' ? '.toast-error' : '.toast-warning';
        await expect(page.locator(toast).filter({ hasText: message })).toBeVisible();
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
        await page.waitForTimeout(1000);
        expect(requests).toEqual([]);
      }
      if (outcome !== 'OK') await expect(page.locator('.toast-success')).toHaveCount(0);
      const read = await page.request.get(`/index.php?r=notification/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      expect(read.status()).toBe(200);
      expect((await read.json()).data.html).toContain(name);
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}

for (const mode of ['row', 'selection'] as const) {
  for (const outcome of (mode === 'row' ? ['cancel', 'OK'] : ['cancel', 'ERROR', 'OK']) as ('cancel' | 'ERROR' | 'OK')[]) {
    test(`notification ${mode} delete ${outcome} through the rendered control`, async ({ sessionPage: { page, context, session } }) => {
      const tracker = new ActionTracker(page, context, { sessionEstablished: false });
      const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
      const names = mode === 'row' ? [`E2E-N-A-${suffix}`] : [`E2E-N-A-${suffix}`, `E2E-N-B-${suffix}`];
      const ids: string[] = [];
      const requests: string[] = [];
      const envelope = { status: 'ERROR', description: 'Synthetic notification selection error', messages: [], data: null };
      let security: { sk: string; csrf: string } | null = null;
      const onRequest = (request: PlaywrightRequest) => {
        const action = parseActionRoute(request.url());
        if (action === 'notification/delete') requests.push('delete');
        if (request.method() === 'GET' && (action === 'notification/index' || action === 'items/notifications')) requests.push(action);
      };
      try {
        await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
        security = await page.evaluate(() => {
          const app = (0, eval)('sysPassApp');
          return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
        });
        for (const name of names) {
          const created = await page.request.post('/index.php?r=notification/saveCreate', {
            headers: { 'X-CSRF': security.csrf },
            form: { notification_type: 'notice', notification_component: 'test', notification_description: name, notification_user: '1', notification_checkout: '1', sk: security.sk, isAjax: '1' },
          });
          expect(created.status()).toBe(200);
          expect((await created.json()).status).toBe('OK');
        }
        await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
        const grid = page.locator('#data-table-tblNotifications');
        for (const name of names) {
          const row = grid.locator('tr').filter({ hasText: name });
          await expect(row).toHaveCount(1);
          const id = await row.getAttribute('data-item-id');
          expect(id).toMatch(/^\d+$/);
          ids.push(id!);
          if (mode === 'selection') {
            await row.locator('label.mdl-checkbox').click();
            await expect(row).toHaveClass(/is-selected/);
          }
        }
        const control = mode === 'row'
          ? grid.locator(`tr[data-item-id="${ids[0]}"] [data-onclick="notification/delete"]`)
          : page.locator('[data-onclick="notification/delete"][data-selection="#data-table-tblNotifications"]');
        await expect(control).toHaveAttribute('data-action-route', 'notification/delete');
        await expect(control).toHaveAttribute('data-action-next', 'notification/index');
        if (mode === 'row') await expect(control).toHaveAttribute('data-item-id', ids[0]!);
        if (outcome === 'ERROR') await page.route('**/index.php?**', async (route) => {
          if (route.request().method() === 'GET' && parseActionRoute(route.request().url()) === 'notification/delete') {
            await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
          } else await route.continue();
        });
        await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
        page.on('request', onRequest);
        if (mode === 'selection') await page.locator('#menu-tblNotifications-menu-lower-right').click();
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
          expect(requests).toEqual([]);
          await expect(page.locator('.toast-success')).toHaveCount(0);
        } else {
          const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'notification/delete');
          const listPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'notification/index');
          const badgePromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'items/notifications');
          await dialog.locator('#positive').click();
          const response = await responsePromise;
          expect(
            Boolean(security.csrf) && (await response.request().headerValue('x-csrf')) === security.csrf,
            'The browser must send the current session CSRF token',
          ).toBe(true);
          const params = new URL(response.url()).searchParams;
          expect(params.get('isAjax')).toBe('1');
          if (mode === 'row') expect(params.get('r')).toBe(`notification/delete/${ids[0]}`);
          else expect(params.getAll('items[]').sort()).toEqual([...ids].sort());
          expect(response.status()).toBe(200);
          const result = await response.json();
          if (outcome === 'OK') {
            expect(result.status).toBe('OK');
            expect(result.description).toBe(mode === 'row' ? 'Notification deleted' : 'Notifications deleted');
          } else expect(result).toEqual(envelope);
          expect((await listPromise).status()).toBe(200);
          expect((await badgePromise).status()).toBe(200);
          expect(requests).toEqual(['delete', 'notification/index', 'items/notifications']);
          for (const id of ids) await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(outcome === 'OK' ? 0 : 1);
          if (outcome === 'OK') await expect(page.locator('.toast-success').filter({ hasText: result.description })).toBeVisible();
          else {
            await expect(page.locator('.toast-error').filter({ hasText: envelope.description })).toBeVisible();
            await expect(page.locator('.toast-success')).toHaveCount(0);
          }
        }
        const read = await page.request.get(`/index.php?r=notification/search&count=1000&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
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
        if (security) for (const id of ids) await page.request.get(`/index.php?r=notification/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`, {
          headers: { 'X-CSRF': security.csrf },
        });
        tracker.dispose();
      }
    });
  }
}

test('notification select all submits only eligible rows and requires the current CSRF token', async ({
  sessionPage: admin,
  isolatedPage: demo,
}) => {
  const adminTracker = new ActionTracker(admin.page, admin.context, { sessionEstablished: false });
  const demoTracker = new ActionTracker(demo.page, demo.context, { sessionEstablished: false });
  const suffix = randomUUID();
  const owned = [`E2E A ${suffix.slice(0, 8)}`, `E2E B ${suffix.slice(0, 8)}`];
  let removeCreatedRows: (() => Promise<void>) | undefined;
  try {
    await runTierBIndex(admin.page, adminTracker, admin.session, TIER_B_INDEX_CASES.notification);
    const adminSecurity = await admin.page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF ?? '') };
    });
    await loginThroughUi(demo.page, DEMO_CREDENTIALS);
    demoTracker.setSessionEstablished(true);
    await demo.page.waitForFunction("typeof sysPassApp !== 'undefined' && Boolean(sysPassApp.config.CSRF)");
    const security = await demo.page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF ?? '') };
    });
    const tokenFormat = /^v2\.[a-f0-9]{64}$/;
    expect(tokenFormat.test(security.csrf) && tokenFormat.test(adminSecurity.csrf)).toBe(true);
    expect(adminSecurity.csrf !== security.csrf).toBe(true);

    const readSearch = async (search = ''): Promise<string> => {
      const query = new URLSearchParams({ r: 'notification/search', sk: security.sk, isAjax: '1', count: '1000', search });
      const read = await demo.page.request.get(`/index.php?${query}`, { headers: { 'X-CSRF': security.csrf } });
      expect(read.status()).toBe(200);
      const body = await read.json();
      expect(body.status).toBe('OK');
      return body.data.html;
    };
    const readOwnedIds = async () => {
      const html = await readSearch(suffix);
      return demo.page.evaluate(({ html, owned }) => {
        const document = new DOMParser().parseFromString(html, 'text/html');
        return Array.from(document.querySelectorAll('tbody tr[data-item-id]'))
          .filter((row) => owned.some((name) => row.textContent?.includes(name)))
          .map((row) => row.getAttribute('data-item-id'));
      }, { html, owned });
    };
    // Register cleanup before creating either row so a partially completed setup is covered.
    removeCreatedRows = async () => {
      for (const id of await readOwnedIds()) {
        expect(id).toMatch(/^\d+$/);
        const query = new URLSearchParams({ r: `notification/delete/${id}`, sk: adminSecurity.sk, isAjax: '1' });
        const deleted = await admin.page.request.get(`/index.php?${query}`, { headers: { 'X-CSRF': adminSecurity.csrf } });
        expect(deleted.status()).toBe(200);
        expect((await deleted.json()).status).toBe('OK');
      }
    };

    for (const name of owned) {
      const created = await admin.page.request.post('/index.php?r=notification/saveCreate', {
        headers: { 'X-CSRF': adminSecurity.csrf },
        form: {
          notification_type: 'notice',
          notification_component: suffix,
          notification_description: name,
          notification_user: String(FIXTURE.ids.users.demo),
          notification_checkout: '1',
          sk: adminSecurity.sk,
          isAjax: '1',
        },
      });
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
    }

    await navigateTierBIndex(demo.page, demoTracker, TIER_B_INDEX_CASES.notification);

    const grid = demo.page.locator('#data-table-tblNotifications');
    const eligibleIds: string[] = [];
    for (const name of owned) {
      const row = grid.locator('tbody tr').filter({ hasText: name });
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      eligibleIds.push(id!);
    }
    expect((await readOwnedIds()).sort()).toEqual([...eligibleIds].sort());
    const stickyId = String(FIXTURE.ids.notifications.sticky);
    const stickyRow = grid.locator(`tbody tr[data-item-id="${stickyId}"]`);
    await expect(stickyRow).toContainText(FIXTURE.names.stickyNotification);
    await expect(stickyRow).toHaveAttribute('data-selection-disabled', '');
    await expect(stickyRow.locator('input[type="checkbox"], [data-onclick="notification/delete"]')).toHaveCount(0);

    await grid.locator('thead label.mdl-checkbox').click();
    await expect(grid.locator('tbody tr.is-selected')).toHaveCount(eligibleIds.length);
    const selectedIds = await grid.locator('tbody tr.is-selected').evaluateAll((rows) =>
      rows.map((row) => row.getAttribute('data-item-id')).sort(),
    );
    expect(selectedIds).toEqual([...eligibleIds].sort());
    await expect(stickyRow).not.toHaveClass(/is-selected/);
    // Verify request construction also excludes a row carrying a stale selection class.
    await stickyRow.evaluate((element) => element.classList.add('is-selected'));

    for (const tokenMode of ['missing', 'wrong', 'current'] as const) {
      let sendsSessionToken = false;
      const pattern = '**/index.php?**';
      const stripOrReplaceToken = async (route: Route) => {
        const request = route.request();
        if (request.method() !== 'GET' || parseActionRoute(request.url()) !== 'notification/delete') {
          await route.continue();
          return;
        }
        const headers = request.headers();
        sendsSessionToken = headers['x-csrf'] === security.csrf;
        if (tokenMode === 'missing') delete headers['x-csrf'];
        if (tokenMode === 'wrong') headers['x-csrf'] = adminSecurity.csrf;
        await route.continue({ headers });
      };
      if (tokenMode !== 'current') await demo.page.route(pattern, stripOrReplaceToken);
      try {
        await demo.page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
        await demo.page.locator('#menu-tblNotifications-menu-lower-right').click();
        await demo.page.locator('[data-onclick="notification/delete"][data-selection="#data-table-tblNotifications"]').click();
        const dialog = demo.page.locator('#orrsDiag');
        await expect(dialog.locator('#alert-text')).toBeVisible();
        const responsePromise = demo.page.waitForResponse((response) =>
          response.request().method() === 'GET' && parseActionRoute(response.url()) === 'notification/delete',
        );
        await dialog.locator('#positive').click();
        const response = await responsePromise;
        if (tokenMode === 'current') {
          sendsSessionToken = (await response.request().headerValue('x-csrf')) === security.csrf;
        }
        expect(sendsSessionToken, 'The browser must send the current session CSRF token').toBe(true);
        expect(new URL(response.url()).searchParams.getAll('items[]').sort()).toEqual([...eligibleIds].sort());
        expect(response.status()).toBe(tokenMode === 'current' ? 200 : 403);
        const result = await response.json();
        expect(result.status).toBe(tokenMode === 'current' ? 'OK' : 'ERROR');
        expect(result.description).toBe(tokenMode === 'current' ? 'Notifications deleted' : 'Invalid request token');
        const toast = tokenMode === 'current' ? '.toast-success' : '.toast-error';
        await expect(demo.page.locator(toast).filter({ hasText: result.description })).toBeVisible();

        const html = await readSearch();
        for (const id of eligibleIds) {
          expect(html.includes(`data-item-id="${id}"`)).toBe(tokenMode !== 'current');
        }
        expect(html.includes(`data-item-id="${stickyId}"`)).toBe(true);
      } finally {
        if (tokenMode !== 'current') await demo.page.unroute(pattern, stripOrReplaceToken);
      }
    }
  } finally {
    try {
      await removeCreatedRows?.();
    } finally {
      adminTracker.dispose();
      demoTracker.dispose();
    }
  }
});
