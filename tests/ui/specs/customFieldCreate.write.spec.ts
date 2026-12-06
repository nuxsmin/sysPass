// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request as PlaywrightRequest } from '@playwright/test';

import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('New Field Save creates a custom field definition and reads it back', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const name = `E2E FIELD CREATE ${Date.now()}-${Math.random().toString(36).slice(2, 10)}`;
  const help = `Synthetic field instructions ${name.slice(-8)}`;
  const moduleId = '101';
  const saveRoute = 'customField/saveCreate';
  const isSave = (request: PlaywrightRequest) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === saveRoute;
  const isEdit = (request: PlaywrightRequest) =>
    request.method() === 'POST' && parseActionRoute(request.url()) === 'customField/saveEdit';
  const isEditOpen = (request: PlaywrightRequest) =>
    request.method() === 'GET' && parseActionRoute(request.url()) === 'customField/edit';
  const isRefresh = (request: PlaywrightRequest) =>
    request.method() === 'GET' && parseActionRoute(request.url()) === 'itemManager/index';
  let saves = 0;
  let edits = 0;
  let editOpens = 0;
  let refreshes = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (isSave(request)) saves++;
    if (isEdit(request)) edits++;
    if (isEditOpen(request)) editOpens++;
    if (isRefresh(request)) refreshes++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: name });
    await expect(row).toHaveCount(0);
    await panel.locator('[data-onclick="appMgmt/show"][data-action-route="customField/create"]').click();
    const form = page.locator('#box-popup #frmCustomFields');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    const nameInput = form.locator('[name="name"]');
    const save = page.locator('button[form="frmCustomFields"]');
    await form.locator('[name="help"]').fill(help);
    await form.locator('#sel-module + .selectize-control input').click();
    await page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${moduleId}"]`).click();
    await form.locator('#sel-type + .selectize-control input').click();
    const typeOption = page.locator('.selectize-dropdown:visible [data-selectable]').first();
    const typeId = await typeOption.getAttribute('data-value') ?? '';
    expect(typeId).toMatch(/^[1-9]\d*$/);
    await typeOption.click();
    await form.locator('label[for="required"]').click();
    await form.locator('label[for="encrypted"]').click();
    await expect(form.locator('[name="required"]')).toBeChecked();
    await expect(form.locator('[name="encrypted"]')).toBeChecked();

    const assertSaveRequest = (request: PlaywrightRequest, submittedName: string) => {
      expect(new URL(request.url()).pathname).toBe('/index.php');
      expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
      expect(Boolean(request.headers()['x-csrf'])).toBe(true);
      const payload = new URLSearchParams(request.postData() ?? '');
      const expectedPayload = {
        name: submittedName, help, module: moduleId, type: typeId, required: 'on', encrypted: 'on', isAjax: '1',
      };
      for (const [key, value] of Object.entries(expectedPayload)) {
        expect(payload.getAll(key)).toEqual([value]);
      }
      expect(Boolean(payload.get('sk'))).toBe(true);
    };

    page.on('request', onRequest);
    await test.step('Server rejection preserves the New Field form', async () => {
      // The required input accepts spaces, which the server trims before validating the name.
      const blankName = '   ';
      await nameInput.fill(blankName);
      const submittedAt = Date.now();
      const [rejected] = await Promise.all([
        page.waitForResponse((response) => isSave(response.request())),
        save.click(),
      ]);
      assertSaveRequest(rejected.request(), blankName);
      expect(rejected.status()).toBe(200);
      const error = await rejected.json();
      expect(error).toEqual({ status: 'ERROR', description: 'Field name not set', data: null });
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
      await tracker.waitForQuiet(submittedAt);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(form).toBeVisible();
      await expect(nameInput).toHaveValue(blankName);
      await expect(form.locator('[name="help"]')).toHaveValue(help);
      await expect(form.locator('[name="module"]')).toHaveValue(moduleId);
      await expect(form.locator('[name="type"]')).toHaveValue(typeId);
      await expect(form.locator('[name="required"]')).toBeChecked();
      await expect(form.locator('[name="encrypted"]')).toBeChecked();
      await expect(save).toBeEnabled();
      expect(saves).toBe(1);
      expect(refreshes).toBe(0);

      const search = await page.request.get('/index.php', {
        params: { r: 'customField/search', search: help, sk, isAjax: '1' },
      });
      expect(search.status()).toBe(200);
      const readback = await search.json();
      expect(readback).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
      const rows = await page.evaluate((html: string) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return doc.querySelector('#data-rows-tblCustomFields')?.querySelectorAll('tr[data-item-id]').length;
      }, readback.data.html);
      expect(rows).toBe(0);
    });

    await nameInput.fill(name);
    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) => isSave(response.request())),
      page.waitForResponse((response) => isRefresh(response.request())),
      save.click(),
    ]);
    assertSaveRequest(saved.request(), name);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Field added', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect(row).toHaveCount(1);
    await expect(row.locator('td.cell-data').first()).toHaveText(name);
    const id = await row.getAttribute('data-item-id') ?? '';
    expect(id).toMatch(/^[1-9]\d*$/);

    const editRoute = `customField/saveEdit/${id}`;
    const readDefinition = async () => {
      const read = await page.request.get('/index.php', {
        params: { r: `customField/edit/${id}`, sk, isAjax: '1' },
      });
      expect(read.status()).toBe(200);
      const readback = await read.json();
      expect(readback).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
      return page.evaluate((html: string) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        const form = doc.querySelector('#frmCustomFields');
        return {
          route: form?.getAttribute('data-action-route'),
          name: form?.querySelector<HTMLInputElement>('[name="name"]')?.value,
          help: form?.querySelector<HTMLInputElement>('[name="help"]')?.value,
          module: form?.querySelector<HTMLSelectElement>('[name="module"]')?.value,
          type: form?.querySelector<HTMLSelectElement>('[name="type"]')?.value,
          required: form?.querySelector<HTMLInputElement>('[name="required"]')?.checked,
          encrypted: form?.querySelector<HTMLInputElement>('[name="encrypted"]')?.checked,
        };
      }, readback.data.html);
    };
    const originalDefinition = {
      route: editRoute, name, help, module: moduleId, type: typeId, required: true, encrypted: true,
    };
    expect(await readDefinition()).toEqual(originalDefinition);
    expect(saves).toBe(2);
    expect(refreshes).toBe(1);

    await test.step('Edit Field Save updates the existing definition and reads it back', async () => {
      const editedName = name.replace('CREATE', 'EDIT');
      const editedHelp = `Edited ${help}`;
      const existingRow = grid.locator(`tr[data-item-id="${id}"]`);
      const edit = existingRow.locator('[data-onclick="appMgmt/show"][data-action-route="customField/edit"]');
      const openRoute = `customField/edit/${id}`;
      const matchesOpen = (url: URL) => url.searchParams.get('r') === openRoute;
      const openEdit = async () => {
        const [response] = await Promise.all([
          page.waitForResponse(response => isEditOpen(response.request())),
          edit.click(),
        ]);
        const url = new URL(response.url());
        expect(url.pathname).toBe('/index.php');
        expect(url.searchParams.getAll('r')).toEqual([openRoute]);
        expect(url.searchParams.getAll('isAjax')).toEqual(['1']);
        expect(Boolean(url.searchParams.get('sk'))).toBe(true);
        expect(response.status()).toBe(200);
        return response.json();
      };

      await test.step('Edit Field open shows the error and keeps the selected grid row', async () => {
        const error = { status: 'ERROR', description: 'Synthetic Edit Field open error', data: null };
        const managerUrl = page.url();
        await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        await page.route(matchesOpen, route => route.request().method() === 'GET'
          ? route.fulfill({ status: 200, json: error })
          : route.continue());
        try {
          const openedAt = Date.now();
          expect(await openEdit()).toEqual(error);
          await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
          await tracker.waitForQuiet(openedAt);
          await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
          await expect(page.locator('#box-popup')).toHaveCount(0);
          await expect(page).toHaveURL(managerUrl);
          await expect(existingRow).toBeVisible();
          await expect(existingRow.locator('td.cell-data').first()).toHaveText(name);
          await expect(edit).toBeEnabled();
          expect(editOpens).toBe(1);
          expect(edits).toBe(0);
          expect(saves).toBe(2);
          expect(refreshes).toBe(1);
        } finally {
          await page.unroute(matchesOpen);
        }
      });

      await test.step('The live response opens the prefilled Edit Field form', async () => {
        const openedAt = Date.now();
        expect(await openEdit()).toEqual({
          status: 'OK', description: '', data: { html: expect.stringContaining('id="frmCustomFields"') },
        });
        await expect(page.locator('#box-popup h2')).toContainText('Edit Field');
        await expect(form).toBeVisible();
        await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
        await expect(form).toHaveAttribute('data-action-route', editRoute);
        await expect(nameInput).toHaveValue(name);
        await expect(form.locator('[name="help"]')).toHaveValue(help);
        await expect(form.locator('[name="module"]')).toHaveValue(moduleId);
        await expect(form.locator('[name="type"]')).toHaveValue(typeId);
        await expect(form.locator('[name="required"]')).toBeChecked();
        await expect(form.locator('[name="encrypted"]')).toBeChecked();
        await expect(save).toBeEnabled();
        await tracker.waitForQuiet(openedAt);
        expect(editOpens).toBe(2);
        expect(edits).toBe(0);
        expect(saves).toBe(2);
        expect(refreshes).toBe(1);
      });

      await form.locator('[name="help"]').fill(editedHelp);
      await form.locator('label[for="required"]').click();
      await form.locator('label[for="encrypted"]').click();

      const assertEditRequest = (request: PlaywrightRequest, submittedName: string) => {
        const url = new URL(request.url());
        expect(url.pathname).toBe('/index.php');
        expect(url.searchParams.getAll('r')).toEqual([editRoute]);
        expect(request.headers()['content-type']).toContain('application/x-www-form-urlencoded');
        expect(Boolean(request.headers()['x-csrf'])).toBe(true);
        const payload = new URLSearchParams(request.postData() ?? '');
        for (const [key, value] of Object.entries({
          name: submittedName, help: editedHelp, module: moduleId, type: typeId, isAjax: '1',
        })) {
          expect(payload.getAll(key)).toEqual([value]);
        }
        expect(Boolean(payload.get('sk'))).toBe(true);
        expect(payload.has('required')).toBe(false);
        expect(payload.has('encrypted')).toBe(false);
      };

      await test.step('Server rejection preserves the Edit Field form and stored definition', async () => {
        await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        const blankName = '   ';
        await nameInput.fill(blankName);
        const rejectedAt = Date.now();
        const [rejected] = await Promise.all([
          page.waitForResponse(response => isEdit(response.request())),
          save.click(),
        ]);
        assertEditRequest(rejected.request(), blankName);
        expect(rejected.status()).toBe(200);
        const error = await rejected.json();
        expect(error).toEqual({ status: 'ERROR', description: 'Field name not set', data: null });
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
        await tracker.waitForQuiet(rejectedAt);
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        await expect(form).toBeVisible();
        await expect(form).toHaveAttribute('data-action-route', editRoute);
        await expect(nameInput).toHaveValue(blankName);
        await expect(form.locator('[name="help"]')).toHaveValue(editedHelp);
        await expect(form.locator('[name="module"]')).toHaveValue(moduleId);
        await expect(form.locator('[name="type"]')).toHaveValue(typeId);
        await expect(form.locator('[name="required"]')).toBeChecked({ checked: false });
        await expect(form.locator('[name="encrypted"]')).toBeChecked({ checked: false });
        await expect(save).toBeEnabled();
        await expect(existingRow.locator('td.cell-data').first()).toHaveText(name);
        expect(edits).toBe(1);
        expect(saves).toBe(2);
        expect(refreshes).toBe(1);
        expect(await readDefinition()).toEqual(originalDefinition);
      });

      await nameInput.fill(editedName);
      const submittedAt = Date.now();
      const [updated, reloaded] = await Promise.all([
        page.waitForResponse(response => isEdit(response.request())),
        page.waitForResponse(response => isRefresh(response.request())),
        save.click(),
      ]);
      assertEditRequest(updated.request(), editedName);
      expect(updated.status()).toBe(200);
      const savedEdit = await updated.json();
      expect(savedEdit).toEqual({ status: 'OK', description: 'Field updated', data: null });
      await expect(page.locator('#toast-container .toast-success .toast-message')
        .filter({ hasText: savedEdit.description })).toHaveText(savedEdit.description);
      await expect(form).toBeHidden();
      expect(reloaded.status()).toBe(200);
      expect(new URL(reloaded.url()).searchParams.get('tabIndex')).toBe(tabIndex);
      await expect(existingRow.locator('td.cell-data').first()).toHaveText(editedName);
      await expect(row).toHaveCount(0);
      await tracker.waitForQuiet(submittedAt);
      expect(edits).toBe(2);
      expect(saves).toBe(2);
      expect(refreshes).toBe(2);

      expect(await readDefinition()).toEqual({
        route: editRoute, name: editedName, help: editedHelp, module: moduleId, type: typeId,
        required: false, encrypted: false,
      });
    });
  } finally {
    page.off('request', onRequest);
    tracker.dispose();
  }
});

