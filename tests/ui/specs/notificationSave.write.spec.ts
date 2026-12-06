// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Page, Request as PlaywrightRequest } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

interface SecurityTokens {
  sk: string;
  csrf: string;
}

async function getSecurityTokens(page: Page): Promise<SecurityTokens> {
  return page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: app.sk.get(), csrf: app.config.CSRF };
  });
}

async function createSyntheticNotification(
  page: Page,
  security: SecurityTokens,
  fields: { type: string; component: string; description: string; checked?: boolean },
): Promise<void> {
  const form: Record<string, string> = {
    notification_type: fields.type,
    notification_component: fields.component,
    notification_description: fields.description,
    notification_user: String(FIXTURE.ids.users.admin),
    sk: security.sk,
    isAjax: '1',
  };
  if (fields.checked) {
    form.notification_checkout = '1';
  }

  const created = await page.request.post('/index.php?r=notification/saveCreate', {
    headers: { 'X-CSRF': security.csrf },
    form,
  });
  expect(created.status()).toBe(200);
  const body = (await created.json()) as { status?: string };
  expect(body.status).toBe('OK');
}

async function deleteNotificationById(
  page: Page,
  security: SecurityTokens,
  id: string,
): Promise<void> {
  await page.request.get(
    `/index.php?r=notification/delete/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
    { headers: { 'X-CSRF': security.csrf } },
  );
}

async function readNotificationSearch(page: Page, security: SecurityTokens): Promise<string> {
  const response = await page.request.get(
    `/index.php?r=notification/search&count=1000&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
  );
  expect(response.status()).toBe(200);
  const body = (await response.json()) as { status?: string; data?: { html?: string } };
  expect(body.status).toBe('OK');
  return body.data?.html ?? '';
}

async function readNotificationView(
  page: Page,
  security: SecurityTokens,
  id: string,
): Promise<string> {
  const response = await page.request.get(
    `/index.php?r=notification/view/${id}&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
  );
  expect(response.status()).toBe(200);
  const body = (await response.json()) as { status?: string; data?: { html?: string } };
  expect(body.status).toBe('OK');
  return body.data?.html ?? '';
}

function shortId(): string {
  return `${Date.now().toString(36)}-${Math.random().toString(36).slice(2, 6)}`;
}

test('notification create dispatches notification/saveCreate, closes modal, refreshes list and badge, and persists', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = shortId();
  const type = 'Notice';
  const component = `NCmp-${suffix}`;
  const description = `NDsc-${suffix}`;
  const requests: string[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && (action === 'notification/index' || action === 'items/notifications')) {
      requests.push(action);
    }
  };
  let security: SecurityTokens | null = null;
  let createdId: string | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);

    const initialBadgeRead = await page.request.get(
      `/index.php?r=items/notifications&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
    );
    expect(initialBadgeRead.status()).toBe(200);
    const initialBadgeJson = (await initialBadgeRead.json()) as {
      status?: string;
      data?: { count?: number };
    };
    expect(initialBadgeJson.status).toBe('OK');
    const initialBadgeCount = initialBadgeJson.data?.count ?? 0;

    const addButton = page.locator(
      'button[data-onclick="notification/show"][data-action-route="notification/create"]',
    );
    await expect(addButton).toBeVisible();

    const createFormResponse = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        parseActionRoute(response.url()) === 'notification/create',
    );
    await addButton.click();
    expect((await createFormResponse).status()).toBe(200);

    const form = page.locator('#box-popup #frmNotices');
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-onsubmit', 'notification/save');
    await expect(form).toHaveAttribute('data-route', 'notification/saveCreate');
    await expect(form).toHaveAttribute('data-action-next', 'notification/index');

    await form.locator('#notification_type').fill(type);
    await form.locator('#notification_component').fill(component);
    await form.locator('#notification_description').fill(description);
    const userSelected = await form.locator('#notification_user').evaluate((element, userId) => {
      const select = element as HTMLSelectElement & {
        selectize?: { setValue(value: string, silent?: boolean): void };
      };
      if (!select.selectize) return false;
      select.selectize.setValue(userId, true);
      return select.value === userId;
    }, String(FIXTURE.ids.users.admin));
    expect(userSelected).toBe(true);

    const grid = page.locator('#data-table-tblNotifications');
    const badgeLocator = page.locator('.notifications-badge');
    await expect(badgeLocator.first()).toBeAttached();
    await grid.evaluate((element) => element.setAttribute('data-test-stale-list', 'true'));
    await badgeLocator.evaluateAll((elements) =>
      elements.forEach((element) => element.setAttribute('data-badge', 'stale')),
    );
    await page.locator('#toast-container').evaluateAll((nodes) =>
      nodes.forEach((node) => node.remove()),
    );

    page.on('request', onRequest);
    const saveResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        parseActionRoute(response.url()) === 'notification/saveCreate',
    );
    const badgeResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        parseActionRoute(response.url()) === 'items/notifications',
    );

    await page.locator('#box-popup button[form="frmNotices"]').click();

    const saveResponse = await saveResponsePromise;
    expect(saveResponse.status()).toBe(200);
    const postParams = new URLSearchParams(saveResponse.request().postData() ?? '');
    expect(postParams.get('notification_type')).toBe(type);
    expect(postParams.get('notification_component')).toBe(component);
    expect(postParams.get('notification_description')).toBe(description);
    expect(postParams.get('notification_user')).toBe(String(FIXTURE.ids.users.admin));

    const saveJson = (await saveResponse.json()) as { status?: string; description?: string };
    expect(saveJson.status).toBe('OK');
    expect(saveJson.description).toMatch(/\S/);

    const badgeResponse = await badgeResponsePromise;
    expect(badgeResponse.status()).toBe(200);
    const badgeData = (await badgeResponse.json()) as {
      status?: string;
      data?: { count?: number };
    };
    expect(badgeData.status).toBe('OK');
    expect(badgeData.data?.count).toBe(initialBadgeCount + 1);

    await expect(page.locator('#box-popup #frmNotices')).toHaveCount(0);
    await expect(
      page.locator('.toast-success').filter({ hasText: saveJson.description ?? '' }),
    ).toBeVisible();
    await expect(page.locator('.toast-error')).toHaveCount(0);
    await expect(page.locator('.toast-warning')).toHaveCount(0);

    await expect(grid).not.toHaveAttribute('data-test-stale-list', 'true');
    const createdRow = grid.locator('tr').filter({ hasText: description });
    await expect(createdRow).toHaveCount(1);
    const id = await createdRow.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    createdId = id;

    await expect
      .poll(() =>
        badgeLocator.evaluateAll((elements) =>
          elements.map((element) => element.getAttribute('data-badge')),
        ),
      )
      .toEqual(Array(await badgeLocator.count()).fill(String(badgeData.data?.count)));
    expect(requests).toEqual(['notification/index', 'items/notifications']);

    const searchHtml = await readNotificationSearch(page, security);
    expect(searchHtml).toContain(description);
    expect(searchHtml).toContain(component);

    const viewHtml = await readNotificationView(page, security, createdId!);
    expect(viewHtml).toContain(component);
    expect(viewHtml).toContain(description);
  } finally {
    page.off('request', onRequest);
    if (createdId && security) {
      await deleteNotificationById(page, security, createdId);
    }
    tracker.dispose();
  }
});

