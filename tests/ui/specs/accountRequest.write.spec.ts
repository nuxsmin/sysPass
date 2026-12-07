// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { FIXTURE, RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

const cases = {
  rejection: 'account modification request rejects a blank description',
  success: 'account modification request shows success and returns to accounts',
  readback: 'account modification request persists an owner notification',
} as const;

for (const [scenario, title] of Object.entries(cases)) {
  test(title, async ({
    sessionPage: owner,
    isolatedPage: { page, context },
  }) => {
    const ownerTracker = new ActionTracker(owner.page, owner.context, { sessionEstablished: false });
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const accountId = FIXTURE.ids.accounts.parent;
    const requestRoute = `account/requestAccess/${accountId}`;
    const saveRoute = `account/saveRequest/${accountId}`;
    const nextRoute = 'account/index';
    const reason = `Synthetic account modification request ${Date.now()}`;

    try {
      if (scenario !== 'success') {
        await openSeededShell(owner.page, ownerTracker, owner.session);
      }
      const readNotifications = async () => {
        const response = await owner.page.request.get(
          '/index.php?r=notification/search&count=1000&isAjax=1',
        ).catch(() => {
          throw new Error('Independent owner notification read failed');
        });
        expect(response.status()).toBe(200);
        const envelope = await response.json();
        expect(envelope.status).toBe('OK');
        expect(typeof envelope.data.html).toBe('string');
        const rows = await owner.page.evaluate((html: string) => {
          const document = new DOMParser().parseFromString(html, 'text/html');
          return Array.from(document.querySelectorAll('#data-rows-tblNotifications tr[data-item-id]'),
            (row) => row.getAttribute('data-item-id'));
        }, envelope.data.html);
        expect(rows.length).toBeLessThan(1000);
        return rows;
      };

      await loginThroughUi(page, RESTRICTED_CREDENTIALS);
      await page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
      const control = page.locator('.item-actions [data-action-route="account/requestAccess"]');
      await expect(control).toHaveAttribute('data-item-id', String(accountId));
      const open = page.waitForResponse((response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === requestRoute);
      await control.click();
      expect((await open).status()).toBe(200);

      const form = page.locator('#frmRequestModify');
      await expect(form).toHaveAttribute('data-onsubmit', 'account/request');
      await expect(form).toHaveAttribute('data-action-route', 'account/saveRequest');
      await expect(form).toHaveAttribute('data-item-id', String(accountId));
      const description = form.locator('[name="description"]');
      const submit = page.locator('button[form="frmRequestModify"]');
      const save = async (value: string) => {
        await description.fill(value);
        const saved = page.waitForResponse((response) =>
          response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute);
        await submit.click();
        const response = await saved;
        const fields = new URLSearchParams(response.request().postData() ?? '');
        expect(fields.get('description')).toBe(value);
        expect(fields.get('isAjax')).toBe('1');
        expect(Boolean(fields.get('sk'))).toBe(true);
        expect(Boolean(response.request().headers()['x-csrf'])).toBe(true);
        return response;
      };

      const before = scenario === 'success' ? [] : await readNotifications();
      if (scenario !== 'success') expect(before).toContain(String(FIXTURE.ids.notifications.sticky));
      let indexRequests = 0;
      page.on('request', (request) => {
        if (request.method() === 'GET' && parseActionRoute(request.url()) === nextRoute) indexRequests++;
      });

      if (scenario === 'rejection') {
        const since = Date.now();
        const rejected = await save('   ');
        expect(rejected.status()).toBe(400);
        const envelope = await rejected.json();
        expect(envelope).toMatchObject({ status: 'ERROR', description: 'A description is needed' });
        await expect(page.locator('.toast-error .toast-message')).toContainText(envelope.description);
        await expect(page.locator('.toast-success')).toHaveCount(0);
        await tracker.waitForQuiet(since);
        expect(indexRequests).toBe(0);
        await expect(description).toHaveValue('   ');
        const after = await readNotifications();
        expect(after.sort()).toEqual(before.sort());
        return;
      }
      const index = page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === nextRoute);
      const accepted = await save(reason);
      expect(accepted.status()).toBe(200);
      const envelope = await accepted.json();
      expect(envelope).toMatchObject({ status: 'OK', data: { itemId: accountId, nextAction: nextRoute } });
      expect(envelope.description).toEqual(expect.any(String));
      expect(envelope.description.trim()).not.toBe('');
      await expect(page.locator('.toast-success .toast-message')).toHaveText(envelope.description);
      expect((await index).status()).toBe(200);
      await expect(form).toHaveCount(0);
      expect(indexRequests).toBe(1);

      if (scenario === 'readback') {
        const after = await readNotifications();
        const newIds = after.filter((id) => !before.includes(id));
        expect(newIds).toEqual([expect.stringMatching(/^\d+$/)]);
        const notification = await owner.page.request.get(
          `/index.php?r=notification/view/${newIds[0]}&isAjax=1`,
        ).catch(() => {
          throw new Error('Independent owner notification detail read failed');
        });
        expect(notification.status()).toBe(200);
        const result = await notification.json();
        expect(result.status).toBe('OK');
        expect(typeof result.data.html).toBe('string');
        expect(result.data.html.includes(reason)).toBe(true);
        expect(result.data.html.includes(FIXTURE.names.parentAccount)).toBe(true);
      }
    } finally {
      tracker.dispose();
      ownerTracker.dispose();
    }
  });
}
