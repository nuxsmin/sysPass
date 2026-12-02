// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { expect, test, type Page } from '@playwright/test';
import { createHmac } from 'node:crypto';
import { writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import jsQR from 'jsqr';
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

async function submitPrimary(page: Page, credential: FixtureCredential, step?: 'challenge' | 'enrollment' | 'index'): Promise<{ status: string; description: string } | null> {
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
      await page.waitForURL(step === 'index' ? /r=index$/ : new RegExp(`r=login(?:%2F|/)${step}`));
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

async function expectRecoveryStylesheets(page: Page): Promise<void> {
  await expect(page.locator('body link[rel="stylesheet"]')).toHaveCount(0);
  await expect.poll(() => page.locator('head link[rel="stylesheet"]').evaluateAll(links => (
    (links as HTMLLinkElement[]).map(link => {
      const url = new URL(link.href);
      const request = performance.getEntriesByName(link.href, 'resource').at(-1) as PerformanceResourceTiming | undefined;
      return {
        signed: url.searchParams.get('r') === 'resource/css' && url.searchParams.has('h'),
        status: request?.responseStatus ?? 0,
        recovery: url.searchParams.get('f')?.split(',').includes('recovery.min.css') ?? false,
      };
    })
  )), { message: 'Chromium should fetch both signed CSS bundles' }).toEqual([
    { signed: true, status: 200, recovery: false },
    { signed: true, status: 200, recovery: true },
  ]);
  const recoveryButton = page.locator('.sp-recovery button').first();
  await expect(recoveryButton).toHaveCSS('min-height', '44px');
  const themedColors = await recoveryButton.evaluate(button => {
    const inlineStyle = button.getAttribute('style');
    button.style.setProperty('--sp-accent', 'rgb(35, 51, 74)');
    button.style.setProperty('--sp-on-accent', 'rgb(248, 249, 250)');
    const { backgroundColor, color } = getComputedStyle(button);
    if (inlineStyle === null) {
      button.removeAttribute('style');
    } else {
      button.setAttribute('style', inlineStyle);
    }
    return { backgroundColor, color };
  });
  expect(themedColors).toEqual({ backgroundColor: 'rgb(35, 51, 74)', color: 'rgb(248, 249, 250)' });
}

async function openAuthenticatorRecovery(page: Page): Promise<void> {
  await page.locator('#users-menu-lower-right').click();
  await page.locator('#btnPrefs').click();
  const preferences = page.getByRole('tab', { name: 'Preferences' });
  await preferences.focus();
  await preferences.press('ArrowRight');
  const security = page.getByRole('tab', { name: 'Security', exact: true });
  await expect(security).toBeFocused();
  await expect(security).toHaveAttribute('aria-selected', 'true');
  await expect(preferences).toHaveAttribute('tabindex', '-1');
  await expect(page.getByRole('tabpanel', { name: 'Security' })).toBeVisible();
  await expect(page.getByRole('button', { name: 'Regenerate recovery codes' })).toBeVisible();
  await expect(page.locator('input[name="confirmReset"]')).toHaveCount(0);
}

async function verifyRecoveryPreferences(page: Page): Promise<void> {
  await openAuthenticatorRecovery(page);
  const recoveryPanel = page.getByRole('tabpanel', { name: 'Security' });
  await expect(recoveryPanel.getByRole('heading', { name: 'Authenticator recovery', level: 2 })).toBeVisible();
  const regenerate = recoveryPanel.getByRole('region', { name: 'Recovery codes', exact: true })
    .getByRole('button', { name: 'Regenerate recovery codes' });
  await expect(regenerate).toBeVisible();
  const disableGroup = recoveryPanel.getByRole('region', { name: 'Disable authenticator' });
  await expect(disableGroup.getByRole('heading', { name: 'Disable authenticator', level: 3 })).toBeVisible();
  if (provider === 'browser') {
    await expect(disableGroup.getByRole('button')).toHaveCount(0);
  } else {
    const acknowledgement = disableGroup.getByRole('checkbox', { name: /invalidate my recovery codes.*all Web sessions/ });
    const disable = disableGroup.getByRole('button', { name: 'Disable authenticator' });
    await expect(acknowledgement).not.toBeChecked();
    await expect(disable).toBeEnabled();
    await disable.click();
    await expect(acknowledgement).toBeFocused();
    await expect(acknowledgement).not.toBeChecked();
    await disableGroup.getByText(/^I understand/).click();
    await expect(acknowledgement).toBeChecked();
    await acknowledgement.press('Space');
    await expect(acknowledgement).not.toBeChecked();
    await expect(acknowledgement).toHaveCSS('outline-style', 'solid');
  }
  const confirmation = page.getByRole('dialog', { name: 'Regenerate recovery codes?' });
  const cancel = confirmation.getByRole('button', { name: 'Cancel' });
  const confirm = confirmation.getByRole('button', { name: 'Regenerate codes', exact: true });
  const originalViewport = page.viewportSize()!;
  try {
    // At 200% zoom a 1440px-wide desktop has a 720 CSS pixel layout viewport.
    for (const width of [375, 768, 1440, 720]) {
      await page.setViewportSize({ width, height: originalViewport.height });
      expect(await recoveryPanel.evaluate(panel => panel.scrollWidth <= panel.clientWidth),
        `Security panel at ${width}px`).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth),
        `Page at ${width}px`).toBe(true);
      await regenerate.press('Enter');
      await expect(confirmation).toBeVisible();
      await expect(confirmation).toHaveAccessibleDescription(/existing recovery codes will become invalid/);
      await expect(cancel).toBeFocused();
      await expect(cancel).toBeInViewport({ ratio: 1 });
      await expect(confirm).toBeInViewport({ ratio: 1 });
      await cancel.press('Shift+Tab');
      await expect(confirm).toBeFocused();
      await confirm.press('Tab');
      await expect(cancel).toBeFocused();
      if (width === 375) await cancel.click();
      else await cancel.press('Escape');
      await expect(confirmation).toHaveCount(0);
      await expect(regenerate).toBeFocused();
    }
  } finally {
    await page.setViewportSize(originalViewport);
  }
  await expect(page.locator('li code')).toHaveCount(0);
}

