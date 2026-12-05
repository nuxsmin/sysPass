// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Page, Request as PlaywrightRequest } from '@playwright/test';

import {
  validateCreateDispatch,
  validateCreateEnvelope,
  validateCreatePersistence,
} from '../src/account-create-contract';
import { extractRowIds, getSecurityContext } from '../src/account-manager-fixtures';
import { accountCreateContract } from '../src/contracts';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

const SAVE_CREATE_ROUTE = 'account/saveCreate';
const SAVE_COPY_ROUTE = 'account/saveCopy';

function uniqueSuffix(): string {
  return `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
}

async function selectFixtureValue(page: Page, selector: string, value: number): Promise<void> {
  await expect(page.locator(`${selector} + .selectize-control`)).toHaveCount(1);

  const applied = await page.locator(selector).evaluate((element, selected) => {
    const select = element as HTMLSelectElement & {
      selectize?: { setValue(value: string, silent?: boolean): void };
    };

    if (!select.selectize) {
      return false;
    }

    select.selectize.setValue(String(selected));

    return true;
  }, value);

  expect(applied, `${selector} must be selectize-bound`).toBe(true);
  await expect(page.locator(selector)).toHaveValue(String(value));
}

test('account create submits through the JS form and persists the account', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const writeRequests: PlaywrightRequest[] = [];
  const onRequest = (request: PlaywrightRequest): void => {
    if (request.method() === 'POST' && parseActionRoute(request.url()) === SAVE_CREATE_ROUTE) {
      writeRequests.push(request);
    }
  };

  try {
    page.on('request', onRequest);

    await openSeededShell(page, tracker, session);

    await page.goto(`/index.php?r=account/view/${FIXTURE.ids.accounts.parent}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#client_id + .selectize-control .item')).toHaveText(FIXTURE.names.client);
    await page.goto(`/index.php?r=account/edit/${FIXTURE.ids.accounts.parent}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#client_id')).toHaveValue(String(FIXTURE.ids.clients.primary));
    await openSeededShell(page, tracker, session);

    const createLink = page.locator('.btn-menu[data-route="account/create"]').first();
    await expect(createLink).toHaveAttribute('data-view', 'account');

    const createContract = accountCreateContract({
      mode: 'in-shell',
      parentAccount: FIXTURE.names.parentAccount,
    });
    tracker.setContract(createContract);
    const createSince = Date.now();
    await createLink.click();
    await tracker.waitForReady(createContract, createSince);

    const nameInput = page.locator('#name');
    await expect(nameInput.locator('..')).not.toHaveClass(/is-invalid/);
    expect(await nameInput.evaluate((element: HTMLInputElement) => element.validity.valueMissing)).toBe(true);
    await nameInput.focus();
    await nameInput.blur();
    await expect(nameInput).toHaveAttribute('aria-describedby', 'account-name-error');
    await expect(page.locator('#account-name-error')).toBeVisible();

    for (const destination of ['client_id', 'category_id', 'tags']) {
      const add = page.locator(`button.btn-add-select[data-item-dst="${destination}"]`);
      await expect(add).toHaveCount(1);
      await expect(add).toHaveAttribute('type', 'button');
      await expect(add).toHaveAccessibleName(/\S/);
      await add.focus();
      await expect(add).toBeFocused();
    }

    const passwordInput = page.locator('#frmAccount input[name="password"]');
    const passwordActions = passwordInput.locator('..').locator('..').locator('.password-actions');
    for (const width of [375, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      const inputBox = await passwordInput.boundingBox();
      const actionsBox = await passwordActions.boundingBox();
      expect(inputBox).not.toBeNull();
      expect(actionsBox).not.toBeNull();
      expect(Math.abs(inputBox!.y + inputBox!.height / 2 - (actionsBox!.y + actionsBox!.height / 2))).toBeLessThan(20);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    }
    await page.setViewportSize({ width: 1280, height: 720 });

    const suffix = uniqueSuffix();
    const name = `E2E UI WRITE ${suffix}`;
    const login = `ui-write-${suffix}`;
    const password = `Wr1te-${suffix}!`;

    await page.locator('#name').fill(name);
    await page.locator('#login').fill(login);
    await selectFixtureValue(page, '#client_id', FIXTURE.ids.clients.primary);
    await selectFixtureValue(page, '#category_id', FIXTURE.ids.categories.primary);
    await selectFixtureValue(page, '#tags', FIXTURE.ids.tags.primary);
    await page.locator('a[href="#permission-panel"]').click();
    await selectFixtureValue(page, '#other_users_view', FIXTURE.ids.users.demo);
    await selectFixtureValue(page, '#other_users_edit', FIXTURE.ids.users.restricted);
    await selectFixtureValue(page, '#other_usergroups_view', FIXTURE.ids.groups.demo);
    await selectFixtureValue(page, '#other_usergroups_edit', FIXTURE.ids.groups.restricted);
    await page.locator('label[for="private_enabled"]').click();
    await page.locator('label[for="private_group_enabled"]').click();
    await page.locator('a[href="#account-panel"]').click();
    await page.locator('#frmAccount input[name="password"]').fill(password);
    await page.locator('#frmAccount input[name="password_repeat"]').fill(password);

    const save = page.locator('.item-actions button[type="submit"][form="frmAccount"]').first();
    await expect(save).toHaveCount(1);

    const submitSince = Date.now();
    const responsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        parseActionRoute(response.url()) === SAVE_CREATE_ROUTE,
      { timeout: 15_000 },
    );

    await save.click();
    const response = await responsePromise;

    expect(response.status()).toBe(200);
    await tracker.waitForActions([SAVE_CREATE_ROUTE], submitSince, Date.now() + 15_000);
    expect(writeRequests).toHaveLength(1);
    const submitted = new URLSearchParams(writeRequests[0]!.postData() ?? '');
    expect(submitted.get('tags_update')).toBe('1');
    expect(submitted.getAll('tags[]')).toContain(String(FIXTURE.ids.tags.primary));

    const dispatch = validateCreateDispatch({
      requests: writeRequests.map((recorded) => ({
        method: recorded.method(),
        url: recorded.url(),
        headers: recorded.headers(),
        body: recorded.postData() ?? '',
      })),
      expected: {
        name,
        login,
        clientId: FIXTURE.ids.clients.primary,
        categoryId: FIXTURE.ids.categories.primary,
        password,
      },
    });

    if (!dispatch.ok) {
      throw new Error(dispatch.message);
    }

    const envelope = validateCreateEnvelope(tracker.getJson(SAVE_CREATE_ROUTE, submitSince));

    if (!envelope.ok) {
      throw new Error(envelope.message);
    }

    const accountId = envelope.itemId;
    const nextRoute = envelope.nextAction;

    await tracker.waitForActions([nextRoute], submitSince, Date.now() + 15_000);
    await tracker.waitForQuiet(submitSince);

    await expect(page.locator('#client_id')).toHaveValue(String(FIXTURE.ids.clients.primary));
    await expect(page.locator('#tags')).toHaveValues([String(FIXTURE.ids.tags.primary)]);
    await expect(page.locator('#other_users_view')).toHaveValues([String(FIXTURE.ids.users.demo)]);
    await expect(page.locator('#other_users_edit')).toHaveValues([String(FIXTURE.ids.users.restricted)]);
    await expect(page.locator('#other_usergroups_view')).toHaveValues([String(FIXTURE.ids.groups.demo)]);
    await expect(page.locator('#other_usergroups_edit')).toHaveValues([String(FIXTURE.ids.groups.restricted)]);
    await expect(page.locator('#private_enabled')).toBeChecked();
    await expect(page.locator('#private_group_enabled')).toBeChecked();

    await page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#client_id')).toHaveValue(String(FIXTURE.ids.clients.primary));
    await expect(page.locator('#client_id + .selectize-control')).toContainText(FIXTURE.names.client);
    await expect(page.locator('#private_enabled')).toBeChecked();
    await expect(page.locator('#private_enabled')).toBeDisabled();
    await expect(page.locator('#private_group_enabled')).toBeChecked();
    await expect(page.locator('#private_group_enabled')).toBeDisabled();
    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });

    await selectFixtureValue(page, '#client_id', FIXTURE.ids.clients.secondary);
    await selectFixtureValue(page, '#other_users_view', FIXTURE.ids.users.restricted);
    await page.locator('a[href="#permission-panel"]').click();
    await page.locator('label[for="private_enabled"]').click();
    await page.locator('label[for="private_group_enabled"]').click();
    const updateSince = Date.now();
    const updateRoute = `account/saveEdit/${accountId}`;
    const updateResponse = page.waitForResponse((response) =>
      response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === updateRoute,
    );
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    expect((await (await updateResponse).json()).status).toBe('OK');
    await tracker.waitForActions(['account/view'], updateSince, Date.now() + 15_000);
    await tracker.waitForQuiet(updateSince);
    await expect(page.locator('#client_id + .selectize-control .item')).toBeVisible();
    await expect(page.locator('#client_id + .selectize-control .item')).toHaveText(FIXTURE.names.secondClient);
    await expect(page.locator('#data-accesses')).toContainText(FIXTURE.names.restrictedProfile);
    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#client_id')).toHaveValue(String(FIXTURE.ids.clients.secondary));
    await expect(page.locator('#tags')).toHaveValues([String(FIXTURE.ids.tags.primary)]);
    await expect(page.locator('#other_users_view')).toHaveValues([String(FIXTURE.ids.users.restricted)]);
    // A user has one account grant; assigning view replaces their edit grant.
    await expect(page.locator('#other_users_edit')).toHaveValues([]);
    await expect(page.locator('#other_usergroups_view')).toHaveValues([String(FIXTURE.ids.groups.demo)]);
    await expect(page.locator('#other_usergroups_edit')).toHaveValues([String(FIXTURE.ids.groups.restricted)]);
    await expect(page.locator('#private_enabled')).not.toBeChecked();
    await expect(page.locator('#private_group_enabled')).not.toBeChecked();

    await page.locator('a[href="#permission-panel"]').click();
    await page.locator('label[for="private_enabled"]').click();
    await page.locator('label[for="private_group_enabled"]').click();
    const privateSince = Date.now();
    const privateResponse = page.waitForResponse((response) =>
      response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === updateRoute,
    );
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    expect((await (await privateResponse).json()).status).toBe('OK');
    await tracker.waitForActions(['account/view'], privateSince, Date.now() + 15_000);
    await tracker.waitForQuiet(privateSince);
    await expect(page.locator('#private_enabled')).toBeChecked();
    await expect(page.locator('#private_enabled')).toBeDisabled();
    await expect(page.locator('#private_group_enabled')).toBeChecked();
    await expect(page.locator('#private_group_enabled')).toBeDisabled();

    await page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(accountId));

    const persistence = validateCreatePersistence({
      markup: await page.content(),
      name,
      login,
    });

    if (!persistence.ok) {
      throw new Error(persistence.message);
    }

    const editControl = page.locator('.item-actions [data-onclick="account/edit"]').first();
    await expect(editControl).toHaveCount(1);
    const renderedRoute = await editControl.getAttribute('data-action-route');
    const renderedItemId = await editControl.getAttribute('data-item-id');
    expect(renderedRoute === nextRoute && renderedItemId === String(accountId)).toBe(true);
  } finally {
    page.off('request', onRequest);
    tracker.dispose();
  }
});

test('account create validation keeps the form open without creating an account', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const login = `E2E Create Rejected ${uniqueSuffix()}`;
  const writes: string[] = [];
  const followUps: string[] = [];
  const recordRequest = (request: PlaywrightRequest) => {
    const route = parseActionRoute(request.url());
    if (route && request.method() === 'POST' && route.startsWith('account/')) {
      writes.push(route);
    }
    if (route && /^account\/(create|edit|view)(\/|$)/.test(route)) {
      followUps.push(route);
    }
  };

  try {
    await openSeededShell(page, tracker, session);
    const contract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
    tracker.setContract(contract);
    const createSince = Date.now();
    await page.locator('.btn-menu[data-route="account/create"]').first().click();
    await tracker.waitForReady(contract, createSince);
    const { sk } = await getSecurityContext(page);
    const assertAbsent = async () => {
      const read = await page.request.get('/index.php', {
        params: { r: 'accountManager/search', search: login, sk, isAjax: '1' },
      });
      expect(read.status()).toBe(200);
      const result = await read.json();
      expect(result).toMatchObject({
        status: 'OK',
        data: { html: expect.stringContaining('id="data-rows-tblAccounts"') },
      });
      expect(await extractRowIds(page, result.data.html)).toEqual([]);
    };

    const form = page.locator('#frmAccount');
    await expect(form).toHaveAttribute('data-onsubmit', 'account/save');
    await expect(form).toHaveAttribute('data-action-route', SAVE_CREATE_ROUTE);
    const input = form.locator('#name');
    const save = page.locator('.item-actions button[type="submit"][form="frmAccount"]');
    await form.locator('#login').fill(login);
    await selectFixtureValue(page, '#client_id', FIXTURE.ids.clients.primary);
    await selectFixtureValue(page, '#category_id', FIXTURE.ids.categories.primary);
    await form.locator('input[name="password"]').fill('Synthetic-Create-Password-A1!');
    await form.locator('input[name="password_repeat"]').fill('Synthetic-Create-Password-A1!');
    page.on('request', recordRequest);

    const blankSince = Date.now();
    await save.click();
    await expect(input).toBeFocused();
    await expect(input).toHaveAttribute('aria-describedby', 'account-name-error');
    await expect(form.locator('#account-name-error')).toBeVisible();
    await tracker.waitForQuiet(blankSince);
    expect(writes).toEqual([]);
    expect(followUps).toEqual([]);
    await assertAbsent();

    // The browser's required check accepts whitespace, which the server trims.
    const whitespaceName = '   ';
    await input.fill(whitespaceName);
    const submitSince = Date.now();
    const pending = page.waitForResponse((response) =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === SAVE_CREATE_ROUTE,
    );
    await save.click();
    const response = await pending;
    const submitted = new URLSearchParams(response.request().postData() ?? '');
    expect(submitted.get('name')).toBe(whitespaceName);
    expect(submitted.get('login')).toBe(login);
    expect(response.status()).toBe(400);
    const result = await response.json();
    expect(result).toEqual({ status: 'ERROR', description: 'An account name needed', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-action-route', SAVE_CREATE_ROUTE);
    await expect(input).toHaveValue(whitespaceName);
    await expect(form.locator('#login')).toHaveValue(login);
    await expect(save).toBeEnabled();
    await tracker.waitForQuiet(submitSince);
    expect(writes).toEqual([SAVE_CREATE_ROUTE]);
    expect(followUps).toEqual([]);
    await assertAbsent();
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
  }
});

test('account copy submits through the rendered form and persists a distinct account', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const sourceId = FIXTURE.ids.accounts.parent;
  const suffix = uniqueSuffix();
  const name = `Synthetic account copy ${suffix}`;
  const login = `ui-copy-${suffix}`;
  const password = `Synthetic-Copy-${suffix}!`;
  const writes: PlaywrightRequest[] = [];
  const recordWrite = (request: PlaywrightRequest): void => {
    const route = parseActionRoute(request.url());
    if (request.method() === 'POST' && route?.startsWith('account/save')) {
      writes.push(request);
    }
  };

  try {
    await openSeededShell(page, tracker, session);
    await openCopyForm(page, sourceId);
    const form = page.locator('#frmAccount');
    await expect(form.locator('#client_id')).toHaveValue(String(FIXTURE.ids.clients.primary));
    await expect(form.locator('#category_id')).toHaveValue(String(FIXTURE.ids.categories.primary));
    await form.locator('#name').fill(name);
    await form.locator('#login').fill(login);
    await form.locator('input[name="password"]').fill(password);
    await form.locator('input[name="password_repeat"]').fill(password);

    page.on('request', recordWrite);
    const submitSince = Date.now();
    const saving = page.waitForResponse((response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).searchParams.get('r') === SAVE_COPY_ROUTE,
    );
    const openingEdit = page.waitForResponse((response) =>
      response.request().method() === 'GET' && parseActionRoute(response.url()) === 'account/edit',
    );
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').click();
    const response = await saving;
    expect(response.status()).toBe(200);
    const result = await response.json();
    const envelope = validateCreateEnvelope(result);
    if (!envelope.ok) {
      throw new Error(envelope.message);
    }
    const { itemId, nextAction } = envelope;
    expect(itemId).not.toBe(sourceId);
    expect(nextAction).toBe('account/edit');
    expect(result.description).toEqual(expect.stringMatching(/\S/));
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    const edit = await openingEdit;
    expect(edit.status()).toBe(200);
    expect(new URL(edit.url()).searchParams.get('r')).toBe(`account/edit/${itemId}`);
    await expect(form).toHaveAttribute('data-action-route', 'account/saveEdit');
    await expect(form).toHaveAttribute('data-item-id', String(itemId));
    await tracker.waitForQuiet(submitSince);

    const dispatch = validateCreateDispatch({
      route: SAVE_COPY_ROUTE,
      requests: writes.map((request) => ({
        method: request.method(),
        url: request.url(),
        headers: request.headers(),
        body: request.postData(),
      })),
      expected: { name, login, clientId: FIXTURE.ids.clients.primary, categoryId: FIXTURE.ids.categories.primary, password },
    });
    if (!dispatch.ok) {
      throw new Error(dispatch.message);
    }

    const read = await page.goto(`/index.php?r=account/view/${itemId}`, { waitUntil: 'domcontentloaded' });
    expect(read?.status()).toBe(200);
    await expect(form).toHaveAttribute('data-item-id', String(itemId));
    await expect(form.locator('#name')).toHaveValue(name);
    await expect(form.locator('#login')).toHaveValue(login);
    await expect(form.locator('#client_id')).toHaveValue(String(FIXTURE.ids.clients.primary));
    await expect(form.locator('#category_id')).toHaveValue(String(FIXTURE.ids.categories.primary));
  } finally {
    page.off('request', recordWrite);
    tracker.dispose();
  }
});

async function openCopyForm(page: Page, sourceId: number): Promise<void> {
  await page.goto(`/index.php?r=account/view/${sourceId}`, { waitUntil: 'domcontentloaded' });
  await page.locator('#actions-menu-account').click();
  const copy = page.locator('.item-actions [data-onclick="account/copy"]');
  await expect(copy).toHaveAttribute('data-action-route', 'account/copy');
  await expect(copy).toHaveAttribute('data-item-id', String(sourceId));
  const opening = page.waitForResponse((response) =>
    response.request().method() === 'GET' &&
    new URL(response.url()).searchParams.get('r') === `account/copy/${sourceId}`,
  );
  await copy.click();
  expect((await opening).status()).toBe(200);

  const form = page.locator('#frmAccount');
  await expect(form).toHaveAttribute('data-onsubmit', 'account/save');
  await expect(form).toHaveAttribute('data-action-route', SAVE_COPY_ROUTE);
  await expect(form).toHaveAttribute('data-item-id', '');
}

test('account copy validation keeps the form open without creating an account', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = uniqueSuffix();
  const login = `ui-copy-rejected-${suffix}`;
  const password = `Synthetic-Copy-Rejected-${suffix}!`;
  const name = '   ';
  const writes: PlaywrightRequest[] = [];
  const followUps: string[] = [];
  const recordRequest = (request: PlaywrightRequest): void => {
    const route = parseActionRoute(request.url());
    if (request.method() === 'POST' && route?.startsWith('account/save')) {
      writes.push(request);
    }
    if (route && /^account\/(copy|create|edit|view)$/.test(route)) {
      followUps.push(route);
    }
  };

  try {
    await openSeededShell(page, tracker, session);
    await openCopyForm(page, FIXTURE.ids.accounts.parent);
    const { sk } = await getSecurityContext(page);
    const assertAbsent = async (): Promise<void> => {
      const read = await page.request.get('/index.php', {
        params: { r: 'accountManager/search', search: login, sk, isAjax: '1' },
      });
      expect(read.status()).toBe(200);
      const result = await read.json();
      expect(result).toMatchObject({
        status: 'OK',
        data: { html: expect.stringContaining('id="data-rows-tblAccounts"') },
      });
      expect(await extractRowIds(page, result.data.html)).toEqual([]);
    };
    await assertAbsent();

    const form = page.locator('#frmAccount');
    const save = page.locator('.item-actions button[type="submit"][form="frmAccount"]');
    // Whitespace passes the browser's required check and fails server validation.
    await form.locator('#name').fill(name);
    await form.locator('#login').fill(login);
    await form.locator('input[name="password"]').fill(password);
    await form.locator('input[name="password_repeat"]').fill(password);

    page.on('request', recordRequest);
    const submitSince = Date.now();
    const saving = page.waitForResponse((response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).searchParams.get('r') === SAVE_COPY_ROUTE,
    );
    await save.click();
    const response = await saving;
    expect(response.status()).toBe(400);
    const result = await response.json();
    expect(result).toEqual({ status: 'ERROR', description: 'An account name needed', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(result.description);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-action-route', SAVE_COPY_ROUTE);
    await expect(form).toHaveAttribute('data-item-id', '');
    await expect(form.locator('#name')).toHaveValue(name);
    await expect(form.locator('#login')).toHaveValue(login);
    await expect(save).toBeEnabled();
    await tracker.waitForQuiet(submitSince);
    expect(followUps).toEqual([]);

    const dispatch = validateCreateDispatch({
      route: SAVE_COPY_ROUTE,
      requests: writes.map((request) => ({
        method: request.method(),
        url: request.url(),
        headers: request.headers(),
        body: request.postData(),
      })),
      expected: { name, login, clientId: FIXTURE.ids.clients.primary, categoryId: FIXTURE.ids.categories.primary, password },
    });
    if (!dispatch.ok) {
      throw new Error(dispatch.message);
    }
    await assertAbsent();
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
  }
});