test('notification create shows the live missing-recipient rejection and preserves the draft', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = shortId();
  const draft = {
    notification_type: 'Notice',
    notification_component: `Rejected component ${suffix}`,
    notification_description: `Rejected description ${suffix}`,
  };
  const route = 'notification/saveCreate';

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    const security = await getSecurityTokens(page);
    await page.locator('button[data-onclick="notification/show"][data-action-route="notification/create"]').click();

    const form = page.locator('#box-popup #frmNotices');
    const recipient = form.locator('#notification_user');
    const save = page.locator('#box-popup button[form="frmNotices"]');
    await expect(form).toHaveAttribute('data-onsubmit', 'notification/save');
    await expect(form).toHaveAttribute('data-route', route);
    for (const [field, value] of Object.entries(draft)) {
      await form.locator(`[name="${field}"]`).fill(value);
    }
    await expect(recipient).toHaveValue('');
    await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));

    const attemptedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'POST' && parseActionRoute(response.url()) === route,
      ),
      save.click(),
    ]);
    const params = new URLSearchParams(rejected.request().postData() ?? '');
    for (const [field, value] of Object.entries(draft)) {
      expect(params.get(field)).toBe(value);
    }
    expect(params.get('notification_user') ?? '').toBe('');
    const error = { status: 'ERROR', description: 'A target  is needed', data: null };
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual(error);

    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
    await tracker.waitForQuiet(attemptedAt);
    expect(tracker.actionCount(route, attemptedAt)).toBe(1);
    expect(tracker.actionCount('notification/index', attemptedAt)).toBe(0);
    expect(tracker.actionCount('items/notifications', attemptedAt)).toBe(0);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-route', route);
    for (const [field, value] of Object.entries(draft)) {
      await expect(form.locator(`[name="${field}"]`)).toHaveValue(value);
    }
    await expect(recipient).toHaveValue('');
    await expect(save).toBeEnabled();

    const searchHtml = await readNotificationSearch(page, security);
    expect(searchHtml).not.toContain(draft.notification_component);
    expect(searchHtml).not.toContain(draft.notification_description);
  } finally {
    tracker.dispose();
  }
});

