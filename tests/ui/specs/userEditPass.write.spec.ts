// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { FIXTURE } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

interface LoginAttemptResponse {
  status?: string;
  description?: string;
}

test('temporary password is displayed once and does not reappear in settings', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
    const form = page.locator('#frmTempMasterPass');
    const panelId = await form.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const responsePromise = page.waitForResponse((response) =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === 'configEncryption/saveTemp');
    await page.locator('button[form="frmTempMasterPass"]').click();
    const response = await responsePromise;
    const result = (await response.json()) as { status?: string; data?: { temporaryPassword?: string } };
    const key = result.data?.temporaryPassword ?? '';
    expect(result.status).toBe('OK');
    expect(Boolean(key)).toBe(true);
    await expect(page.locator('#temporary-key-once')).toBeVisible();
    expect((await page.locator('#temporary-key-once').textContent()) === key).toBe(true);
    await page.locator('#temporary-key-once').locator('xpath=ancestor::*[@role="dialog"]').locator('#positive').click();
    await expect(page.locator('#temporary-key-once')).toHaveCount(0);
    await page.reload();
    expect((await page.content()).includes(key)).toBe(false);
  } finally {
    tracker.dispose();
  }
});

async function submitLoginAttempt(
  page: import('@playwright/test').Page,
  login: string,
  password: string,
): Promise<LoginAttemptResponse> {
  const bootResponse = page.waitForResponse(
    (response) => parseActionRoute(response.url()) === 'bootstrap/getEnvironment',
    { timeout: 15_000 },
  );
  const loginResponse = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === 'login/login',
    { timeout: 15_000 },
  );

  await page.goto('/index.php?r=login/index', { waitUntil: 'domcontentloaded' });
  await page.locator('#box-login').waitFor({ state: 'visible', timeout: 15_000 });

  const boot = await bootResponse;
  expect(boot.status()).toBe(200);

  await page.waitForFunction(
    "typeof sysPassApp !== 'undefined' && sysPassApp.config && sysPassApp.config.PKI && sysPassApp.config.PKI.AVAILABLE === true",
    undefined,
    { timeout: 15_000 },
  );

  await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
  await page.locator('#user').fill(login);
  await page.locator('#pass').fill(password);
  await page.locator('#pass').press('Tab');

  await page.locator('#btnLogin').click();
  const response = await loginResponse;
  expect(response.status()).toBe(200);

  return (await response.json()) as LoginAttemptResponse;
}