test('New Field open renders rejection feedback and opens the form on retry', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const createRoute = 'customField/create';
  const matchesCreate = (url: URL) => parseActionRoute(url.href) === createRoute;
  const error = { status: 'ERROR', description: 'Synthetic New Field open error', data: null };
  let opens = 0;
  let followUps = 0;
  const recordRequest = (request: PlaywrightRequest) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === createRoute) opens++;
    if (action === 'itemManager/index' || action === 'customField/saveCreate') followUps++;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    await expect(grid).toBeVisible();
    const rows = grid.locator('tbody');
    const initialRows = await rows.innerText();
    const managerUrl = page.url();
    const control = panel.locator('[data-onclick="appMgmt/show"][data-action-route="customField/create"]');
    const open = async () => {
      const [response] = await Promise.all([
        page.waitForResponse(response => response.request().method() === 'GET' && matchesCreate(new URL(response.url()))),
        control.click(),
      ]);
      const url = new URL(response.url());
      expect(url.pathname).toBe('/index.php');
      expect(url.searchParams.getAll('r')).toEqual([createRoute]);
      expect(url.searchParams.getAll('isAjax')).toEqual(['1']);
      expect(Boolean(url.searchParams.get('sk'))).toBe(true);
      expect(response.status()).toBe(200);
      return response.json();
    };

    page.on('request', recordRequest);
    await test.step('An error leaves the Custom Fields grid open', async () => {
      await page.route(matchesCreate, route => route.request().method() === 'GET'
        ? route.fulfill({ status: 200, json: error })
        : route.continue());
      const openedAt = Date.now();
      expect(await open()).toEqual(error);
      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(error.description);
      await tracker.waitForQuiet(openedAt);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await expect(page.locator('#box-popup')).toHaveCount(0);
      await expect(page).toHaveURL(managerUrl);
      await expect(grid).toBeVisible();
      await expect.poll(() => rows.innerText()).toBe(initialRows);
      await expect(control).toBeEnabled();
      expect(opens).toBe(1);
      expect(followUps).toBe(0);
    });

    await page.unroute(matchesCreate);
    await test.step('The live response opens the New Field form', async () => {
      const openedAt = Date.now();
      expect(await open()).toEqual({ status: 'OK', description: '', data: { html: expect.stringContaining('id="frmCustomFields"') } });
      const popup = page.locator('#box-popup');
      await expect(popup.locator('h2')).toContainText('New Field');
      const form = popup.locator('#frmCustomFields');
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
      await expect(form).toHaveAttribute('data-action-route', 'customField/saveCreate');
      await expect(form.locator('[name="name"]')).toHaveValue('');
      await expect(popup.locator('button[form="frmCustomFields"]')).toBeEnabled();
      await tracker.waitForQuiet(openedAt);
      expect(opens).toBe(2);
      expect(followUps).toBe(0);
    });
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
    await page.unroute(matchesCreate);
  }
});

