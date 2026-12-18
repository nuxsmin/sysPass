// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { expect, test } from '../src/session';
import { writeFile } from 'node:fs/promises';
import path from 'node:path';

import { loginContract } from '../src/contracts';
import {
  APP_LOCALE,
  assertRunOwnedBaseUrl,
  BROWSER_LOCALE,
  FIXED_USER_AGENT,
} from '../src/env';
import { ActionTracker } from '../src/readiness';
import { ADMIN_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';

const LOGIN_ROUTE = 'login/index';
const logoutScreenshotDir = process.env.SP_UI_LOGOUT_SCREENSHOTS;

test.use({
  launchOptions: {
    ...(process.env.SP_UI_CHROMIUM_EXECUTABLE ? { executablePath: process.env.SP_UI_CHROMIUM_EXECUTABLE } : {}),
    args: ['--enable-automation'],
    ignoreDefaultArgs: ['--disable-back-forward-cache'],
  },
});

test('real failed logins preserve layout and allow keyboard dismissal', async ({ isolatedPage: { page } }) => {
  await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true");
  await page.locator('#user').fill('synthetic-invalid-user');
  await page.locator('#pass').fill('synthetic-invalid-password');
  const card = page.locator('#box-login');
  const initial = (await card.boundingBox())!.y;
  const submit = async () => {
    const response = page.waitForResponse((r) => new URL(r.url()).searchParams.get('r') === 'login/login');
    await page.locator('#btnLogin').click();
    expect((await (await response).json()).status).toBe('ERROR');
  };
  await submit();
  const toasts = page.locator('#toast-container .toast-error');
  await expect(toasts).toHaveCount(1);
  await expect(toasts.first()).toContainText('Wrong login');
  await expect(toasts.first()).toHaveAttribute('aria-live', 'assertive');
  expect((await card.boundingBox())!.y).toBeCloseTo(initial, 1);
  await submit();
  await expect(toasts).toHaveCount(2);
  expect((await card.boundingBox())!.y).toBeCloseTo(initial, 1);
  const close = toasts.first().locator('button');
  await close.focus();
  await expect(close).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(toasts).toHaveCount(1);
  expect((await card.boundingBox())!.y).toBeCloseTo(initial, 1);
});

test('mobile viewport resize keeps login fields reachable', async ({ browser, baseURL }) => {
  const context = await browser.newContext({ ...(baseURL !== undefined ? { baseURL } : {}), viewport: { width: 375, height: 812 }, isMobile: true, hasTouch: true, deviceScaleFactor: 2 });
  const page = await context.newPage();
  try {
    await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
    await page.locator('#user').focus();
    await expect(page.locator('#user')).toBeFocused();
    await page.setViewportSize({ width: 375, height: 500 });
    await page.locator('#pass').scrollIntoViewIfNeeded();
    await page.locator('#pass').focus();
    await expect(page.locator('#pass')).toBeFocused();
    await expect(page.locator('#pass')).toBeInViewport();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  } finally {
    await context.close();
  }
});

test('notifications do not move the login composition', async ({ isolatedPage: { page } }) => {
  await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
  for (const [width, height] of [[375, 812], [768, 812], [1440, 900], [375, 500]] as const) {
    await page.setViewportSize({ width, height });
    const card = page.locator('#box-login');
    const logo = page.locator('.sp-auth-logo:visible');
    const before = { card: await card.boundingBox(), logo: await logo.boundingBox() };
    await page.evaluate(() => {
      const toast = document.createElement('div');
      toast.id = 'toast-container';
      toast.className = 'toast-top-center';
      toast.innerHTML = '<div class="toast toast-error" role="alert">' + 'Long translated message '.repeat(30) + '</div>';
      document.body.appendChild(toast);
    });
    expect((await card.boundingBox())!.y).toBeCloseTo(before.card!.y, 1);
    expect((await logo.boundingBox())!.y).toBeCloseTo(before.logo!.y, 1);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
    await page.locator('#toast-container').evaluate((element) => element.remove());
    expect((await card.boundingBox())!.y).toBeCloseTo(before.card!.y, 1);
  }
});

test('login logo is centered and balanced at supported viewport sizes', async ({ isolatedPage: { page } }) => {
  await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
  const logo = page.locator('.sp-auth-logo:visible');
  const card = page.locator('#box-login');

  const geometry = await logo.evaluate(async (image: HTMLImageElement) => {
    const response = await fetch(image.src);
    if (!response.ok) throw new Error(`Logo request failed: ${response.status}`);
    const svg = new DOMParser().parseFromString(await response.text(), 'image/svg+xml').documentElement;
    svg.setAttribute('width', '280');
    svg.setAttribute('height', '205');
    svg.setAttribute('style', 'position:absolute;visibility:hidden');
    document.body.appendChild(svg);
    try {
      const children = Array.from(svg.children) as SVGGraphicsElement[];
      const symbolElement = children[0];
      if (!symbolElement || children.length < 2) throw new Error('Logo geometry is incomplete');
      const symbol = symbolElement.getBBox();
      const wordmark = children.slice(1).map((child) => {
        const box = child.getBBox();
        const matrix = child.transform.baseVal.consolidate()?.matrix;
        return { left: box.x + (matrix?.e ?? 0), right: box.x + box.width + (matrix?.e ?? 0), bottom: box.y + box.height };
      });
      return {
        symbolCenter: symbol.x + symbol.width / 2 + (symbolElement.transform.baseVal.consolidate()?.matrix.e ?? 0),
        wordmarkCenter: (Math.min(...wordmark.map((box) => box.left)) + Math.max(...wordmark.map((box) => box.right))) / 2,
        wordmarkBottom: Math.max(...wordmark.map((box) => box.bottom)),
      };
    } finally {
      svg.remove();
    }
  });

  const layouts = [];
  for (const [width, height, label] of [
    [1440, 900, 'desktop'],
    [768, 812, 'tablet'],
    [375, 812, 'mobile'],
    [375, 500, 'short'],
    [720, 450, 'zoom-200-reflow'],
  ] as const) {
    await page.setViewportSize({ width, height });
    const logoBox = await logo.boundingBox();
    const cardBox = await card.boundingBox();
    expect(logoBox && cardBox).toBeTruthy();

    if (process.env.SP_UI_LOGIN_CAPTURE_DIR) {
      await page.screenshot({
        path: path.join(process.env.SP_UI_LOGIN_CAPTURE_DIR, `${process.env.SP_UI_LOGIN_CAPTURE_PREFIX ?? ''}${label}.png`),
        animations: 'disabled',
      });
    }

    layouts.push({
      logoBox: logoBox!,
      cardBox: cardBox!,
      noOverflow: await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth),
    });
  }
  for (const { logoBox, cardBox, noOverflow } of layouts) {
    expect(logoBox.width).toBeCloseTo(140, 0);
    expect(logoBox.x + logoBox.width / 2).toBeCloseTo(cardBox.x + cardBox.width / 2, 0);
    const visibleGap = cardBox.y - (logoBox.y + logoBox.height * geometry.wordmarkBottom / 205);
    expect(visibleGap).toBeGreaterThanOrEqual(24);
    expect(visibleGap).toBeLessThanOrEqual(28);
    expect(logoBox.y).toBeGreaterThanOrEqual(0);
    expect(noOverflow).toBe(true);
  }
  expect(Math.abs(geometry.symbolCenter - geometry.wordmarkCenter)).toBeLessThan(1);

  const cdp = await page.context().newCDPSession(page);
  try {
    await cdp.send('Emulation.setDeviceMetricsOverride', {
      width: 720,
      height: 450,
      deviceScaleFactor: 2,
      mobile: false,
    });
    if (process.env.SP_UI_LOGIN_CAPTURE_DIR) {
      const { data } = await cdp.send('Page.captureScreenshot', { format: 'png' });
      await writeFile(
        path.join(process.env.SP_UI_LOGIN_CAPTURE_DIR, `${process.env.SP_UI_LOGIN_CAPTURE_PREFIX ?? ''}zoom-200-hidpi.png`),
        Buffer.from(data, 'base64'),
      );
    }
    expect(await page.evaluate(() => window.devicePixelRatio)).toBe(2);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await card.scrollIntoViewIfNeeded();
    await expect(page.locator('#btnLogin')).toBeInViewport();
  } finally {
    await cdp.send('Emulation.clearDeviceMetricsOverride');
    await cdp.detach();
  }
});