test('notification edit dispatches notification/saveEdit/{id}, closes modal, refreshes list and badge, and persists', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = shortId();
  const origComponent = `OCmp-${suffix}`;
  const origDescription = `ODsc-${suffix}`;
  const updatedType = 'Warning';
  const updatedComponent = `ECmp-${suffix}`;
  const updatedDescription = `EDsc-${suffix}`;
  const requests: string[] = [];
  const onRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && (action === 'notification/index' || action === 'items/notifications')) {
      requests.push(action);
    }
  };
  let security: SecurityTokens | null = null;
  let createdId: string | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);

    await createSyntheticNotification(page, security, {
      type: 'Notice',
      component: origComponent,
      description: origDescription,
      checked: false,
    });

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    const grid = page.locator('#data-table-tblNotifications');
    const row = grid.locator('tr').filter({ hasText: origDescription });
    await expect(row).toHaveCount(1);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    createdId = id;

    const editControl = row.locator('[data-onclick="notification/show"][data-action-route="notification/edit"]');
    await expect(editControl).toHaveAttribute('data-item-id', id!);

    const editFormResponse = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `notification/edit/${id}`,
    );
    await editControl.click();
    expect((await editFormResponse).status()).toBe(200);

    const form = page.locator('#box-popup #frmNotices');
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-onsubmit', 'notification/save');
    await expect(form).toHaveAttribute('data-route', `notification/saveEdit/${id}`);
    await expect(form).toHaveAttribute('data-action-next', 'notification/index');

    await form.locator('#notification_type').fill(updatedType);
    await form.locator('#notification_component').fill(updatedComponent);
    await form.locator('#notification_description').fill(updatedDescription);
    await form.locator('label[for="notification_checkout"]').click();
    await expect(form.locator('#notification_checkout')).toBeChecked();

    const badgeLocator = page.locator('.notifications-badge');
    await expect(badgeLocator.first()).toBeAttached();
    await grid.evaluate((element) => element.setAttribute('data-test-stale-list', 'true'));
    await badgeLocator.evaluateAll((elements) =>
      elements.forEach((element) => element.setAttribute('data-badge', 'stale')),
    );
    await page.locator('#toast-container').evaluateAll((nodes) =>
      nodes.forEach((node) => node.remove()),
    );

    page.on('request', onRequest);
    const saveResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        new URL(response.url()).searchParams.get('r') === `notification/saveEdit/${id}`,
    );
    const badgeResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        parseActionRoute(response.url()) === 'items/notifications',
    );

    await page.locator('#box-popup button[form="frmNotices"]').click();

    const saveResponse = await saveResponsePromise;
    expect(saveResponse.status()).toBe(200);
    const postParams = new URLSearchParams(saveResponse.request().postData() ?? '');
    expect(postParams.get('notification_type')).toBe(updatedType);
    expect(postParams.get('notification_component')).toBe(updatedComponent);
    expect(postParams.get('notification_description')).toBe(updatedDescription);

    const saveJson = (await saveResponse.json()) as { status?: string; description?: string };
    expect(saveJson.status).toBe('OK');
    expect(saveJson.description).toMatch(/\S/);

    const badgeResponse = await badgeResponsePromise;
    expect(badgeResponse.status()).toBe(200);
    const badgeData = (await badgeResponse.json()) as {
      status?: string;
      data?: { count?: number };
    };
    expect(badgeData.status).toBe('OK');

    await expect(page.locator('#box-popup #frmNotices')).toHaveCount(0);
    await expect(
      page.locator('.toast-success').filter({ hasText: saveJson.description ?? '' }),
    ).toBeVisible();
    await expect(page.locator('.toast-error')).toHaveCount(0);
    await expect(page.locator('.toast-warning')).toHaveCount(0);

    await expect(grid).not.toHaveAttribute('data-test-stale-list', 'true');
    const updatedRow = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(updatedRow).toContainText(updatedDescription);
    await expect(updatedRow).toContainText(updatedComponent);
    await expect(updatedRow).not.toContainText(origDescription);

    await expect
      .poll(() =>
        badgeLocator.evaluateAll((elements) =>
          elements.map((element) => element.getAttribute('data-badge')),
        ),
      )
      .toEqual(Array(await badgeLocator.count()).fill(String(badgeData.data?.count)));
    expect(requests).toEqual(['notification/index', 'items/notifications']);

    const searchHtml = await readNotificationSearch(page, security);
    expect(searchHtml).toContain(updatedDescription);
    expect(searchHtml).toContain(updatedComponent);
    expect(searchHtml).not.toContain(origDescription);

    const viewHtml = await readNotificationView(page, security, id!);
    expect(viewHtml).toContain(updatedComponent);
    expect(viewHtml).toContain(updatedDescription);
    expect(viewHtml).not.toContain(origDescription);
  } finally {
    page.off('request', onRequest);
    if (createdId && security) {
      await deleteNotificationById(page, security, createdId);
    }
    tracker.dispose();
  }
});

