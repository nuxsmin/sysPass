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

async function readUserFields(page: SessionPage['page'], sk: string, id: string) {
  const response = await page.request.get('/index.php', {
    params: { r: `user/view/${id}`, sk, isAjax: '1' },
  });
  expect(response.status()).toBe(200);
  const body = await response.json();
  expect(body.status).toBe('OK');
  return page.evaluate((html: string) => {
    const form = new DOMParser().parseFromString(html, 'text/html').querySelector('#frmUsers');
    return {
      name: form?.querySelector<HTMLInputElement>('[name="name"]')?.value,
      login: form?.querySelector<HTMLInputElement>('[name="login"]')?.value,
      email: form?.querySelector<HTMLInputElement>('[name="email"]')?.value,
      notes: form?.querySelector<HTMLTextAreaElement>('[name="notes"]')?.value,
    };
  }, body.data.html);
}

async function openUserEdit(page: SessionPage['page'], row: Locator, id: string) {
  const [opened] = await Promise.all([
    page.waitForResponse((response) =>
      response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `user/edit/${id}`),
    row.locator('[data-onclick="appMgmt/show"][data-action-route="user/edit"]').click(),
  ]);
  expect(opened.status()).toBe(200);
  const form = page.locator('#frmUsers');
  await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
  await expect(form).toHaveAttribute('data-action-route', `user/saveEdit/${id}`);
  return form;
}

test('User Save shows a missing-name rejection and preserves the user fields', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const id = String(FIXTURE.ids.users.restricted);
  const saveRoute = `user/saveEdit/${id}`;
  // The rendered field is required. Whitespace reaches the server and is trimmed to an empty name.
  const blankName = '   ';
  const rejectedEmail = 'rejected-edit@example.test';
  const rejectedNotes = 'Notes from rejected user edit';
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`#tabsHeader a[href="#${await panel.getAttribute('id')}"]`).click();
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    const before = await readUserFields(page, sk, id);
    expect(before).toEqual({
      name: FIXTURE.names.restrictedProfile,
      login: FIXTURE.credentials.restricted.login,
      email: '',
      notes: '',
    });

    const form = await openUserEdit(page, row, id);
    await expect(form.locator('[name="name"]')).toHaveValue(FIXTURE.names.restrictedProfile);
    await form.locator('[name="name"]').fill(blankName);
    await form.locator('[name="email"]').fill(rejectedEmail);
    await form.locator('[name="notes"]').fill(rejectedNotes);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[type="submit"][form="frmUsers"]').click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([blankName]);
    expect(payload.getAll('email')).toEqual([rejectedEmail]);
    expect(payload.getAll('notes')).toEqual([rejectedNotes]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(rejected.status()).toBe(200);
    const result = await rejected.json();
    expect(result).toEqual({ status: 'ERROR', description: 'An username is needed', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form.locator('[name="name"]')).toHaveValue(blankName);
    await expect(form.locator('[name="email"]')).toHaveValue(rejectedEmail);
    await expect(form.locator('[name="notes"]')).toHaveValue(rejectedNotes);
    expect(saves).toBe(1);
    expect(refreshes).toBe(0);
    expect(await readUserFields(page, sk, id)).toEqual(before);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
  }
});

test('User Save closes the editor, refreshes the tab, and persists the edited fields', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const name = `Synthetic User ${suffix}`;
  const login = `e2e_edit_${suffix}`;
  const email = `${login}@example.invalid`;
  const updatedName = `Updated User ${suffix}`;
  const notes = 'Notes from successful user edit';
  let id: string | null = null;
  let security: { sk: string; csrf: string } | undefined;
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === `user/saveEdit/${id}`) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.waitForFunction(
      "typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true",
    );
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const { sk } = security;
    const password = `Synthetic-${suffix}-aB1!`;
    const encrypted = await page.evaluate(
      (secret) => String((0, eval)('sysPassApp').config.PKI.CRYPTO.encrypt(secret) || ''),
      password,
    );
    expect(Boolean(encrypted) && encrypted !== password).toBe(true);
    const created = await page.request.post('/index.php?r=user/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: {
        name, login, email, sk, isAjax: '1', isLdap: '0',
        usergroup_id: String(FIXTURE.ids.groups.restricted),
        userprofile_id: String(FIXTURE.ids.profiles.restricted),
        password: encrypted,
        password_repeat: encrypted,
      },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${await panel.getAttribute('id')}"]`).click();
    const row = grid.locator('tr[data-item-id]').filter({ hasText: login });
    await expect(row).toHaveCount(1);
    const itemId = await row.getAttribute('data-item-id') ?? '';
    expect(itemId).toMatch(/^\d+$/);
    id = itemId;
    expect(await readUserFields(page, sk, id)).toEqual({ name, login, email, notes: '' });
    const form = await openUserEdit(page, row, id);
    await expect(form.locator('[name="name"]')).toHaveValue(name);
    await form.locator('[name="name"]').fill(updatedName);
    await form.locator('[name="notes"]').fill(notes);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === `user/saveEdit/${itemId}`),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accessManager/index'),
      page.locator('button[type="submit"][form="frmUsers"]').click(),
    ]);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([updatedName]);
    expect(payload.getAll('login')).toEqual([login]);
    expect(payload.getAll('email')).toEqual([email]);
    expect(payload.getAll('notes')).toEqual([notes]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'User updated', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toContainText(updatedName);
    await tracker.waitForQuiet(submittedAt);
    expect(saves).toBe(1);
    expect(refreshes).toBe(1);
    expect(await readUserFields(page, sk, id)).toEqual({ name: updatedName, login, email, notes });
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
    if (id && security) {
      const removed = await page.request.get('/index.php', {
        headers: { 'X-CSRF': security.csrf },
        params: { r: `user/delete/${id}`, sk: security.sk, isAjax: '1' },
      });
      expect(removed.status()).toBe(200);
      expect((await removed.json()).status).toBe('OK');
    }
  }
});
