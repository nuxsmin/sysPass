/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import { randomUUID } from 'node:crypto';
import type { Locator, Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test, type SessionPage } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const saveRoute = 'user/saveCreate';
type UserFields = { name: string; login: string; email: string; password: string };

async function searchUsers(page: SessionPage['page'], sk: string, search: string) {
  const response = await page.request.get('/index.php', {
    params: { r: 'user/search', sk, isAjax: '1', search },
  });
  expect(response.status()).toBe(200);
  const body = await response.json();
  expect(body.status).toBe('OK');
  return page.evaluate((html: string) => {
    const markup = new DOMParser().parseFromString(html, 'text/html');
    return Array.from(markup.querySelectorAll('tr[data-item-id]'), (row) => ({
      id: row.getAttribute('data-item-id'),
      fields: Array.from(row.querySelectorAll('td.cell-data'), (cell) => cell.textContent?.trim()),
    }));
  }, body.data.html);
}

async function openUsersTab({ page, session }: SessionPage, tracker: ActionTracker) {
  await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true");
  const grid = page.locator('#data-table-tblUsers');
  const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
  await page.locator(`#tabsHeader a[href="#${await panel.getAttribute('id')}"]`).click();
  return { grid, panel };
}

async function fillNewUser(page: SessionPage['page'], panel: Locator, user: UserFields) {
  const [opened] = await Promise.all([
    page.waitForResponse((response) =>
      response.request().method() === 'GET' && parseActionRoute(response.url()) === 'user/create'),
    panel.locator('[data-onclick="appMgmt/show"][data-action-route="user/create"]').click(),
  ]);
  expect(opened.status()).toBe(200);
  expect((await opened.json()).status).toBe('OK');
  const form = page.locator('#frmUsers');
  await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
  await expect(form).toHaveAttribute('data-action-route', saveRoute);
  await form.locator('[name="name"]').fill(user.name);
  await form.locator('[name="login"]').fill(user.login);
  await form.locator('[name="email"]').fill(user.email);
  for (const [field, option] of [
    ['usergroup_id', FIXTURE.names.restrictedGroup],
    ['userprofile_id', FIXTURE.names.restrictedProfile],
  ] as const) {
    await form.locator(`#${field} + .selectize-control input`).click();
    await page.locator('.selectize-dropdown:visible').getByText(option, { exact: true }).click();
  }
  for (const field of ['password', 'password_repeat']) {
    const input = form.locator(`[name="${field}"]`);
    await input.fill(user.password);
    await input.press('Tab');
  }
  await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
  return form;
}

function assertCreatePayload(request: Request, user: UserFields) {
  const payload = new URLSearchParams(request.postData() ?? '');
  expect(payload.getAll('name')).toEqual([user.name]);
  expect(payload.getAll('login')).toEqual([user.login]);
  expect(payload.getAll('email')).toEqual([user.email]);
  expect(payload.getAll('usergroup_id')).toEqual([String(FIXTURE.ids.groups.restricted)]);
  expect(payload.getAll('userprofile_id')).toEqual([String(FIXTURE.ids.profiles.restricted)]);
  expect(payload.getAll('isAjax')).toEqual(['1']);
  for (const field of ['password', 'password_repeat']) {
    const values = payload.getAll(field);
    const value = values[0] ?? '';
    const bytes = Buffer.from(value, 'base64');
    expect(values.length === 1 && bytes.length === 128 && bytes.toString('base64') === value,
      `${field} is sent once as an encrypted RSA block`).toBe(true);
  }
}

test('New User Save rejects a duplicate login and preserves the existing user', async ({
  sessionPage,
}) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const login = FIXTURE.credentials.restricted.login;
  const duplicateLogin = login.toUpperCase();
  const name = `Rejected User ${suffix}`;
  const email = `rejected-${suffix}@example.invalid`;
  const password = `Synthetic-${suffix}-aB1!`;
  const user = { name, login: duplicateLogin, email, password };
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };

  try {
    const { panel } = await openUsersTab(sessionPage, tracker);
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);

    const before = await searchUsers(page, sk, login);
    expect(before).toEqual([{
      id: String(FIXTURE.ids.users.restricted),
      fields: expect.arrayContaining([FIXTURE.names.restrictedProfile, login]),
    }]);

    const form = await fillNewUser(page, panel, user);

    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[type="submit"][form="frmUsers"]').click(),
    ]);
    assertCreatePayload(rejected.request(), user);
    expect(rejected.status()).toBe(200);
    const result = await rejected.json();
    expect(result).toEqual({ status: 'ERROR', description: 'Duplicated user login/email', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(result.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(form).toBeVisible();
    await expect(form.locator('[name="name"]')).toHaveValue(name);
    await expect(form.locator('[name="login"]')).toHaveValue(duplicateLogin);
    await expect(form.locator('[name="email"]')).toHaveValue(email);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    expect(saves).toBe(1);
    expect(refreshes).toBe(0);
    expect(await searchUsers(page, sk, login)).toEqual(before);
    expect(await searchUsers(page, sk, name)).toEqual([]);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
  }
});

test('New User Save closes the editor, refreshes the tab, and creates the user', async ({ sessionPage }) => {
  const { page, context } = sessionPage;
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const user = {
    name: `Synthetic New User ${suffix}`,
    login: `e2e_new_${suffix}`,
    email: `new-${suffix}@example.invalid`,
    password: `Synthetic-${suffix}-aB1!`,
  };
  let security: { sk: string; csrf: string } | undefined;
  let createdId: string | null = null;
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };

  try {
    const { grid, panel } = await openUsersTab(sessionPage, tracker);
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const { sk } = security;
    expect(await searchUsers(page, sk, user.login)).toEqual([]);
    const form = await fillNewUser(page, panel, user);
    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index'),
      page.locator('button[type="submit"][form="frmUsers"]').click(),
    ]);
    assertCreatePayload(saved.request(), user);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'User added', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);

    const stored = await searchUsers(page, sk, user.login);
    expect(stored).toEqual([{
      id: expect.stringMatching(/^\d+$/),
      fields: expect.arrayContaining([user.name, user.login, FIXTURE.names.restrictedGroup, FIXTURE.names.restrictedProfile]),
    }]);
    createdId = stored[0]?.id ?? null;
    await expect(grid.locator(`tr[data-item-id="${createdId}"]`)).toContainText(user.login);
    const view = await page.request.get('/index.php', { params: { r: `user/view/${createdId}`, sk, isAjax: '1' } });
    expect(view.status()).toBe(200);
    const viewBody = await view.json();
    expect(viewBody.status).toBe('OK');
    const storedEmail = await page.evaluate((html: string) => {
      const markup = new DOMParser().parseFromString(html, 'text/html');
      return markup.querySelector<HTMLInputElement>('#frmUsers [name="email"]')?.value;
    }, viewBody.data.html);
    expect(storedEmail).toBe(user.email);

    await tracker.waitForQuiet(submittedAt);
    expect(saves).toBe(1);
    expect(refreshes).toBe(1);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
    if (createdId && security) {
      const removed = await page.request.get('/index.php', {
        headers: { 'X-CSRF': security.csrf },
        params: { r: `user/delete/${createdId}`, sk: security.sk, isAjax: '1' },
      });
      expect(removed.status()).toBe(200);
      expect((await removed.json()).status).toBe('OK');
    }
  }
});