for (const outcome of ['ERROR', 'WARNING', 'transport'] as const) {
  test(`notification save keeps modal open and does not refresh or persist on a ${outcome} outcome`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const suffix = shortId();
    const tag = outcome === 'transport' ? 'TR' : outcome;
    const origComponent = `OC-${tag}-${suffix}`;
    const origDescription = `OD-${tag}-${suffix}`;
    const failedDescription = `FD-${tag}-${suffix}`;
    const message = `Synthetic notification save ${outcome}`;
    const requests: string[] = [];
    const onRequest = (request: PlaywrightRequest) => {
      const action = parseActionRoute(request.url());
      if (
        request.method() === 'GET' &&
        (action === 'notification/index' || action === 'items/notifications')
      ) {
        requests.push(action);
      }
    };
    let security: SecurityTokens | null = null;
    let createdId: string | null = null;

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
      security = await getSecurityTokens(page);

      await createSyntheticNotification(page, security, {
        type: 'Notice',
        component: origComponent,
        description: origDescription,
        checked: true,
      });

      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
      const grid = page.locator('#data-table-tblNotifications');
      const row = grid.locator('tr').filter({ hasText: origDescription });
      await expect(row).toHaveCount(1);
      const id = await row.getAttribute('data-item-id');
      expect(id).toMatch(/^\d+$/);
      createdId = id;

      const editControl = row.locator('[data-onclick="notification/show"][data-action-route="notification/edit"]');
      const editFormResponse = page.waitForResponse(
        (response) =>
          response.request().method() === 'GET' &&
          new URL(response.url()).searchParams.get('r') === `notification/edit/${id}`,
      );
      await editControl.click();
      expect((await editFormResponse).status()).toBe(200);

      const form = page.locator('#box-popup #frmNotices');
      await expect(form).toBeVisible();
      await form.locator('#notification_description').fill(failedDescription);

      const badgeLocator = page.locator('.notifications-badge');
      await expect(badgeLocator.first()).toBeAttached();
      await grid.evaluate((element) => element.setAttribute('data-test-stale-list', 'true'));
      await badgeLocator.evaluateAll((elements) =>
        elements.forEach((element) => element.setAttribute('data-badge', 'stale')),
      );
      await page.locator('#toast-container').evaluateAll((nodes) =>
        nodes.forEach((node) => node.remove()),
      );

      const saveRoute = `notification/saveEdit/${id}`;
      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (
          request.method() === 'POST' &&
          new URL(request.url()).searchParams.get('r') === saveRoute
        ) {
          if (outcome === 'transport') {
            await route.abort('failed');
          } else {
            await route.fulfill({
              status: 200,
              contentType: 'application/json',
              body: JSON.stringify({
                status: outcome,
                description: message,
                messages: [],
                data: null,
              }),
            });
          }
        } else {
          await route.continue();
        }
      });

      page.on('request', onRequest);
      const requestPromise = page.waitForRequest(
        (request) =>
          request.method() === 'POST' &&
          new URL(request.url()).searchParams.get('r') === saveRoute,
      );
      const responsePromise =
        outcome === 'transport'
          ? null
          : page.waitForResponse(
              (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).searchParams.get('r') === saveRoute,
            );

      await page.locator('#box-popup button[form="frmNotices"]').click();
      const dispatchedRequest = await requestPromise;
      expect(
        new URLSearchParams(dispatchedRequest.postData() ?? '').get('notification_description'),
      ).toBe(failedDescription);

      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual({
          status: outcome,
          description: message,
          messages: [],
          data: null,
        });
        const toastSelector = outcome === 'ERROR' ? '.toast-error' : '.toast-warning';
        await expect(page.locator(toastSelector).filter({ hasText: message })).toBeVisible();
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
      }

      await expect(page.locator('.toast-success')).toHaveCount(0);
      await expect(form).toBeVisible();
      await expect(form.locator('#notification_description')).toHaveValue(failedDescription);

      await page.waitForTimeout(1000);
      expect(requests).toEqual([]);
      await expect(grid).toHaveAttribute('data-test-stale-list', 'true');
      await expect
        .poll(() =>
          badgeLocator.evaluateAll((elements) =>
            elements.map((element) => element.getAttribute('data-badge')),
          ),
        )
        .toEqual(Array(await badgeLocator.count()).fill('stale'));

      const searchHtml = await readNotificationSearch(page, security);
      expect(searchHtml).toContain(origDescription);
      expect(searchHtml).not.toContain(failedDescription);

      const viewHtml = await readNotificationView(page, security, id!);
      expect(viewHtml).toContain(origDescription);
      expect(viewHtml).not.toContain(failedDescription);
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      if (createdId && security) {
        await deleteNotificationById(page, security, createdId);
      }
      tracker.dispose();
    }
  });
}

