// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { randomUUID } from 'node:crypto';
import type { Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('Edit Profile Save rejects a duplicate name and persists a corrected edit', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const originalName = `Synthetic Profile ${suffix}`;
  const updatedName = `Updated Profile ${suffix}`;
  const duplicateName = FIXTURE.names.demoProfile;
  let profileId: string | null = null;
  let security: { sk: string; csrf: string } | undefined;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const { sk, csrf } = security;
    const grid = page.locator('#data-table-tblProfiles');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();

    const readProfile = async (route: string) => {
      const response = await page.request.get('/index.php', {
        params: { r: route, sk, isAjax: '1' },
      });
      expect(response.status()).toBe(200);
      const body = await response.json() as { status: string; data: { html: string } };
      expect(body.status).toBe('OK');
      return page.evaluate((html) => {
        const form = new DOMParser().parseFromString(html, 'text/html').querySelector('#frmProfile');
        return {
          name: form?.querySelector<HTMLInputElement>('[name="profile_name"]')?.value,
          viewAccounts: form?.querySelector<HTMLInputElement>('[name="profile_accview"]')?.checked,
          manageTags: form?.querySelector<HTMLInputElement>('[name="profile_tags"]')?.checked,
        };
      }, body.data.html);
    };
    const searchProfileIds = async (profileName: string) => {
      const read = await page.request.get('/index.php', {
        params: { r: 'userProfile/search', sk, isAjax: '1', search: profileName },
      });
      expect(read.status()).toBe(200);
      const body = await read.json() as { status: string; data: { html: string } };
      expect(body.status).toBe('OK');
      return page.evaluate(({ html, profileName }) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return Array.from(doc.querySelectorAll('tr[data-item-id]'))
          .filter((row) => row.querySelector('td.cell-data')?.textContent?.trim() === profileName)
          .map((row) => row.getAttribute('data-item-id'));
      }, { html: body.data.html, profileName });
    };
    const editor = page.locator('#frmProfile');
    const name = editor.locator('[name="profile_name"]');
    const viewAccounts = editor.locator('[name="profile_accview"]');
    const manageTags = editor.locator('[name="profile_tags"]');
    const save = page.locator('button[form="frmProfile"]');
    const isSave = (request: Request, route: string) =>
      request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === route;
    const expectSavePayload = (request: Request, profileName: string, permission: string) => {
      expect(new URL(request.url()).pathname).toBe('/index.php');
      expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
      expect(request.headers()['x-csrf'] === csrf, 'Save must use the active CSRF token').toBe(true);
      const fields = new URLSearchParams(request.postData() ?? '');
      expect(fields.getAll('profile_name')).toEqual([profileName]);
      expect(fields.getAll(permission)).toEqual(['on']);
      expect(fields.getAll('isAjax')).toEqual(['1']);
      expect(fields.getAll('sk').length === 1 && fields.get('sk') === sk, 'Save must use the active session key').toBe(true);
    };
    const duplicateRoute = `userProfile/edit/${FIXTURE.ids.profiles.demo}`;
    const duplicateBefore = await readProfile(duplicateRoute);
    expect(duplicateBefore.name).toBe(duplicateName);

    const id = await test.step('New Profile Save rejects a duplicate name and persists a corrected create', async () => {
      const createRoute = 'userProfile/saveCreate';
      expect(await searchProfileIds(originalName)).toEqual([]);
      expect(await searchProfileIds(duplicateName)).toEqual([String(FIXTURE.ids.profiles.demo)]);
      const [opened] = await Promise.all([
        page.waitForResponse((response) =>
          response.request().method() === 'GET' && parseActionRoute(response.url()) === 'userProfile/create'),
        panel.locator('[data-onclick="appMgmt/show"][data-action-route="userProfile/create"]').click(),
      ]);
      expect(opened.status()).toBe(200);
      expect((await opened.json()).status).toBe('OK');
      await expect(editor).toHaveAttribute('method', 'post');
      await expect(editor).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(editor).toHaveAttribute('data-action-route', createRoute);
      await name.fill(duplicateName);
      await editor.locator('a[href="#management-panel"]').click();
      await editor.locator('label[for="profile_tags"]').click();
      await expect(manageTags).toBeChecked();
      const rejectedAt = Date.now();
      const [rejected] = await Promise.all([
        page.waitForResponse((response) => isSave(response.request(), createRoute)),
        save.click(),
      ]);
      expectSavePayload(rejected.request(), duplicateName, 'profile_tags');
      expect(rejected.status()).toBe(200);
      expect(await rejected.json()).toEqual({ status: 'ERROR', description: 'Duplicated profile name', data: null });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText('Duplicated profile name');
      await expect(name).toHaveValue(duplicateName);
      await expect(manageTags).toBeChecked();
      await expect(save).toBeEnabled();
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await tracker.waitForQuiet(rejectedAt);
      expect(tracker.actionCount(createRoute, rejectedAt)).toBe(1);
      expect(tracker.actionCount('accessManager/index', rejectedAt)).toBe(0);
      expect(await searchProfileIds(duplicateName)).toEqual([String(FIXTURE.ids.profiles.demo)]);
      expect(await readProfile(duplicateRoute)).toEqual(duplicateBefore);

      await name.fill(originalName);
      const savedAt = Date.now();
      const [created, refreshed] = await Promise.all([
        page.waitForResponse((response) => isSave(response.request(), createRoute)),
        page.waitForResponse((response) =>
          response.request().method() === 'GET'
          && parseActionRoute(response.url()) === 'accessManager/index'
          && new URL(response.url()).searchParams.get('tabIndex') === tabIndex),
        save.click(),
      ]);
      expectSavePayload(created.request(), originalName, 'profile_tags');
      expect(created.status()).toBe(200);
      expect(await created.json()).toEqual({ status: 'OK', description: 'Profile added', data: null });
      expect(refreshed.status()).toBe(200);
      await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Profile added');
      await expect(editor).toHaveCount(0);
      await tracker.waitForQuiet(savedAt);
      expect(tracker.actionCount(createRoute, savedAt)).toBe(1);
      expect(tracker.actionCount('accessManager/index', savedAt)).toBe(1);
      const matches = await searchProfileIds(originalName);
      expect(matches).toEqual([expect.stringMatching(/^[1-9]\d*$/)]);
      const [createdId] = matches;
      profileId = createdId;
      await expect(grid.locator(`tr[data-item-id="${createdId}"]`)).toContainText(originalName);
      expect(await readProfile(`userProfile/edit/${createdId}`)).toEqual({
        name: originalName, viewAccounts: false, manageTags: true,
      });
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      return createdId;
    });

    const row = grid.locator(`tr[data-item-id="${id}"]`);
    const editRoute = `userProfile/edit/${id}`;
    const saveRoute = `userProfile/saveEdit/${id}`;
    const before = await readProfile(editRoute);

    const [opened] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === editRoute),
      row.locator('[data-onclick="appMgmt/show"][data-action-route="userProfile/edit"]').click(),
    ]);
    expect(opened.status()).toBe(200);
    expect((await opened.json()).status).toBe('OK');
    await expect(editor).toHaveAttribute('method', 'post');
    await expect(editor).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(editor).toHaveAttribute('data-action-route', saveRoute);
    await expect(name).toHaveValue(originalName);
    await expect(viewAccounts).not.toBeChecked();

    await name.fill(duplicateName);
    await editor.locator('label[for="profile_accview"]').click();
    await expect(viewAccounts).toBeChecked();
    const rejectedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request(), saveRoute)),
      save.click(),
    ]);
    expectSavePayload(rejected.request(), duplicateName, 'profile_accview');
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual({ status: 'ERROR', description: 'Duplicated profile name', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText('Duplicated profile name');
    await expect(name).toHaveValue(duplicateName);
    await expect(viewAccounts).toBeChecked();
    await expect(save).toBeEnabled();
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await tracker.waitForQuiet(rejectedAt);
    expect(tracker.actionCount('userProfile/saveEdit', rejectedAt)).toBe(1);
    expect(tracker.actionCount('accessManager/index', rejectedAt)).toBe(0);
    expect(await readProfile(editRoute)).toEqual(before);
    expect(await readProfile(duplicateRoute)).toEqual(duplicateBefore);

    await name.fill(updatedName);
    const savedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request(), saveRoute)),
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && parseActionRoute(response.url()) === 'accessManager/index'
        && new URL(response.url()).searchParams.get('tabIndex') === tabIndex),
      save.click(),
    ]);
    expectSavePayload(saved.request(), updatedName, 'profile_accview');
    expect(saved.status()).toBe(200);
    expect(await saved.json()).toEqual({ status: 'OK', description: 'Profile updated', data: null });
    expect(refreshed.status()).toBe(200);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Profile updated');
    await expect(editor).toHaveCount(0);
    await expect(row).toContainText(updatedName);
    await tracker.waitForQuiet(savedAt);
    expect(tracker.actionCount('userProfile/saveEdit', savedAt)).toBe(1);
    expect(tracker.actionCount('accessManager/index', savedAt)).toBe(1);
    expect(await readProfile(editRoute)).toEqual({ name: updatedName, viewAccounts: true, manageTags: true });
    expect(await readProfile(duplicateRoute)).toEqual(duplicateBefore);
  } finally {
    tracker.dispose();
    if (profileId && security) {
      const removed = await page.request.get('/index.php', {
        headers: { 'X-CSRF': security.csrf },
        params: { r: `userProfile/delete/${profileId}`, sk: security.sk, isAjax: '1' },
      });
      expect(removed.status()).toBe(200);
      expect((await removed.json()).status).toBe('OK');
    }
  }
});
