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

async function submitPrimary(page: Page, credential: FixtureCredential, step?: 'challenge' | 'enrollment'): Promise<{ status: string; description: string } | null> {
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
  if (step) {
    try {
      await page.waitForURL(new RegExp(`r=login(?:%2F|/)${step}`));
    } catch {
      const reason = await page.evaluate(() => {
        const text = document.querySelector('#toast-container')?.textContent ?? '';
        return ['Wrong login', 'Attempts exceeded', 'Internal error', 'User disabled'].find(message => text.includes(message)) ?? 'no recognized login error';
      });
      throw new Error(`Navigation to ${step} failed: ${reason}`);
    }
    return null;
  }
  return response.json();
}

async function primaryLogin(page: Page): Promise<void> {
  await submitPrimary(page, ADMIN_CREDENTIALS, 'challenge');
}

function authenticatorCode(seed: string | Buffer): string {
  const counter = Buffer.alloc(8);
  counter.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)));
  const digest = createHmac('sha1', seed).update(counter).digest();
  const offset = digest[digest.length - 1]! & 15;
  return String((digest.readUInt32BE(offset) & 0x7fffffff) % 1000000).padStart(6, '0');
}

function decodeSeed(seed: string): Buffer {
  const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
  const bits = [...seed].map(letter => alphabet.indexOf(letter).toString(2).padStart(5, '0')).join('');
  return Buffer.from((bits.match(/.{8}/g) ?? []).map(byte => parseInt(byte, 2)));
}