test('notification create GET rejection shows the error and leaves the dialog closed', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const createRoute = 'notification/create';
  const matchesCreate = (url: URL) =>
    url.pathname === '/index.php' && url.searchParams.get('r') === createRoute;
  const error = {
    status: 'ERROR',
    description: "You don't have permission to do this operation",
    data: null,
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    const grid = page.locator('#data-table-tblNotifications');
    const add = page.locator('button[data-onclick="notification/show"][data-action-route="notification/create"]');
    const initialGrid = await grid.innerText();
    const indexUrl = page.url();

    await page.route(matchesCreate, route => route.request().method() === 'GET'
      ? route.fulfill({ status: 200, json: error })
      : route.fallback());
    const openedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'GET' && matchesCreate(new URL(response.url())),
      ),
      add.click(),
    ]);

    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual(error);
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
    await tracker.waitForQuiet(openedAt);
    expect(tracker.actionCount(createRoute, openedAt)).toBe(1);
    expect(tracker.actionCount('notification/saveCreate', openedAt)).toBe(0);
    expect(tracker.actionCount('notification/index', openedAt)).toBe(0);
    await expect(page.locator('#box-popup')).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(page).toHaveURL(indexUrl);
    await expect(grid).toBeVisible();
    expect(await grid.innerText()).toBe(initialGrid);
    await expect(add).toBeEnabled();
  } finally {
    await page.unroute(matchesCreate);
    tracker.dispose();
  }
});

test('notification edit GET shows an error and stays closed when the row is gone', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const description = `Removed notification ${shortId()}`;
  let security: SecurityTokens | null = null;
  let createdId: string | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);
    await createSyntheticNotification(page, security, {
      type: 'Notice',
      component: 'Edit rejection',
      description,
      checked: true,
    });
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);

    const grid = page.locator('#data-table-tblNotifications');
    const row = grid.locator('tr[data-item-id]').filter({ hasText: description });
    const edit = row.locator('[data-onclick="notification/show"][data-action-route="notification/edit"]');
    await expect(edit).toBeVisible();
    const id = (await row.getAttribute('data-item-id')) ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);
    createdId = id;
    await expect(edit).toHaveAttribute('data-item-id', id);

    await deleteNotificationById(page, security, id);
    const searchHtml = await readNotificationSearch(page, security);
    expect(searchHtml).toContain('id="data-rows-tblNotifications"');
    expect(searchHtml).not.toContain(description);
    createdId = null;
    await expect(row).toBeVisible();

    const indexUrl = page.url();
    const editRoute = `notification/edit/${id}`;
    const openedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === editRoute,
      ),
      edit.click(),
    ]);

    expect(rejected.status()).toBe(500);
    expect(await rejected.json()).toEqual({
      status: 'ERROR', description: 'Notification not found', data: null,
    });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText('Notification not found');
    await tracker.waitForQuiet(openedAt);
    expect(tracker.actionCount('notification/edit', openedAt)).toBe(1);
    expect(tracker.actionCount('notification/saveEdit', openedAt)).toBe(0);
    expect(tracker.actionCount('notification/index', openedAt)).toBe(0);
    await expect(page.locator('#box-popup')).toHaveCount(0);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(page).toHaveURL(indexUrl);
    await expect(row).toBeVisible();
  } finally {
    if (createdId && security) {
      await deleteNotificationById(page, security, createdId);
    }
    tracker.dispose();
  }
});