async function postEnrollment(page: Page, csrf: string, action: 'start' | 'confirm', code = ''): Promise<string> {
  return page.evaluate(async ({ csrf, action, code }) => {
    const response = await fetch('/index.php?r=login/enrollment', {
      method: 'POST',
      headers: { Accept: 'application/json' },
      body: new URLSearchParams({ csrf, action, totpCode: code }),
    });
    return response.ok ? (await response.json()).status : 'DENIED';
  }, { csrf, action, code });
}

async function postLocalFactor(page: Page, csrf: string, code: string, action = 'authenticator'): Promise<string> {
  return page.evaluate(async ({ csrf, code, action }) => {
    const response = await fetch('/index.php?r=login/challenge', {
      method: 'POST',
      headers: { Accept: 'application/json' },
      body: new URLSearchParams({ csrf, action, verificationCode: code }),
    });
    if (!response.ok) return 'DENIED';
    return (await response.json()).status;
  }, { csrf, code, action });
}

test('pending local challenges enforce route and browser binding and fail closed on missing storage', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'local', 'Applies to the disposable local capability');
  const runRoot = process.env.SP_UI_RUN_ROOT;
  if (!runRoot || !baseURL) throw new Error('Missing isolated runner paths');
  await primaryLogin(page);
  const csrf = await page.locator('input[name="csrf"]').inputValue();
  const cookies = await page.context().cookies();
  const sid = cookies.find(cookie => cookie.name === 'PHPSESSID');
  const binding = cookies.find(cookie => cookie.name === '__Secure-PHPSESSID-pending-totp');
  if (!sid || !binding) throw new Error('Missing pending browser credentials');
  expect(binding.httpOnly && binding.secure && binding.sameSite === 'Strict').toBe(true);
  const deniedRoutes = ['bootstrap/getEnvironment', 'login/recovery', `account/view/${FIXTURE.ids.accounts.parent}`];
  expect(await page.evaluate(async routes => Promise.all(routes.map(async route => (
    await fetch(`/index.php?r=${route}`)
  ).status)), deniedRoutes)).toEqual([403, 403, 403]);

  const copy = await browser.newContext({ baseURL });
  try {
    // A copied session ID and its CSRF token still require the independent binding cookie.
    await copy.addCookies([sid]);
    const other = await copy.newPage();
    await other.goto('/index.php?r=login/challenge');
    expect(await postLocalFactor(other, csrf, '123456')).toBe('ERROR');
    await writeFile(join(runRoot, 'totp-remove-payload'), '', { flag: 'wx' });
    expect(await postLocalFactor(page, csrf, authenticatorCode(FIXTURE.totpSeed))).toBe('ERROR');
    expect(await postLocalFactor(page, csrf, authenticatorCode(FIXTURE.totpSeed))).toBe('ERROR');
    await page.goto('/index.php?r=login/logout');
    await expect(page.locator('#box-login')).toBeVisible();
  } finally {
    await copy.close();
  }
});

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

