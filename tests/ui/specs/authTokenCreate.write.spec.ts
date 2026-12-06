// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest, Response as PlaywrightResponse } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('New Authorization Save creates an API token and reads back the authorization', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const login = FIXTURE.credentials.demo.login;
  const recipient = String(FIXTURE.ids.users.demo);
  const action = '2'; // ACCOUNT_SEARCH is key-independent.
  const createRoute = 'authToken/create';
  const saveRoute = 'authToken/saveCreate';
  const matchesCreate = (url: URL) =>
    url.pathname === '/index.php' && url.searchParams.get('r') === createRoute;
  const isCreate = (request: PlaywrightRequest) =>
    request.method() === 'GET' && matchesCreate(new URL(request.url()));
  const isSave = (request: PlaywrightRequest) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute;
  let saves = 0;
  const countSave = (request: PlaywrightRequest) => {
    if (isSave(request)) saves++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
    const grid = page.locator('#data-table-tblTokens');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

    const control = panel.locator('[data-onclick="appMgmt/show"][data-action-route="authToken/create"]');
    const popup = page.locator('#box-popup');
    const form = popup.locator('#frmTokens');
    const save = page.locator('button[form="frmTokens"]');
    const openFromControl = async () => {
      const [response] = await Promise.all([
        page.waitForResponse((response) => isCreate(response.request())),
        control.click(),
      ]);
      const params = new URL(response.url()).searchParams;
      expect(params.getAll('isAjax')).toEqual(['1']);
      expect(Boolean(params.get('sk'))).toBe(true);
      expect(response.status()).toBe(200);
      return response;
    };

    await test.step('New Authorization opening rejection keeps the dialog closed', async () => {
      const error = { status: 'ERROR', description: 'Synthetic New Authorization opening rejected', data: null };
      const managerUrl = page.url();
      await expect(grid).toBeVisible();
      await expect(popup).toHaveCount(0);
      await grid.evaluate((element) => element.setAttribute('data-test-original-grid', 'true'));
      await page.route(matchesCreate, (route) => isCreate(route.request())
        ? route.fulfill({ status: 200, json: error })
        : route.continue());
      try {
        const openedAt = Date.now();
        const rejected = await openFromControl();
        expect(await rejected.json()).toEqual(error);
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
        await tracker.waitForQuiet(openedAt);
        expect(tracker.actionCount(createRoute, openedAt)).toBe(1);
        expect(tracker.actionCount(saveRoute, openedAt)).toBe(0);
        expect(tracker.actionCount('accessManager/index', openedAt)).toBe(0);
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        await expect(popup).toHaveCount(0);
        await expect(page).toHaveURL(managerUrl);
        await expect(grid).toHaveAttribute('data-test-original-grid', 'true');
        await expect(grid).toBeVisible();
      } finally {
        await page.unroute(matchesCreate);
      }
    });

    const openForm = async () => {
      await test.step('Live New Authorization GET opens the create form', async () => {
        const openedAt = Date.now();
        const opened = await openFromControl();
        expect(await opened.json()).toEqual({
          status: 'OK', description: '', data: { html: expect.any(String) },
        });
        await expect(form).toBeVisible();
        await expect(form).toHaveAttribute('method', 'post');
        await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
        await expect(form).toHaveAttribute('data-action-route', saveRoute);
        await expect(save).toBeEnabled();
        await tracker.waitForQuiet(openedAt);
        expect(tracker.actionCount(createRoute, openedAt)).toBe(1);
        expect(tracker.actionCount(saveRoute, openedAt)).toBe(0);
        expect(tracker.actionCount('accessManager/index', openedAt)).toBe(0);
      });
      for (const [select, value] of [['selUsers', recipient], ['selActions', action]]) {
        await form.locator(`#${select} + .selectize-control input`).click();
        await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${value}"]`).click();
      }
    };
    await openForm();
    const actionLabel = (await form.locator('#selActions option:checked').textContent())?.trim() ?? '';
    expect(actionLabel.length).toBeGreaterThan(0);

    const searchAuthorization = async (bearer?: string) => {
      const read = await page.request.get('/index.php', {
        params: { r: 'authToken/search', search: login, sk, isAjax: '1' },
      });
      expect(read.status()).toBe(200);
      const body = await read.json() as { status: string; data?: { html?: string } };
      expect(body.status).toBe('OK');
      const html = body.data?.html ?? '';
      expect(html.length).toBeGreaterThan(0);
      if (bearer) expect(html.includes(bearer), 'Search response exposes the bearer').toBe(false);
      return page.evaluate(({ html, login, actionLabel }) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return Array.from(doc.querySelectorAll('tr[data-item-id]'))
          .filter((row) => {
            const [user, action] = Array.from(row.querySelectorAll('td.cell-data'));
            return user?.textContent?.trim() === login && action?.textContent?.trim() === actionLabel;
          })
          .map((row) => row.getAttribute('data-item-id'));
      }, { html, login, actionLabel });
    };
    expect(await searchAuthorization()).toHaveLength(0);

    page.on('request', countSave);
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && parseActionRoute(response.url()) === 'accessManager/index'
        && new URL(response.url()).searchParams.get('tabIndex') === tabIndex,
      ),
      save.click(),
    ]);
    expect(new URL(saved.url()).pathname).toBe('/index.php');
    expect(saved.request().headers()['content-type']).toContain('application/x-www-form-urlencoded');
    const csrf = saved.request().headers()['x-csrf'] ?? '';
    expect(Boolean(csrf)).toBe(true);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('users')).toEqual([recipient]);
    expect(payload.getAll('actions')).toEqual([action]);
    expect(payload.getAll('pass')).toEqual(['']);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(Boolean(payload.get('sk'))).toBe(true);
    expect(saved.status()).toBe(200);
    const result = await saved.json() as { status: string; description: string; data?: { token?: string } };
    expect(result.status).toBe('OK');
    expect(result.description).toBe('Authorization added');
    const bearer = result.data?.token ?? '';
    expect(/^[0-9a-f]{64}$/.test(bearer), 'Expected a generated bearer').toBe(true);

    await expect(form).toBeHidden();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('.dialog-token-notice')).toBeVisible();
    // Keep the bearer out of assertion diffs and locator call logs.
    expect(await dialog.locator('.dialog-token-text').evaluate(
      (element, expected) => element.textContent === expected,
      bearer,
    ), 'Dialog must display the newly issued bearer').toBe(true);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await dialog.locator('#positive').click();
    await expect(dialog).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(saves).toBe(1);

    const ids = await searchAuthorization(bearer);
    expect(ids).toHaveLength(1);
    const [id] = ids;
    expect(id).toMatch(/^[1-9]\d*$/);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toHaveCount(1);

    const readAuthorization = async () => {
      const view = await page.request.get('/index.php', {
        params: { r: `authToken/view/${id}`, sk, isAjax: '1' },
      });
      expect(view.status()).toBe(200);
      const body = await view.json() as { status: string; data?: { html?: string } };
      expect(body.status).toBe('OK');
      const html = body.data?.html ?? '';
      expect(html.includes(bearer), 'View response exposes the bearer').toBe(false);
      return page.evaluate((html) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const fields = Array.from(doc.querySelectorAll('#frmTokens td.valField'));
        return {
          recipient: doc.querySelector<HTMLSelectElement>('#selUsers')?.value,
          action: doc.querySelector<HTMLSelectElement>('#selActions')?.value,
          masked: fields.some((field) => field.lastChild?.textContent?.trim() === '***'),
          expiration: fields.at(-1)?.lastChild?.textContent?.trim(),
        };
      }, html);
    };
    const stored = await readAuthorization();
    expect(stored).toMatchObject({ recipient, action, masked: true });
    expect(stored.expiration).toMatch(/^\d{4}-\d{2}-\d{2}/);

    let authorizationExists = true;
    const removeAuthorization = async () => {
      const deleted = await page.request.get('/index.php', {
        headers: { 'X-CSRF': csrf },
        params: { r: `authToken/delete/${id}`, sk, isAjax: '1' },
      });
      expect(deleted.status()).toBe(200);
      expect((await deleted.json()).status).toBe('OK');
      authorizationExists = false;
    };

    try {
      await test.step('Live duplicate-scope rejection preserves the draft and the original authorization', async () => {
        await openForm();
        await form.locator('label[for="no_expiry"]').click();
        await expect(form.locator('[name="no_expiry"]')).toBeChecked();
        await form.evaluate((element) => element.setAttribute('data-test-draft', 'duplicate'));
        await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

        let duplicateRefreshes = 0;
        const countRefresh = (request: PlaywrightRequest) => {
          if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') {
            duplicateRefreshes++;
          }
        };
        page.on('request', countRefresh);
        try {
          const submittedAt = Date.now();
          const [rejected] = await Promise.all([
            page.waitForResponse((response) => isSave(response.request())),
            save.click(),
          ]);
          const duplicate = new URLSearchParams(rejected.request().postData() ?? '');
          expect(duplicate.getAll('users')).toEqual([recipient]);
          expect(duplicate.getAll('actions')).toEqual([action]);
          expect(duplicate.getAll('no_expiry')).toEqual(['on']);
          expect(rejected.status()).toBe(400);
          const error = await rejected.json() as { status: string; description: string; data: unknown };
          expect(error.status).toBe('ERROR');
          expect(error.description).toBe('Authorization already exist');
          expect(error.data === null).toBe(true);

          await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
          await tracker.waitForQuiet(submittedAt);
          await expect(form).toBeVisible();
          await expect(form).toHaveAttribute('data-test-draft', 'duplicate');
          await expect(form.locator('[name="users"]')).toHaveValue(recipient);
          await expect(form.locator('[name="actions"]')).toHaveValue(action);
          await expect(form.locator('[name="no_expiry"]')).toBeChecked();
          await expect(save).toBeEnabled();
          await expect(dialog.locator('.dialog-token-text')).toHaveCount(0);
          await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
          expect(saves).toBe(2);
          expect(duplicateRefreshes).toBe(0);

          expect(await searchAuthorization(bearer)).toEqual([id]);
          expect(await readAuthorization()).toEqual(stored);
        } finally {
          page.off('request', countRefresh);
        }
      });

      await popup.locator('.btn-popup-close').click();
      await expect(popup).toHaveCount(0);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

      const row = grid.locator(`tr[data-item-id="${id}"]`);
      const edit = row.locator('[data-onclick="appMgmt/show"][data-action-route="authToken/edit"]');
      const editRoute = `authToken/edit/${id}`;
      const saveEditRoute = `authToken/saveEdit/${id}`;
      const managerUrl = page.url();
      await expect(edit).toHaveAttribute('data-item-id', id!);
      await grid.evaluate((element) => element.setAttribute('data-test-edit-grid', 'original'));
      const openEditFromRow = async () => {
        const [response] = await Promise.all([
          page.waitForResponse((response) =>
            response.request().method() === 'GET'
            && new URL(response.url()).searchParams.get('r') === editRoute,
          ),
          edit.click(),
        ]);
        const url = new URL(response.url());
        expect(url.pathname).toBe('/index.php');
        expect(url.searchParams.getAll('isAjax')).toEqual(['1']);
        expect(url.searchParams.get('sk') === sk, 'Edit GET must use the active session key').toBe(true);
        expect(response.request().headers()['x-csrf'] === csrf, 'Edit GET must use the active CSRF token').toBe(true);
        return response;
      };
      const expectGridPreserved = async (since: number) => {
        await tracker.waitForQuiet(since);
        expect(tracker.actionCount('authToken/edit', since)).toBe(1);
        expect(tracker.actionCount('authToken/saveEdit', since)).toBe(0);
        expect(tracker.actionCount('authToken/search', since)).toBe(0);
        expect(tracker.actionCount('accessManager/index', since)).toBe(0);
        await expect(page).toHaveURL(managerUrl);
        await expect(grid).toHaveAttribute('data-test-edit-grid', 'original');
        await expect(row).toBeVisible();
      };

      await test.step('Live Edit Authorization GET opens the existing authorization', async () => {
        const openedAt = Date.now();
        const opened = await openEditFromRow();
        expect(opened.status()).toBe(200);
        const body = await opened.text();
        expect(body.includes(bearer), 'Edit response exposes the bearer').toBe(false);
        expect(JSON.parse(body)).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
        await expect(form).toBeVisible();
        await expect(form).toHaveAttribute('method', 'post');
        await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
        await expect(form).toHaveAttribute('data-action-route', saveEditRoute);
        await expect(form.locator('[name="users"]')).toHaveValue(recipient);
        await expect(form.locator('[name="actions"]')).toHaveValue(action);
        await expect(form.locator('[name="expire_date"]')).toHaveValue(stored.expiration!.slice(0, 10));
        await expect(form.locator('[name="pass"]')).toHaveValue('');
        await expect(save).toBeEnabled();
        await expectGridPreserved(openedAt);
      });

      await test.step('Edit Authorization Save rejects conflicting expiry and persists a corrected date', async () => {
        const earlierExpiry = new Date(`${stored.expiration!.slice(0, 10)}T00:00:00Z`);
        earlierExpiry.setUTCDate(earlierExpiry.getUTCDate() - 1);
        const newDate = earlierExpiry.toISOString().slice(0, 10);
        const expiry = form.locator('[name="expire_date"]');
        const noExpiry = form.locator('[name="no_expiry"]');
        const isEditSave = (response: PlaywrightResponse) =>
          response.request().method() === 'POST'
          && new URL(response.url()).searchParams.get('r') === saveEditRoute;
        const assertEditPayload = (request: PlaywrightRequest, withoutExpiry: boolean) => {
          expect(new URL(request.url()).pathname).toBe('/index.php');
          expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
          expect(request.headers()['x-csrf'] === csrf, 'Save must use the active CSRF token').toBe(true);
          const fields = new URLSearchParams(request.postData() ?? '');
          expect(fields.getAll('users')).toEqual([recipient]);
          expect(fields.getAll('actions')).toEqual([action]);
          expect(fields.getAll('expire_date')).toEqual([newDate]);
          expect(fields.getAll('no_expiry')).toEqual(withoutExpiry ? ['on'] : []);
          expect(fields.getAll('refreshtoken')).toEqual([]);
          expect(fields.getAll('pass').length === 1 && fields.get('pass') === '', 'Expiry edit must omit credentials').toBe(true);
          expect(fields.getAll('isAjax')).toEqual(['1']);
          expect(fields.getAll('sk').length === 1 && fields.get('sk') === sk, 'Save must use the active session key').toBe(true);
        };
        await expiry.fill(newDate);
        await form.locator('label[for="no_expiry"]').click();
        await expect(noExpiry).toBeChecked();
        const rejectedAt = Date.now();
        const [rejected] = await Promise.all([page.waitForResponse(isEditSave), save.click()]);
        assertEditPayload(rejected.request(), true);
        expect(rejected.status()).toBe(400);
        const rejection = await rejected.json() as { status: string; description: string; data: unknown };
        expect(rejection.status).toBe('ERROR');
        expect(rejection.description).toBe('Cannot specify both an expiration date and no-expiry');
        expect(rejection.data === null, 'Rejected expiry edit must not return a bearer').toBe(true);
        await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(rejection.description);
        await tracker.waitForQuiet(rejectedAt);
        expect(tracker.actionCount('authToken/saveEdit', rejectedAt)).toBe(1);
        expect(tracker.actionCount('accessManager/index', rejectedAt)).toBe(0);
        await expect(expiry).toHaveValue(newDate);
        await expect(noExpiry).toBeChecked();
        await expect(save).toBeEnabled();
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        expect(await readAuthorization()).toEqual(stored);

        await form.locator('label[for="no_expiry"]').click();
        await expect(noExpiry).not.toBeChecked();
        const editedAt = Date.now();
        const [edited, refresh] = await Promise.all([
          page.waitForResponse(isEditSave),
          page.waitForResponse((response) =>
            response.request().method() === 'GET'
            && parseActionRoute(response.url()) === 'accessManager/index'
            && new URL(response.url()).searchParams.get('tabIndex') === tabIndex,
          ),
          save.click(),
        ]);
        assertEditPayload(edited.request(), false);
        expect(edited.status()).toBe(200);
        const result = await edited.json() as { status: string; description: string; data: unknown };
        expect(result.status).toBe('OK');
        expect(result.description).toBe('Authorization updated');
        expect(result.data === null, 'Expiry edit must not return a bearer').toBe(true);
        expect(refresh.status()).toBe(200);
        await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
        await expect(popup).toHaveCount(0);
        await tracker.waitForQuiet(editedAt);
        expect(tracker.actionCount('authToken/saveEdit', editedAt)).toBe(1);
        const persisted = await readAuthorization();
        expect(persisted).toMatchObject({ recipient, action, masked: true });
        expect(persisted.expiration?.slice(0, 10)).toBe(newDate);
      });

      await test.step('Live Edit Authorization GET rejects a removed row and keeps the dialog closed', async () => {
        await grid.evaluate((element) => element.setAttribute('data-test-edit-grid', 'original'));
        await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
        await removeAuthorization();
        expect(await searchAuthorization(bearer)).toHaveLength(0);
        await expect(edit).toBeVisible();

        const openedAt = Date.now();
        const rejected = await openEditFromRow();
        expect(rejected.status()).toBe(500);
        expect(await rejected.json()).toEqual({ status: 'ERROR', description: 'Token not found', data: null });
        await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText('Token not found');
        await expect(popup).toHaveCount(0);
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        await expectGridPreserved(openedAt);
      });
    } finally {
      // Remove this fixture before the WRITE suite reuses the same action scope.
      if (authorizationExists) await removeAuthorization();
    }
  } finally {
    page.off('request', countSave);
    tracker.dispose();
  }
});
