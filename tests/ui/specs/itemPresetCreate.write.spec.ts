// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Locator, Page, Request as PlaywrightRequest } from '@playwright/test';

import { getSecurityContext } from '../src/account-manager-fixtures';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const createAction = 'itemPreset/create';
const saveRoute = 'itemPreset/saveCreate';
const saveEditAction = 'itemPreset/saveEdit';

type SessionTimeoutDraft = { priority: string; address: string; timeout: string };

async function openPresetDialog(page: Page, panel: Locator, name: string, route: string) {
  const create = panel.getByRole('menuitem', { name, exact: true })
    .and(panel.locator(`[data-onclick="appMgmt/show"][data-action-route="${route}"]`));
  await panel.getByRole('button', { name: 'More Actions' }).click();
  return openPresetForm(page, create, createAction, route);
}

async function openPresetForm(page: Page, control: Locator, action: string, route: string) {
  const [response] = await Promise.all([
    page.waitForResponse(response => parseActionRoute(response.url()) === action),
    control.click(),
  ]);
  const url = new URL(response.url());
  expect(response.request().method()).toBe('GET');
  expect(url.pathname).toBe('/index.php');
  expect(url.searchParams.getAll('r')).toEqual([route]);
  expect(url.searchParams.getAll('isAjax')).toEqual(['1']);
  expect(Boolean(url.searchParams.get('sk'))).toBe(true);
  expect(response.status()).toBe(200);
  return response.json();
}

async function assertOnlyCreateGet(tracker: ActionTracker, openedAt: number) {
  await tracker.waitForQuiet(openedAt);
  expect(tracker.actionCount(createAction, openedAt)).toBe(1);
  expect(tracker.actionCount(saveRoute, openedAt)).toBe(0);
  expect(tracker.actionCount('itemManager/index', openedAt)).toBe(0);
}

