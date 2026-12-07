// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { randomUUID } from 'node:crypto';
import type { Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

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
    await openSeededShell(page, tracker, session);
    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const { sk, csrf } = security;
    const created = await page.request.post('/index.php', {
      params: { r: 'userProfile/saveCreate' },
      headers: { 'X-CSRF': csrf },
      form: { profile_name: originalName, sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect(await created.json()).toEqual({ status: 'OK', description: 'Profile added', data: null });

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblProfiles');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();

    const fixtureRow = grid.locator('tr[data-item-id]').filter({ hasText: originalName });
    await expect(fixtureRow).toHaveCount(1);
    const id = await fixtureRow.getAttribute('data-item-id');
    expect(id).toMatch(/^[1-9]\d*$/);
    profileId = id;
    const row = grid.locator(`tr[data-item-id="${id}"]`);
    const editRoute = `userProfile/edit/${id}`;
    const saveRoute = `userProfile/saveEdit/${id}`;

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
        };
      }, body.data.html);
    };
    const before = await readProfile(editRoute);
    const duplicateBefore = await readProfile(`userProfile/edit/${FIXTURE.ids.profiles.demo}`);
    expect(before).toEqual({ name: originalName, viewAccounts: false });
    expect(duplicateBefore.name).toBe(duplicateName);

    const [opened] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === editRoute),
      row.locator('[data-onclick="appMgmt/show"][data-action-route="userProfile/edit"]').click(),
    ]);
    expect(opened.status()).toBe(200);
    expect((await opened.json()).status).toBe('OK');
    const editor = page.locator('#frmProfile');
    const name = editor.locator('[name="profile_name"]');
    const viewAccounts = editor.locator('[name="profile_accview"]');
    const save = page.locator('button[form="frmProfile"]');
    await expect(editor).toHaveAttribute('method', 'post');
    await expect(editor).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(editor).toHaveAttribute('data-action-route', saveRoute);
    await expect(name).toHaveValue(originalName);
    await expect(viewAccounts).not.toBeChecked();

    const isSave = (request: Request) =>
      request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute;
    const expectSavePayload = (request: Request, profileName: string) => {
      expect(new URL(request.url()).pathname).toBe('/index.php');
      expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
      expect(request.headers()['x-csrf'] === csrf, 'Save must use the active CSRF token').toBe(true);
      const fields = new URLSearchParams(request.postData() ?? '');
      expect(fields.getAll('profile_name')).toEqual([profileName]);
      expect(fields.getAll('profile_accview')).toEqual(['on']);
      expect(fields.getAll('isAjax')).toEqual(['1']);
      expect(fields.getAll('sk').length === 1 && fields.get('sk') === sk, 'Save must use the active session key').toBe(true);
    };

    await name.fill(duplicateName);
    await editor.locator('label[for="profile_accview"]').click();
    await expect(viewAccounts).toBeChecked();
    const rejectedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      save.click(),
    ]);
    expectSavePayload(rejected.request(), duplicateName);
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
    expect(await readProfile(`userProfile/edit/${FIXTURE.ids.profiles.demo}`)).toEqual(duplicateBefore);

    await name.fill(updatedName);
    const savedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && parseActionRoute(response.url()) === 'accessManager/index'
        && new URL(response.url()).searchParams.get('tabIndex') === tabIndex),
      save.click(),
    ]);
    expectSavePayload(saved.request(), updatedName);
    expect(saved.status()).toBe(200);
    expect(await saved.json()).toEqual({ status: 'OK', description: 'Profile updated', data: null });
    expect(refreshed.status()).toBe(200);
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Profile updated');
    await expect(editor).toHaveCount(0);
    await expect(row).toContainText(updatedName);
    await tracker.waitForQuiet(savedAt);
    expect(tracker.actionCount('userProfile/saveEdit', savedAt)).toBe(1);
    expect(tracker.actionCount('accessManager/index', savedAt)).toBe(1);
    expect(await readProfile(editRoute)).toEqual({ name: updatedName, viewAccounts: true });
    expect(await readProfile(`userProfile/edit/${FIXTURE.ids.profiles.demo}`)).toEqual(duplicateBefore);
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