test('notification edit shows the live missing-recipient rejection and preserves the draft', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = shortId();
  const original = {
    type: 'Notice',
    component: `Original component ${suffix}`,
    description: `Original description ${suffix}`,
    checked: true,
  };
  const draft = {
    notification_type: 'Warning',
    notification_component: `Rejected component ${suffix}`,
    notification_description: `Rejected description ${suffix}`,
  };
  let security: SecurityTokens | null = null;
  let createdId: string | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);
    await createSyntheticNotification(page, security, original);
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);

    const row = page.locator('#data-table-tblNotifications tr[data-item-id]')
      .filter({ hasText: original.description });
    const edit = row.locator('[data-onclick="notification/show"][data-action-route="notification/edit"]');
    await expect(edit).toBeVisible();
    const id = (await row.getAttribute('data-item-id')) ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);
    createdId = id;
    await edit.click();

    const route = `notification/saveEdit/${id}`;
    const form = page.locator('#box-popup #frmNotices');
    const save = page.locator('#box-popup button[form="frmNotices"]');
    const recipient = form.locator('#notification_user');
    const recipientControl = form.locator('#notification_user + .selectize-control');
    await expect(form).toHaveAttribute('data-onsubmit', 'notification/save');
    await expect(form).toHaveAttribute('data-route', route);
    await expect(recipient).toHaveValue(String(FIXTURE.ids.users.admin));
    for (const [field, value] of Object.entries(draft)) {
      await form.locator(`[name="${field}"]`).fill(value);
    }
    await recipientControl.locator('.selectize-input').click();
    await recipientControl.locator('.selectize-dropdown-header').click();
    await expect(recipient).toHaveValue('');
    await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));

    const attemptedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === route,
      ),
      save.click(),
    ]);
    const params = new URLSearchParams(rejected.request().postData() ?? '');
    for (const [field, value] of Object.entries(draft)) {
      expect(params.get(field)).toBe(value);
    }
    expect(params.get('notification_user') ?? '').toBe('');
    const error = { status: 'ERROR', description: 'A target  is needed', data: null };
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual(error);
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);

    await tracker.waitForQuiet(attemptedAt);
    expect(tracker.actionCount('notification/saveEdit', attemptedAt)).toBe(1);
    expect(tracker.actionCount('notification/index', attemptedAt)).toBe(0);
    expect(tracker.actionCount('items/notifications', attemptedAt)).toBe(0);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-route', route);
    for (const [field, value] of Object.entries(draft)) {
      await expect(form.locator(`[name="${field}"]`)).toHaveValue(value);
    }
    await expect(recipient).toHaveValue('');
    await expect(save).toBeEnabled();

    const viewHtml = await readNotificationView(page, security, id);
    expect(viewHtml).toContain(original.component);
    expect(viewHtml).toContain(original.description);
    expect(viewHtml).not.toContain(draft.notification_component);
    expect(viewHtml).not.toContain(draft.notification_description);
  } finally {
    if (createdId && security) {
      await deleteNotificationById(page, security, createdId);
    }
    tracker.dispose();
  }
});

test('marking a notification as read dispatches the rendered GET and persists the read state', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const description = `Unread notification ${shortId()}`;
  let security: SecurityTokens | null = null;
  let createdId: string | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);
    await createSyntheticNotification(page, security, { type: 'Notice', component: 'Mark as read', description });
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);

    const grid = page.locator('#data-table-tblNotifications');
    const unreadRow = grid.locator('tbody tr[data-item-id]').filter({ hasText: description });
    await expect(unreadRow).toHaveCount(1);
    const id = (await unreadRow.getAttribute('data-item-id')) ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);
    createdId = id;
    const row = grid.locator(`tbody tr[data-item-id="${id}"]`);
    const control = row.locator('button[data-onclick="notification/check"]');
    const readIcon = 'i[title="Read"]';
    await expect(control).toBeVisible();
    await expect(control).toHaveAttribute('data-action-route', 'notification/check');
    await expect(control).toHaveAttribute('data-item-id', id);
    await expect(control).toHaveAttribute('data-action-next', 'notification/index');
    await expect(row.locator(readIcon)).toHaveCount(0);

    const badge = page.locator('.notifications-badge').first();
    await expect(badge).toBeAttached();
    await badge.evaluate(element => element.setAttribute('data-badge', 'stale'));

    const attemptedAt = Date.now();
    const [checked, refreshed, polled] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `notification/check/${id}`,
      ),
      page.waitForResponse(response =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'notification/index',
      ),
      page.waitForResponse(response =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'items/notifications',
      ),
      control.click(),
    ]);
    expect(checked.status()).toBe(200);
    expect(await checked.json()).toEqual({ status: 'OK', description: 'Notification read', data: null });
    expect(refreshed.status()).toBe(200);
    expect(polled.status()).toBe(200);
    const active = await polled.json() as { status?: string; data?: { count?: number } };
    expect(active.status).toBe('OK');
    expect(active.data?.count).toEqual(expect.any(Number));
    await expect(badge).toHaveAttribute('data-badge', String(active.data?.count));
    await expect(row).toContainText(description);
    await expect(row.locator(readIcon)).toBeVisible();
    await expect(control).toHaveCount(0);
    await tracker.waitForQuiet(attemptedAt);
    expect(tracker.actionCount('notification/check', attemptedAt)).toBe(1);

    const html = await readNotificationSearch(page, security);
    const savedState = await page.evaluate(({ html, id, readIcon }) => {
      const document = new DOMParser().parseFromString(html, 'text/html');
      const storedRow = document.querySelector(`tr[data-item-id="${id}"]`);
      return storedRow && {
        description: storedRow.textContent,
        read: storedRow.querySelector(readIcon) !== null,
        checkAvailable: storedRow.querySelector('[data-onclick="notification/check"]') !== null,
      };
    }, { html, id, readIcon });
    expect(savedState).toEqual({
      description: expect.stringContaining(description),
      read: true,
      checkAvailable: false,
    });
  } finally {
    if (createdId && security) {
      await deleteNotificationById(page, security, createdId);
    }
    tracker.dispose();
  }
});

