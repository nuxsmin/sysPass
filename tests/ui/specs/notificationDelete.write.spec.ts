// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest } from '@playwright/test';

import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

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
        if (security) for (const id of ids) await page.request.get(`/index.php?r=notification/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
        tracker.dispose();
      }
    });
  }
}
