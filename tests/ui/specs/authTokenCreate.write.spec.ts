// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest } from '@playwright/test';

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
  const saveRoute = 'authToken/saveCreate';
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

    const [opened] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'authToken/create',
      ),
      panel.locator('[data-onclick="appMgmt/show"][data-action-route="authToken/create"]').click(),
    ]);
    expect(opened.status()).toBe(200);
    const form = page.locator('#box-popup #frmTokens');
    await expect(form).toHaveAttribute('method', 'post');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    for (const [select, value] of [['selUsers', recipient], ['selActions', action]]) {
      await form.locator(`#${select} + .selectize-control input`).click();
      await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${value}"]`).click();
    }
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
      page.locator('button[form="frmTokens"]').click(),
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

    const view = await page.request.get('/index.php', {
      params: { r: `authToken/view/${id}`, sk, isAjax: '1' },
    });
    expect(view.status()).toBe(200);
    const body = await view.json() as { status: string; data?: { html?: string } };
    expect(body.status).toBe('OK');
    const html = body.data?.html ?? '';
    expect(html.includes(bearer), 'View response exposes the bearer').toBe(false);
    const stored = await page.evaluate((html) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      return {
        recipient: doc.querySelector<HTMLSelectElement>('#selUsers')?.value,
        action: doc.querySelector<HTMLSelectElement>('#selActions')?.value,
        masked: Array.from(doc.querySelectorAll('#frmTokens td.valField')).some(
          (field) => field.lastChild?.textContent?.trim() === '***',
        ),
      };
    }, html);
    expect(stored).toEqual({ recipient, action, masked: true });

    // Remove this fixture before the WRITE suite reuses the same action scope.
    const cleanup = await page.request.get('/index.php', {
      headers: { 'X-CSRF': csrf },
      params: { r: `authToken/delete/${id}`, sk, isAjax: '1' },
    });
    expect(cleanup.status()).toBe(200);
    expect((await cleanup.json()).status).toBe('OK');
  } finally {
    page.off('request', countSave);
    tracker.dispose();
  }
});
