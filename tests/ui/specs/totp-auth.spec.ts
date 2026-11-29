// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { expect, test, type Page } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { ADMIN_CREDENTIALS, DEMO_CREDENTIALS, FIXTURE, RESTRICTED_CREDENTIALS, type FixtureCredential } from '../src/fixture';

const provider = process.env.SP_UI_TOTP_PROVIDER ?? 'browser';
if (provider === 'browser') {
  test.use({ httpCredentials: { username: ADMIN_CREDENTIALS.login, password: ADMIN_CREDENTIALS.password } });
}

test('the test server rejects an untrusted identity header', async ({ playwright, baseURL }) => {
  test.skip(provider !== 'browser', 'Applies only to the trusted HTTP server');
  if (!baseURL) throw new Error('Missing runner-owned origin');
  const client = await playwright.request.newContext({ baseURL, httpCredentials: { username: 'invalid', password: 'invalid' } });
  try {
    const response = await client.post('/index.php?r=login/login', {
      headers: { 'X-Authorization': 'Basic ' + Buffer.from(`${ADMIN_CREDENTIALS.login}:${ADMIN_CREDENTIALS.password}`).toString('base64') },
      form: {},
    });
    expect(response.status()).toBe(401);
    const wrongPassword = await client.post('/index.php?r=login/login', {
      headers: { Authorization: 'Basic ' + Buffer.from(`${ADMIN_CREDENTIALS.login}:wrong-synthetic-password`).toString('base64') },
      form: {},
    });
    expect(wrongPassword.status()).toBe(401);
  } finally {
    await client.dispose();
  }
});

async function submitPrimary(page: Page, credential: FixtureCredential, success = false): Promise<{ status: string; description: string } | null> {
  const login = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === 'login/login');
  await page.goto('/index.php?r=login/index&loggedOut=1');
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true");
  await page.locator('#user').fill(credential.login);
  await page.locator('#pass').fill(credential.password);
  await page.locator('#pass').press('Tab');
  expect((await page.locator('#pass').inputValue()) !== credential.password, 'Password should be encrypted before submission').toBe(true);
  await page.locator('#btnLogin').click();
  const response = await login;
  expect(response.status()).toBe(200);
  if (success) {
    try {
      await page.waitForURL(/r=login(?:%2F|\/)challenge/);
    } catch {
      const reason = await page.evaluate(() => {
        const text = document.querySelector('#toast-container')?.textContent ?? '';
        return ['Wrong login', 'Attempts exceeded', 'Internal error', 'User disabled'].find(message => text.includes(message)) ?? 'no recognized login error';
      });
      throw new Error(`Challenge navigation failed: ${reason}`);
    }
    return null;
  }
  return response.json();
}

async function primaryLogin(page: Page): Promise<void> {
  await submitPrimary(page, ADMIN_CREDENTIALS, true);
}

test('rejects an incorrect primary password', async ({ page }) => {
  const result = await submitPrimary(page, { ...ADMIN_CREDENTIALS, password: 'wrong-synthetic-password' });
  expect(result?.status).toBe('ERROR');
  expect(result?.description).toMatch(/wrong login/i);
  const boot = await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin);
  expect(boot).toBe(false);
});

test('rejects a disabled user after valid primary authentication', async ({ browser, baseURL }) => {
  if (!baseURL) throw new Error('Missing runner-owned origin');
  const context = await browser.newContext({
    baseURL,
    ...(provider === 'browser' ? { httpCredentials: { username: RESTRICTED_CREDENTIALS.login, password: RESTRICTED_CREDENTIALS.password } } : {}),
  });
  try {
    const page = await context.newPage();
    const result = await submitPrimary(page, RESTRICTED_CREDENTIALS);
    expect(result?.status).toBe('ERROR');
    expect(result?.description).toMatch(/user disabled/i);
    const boot = await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin);
    expect(boot).toBe(false);
  } finally {
    await context.close();
  }
});

test('trusted HTTP auto-login reaches the challenge and pending logout stays signed out', async ({ page }) => {
  test.skip(provider !== 'browser', 'Applies only to trusted HTTP authentication');
  await page.goto('/index.php?r=login/index');
  await page.waitForURL(/r=login(?:%2F|\/)challenge/);
  await expect(page.locator('input[name="totpCode"]')).toBeVisible();
  let loginRequestsAfterLogout = 0;
  page.on('request', request => {
    if (new URL(request.url()).searchParams.get('r') === 'login/login') loginRequestsAfterLogout++;
  });
  await page.goto('/index.php?r=login/logout');
  await page.waitForURL(/loggedOut=1/);
  await expect(page.locator('#box-login')).toBeVisible();
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  expect(loginRequestsAfterLogout).toBe(0);
  await expect(page).not.toHaveURL(/challenge/);
});

test('trusted HTTP auto-login rejects a disabled user', async ({ browser, baseURL }) => {
  test.skip(provider !== 'browser', 'Applies only to trusted HTTP authentication');
  if (!baseURL) throw new Error('Missing runner-owned origin');
  const context = await browser.newContext({
    baseURL, httpCredentials: { username: RESTRICTED_CREDENTIALS.login, password: RESTRICTED_CREDENTIALS.password },
  });
  try {
    const page = await context.newPage();
    const login = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === 'login/login');
    await page.goto('/index.php?r=login/index');
    const response = await (await login).json();
    expect(response.status).toBe('ERROR');
    expect(response.description).toMatch(/user disabled/i);
    expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(false);
  } finally {
    await context.close();
  }
});