test('the configured fixed user agent wins over the desktop device descriptor', ({}, testInfo) => {
  expect(testInfo.project.use.userAgent).toBe(FIXED_USER_AGENT);
  expect(testInfo.project.use.viewport).toEqual({ width: 1280, height: 720 });
  expect(testInfo.project.use.isMobile).toBe(false);
});

test('login controls remain labeled and vertically aligned at supported widths', async ({ isolatedPage: { page } }) => {
  await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#btnLogin')).toHaveText(/sign in/i);
  await expect(page.locator('#user')).toHaveAttribute('autocomplete', 'username');
  await expect(page.locator('#pass')).toHaveAttribute('autocomplete', 'current-password');
  await page.locator('#user').fill('synthetic');
  await expect(page.locator('label[for="user"]')).toBeVisible();
  await page.locator('#user').focus();
  await expect.poll(() => page.locator('#user').evaluate((element) => {
    const underline = getComputedStyle(element.parentElement!, '::after');
    return [getComputedStyle(element).outlineStyle, underline.height, underline.transform];
  })).toEqual(['none', '2px', 'matrix(1, 0, 0, 1, 0, 0)']);

  for (const width of [375, 768, 1440]) {
    await page.setViewportSize({ width, height: 812 });
    const user = await page.locator('#user').boundingBox();
    const pass = await page.locator('#pass').boundingBox();
    const button = await page.locator('#btnLogin').boundingBox();
    expect(user && pass && button).toBeTruthy();
    expect(pass!.y).toBeGreaterThan(user!.y);
    expect(button!.y).toBeGreaterThan(pass!.y);
    expect(button!.width).toBeGreaterThanOrEqual(user!.width - 1);
    expect(button!.height).toBeGreaterThanOrEqual(44);
  }
});