test('Custom Fields search submits the rendered form and displays matching rows', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const searchRoute = 'customField/search';
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  const query = `Field filter ${suffix}`;
  const firstName = `E2E ${query} A`;
  const nextName = `E2E ${query} B`;
  const otherName = `E2E unrelated field ${suffix}`;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const createForm = await page.request.get('/index.php', {
      params: { r: 'customField/create', sk: security.sk, isAjax: '1' },
    });
    expect(createForm.status()).toBe(200);
    const createFormBody = await createForm.json();
    expect(createFormBody).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
    const type = await page.evaluate((html: string) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      return Array.from(doc.querySelectorAll<HTMLOptionElement>('#sel-type option'))
        .find(option => Number(option.value) > 0)?.value ?? '';
    }, createFormBody.data.html);
    expect(type).toMatch(/^[1-9]\d*$/);

    // The search query orders by module ID, so the two matches have distinct sort keys.
    const fixtures = [[firstName, '1'], [nextName, '101'], [otherName, '101']] as const;
    for (const [name, module] of fixtures) {
      const created = await page.request.post('/index.php?r=customField/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name, type, module, sk: security.sk, isAjax: '1' },
      });
      expect(created.status()).toBe(200);
      expect(await created.json()).toEqual({ status: 'OK', description: 'Field added', data: null });
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const gridSelector = '#data-table-tblCustomFields';
    const grid = page.locator(gridSelector);
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const tab = page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`);
    await tab.click();
    const rows = grid.locator('tr[data-item-id]');
    const otherRow = rows.filter({ hasText: otherName });
    await expect(otherRow).toBeVisible();
    const fieldId = async (name: string) => {
      const row = rows.filter({ hasText: name });
      await expect(row).toBeVisible();
      const id = await row.getAttribute('data-item-id') ?? '';
      expect(id).toMatch(/^[1-9]\d*$/);
      return id;
    };
    const firstId = await fieldId(firstName);
    const nextId = await fieldId(nextName);

    const form = panel.locator('#frmSearchCustomField');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/search');
    await expect(form).toHaveAttribute('data-action-route', searchRoute);
    await expect(form).toHaveAttribute('data-target', gridSelector);
    const activeTab = await form.locator('[name="activetab"]').inputValue();
    // Use one result per page without adding more synthetic definitions.
    const count = '1';
    await form.locator('[name="count"]').evaluate((element: HTMLInputElement, value) => {
      element.value = value;
    }, count);
    const input = form.locator('input[name="search"]');
    await form.locator('label[id^="btn-search-"]').click();
    await input.fill(query);

    const dispatchSearch = async (activate: () => Promise<void>, term: string, start: string) => {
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
      return searched.json();
    };

    const verifyPage = async (activate: () => Promise<void>, start: string, id: string, name: string) => {
      const result = await dispatchSearch(activate, query, start);
      expect(result).toEqual({ status: 'OK', description: '', data: { html: expect.any(String) } });
      const returnedIds = await page.evaluate((html: string) => {
        const doc = new DOMParser().parseFromString(html, 'text/html');
        return Array.from(doc.querySelectorAll('#data-rows-tblCustomFields tr[data-item-id]'),
          row => row.getAttribute('data-item-id'));
      }, result.data.html);
      expect(returnedIds).toEqual([id]);
      await expect(rows).toHaveCount(1);
      await expect(rows).toHaveAttribute('data-item-id', id);
      await expect(rows.locator('td.cell-data').first()).toHaveText(name);
      await expect(otherRow).toHaveCount(0);
      await expect(input).toHaveValue(query);
      await expect(tab).toHaveAttribute('aria-selected', 'true');
    };

    await verifyPage(() => input.press('Enter'), '0', firstId, firstName);

    const next = grid.locator('#btn-pager-next[data-onclick="appMgmt/nav"]');
    await test.step('Custom Fields Next requests and renders the next filtered page', async () => {
      await expect(next).toHaveAttribute('data-action-form', 'frmSearchCustomField');
      await expect(next).toHaveAttribute('data-start', '1');
      await expect(next).toHaveAttribute('data-count', count);
      await verifyPage(() => next.click(), '1', nextId, nextName);
      await expect(grid.locator(`tr[data-item-id="${firstId}"]`)).toHaveCount(0);
    });

    const verifyRejection = async (activate: () => Promise<void>, term: string, message: string) => {
      const matchesSearch = (url: URL) => url.pathname === '/index.php'
        && url.searchParams.get('r') === searchRoute
        && url.searchParams.get('search') === term
        && url.searchParams.get('start') === '1';
      const error = { status: 'ERROR', description: message, data: null };
      await page.route(matchesSearch, route => route.request().method() === 'GET'
        ? route.fulfill({ status: 200, json: error })
        : route.fallback());
      try {
        expect(await dispatchSearch(activate, term, '1')).toEqual(error);
        const feedback = grid.locator('p.error.round');
        await expect(feedback).toBeVisible();
        await expect(feedback).toContainText(message);
        await expect(rows).toHaveCount(0);
        await expect(input).toHaveValue(term);
        await expect(tab).toHaveAttribute('aria-selected', 'true');
      } finally {
        await page.unroute(matchesSearch);
      }
    };

    await test.step('Custom Fields Next renders rejection feedback', async () => {
      const previous = grid.locator('#btn-pager-prev[data-onclick="appMgmt/nav"]');
      await verifyPage(() => previous.click(), '0', firstId, firstName);
      await verifyRejection(() => next.click(), query, 'Synthetic Custom Fields pager rejection');
    });

    await test.step('Custom Fields search form renders rejection feedback', async () => {
      await verifyPage(() => input.press('Enter'), '1', nextId, nextName);
      const rejectedQuery = `Rejected ${query}`;
      await input.fill(rejectedQuery);
      await verifyRejection(() => input.press('Enter'), rejectedQuery, 'Synthetic Custom Fields form rejection');
    });
  } finally {
    tracker.dispose();
  }
});