test('trusted HTTP full-session logout stays signed out without TOTP', async ({ browser, baseURL }) => {
  test.skip(provider !== 'browser', 'Applies only to trusted HTTP authentication');
  if (!baseURL) throw new Error('Missing runner-owned origin');
  const context = await browser.newContext({
    baseURL, httpCredentials: { username: DEMO_CREDENTIALS.login, password: DEMO_CREDENTIALS.password },
  });
  try {
    const page = await context.newPage();
    await page.goto('/index.php?r=login/index');
    await page.waitForURL(/r=index$/);
    let loginRequestsAfterLogout = 0;
    page.on('request', request => {
      if (new URL(request.url()).searchParams.get('r') === 'login/login') loginRequestsAfterLogout++;
    });
    await page.goto('/index.php?r=login/logout');
    const toast = page.locator('#toast-container .toast-warning');
    await expect(toast).toBeVisible();
    await toast.locator('.toast-close-button').click();
    await page.waitForURL(/loggedOut=1/);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    expect(loginRequestsAfterLogout).toBe(0);
    expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(false);
  } finally {
    await context.close();
  }
});

test('primary authentication leaves an enrolled user in a restricted challenge', async ({ page }) => {
  await primaryLogin(page);
  await expect(page.getByRole('heading', { name: 'Authenticator recovery' })).toBeVisible();
  await expect(page.locator('input[name="totpCode"]')).toBeVisible();
  const denied = await page.evaluate(async () => {
    const response = await fetch('/index.php?r=bootstrap/getEnvironment', { redirect: 'manual' });
    return response.status;
  });
  expect(denied).toBe(403);
  const challenge = page.locator('form').filter({ has: page.locator('input[name="totpCode"]') });
  if (provider !== 'browser') {
    await challenge.locator('input[name="user"]').fill(ADMIN_CREDENTIALS.login);
    await challenge.locator('input[name="pass"]').fill(ADMIN_CREDENTIALS.password);
  }
  await challenge.locator('input[name="totpCode"]').fill('invalid');
  await challenge.getByRole('button').click();
  await expect(page.getByRole('alert')).toBeVisible();
  const afterFailure = await page.evaluate(async () => {
    const response = await fetch('/index.php?r=bootstrap/getEnvironment');
    return response.ok ? (await response.json()).data?.loggedin === true : false;
  });
  expect(afterFailure).toBe(false);
  const recoveryAfterFailure = await page.evaluate(async () => (await fetch('/index.php?r=login/recovery')).status);
  expect(recoveryAfterFailure).toBe(403);
  await primaryLogin(page);
  await expect(page.locator('input[name="totpCode"]')).toBeVisible();
  expect(await page.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
  const before = await page.context().cookies();
  const oldSession = before.find(cookie => cookie.name === 'PHPSESSID');
  expect(oldSession).toBeDefined();
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const digest = createHmac('sha1', FIXTURE.totpSeed).update(counter).digest();
  const offset = digest[digest.length - 1]! & 15;
  const code = String((digest.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(6, '0');
  if (provider !== 'browser') {
    await page.locator('form').filter({ has: page.locator('input[name="totpCode"]') }).locator('input[name="user"]').fill(ADMIN_CREDENTIALS.login);
    await page.locator('form').filter({ has: page.locator('input[name="totpCode"]') }).locator('input[name="pass"]').fill(ADMIN_CREDENTIALS.password);
  }
  await page.locator('input[name="totpCode"]').fill(code);
  await page.getByRole('button', { name: 'Sign in with authenticator' }).click();
  await expect(page.getByRole('link', { name: 'Continue to sysPass' })).toBeVisible();
  const after = await page.context().cookies();
  expect(after.find(cookie => cookie.name === 'PHPSESSID')?.value !== oldSession!.value, 'Session ID should rotate').toBe(true);
  const allowed = await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin);
  expect(allowed).toBe(true);
  const vaultOpened = await page.evaluate(async ({ id, password }) => {
    const boot = await (await fetch('/index.php?r=bootstrap/getEnvironment')).json();
    const result = await (await fetch(`/index.php?r=account/viewPass/${id}`, {
      method: 'POST', headers: { 'X-CSRF': boot.data.csrf },
    })).json();
    return result.status === 'OK' && result.data.html.includes(password);
  }, { id: FIXTURE.ids.accounts.parent, password: FIXTURE.content.parentPassword });
  expect(vaultOpened).toBe(true);
  const oldContext = await page.context().browser()!.newContext({
    baseURL: new URL(page.url()).origin,
    ...(provider === 'browser' ? { httpCredentials: { username: ADMIN_CREDENTIALS.login, password: ADMIN_CREDENTIALS.password } } : {}),
  });
  try {
    await oldContext.addCookies([oldSession!]);
    const oldPage = await oldContext.newPage();
    const protectedRoute = `account/view/${FIXTURE.ids.accounts.parent}`;
    const firstResponse = oldPage.waitForResponse(response => new URL(response.url()).searchParams.get('r') === protectedRoute);
    await oldPage.goto(`/index.php?r=${protectedRoute}`);
    const deniedResponse = await firstResponse;
    expect(deniedResponse.status()).toBe(302);
    const target = new URL(deniedResponse.headers().location ?? '', deniedResponse.url());
    expect(target.searchParams.get('r')).toBe('login');
  } finally {
    await oldContext.close();
  }
  if (provider === 'browser') {
    let loginRequestsAfterLogout = 0;
    page.on('request', request => {
      if (new URL(request.url()).searchParams.get('r') === 'login/login') loginRequestsAfterLogout++;
    });
    await page.goto('/index.php?r=login/logout');
    const toast = page.locator('#toast-container .toast-warning');
    await expect(toast).toBeVisible();
    await toast.locator('.toast-close-button').click();
    await page.waitForURL(/loggedOut=1/);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    expect(loginRequestsAfterLogout).toBe(0);
    await expect(page.locator('#box-login')).toBeVisible();
  }
});