test('sign-out redirects immediately and shows one contextual confirmation', async ({ isolatedPage: { context, page } }, testInfo) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  const protectedUrl = page.url();
  const secondTab = await context.newPage();
  const cdp = await context.newCDPSession(secondTab);
  const { arguments: chromiumArgs } = await cdp.send('Browser.getBrowserCommandLine');
  expect(chromiumArgs.includes('--disable-back-forward-cache')).toBe(false);
  await cdp.send('Page.enable');
  let notRestoredReasons: string[] = [];
  let protectedPageRestored = false;
  let protectedContentVisibleOnRestore: boolean | undefined;
  await secondTab.exposeBinding('reportRestoredSearchVisibility', (_, visible: boolean) => {
    protectedContentVisibleOnRestore = visible;
  });
  await secondTab.addInitScript(() => {
    window.addEventListener('pageshow', event => {
      if (event.persisted) {
        const visible = Boolean(document.querySelector('#frmSearch')) && getComputedStyle(document.body).display !== 'none';
        const browser = window as unknown as { reportRestoredSearchVisibility(visible: boolean): Promise<void> };
        void browser.reportRestoredSearchVisibility(visible);
      }
    });
  });
  cdp.on('Page.frameNavigated', ({ type, frame }) => {
    if (type === 'BackForwardCacheRestore' && frame.url === protectedUrl) {
      protectedPageRestored = true;
    }
  });
  cdp.on('Page.backForwardCacheNotUsed', ({ notRestoredExplanations }) => {
    notRestoredReasons = notRestoredExplanations.map(({ reason }) => reason);
  });
  await secondTab.goto(protectedUrl);
  await expect(secondTab.locator('#frmSearch')).toBeVisible();
  await secondTab.goto('/public/images/brand/syspass-stacked-primary.svg');
  await page.bringToFront();

  const previousSession = (await context.cookies()).find(cookie => cookie.name === 'PHPSESSID');
  expect(Boolean(previousSession)).toBe(true);
  const menuButton = page.getByRole('button', { name: 'User menu' });
  await menuButton.press('Enter');
  const signOut = page.locator('.mdl-menu__container.is-visible ul[for="users-menu-lower-right"] [data-onclick="main/logout"]');
  await expect(signOut).toBeVisible();
  await menuButton.press('ArrowUp');
  await expect(signOut).toBeFocused();
  const logoutResponse = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === 'login/logout');
  await page.keyboard.press('Enter');
  const response = await logoutResponse;
  expect(response.status()).toBe(302);
  expect(await response.headerValue('location')).toBe('index.php?r=login&loggedOut=1');
  const replacementIssued = (await response.headersArray()).some(({ name, value }) =>
    name.toLowerCase() === 'set-cookie'
    && value.startsWith('PHPSESSID=')
    && value.split(';', 1)[0] !== `PHPSESSID=${previousSession?.value}`
    && !/;\s*max-age=0(?:;|$)/i.test(value)
    && /;\s*httponly(?:;|$)/i.test(value)
    && /;\s*samesite=strict(?:;|$)/i.test(value));
  expect(replacementIssued).toBe(true);
  await expect(page).toHaveURL(/r=login&loggedOut=1$/);
  const notice = page.locator('#box-login').getByRole('status');
  await expect(notice).toHaveText('You have been signed out.');
  await expect(page.locator('#toast-container .toast-warning')).toHaveCount(0);
  await expect(page.locator('#user')).toBeFocused();
  await expect(page.locator('#user')).toHaveAccessibleDescription('You have been signed out.');
  if (logoutScreenshotDir) {
    await page.screenshot({ path: path.join(logoutScreenshotDir, 'signed-out.png') });
  }
  await page.keyboard.press('Tab');
  await expect(page.locator('#pass')).toBeFocused();

  for (const width of [1920, 1440, 1024, 768, 375, 320]) {
    await page.setViewportSize({ width, height: 480 });
    await expect(notice).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);
  }
  if (logoutScreenshotDir) {
    await page.screenshot({ path: path.join(logoutScreenshotDir, 'signed-out-320.png'), fullPage: true });
  }

  await page.reload();
  await expect(notice).toHaveCount(0);
  if (logoutScreenshotDir) {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.screenshot({ path: path.join(logoutScreenshotDir, 'normal.png') });
  }

  await secondTab.bringToFront();
  await secondTab.evaluate(() => history.back());
  await expect.poll(() => protectedPageRestored || notRestoredReasons.length > 0).toBe(true);
  expect(notRestoredReasons).not.toContain('BackForwardCacheDisabled');
  if (process.env.SP_UI_REQUIRE_BFCACHE_RESTORE === '1') {
    expect(protectedPageRestored, notRestoredReasons.join(', ')).toBe(true);
  }
  console.log('Protected Back navigation cache result:', protectedPageRestored ? 'restored' : notRestoredReasons.join(', '));
  await expect(secondTab.locator('#frmLogin')).toBeVisible();
  await expect(secondTab.locator('#frmSearch')).toHaveCount(0);
  if (protectedPageRestored) {
    await expect.poll(() => protectedContentVisibleOnRestore).toBe(false);
  }
  testInfo.annotations.push({
    type: 'back-forward-cache',
    description: protectedPageRestored ? 'Restored while hidden and revalidated' : notRestoredReasons.join(', '),
  });
  await cdp.detach();

  await secondTab.goto(protectedUrl);
  await expect(secondTab.locator('#frmLogin')).toBeVisible();

  await loginThroughUi(page, ADMIN_CREDENTIALS);
});

