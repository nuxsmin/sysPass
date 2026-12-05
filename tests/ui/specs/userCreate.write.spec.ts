/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import { randomUUID } from 'node:crypto';
import type { Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test, type SessionPage } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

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

test('New User Save rejects a duplicate login and preserves the existing user', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const login = FIXTURE.credentials.restricted.login;
  const duplicateLogin = login.toUpperCase();
  const name = `Rejected User ${suffix}`;
  const email = `rejected-${suffix}@example.invalid`;
  const password = `Synthetic-${suffix}-aB1!`;
  const saveRoute = 'user/saveCreate';
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true");
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`#tabsHeader a[href="#${await panel.getAttribute('id')}"]`).click();

    const before = await searchUsers(page, sk, login);
    expect(before).toEqual([{
      id: String(FIXTURE.ids.users.restricted),
      fields: expect.arrayContaining([FIXTURE.names.restrictedProfile, login]),
    }]);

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
    await form.locator('[name="name"]').fill(name);
    await form.locator('[name="login"]').fill(duplicateLogin);
    await form.locator('[name="email"]').fill(email);
    for (const [field, option] of [
      ['usergroup_id', FIXTURE.names.restrictedGroup],
      ['userprofile_id', FIXTURE.names.restrictedProfile],
    ] as const) {
      await form.locator(`#${field} + .selectize-control input`).click();
      await page.locator('.selectize-dropdown:visible').getByText(option, { exact: true }).click();
    }
    for (const field of ['password', 'password_repeat']) {
      const input = form.locator(`[name="${field}"]`);
      await input.fill(password);
      await input.press('Tab');
    }
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[type="submit"][form="frmUsers"]').click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([name]);
    expect(payload.getAll('login')).toEqual([duplicateLogin]);
    expect(payload.getAll('email')).toEqual([email]);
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
