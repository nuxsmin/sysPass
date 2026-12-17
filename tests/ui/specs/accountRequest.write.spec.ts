// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Request, Response, Route } from '@playwright/test';
import { FIXTURE, RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

test('Request Modification sends once while pending and keeps a rejected draft', async ({ sessionPage: owner, isolatedPage: actor }) => {
  const { page } = actor;
  const ownerTracker = new ActionTracker(owner.page, owner.context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const saveRoute = `account/saveRequest/${accountId}`;
  const matchesSave = (request: Request) =>
    request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute;
  const matchesSaveResponse = (response: Response) => matchesSave(response.request());
  const form = page.locator('#frmRequestModify');
  const description = form.locator('[name="description"]');
  const send = page.locator('button[form="frmRequestModify"]');
  const reason = `Account request fixture ${Date.now()}`;

  try {
    await openSeededShell(owner.page, ownerTracker, owner.session);
    const sk = await owner.page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const readOwner = async (route: string, search = '') => {
      const response = await owner.page.request.get(`/index.php?r=${route}&sk=${encodeURIComponent(sk)}&isAjax=1${search}`);
      expect(response.status()).toBe(200);
      const body = await response.json();
      expect(body.status).toBe('OK');
      expect(typeof body.data.html).toBe('string');
      return String(body.data.html);
    };
    const notificationIds = async () => owner.page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      return Array.from(doc.querySelectorAll('tr[data-item-id]'), (row) => row.getAttribute('data-item-id'));
    }, await readOwner('notification/search', '&count=1000'));
    const baseline = await notificationIds();
    expect(baseline.length).toBeLessThan(996);
    const newNotifications = async (previous: (string | null)[]) =>
      (await notificationIds()).filter((id) => !previous.includes(id));

    await loginThroughUi(page, RESTRICTED_CREDENTIALS);
    const openForm = async () => {
      await page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
      await page.locator('.item-actions [data-action-route="account/requestAccess"]').click();
      await expect(form).toBeVisible();
    };
    const sendDraft = async (draft: string) => {
      await description.fill(draft);
      const response = page.waitForResponse(matchesSaveResponse);
      await send.click();
      return response;
    };
    const expectSuccess = async (response: Response) => {
      expect(response.status()).toBe(200);
      expect((await response.json()).status).toBe('OK');
      await expect(form).toHaveCount(0);
    };

    await openForm();
    await description.fill(reason);
    const button = await send.boundingBox();
    if (button === null) throw new Error('Send button has no bounding box');

    let release!: () => void;
    const pending = new Promise<void>((resolve) => { release = resolve; });
    const posts: Request[] = [];
    const responses: Response[] = [];
    const recordResponse = (response: Response) => {
      if (matchesSaveResponse(response)) responses.push(response);
    };
    const holdSave = async (route: Route) => {
      if (matchesSave(route.request())) {
        posts.push(route.request());
        await pending;
      }
      await route.continue();
    };
    await page.route('**/index.php?**', holdSave);
    page.on('response', recordResponse);
    try {
      const firstResponse = page.waitForResponse(matchesSaveResponse);
      await send.click();
      await expect.poll(() => posts.length).toBe(1);
      await page.mouse.click(button.x + button.width / 2, button.y + button.height / 2);
      release();
      await expectSuccess(await firstResponse);
      await expect.poll(() => responses.length).toBe(posts.length);
      await Promise.all(responses.map((response) => response.finished()));
      expect.soft(posts.map((request) => new URLSearchParams(request.postData() ?? '').get('description'))).toEqual([reason]);
    } finally {
      release();
      await page.unrouteAll({ behavior: 'wait' });
      page.off('response', recordResponse);
    }

    const added = await newNotifications(baseline);
    expect.soft(added).toHaveLength(1);
    for (const id of added) {
      expect(await readOwner(`notification/view/${id}`)).toContain(reason);
    }

    for (let used = added.length; used < 3; used++) {
      await openForm();
      await expectSuccess(await sendDraft(`Rate limit fixture ${used}`));
    }
    const beforeReject = await notificationIds();
    expect(beforeReject.length - baseline.length).toBe(3);

    await openForm();
    const draft = `Rejected ${reason}\nKeep the complete description.`;
    const url = page.url();
    const rejection = await sendDraft(draft);
    expect(rejection.status()).toBe(400);
    expect(await rejection.json()).toMatchObject({
      status: 'ERROR',
      description: expect.stringContaining('Maximum number of requests exceeded'),
    });
    await expect(page.locator('.toast-error').filter({ hasText: 'Maximum number of requests exceeded' })).toBeVisible();
    await expect(form).toBeVisible();
    await expect(description).toHaveValue(draft);
    await expect(page).toHaveURL(url);
    await expect(send).toBeEnabled();
    expect(await newNotifications(beforeReject)).toEqual([]);
  } finally {
    ownerTracker.dispose();
  }
});