async function submitRecoveryForm(page: Page, button: string, fields: Record<string, string> = {}, credential?: FixtureCredential): Promise<Record<string, string>> {
  const recoverySignIn = button === 'Sign in with a recovery code';
  const form = page.locator('form').filter({ has: page.getByRole('button', { name: recoverySignIn ? 'Sign in' : button, exact: true }) });
  if (recoverySignIn) await form.locator('select[name="action"]').selectOption('recover');
  if (credential && provider !== 'browser') {
    await form.locator('input[name="user"]').fill(credential.login);
    await form.locator('input[name="pass"]').fill(credential.password);
  }
  for (const [name, value] of Object.entries(fields)) {
    await form.locator(`input[name="${recoverySignIn && name === 'recoveryCode' ? 'verificationCode' : name}"]`).fill(value);
  }
  const posted = page.waitForResponse(response => response.request().method() === 'POST');
  await form.getByRole('button', { name: recoverySignIn ? 'Sign in' : button, exact: true }).click();
  const headers = (await posted).headers();
  const cacheControl = headers['cache-control'] ?? '';
  expect(cacheControl.split(',').map(directive => directive.trim())).toContain('no-store');
  return headers;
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
  await expect(page.locator('input[name="verificationCode"]')).toBeVisible();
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

test('challenge, recovery-code sign-in, and reset re-enrollment protect Web access', async ({ page, browser, baseURL }) => {
  test.setTimeout(90_000);
  if (!baseURL) throw new Error('Missing runner-owned origin');
  await primaryLogin(page);
  await expect(page.getByRole('heading', { name: 'Authenticator recovery' })).toBeVisible();
  await expect(page.locator('#box-login')).toBeVisible();
  await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(245, 246, 252)');
  await expect(page.locator('.sp-auth-logo')).toHaveJSProperty('complete', true);
  await expect.poll(() => page.locator('.sp-auth-logo').evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
  await expect(page.locator('input[name="user"]')).toHaveCount(1);
  await expect(page.locator('input[name="pass"]')).toHaveCount(1);
  await expect(page.locator('input[name="verificationCode"]')).toBeVisible();
  const denied = await page.evaluate(async () => {
    const response = await fetch('/index.php?r=bootstrap/getEnvironment', { redirect: 'manual' });
    return response.status;
  });
  expect(denied).toBe(403);
  const challenge = page.locator('form').filter({ has: page.locator('input[name="verificationCode"]') });
  if (provider !== 'browser') {
    await challenge.locator('input[name="user"]').fill(ADMIN_CREDENTIALS.login);
    await challenge.locator('input[name="pass"]').fill(ADMIN_CREDENTIALS.password);
  }
  await challenge.locator('input[name="verificationCode"]').fill('invalid');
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
  await expect(page.locator('input[name="verificationCode"]')).toBeVisible();
  expect(await page.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
  const before = await page.context().cookies();
  const oldSession = before.find(cookie => cookie.name === 'PHPSESSID');
  expect(oldSession).toBeDefined();
  const code = authenticatorCode(FIXTURE.totpSeed);
  if (provider !== 'browser') {
    await page.locator('form').filter({ has: page.locator('input[name="verificationCode"]') }).locator('input[name="user"]').fill(ADMIN_CREDENTIALS.login);
    await page.locator('form').filter({ has: page.locator('input[name="verificationCode"]') }).locator('input[name="pass"]').fill(ADMIN_CREDENTIALS.password);
  }
  await page.locator('input[name="verificationCode"]').fill(code);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByRole('link', { name: 'Continue to sysPass' })).toBeVisible();
  const after = await page.context().cookies();
  expect(after.find(cookie => cookie.name === 'PHPSESSID')?.value !== oldSession!.value, 'Session ID should rotate').toBe(true);
  const completion = after.find(cookie => cookie.name === '__Secure-PHPSESSID-completion');
  expect(completion?.secure).toBe(true);
  expect(completion?.httpOnly).toBe(true);
  expect(completion?.sameSite).toBe('Strict');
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

  await page.getByRole('link', { name: 'Manage authenticator recovery' }).click();
  const codeHeaders = await submitRecoveryForm(page, 'Regenerate recovery codes');
  expect(codeHeaders['content-security-policy']).toContain("script-src 'none'");
  await expect(page.locator('li code')).toHaveCount(10);
  await expect(page.locator('script')).toHaveCount(0);
  const [recoveryCode] = await page.locator('li code').allTextContents();
  if (!recoveryCode) throw new Error('Missing synthetic recovery code');
  await page.goto('/index.php?r=login/recovery');
  await expect(page.locator('li code')).toHaveCount(0);
  await page.locator('input[name="confirmReset"]').check();
  await submitRecoveryForm(page, 'Reset verified User’s authenticator', {
    targetId: String(FIXTURE.ids.users.demo), verifiedLogin: DEMO_CREDENTIALS.login,
  });
  await expect(page.getByText(/must enroll again at sign-in/)).toBeVisible();

  const newContext = (credential: FixtureCredential) => browser.newContext({
    baseURL,
    ...(provider === 'browser' ? { httpCredentials: { username: credential.login, password: credential.password } } : {}),
  });
  const recoveryContext = await newContext(ADMIN_CREDENTIALS);
  const replayContext = await newContext(ADMIN_CREDENTIALS);
  const enrollmentContext = await newContext(DEMO_CREDENTIALS);
  try {
    const recoveryPage = await recoveryContext.newPage();
    await primaryLogin(recoveryPage);
    await submitRecoveryForm(recoveryPage, 'Sign in with a recovery code', { recoveryCode }, ADMIN_CREDENTIALS);
    await expect(recoveryPage.getByText(/signed in with a recovery code/)).toBeVisible();
    expect(await recoveryPage.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(true);

    const replayPage = await replayContext.newPage();
    await primaryLogin(replayPage);
    await submitRecoveryForm(replayPage, 'Sign in with a recovery code', { recoveryCode }, ADMIN_CREDENTIALS);
    await expect(replayPage.getByRole('alert')).toBeVisible();
    expect(await replayPage.evaluate(async () => (await fetch('/index.php?r=login/recovery')).status)).toBe(403);

    await recoveryPage.getByRole('link', { name: 'Manage authenticator recovery' }).click();
    await expect(recoveryPage.getByRole('button', { name: 'Regenerate recovery codes' })).toBeVisible();
    const seedHeaders = await submitRecoveryForm(recoveryPage, 'Replace authenticator');
    expect(seedHeaders['content-security-policy']).toContain("script-src 'none'");
    await expect(recoveryPage.locator('script')).toHaveCount(0);
    const replacementSeed = await recoveryPage.locator('main code').textContent();
    if (!replacementSeed) throw new Error('Missing synthetic replacement seed');
    await submitRecoveryForm(recoveryPage, 'Confirm authenticator', { totpCode: authenticatorCode(decodeSeed(replacementSeed)) });
    await expect(recoveryPage.locator('li code')).toHaveCount(10);

    const enrollmentPage = await enrollmentContext.newPage();
    await submitPrimary(enrollmentPage, DEMO_CREDENTIALS, 'enrollment');
    expect(await enrollmentPage.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
    await submitRecoveryForm(enrollmentPage, 'Set up a new authenticator', {}, DEMO_CREDENTIALS);
    await expect(enrollmentPage.locator('script')).toHaveCount(0);
    const resetSeed = await enrollmentPage.locator('main code').textContent();
    if (!resetSeed) throw new Error('Missing synthetic enrollment seed');
    expect(await enrollmentPage.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
    await submitRecoveryForm(enrollmentPage, 'Confirm authenticator', { totpCode: authenticatorCode(decodeSeed(resetSeed)) }, DEMO_CREDENTIALS);
    await expect(enrollmentPage.locator('li code')).toHaveCount(10);
    expect(await enrollmentPage.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(true);
    await enrollmentPage.goto('/index.php?r=login/enrollment');
    await expect(enrollmentPage.locator('li code')).toHaveCount(0);
  } finally {
    await Promise.all([recoveryContext.close(), replayContext.close(), enrollmentContext.close()]);
  }

  if (provider === 'browser') {
    let loginRequestsAfterLogout = 0;
    page.on('request', request => {
      if (new URL(request.url()).searchParams.get('r') === 'login/login') loginRequestsAfterLogout++;
    });
    const sessionCookieNames = ['PHPSESSID', '__Secure-PHPSESSID-completion'];
    const cookiesBeforeLogout = await page.context().cookies();
    const response = await page.goto('/index.php?r=login/logout');
    if (!response) throw new Error('Missing logout response');
    const responseHeaders = await response.headersArray();
    const cookiesAfterLogout = await page.context().cookies();
    for (const name of sessionCookieNames) {
      const previous = cookiesBeforeLogout.find(cookie => cookie.name === name);
      expect(previous !== undefined, `${name} should be present before logout`).toBe(true);
      const expired = responseHeaders.some(header => header.name.toLowerCase() === 'set-cookie'
        && header.value.startsWith(`${name}=`) && /(?:^|;)\s*max-age=0(?:;|$)/i.test(header.value));
      expect(expired, `Logout should expire ${name}`).toBe(true);
      const retained = cookiesAfterLogout.some(cookie => cookie.name === name && cookie.value === previous?.value);
      expect(retained, `The previous ${name} should be removed`).toBe(false);
    }
    expect(cookiesAfterLogout.some(cookie => cookie.name === '__Secure-PHPSESSID-completion')).toBe(false);
    const toast = page.locator('#toast-container .toast-warning');
    await expect(toast).toBeVisible();
    await toast.locator('.toast-close-button').click();
    await page.waitForURL(/loggedOut=1/);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    expect(loginRequestsAfterLogout).toBe(0);
    await expect(page.locator('#box-login')).toBeVisible();
  }
});