test('the mobile drawer sign-out is a keyboard-operable button', async ({ isolatedPage: { page } }) => {
  await page.setViewportSize({ width: 375, height: 812 });
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await page.locator('.mdl-layout__drawer-button').press('Enter');
  const signOut = page.locator('.mdl-layout__drawer').getByRole('button', { name: 'Sign out', exact: true });
  await expect(signOut).toBeVisible();
  await signOut.press('Enter');
  await expect(page.locator('#session-end-notice')).toHaveText('You have been signed out.');
});

test('a failed logout navigation does not show confirmation', async ({ isolatedPage: { page } }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  const logoutUrl = (url: URL) => url.searchParams.get('r') === 'login/logout';
  await page.route(logoutUrl, route => route.abort());
  const failed = page.waitForEvent('requestfailed', request => logoutUrl(new URL(request.url())));
  await page.getByRole('button', { name: 'User menu' }).click();
  await page.locator('ul[for="users-menu-lower-right"] [data-onclick="main/logout"]').click();
  await failed;
  await expect(page.locator('#session-end-notice')).toHaveCount(0);
});

test('anonymous login page loads with its current boot contract', async ({ baseURL, isolatedPage: { context, page } }) => {
  if (!baseURL) {
    throw new Error('UI smoke base URL is missing');
  }

  assertRunOwnedBaseUrl(baseURL);
  expect(await page.evaluate(() => navigator.language)).toBe(BROWSER_LOCALE);
  expect(await page.evaluate(() => navigator.userAgent)).toBe(FIXED_USER_AGENT);

  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const contract = loginContract();
  tracker.setContract(contract);
  const since = Date.now();

  try {
    await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
    await tracker.waitForReady(contract, since);

    const boot = tracker.getJson('bootstrap/getEnvironment') as
      | {
          status?: string;
          data?: {
            csrf?: unknown;
            locale?: unknown;
            loggedin?: unknown;
            pki_key?: unknown;
          };
        }
      | undefined;

    expect(boot?.status).toBe('OK');
    expect(boot?.data?.locale).toBe(APP_LOCALE);
    expect(boot?.data?.loggedin).toBe(false);
    expect(boot?.data?.csrf).toBeNull();
    expect(typeof boot?.data?.pki_key).toBe('string');
    expect((boot?.data?.pki_key as string).length).toBeGreaterThan(0);
  } finally {
    tracker.dispose();
  }
});

