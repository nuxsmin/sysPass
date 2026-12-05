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

async function readGroupRows(page: SessionPage['page'], sk: string, search = '') {
  const response = await page.request.get('/index.php', {
    params: { r: 'userGroup/search', sk, isAjax: '1', search, count: '100' },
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

async function readMemberIds(page: SessionPage['page'], sk: string, groupId: string) {
  const response = await page.request.get('/index.php', {
    params: { r: `userGroup/edit/${groupId}`, sk, isAjax: '1' },
  });
  expect(response.status()).toBe(200);
  const body = await response.json();
  expect(body.status).toBe('OK');
  return page.evaluate((html: string) => {
    const markup = new DOMParser().parseFromString(html, 'text/html');
    return Array.from(
      markup.querySelectorAll<HTMLOptionElement>('#frmGroups #selUsers option[selected]'),
      (option) => option.value,
    ).sort();
  }, body.data.html);
}

test('New Group Save rejects duplicate member IDs and preserves groups and memberships', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const existingName = `Synthetic Member Group ${suffix}`;
  const rejectedName = `Rejected Group ${suffix}`;
  const description = 'Group with duplicate member IDs';
  const memberId = String(FIXTURE.ids.users.restricted);
  const saveRoute = 'userGroup/saveCreate';
  let security: { sk: string; csrf: string } | undefined;
  let groupId: string | null = null;
  let saves = 0;
  let refreshes = 0;
  const recordRequest = (request: Request) => {
    if (request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'accessManager/index') refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const { sk } = security;
    const setup = await page.request.post('/index.php?r=userGroup/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name: existingName, 'users[]': memberId, sk, isAjax: '1' },
    });
    expect(setup.status()).toBe(200);
    expect((await setup.json()).status).toBe('OK');
    const existing = await readGroupRows(page, sk, existingName);
    expect(existing).toEqual([{ id: expect.stringMatching(/^\d+$/), fields: expect.arrayContaining([existingName]) }]);
    groupId = existing[0]?.id ?? '';
    const groupsBefore = await readGroupRows(page, sk);
    expect(groupsBefore).toContainEqual(existing[0]);
    const membersBefore = await readMemberIds(page, sk, groupId);
    expect(membersBefore).toEqual([memberId]);

    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`#tabsHeader a[href="#${await panel.getAttribute('id')}"]`).click();
    const [opened] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'userGroup/create'),
      panel.locator('[data-onclick="appMgmt/show"][data-action-route="userGroup/create"]').click(),
    ]);
    expect(opened.status()).toBe(200);
    expect((await opened.json()).status).toBe('OK');
    const form = page.locator('#frmGroups');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await form.locator('[name="name"]').fill(rejectedName);
    await form.locator('[name="description"]').fill(description);
    await form.locator('#selUsers + .selectize-control input').click();
    await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${memberId}"]`).click();
    // Selectize keeps member selections unique. Add a duplicate field to exercise the live server rejection.
    await form.evaluate((element, id) => {
      const duplicate = document.createElement('input');
      duplicate.type = 'hidden';
      duplicate.name = 'users[]';
      duplicate.value = id;
      element.append(duplicate);
    }, memberId);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.locator('button[form="frmGroups"]').click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([rejectedName]);
    expect(payload.getAll('description')).toEqual([description]);
    expect(payload.getAll('users[]')).toEqual([memberId, memberId]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(rejected.status()).toBe(200);
    const result = await rejected.json();
    expect(result).toEqual({
      status: 'ERROR',
      description: 'Integrity constraint',
      data: expect.stringMatching(/Duplicate entry.*\buk_UserToUserGroup_01\b/),
    });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(form).toBeVisible();
    await expect(form.locator('[name="name"]')).toHaveValue(rejectedName);
    await expect(form.locator('[name="description"]')).toHaveValue(description);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    expect(saves).toBe(1);
    expect(refreshes).toBe(0);
    expect(await readGroupRows(page, sk)).toEqual(groupsBefore);
    expect(await readGroupRows(page, sk, rejectedName)).toEqual([]);
    expect(await readMemberIds(page, sk, groupId)).toEqual(membersBefore);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
    if (groupId && security) {
      const removed = await page.request.get('/index.php', {
        headers: { 'X-CSRF': security.csrf },
        params: { r: `userGroup/delete/${groupId}`, sk: security.sk, isAjax: '1' },
      });
      expect(removed.status()).toBe(200);
      expect((await removed.json()).status).toBe('OK');
    }
  }
});