test('admin user password save changes a disposable user password and closes the popup', async ({
  sessionPage: { page, context, session },
  isolatedPage,
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = String(Date.now());
  const disposableLogin = `e2e_editpass_${suffix}`;
  const disposableName = `Synthetic EditPass ${suffix}`;
  const disposableEmail = `${disposableLogin}@example.invalid`;
  const oldPassword = `OldPass-${suffix}-aB1!`;
  const newPassword = `NewPass-${suffix}-cD2@`;
  let createdId: string | null = null;
  let security: { sk: string; csrf: string } | null = null;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.waitForFunction(
      "typeof sysPassApp !== 'undefined' && sysPassApp.config && sysPassApp.config.PKI && sysPassApp.config.PKI.AVAILABLE === true",
      undefined,
      { timeout: 15_000 },
    );

    security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });

    const encryptedOldPassword = await page.evaluate(
      (secret) => String((0, eval)('sysPassApp').config.PKI.CRYPTO.encrypt(secret) || ''),
      oldPassword,
    );
    expect(Boolean(encryptedOldPassword) && encryptedOldPassword !== oldPassword).toBe(true);

    const createResponse = await page.request.post('/index.php?r=user/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: {
        name: disposableName,
        login: disposableLogin,
        email: disposableEmail,
        usergroup_id: String(FIXTURE.ids.groups.restricted),
        userprofile_id: String(FIXTURE.ids.profiles.restricted),
        isLdap: '0',
        password: encryptedOldPassword,
        password_repeat: encryptedOldPassword,
        sk: security.sk,
        isAjax: '1',
      },
    });
    expect(createResponse.status()).toBe(200);
    const createBody = (await createResponse.json()) as { status?: string };
    expect(createBody.status).toBe('OK');

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblUsers');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

    const row = grid.locator('tr', { hasText: disposableLogin });
    await expect(row).toHaveCount(1);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    createdId = id;

    const saveRoute = `user/saveEditPass/${createdId}`;
    const control = row.locator('[data-onclick="appMgmt/show"][data-action-route="user/editPass"]');
    await expect(control).toHaveAttribute('data-item-id', createdId!);

    const open = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `user/editPass/${createdId}`,
    );
    await control.click();
    expect((await open).status()).toBe(200);

    const form = page.locator('#frmUpdUsrPass');
    await expect(form).toBeVisible();
    await expect(form).toHaveAttribute('data-onsubmit', 'user/savePassword');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);

    await form.locator('[name="password"]').fill(newPassword);
    await form.locator('[name="password"]').press('Tab');
    await form.locator('[name="password_repeat"]').fill(newPassword);
    await form.locator('[name="password_repeat"]').press('Tab');

    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const responsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        new URL(response.url()).searchParams.get('r') === saveRoute,
    );
    await page.locator('button[form="frmUpdUsrPass"]').click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);

    const fields = new URLSearchParams(response.request().postData() ?? '');
    // Compare booleans only: neither credentials nor encrypted values belong in reports.
    for (const field of ['password', 'password_repeat']) {
      const value = fields.get(field);
      expect(Boolean(value) && value !== newPassword, `${field} must be encrypted`).toBe(true);
    }

    const envelope = (await response.json()) as { status?: string; description?: string };
    expect(envelope.status).toBe('OK');
    expect(typeof envelope.description === 'string' && envelope.description.length > 0).toBe(true);

    await expect(page.locator('.toast-success').filter({ hasText: envelope.description! })).toBeVisible();
    await expect(page.locator('.toast-error')).toHaveCount(0);
    await expect(page.locator('.toast-warning')).toHaveCount(0);
    await expect(form).toHaveCount(0);
    await expect(page.locator('#box-popup')).toHaveCount(0);

    // Independent authentication checks in an isolated context:
    // 1. Old password is rejected by DatabaseAuth ('Wrong login').
    const oldLoginResult = await submitLoginAttempt(isolatedPage.page, disposableLogin, oldPassword);
    expect(oldLoginResult.status).toBe('ERROR');
    expect(oldLoginResult.description).toBe('Wrong login');
    await expect(isolatedPage.page.locator('.toast-error').filter({ hasText: 'Wrong login' })).toBeVisible();

    // 2. The new password is accepted, but the missing vault requires a Master Password prompt.
    const newLoginResult = await submitLoginAttempt(isolatedPage.page, disposableLogin, newPassword);
    expect(newLoginResult.status).toBe('ERROR');
    expect(newLoginResult.description).toBe('The Master Password either is not saved or is wrong');
    await expect(
      isolatedPage.page
        .locator('.toast-error')
        .filter({ hasText: 'The Master Password either is not saved or is wrong' }),
    ).toBeVisible();
    await expect(isolatedPage.page.locator('#mpass')).toBeVisible();
    await expect(isolatedPage.page.locator('#masterpass-type-hint')).toContainText('Temporary Master Password');
    const tempCreate = await page.request.post('/index.php?r=configEncryption/saveTemp', {
      headers: { 'X-CSRF': security.csrf },
      form: { temporary_masterpass_maxtime: '3600', sk: security.sk, isAjax: '1' },
    });
    const temporaryResult = (await tempCreate.json()) as { status?: string; data?: { temporaryPassword?: string } };
    expect(temporaryResult.status).toBe('OK');
    const temporaryKey = temporaryResult.data?.temporaryPassword ?? '';
    expect(Boolean(temporaryKey)).toBe(true);
    expect(tempCreate.headers()['cache-control']).toContain('no-store');
    const settings = await page.request.get(`/index.php?r=configManager/index&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    expect(settings.status()).toBe(200);
    expect((await settings.text()).includes(temporaryKey), 'temporary key must not persist in settings').toBe(false);
    await isolatedPage.page.locator('#user').fill(disposableLogin);
    await isolatedPage.page.locator('#pass').fill(newPassword);
    await isolatedPage.page.locator('#pass').press('Tab');
    await isolatedPage.page.locator('#masterpass_type').selectOption('temporary');
    await isolatedPage.page.locator('#mpass').fill(temporaryKey);
    await isolatedPage.page.locator('#mpass').press('Tab');
    await isolatedPage.page.locator('#btnLogin').click();
    await expect(isolatedPage.page.locator('#content')).toBeVisible();

    const otherContext = await context.browser()!.newContext({ baseURL: new URL(page.url()).origin });
    try {
      const otherPage = await otherContext.newPage();
      await loginThroughUi(otherPage, FIXTURE.credentials.admin);
      await expect(otherPage.locator('#content')).toBeVisible();
      const otherEnvironment = await otherPage.request.get('/index.php?r=bootstrap/getEnvironment&isAjax=1');
      const otherData = (await otherEnvironment.json()) as { data?: { csrf?: string } };
      const otherCsrf = otherData.data?.csrf ?? '';
      const replacement = await otherPage.request.post('/index.php?r=configEncryption/saveTemp', {
        headers: { 'X-CSRF': otherCsrf },
        form: { temporary_masterpass_maxtime: '3600', isAjax: '1' },
      });
      const replacementResult = (await replacement.json()) as { status?: string; description?: string };
      expect(replacementResult.status, replacementResult.description).toBe('OK');
      const staleSettings = await page.request.get(`/index.php?r=configManager/index&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
      const stalePresent = (await staleSettings.text()).includes(temporaryKey);
      expect(stalePresent, 'a replaced temporary key must not remain visible').toBe(false);
    } finally {
      await otherContext.close();
    }
    // Reset the password again after the user has acquired a vault.
    await control.click();
    await expect(form).toBeVisible();
    const nextPassword = `NextPass-${suffix}-eF3!`;
    await form.locator('[name="password"]').fill(nextPassword);
    await form.locator('[name="password"]').press('Tab');
    await form.locator('[name="password_repeat"]').fill(nextPassword);
    await form.locator('[name="password_repeat"]').press('Tab');
    const secondSave = page.waitForResponse(
      (response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute,
    );
    await page.locator('button[form="frmUpdUsrPass"]').click();
    expect(((await (await secondSave).json()) as { status?: string }).status).toBe('OK');

    const resetLogin = await submitLoginAttempt(isolatedPage.page, disposableLogin, nextPassword);
    expect(resetLogin.status).toBe('ERROR');
    await expect(isolatedPage.page.locator('#oldpass')).toBeVisible();
    await expect(isolatedPage.page.locator('#mpass')).toBeVisible();
    await isolatedPage.page.locator('#user').fill(disposableLogin);
    await isolatedPage.page.locator('#pass').fill(nextPassword);
    await isolatedPage.page.locator('#pass').press('Tab');
    await isolatedPage.page.locator('#oldpass').fill(newPassword);
    await isolatedPage.page.locator('#oldpass').press('Tab');
    await isolatedPage.page.locator('#mpass').fill('incorrect synthetic master');
    await isolatedPage.page.locator('#mpass').press('Tab');
    const ambiguousResponse = isolatedPage.page.waitForResponse(
      (response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'login/login',
    );
    await isolatedPage.page.locator('#btnLogin').click();
    const ambiguousResult = (await (await ambiguousResponse).json()) as LoginAttemptResponse;
    expect(ambiguousResult.status).toBe('ERROR');
    expect(ambiguousResult.description).toBe('Enter either your previous password or your Master Password, not both');
    await expect(isolatedPage.page.locator('#oldpass')).toBeVisible();
    await expect(isolatedPage.page.locator('#mpass')).toBeVisible();
    await isolatedPage.page.locator('#user').fill(disposableLogin);
    await isolatedPage.page.locator('#pass').fill(nextPassword);
    await isolatedPage.page.locator('#pass').press('Tab');
    await isolatedPage.page.locator('#oldpass').fill('incorrect synthetic password');
    await isolatedPage.page.locator('#oldpass').press('Tab');
    const failedRetry = isolatedPage.page.waitForResponse(
      (response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'login/login',
    );
    await isolatedPage.page.locator('#btnLogin').click();
    expect(((await (await failedRetry).json()) as LoginAttemptResponse).status).toBe('ERROR');
    await expect(isolatedPage.page.locator('#oldpass')).toBeVisible();
    await expect(isolatedPage.page.locator('#mpass')).toBeVisible();
    await isolatedPage.page.locator('#user').fill(disposableLogin);
    await isolatedPage.page.locator('#pass').fill(nextPassword);
    await isolatedPage.page.locator('#pass').press('Tab');
    await isolatedPage.page.locator('#mpass').fill('incorrect synthetic master');
    await isolatedPage.page.locator('#mpass').press('Tab');
    const failedMaster = isolatedPage.page.waitForResponse(
      (response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'login/login',
    );
    await isolatedPage.page.locator('#btnLogin').click();
    expect(((await (await failedMaster).json()) as LoginAttemptResponse).status).toBe('ERROR');
    await expect(isolatedPage.page.locator('#oldpass')).toBeVisible();
    await expect(isolatedPage.page.locator('#mpass')).toBeVisible();
    await isolatedPage.page.locator('#user').fill(disposableLogin);
    await isolatedPage.page.locator('#pass').fill(nextPassword);
    await isolatedPage.page.locator('#pass').press('Tab');
    await isolatedPage.page.locator('#mpass').fill(FIXTURE.credentials.admin.masterPassword);
    await isolatedPage.page.locator('#mpass').press('Tab');
    await isolatedPage.page.locator('#btnLogin').click();
    await expect(isolatedPage.page.locator('#content')).toBeVisible();

    // A later reset can also be recovered with the previous login password.
    await control.click();
    await expect(form).toBeVisible();
    const finalPassword = `FinalPass-${suffix}-gH4!`;
    await form.locator('[name="password"]').fill(finalPassword);
    await form.locator('[name="password"]').press('Tab');
    await form.locator('[name="password_repeat"]').fill(finalPassword);
    await form.locator('[name="password_repeat"]').press('Tab');
    const thirdSave = page.waitForResponse(
      (response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute,
    );
    await page.locator('button[form="frmUpdUsrPass"]').click();
    expect(((await (await thirdSave).json()) as { status?: string }).status).toBe('OK');
    expect((await submitLoginAttempt(isolatedPage.page, disposableLogin, finalPassword)).status).toBe('ERROR');
    await expect(isolatedPage.page.locator('#oldpass')).toBeVisible();
    await isolatedPage.page.locator('#user').fill(disposableLogin);
    await isolatedPage.page.locator('#pass').fill(finalPassword);
    await isolatedPage.page.locator('#pass').press('Tab');
    await isolatedPage.page.locator('#oldpass').fill(nextPassword);
    await isolatedPage.page.locator('#oldpass').press('Tab');
    const finalResponse = isolatedPage.page.waitForResponse(
      (response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'login/login',
    );
    await isolatedPage.page.locator('#btnLogin').click();
    const loginResponse = await finalResponse;
    const outcome = loginResponse.json().then((body: { status?: unknown }) =>
      ['OK', 'ERROR', 'WARNING'].includes(String(body.status)) ? String(body.status) : 'unknown',
    ).catch(() => 'unavailable');
    try {
      await expect(isolatedPage.page.locator('#content')).toBeVisible();
    } catch {
      const currentRoute = new URL(isolatedPage.page.url()).searchParams.get('r');
      const safeRoute = ['index', 'login', 'login/index'].includes(currentRoute ?? '') ? currentRoute : 'other';
      throw new Error(`Previous-password recovery: HTTP ${loginResponse.status()}, status ${await outcome}, route ${safeRoute}`);
    }

    const cleanupResponse = await page.request.get('/index.php', {
      headers: { 'X-CSRF': security.csrf },
      params: { r: `user/delete/${createdId}`, sk: security.sk, isAjax: '1' },
    });
    expect(cleanupResponse.status()).toBe(200);
    const cleanupBody = (await cleanupResponse.json()) as { status?: string };
    expect(cleanupBody.status).toBe('OK');
    createdId = null;

    const verifyDeleted = await page.request.get(
      `/index.php?r=user/search&sk=${encodeURIComponent(security.sk)}&isAjax=1`,
    );
    expect(verifyDeleted.status()).toBe(200);
    expect(await verifyDeleted.text()).not.toContain(disposableLogin);
  } finally {
    if (createdId && security) {
      await page.request.get('/index.php', {
        headers: { 'X-CSRF': security.csrf },
        params: { r: `user/delete/${createdId}`, sk: security.sk, isAjax: '1' },
      });
    }
    tracker.dispose();
  }
});

for (const outcome of ['ERROR', 'WARNING', 'transport'] as const) {
  test(`admin user password save reconciles ${outcome} outcome and preserves the existing credential`, async ({
    sessionPage: { page, context, session },
    isolatedPage,
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const id = String(FIXTURE.ids.users.restricted);
    const saveRoute = `user/saveEditPass/${id}`;
    const message = `Synthetic user password ${outcome}`;
    const envelope = { status: outcome, description: message, messages: [], data: null };
    const candidatePassword = `Synthetic-${Date.now()}-aB1!`;

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
      await page.waitForFunction(
        "typeof sysPassApp !== 'undefined' && sysPassApp.config && sysPassApp.config.PKI && sysPassApp.config.PKI.AVAILABLE === true",
        undefined,
        { timeout: 15_000 },
      );

      const grid = page.locator('#data-table-tblUsers');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const panelId = await panel.getAttribute('id');
      await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

      const control = grid.locator(
        `tr[data-item-id="${id}"] [data-onclick="appMgmt/show"][data-action-route="user/editPass"]`,
      );
      await expect(control).toHaveAttribute('data-item-id', id);

      const open = page.waitForResponse(
        (response) =>
          response.request().method() === 'GET' &&
          new URL(response.url()).searchParams.get('r') === `user/editPass/${id}`,
      );
      await control.click();
      expect((await open).status()).toBe(200);

      const form = page.locator('#frmUpdUsrPass');
      await expect(form).toBeVisible();
      await expect(form).toHaveAttribute('data-onsubmit', 'user/savePassword');
      await expect(form).toHaveAttribute('data-action-route', saveRoute);

      await form.locator('[name="password"]').fill(candidatePassword);
      await form.locator('[name="password"]').press('Tab');
      await form.locator('[name="password_repeat"]').fill(candidatePassword);
      await form.locator('[name="password_repeat"]').press('Tab');

      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute) {
          if (outcome === 'transport') {
            await route.abort('failed');
          } else {
            await route.fulfill({
              status: 200,
              contentType: 'application/json',
              body: JSON.stringify(envelope),
            });
          }
        } else {
          await route.continue();
        }
      });

      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      const requestPromise = page.waitForRequest(
        (request) =>
          request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === saveRoute,
      );
      const responsePromise =
        outcome === 'transport'
          ? null
          : page.waitForResponse(
              (response) =>
                response.request().method() === 'POST' &&
                new URL(response.url()).searchParams.get('r') === saveRoute,
            );

      await page.locator('button[form="frmUpdUsrPass"]').click();
      const request = await requestPromise;
      const fields = new URLSearchParams(request.postData() ?? '');
      // Compare booleans only: neither credentials nor encrypted values belong in reports.
      for (const field of ['password', 'password_repeat']) {
        const value = fields.get(field);
        expect(Boolean(value) && value !== candidatePassword, `${field} must be encrypted`).toBe(true);
      }

      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual(envelope);
        await expect(
          page
            .locator(outcome === 'ERROR' ? '.toast-error' : '.toast-warning')
            .filter({ hasText: message }),
        ).toBeVisible();
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
      }

      await expect(page.locator('.toast-success')).toHaveCount(0);
      await expect(form).toBeVisible();

      // An independent session can still authenticate with the seeded restricted fixture credential.
      await loginThroughUi(isolatedPage.page, FIXTURE.credentials.restricted);
    } finally {
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}
