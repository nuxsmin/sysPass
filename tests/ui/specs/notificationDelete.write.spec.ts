// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Request as PlaywrightRequest } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

for (const [action, outcome] of [
  ['dismiss', 'OK'],
  ['dismiss', 'WARNING'],
  ['dismiss', 'ERROR'],
  ['delete', 'OK'],
  ['delete', 'transport'],
] as const) {
  test(`notification ${action} reconciles ${outcome}`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const name = `E2E-${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const batch = outcome === 'WARNING';
    const changed = outcome === 'OK' || batch;
    const requests: string[] = [];
    const onRequest = (request: PlaywrightRequest) => {
      const route = parseActionRoute(request.url());
      if (route === 'notification/search' || route === 'notification/index' || route === 'items/notifications') {
        requests.push(`${request.method()} ${route}`);
      }
    };

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
      const security = await page.evaluate(() => {
        const app = (0, eval)('sysPassApp');
        return { sk: app.sk.get(), csrf: app.config.CSRF };
      });
      const post = async (route: string, fields: Record<string, string> = {}) => {
        const response = await page.request.post(`/index.php?r=notification/${route}`, {
          headers: { 'X-CSRF': security.csrf },
          form: { ...fields, sk: security.sk, isAjax: '1' },
        });
        expect(response.status()).toBe(200);
        expect((await response.json()).status).toBe('OK');
      };
      const read = async (route: string) => {
        const response = await page.request.get('/index.php', {
          params: { r: route, sk: security.sk, isAjax: '1', count: '1000' },
        });
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(body.status).toBe('OK');
        return body.data;
      };
      const fields = { notification_type: 'notice', notification_component: 'test' };
      await post('saveCreate', {
        ...fields, notification_description: name, notification_user: String(FIXTURE.ids.users.admin),
      });
      const globalName = `Global-${Date.now()}`;
      if (batch) {
        await post('saveCreate', { ...fields, notification_description: globalName, notification_sticky: '1' });
      }

      await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.notification);
      const grid = page.locator('#data-table-tblNotifications');
      const row = grid.locator('tr').filter({ hasText: name });
      const globalRow = grid.locator('tr').filter({ hasText: globalName });
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      const route = `notification/${action}`;
      const target = batch ? route : `${route}/${id}`;
      const initialCount = (await read('items/notifications')).count;
      const globalId = batch ? await globalRow.getAttribute('data-item-id') : null;
      if (batch) {
        await expect(globalRow.locator('[data-onclick="notification/dismiss"]')).toHaveCount(0);
        await row.locator('label.mdl-checkbox').click();
        await globalRow.locator('label.mdl-checkbox').click();
        await page.locator('#menu-tblNotifications-menu-lower-right').click();
      }
      // A concurrent removal leaves the open grid stale and produces a real rejection.
      if (outcome === 'ERROR') await post(`delete/${id}`);
      if (outcome === 'transport') {
        await page.route('**/index.php?**', (intercept) =>
          new URL(intercept.request().url()).searchParams.get('r') === target
            ? intercept.abort('failed') : intercept.continue(),
        );
      }

      const control = batch
        ? page.locator(`[data-selection][data-onclick="${route}"]`)
        : row.locator(`[data-onclick="${route}"]`);
      await expect(control).toHaveAttribute('data-action-route', route);
      await control.click();
      const confirm = page.locator('#orrsDiag #positive');
      await expect(confirm).toHaveText(action === 'delete' ? 'Remove for everyone' :
        batch ? 'Dismiss selected for me' : 'Dismiss for me');
      page.on('request', onRequest);
      const dispatch = page.waitForRequest(request => new URL(request.url()).searchParams.get('r') === target);
      const badge = outcome === 'transport' ? null :
        page.waitForResponse(response => parseActionRoute(response.url()) === 'items/notifications');
      await confirm.click();
      const request = await dispatch;
      expect(request.method()).toBe('POST');
      const params = new URLSearchParams(request.postData() ?? '');
      expect(Boolean(security.csrf && request.headers()['x-csrf'] === security.csrf)).toBe(true);
      if (security.sk) expect(params.has('sk')).toBe(true);
      expect(params.get('isAjax')).toBe('1');
      expect(params.getAll('items[]').sort()).toEqual(batch ? [id, globalId].sort() : []);

      if (badge) {
        const response = await request.response();
        expect(response?.status()).toBe(200);
        const body = await response!.json();
        expect(body.status).toBe(outcome);
        expect(body.data).toEqual({ succeeded: Number(changed), failed: Number(outcome !== 'OK'), ids: changed ? [Number(id)] : [] });
        const toast = outcome === 'OK' ? '.toast-success' : batch ? '.toast-warning' : '.toast-error';
        const message = batch ? 'Completed 1 of 2 notifications. The rest were unchanged.' : body.description;
        await expect(page.locator(toast)).toContainText(message);
        const badgeResponse = await badge;
        expect(badgeResponse.status()).toBe(200);
        expect((await badgeResponse.json()).data.count).toBe(initialCount - 1);
        const badges = page.locator('.notifications-badge');
        await expect(badges).toHaveCount(2);
        await expect.poll(() => badges.evaluateAll(els => els.map(el => el.getAttribute('data-badge'))))
          .toEqual([String(initialCount - 1), String(initialCount - 1)]);
        expect(requests.sort()).toEqual(changed ? ['GET items/notifications', 'GET notification/search'] : ['GET items/notifications']);
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
        expect(requests).toEqual([]);
      }
      await expect(row).toHaveCount(changed ? 0 : 1);
      if (outcome !== 'OK') await expect(page.locator('.toast-success')).toHaveCount(0);
      const html = (await read('notification/search')).html;
      if (outcome === 'transport') {
        expect(html).toContain(name);
        await post(`delete/${id}`);
      } else {
        expect(html).not.toContain(name);
        expect((await read('items/notifications')).count).toBe(initialCount - 1);
      }
      if (batch) {
        await expect(globalRow).toHaveCount(1);
        expect(html).toContain(globalName);
        await post(`delete/${globalId}`);
      }
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}