test('marking a removed notification as read shows the live rejection without refreshing the grid or badge', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const description = `Missing unread ${shortId()}`;
  let security: SecurityTokens | null = null;
  let createdId: string | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);
    await createSyntheticNotification(page, security, { type: 'Notice', component: 'Mark as read', description });
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);

    const row = page.locator('#data-table-tblNotifications tr[data-item-id]').filter({ hasText: description });
    const control = row.locator('button[data-onclick="notification/check"]');
    await expect(control).toBeVisible();
    const id = (await row.getAttribute('data-item-id')) ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);
    createdId = id;
    await expect(control).toHaveAttribute('data-item-id', id);

    await deleteNotificationById(page, security, id);
    const html = await readNotificationSearch(page, security);
    expect(html).toContain('id="data-rows-tblNotifications"');
    expect(html).not.toContain(description);
    createdId = null;
    await expect(control).toBeVisible();

    const indexUrl = page.url();
    const badge = page.locator('.notifications-badge').first();
    await expect(badge).toHaveAttribute('data-badge', /^\d+$/);
    const badgeCount = (await badge.getAttribute('data-badge'))!;
    await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));

    const attemptedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `notification/check/${id}`,
      ),
      control.click(),
    ]);
    const error = { status: 'ERROR', description: 'Notification not found', data: null };
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual(error);

    await tracker.waitForQuiet(attemptedAt);
    expect(tracker.actionCount('notification/check', attemptedAt)).toBe(1);
    expect(tracker.actionCount('notification/index', attemptedAt)).toBe(0);
    expect.soft(tracker.actionCount('items/notifications', attemptedAt), 'badge refresh requests').toBe(0);
    await expect.soft(badge).toHaveAttribute('data-badge', badgeCount, { timeout: 1000 });
    await expect.soft(page.locator('#toast-container .toast-error .toast-message')).toHaveText(
      error.description, { timeout: 1000 },
    );
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(page).toHaveURL(indexUrl);
    await expect(control).toBeEnabled();
    await expect(row.locator('i[title="Read"]')).toHaveCount(0);
  } finally {
    if (createdId && security) {
      await deleteNotificationById(page, security, createdId);
    }
    tracker.dispose();
  }
});