test('anonymous sign-in follows the system appearance without reloading', async ({
  isolatedPage: { page },
}) => {
  await page.emulateMedia({ colorScheme: 'dark' });
  await page.goto(`/index.php?r=${LOGIN_ROUTE}`);
  const body = page.locator('body.sp-app');
  const logo = page.locator('.sp-auth-logo:visible');
  await expect(body).toHaveAttribute('data-theme', 'auto');
  await expect(body).toHaveCSS('color-scheme', 'dark');
  await expect(body).toHaveCSS('--sp-background', '#131B2B');
  await expect(body).toHaveCSS('background-color', 'rgb(19, 27, 43)');
  await expect(logo).toHaveAttribute('src', /syspass-stacked-reversed\.svg\?_v=2$/);
  await expect(page.locator('meta[data-theme-color="dark"]')).toHaveAttribute('content', '#131B2B');

  await page.emulateMedia({ colorScheme: 'light' });
  await expect(body).toHaveCSS('color-scheme', 'light');
  await expect(body).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(logo).toHaveAttribute('src', /syspass-stacked-primary\.svg$/);

  await page.emulateMedia({ colorScheme: 'dark' });
  for (const route of ['userPassReset', 'userPassReset/reset']) {
    await page.goto(`/index.php?r=${route}`);
    const warning = page.locator('li.msg-warning').first();
    await expect(warning).toBeVisible();
    await expect(warning).toHaveCSS('background-color', 'rgb(51, 39, 18)');
    await expect(warning.locator('strong')).toHaveCSS('color', 'rgb(255, 210, 122)');
  }
});
