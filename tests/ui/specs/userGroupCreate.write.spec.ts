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
  const createdDescription = 'Created by the browser workflow';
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
    const { sk, csrf } = security;
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    const form = page.locator('#frmGroups');
    const save = page.locator('button[form="frmGroups"]');
    const openCreateForm = async () => {
      const [opened] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'GET' && parseActionRoute(response.url()) === 'userGroup/create'),
        panel.locator('[data-onclick="appMgmt/show"][data-action-route="userGroup/create"]').click(),
      ]);
      expect(opened.status()).toBe(200);
      expect((await opened.json()).status).toBe('OK');
      await expect(form).toHaveAttribute('method', 'post');
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await form.locator('#selUsers + .selectize-control input').click();
      await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${memberId}"]`).click();
    };
    const isCreateSave = (request: Request) =>
      request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute;

    await test.step('New Group Save creates the synthetic group through the rendered form', async () => {
      expect(await readGroupRows(page, sk, existingName)).toEqual([]);
      await openCreateForm();
      await form.locator('[name="name"]').fill(existingName);
      await form.locator('[name="description"]').fill(createdDescription);

      const savedAt = Date.now();
      const [created, refreshed] = await Promise.all([
        page.waitForResponse((response) => isCreateSave(response.request())),
        page.waitForResponse((response) =>
          response.request().method() === 'GET'
          && parseActionRoute(response.url()) === 'accessManager/index'
          && new URL(response.url()).searchParams.get('tabIndex') === tabIndex),
        save.click(),
      ]);
      const request = created.request();
      expect(new URL(request.url()).pathname).toBe('/index.php');
      expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
      expect(request.headers()['x-csrf'] === csrf, 'Save must use the active CSRF token').toBe(true);
      const fields = new URLSearchParams(request.postData() ?? '');
      expect(fields.getAll('name')).toEqual([existingName]);
      expect(fields.getAll('description')).toEqual([createdDescription]);
      expect(fields.getAll('users[]')).toEqual([memberId]);
      expect(fields.getAll('isAjax')).toEqual(['1']);
      expect(fields.getAll('sk').length === 1 && fields.get('sk') === sk, 'Save must use the active session key').toBe(true);
      expect(created.status()).toBe(200);
      expect(await created.json()).toEqual({ status: 'OK', description: 'Group added', data: null });
      expect(refreshed.status()).toBe(200);
      await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Group added');
      await expect(form).toHaveCount(0);
      await tracker.waitForQuiet(savedAt);
      expect(tracker.actionCount(saveRoute, savedAt)).toBe(1);
      expect(tracker.actionCount('accessManager/index', savedAt)).toBe(1);
    });

    const existing = await readGroupRows(page, sk, existingName);
    expect(existing).toEqual([
      { id: expect.stringMatching(/^\d+$/), fields: expect.arrayContaining([existingName, createdDescription]) },
    ]);
    const id = existing[0]?.id ?? '';
    groupId = id;
    await expect(grid.locator(`tr[data-item-id="${id}"]`)).toContainText(existingName);
    const groupsBefore = await readGroupRows(page, sk);
    expect(groupsBefore).toContainEqual(existing[0]);
    const membersBefore = await readMemberIds(page, sk, groupId);
    expect(membersBefore).toEqual([memberId]);

    await openCreateForm();
    await form.locator('[name="name"]').fill(rejectedName);
    await form.locator('[name="description"]').fill(description);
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
      page.waitForResponse((response) => isCreateSave(response.request())),
      save.click(),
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

    await test.step('Edit Group Save rejects a duplicate name and persists a corrected edit', async () => {
      await page.locator('#box-popup .btn-popup-close').click();
      await expect(form).toHaveCount(0);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      const row = grid.locator(`tr[data-item-id="${id}"]`);
      const edit = row.locator('[data-onclick="appMgmt/show"][data-action-route="userGroup/edit"]');
      const editRoute = `userGroup/edit/${id}`;
      const editSaveRoute = `userGroup/saveEdit/${id}`;
      const [editOpened] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === editRoute),
        edit.click(),
      ]);
      expect(editOpened.status()).toBe(200);
      expect((await editOpened.json()).status).toBe('OK');
      await expect(form).toHaveAttribute('method', 'post');
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', editSaveRoute);
      await expect(form.locator('[name="name"]')).toHaveValue(existingName);

      const duplicateName = FIXTURE.names.restrictedGroup;
      const updatedName = `Updated Group ${suffix}`;
      const updatedDescription = 'Updated group description';
      const addedMember = String(FIXTURE.ids.users.demo);
      const editedMembers = [memberId, addedMember].sort();
      const save = page.locator('button[form="frmGroups"]');
      const isEditSave = (request: Request) =>
        request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === editSaveRoute;
      const expectEditPayload = (request: Request, name: string) => {
        expect(new URL(request.url()).pathname).toBe('/index.php');
        expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
        expect(request.headers()['x-csrf'] === csrf, 'Save must use the active CSRF token').toBe(true);
        const fields = new URLSearchParams(request.postData() ?? '');
        expect(fields.getAll('name')).toEqual([name]);
        expect(fields.getAll('description')).toEqual([updatedDescription]);
        expect(fields.getAll('users[]').sort()).toEqual(editedMembers);
        expect(fields.getAll('isAjax')).toEqual(['1']);
        expect(fields.getAll('sk').length === 1 && fields.get('sk') === sk, 'Save must use the active session key').toBe(true);
      };

      await form.locator('[name="name"]').fill(duplicateName);
      await form.locator('[name="description"]').fill(updatedDescription);
      await form.locator('#selUsers + .selectize-control input').click();
      await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${addedMember}"]`).click();
      const rejectedAt = Date.now();
      const [editRejected] = await Promise.all([
        page.waitForResponse((response) => isEditSave(response.request())),
        save.click(),
      ]);
      expectEditPayload(editRejected.request(), duplicateName);
      expect(editRejected.status()).toBe(200);
      const editError = await editRejected.json();
      expect(editError).toEqual({ status: 'ERROR', description: 'Duplicated group name', data: null });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(editError.description);
      await tracker.waitForQuiet(rejectedAt);
      expect(tracker.actionCount('userGroup/saveEdit', rejectedAt)).toBe(1);
      expect(tracker.actionCount('accessManager/index', rejectedAt)).toBe(0);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(form.locator('[name="name"]')).toHaveValue(duplicateName);
      await expect(form.locator('[name="description"]')).toHaveValue(updatedDescription);
      expect(await form.locator('#selUsers').evaluate((select: HTMLSelectElement) =>
        Array.from(select.selectedOptions, (option) => option.value).sort(),
      )).toEqual(editedMembers);
      await expect(save).toBeEnabled();
      expect(await readGroupRows(page, sk)).toEqual(groupsBefore);
      expect(await readMemberIds(page, sk, id)).toEqual(membersBefore);

      await form.locator('[name="name"]').fill(updatedName);
      const savedAt = Date.now();
      const [saved, refreshed] = await Promise.all([
        page.waitForResponse((response) => isEditSave(response.request())),
        page.waitForResponse((response) =>
          response.request().method() === 'GET'
          && parseActionRoute(response.url()) === 'accessManager/index'
          && new URL(response.url()).searchParams.get('tabIndex') === tabIndex),
        save.click(),
      ]);
      expectEditPayload(saved.request(), updatedName);
      expect(saved.status()).toBe(200);
      expect(await saved.json()).toEqual({ status: 'OK', description: 'Group updated', data: null });
      expect(refreshed.status()).toBe(200);
      await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Group updated');
      await expect(form).toHaveCount(0);
      await expect(row).toContainText(updatedName);
      await tracker.waitForQuiet(savedAt);
      expect(tracker.actionCount('userGroup/saveEdit', savedAt)).toBe(1);
      expect(tracker.actionCount('accessManager/index', savedAt)).toBe(1);
      expect(await readGroupRows(page, sk, updatedName)).toEqual([
        { id, fields: expect.arrayContaining([updatedName, updatedDescription]) },
      ]);
      expect(await readGroupRows(page, sk, existingName)).toEqual([]);
      expect(await readMemberIds(page, sk, id)).toEqual(editedMembers);
    });

    await test.step('Opening the editor for a deleted group displays the server error', async () => {
      const row = grid.locator(`tr[data-item-id="${id}"]`);
      const edit = row.locator('[data-onclick="appMgmt/show"][data-action-route="userGroup/edit"]');
      const removed = await page.request.get('/index.php', {
        headers: { 'X-CSRF': csrf },
        params: { r: `userGroup/delete/${id}`, sk, isAjax: '1' },
      });
      expect(removed.status()).toBe(200);
      expect((await removed.json()).status).toBe('OK');
      groupId = null;
      const groupsAfterRemoval = await readGroupRows(page, sk);
      expect(groupsAfterRemoval.some((group) => group.id === id)).toBe(false);

      await expect(edit).toBeVisible();
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      const openedAt = Date.now();
      const [rejected] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `userGroup/edit/${id}`),
        edit.click(),
      ]);
      const url = new URL(rejected.url());
      expect(url.pathname).toBe('/index.php');
      expect(url.searchParams.get('isAjax')).toBe('1');
      expect(url.searchParams.get('sk') === sk, 'Edit must use the active session key').toBe(true);
      expect(rejected.status()).toBe(200);
      const error = await rejected.json();
      expect(error).toEqual({ status: 'ERROR', description: 'Group not found', data: null });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
      await tracker.waitForQuiet(openedAt);
      await expect(form).toHaveCount(0);
      await expect(edit).toBeVisible();
      expect(tracker.actionCount('accessManager/index', openedAt)).toBe(0);
      expect(await readGroupRows(page, sk)).toEqual(groupsAfterRemoval);
    });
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