test('Notifications search form dispatches GET and displays the filtered grid', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const searchRoute = 'notification/search';
  const query = `NSearch-${shortId()}`;
  const older = { type: 'Notice', component: `${query}-old`, description: `Older ${shortId()}` };
  const newer = { type: 'Notice', component: `${query}-new`, description: `Newer ${shortId()}` };
  const unrelated = { type: 'Notice', component: 'Other component', description: `Other ${shortId()}` };
  let security: SecurityTokens | null = null;
  const fixtureIds: string[] = [];

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);
    security = await getSecurityTokens(page);
    await createSyntheticNotification(page, security, older);
    const olderCreatedSecond = Math.floor(Date.now() / 1000);
    await createSyntheticNotification(page, security, unrelated);
    // Notification search sorts by a timestamp stored in whole seconds.
    await expect.poll(() => Math.floor(Date.now() / 1000)).toBeGreaterThan(olderCreatedSecond);
    await createSyntheticNotification(page, security, newer);
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.notification);

    const gridSelector = '#data-table-tblNotifications';
    const grid = page.locator(gridSelector);
    const rows = grid.locator('#data-rows-tblNotifications tr[data-item-id]');
    for (const { description } of [newer, older, unrelated]) {
      const row = rows.filter({ hasText: description });
      await expect(row).toBeVisible();
      const id = (await row.getAttribute('data-item-id')) ?? '';
      expect(id).toMatch(/^[1-9]\d*$/);
      fixtureIds.push(id);
    }

    const form = page.locator('#frmSearchNotification');
    await expect(form).toHaveAttribute('data-onsubmit', searchRoute);
    await expect(form).toHaveAttribute('data-action-route', searchRoute);
    await expect(form).toHaveAttribute('data-target', gridSelector);
    const input = form.locator('input[name="search"]');
    await form.locator('label[id^="btn-search-"]').click();
    await input.fill(query);

    const pageSize = form.locator('input[name="count"]');
    const dispatchSearch = async (activate: () => Promise<void>, term: string, start: string, count: string) => {
      const submittedAt = Date.now();
      const [searched] = await Promise.all([
        page.waitForResponse(response => parseActionRoute(response.url()) === searchRoute),
        activate(),
      ]);
      expect(searched.request().method()).toBe('GET');
      const url = new URL(searched.url());
      expect(url.pathname).toBe('/index.php');
      for (const [key, value] of Object.entries({ r: searchRoute, search: term, start, count, isAjax: '1' })) {
        expect(url.searchParams.getAll(key)).toEqual([value]);
      }
      expect(searched.status()).toBe(200);
      await tracker.waitForQuiet(submittedAt);
      expect(tracker.actionCount(searchRoute, submittedAt)).toBe(1);
      expect(tracker.actionCount('notification/index', submittedAt)).toBe(0);
      return searched.json();
    };

    const verifyPage = async (activate: () => Promise<void>, start: string, count: string, ids: string[]) => {
      const result = await dispatchSearch(activate, query, start, count);
      expect(result).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
      const returnedIds = await page.evaluate((html: string) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return Array.from(doc.querySelectorAll('#data-rows-tblNotifications tr[data-item-id]'),
          row => row.getAttribute('data-item-id'));
      }, result.data.html);
      expect(returnedIds).toEqual(ids);
      await expect.poll(() => rows.evaluateAll(items => items.map(row => row.getAttribute('data-item-id'))))
        .toEqual(ids);
      await expect(input).toHaveValue(query);
    };

    await verifyPage(() => input.press('Enter'), '0', await pageSize.inputValue(), fixtureIds.slice(0, 2));
    await expect(rows.filter({ hasText: newer.description })).toBeVisible();
    await expect(rows.filter({ hasText: older.description })).toBeVisible();

    const count = '1';
    const next = grid.locator('#btn-pager-next[data-onclick="appMgmt/nav"]');
    await test.step('Notifications Next requests and displays the next filtered page', async () => {
      await pageSize.evaluate((element: HTMLInputElement, value) => { element.value = value; }, count);
      await verifyPage(() => input.press('Enter'), '0', count, fixtureIds.slice(0, 1));
      await expect(rows.filter({ hasText: newer.description })).toBeVisible();

      await expect(next).toBeVisible();
      await expect(next).toHaveAttribute('data-action-form', 'frmSearchNotification');
      await expect(next).toHaveAttribute('data-start', '1');
      await expect(next).toHaveAttribute('data-count', count);
      await verifyPage(() => next.click(), '1', count, fixtureIds.slice(1, 2));
      await expect(rows.filter({ hasText: older.description })).toBeVisible();
      await expect(next).toHaveCount(0);
    });

    const verifyRejection = async (activate: () => Promise<void>, term: string, message: string) => {
      const matchesSearch = (url: URL) => url.pathname === '/index.php'
        && url.searchParams.get('r') === searchRoute
        && url.searchParams.get('search') === term
        && url.searchParams.get('start') === '1'
        && url.searchParams.get('count') === count;
      const error = { status: 'ERROR', description: message, data: null };
      const notificationsUrl = page.url();
      await page.route(matchesSearch, route => route.request().method() === 'GET'
        ? route.fulfill({ status: 200, json: error })
        : route.fallback());
      try {
        expect(await dispatchSearch(activate, term, '1', count)).toEqual(error);
        const feedback = grid.locator('p.error.round');
        await expect(feedback).toBeVisible();
        await expect(feedback).toContainText(message);
        await expect(rows).toHaveCount(0);
        await expect(input).toHaveValue(term);
        await expect(input).toBeEnabled();
        await expect(page).toHaveURL(notificationsUrl);
      } finally {
        await page.unroute(matchesSearch);
      }
    };

    await test.step('Notifications Next renders rejection feedback', async () => {
      const previous = grid.locator('#btn-pager-prev[data-onclick="appMgmt/nav"]');
      await verifyPage(() => previous.click(), '0', count, fixtureIds.slice(0, 1));
      await verifyRejection(() => next.click(), query, 'Synthetic Notifications pager rejection');
    });

    await test.step('Notifications search form renders rejection feedback', async () => {
      await verifyPage(() => input.press('Enter'), '1', count, fixtureIds.slice(1, 2));
      const rejectedQuery = `Other-${shortId()}`;
      await input.fill(rejectedQuery);
      await verifyRejection(() => input.press('Enter'), rejectedQuery, 'Synthetic Notifications search rejection');
    });
  } finally {
    if (security) {
      for (const id of fixtureIds) {
        await deleteNotificationById(page, security, id);
      }
    }
    tracker.dispose();
  }
});