test('New Session Timeout Preset Save creates a preset and reads it back', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const type = 'session.timeout';
  const createRoute = `${createAction}/${type}`;
  const userId = String(FIXTURE.ids.users.demo);
  const priority = '127';
  const address = '192.0.2.84/255.255.255.255';
  const timeout = '347';
  const isSave = (request: PlaywrightRequest) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute;
  const isRefresh = (request: PlaywrightRequest) =>
    request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index';

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblItemPreset');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    const tab = page.locator('[data-tab-list]').getByRole('tab', { name: 'Preset Values', exact: true });
    await tab.click();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: type }).filter({
      has: page.locator('td.cell-data', { hasText: new RegExp(`^${priority}$`) }),
    });
    const popup = page.locator('#box-popup');
    const form = popup.locator('#frmItemPreset');
    const save = popup.locator('button[form="frmItemPreset"]');
    const menu = panel.getByRole('button', { name: 'More Actions' });
    const matchesCreate = (url: URL) => url.pathname === '/index.php' && url.searchParams.get('r') === createRoute;
    const open = () => openPresetDialog(page, panel, 'Session Timeout Preset', createRoute);

    const fillPresetFields = async (draft: SessionTimeoutDraft) => {
      await form.locator('[name="priority"]').fill(draft.priority);
      await popup.getByRole('link', { name: 'Session Timeout Preset', exact: true }).click();
      await form.locator('[name="ip_address"]').fill(draft.address);
      await form.locator('[name="timeout"]').fill(draft.timeout);
    };

    const fillCreateDraft = async (draft: SessionTimeoutDraft) => {
      await form.locator('#selUser + .selectize-control input').click();
      await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${userId}"]`).click();
      await fillPresetFields(draft);
    };

    const assertSaveRequest = (request: PlaywrightRequest, route: string, draft: Record<string, string>) => {
      const url = new URL(request.url());
      expect(request.method()).toBe('POST');
      expect(url.pathname).toBe('/index.php');
      expect(url.searchParams.getAll('r')).toEqual([route]);
      expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
      expect(Boolean(request.headers()['x-csrf'])).toBe(true);
      const payload = new URLSearchParams(request.postData() ?? '');
      for (const [key, value] of Object.entries({
        type, user_id: userId, isAjax: '1', ...draft,
      })) {
        expect(payload.getAll(key)).toEqual([value]);
      }
      expect(Boolean(payload.get('sk'))).toBe(true);
    };

    await expect(row).toHaveCount(0);
    await test.step('Session Timeout Preset opening rejection keeps the manager open', async () => {
      const managerUrl = page.url();
      const initialGrid = await grid.innerText();
      const error = { status: 'ERROR', description: 'Synthetic Session Timeout Preset open error', data: null };
      await page.route(matchesCreate, route => route.request().method() === 'GET'
        ? route.fulfill({ status: 200, json: error })
        : route.fallback());
      try {
        const openedAt = Date.now();
        expect(await open()).toEqual(error);
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
        await assertOnlyCreateGet(tracker, openedAt);
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        await expect(popup).toHaveCount(0);
        await expect(page).toHaveURL(managerUrl);
        await expect(tab).toHaveAttribute('aria-selected', 'true');
        await expect(grid).toBeVisible();
        await expect.poll(() => grid.innerText()).toBe(initialGrid);
        await expect(menu).toBeEnabled();
      } finally {
        await page.unroute(matchesCreate);
      }
    });

    await test.step('The live create GET opens the Session Timeout Preset form', async () => {
      const openedAt = Date.now();
      expect(await open()).toEqual({
        status: 'OK', description: '', data: { html: expect.stringContaining('id="frmItemPreset"') },
      });
      await expect(popup.getByRole('heading', { name: /New Value/ })).toBeVisible();
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await expect(form.locator('[name="type"]')).toHaveValue(type);
      await expect(form.locator('[name="user_id"]')).toHaveValue('');
      await expect(form.locator('[name="timeout"]')).toHaveValue('3600');
      await expect(save).toBeEnabled();
      await assertOnlyCreateGet(tracker, openedAt);
    });

    await fillCreateDraft({ priority, address, timeout });
    const submittedAt = Date.now();
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse(response => isSave(response.request())),
      page.waitForResponse(response => isRefresh(response.request())),
      save.click(),
    ]);
    assertSaveRequest(saved.request(), saveRoute, { priority, ip_address: address, timeout });
    expect(saved.status()).toBe(200);
    expect(await saved.json()).toEqual({ status: 'OK', description: 'Value created', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Value created');
    await expect(popup).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.getAll('tabIndex')).toEqual([tabIndex]);
    await expect(tab).toHaveAttribute('aria-selected', 'true');
    await expect(row).toBeVisible();
    const id = await row.getAttribute('data-item-id') ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);
    await tracker.waitForQuiet(submittedAt);
    expect(tracker.actionCount(saveRoute, submittedAt)).toBe(1);
    expect(tracker.actionCount('itemManager/index', submittedAt)).toBe(1);

    const readPreset = async (presetId = id) => {
      const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
      const read = await page.request.get('/index.php', {
        params: { r: `itemPreset/edit/${presetId}`, sk, isAjax: '1' },
      });
      expect(read.status()).toBe(200);
      const readback = await read.json();
      expect(readback).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
      return page.evaluate((html: string) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const form = doc.querySelector('#frmItemPreset');
        return {
          route: form?.getAttribute('data-action-route'),
          type: form?.querySelector<HTMLInputElement>('[name="type"]')?.value,
          userId: form?.querySelector<HTMLSelectElement>('[name="user_id"]')?.value,
          priority: form?.querySelector<HTMLInputElement>('[name="priority"]')?.value,
          address: form?.querySelector<HTMLInputElement>('[name="ip_address"]')?.value,
          timeout: form?.querySelector<HTMLInputElement>('[name="timeout"]')?.value,
        };
      }, readback.data.html);
    };
    const original = { route: `${saveEditAction}/${id}`, type, userId, priority, address, timeout };
    expect(await readPreset()).toEqual(original);

    const editAction = 'itemPreset/edit';
    const editRoute = `${editAction}/${id}`;
    const edit = row.getByRole('button', { name: 'Edit Value', exact: true });
    await expect(edit).toHaveAttribute('data-onclick', 'appMgmt/show');
    await expect(edit).toHaveAttribute('data-action-route', editAction);
    await expect(edit).toHaveAttribute('data-item-id', id);
    const assertOnlyEditGet = async (openedAt: number) => {
      await tracker.waitForQuiet(openedAt);
      expect(tracker.actionCount(editAction, openedAt)).toBe(1);
      expect(tracker.actionCount(saveRoute, openedAt)).toBe(0);
      expect(tracker.actionCount(saveEditAction, openedAt)).toBe(0);
      expect(tracker.actionCount('itemManager/index', openedAt)).toBe(0);
    };

    await test.step('The Edit Value GET error leaves the selected preset visible', async () => {
      const managerUrl = page.url();
      const initialRow = await row.innerText();
      const error = { status: 'ERROR', description: 'Synthetic Edit Value open error', data: null };
      const matchesEdit = (url: URL) => url.pathname === '/index.php' && url.searchParams.get('r') === editRoute;
      await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
      await page.route(matchesEdit, route => route.request().method() === 'GET'
        ? route.fulfill({ status: 200, json: error })
        : route.fallback());
      try {
        const openedAt = Date.now();
        expect(await openPresetForm(page, edit, editAction, editRoute)).toEqual(error);
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
        await assertOnlyEditGet(openedAt);
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        await expect(popup).toHaveCount(0);
        await expect(page).toHaveURL(managerUrl);
        await expect(tab).toHaveAttribute('aria-selected', 'true');
        await expect(row).toBeVisible();
        await expect(row).toHaveAttribute('data-item-id', id);
        await expect.poll(() => row.innerText()).toBe(initialRow);
        await expect(edit).toBeEnabled();
      } finally {
        await page.unroute(matchesEdit);
      }
    });

    await test.step('The live Edit Value GET opens the saved preset', async () => {
      const openedAt = Date.now();
      expect(await openPresetForm(page, edit, editAction, editRoute)).toEqual({
        status: 'OK', description: '', data: { html: expect.stringContaining('id="frmItemPreset"') },
      });
      await expect(popup.getByRole('heading', { name: /Edit Value/ })).toBeVisible();
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', original.route);
      await expect(form.locator('[name="type"]')).toHaveValue(type);
      await expect(form.locator('[name="user_id"]')).toHaveValue(userId);
      await expect(form.locator('[name="priority"]')).toHaveValue(priority);
      await popup.getByRole('link', { name: 'Session Timeout Preset', exact: true }).click();
      await expect(form.locator('[name="ip_address"]')).toHaveValue(address);
      await expect(form.locator('[name="timeout"]')).toHaveValue(timeout);
      await expect(save).toBeEnabled();
      await assertOnlyEditGet(openedAt);
      await popup.locator('.btn-popup-close').click();
      await expect(popup).toBeHidden();
    });

    await test.step('Duplicate preset Save shows the live rejection and preserves the draft', async () => {
      const rejectedTimeout = '389';
      expect(await open()).toMatchObject({ status: 'OK' });
      await fillCreateDraft({ priority, address, timeout: rejectedTimeout });
      await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
      const attemptedAt = Date.now();
      const [rejected] = await Promise.all([
        page.waitForResponse(response => isSave(response.request())),
        save.click(),
      ]);
      assertSaveRequest(rejected.request(), saveRoute, { priority, ip_address: address, timeout: rejectedTimeout });
      expect(rejected.status()).toBe(200);
      expect(await rejected.json()).toEqual({
        status: 'ERROR', description: 'Integrity constraint', data: expect.stringMatching(/\S/),
      });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText('Integrity constraint');
      await tracker.waitForQuiet(attemptedAt);
      expect(tracker.actionCount(saveRoute, attemptedAt)).toBe(1);
      expect(tracker.actionCount('itemManager/index', attemptedAt)).toBe(0);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-action-route', saveRoute);
      await expect(form.locator('[name="type"]')).toHaveValue(type);
      await expect(form.locator('[name="user_id"]')).toHaveValue(userId);
      await expect(form.locator('[name="priority"]')).toHaveValue(priority);
      await expect(form.locator('[name="ip_address"]')).toHaveValue(address);
      await expect(form.locator('[name="timeout"]')).toBeVisible();
      await expect(form.locator('[name="timeout"]')).toHaveValue(rejectedTimeout);
      await expect(save).toBeVisible();
      await expect(save).toBeEnabled();
      await expect(row).toHaveAttribute('data-item-id', id);
      expect(await readPreset()).toEqual(original);
    });

    const updated = { ...original, priority: '126', address: '192.0.2.85/255.255.255.255', timeout: '473' };
    const updatedRow = grid.locator(`tr[data-item-id="${id}"]`);
    await test.step('Edit Value Save updates the existing preset and reads it back', async () => {
      await popup.locator('.btn-popup-close').click();
      await expect(popup).toBeHidden();
      expect(await openPresetForm(page, edit, editAction, editRoute)).toMatchObject({ status: 'OK' });
      await expect(popup.getByRole('heading', { name: /Edit Value/ })).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', updated.route);
      await fillPresetFields(updated);
      await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));

      const editedAt = Date.now();
      const [savedEdit, refreshedEdit] = await Promise.all([
        page.waitForResponse(response => parseActionRoute(response.url()) === saveEditAction),
        page.waitForResponse(response => isRefresh(response.request())),
        save.click(),
      ]);
      assertSaveRequest(savedEdit.request(), updated.route, {
        priority: updated.priority, ip_address: updated.address, timeout: updated.timeout,
      });
      expect(savedEdit.status()).toBe(200);
      expect(await savedEdit.json()).toEqual({ status: 'OK', description: 'Value updated', data: null });
      await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText('Value updated');
      await expect(popup).toBeHidden();
      expect(refreshedEdit.status()).toBe(200);
      expect(new URL(refreshedEdit.url()).searchParams.getAll('tabIndex')).toEqual([tabIndex]);
      await expect(tab).toHaveAttribute('aria-selected', 'true');
      await expect(updatedRow).toBeVisible();
      await expect(updatedRow.locator('td.cell-data').filter({ hasText: new RegExp(`^${updated.priority}$`) })).toBeVisible();
      await expect(row).toHaveCount(0);
      await tracker.waitForQuiet(editedAt);
      expect(tracker.actionCount(saveEditAction, editedAt)).toBe(1);
      expect(tracker.actionCount(saveRoute, editedAt)).toBe(0);
      expect(tracker.actionCount('itemManager/index', editedAt)).toBe(1);

      expect(await readPreset()).toEqual(updated);
    });

    await test.step('Duplicate Edit Value Save preserves the draft and both stored presets', async () => {
      const competing = { type, userId, priority, address: '192.0.2.86/255.255.255.255', timeout: '511' };
      expect(await open()).toMatchObject({ status: 'OK' });
      await fillCreateDraft(competing);
      const [created, refreshed] = await Promise.all([
        page.waitForResponse(response => isSave(response.request())),
        page.waitForResponse(response => isRefresh(response.request())),
        save.click(),
      ]);
      expect(created.status()).toBe(200);
      expect(await created.json()).toEqual({ status: 'OK', description: 'Value created', data: null });
      expect(refreshed.status()).toBe(200);
      await expect(popup).toBeHidden();
      await expect(row).toBeVisible();
      const competingId = await row.getAttribute('data-item-id') ?? '';
      expect(competingId).toMatch(/^[1-9]\d*$/);
      expect(competingId).not.toBe(id);
      const storedCompeting = { ...competing, route: `${saveEditAction}/${competingId}` };
      expect(await readPreset(competingId)).toEqual(storedCompeting);
      expect(await readPreset()).toEqual(updated);

      const managerUrl = page.url();
      const editUpdated = updatedRow.getByRole('button', { name: 'Edit Value', exact: true });
      expect(await openPresetForm(page, editUpdated, editAction, editRoute)).toMatchObject({ status: 'OK' });
      await expect(popup.getByRole('heading', { name: /Edit Value/ })).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', updated.route);
      const draft = { priority: competing.priority, address: '192.0.2.87/255.255.255.255', timeout: '587' };
      await fillPresetFields(draft);
      await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));

      const attemptedAt = Date.now();
      const [rejected] = await Promise.all([
        page.waitForResponse(response => parseActionRoute(response.url()) === saveEditAction),
        save.click(),
      ]);
      assertSaveRequest(rejected.request(), updated.route, {
        priority: draft.priority, ip_address: draft.address, timeout: draft.timeout,
      });
      expect(rejected.status()).toBe(200);
      expect(await rejected.json()).toEqual({
        status: 'ERROR', description: 'Integrity constraint', data: expect.stringMatching(/\S/),
      });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText('Integrity constraint');
      await tracker.waitForQuiet(attemptedAt);
      expect(tracker.actionCount(saveEditAction, attemptedAt)).toBe(1);
      expect(tracker.actionCount(saveRoute, attemptedAt)).toBe(0);
      expect(tracker.actionCount('itemManager/index', attemptedAt)).toBe(0);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-action-route', updated.route);
      await expect(form.locator('[name="type"]')).toHaveValue(type);
      await expect(form.locator('[name="user_id"]')).toHaveValue(userId);
      await expect(form.locator('[name="priority"]')).toHaveValue(draft.priority);
      await expect(form.locator('[name="ip_address"]')).toHaveValue(draft.address);
      await expect(form.locator('[name="timeout"]')).toBeVisible();
      await expect(form.locator('[name="timeout"]')).toHaveValue(draft.timeout);
      await expect(save).toBeVisible();
      await expect(save).toBeEnabled();
      await expect(page).toHaveURL(managerUrl);
      await expect(tab).toHaveAttribute('aria-selected', 'true');
      await expect(updatedRow).toBeVisible();
      await expect(row).toHaveAttribute('data-item-id', competingId);
      expect(await readPreset()).toEqual(updated);
      expect(await readPreset(competingId)).toEqual(storedCompeting);
    });
  } finally {
    tracker.dispose();
  }
});