async function scanAuthenticatorQr(page: Page): Promise<Buffer> {
  const image = page.getByRole('img', { name: 'Authenticator setup QR code' });
  await expect(image).toBeVisible();
  const { pixels, width, height } = await image.evaluate(async (element: HTMLImageElement) => {
    await element.decode();
    const canvas = document.createElement('canvas');
    canvas.width = element.naturalWidth;
    canvas.height = element.naturalHeight;
    const context = canvas.getContext('2d');
    if (!context) throw new Error('Could not read authenticator QR image');
    context.drawImage(element, 0, 0);
    const { data, width, height } = context.getImageData(0, 0, canvas.width, canvas.height);
    return { pixels: Array.from(data), width, height };
  });
  const result = jsQR(Uint8ClampedArray.from(pixels), width, height);
  if (!result?.data.startsWith('otpauth://totp/')) {
    throw new Error('Authenticator QR does not encode a TOTP URI');
  }
  const { searchParams } = new URL(result.data);
  const seed = searchParams.get('secret');
  if (seed === null || !/^[A-Z2-7]{32}$/.test(seed)) {
    throw new Error('Authenticator QR does not encode a valid enrollment seed');
  }
  return decodeSeed(seed);
}

async function submitRecoveryForm(page: Page, button: string, fields: Record<string, string> = {}, credential?: FixtureCredential): Promise<Record<string, string>> {
  const recoverySignIn = button === 'Sign in with a recovery code';
  const form = page.locator('form').filter({ has: page.getByRole('button', { name: recoverySignIn ? 'Sign in' : button, exact: true }) });
  if (recoverySignIn) await form.locator('select[name="action"]').selectOption('recover');
  if (credential && provider !== 'browser' && await form.locator('input[name="pass"]').count()) {
    await form.locator('input[name="user"]').fill(credential.login);
    await form.locator('input[name="pass"]').fill(credential.password);
  }
  for (const [name, value] of Object.entries(fields)) {
    await form.locator(`input[name="${recoverySignIn && name === 'recoveryCode' ? 'verificationCode' : name}"]`).fill(value);
  }
  const posted = page.waitForResponse(response => response.request().method() === 'POST');
  const submitter = form.getByRole('button', { name: recoverySignIn ? 'Sign in' : button, exact: true });
  if (button === 'Regenerate recovery codes') {
    await submitter.press('Enter');
    await page.getByRole('dialog', { name: 'Regenerate recovery codes?' })
      .getByRole('button', { name: 'Regenerate codes', exact: true }).click();
  } else {
    await submitter.click();
  }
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
    baseURL, httpCredentials: { username: FIXTURE.trustedHttpLogout.login, password: FIXTURE.trustedHttpLogout.password },
  });
  try {
    const page = await context.newPage();
    await page.goto('/index.php?r=login/index');
    await page.waitForURL(/r=index$/);
    expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(true);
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

test('self-service disable clears an error, prevents duplicate submission and returns to sign-in', async ({ page }) => {
  test.skip(provider !== 'local' || process.env.SP_UI_DISABLE_CHECK !== '1', 'Uses a fresh local synthetic enrollment');
  await primaryLogin(page);
  await page.locator('input[name="verificationCode"]').fill(authenticatorCode(FIXTURE.totpSeed));
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL(/r=index$/);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  await openAuthenticatorRecovery(page);
  const form = page.locator('form[data-totp-disable]');
  const acknowledgement = form.getByRole('checkbox');
  const disable = form.getByRole('button', { name: 'Disable authenticator' });
  const recoveryRoute = (url: URL) => url.searchParams.get('r') === 'login/recovery';
  let rejectedPosts = 0;
  await page.route(recoveryRoute, route => {
    rejectedPosts++;
    const body = new URLSearchParams(route.request().postData() ?? '');
    body.set('csrf', 'invalid');
    return route.continue({ postData: body.toString() });
  }, { times: 1 });
  await acknowledgement.check();
  await disable.click();
  await expect(form.getByRole('alert')).toBeFocused();
  await expect(disable).toBeEnabled();
  expect(rejectedPosts).toBe(1);

  let posts = 0;
  let release!: () => void;
  const hold = new Promise<void>(resolve => { release = resolve; });
  await page.route(recoveryRoute, async route => {
    if (route.request().method() === 'POST') {
      posts++;
      await hold;
    }
    await route.continue();
  });
  try {
    await expect(acknowledgement).toBeChecked();
    await disable.click();
    await expect.poll(() => posts).toBe(1);
    await expect(disable).toHaveAttribute('aria-disabled', 'true');
    await expect(form.getByRole('status')).toHaveText('Disabling authenticator…');
    await expect(form.getByRole('alert')).toBeHidden();
    await disable.evaluate((button: HTMLButtonElement) => button.form!.requestSubmit(button));
    await expect(disable).toHaveAttribute('aria-disabled', 'true');
  } finally {
    release();
  }
  await page.waitForURL(/r=login\/index/);
  expect(posts).toBe(1);
  await expect(page.locator('#box-login')).toBeVisible();
  await submitPrimary(page, ADMIN_CREDENTIALS, 'index');
});

test('challenge, recovery-code sign-in, and reset re-enrollment protect Web access', async ({ page, browser, baseURL }) => {
  test.skip(process.env.SP_UI_DISABLE_CHECK === '1', 'The focused self-disable scenario consumes this enrollment');
  test.setTimeout(provider === 'local' ? 120_000 : 90_000);
  if (!baseURL) throw new Error('Missing runner-owned origin');
  await primaryLogin(page);
  await expect(page.getByRole('heading', { name: 'Two-factor verification' })).toBeVisible();
  await expectRecoveryStylesheets(page);
  await expect(page.locator('#box-login')).toBeVisible();
  await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(245, 246, 252)');
  await expect(page.locator('.sp-auth-logo')).toHaveJSProperty('complete', true);
  await expect.poll(() => page.locator('.sp-auth-logo').evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
  await expect(page.locator('input[name="user"]')).toHaveCount(provider === 'ldap' ? 1 : 0);
  await expect(page.locator('input[name="pass"]')).toHaveCount(provider === 'ldap' ? 1 : 0);
  await expect(page.getByText('Additional unlock credentials')).toHaveCount(0);
  await expect(page.locator('input[name="verificationCode"]')).toBeVisible();
  const denied = await page.evaluate(async () => {
    const response = await fetch('/index.php?r=bootstrap/getEnvironment', { redirect: 'manual' });
    return response.status;
  });
  expect(denied).toBe(403);
  const challenge = page.locator('form').filter({ has: page.locator('input[name="verificationCode"]') });
  if (provider === 'ldap') {
    await challenge.locator('input[name="user"]').fill(ADMIN_CREDENTIALS.login);
    await challenge.locator('input[name="pass"]').fill(ADMIN_CREDENTIALS.password);
  }
  await challenge.locator('input[name="verificationCode"]').fill('invalid');
  await challenge.getByRole('button').click();
  await expect(page.getByRole('alert')).toBeVisible();
  const firstFactorAttemptFinished = Date.now();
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
  if (provider === 'ldap') {
    await page.locator('form').filter({ has: page.locator('input[name="verificationCode"]') }).locator('input[name="user"]').fill(ADMIN_CREDENTIALS.login);
    await page.locator('form').filter({ has: page.locator('input[name="verificationCode"]') }).locator('input[name="pass"]').fill(ADMIN_CREDENTIALS.password);
  }
  await page.locator('input[name="verificationCode"]').fill(code);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL(/r=index$/);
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

  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  await verifyRecoveryPreferences(page);
  const accessManager = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === 'accessManager/index');
  await page.locator('#btn-5002').click();
  const accessManagerResponse = await accessManager;
  expect(accessManagerResponse.status()).toBe(200);
  expect((await accessManagerResponse.text()).includes('id="frmSearchUser"'), 'Users search renders in Access Management').toBe(true);
  await page.getByRole('tab', { name: 'Users' }).click();
  const users = page.getByRole('tabpanel', { name: 'Users' });
  const search = users.locator('#frmSearchUser input[type="text"]');
  await users.locator('#frmSearchUser .mdl-button--icon').first().click();
  await search.fill(DEMO_CREDENTIALS.login);
  await search.press('Enter');
  const row = users.locator(`#data-table-tblUsers tr[data-item-id="${FIXTURE.ids.users.demo}"]`);
  await expect(users.getByRole('columnheader', { name: '2FA', exact: true })).toBeVisible();
  const status = row.getByRole('cell', { name: 'Enabled', exact: true }).locator('[data-totp-status]');
  await expect(status).toBeVisible();
  await expect(users.locator('#data-table-tblUsers tbody tr[data-item-id]')).toHaveCount(1);
  const pager = users.locator('#frmSearchUser input[name="start"], #frmSearchUser input[name="count"]');
  const initialPage = await pager.evaluateAll(inputs => inputs.map(input => (input as HTMLInputElement).value));
  const revoke = row.getByRole('button', { name: 'Revoke recovery codes' });
  const security = row.getByRole('button', { name: `Security actions for ${DEMO_CREDENTIALS.login}` });
  const confirmation = page.getByRole('dialog');
  const cancel = confirmation.getByRole('button', { name: 'Cancel' });
  const isRecovery = (url: URL) => url.searchParams.get('r') === 'login/recovery';
  let writes = 0;
  await page.route(isRecovery, route => {
    writes++;
    return route.continue();
  });
  const reset = row.getByRole('button', { name: 'Reset authenticator' });
  const disableAuthenticator = row.getByRole('button', { name: 'Disable authenticator', exact: true });
  await security.focus();
  await page.keyboard.press('Enter');
  await expect(reset).toBeInViewport({ ratio: 0.95 });
  await page.keyboard.press('Tab');
  await expect(disableAuthenticator).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(revoke).toBeFocused();
  await page.keyboard.press('Tab');
  await expect(reset).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(reset).toBeHidden();
  await expect(security).toBeFocused();
  await security.click();
  await search.click();
  await expect(reset).toBeHidden();
  await expect(search).toBeFocused();
  await security.click();
  await reset.click();
  await expect(confirmation).toContainText('set up an authenticator at their next sign-in');
  await cancel.click();
  await expect(status).toBeVisible();
  await expect(security).toBeFocused();
  await security.focus();
  await security.press('Enter');
  await revoke.press('Enter');
  await expect(cancel).toBeFocused();
  await page.keyboard.press('Shift+Tab');
  await expect(confirmation.getByRole('button', { name: 'Revoke codes' })).toBeFocused();
  await page.keyboard.press('Escape');
  await expect(confirmation).toBeHidden();
  await expect(security).toBeFocused();
  await security.click();
  await revoke.click();
  await cancel.click();
  await expect(confirmation).toBeHidden();
  await expect(security).toBeFocused();
  expect(writes).toBe(0);
  await page.unroute(isRecovery);
  const controls = row.locator('[data-totp-controls]');
  const feedback = page.locator('#toast-container');
  const progress = users.locator('[data-totp-progress]');
  await expect(progress).toHaveAttribute('role', 'status');
  await controls.evaluate(element => (element as HTMLElement).dataset.login = 'stale-synthetic-login');
  await security.click();
  await revoke.click();
  await confirmation.getByRole('button', { name: 'Revoke codes' }).click();
  await expect(feedback.locator('[aria-live="assertive"]').getByText('Recovery verification failed', { exact: true })).toBeVisible();
  await expect(security).toBeFocused();
  await expect(search).toHaveValue(DEMO_CREDENTIALS.login);
  expect(await pager.evaluateAll(inputs => inputs.map(input => (input as HTMLInputElement).value))).toEqual(initialPage);
  await controls.evaluate((element, login) => (element as HTMLElement).dataset.login = login, DEMO_CREDENTIALS.login);
  let releaseRequest!: () => void;
  const pendingRequest = new Promise<void>(resolve => { releaseRequest = resolve; });
  await page.route(isRecovery, async route => {
    writes++;
    await pendingRequest;
    await route.continue();
  });
  try {
    await security.click();
    await revoke.click();
    await expect(confirmation).toContainText(DEMO_CREDENTIALS.login);
    await confirmation.getByRole('button', { name: 'Revoke codes' }).click();
    await expect(security).toHaveAttribute('aria-disabled', 'true');
    await expect(progress).toHaveText('Updating authenticator recovery…');
    await controls.locator('[data-totp-action="revoke-codes"]').evaluate((button: HTMLButtonElement) => button.click());
    await expect.poll(() => writes).toBe(1);
  } finally {
    releaseRequest();
  }
  await expect(feedback.locator('[aria-live="polite"]')).toContainText('Recovery codes revoked');
  await expect(progress).toBeEmpty();
  await page.unroute(isRecovery);
  expect(writes).toBe(1);
  await expect(status).toBeVisible();
  await expect(security).toBeFocused();
  await expect(search).toHaveValue(DEMO_CREDENTIALS.login);
  const isUsersSearch = (url: URL) => url.searchParams.get('r') === 'user/search';
  let releaseSearch!: () => void;
  const heldSearch = new Promise<void>(resolve => { releaseSearch = resolve; });
  let markSnapshotReady!: () => void;
  const staleSearch = new Promise<void>(resolve => { markSnapshotReady = resolve; });
  await page.route(isUsersSearch, async route => {
    const snapshot = await route.fetch();
    markSnapshotReady();
    await heldSearch;
    await route.fulfill({ response: snapshot, headers: { ...snapshot.headers(), 'x-test-users-snapshot': 'stale' } });
  }, { times: 1 });
  await search.press('Enter');
  await staleSearch;
  const freshResponse = page.waitForResponse(response => isUsersSearch(new URL(response.url()))
    && response.headers()['x-test-users-snapshot'] !== 'stale');
  const staleResponse = page.waitForResponse(response => response.headers()['x-test-users-snapshot'] === 'stale');
  try {
    await security.click();
    await row.getByRole('button', { name: 'Reset authenticator' }).click();
    await expect(confirmation).toContainText('set up an authenticator at their next sign-in');
    await confirmation.getByRole('button', { name: 'Reset authenticator' }).click();
    await expect(feedback).toContainText('Authenticator reset');
    await (await freshResponse).finished();
  } finally {
    releaseSearch();
  }
  await (await staleResponse).finished();
  await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
  await expect(row.getByText('Setup pending', { exact: true })).toBeFocused();
  await expect(search).toHaveValue(DEMO_CREDENTIALS.login);
  expect(await pager.evaluateAll(inputs => inputs.map(input => (input as HTMLInputElement).value))).toEqual(initialPage);

  await page.locator('#btn-5002').click();
  const inactive = users.locator(`#data-table-tblUsers tr[data-item-id="${FIXTURE.ids.users.restricted}"]`);
  await expect(inactive.getByRole('cell', { name: 'Disabled', exact: true })).toBeVisible();
  await inactive.locator('[data-totp-trigger]').click();
  await expect(inactive.getByRole('button', { name: 'Revoke recovery codes' })).toHaveCount(0);
  await expect(inactive.getByRole('button', { name: 'Reset authenticator' })).toBeVisible();
  const results = users.locator('#data-table-tblUsers tbody tr[data-item-id]');
  const usersForm = users.locator('#frmSearchUser');
  await usersForm.evaluate((form: HTMLFormElement) => {
    (form.elements.namedItem('count') as HTMLInputElement).value = '1';
    form.requestSubmit();
  });
  await expect(results).toHaveCount(1);
  await expect(users.locator('[data-totp-controls]:popover-open')).toHaveCount(0);
  const firstUser = await results.getAttribute('data-item-id');
  await users.locator('#btn-pager-next').click();
  await expect(results).not.toHaveAttribute('data-item-id', firstUser!);
  for (let pageIndex = 0; pageIndex < 2; pageIndex++) {
    const pagedTrigger = results.locator('[data-totp-trigger]');
    if (await pagedTrigger.count()) {
      await pagedTrigger.click();
      await expect(results.getByRole('button', { name: 'Reset authenticator' })).toBeVisible();
      await page.keyboard.press('Escape');
      await expect(pagedTrigger).toBeFocused();
      break;
    }
    if (pageIndex === 1) throw new Error('Expected a recovery-managed user on a later page');
    const previousUser = await results.getAttribute('data-item-id');
    await users.locator('#btn-pager-next').click();
    await expect(results).not.toHaveAttribute('data-item-id', previousUser!);
  }
  await openAuthenticatorRecovery(page);
  const codeHeaders = await submitRecoveryForm(page, 'Regenerate recovery codes');
  expect(codeHeaders['content-security-policy']).toContain("script-src 'none'");
  await expect(page.locator('li code')).toHaveCount(10);
  await expect(page.locator('script')).toHaveCount(0);
  const [recoveryCode, unusedPreviousCode] = await page.locator('li code').allTextContents();
  if (!recoveryCode || !unusedPreviousCode) throw new Error('Missing synthetic recovery codes');
  await page.getByRole('link', { name: 'Back to Security' }).click();
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  await expect(page.locator('li code')).toHaveCount(0);
  await expect(page.getByRole('button', { name: 'Regenerate recovery codes' })).toHaveCount(0);

  const newContext = (credential: FixtureCredential) => browser.newContext({
    baseURL,
    ...(provider === 'browser' ? { httpCredentials: { username: credential.login, password: credential.password } } : {}),
  });
  const recoveryContext = await newContext(ADMIN_CREDENTIALS);
  const replayContext = await newContext(ADMIN_CREDENTIALS);
  const enrollmentContext = await newContext(DEMO_CREDENTIALS);
  const staleContext = await newContext(ADMIN_CREDENTIALS);
  const regeneratedContext = provider === 'local' ? await newContext(ADMIN_CREDENTIALS) : null;
  try {
    let recoveryPage = await recoveryContext.newPage();
    await primaryLogin(recoveryPage);
    if (provider === 'local') {
      const competingContext = await newContext(ADMIN_CREDENTIALS);
      try {
        await competingContext.addCookies(await recoveryContext.cookies());
        const competing = await competingContext.newPage();
        await competing.goto('/index.php?r=login/challenge');
        const csrf = await recoveryPage.locator('input[name="csrf"]').inputValue();
        const results = await Promise.all([recoveryPage, competing].map(
          candidate => postLocalFactor(candidate, csrf, recoveryCode, 'recover'),
        ));
        expect(results.filter(result => result === 'OK')).toHaveLength(1);
        // Keep the winning credentials for the subsequent recovery management scenario.
        if (results[1] === 'OK') {
          await recoveryContext.clearCookies();
          await recoveryContext.addCookies(await competingContext.cookies());
        }
      } finally {
        await competingContext.close();
      }
      await recoveryPage.goto('/index.php');
      await recoveryPage.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      await recoveryPage.getByRole('button', { name: 'Open Security' }).click();
      await expect(recoveryPage.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
    } else {
      await submitRecoveryForm(recoveryPage, 'Sign in with a recovery code', { recoveryCode }, ADMIN_CREDENTIALS);
      await recoveryPage.waitForURL(/r=index$/);
      await expect(recoveryPage.getByRole('status').filter({ hasText: 'You signed in with a recovery code' })).toBeVisible();
      await recoveryPage.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      await recoveryPage.getByRole('button', { name: 'Open Security' }).click();
      await expect(recoveryPage.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
      await expect(recoveryPage.locator('#content').getByText(/signed in with a recovery code/)).toBeVisible();
    }
    expect(await recoveryPage.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(true);

    const replayPage = await replayContext.newPage();
    await primaryLogin(replayPage);
    await submitRecoveryForm(replayPage, 'Sign in with a recovery code', { recoveryCode }, ADMIN_CREDENTIALS);
    await expect(replayPage.getByRole('alert')).toBeVisible();
    expect(await replayPage.evaluate(async () => (await fetch('/index.php?r=login/recovery')).status)).toBe(403);

    await expect(recoveryPage.getByRole('button', { name: 'Regenerate recovery codes' })).toBeVisible();
    if (regeneratedContext) {
      await submitRecoveryForm(recoveryPage, 'Regenerate recovery codes');
      const newCode = await recoveryPage.evaluate(() => document.querySelector('li code')?.textContent);
      await recoveryPage.goto('/index.php');
      if (!newCode) throw new Error('Regeneration did not issue a synthetic recovery code');

      // This user already made four counted factor attempts. Let the server's
      // one-minute window expire so both codes reach verification.
      const remainingWindow = firstFactorAttemptFinished + 60_000 - Date.now();
      if (remainingWindow > 0) await new Promise(resolve => setTimeout(resolve, remainingWindow));
      const candidate = await regeneratedContext.newPage();
      await primaryLogin(candidate);
      const previousAttemptCsrf = await candidate.locator('input[name="csrf"]').inputValue();
      expect(await postLocalFactor(candidate, previousAttemptCsrf, unusedPreviousCode, 'recover'), 'Unused code from the previous set').toBe('ERROR');
      expect(await candidate.evaluate(async () => (await fetch('/index.php?r=login/recovery')).status)).toBe(403);
      await primaryLogin(candidate);
      const newAttemptCsrf = await candidate.locator('input[name="csrf"]').inputValue();
      expect(await postLocalFactor(candidate, newAttemptCsrf, newCode, 'recover'), 'Newly issued recovery code').toBe('OK');
      await candidate.goto('/index.php');
      await candidate.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      await candidate.getByRole('button', { name: 'Open Security' }).click();
      await expect(candidate.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
      recoveryPage = candidate;
    }
    const seedHeaders = await submitRecoveryForm(recoveryPage, 'Replace authenticator');
    expect(seedHeaders['content-security-policy']).toContain("script-src 'none'");
    await expect(recoveryPage.locator('script')).toHaveCount(0);
    await expect(recoveryPage.locator('main code')).toHaveCount(0);
    const replacementSeed = await scanAuthenticatorQr(recoveryPage);
    const stalePage = await staleContext.newPage();
    if (provider === 'local') await primaryLogin(stalePage);
    await submitRecoveryForm(recoveryPage, 'Confirm authenticator', { totpCode: authenticatorCode(replacementSeed) });
    await expect(recoveryPage.locator('li code')).toHaveCount(10);
    if (provider === 'local') {
      await submitRecoveryForm(stalePage, 'Sign in', { verificationCode: authenticatorCode(replacementSeed) });
      await expect(stalePage.getByRole('alert')).toBeVisible();
      expect(await stalePage.evaluate(async () => (await fetch('/index.php?r=login/recovery')).status)).toBe(403);
    }

    const enrollmentPage = await enrollmentContext.newPage();
    await submitPrimary(enrollmentPage, DEMO_CREDENTIALS, 'enrollment');
    const pendingCsrf = await enrollmentPage.locator('input[name="csrf"]').inputValue();
    {
      const cookies = await enrollmentContext.cookies();
      const pendingCookie = cookies.find(cookie => cookie.name === '__Secure-PHPSESSID-pending-totp');
      if (!pendingCookie) throw new Error('Missing pending enrollment cookie');
      const copied = await newContext(DEMO_CREDENTIALS);
      try {
        await copied.addCookies(cookies.filter(cookie => cookie.name === 'PHPSESSID'));
        const candidate = await copied.newPage();
        await candidate.goto('/index.php?r=login/enrollment');
        expect(await postEnrollment(candidate, pendingCsrf, 'start')).toBe('ERROR');
        await copied.addCookies([{ ...pendingCookie, value: '0'.repeat(64) }]);
        expect(await postEnrollment(candidate, pendingCsrf, 'start')).toBe('ERROR');
      } finally {
        await copied.close();
      }
    }
    if (provider !== 'browser') {
      const runRoot = process.env.SP_UI_RUN_ROOT;
      if (!runRoot) throw new Error('Missing isolated runner path');
      await writeFile(join(runRoot, 'totp-expire-pending-enrollment'), '', { flag: 'wx' });
      expect(await postEnrollment(enrollmentPage, pendingCsrf, 'start')).toBe('ERROR');
      await enrollmentPage.goto('/index.php?r=login/logout');
      await submitPrimary(enrollmentPage, DEMO_CREDENTIALS, 'enrollment');
    }
    await expect(enrollmentPage.locator('input[name="pass"]')).toHaveCount(0);
    if (provider === 'ldap') {
      const runRoot = process.env.SP_UI_RUN_ROOT;
      if (!runRoot) throw new Error('Missing isolated runner path');
      for (const change of ['hide', 'replace']) {
        await submitRecoveryForm(enrollmentPage, 'Set up a new authenticator');
        const unavailableSeed = await scanAuthenticatorQr(enrollmentPage);
        const csrf = await enrollmentPage.locator('input[name="csrf"]').inputValue();
        await writeFile(join(runRoot, 'totp-change-ldap-entry'), change, { flag: 'wx' });
        expect(await postEnrollment(enrollmentPage, csrf, 'confirm', authenticatorCode(unavailableSeed))).toBe('ERROR');
        expect(await enrollmentPage.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
        await enrollmentPage.goto('/index.php?r=login/logout');
        await submitPrimary(enrollmentPage, DEMO_CREDENTIALS, 'enrollment');
      }
    }
    await expect(enrollmentPage.getByText('Additional unlock credentials')).toHaveCount(0);
    expect(await enrollmentPage.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
    await submitRecoveryForm(enrollmentPage, 'Set up a new authenticator', {}, DEMO_CREDENTIALS);
    await expectRecoveryStylesheets(enrollmentPage);
    await expect(enrollmentPage.locator('script')).toHaveCount(0);
    await expect(enrollmentPage.locator('input[name="pass"]')).toHaveCount(0);
    await expect(enrollmentPage.locator('main code')).toHaveCount(0);
    const resetSeed = await scanAuthenticatorQr(enrollmentPage);
    expect(await enrollmentPage.evaluate(async () => (await fetch('/index.php?r=bootstrap/getEnvironment')).status)).toBe(403);
    const confirmationCsrf = await enrollmentPage.locator('input[name="csrf"]').inputValue();
    const confirmationCode = authenticatorCode(resetSeed);
    const pendingEnrollmentCookies = await enrollmentContext.cookies();
    {
      const copied = await newContext(DEMO_CREDENTIALS);
      try {
        await copied.addCookies(pendingEnrollmentCookies.filter(cookie => cookie.name === 'PHPSESSID'));
        const candidate = await copied.newPage();
        await candidate.goto('/index.php?r=login/enrollment');
        expect(await postEnrollment(candidate, confirmationCsrf, 'confirm', confirmationCode)).toBe('ERROR');
      } finally {
        await copied.close();
      }
    }
    await submitRecoveryForm(enrollmentPage, 'Confirm authenticator', { totpCode: confirmationCode }, DEMO_CREDENTIALS);
    await expect(enrollmentPage.locator('li code')).toHaveCount(10);
    expect(await postEnrollment(enrollmentPage, confirmationCsrf, 'confirm', confirmationCode)).toBe('DENIED');
    {
      const replay = await newContext(DEMO_CREDENTIALS);
      try {
        await replay.addCookies(pendingEnrollmentCookies);
        const candidate = await replay.newPage();
        await candidate.goto('/index.php?r=login/enrollment');
        expect(await postEnrollment(candidate, confirmationCsrf, 'confirm', confirmationCode)).toBe('DENIED');
      } finally {
        await replay.close();
      }
    }
    expect(await enrollmentPage.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(true);
    if (provider === 'local' && process.getuid?.() !== 0) {
      const [spent, unused] = await enrollmentPage.locator('li code').allTextContents();
      const faultRoot = process.env.SP_UI_RUN_ROOT;
      if (!faultRoot || !spent || !unused) throw new Error('Missing isolated recovery fixture');
      for (const attempt of ['failed-rotation', 'replay', 'unused'] as const) {
        const context = await newContext(DEMO_CREDENTIALS);
        try {
          const candidate = await context.newPage();
          await submitPrimary(candidate, DEMO_CREDENTIALS, 'challenge');
          const csrf = await candidate.locator('input[name="csrf"]').inputValue();
          if (attempt === 'failed-rotation') {
            await writeFile(join(faultRoot, 'totp-deny-session-rotation'), '', { flag: 'wx' });
          }
          expect(await postLocalFactor(candidate, csrf, attempt === 'unused' ? unused : spent, 'recover'))
            .toBe(attempt === 'unused' ? 'OK' : 'ERROR');
          const loggedIn = await candidate.evaluate(async () => {
            const response = await fetch('/index.php?r=bootstrap/getEnvironment');
            return response.ok && (await response.json()).data?.loggedin === true;
          });
          expect(loggedIn).toBe(attempt === 'unused');
        } finally {
          await context.close();
        }
      }
    }
    await enrollmentPage.goto('/index.php?r=login/enrollment');
    await expect(enrollmentPage.locator('li code')).toHaveCount(0);
  } finally {
    await regeneratedContext?.close();
    await Promise.all([recoveryContext.close(), replayContext.close(), enrollmentContext.close(), staleContext.close()]);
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