const presetOpeningCases = [
  {
    type: 'account.password',
    name: 'Account Password Preset',
    assertFields: async (form: Locator) => {
      const length = form.locator('input[name="length"]');
      await expect(length).toBeVisible();
      await expect(length).toHaveValue('1');
      const numbers = form.locator('input[type="checkbox"][name="use_numbers_enabled"]');
      await expect(numbers).toHaveCount(1);
      await expect(numbers).not.toBeChecked();
    },
  },
  {
    type: 'account.permission',
    name: 'Permission Preset',
    assertFields: async (form: Locator) => {
      for (const id of ['users_view', 'users_edit', 'user_groups_view', 'user_groups_edit']) {
        await expect(form.locator(`select#${id}[name="${id}[]"][multiple]`)).toHaveCount(1);
        const input = form.locator(`#${id} + .selectize-control input`);
        await expect(input).toBeVisible();
        await expect(input).toBeEnabled();
      }
    },
  },
  {
    type: 'account.private',
    name: 'Private Account Preset',
    assertFields: async (form: Locator) => {
      for (const id of ['private_user_enabled', 'private_group_enabled']) {
        const toggle = form.locator(`input[type="checkbox"]#${id}[name="${id}"]`);
        await expect(form.locator(`label[for="${id}"]`)).toBeVisible();
        await expect(toggle).toBeEnabled();
        await expect(toggle).not.toBeChecked();
      }
    },
  },
];

for (const { type, name, assertFields } of presetOpeningCases) {
  test(`${name} opening reports rejection and opens the live form on retry`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const route = `${createAction}/${type}`;
    const matchesCreate = (url: URL) => url.pathname === '/index.php' && url.searchParams.get('r') === route;

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const grid = page.locator('#data-table-tblItemPreset');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const tab = page.locator('[data-tab-list]').getByRole('tab', { name: 'Preset Values', exact: true });
      await tab.click();
      const managerUrl = page.url();
      const initialGrid = await grid.innerText();
      const popup = page.locator('#box-popup');

      await test.step(`The ${name} GET error leaves the manager open`, async () => {
        const error = { status: 'ERROR', description: `Synthetic ${name} open error`, data: null };
        await page.route(matchesCreate, route => route.request().method() === 'GET'
          ? route.fulfill({ status: 200, json: error })
          : route.fallback());
        try {
          const openedAt = Date.now();
          expect(await openPresetDialog(page, panel, name, route)).toEqual(error);
          await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
          await assertOnlyCreateGet(tracker, openedAt);
          await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
          await expect(popup).toHaveCount(0);
          await expect(page).toHaveURL(managerUrl);
          await expect(tab).toHaveAttribute('aria-selected', 'true');
          await expect(grid).toBeVisible();
          await expect.poll(() => grid.innerText()).toBe(initialGrid);
          await expect(panel.getByRole('button', { name: 'More Actions' })).toBeEnabled();
        } finally {
          await page.unroute(matchesCreate);
        }
      });

      await test.step(`The live create GET opens the ${name} form`, async () => {
        const openedAt = Date.now();
        expect(await openPresetDialog(page, panel, name, route)).toEqual({
          status: 'OK', description: '', data: { html: expect.stringContaining('id="frmItemPreset"') },
        });
        const form = popup.locator('#frmItemPreset');
        await expect(popup.getByRole('heading', { name: /New Value/ })).toBeVisible();
        await expect(form).toBeVisible();
        await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
        await expect(form).toHaveAttribute('data-action-route', saveRoute);
        await expect(form.locator('[name="type"]')).toHaveValue(type);
        await expect(form.locator('[name="user_id"]')).toHaveValue('');
        await popup.getByRole('link', { name, exact: true }).click();
        await assertFields(form);
        await expect(popup.locator('button[form="frmItemPreset"]')).toBeEnabled();
        await assertOnlyCreateGet(tracker, openedAt);
      });
    } finally {
      tracker.dispose();
    }
  });
}

test('Preset Values search submits the rendered form and displays matching presets', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const searchRoute = 'itemPreset/search';
  const query = 'account.password';
  const fixtures = [
    { type: query, priority: '125' },
    { type: query, priority: '124' },
    { type: 'account.private', priority: '123' },
  ] as const;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const { sk, csrf } = await getSecurityContext(page);
    for (const fixture of fixtures) {
      const created = await page.request.post(`/index.php?r=${saveRoute}`, {
        headers: { 'X-CSRF': csrf },
        form: { ...fixture, user_id: String(FIXTURE.ids.users.demo), sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect(await created.json()).toEqual({ status: 'OK', description: 'Value created', data: null });
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const gridSelector = '#data-table-tblItemPreset';
    const grid = page.locator(gridSelector);
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tab = page.locator('[data-tab-list]').getByRole('tab', { name: 'Preset Values', exact: true });
    await tab.click();

    const rows = grid.locator('tr[data-item-id]');
    const presetId = async ({ type, priority }: typeof fixtures[number]) => {
      const row = rows.filter({
        has: page.locator('td.cell-data', { hasText: new RegExp(`^${priority}$`) }),
      });
      await expect(row).toBeVisible();
      await expect(row.locator('td.cell-data').first()).toHaveText(type);
      const id = await row.getAttribute('data-item-id') ?? '';
      expect(id).toMatch(/^[1-9]\d*$/);
      return id;
    };
    const firstId = await presetId(fixtures[0]);
    const secondId = await presetId(fixtures[1]);
    const unrelatedId = await presetId(fixtures[2]);

    const form = panel.locator('#frmSearchItemPreset');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/search');
    await expect(form).toHaveAttribute('data-action-route', searchRoute);
    await expect(form).toHaveAttribute('data-target', gridSelector);
    const activeTab = await form.locator('[name="activetab"]').inputValue();
    const pageSize = form.locator('[name="count"]');
    const input = form.getByRole('textbox', { name: 'Search for Value', exact: true });
    await form.locator('label[id^="btn-search-"]').click();
    await input.fill(query);

    const dispatchSearch = async (activate: () => Promise<void>, term: string, start: string, count: string) => {
      const submittedAt = Date.now();
      const [searched] = await Promise.all([
        page.waitForResponse(response => parseActionRoute(response.url()) === searchRoute),
        activate(),
      ]);
      expect(searched.request().method()).toBe('GET');
      const url = new URL(searched.url());
      expect(url.pathname).toBe('/index.php');
      for (const [key, value] of Object.entries({
        r: searchRoute, search: term, activetab: activeTab, start, count, isAjax: '1',
      })) {
        expect(url.searchParams.getAll(key)).toEqual([value]);
      }
      expect(searched.status()).toBe(200);
      await tracker.waitForQuiet(submittedAt);
      expect(tracker.actionCount(searchRoute, submittedAt)).toBe(1);
      expect(tracker.actionCount('itemManager/index', submittedAt)).toBe(0);
      return searched.json();
    };

    const verifyPage = async (activate: () => Promise<void>, start: string, count: string, ids: string[]) => {
      const result = await dispatchSearch(activate, query, start, count);
      expect(result).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
      const returnedIds = await page.evaluate((html: string) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return Array.from(doc.querySelectorAll('#data-rows-tblItemPreset tr[data-item-id]'),
          row => row.getAttribute('data-item-id'));
      }, result.data.html);
      expect(returnedIds).toEqual(ids);
      await expect.poll(() => rows.evaluateAll(items => items.map(row => row.getAttribute('data-item-id'))))
        .toEqual(ids);
      await expect(grid.locator(`tr[data-item-id="${unrelatedId}"]`)).toHaveCount(0);
      await expect(input).toHaveValue(query);
      await expect(tab).toHaveAttribute('aria-selected', 'true');
    };

    await verifyPage(() => input.press('Enter'), '0', await pageSize.inputValue(), [firstId, secondId]);

    const count = '1';
    const next = grid.locator('#btn-pager-next[data-onclick="appMgmt/nav"]');
    await test.step('Preset Values Next requests and displays the next filtered page', async () => {
      await pageSize.evaluate((element: HTMLInputElement, value) => { element.value = value; }, count);
      await verifyPage(() => input.press('Enter'), '0', count, [firstId]);

      await expect(next).toBeVisible();
      await expect(next).toHaveAttribute('data-action-form', 'frmSearchItemPreset');
      await expect(next).toHaveAttribute('data-start', '1');
      await expect(next).toHaveAttribute('data-count', count);
      await verifyPage(() => next.click(), '1', count, [secondId]);
      await expect(grid.locator(`tr[data-item-id="${firstId}"]`)).toHaveCount(0);
    });

    const verifyRejection = async (activate: () => Promise<void>, term: string, message: string) => {
      const matchesSearch = (url: URL) => url.pathname === '/index.php'
        && url.searchParams.get('r') === searchRoute
        && url.searchParams.get('search') === term
        && url.searchParams.get('start') === '1'
        && url.searchParams.get('count') === count;
      const error = { status: 'ERROR', description: message, data: null };
      const managerUrl = page.url();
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
        await expect(tab).toHaveAttribute('aria-selected', 'true');
        await expect(page).toHaveURL(managerUrl);
      } finally {
        await page.unroute(matchesSearch);
      }
    };

    await test.step('Preset Values Next renders rejection feedback', async () => {
      const previous = grid.locator('#btn-pager-prev[data-onclick="appMgmt/nav"]');
      await verifyPage(() => previous.click(), '0', count, [firstId]);
      await verifyRejection(() => next.click(), query, 'Synthetic Preset Values pager rejection');
    });

    await test.step('Preset Values search form renders rejection feedback', async () => {
      await verifyPage(() => input.press('Enter'), '1', count, [secondId]);
      const rejectedQuery = 'account.private';
      await input.fill(rejectedQuery);
      await verifyRejection(() => input.press('Enter'), rejectedQuery, 'Synthetic Preset Values form rejection');
    });
  } finally {
    tracker.dispose();
  }
});
