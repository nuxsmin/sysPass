// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { expect, test, type Browser, type Dialog, type Locator, type Page } from '@playwright/test';
import { mkdir, readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import jsQR from 'jsqr';
import { authenticatorCode } from '../src/authenticator-code.cjs';
import { measureContrast } from '../src/contrast';
import { captureDesktopPair, desktopViewport } from '../src/desktop-screenshot';
import { ADMIN_CREDENTIALS, DEMO_CREDENTIALS, FIXTURE, RESTRICTED_CREDENTIALS, type FixtureCredential } from '../src/fixture';

const provider = process.env.SP_UI_TOTP_PROVIDER ?? 'browser';
const recoveryNoticeScreenshots = process.env.SP_UI_RECOVERY_NOTICE_SCREENSHOTS;
const recoveryCodesScreenshots = process.env.SP_UI_RECOVERY_CODES_SCREENSHOTS;
const checkRecoveryNoticeZoom = process.env.SP_UI_RECOVERY_NOTICE_ZOOM === '1';
const shellRecoveryNotice = (page: Page) => page.locator('main > [data-totp-recovery-notice]');

async function expectCodeUnderline(code: Locator): Promise<void> {
  await expect(code).toHaveCSS('border-top-width', '0px');
  await expect(code).toHaveCSS('border-left-width', '0px');
  await expect(code).toHaveCSS('border-right-width', '0px');
  await expect(code).toHaveCSS('border-bottom-width', '1px');
  await expect(code).toHaveCSS('border-radius', '0px');
  await code.focus();
  await expect(code).toBeFocused();
  await expect(code).toHaveCSS('outline-style', 'none');
  const field = code.locator('..');
  const body = code.page().locator('body');
  const originalTheme = await body.getAttribute('data-theme');
  try {
    await expect.poll(() => field.evaluate(element => getComputedStyle(element, '::after').transform))
      .toBe('matrix(1, 0, 0, 1, 0, 0)');
    expect(await field.evaluate(element => getComputedStyle(element, '::after').height)).toBe('2px');
    for (const [mode, color] of [['light', 'rgb(57, 73, 171)'], ['dark', 'rgb(174, 187, 255)']] as const) {
      await body.evaluate((element, theme) => element.setAttribute('data-theme', theme), mode);
      await expect.poll(() => field.evaluate(element => getComputedStyle(element, '::after').backgroundColor))
        .toBe(color);
    }

    await code.page().emulateMedia({ forcedColors: 'active', reducedMotion: 'reduce' });
    const indicator = await field.evaluate(element => {
      const style = getComputedStyle(element, '::after');
      return {
        colorAdjustment: style.forcedColorAdjust,
        transform: style.transform,
        transitionSeconds: parseFloat(style.transitionDuration),
      };
    });
    expect(indicator.colorAdjustment).toBe('none');
    expect(indicator.transform).toBe('matrix(1, 0, 0, 1, 0, 0)');
    expect(indicator.transitionSeconds).toBeLessThan(0.001);
  } finally {
    await code.page().emulateMedia({ forcedColors: null, reducedMotion: null });
    await body.evaluate((element, theme) => {
      if (theme === null) element.removeAttribute('data-theme');
      else element.setAttribute('data-theme', theme);
    }, originalTheme);
    await code.blur();
  }
}

async function captureRecoveryNotice(page: Page, name: string): Promise<void> {
  if (!recoveryNoticeScreenshots) return;
  await mkdir(recoveryNoticeScreenshots, { recursive: true });
  await page.screenshot({
    path: join(recoveryNoticeScreenshots, name + '.png'),
    animations: 'disabled',
    mask: [page.locator('[data-sensitive], [data-totp-code-list]')],
  });
}

async function captureRecoveryCodes(page: Page, name: string): Promise<void> {
  if (!recoveryCodesScreenshots) return;
  await mkdir(recoveryCodesScreenshots, { recursive: true });
  await page.screenshot({
    path: join(recoveryCodesScreenshots, name + '.png'),
    animations: 'disabled',
    fullPage: true,
    mask: [page.locator('[data-sensitive]:not([data-totp-code-list], [data-totp-issued-codes]), [data-totp-code-list] code')],
    maskColor: '#526977',
  });
}

async function verifyRecoveryNotice(page: Page): Promise<void> {
  const notice = shellRecoveryNotice(page);
  const action = notice.getByRole('button', { name: 'Open Security', exact: true });
  const viewport = page.viewportSize()!;
  await expect(notice.locator('.sp-alert')).toHaveCSS('background-color', 'rgb(255, 246, 229)');
  await expect(notice.getByRole('status')).toContainText('You signed in using a recovery code.');
  await expect(action).toHaveCSS('text-transform', 'none');

  const checkLayout = async () => {
    const result = await notice.evaluate(element => {
      const bounds = element.getBoundingClientRect();
      const content = document.querySelector('#content')!.getBoundingClientRect();
      const button = element.querySelector('button')!;
      const target = button.getBoundingClientRect();
      return {
        aligned: Math.abs(bounds.left - content.left) < 1 && Math.abs(bounds.right - content.right) < 1,
        fits: bounds.left > 0 && bounds.right < innerWidth && element.scrollWidth <= element.clientWidth,
        target: target.width >= 24 && target.height >= 24 && button.scrollWidth <= button.clientWidth,
      };
    });
    expect(result).toEqual({ aligned: true, fits: true, target: true });
  };
  const checkContrast = async () => {
    const ratios = await notice.evaluate(element => {
      const canvas = document.createElement('canvas').getContext('2d')!;
      const luminance = (color: string) => {
        canvas.fillStyle = color;
        canvas.clearRect(0, 0, 1, 1);
        canvas.fillRect(0, 0, 1, 1);
        const [r, g, b] = Array.from(canvas.getImageData(0, 0, 1, 1).data).slice(0, 3).map(byte => {
          const value = byte / 255;
          return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r! + 0.7152 * g! + 0.0722 * b!;
      };
      const contrast = (foreground: string, background: string) => {
        const colors = [luminance(foreground), luminance(background)];
        return (Math.max(...colors) + 0.05) / (Math.min(...colors) + 0.05);
      };
      const alert = getComputedStyle(element.querySelector('.sp-alert')!);
      const message = getComputedStyle(element.querySelector('.sp-alert__text')!);
      const action = getComputedStyle(element.querySelector('button')!);
      return {
        text: contrast(message.color, alert.backgroundColor),
        action: contrast(action.color, action.backgroundColor),
        boundary: contrast(action.borderTopColor, alert.backgroundColor),
        focus: contrast(action.getPropertyValue('--sp-focus'), alert.backgroundColor),
      };
    });
    expect(ratios.text).toBeGreaterThanOrEqual(4.5);
    expect(ratios.action).toBeGreaterThanOrEqual(4.5);
    expect(ratios.boundary).toBeGreaterThanOrEqual(3);
    expect(ratios.focus).toBeGreaterThanOrEqual(3);
  };
  await checkContrast();
  for (const width of [1920, 1440, 1024, 768, 375, 320]) {
    await page.setViewportSize({ width, height: width <= 375 ? 360 : 900 });
    await checkLayout();
    if (width === 1440) await captureRecoveryNotice(page, '01-desktop-light');
  }
  await page.setViewportSize({ width: 320, height: 700 });
  await captureRecoveryNotice(page, '03-narrow-mobile');
  await page.setViewportSize({ width: 320, height: 360 });
  const copy = notice.locator('.sp-alert__title, .sp-alert__text, button');
  const originalCopy = await copy.allTextContents();
  const replaceCopy = (strings: string[]) => copy.evaluateAll((elements, values) => {
    elements.forEach((element, index) => { element.textContent = values[index]!; });
  }, strings);
  await replaceCopy([
    'Vous vous êtes connecté à l’aide d’un code de récupération.',
    'Remplacez votre application d’authentification ou générez de nouveaux codes de récupération dans les paramètres de sécurité.',
    'Ouvrir les paramètres de sécurité',
  ]);
  await checkLayout();
  if (checkRecoveryNoticeZoom) {
    await page.setViewportSize({ width: 1280, height: 800 });
    const settings = await page.context().newPage();
    await settings.goto('chrome://settings/appearance');
    const setZoom = (factor: number) => settings.evaluate(zoom => {
      const api = (globalThis as unknown as {
        chrome: { settingsPrivate: { setDefaultZoom(zoom: number): void } };
      }).chrome.settingsPrivate;
      api.setDefaultZoom(zoom);
    }, factor);
    try {
      for (const factor of [2, 4]) {
        await setZoom(factor);
        await page.bringToFront();
        await expect.poll(() => page.evaluate(() => innerWidth)).toBe(1280 / factor);
        await checkLayout();
      }
    } finally {
      await setZoom(1);
      await settings.close();
    }
  }
  await replaceCopy(originalCopy);

  // The checked-in dark palette is a brand reference. Apply it in the test
  // context to verify the banner's token consumption without changing the app theme.
  const tokensPath = join(import.meta.dirname, '../../../app/modules/web/themes/material-blue/tokens/tokens.json');
  const { themes: { dark } } = JSON.parse(await readFile(tokensPath, 'utf8'));
  const darkStyles = await page.addStyleTag({ content: `
    .sp-app[data-theme] {
      ${Object.entries(dark).map(([name, value]) => `--sp-${name.replaceAll('_', '-')}: ${value};`).join('\n')}
      --sp-warning-bg: color-mix(in srgb, var(--sp-warning) 12%, var(--sp-background));
    }
  ` });
  await page.setViewportSize({ width: 1440, height: 900 });
  await expect(notice.locator('.sp-alert')).toHaveCSS('color', 'rgb(245, 247, 252)');
  await expect(notice.locator('.sp-alert')).toHaveCSS('border-left-color', 'rgb(255, 210, 122)');
  await expect(action).toHaveCSS('color', 'rgb(245, 247, 252)');
  await expect(action).toHaveCSS('background-color', 'rgb(28, 41, 64)');
  await checkLayout();
  await checkContrast();
  await captureRecoveryNotice(page, '02-desktop-dark-token-preview');
  await darkStyles.evaluate(style => style.parentNode?.removeChild(style));
  await page.setViewportSize(viewport);
  await action.focus();
  await page.keyboard.press('Shift+Tab');
  await page.keyboard.press('Tab');
  await expect(action).toBeFocused();
  await expect(action).toHaveCSS('outline-style', 'solid');
  await expect(action).toHaveCSS('background-color', 'rgb(232, 234, 246)');
  await checkContrast();
  await captureRecoveryNotice(page, '04-keyboard-focus');
  await page.keyboard.press('Enter');
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await expect(notice).toBeVisible();
  await captureRecoveryNotice(page, '05-security-preferences');
  await page.getByRole('button', { name: 'sysPass home', exact: true }).click();
  await expect(page.locator('#frmSearch')).toBeVisible();
  await expect(notice).toBeVisible();
  await action.click();
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await notice.getByRole('button', { name: 'Recovery codes', exact: true }).click();
  await expect(page.getByRole('heading', { name: 'Recovery codes', exact: true })).toBeFocused();
  await page.getByRole('tab', { name: 'Preferences' }).click();
  await expect(action).toBeVisible();
  await page.getByRole('tab', { name: 'Security' }).click();
  await expect(notice.getByRole('button', { name: 'Recovery codes', exact: true })).toBeVisible();
}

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
        versioned: Boolean(url.searchParams.get('v')),
        status: request?.responseStatus ?? 0,
        totp: url.searchParams.get('f')?.split(',').includes('totp.min.css') ?? false,
      };
    })
  )), { message: 'Chromium should fetch both signed CSS bundles' }).toEqual([
    { signed: true, versioned: true, status: 200, totp: false },
    { signed: true, versioned: true, status: 200, totp: true },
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
  await expect(recoveryPanel.getByRole('heading', { name: 'Authenticator', level: 2, exact: true })).toBeVisible();
  const regenerate = recoveryPanel.getByRole('region', { name: 'Recovery codes', exact: true })
    .getByRole('button', { name: 'Regenerate recovery codes' });
  await expect(regenerate).toBeVisible();
  const disableGroup = recoveryPanel.getByRole('region', { name: 'Disable authenticator' });
  await expect(disableGroup.getByRole('heading', { name: 'Disable authenticator', level: 3 })).toBeVisible();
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

test('capture synthetic Web authenticator views @desktop-gallery', async ({ browser, baseURL }) => {
  const directory = process.env.SP_UI_DESKTOP_GALLERY_DIR;
  test.skip(!directory || provider !== 'browser', 'Requires the trusted HTTP gallery fixture');
  test.setTimeout(180_000);
  if (!baseURL || !directory || process.env.SP_UI_TOTP_AUTH !== '1') {
    throw new Error('Missing runner-owned TOTP gallery environment');
  }

  const images: string[] = [];
  const capture = async (page: Page, name: string, marker: Locator) => {
    await expect(marker).toBeVisible();
    await marker.scrollIntoViewIfNeeded();
    images.push(...await captureDesktopPair(page, directory, `totp/${name}`));
  };
  const withUser = async (
    { login, password }: Pick<FixtureCredential, 'login' | 'password'>,
    action: (page: Page) => Promise<void>,
  ) => {
    const context = await browser.newContext({
      baseURL,
      viewport: desktopViewport,
      httpCredentials: { username: login, password },
    });
    try {
      await action(await context.newPage());
    } finally {
      await context.close();
    }
  };
  const openSecurity = async (page: Page) => {
    await page.goto('/index.php?r=userSettingsManager/index&tab=security');
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    const security = page.getByRole('tabpanel', { name: 'Security' });
    await expect(security).toBeVisible();
    return security;
  };

  await test.step('Capture sign-in methods, enabled settings and administrator dialogs', async () => {
    await withUser(ADMIN_CREDENTIALS, async page => {
      await primaryLogin(page);
      const code = page.locator('input[name="verificationCode"]');
      const method = page.locator('select[name="action"]');
      await capture(page, 'challenge', code);
      await method.selectOption('recover');
      await capture(page, 'recovery-code-sign-in', code);
      await method.selectOption('authenticator');
      await submitRecoveryForm(page, 'Sign in', { verificationCode: authenticatorCode(FIXTURE.totpSeed) });
      await page.waitForURL(/r=index$/);

      const security = await openSecurity(page);
      const regenerate = security.getByRole('button', { name: 'Regenerate recovery codes' });
      await capture(page, 'security-enrolled', security.getByRole('heading', { name: 'Authenticator', exact: true }));
      await regenerate.click();
      const regeneration = page.getByRole('dialog', { name: 'Regenerate recovery codes?' });
      await capture(page, 'regenerate-codes-confirmation', regeneration);
      await regeneration.getByRole('button', { name: 'Cancel' }).click();

      await page.locator('#btn-5002').click();
      const row = page.locator(`#data-table-tblUsers tr[data-item-id="${FIXTURE.ids.users.demo}"]`);
      const menu = row.getByRole('button', { name: `Security actions for ${DEMO_CREDENTIALS.login}` });
      await menu.click();
      const reset = row.getByRole('button', { name: 'Reset authenticator' });
      await capture(page, 'administrator-security-actions', reset);
      await row.getByRole('button', { name: 'Revoke recovery codes' }).click();
      const confirmation = page.getByRole('dialog');
      await capture(page, 'administrator-revoke-confirmation', confirmation);
      await confirmation.getByRole('button', { name: 'Cancel' }).click();
      await menu.click();
      await row.getByRole('button', { name: 'Disable authenticator' }).click();
      await capture(page, 'administrator-disable-confirmation', confirmation);
      await confirmation.getByRole('button', { name: 'Cancel' }).click();
      await menu.click();
      await reset.click();
      await capture(page, 'administrator-reset-confirmation', confirmation);
      await confirmation.getByRole('button', { name: 'Reset authenticator' }).click();
      await expect(row.getByText('Setup pending', { exact: true })).toBeVisible();
    });
  });

  await test.step('Capture required authenticator setup after administrator reset', async () => {
    await withUser(DEMO_CREDENTIALS, async page => {
      await submitPrimary(page, DEMO_CREDENTIALS, 'enrollment');
      await capture(page, 'required-enrollment', page.getByRole('button', { name: 'Set up a new authenticator' }));
      await submitRecoveryForm(page, 'Set up a new authenticator');
      const qr = page.getByRole('img', { name: 'Authenticator setup QR code' });
      await capture(page, 'required-enrollment-qr', qr);
      const seed = await scanAuthenticatorQr(page);
      await submitRecoveryForm(page, 'Confirm authenticator', { totpCode: authenticatorCode(seed) });
      await capture(page, 'required-enrollment-recovery-codes', page.getByRole('heading', { name: 'Save your recovery codes' }));
    });
  });

  await test.step('Capture inline enrollment and recovery-code sign-in', async () => {
    let recoveryCode = '';
    await withUser(FIXTURE.trustedHttpLogout, async page => {
      await page.goto('/index.php?r=login/index');
      await page.waitForURL(/r=index$/);
      const security = await openSecurity(page);
      await capture(page, 'inline-enrollment', security.getByRole('heading', { name: 'Enable authenticator' }));
      await submitRecoveryForm(page, 'Enable authenticator', { enrollPassword: FIXTURE.trustedHttpLogout.password });
      const qr = security.getByRole('img', { name: 'Authenticator setup QR code' });
      await capture(page, 'inline-enrollment-qr', qr);
      const seed = await scanAuthenticatorQr(page);
      await submitRecoveryForm(page, 'Confirm authenticator', { totpCode: authenticatorCode(seed) });
      await expect(security.getByText('Your authenticator is now enabled.', { exact: true })).toBeVisible();
      await capture(page, 'inline-enrollment-recovery-codes', security.getByRole('heading', { name: 'New recovery codes' }));
      recoveryCode = (await security.locator('li code').first().textContent()) ?? '';
    });
    expect(recoveryCode.length).toBeGreaterThan(0);
    await withUser(FIXTURE.trustedHttpLogout, async page => {
      await page.goto('/index.php?r=login/index');
      await page.waitForURL(/r=login(?:%2F|\/)challenge/);
      await submitRecoveryForm(page, 'Sign in with a recovery code', { recoveryCode });
      await page.waitForURL(/r=index$/);
      await capture(page, 'recovery-notice', shellRecoveryNotice(page));
      await shellRecoveryNotice(page).getByRole('button', { name: 'Open Security' }).click();
      const security = page.getByRole('tabpanel', { name: 'Security' });
      await capture(page, 'recovery-security', security.locator('[data-totp-recovery-notice]'));
      await submitRecoveryForm(page, 'Replace authenticator');
      await capture(page, 'replacement-qr', security.getByRole('img', { name: 'Authenticator setup QR code' }));
    });
  });

  await test.step('Capture activation of a preserved authenticator', async () => {
    await withUser(FIXTURE.trustedHttpActivation, async page => {
      await page.goto('/index.php?r=login/index');
      await page.waitForURL(/r=index$/);
      const security = await openSecurity(page);
      await capture(page, 'activate-authenticator', security.getByRole('heading', { name: 'Activate authenticator' }));
      await submitRecoveryForm(page, 'Activate authenticator', {
        enrollPassword: FIXTURE.trustedHttpActivation.password,
        totpCode: authenticatorCode(FIXTURE.totpSeed),
      });
      await expect(security.getByText('Your authenticator is now active.', { exact: true })).toBeVisible();
      await capture(page, 'activate-authenticator-recovery-codes', security.getByRole('heading', { name: 'New recovery codes' }));
    });
  });

  await writeFile(join(directory, 'totp.json'), JSON.stringify({ viewport: desktopViewport, images, failed: [] }, null, 2) + '\n');
});

async function verifyInlineRegenerationFailures(page: Page): Promise<void> {
  const region = page.getByRole('region', { name: 'Recovery codes', exact: true });
  const regenerate = region.getByRole('button', { name: 'Regenerate recovery codes' });
  const confirm = page.getByRole('dialog', { name: 'Regenerate recovery codes?' })
    .getByRole('button', { name: 'Regenerate codes', exact: true });
  const verification = page.getByRole('dialog', { name: 'Verify recovery-code regeneration' });
  const password = verification.getByLabel('Current password');
  const code = verification.getByLabel('Authenticator code');
  const verify = verification.getByRole('button', { name: 'Regenerate codes', exact: true });
  const routeUrl = (url: URL) => url.searchParams.get('r') === 'login/recovery';
  const restoreSecurity = async () => {
    await page.goto('/index.php?r=userSettingsManager/index&tab=security');
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await expect(regenerate).toBeVisible();
  };

  await page.route(routeUrl, route => route.fulfill({
    json: { status: 'ERROR', description: 'Recovery verification failed', data: { retrySecurity: true } },
  }), { times: 1 });
  await regenerate.press('Enter');
  await confirm.click();
  await expect(region.getByRole('alert')).toBeFocused();
  await expect(region.getByRole('link', { name: 'Sign in again' })).toBeHidden();
  await expect(regenerate).toBeVisible();
  await expect(region.locator('li code')).toHaveCount(0);
  await restoreSecurity();

  await page.route(routeUrl, route => route.fulfill({
    json: { status: 'ERROR', data: { regenerationUnconfirmed: true } },
  }), { times: 1 });
  await regenerate.press('Enter');
  await confirm.click();
  await expect(region.getByRole('alert')).toContainText('Existing codes may no longer work');
  await expect(region.getByRole('link', { name: 'Sign in again' })).toBeHidden();
  await expect(regenerate).toBeVisible();

  const prompt = {
    status: 'ERROR', description: 'Enter your sysPass or LDAP password and a current authenticator code.',
    data: { regenerateCredentialsRequired: true, regenerateTicket: 'synthetic-ticket' },
  };
  await page.route(routeUrl, route => route.fulfill({ json: prompt }), { times: 1 });
  await regenerate.press('Enter');
  await confirm.click();
  await expect(password).toBeFocused();
  await expect(verification).toHaveAccessibleDescription(/existing recovery codes will become invalid/i);
  await expect(verify).toHaveClass(/sp-btn-primary/);
  await password.fill('discarded synthetic password');
  await code.fill('123456');
  await page.keyboard.press('Escape');
  await expect(verification).toHaveCount(0);
  await expect(regenerate).toBeFocused();

  await page.route(routeUrl, route => route.fulfill({ json: prompt }), { times: 1 });
  await regenerate.press('Enter');
  await confirm.click();
  await expect(password).toHaveValue('');
  await expect(code).toHaveValue('');
  await page.route(routeUrl, route => route.fulfill({
    json: { ...prompt, description: 'Verification failed. Try again.' },
  }), { times: 1 });
  await password.fill('incorrect synthetic password');
  await code.fill('123456');
  await verify.click();
  await expect(verification.getByRole('status')).toContainText('Verification failed');
  await expect(password).toBeFocused();
  await expect(password).toHaveValue('');
  await expect(code).toHaveValue('');

  let releaseVerification!: () => void;
  const verificationGate = new Promise<void>(resolve => { releaseVerification = resolve; });
  let verificationPosts = 0;
  await page.route(routeUrl, async route => {
    verificationPosts++;
    const fields = new URLSearchParams(route.request().postData() ?? '');
    expect(fields.get('regenerateTicket')).toBe('synthetic-ticket');
    await verificationGate;
    await route.fulfill({ json: { status: 'OK', data: { codes: ['synthetic-inline-code'] } } });
  });
  try {
    await password.fill('correct synthetic password');
    await code.fill('654321');
    await verify.click();
    await expect(verify).toBeDisabled();
    await expect(password).toHaveValue('');
    await expect(code).toHaveValue('');
    await verification.locator('form').evaluate(form => {
      form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
    });
  } finally {
    releaseVerification();
  }
  try {
    await expect(verification).toHaveCount(0);
    await expect(region.getByRole('heading', { name: 'New recovery codes' })).toBeFocused();
    expect(verificationPosts).toBe(1);
    await region.getByRole('button', { name: 'Done' }).click();
    await expect(region.locator('li code')).toHaveCount(0);
    await expect(regenerate).toBeFocused();
  } finally {
    await page.unroute(routeUrl);
  }

  let releaseResponse!: () => void;
  const responseGate = new Promise<void>(resolve => { releaseResponse = resolve; });
  let posts = 0;
  await page.route(routeUrl, async route => {
    posts++;
    await responseGate;
    await route.abort('failed');
  });
  try {
    await regenerate.press('Enter');
    await confirm.click();
    await expect(region.getByRole('status')).toContainText('Updating authenticator recovery');
    await expect(regenerate).toHaveAttribute('aria-disabled', 'true');
    await regenerate.evaluate(button => {
      const submitter = button as HTMLButtonElement;
      submitter.form?.requestSubmit(submitter);
    });
  } finally {
    releaseResponse();
  }
  try {
    await expect(region.getByRole('alert')).toContainText('Existing codes may no longer work');
    await expect(region.getByRole('alert')).toBeFocused();
    await expect(region.getByRole('link', { name: 'Sign in again' })).toBeHidden();
    await expect(regenerate).toBeVisible();
    await expect(region.locator('li code')).toHaveCount(0);
    expect(posts).toBe(1);
  } finally {
    await page.unroute(routeUrl);
  }

  await restoreSecurity();
  let releaseLateResponse!: () => void;
  const lateResponse = new Promise<void>(resolve => { releaseLateResponse = resolve; });
  await page.route(routeUrl, async route => {
    await lateResponse;
    await route.fulfill({ json: { status: 'OK', data: { codes: ['synthetic-delayed-code'] } } });
  }, { times: 1 });
  try {
    await regenerate.press('Enter');
    await confirm.click();
    await expect(region.getByRole('status')).toContainText('Updating authenticator recovery');
    await page.getByRole('tab', { name: 'Preferences' }).click();
    await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
    await expect(region.getByRole('status')).toContainText('Wait for the authenticator change');
  } finally {
    releaseLateResponse();
  }
  await expect(region.locator('li code')).toHaveCount(1);
  expect(await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', { cancelable: true })))).toBe(false);
  page.once('dialog', dialog => dialog.dismiss());
  await page.getByRole('button', { name: 'sysPass home' }).click();
  await expect(region.locator('li code')).toHaveCount(1);
  page.once('dialog', dialog => dialog.dismiss());
  await page.getByRole('tab', { name: 'Security' }).press('ArrowLeft');
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await expect(region.locator('li code')).toHaveCount(1);
  page.once('dialog', dialog => dialog.accept());
  await page.getByRole('tab', { name: 'Preferences' }).click();
  await expect(page.getByRole('tab', { name: 'Preferences' })).toHaveAttribute('aria-selected', 'true');
  expect(await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', { cancelable: true })))).toBe(true);
  await page.getByRole('tab', { name: 'Security' }).click();
  await expect(regenerate).toBeVisible();
  await expect(region.locator('li code')).toHaveCount(0);
  await restoreSecurity();

  for (const committed of [true, false]) {
    await page.route(routeUrl, route => route.fulfill({ json: prompt }), { times: 1 });
    await regenerate.press('Enter');
    await confirm.click();
    await password.fill('correct synthetic password');
    await code.fill('654321');
    let releaseAfterPageHide!: () => void;
    const afterPageHide = new Promise<void>(resolve => { releaseAfterPageHide = resolve; });
    await page.route(routeUrl, async route => {
      await afterPageHide;
      if (committed) {
        await route.fulfill({ json: { status: 'OK', data: { codes: ['synthetic-discarded-code'] } } });
      } else {
        await route.abort('failed');
      }
    }, { times: 1 });
    try {
      await verify.click();
      await expect(verify).toBeDisabled();
      await page.evaluate(() => window.dispatchEvent(new PageTransitionEvent('pagehide', { persisted: true })));
    } finally {
      releaseAfterPageHide();
    }
    await expect(verification).toHaveCount(0);
    await expect(region.getByRole('alert')).toContainText(
      committed ? 'new recovery codes were discarded' : 'Existing codes may no longer work',
    );
    await expect(regenerate).toBeVisible();
    await expect(region.locator('li code')).toHaveCount(0);
  }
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
  await expectCodeUnderline(page.locator('input[name="verificationCode"]'));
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

const historyTest = test.extend<{ historyBrowser: Browser }>({
  historyBrowser: async ({ playwright }, use) => {
    const historyBrowser = await playwright.chromium.launch({
      ...(process.env.SP_UI_CHROMIUM_EXECUTABLE ? { executablePath: process.env.SP_UI_CHROMIUM_EXECUTABLE } : {}),
      ignoreDefaultArgs: ['--disable-back-forward-cache'],
    });
    try {
      await use(historyBrowser);
    } finally {
      await historyBrowser.close();
    }
  },
});

historyTest.describe('trusted HTTP history navigation', () => {
  historyTest('trusted HTTP full-session logout stays signed out on Back', async ({ historyBrowser, baseURL }) => {
    test.skip(provider !== 'browser', 'Applies only to trusted HTTP authentication');
    if (!baseURL) throw new Error('Missing runner-owned origin');
    const context = await historyBrowser.newContext({
      baseURL, httpCredentials: { username: FIXTURE.trustedHttpLogout.login, password: FIXTURE.trustedHttpLogout.password },
    });
    try {
      const page = await context.newPage();
      await page.goto('/index.php?r=login/index');
      await page.waitForURL(/r=index$/);
      expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(true);
      const protectedUrl = page.url();
      const otherTab = await context.newPage();
      await otherTab.goto(protectedUrl);
      await expect(otherTab.locator('#frmSearch')).toBeVisible();
      await otherTab.goto('/public/images/brand/syspass-stacked-primary.svg');
      let loginRequestsAfterLogout = 0;
      page.on('request', request => {
        if (new URL(request.url()).searchParams.get('r') === 'login/login') loginRequestsAfterLogout++;
      });
      await page.goto('/index.php?r=login/logout');
      await expect(page).toHaveURL(/loggedOut=1/);
      await expect(page.locator('#session-end-notice')).toHaveText('You have been signed out.');
      await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      expect(loginRequestsAfterLogout).toBe(0);
      expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(false);

      otherTab.on('request', request => {
        if (new URL(request.url()).searchParams.get('r') === 'login/login') loginRequestsAfterLogout++;
      });
      await otherTab.evaluate(() => history.back());
      await expect(otherTab.locator('#frmLogin')).toBeVisible();
      await otherTab.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      expect(loginRequestsAfterLogout).toBe(0);
      await expect(otherTab.locator('#frmSearch')).toHaveCount(0);
      const navigationType = await otherTab.evaluate(() =>
        (performance.getEntriesByType('navigation')[0] as PerformanceNavigationTiming).type);
      expect(['back_forward', 'reload']).toContain(navigationType);
      console.log('Trusted HTTP sign-in navigation after Back:', navigationType);
      await otherTab.goto('/index.php?r=login/index');
      await otherTab.waitForURL(/r=index$/);
    } finally {
      await context.close();
    }
  });

  historyTest('Back after logout does not restore the script-free TOTP enrollment response', async ({ historyBrowser, baseURL }) => {
    test.skip(provider !== 'browser', 'Uses the unenrolled trusted HTTP fixture');
    if (!baseURL) throw new Error('Missing runner-owned origin');
    const { login, password } = FIXTURE.trustedHttpLogout;
    const context = await historyBrowser.newContext({ baseURL, httpCredentials: { username: login, password } });
    try {
      const recovery = await context.newPage();
      await recovery.goto('/index.php?r=login/index');
      await recovery.waitForURL(/r=index$/);
      await recovery.goto('/index.php?r=userSettingsManager/index&tab=security');
      const passwordField = recovery.locator('#totp-enroll-password');
      await passwordField.fill(password);
      const nativeResponse = recovery.waitForResponse(response => response.request().isNavigationRequest()
        && response.request().method() === 'POST'
        && new URL(response.url()).searchParams.get('r') === 'login/recovery');
      await passwordField.evaluate((input: HTMLInputElement) => {
        const form = input.form!;
        const action = document.createElement('input');
        action.type = 'hidden';
        action.name = 'action';
        action.value = 'enroll-start';
        form.append(action);
        HTMLFormElement.prototype.submit.call(form);
      });
      const response = await nativeResponse;
      expect(response.status()).toBe(200);
      expect(response.headers()['content-security-policy']).toBe("script-src 'none'");
      expect(response.headers()['cache-control']).toContain('no-store');
      const secret = recovery.getByRole('img', { name: 'Authenticator setup QR code' });
      await expect(secret).toBeVisible();
      await expect(recovery.locator('script')).toHaveCount(0);
      await expectCodeUnderline(recovery.locator('input[name="totpCode"]'));
      const recoveryUrl = recovery.url();
      const cdp = await context.newCDPSession(recovery);
      await cdp.send('Page.enable');
      let restored = false;
      const noCacheReasons: string[] = [];
      cdp.on('Page.frameNavigated', ({ type, frame }) => {
        if (frame.url === recoveryUrl && type === 'BackForwardCacheRestore') restored = true;
      });
      cdp.on('Page.backForwardCacheNotUsed', ({ notRestoredExplanations }) => {
        noCacheReasons.push(...notRestoredExplanations.map(({ reason }) => reason));
      });
      await recovery.goto('/public/images/brand/syspass-stacked-primary.svg');
      const logout = await context.newPage();
      await logout.goto('/index.php?r=login/logout');
      await expect(logout.locator('#session-end-notice')).toHaveText('You have been signed out.');
      await recovery.bringToFront();
      await recovery.evaluate(() => history.back());
      await expect.poll(() => restored || noCacheReasons.length > 0).toBe(true);
      expect(restored).toBe(false);
      expect(noCacheReasons).not.toContain('BackForwardCacheDisabled');
      await recovery.waitForURL(recoveryUrl);
      await expect(secret).toHaveCount(0);
      await expect(recovery.getByRole('heading', { name: 'Set up your authenticator' })).toHaveCount(0);
      const denied = await recovery.request.get(recoveryUrl, { maxRedirects: 0 });
      expect(denied.status()).toBe(403);
      console.log('Script-free TOTP Back navigation cache result:', noCacheReasons.join(', '));
      await cdp.detach();
    } finally {
      await context.close();
    }
  });
});

async function verifyIssuedRecoveryCodes(page: Page) {
  const reveal = page.locator('[data-totp-issued-codes]:visible');
  const heading = reveal.getByRole('heading', { name: 'New recovery codes' });
  const list = reveal.getByRole('list');
  const codes = list.getByRole('listitem').locator('code');
  const copy = reveal.getByRole('button', { name: 'Copy codes', exact: true });
  const done = reveal.getByRole('button', { name: 'Done' });
  await expect(heading).toBeFocused();
  await expect(codes).toHaveCount(10);
  await expect(reveal.getByText('Save these recovery codes in a secure place.', { exact: false })).toBeVisible();
  await page.context().grantPermissions(['clipboard-read', 'clipboard-write']);
  const expectedCodes = (await codes.allTextContents()).join('\n');
  const originalViewport = page.viewportSize()!;
  try {
    for (const width of [1440, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await expect(list).toHaveCSS('list-style-type', 'none');
      await expect(codes.first()).toHaveCSS('border-top-width', '0px');
      await expect(done).toHaveCSS('text-transform', 'none');
      const layout = await reveal.evaluate(element => {
        const bounds = element.getBoundingClientRect();
        const list = element.querySelector('ul')!;
        const heading = element.querySelector('[data-totp-issued-heading]')!;
        const parentHeading = element.closest('section')!.querySelector('h3')!;
        const rows = Array.from(list.querySelectorAll('code'), code => code.getBoundingClientRect());
        const buttons = Array.from(element.querySelectorAll('button'), button => button.getBoundingClientRect());
        return {
          aligned: list.getBoundingClientRect().left === bounds.left,
          smallerHeading: parseFloat(getComputedStyle(heading).fontSize) < parseFloat(getComputedStyle(parentHeading).fontSize),
          separateRows: rows.slice(1).every((row, i) => row.top >= rows[i]!.bottom),
          overflow: list.scrollWidth - list.clientWidth,
          actionsFit: buttons.every(button => button.left >= bounds.left
            && button.right <= Math.min(bounds.right, window.innerWidth)
            && button.top > list.getBoundingClientRect().bottom),
        };
      });
      expect(layout, `Recovery-code layout at ${width}px`).toEqual({
        aligned: true, smallerHeading: true, separateRows: true, overflow: 0, actionsFit: true,
      });
      if (width === 1440) {
        expect((await copy.boundingBox())!.y).toBeCloseTo((await done.boundingBox())!.y);
        await captureRecoveryCodes(page, '06-security-preferences');
      }
      await heading.focus();
      await page.keyboard.press('Tab');
      await expect(copy).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(reveal.locator('[data-totp-copy-status]')).toHaveText('Recovery codes copied.');
      const copiedExactly = await page.evaluate(async expected => (await navigator.clipboard.readText()) === expected, expectedCodes);
      expect(copiedExactly, `Clipboard matches the displayed codes at ${width}px`).toBe(true);
      if (width === 1440) await captureRecoveryCodes(page, '04-copy-feedback');
      await page.keyboard.press('Tab');
      await expect(done).toBeFocused();
    }
  } finally {
    await page.evaluate(() => navigator.clipboard.writeText(''));
    await page.setViewportSize(originalViewport);
  }
}

test('enables an authenticator inline and refreshes Security after the codes are dismissed', async ({ browser, playwright, baseURL }) => {
  test.skip(provider !== 'browser', 'Uses the unenrolled trusted HTTP fixture');
  if (!baseURL) throw new Error('Missing runner-owned origin');
  const { login, password } = FIXTURE.trustedHttpLogout;
  const contextOptions = { baseURL, httpCredentials: { username: login, password } };
  const checkZoom = process.env.SP_UI_ENROLLMENT_ZOOM === '1';
  const context = checkZoom
    ? await playwright.chromium.launchPersistentContext('', { ...contextOptions, channel: 'chromium' })
    : await browser.newContext(contextOptions);
  try {
    const page = await context.newPage();
    await page.goto('/index.php?r=login/index');
    await page.waitForURL(/r=index$/);
    await page.goto('/index.php?r=userSettingsManager/index&tab=security');
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    const originalDocument = await page.evaluateHandle(() => document);
    const security = page.getByRole('tabpanel', { name: 'Security' });
    const securityTab = page.getByRole('tab', { name: 'Security' });
    await page.getByRole('tab', { name: 'Preferences' }).click();
    const resultsPerPage = page.locator('#resultsperpage');
    await resultsPerPage.fill('17');
    await securityTab.click();
    const enable = security.getByRole('heading', { name: 'Enable authenticator' });
    const passwordField = security.getByLabel('Current password');
    const enableButton = security.getByRole('button', { name: 'Enable authenticator' });
    const setup = security.getByRole('region', { name: 'Set up your new authenticator' });
    const code = setup.getByRole('textbox', { name: 'Authenticator code' });
    const confirm = setup.getByRole('button', { name: 'Confirm authenticator' });
    const cancel = setup.getByRole('button', { name: 'Cancel' });
    const qr = security.locator('img[alt="Authenticator setup QR code"]');
    const screenshotDir = process.env.SP_UI_ENROLLMENT_SCREENSHOTS;
    const capture = async (name: string) => {
      if (screenshotDir) {
        await security.screenshot({
          path: join(screenshotDir, name + '.png'),
          mask: [qr, security.locator('[data-totp-code-list] code')],
          maskColor: '#D7DEEC',
        });
      }
    };
    await expect(enable).toBeVisible();
    await expect(passwordField).toHaveAttribute('type', 'password');
    await expect(passwordField).toHaveValue('');
    const viewport = page.viewportSize()!;
    await page.setViewportSize({ width: 320, height: 203 });
    await securityTab.focus();
    await page.keyboard.press('Tab');
    await expect(security).toBeFocused();
    for (const control of [passwordField, enableButton]) {
      await page.keyboard.press('Tab');
      await expect(control).toBeFocused();
      const clearOfFooter = await control.evaluate(element => {
        const footerTop = document.querySelector('footer')!.getBoundingClientRect().top;
        const { outlineWidth, outlineOffset } = getComputedStyle(element);
        const outlineBottom = element.getBoundingClientRect().bottom + parseFloat(outlineWidth) + parseFloat(outlineOffset);

        return outlineBottom <= footerTop;
      });
      expect(clearOfFooter).toBe(true);
    }
    await page.setViewportSize(viewport);
    await securityTab.press('Tab');
    await expect(security).toBeFocused();
    await security.press('Tab');
    await expect(passwordField).toBeFocused();
    await passwordField.press('Tab');
    await expect(enableButton).toBeFocused();
    await expect(enableButton).toBeEnabled();
    await enableButton.press('Enter');
    await expect(passwordField).toBeFocused();
    expect(await passwordField.evaluate(input => (input as HTMLInputElement).validity.valueMissing)).toBe(true);
    await submitRecoveryForm(page, 'Enable authenticator', { enrollPassword: 'wrong-synthetic-password' });
    await expect(security.getByRole('alert')).toContainText('Check your password');
    await expect(security.getByRole('alert')).toBeFocused();
    await expect(passwordField).toHaveValue('');
    await expect(qr).not.toHaveAttribute('src', /.+/);
    const qrResponse = page.waitForResponse(response =>
      new URL(response.url()).searchParams.get('r') === 'login/recovery'
      && response.request().method() === 'POST'
      && new URLSearchParams(response.request().postData() ?? '').get('action') === 'enroll-start');
    await passwordField.fill(password);
    await passwordField.press('Enter');
    const headers = (await qrResponse).headers();
    expect(headers['cache-control']).toContain('no-store');
    expect(headers['referrer-policy']).toBe('no-referrer');
    const setupHeading = setup.getByRole('heading', { level: 4 });
    await expect(setupHeading).toBeFocused();
    await expect(setup.locator('label[for="totp-setup-code"]')).toBeVisible();
    await expect(code).toHaveValue('');
    await expectCodeUnderline(code);
    await expect(code).toHaveCSS('border-bottom-color', 'rgb(82, 105, 119)');
    await expect(code).toHaveAttribute('inputmode', 'numeric');
    await expect(code).toHaveAttribute('autocomplete', 'one-time-code');
    await expect(confirm).toBeEnabled();
    await page.setViewportSize({ width: 1440, height: 900 });
    await capture('01-empty');
    for (const width of [1440, 1024, 768, 375, 320]) {
      await page.setViewportSize({ width, height: 680 });
      const bounds = await setup.boundingBox();
      const image = await qr.boundingBox();
      if (!bounds || !image) throw new Error('Enrollment setup or QR is missing');
      expect(image.width).toBe(image.height);
      expect(image.width).toBeLessThanOrEqual(216);
      expect(image.x).toBeCloseTo(bounds.x);
      for (const control of [code, confirm, cancel]) {
        const box = await control.boundingBox();
        if (!box) throw new Error('Enrollment control is missing');
        expect(box.x + box.width).toBeLessThanOrEqual(Math.min(width, bounds.x + bounds.width) + 1);
        expect(box.height).toBeGreaterThanOrEqual(24);
      }
    }
    await capture('06-narrow');
    if (checkZoom) {
      await page.setViewportSize({ width: 1280, height: 800 });
      const settings = await context.newPage();
      await settings.goto('chrome://settings/appearance');
      const setZoom = (factor: number) => settings.evaluate(zoom => {
        const api = (globalThis as unknown as {
          chrome: { settingsPrivate: { setDefaultZoom(zoom: number): void } };
        }).chrome.settingsPrivate;
        api.setDefaultZoom(zoom);
      }, factor);
      const basePixelRatio = await page.evaluate(() => devicePixelRatio);
      const copy = page.locator('[data-totp-setup]').locator('h4, p:not([data-sensitive]), label, button');
      const originalCopy = await copy.allTextContents();
      const translated = [
        'Configurez votre nouvelle application d’authentification',
        'Scannez ce code QR avec votre application d’authentification, puis saisissez le code de vérification à six chiffres affiché dans cette application.',
        'Code de l’authentificateur',
        'Confirmer l’application d’authentification',
        'Annuler la configuration de l’authentificateur',
      ];
      try {
        await copy.evaluateAll((elements, strings) => {
          elements.forEach((element, index) => { element.textContent = strings[index]!; });
        }, translated);
        for (const factor of [2, 4]) {
          await setZoom(factor);
          await page.bringToFront();
          await expect.poll(() => page.evaluate(() => devicePixelRatio)).toBeCloseTo(basePixelRatio * factor);
          expect(await page.evaluate(() => innerWidth)).toBe(1280 / factor);
          const heading = page.locator('#totp-setup-heading');
          await heading.focus();
          for (const selector of ['#totp-setup-code', '[data-totp-setup] button[type="submit"]', '[data-totp-setup-cancel]']) {
            const control = page.locator(selector);
            await page.keyboard.press('Tab');
            await expect(control).toBeFocused();
            if (selector === '#totp-setup-code') {
              await expect.poll(() => control.locator('..').evaluate(element => getComputedStyle(element, '::after').transform))
                .toBe('matrix(1, 0, 0, 1, 0, 0)');
            }
            const layout = await control.evaluate(element => {
              const rect = element.getBoundingClientRect();
              const header = document.querySelector('.mdl-layout__header')!.getBoundingClientRect();
              const footer = document.querySelector('footer')!.getBoundingClientRect();
              const style = getComputedStyle(element);
              const outline = style.outlineStyle === 'none' ? 0 : parseFloat(style.outlineWidth) + parseFloat(style.outlineOffset);
              const indicator = getComputedStyle(element.parentElement!, '::after');
              const focus = element.id === 'totp-setup-code'
                ? indicator.height === '2px' && indicator.transform !== 'matrix(0, 0, 0, 1, 0, 0)'
                : style.outlineStyle !== 'none' && parseFloat(style.outlineWidth) > 0;
              return {
                horizontal: rect.left >= 0 && rect.right <= innerWidth && element.scrollWidth <= element.clientWidth,
                vertical: rect.top - outline >= header.bottom && rect.bottom + outline <= Math.min(innerHeight, footer.top),
                focus,
              };
            });
            expect(layout, `Control layout at ${factor * 100}% zoom`).toEqual({ horizontal: true, vertical: true, focus: true });
          }
          const image = await page.locator('[data-totp-setup] img').boundingBox();
          expect(image?.width).toBe(216);
          expect(image?.height).toBe(216);
          expect(image!.x + image!.width).toBeLessThanOrEqual(1280 / factor);
          if (screenshotDir) {
            await page.screenshot({
              path: join(screenshotDir, `zoom-${factor * 100}-fr.png`),
              mask: [qr],
              maskColor: '#D7DEEC',
            });
          }
        }
      } finally {
        await setZoom(1);
        await settings.close();
        await copy.evaluateAll((elements, strings) => {
          elements.forEach((element, index) => { element.textContent = strings[index]!; });
        }, originalCopy);
      }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await setupHeading.press('Tab');
    await expect(code).toBeFocused();
    await capture('02-focused');
    await code.press('Tab');
    await expect(confirm).toBeFocused();
    await confirm.press('Enter');
    await expect(code).toBeFocused();
    expect(await code.evaluate((input: HTMLInputElement) => input.validity.valueMissing)).toBe(true);
    await code.pressSequentially('012');
    await code.press('Enter');
    expect(await code.evaluate((input: HTMLInputElement) => input.validity.patternMismatch)).toBe(true);
    await code.fill('');
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    try {
      await page.evaluate(() => navigator.clipboard.writeText('012345'));
      await code.press('Control+v');
      await expect(code).toHaveValue('012345');
    } finally {
      await page.evaluate(() => navigator.clipboard.writeText(''));
    }
    expect(await code.evaluate((input: HTMLInputElement) => input.validity.valid)).toBe(true);
    await capture('03-populated');
    await expect(passwordField).toHaveValue('');
    await code.press('Tab');
    await confirm.press('Tab');
    await expect(cancel).toBeFocused();
    await expect(cancel).toHaveCSS('text-transform', 'none');
    await cancel.press('Enter');
    await expect(passwordField).toBeFocused();
    await expect(qr).not.toHaveAttribute('src', /.+/);

    await submitRecoveryForm(page, 'Enable authenticator', { enrollPassword: password });
    const seed = await scanAuthenticatorQr(page);
    await submitRecoveryForm(page, 'Confirm authenticator', {
      totpCode: authenticatorCode(seed) === '000000' ? '000001' : '000000',
    });
    await expect(security.getByRole('alert')).toBeFocused();
    await expect(code).toHaveValue('');
    await expect(qr).toBeVisible();
    await capture('04-rejected-code');
    let releaseReadback!: () => void;
    const holdReadback = new Promise<void>(resolve => { releaseReadback = resolve; });
    await page.route(url => url.searchParams.get('r') === 'userSettingsManager/index'
      && url.searchParams.get('isAjax') === '1', async route => {
      await holdReadback;
      await route.continue();
    }, { times: 1 });
    const confirmed = page.waitForResponse(response => response.request().method() === 'POST'
      && new URL(response.url()).searchParams.get('r') === 'login/recovery');
    const confirmation = security.getByText('Your authenticator is now enabled.', { exact: true });
    try {
      await code.fill(authenticatorCode(seed));
      await code.press('Enter');
      expect((await confirmed).headers()['cache-control']).toContain('no-store');
      await expect(security.getByRole('heading', { name: 'New recovery codes', level: 3 })).toBeVisible();
      await expect(enable).toBeHidden();
      await expect(confirmation).toBeHidden();
    } finally {
      releaseReadback();
    }
    await expect(confirmation).toBeVisible();
    await capture('07-recovery-codes');
    await verifyIssuedRecoveryCodes(page);
    await expect(qr).not.toHaveAttribute('src', /.+/);
    await page.route(url => url.searchParams.get('r') === 'userSettingsManager/index'
      && url.searchParams.get('isAjax') === '1', route => route.abort('failed'), { times: 1 });
    await page.setViewportSize({ width: 320, height: 900 });
    await expect(security.getByRole('button', { name: 'Done' })).toBeFocused();
    await security.getByRole('button', { name: 'Done' }).press('Enter');
    await expect(security.locator('li code')).toHaveCount(0);
    await expect(security.getByRole('status')).toContainText('Security could not be refreshed');
    const refresh = security.getByRole('button', { name: 'Refresh Security' });
    await expect(refresh).toBeFocused();
    await refresh.press('Enter');
    await page.setViewportSize(viewport);
    await expect(security.getByRole('heading', { name: 'Recovery codes', exact: true })).toBeVisible();
    await expect(security.locator('[data-totp-security-heading]')).toBeFocused();
    await expect(enable).toHaveCount(0);
    await expect(security.locator('li code')).toHaveCount(0);
    await expect(securityTab).toHaveAttribute('aria-selected', 'true');
    await expect(resultsPerPage).toHaveValue('17');
    expect(await originalDocument.evaluate(doc => doc === document)).toBe(true);
    await originalDocument.dispose();
    await page.reload();
    await expect(security.getByRole('heading', { name: 'Recovery codes', exact: true })).toBeVisible();
    await expect(security.locator('li code')).toHaveCount(0);

    const fresh = await browser.newContext({ baseURL, httpCredentials: { username: login, password } });
    try {
      const signIn = await fresh.newPage();
      await signIn.goto('/index.php?r=login/index');
      await expect(signIn.getByRole('heading', { name: 'Two-factor verification' })).toBeVisible();
    } finally {
      await fresh.close();
    }
  } finally {
    await context.close();
  }
});

test('activates a preserved authenticator inline and issues recovery codes once', async ({ browser, baseURL }) => {
  test.skip(provider !== 'browser', 'Uses the inactive trusted HTTP fixture');
  if (!baseURL) throw new Error('Missing runner-owned origin');
  const { login, password } = FIXTURE.trustedHttpActivation;
  const httpCredentials = { username: login, password };
  const context = await browser.newContext({ baseURL, httpCredentials });
  try {
    const page = await context.newPage();
    await page.goto('/index.php?r=login/index');
    await page.waitForURL(/r=index$/);
    await page.goto('/index.php?r=userSettingsManager/index&tab=security');
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    const originalDocument = await page.evaluateHandle(() => document);
    const security = page.getByRole('tabpanel', { name: 'Security' });
    const securityTab = page.getByRole('tab', { name: 'Security' });
    await page.getByRole('tab', { name: 'Preferences' }).click();
    const resultsPerPage = page.locator('#resultsperpage');
    await resultsPerPage.fill('17');
    await securityTab.click();
    const activation = security.getByRole('region', { name: 'Activate authenticator' });
    const passwordField = activation.locator('input[name="enrollPassword"]');
    const code = activation.getByRole('textbox', { name: 'Authenticator code' });
    const qr = security.locator('img[alt="Authenticator setup QR code"]');
    await expect(activation).toBeVisible();
    await expect(security.getByRole('button', { name: 'Enable authenticator' })).toHaveCount(0);
    await expect(qr).toHaveCount(0);

    await submitRecoveryForm(page, 'Activate authenticator', {
      enrollPassword: 'wrong-synthetic-password', totpCode: authenticatorCode(FIXTURE.totpSeed),
    });
    await expect(activation.getByRole('alert')).toContainText('Check your password');
    await expect(activation.getByRole('alert')).toBeFocused();
    await expect(passwordField).toHaveValue('');
    await expect(code).toHaveValue('');
    await expect(activation.locator('li code')).toHaveCount(0);

    await submitRecoveryForm(page, 'Activate authenticator', {
      enrollPassword: password, totpCode: authenticatorCode(FIXTURE.totpSeed) === '000000' ? '000001' : '000000',
    });
    await expect(activation.getByRole('alert')).toBeFocused();
    await expect(passwordField).toHaveValue('');
    await expect(code).toHaveValue('');
    await expect(activation.locator('li code')).toHaveCount(0);

    const activated = page.waitForResponse(response =>
      new URL(response.url()).searchParams.get('r') === 'login/recovery'
      && response.request().method() === 'POST'
      && new URLSearchParams(response.request().postData() ?? '').get('action') === 'activate');
    await passwordField.fill(password);
    await code.fill(authenticatorCode(FIXTURE.totpSeed));
    await code.press('Enter');
    const response = await activated;
    expect(response.headers()['cache-control']).toContain('no-store');
    expect(response.headers()['referrer-policy']).toBe('no-referrer');
    await expect(security.getByRole('heading', { name: 'New recovery codes', level: 3 })).toBeFocused();
    await expect(security.getByText('is stored in an inactive state', { exact: false })).toBeHidden();
    await expect(security.getByRole('heading', { name: 'Activate authenticator' })).toBeHidden();
    await expect(security.getByText('Your authenticator is now active.', { exact: true })).toBeVisible();
    const reveal = security.getByRole('region', { name: 'New recovery codes' });
    const codes = reveal.locator('li code');
    await expect(codes).toHaveCount(10);
    const recoveryCode = await codes.first().textContent();
    if (!recoveryCode) throw new Error('Missing synthetic recovery code after activation');
    await expect(qr).toHaveCount(0);

    await page.setViewportSize({ width: 320, height: 900 });
    await reveal.getByRole('button', { name: 'Done' }).press('Enter');
    await expect(security.getByRole('heading', { name: 'Recovery codes', exact: true })).toBeVisible();
    await expect(security.locator('[data-totp-security-heading]')).toBeFocused();
    await expect(activation).toHaveCount(0);
    await expect(securityTab).toHaveAttribute('aria-selected', 'true');
    await expect(resultsPerPage).toHaveValue('17');
    await expect(security.locator('li code')).toHaveCount(0);
    expect(await originalDocument.evaluate(doc => doc === document)).toBe(true);
    await originalDocument.dispose();
    await page.reload();
    await expect(security.getByRole('heading', { name: 'Recovery codes', exact: true })).toBeVisible();
    await expect(security.locator('li code')).toHaveCount(0);

    const fresh = await browser.newContext({ baseURL, httpCredentials });
    try {
      const signIn = await fresh.newPage();
      await signIn.goto('/index.php?r=login/index');
      await expect(signIn.getByRole('heading', { name: 'Two-factor verification' })).toBeVisible();
      await submitRecoveryForm(signIn, 'Sign in with a recovery code', { recoveryCode });
      await signIn.waitForURL(/r=index$/);
    } finally {
      await fresh.close();
    }
  } finally {
    await context.close();
  }
});

async function verifyInlineDisablePrompt(
  page: Page, action: string, confirm: () => Promise<void>, targetLogin?: string, origin?: Locator,
): Promise<void> {
  const isRecovery = (url: URL) => url.searchParams.get('r') === 'login/recovery';
  const dialog = page.locator('[data-totp-disable-dialog]');
  const password = dialog.getByLabel('Current password');
  const code = dialog.getByLabel('Authenticator code');
  const cancel = dialog.getByRole('button', { name: 'Cancel' });
  const submit = dialog.getByRole('button', { name: 'Disable authenticator' });
  let credentialPosts = 0;
  await page.route(isRecovery, async route => {
    const body = new URLSearchParams(route.request().postData() ?? '');
    expect(body.get('action')).toBe(action);
    expect(body.get('confirmDisable')).toBe('yes');
    expect(body.get('verifiedLogin')).toBe(targetLogin ?? null);
    const verifying = body.has('disableTicket');
    if (verifying) {
      credentialPosts++;
      expect(body.get('disablePassword') === 'synthetic wrong password').toBe(true);
      expect(body.get('totpCode') === '012345').toBe(true);
      expect(new URL(route.request().url()).searchParams.has('disablePassword')).toBe(false);
    }
    await route.fulfill({ json: {
      status: 'ERROR',
      description: verifying ? 'Verification failed. Enter a new code.' : 'Enter a password and a current authenticator code.',
      data: { disableCredentialsRequired: true, disableTicket: 'synthetic-ticket' },
    } });
  });
  try {
    await confirm();
    await expect(password).toBeFocused();
    await page.keyboard.press('Shift+Tab');
    await expect(submit).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(password).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(code).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(cancel).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(submit).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(password).toBeFocused();
    await expect(submit).toHaveClass(/sp-btn-destructive/);
    if (targetLogin) {
      await expect(dialog).toContainText(targetLogin);
    } else {
      await expect(dialog).toHaveAccessibleDescription(/invalidates your recovery codes, and signs you out of all Web sessions/i);
    }
    await password.fill('synthetic wrong password');
    await code.fill('012345');
    await submit.click();
    await expect(dialog.getByRole('status')).toContainText('Verification failed');
    await expect(password).toHaveValue('');
    await expect(code).toHaveValue('');
    await password.fill('synthetic cancelled password');
    await code.fill('654321');
    await cancel.click();
    await expect(dialog).toHaveCount(0);
    expect(credentialPosts).toBe(1);
    await confirm();
    await expect(password).toHaveValue('');
    await expect(code).toHaveValue('');
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    expect(credentialPosts).toBe(1);
    if (origin) {
      await confirm();
      await password.fill('synthetic discarded draft');
      const closed = await origin.evaluate(async button => {
        const parent = button.parentNode!;
        const sibling = button.nextSibling;
        button.remove();
        try {
          await new Promise(resolve => requestAnimationFrame(resolve));
          return document.querySelector('[data-totp-disable-dialog]') === null;
        } finally {
          parent.insertBefore(button, sibling);
        }
      });
      expect(closed).toBe(true);
      expect(credentialPosts).toBe(1);
    }
  } finally {
    await page.unroute(isRecovery);
  }
}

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
  await acknowledgement.check();
  await verifyInlineDisablePrompt(page, 'disable', () => disable.click(), undefined, disable);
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

  const recoveryCodes = page.getByRole('region', { name: 'Recovery codes', exact: true });
  await page.route(recoveryRoute, route => route.fulfill({
    headers: { 'cache-control': 'no-store' },
    json: { status: 'OK', data: { codes: ['synthetic-unsaved-recovery-code'] } },
  }), { times: 1 });
  await submitRecoveryForm(page, 'Regenerate recovery codes');
  await expect(recoveryCodes.locator('li code')).toHaveCount(1);
  await expect(acknowledgement).not.toBeChecked();
  await acknowledgement.check();
  expect(await page.evaluate(() => window.dispatchEvent(new Event('beforeunload', { cancelable: true })))).toBe(false);
  let unloadPrompts = 0;
  const dismissUnload = async (dialog: Dialog) => {
    if (dialog.type() === 'beforeunload') unloadPrompts++;
    await dialog.dismiss();
  };
  page.on('dialog', dismissUnload);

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
  page.off('dialog', dismissUnload);
  expect(unloadPrompts).toBe(0);
  expect(posts).toBe(1);
  await expect(page.locator('#box-login')).toBeVisible();
  await submitPrimary(page, ADMIN_CREDENTIALS, 'index');
});

async function submitInlineDisable(page: Page, prompt: Locator, origin?: Locator) {
  const isRecovery = (url: URL) => url.searchParams.get('r') === 'login/recovery';
  if (origin) {
    await page.route(isRecovery, async route => {
      try {
        await origin.evaluate(element => element.remove());
        await expect(prompt).toHaveCount(0);
      } finally {
        await route.continue();
      }
    }, { times: 1 });
  }
  const verification = page.waitForResponse(response => {
    const request = response.request();
    return isRecovery(new URL(response.url()))
      && request.method() === 'POST'
      && new URLSearchParams(request.postData() ?? '').has('disableTicket');
  });
  await prompt.getByRole('button', { name: 'Disable authenticator', exact: true }).click();
  return verification;
}

async function verifySelfInlineDisableAfterProofLoss(page: Page, browser: Browser, baseURL: string | undefined, invalidateProof: boolean): Promise<void> {
  if (!baseURL) throw new Error('Missing runner-owned origin');
  test.setTimeout(invalidateProof ? 120_000 : 420_000);
  const recoveryOptions = (sessionPage: Page) => sessionPage.evaluate(async () => {
    const response = await fetch('/index.php?r=login/recovery', { cache: 'no-store' });
    const result = await response.json();
    return { status: result.status, actions: result.data?.actions ?? [] };
  });
  const signIn = async (sessionPage: Page, code: string) => {
    await primaryLogin(sessionPage);
    await sessionPage.locator('input[name="verificationCode"]').fill(code);
    await sessionPage.getByRole('button', { name: 'Sign in', exact: true }).click();
    await sessionPage.waitForURL(/r=index$/);
  };
  const otherContext = await browser.newContext({ baseURL });
  try {
    const firstCode = authenticatorCode(FIXTURE.totpSeed);
    await signIn(page, firstCode);
    expect(await recoveryOptions(page)).toMatchObject({ status: 'OK', actions: expect.arrayContaining(['disable']) });
    await expect.poll(() => authenticatorCode(FIXTURE.totpSeed) !== firstCode, { timeout: 35_000 }).toBe(true);
    const second = await otherContext.newPage();
    const secondCode = authenticatorCode(FIXTURE.totpSeed);
    await signIn(second, secondCode);
    expect(await recoveryOptions(second)).toMatchObject({ status: 'OK', actions: expect.arrayContaining(['disable']) });

    if (invalidateProof) {
      await second.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      await openAuthenticatorRecovery(second);
      await submitRecoveryForm(second, 'Regenerate recovery codes');
      await expect(second.locator('li code')).toHaveCount(10);
      // The first session still presents fresh proof, but its recovery revision is stale.
      expect(await recoveryOptions(page)).toMatchObject({ status: 'OK', actions: expect.arrayContaining(['disable']) });
    } else {
      await expect.poll(async () => {
        const current = await recoveryOptions(page);
        const other = await recoveryOptions(second);
        return current.status === 'OK' && other.status === 'OK' && !current.actions.includes('disable');
      }, { timeout: 330_000, intervals: [15_000] }).toBe(true);
    }

    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await page.locator('#users-menu-lower-right').click();
    await page.locator('#btnPrefs').click();
    await page.getByRole('tab', { name: 'Security', exact: true }).click();
    const form = page.locator('form[data-totp-disable]');
    await form.getByRole('checkbox').check();
    await form.getByRole('button', { name: 'Disable authenticator' }).click();
    const prompt = page.locator('[data-totp-disable-dialog]');
    await expect(prompt).toBeVisible();
    if (invalidateProof) {
      expect((await recoveryOptions(page)).actions).not.toContain('disable');
      await expect.poll(() => authenticatorCode(FIXTURE.totpSeed) !== secondCode, { timeout: 35_000 }).toBe(true);
    }
    await prompt.getByLabel('Current password').fill(ADMIN_CREDENTIALS.password);
    await prompt.getByLabel('Authenticator code').fill(authenticatorCode(FIXTURE.totpSeed));
    const response = await submitInlineDisable(page, prompt, form.locator('button[type="submit"]'));
    expect(response.status()).toBe(200);
    await page.waitForURL(/r=login\/index/);
    await expect(page.locator('#box-login')).toBeVisible();

    const protectedRoute = `account/view/${FIXTURE.ids.accounts.parent}`;
    const secondResponse = second.waitForResponse(response => new URL(response.url()).searchParams.get('r') === protectedRoute);
    await second.goto(`/index.php?r=${protectedRoute}`);
    expect((await secondResponse).status()).toBe(403);
    expect(await second.evaluate(async () =>
      (await (await fetch('/index.php?r=bootstrap/getEnvironment', { cache: 'no-store' })).json()).data.loggedin,
    )).toBe(false);
  } finally {
    await otherContext.close();
  }
}

test('self-service inline disable with expired proof redirects to sign-in and invalidates a second Web session', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'local' || process.env.SP_UI_SELF_INLINE_DISABLE_CHECK !== '1', 'Uses fresh synthetic local sessions and waits for proof to expire');
  await verifySelfInlineDisableAfterProofLoss(page, browser, baseURL, false);
});

test('invalidated actor proof opens inline reauthentication for the confirmed disable', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'local' || process.env.SP_UI_INVALIDATED_PROOF_CHECK !== '1', 'Uses two fresh local sessions to invalidate the first proof');
  await verifySelfInlineDisableAfterProofLoss(page, browser, baseURL, true);
});

async function verifyAdministratorInlineDisable(page: Page, browser: Browser, baseURL: string | undefined, renameTarget: boolean): Promise<void> {
  if (!baseURL) throw new Error('Missing runner-owned origin');
  test.setTimeout(100_000);
  const isLoggedIn = (sessionPage: Page) => sessionPage.evaluate(async () => {
    const response = await fetch('/index.php?r=bootstrap/getEnvironment', { cache: 'no-store' });
    return (await response.json()).data.loggedin;
  });
  const signIn = async (sessionPage: Page, credentials: FixtureCredential, code: string) => {
    await submitPrimary(sessionPage, credentials, 'challenge');
    await sessionPage.locator('input[name="verificationCode"]').fill(code);
    await sessionPage.getByRole('button', { name: 'Sign in', exact: true }).click();
    await sessionPage.waitForURL(/r=index$/);
    await expect.poll(() => isLoggedIn(sessionPage)).toBe(true);
  };
  const targetContext = await browser.newContext({
    baseURL,
    httpCredentials: { username: DEMO_CREDENTIALS.login, password: DEMO_CREDENTIALS.password },
  });
  try {
    const target = await targetContext.newPage();
    await signIn(target, DEMO_CREDENTIALS, authenticatorCode(FIXTURE.totpSeed));
    const signInCode = authenticatorCode(FIXTURE.totpSeed);
    await signIn(page, ADMIN_CREDENTIALS, signInCode);
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await page.locator('#btn-5002').click();
    await page.getByRole('tab', { name: 'Users' }).click();
    const users = page.getByRole('tabpanel', { name: 'Users' });
    const row = users.locator(`tr[data-item-id="${FIXTURE.ids.users.demo}"]`);
    await expect(row.getByRole('cell', { name: 'Enabled', exact: true })).toBeVisible();
    await row.getByRole('button', { name: `Security actions for ${DEMO_CREDENTIALS.login}` }).click();
    await row.getByRole('button', { name: 'Disable authenticator', exact: true }).click();
    await page.getByRole('dialog').getByRole('button', { name: 'Disable authenticator', exact: true }).click();

    const prompt = page.locator('[data-totp-disable-dialog]');
    await expect(prompt).toContainText(DEMO_CREDENTIALS.login);
    if (renameTarget) {
      const editor = await page.context().newPage();
      try {
        await editor.goto('/index.php?r=index');
        await editor.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
        await editor.locator('#btn-5002').click();
        await editor.getByRole('tab', { name: 'Users' }).click();
        const editorRow = editor.getByRole('tabpanel', { name: 'Users' })
          .locator(`tr[data-item-id="${FIXTURE.ids.users.demo}"]`);
        await editorRow.locator('[data-action-route="user/edit"]').click();
        const userForm = editor.locator('#frmUsers');
        const login = userForm.locator('input[name="login"]');
        await expect(login).toHaveValue(DEMO_CREDENTIALS.login);
        await login.fill(`${DEMO_CREDENTIALS.login}-renamed`);
        const email = userForm.locator('input[name="email"]');
        if (!(await email.inputValue())) {
          await email.fill('synthetic-target@example.test');
        }
        const saved = editor.waitForResponse(response => response.request().method() === 'POST'
          && new URL(response.url()).searchParams.get('r') === `user/saveEdit/${FIXTURE.ids.users.demo}`);
        await editor.locator('button[type="submit"][form="frmUsers"]').click();
        const savedUser = await (await saved).json();
        expect(savedUser.status, savedUser.description).toBe('OK');
      } finally {
        await editor.close();
      }
      await expect(prompt).toContainText(DEMO_CREDENTIALS.login);
    }
    await expect.poll(() => authenticatorCode(FIXTURE.totpSeed) !== signInCode, { timeout: 35_000 }).toBe(true);
    await prompt.getByLabel('Current password').fill(ADMIN_CREDENTIALS.password);
    await prompt.getByLabel('Authenticator code').fill(authenticatorCode(FIXTURE.totpSeed));
    const response = await submitInlineDisable(page, prompt, renameTarget ? undefined : row.locator('[data-totp-trigger]'));
    const result = await response.json();
    if (renameTarget) {
      expect(new URLSearchParams(response.request().postData() ?? '').get('verifiedLogin')).toBe(DEMO_CREDENTIALS.login);
      expect(result).toMatchObject({ status: 'ERROR', description: expect.stringContaining('The authenticator could not be disabled') });
      await expect(prompt).toHaveCount(0);
      const targetState = await target.evaluate(async () => {
        const response = await fetch('/index.php?r=login/recovery', { cache: 'no-store' });
        const state = await response.json();
        return { status: state.status, active: state.data?.activeEnrollment };
      });
      expect(targetState).toEqual({ status: 'OK', active: true });
      await page.reload();
      await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
      await page.locator('#btn-5002').click();
      await page.getByRole('tab', { name: 'Users' }).click();
      const renamedRow = page.getByRole('tabpanel', { name: 'Users' })
        .locator(`tr[data-item-id="${FIXTURE.ids.users.demo}"]`);
      await expect(renamedRow.getByRole('cell', { name: `${DEMO_CREDENTIALS.login}-renamed`, exact: true })).toBeVisible();
      await expect(renamedRow.getByRole('cell', { name: 'Enabled', exact: true })).toBeVisible();
      await expect.poll(() => isLoggedIn(target)).toBe(true);
      await expect.poll(() => isLoggedIn(page)).toBe(true);
      return;
    }
    expect(result).toMatchObject({ status: 'OK', data: { authenticatorDisabled: true } });
    await expect(prompt).toHaveCount(0);
    await expect(row.getByRole('cell', { name: 'Disabled', exact: true })).toBeVisible();
    const protectedRoute = `account/view/${FIXTURE.ids.accounts.parent}`;
    const targetResponse = target.waitForResponse(response => new URL(response.url()).searchParams.get('r') === protectedRoute);
    await target.goto(`/index.php?r=${protectedRoute}`);
    expect((await targetResponse).status()).toBe(403);
    await expect.poll(() => isLoggedIn(target)).toBe(false);
    await expect.poll(() => isLoggedIn(page)).toBe(true);
  } finally {
    await targetContext.close();
  }
}

test('administrator inline disable invalidates the target Web session and preserves the acting session', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'browser' || process.env.SP_UI_ADMIN_DISABLE_CHECK !== '1', 'Uses fresh synthetic administrator and target enrollments');
  await verifyAdministratorInlineDisable(page, browser, baseURL, false);
});

test('administrator inline disable rejects a target renamed after confirmation', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'browser' || process.env.SP_UI_STALE_DISABLE_CHECK !== '1', 'Renames the synthetic target in a fresh fixture');
  await verifyAdministratorInlineDisable(page, browser, baseURL, true);
});

async function verifyLdapInlineDisable(page: Page, browser: Browser, baseURL: string | undefined): Promise<void> {
  if (!baseURL) throw new Error('Missing runner-owned origin');
  test.setTimeout(100_000);
  const signInCode = authenticatorCode(FIXTURE.totpSeed);
  await primaryLogin(page);
  await submitRecoveryForm(page, 'Sign in', { verificationCode: signInCode }, ADMIN_CREDENTIALS);
  await page.waitForURL(/r=index$/);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  await openAuthenticatorRecovery(page);
  await submitRecoveryForm(page, 'Regenerate recovery codes');
  await expect(page.locator('li code')).toHaveCount(10);
  const recoveryCode = await page.locator('li code').first().textContent();
  if (!recoveryCode) throw new Error('Missing synthetic recovery code');

  const recoveryContext = await browser.newContext({ baseURL });
  try {
    const actor = await recoveryContext.newPage();
    await primaryLogin(actor);
    await submitRecoveryForm(actor, 'Sign in with a recovery code', { recoveryCode }, ADMIN_CREDENTIALS);
    await actor.waitForURL(/r=index$/);
    await actor.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await actor.getByRole('button', { name: 'Open Security' }).click();
    await expect(actor.getByRole('tab', { name: 'Security', exact: true })).toHaveAttribute('aria-selected', 'true');
    const form = actor.locator('form[data-totp-disable]');
    await form.getByRole('checkbox').check();
    await form.getByRole('button', { name: 'Disable authenticator' }).click();
    const prompt = actor.locator('[data-totp-disable-dialog]');
    const password = prompt.getByLabel('Current password');
    const code = prompt.getByLabel('Authenticator code');
    const disable = prompt.getByRole('button', { name: 'Disable authenticator', exact: true });
    await expect(prompt).toBeVisible();
    await expect.poll(() => authenticatorCode(FIXTURE.totpSeed) !== signInCode, { timeout: 35_000 }).toBe(true);

    await password.fill('synthetic incorrect LDAP password');
    await code.fill(authenticatorCode(FIXTURE.totpSeed));
    await disable.click();
    await expect(prompt.getByRole('status')).toContainText('Verification failed');
    await expect(password).toHaveValue('');
    await expect(code).toHaveValue('');
    const stillEnrolled = await actor.evaluate(async () => {
      const response = await fetch('/index.php?r=login/recovery', { cache: 'no-store' });
      return (await response.json()).data?.activeEnrollment;
    });
    expect(stillEnrolled).toBe(true);

    await password.fill(ADMIN_CREDENTIALS.password);
    await code.fill(authenticatorCode(FIXTURE.totpSeed));
    await disable.click();
    await actor.waitForURL(/r=login\/index/);
    await expect(actor.locator('#box-login')).toBeVisible();
    // A new sign-in now completes without the authenticator challenge.
    await submitPrimary(actor, ADMIN_CREDENTIALS, 'index');
  } finally {
    await recoveryContext.close();
  }
}

test('LDAP inline disable rejects a wrong password and accepts the current password with a live code', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'ldap' || process.env.SP_UI_LDAP_INLINE_DISABLE_CHECK !== '1', 'Uses the isolated LDAP directory and a fresh synthetic enrollment');
  await verifyLdapInlineDisable(page, browser, baseURL);
});

test('LDAP-marked account completes inline disable through database fallback', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'ldap' || process.env.SP_UI_LDAP_FALLBACK_DISABLE_CHECK !== '1', 'Uses a directory password distinct from the database password');
  await verifyLdapInlineDisable(page, browser, baseURL);
});

test('inline disable rejects an already-used code and accepts a fresh code', async ({ page }) => {
  test.skip(provider !== 'browser' || process.env.SP_UI_REPLAY_DISABLE_CHECK !== '1', 'Uses a fresh trusted HTTP session and synthetic enrollment');
  test.setTimeout(100_000);
  await primaryLogin(page);
  const codeGeneratedAt = Date.now();
  const usedCode = authenticatorCode(FIXTURE.totpSeed);
  await page.locator('input[name="verificationCode"]').fill(usedCode);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL(/r=index$/);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  await openAuthenticatorRecovery(page);
  const form = page.locator('form[data-totp-disable]');
  await form.getByRole('checkbox').check();
  await form.getByRole('button', { name: 'Disable authenticator' }).click();
  const prompt = page.locator('[data-totp-disable-dialog]');
    const password = prompt.getByLabel('Current password');
    const code = prompt.getByLabel('Authenticator code');
  const disable = prompt.getByRole('button', { name: 'Disable authenticator', exact: true });

  await password.fill(ADMIN_CREDENTIALS.password);
  await code.fill(usedCode);
  // The verifier accepts the current step and its neighbors. Within one step
  // of generation, this code can only be current or from the previous step.
  await disable.click();
  await expect(prompt.getByRole('status')).toContainText('Verification failed');
  expect(Date.now() - codeGeneratedAt).toBeLessThan(30_000);
  const enrollment = await page.evaluate(async () => {
    const response = await fetch('/index.php?r=login/recovery', { cache: 'no-store' });
    const result = await response.json();
    return { status: result.status, active: result.data?.activeEnrollment };
  });
  expect(enrollment).toEqual({ status: 'OK', active: true });

  await expect.poll(() => authenticatorCode(FIXTURE.totpSeed) !== usedCode, { timeout: 35_000 }).toBe(true);
  await password.fill(ADMIN_CREDENTIALS.password);
  await code.fill(authenticatorCode(FIXTURE.totpSeed));
  const signIn = page.waitForResponse(response => response.request().isNavigationRequest()
    && new URL(response.url()).searchParams.get('r') === 'login/index');
  await disable.click();
  expect((await signIn).status()).toBe(200);
});

test('demo mode rejects edits to the protected user and preserves the record', async ({ page }) => {
  test.skip(provider !== 'browser' || process.env.SP_UI_DEMO_EDIT_CHECK !== '1', 'Uses the isolated fixture with demo mode enabled');
  await primaryLogin(page);
  await page.locator('input[name="verificationCode"]').fill(authenticatorCode(FIXTURE.totpSeed));
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL(/r=index$/);

  const openProtectedUser = async () => {
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await page.locator('#btn-5002').click();
    await page.getByRole('tab', { name: 'Users' }).click();
    const row = page.getByRole('tabpanel', { name: 'Users' }).locator(`tr[data-item-id="${FIXTURE.ids.users.demo}"]`);
    await row.locator('[data-action-route="user/edit"]').click();
    const userForm = page.locator('#frmUsers');
    await expect(userForm).toBeVisible();
    return userForm;
  };
  const form = await openProtectedUser();
  const login = form.locator('input[name="login"]');
  const name = form.locator('input[name="name"]');
  const email = form.locator('input[name="email"]');
  const originalName = await name.inputValue();
  const originalEmail = await email.inputValue();
  await expect(login).toHaveValue(DEMO_CREDENTIALS.login);
  await name.fill('Attempted demo name');
  await login.fill('attempted-demo-rename');
  await email.fill('attempted-demo@example.test');
  const saved = page.waitForResponse(response => response.request().method() === 'POST'
    && new URL(response.url()).searchParams.get('r') === `user/saveEdit/${FIXTURE.ids.users.demo}`);
  await page.locator('button[type="submit"][form="frmUsers"]').click();
  const response = await saved;
  expect(response.status()).toBe(200);
  expect(await response.json()).toMatchObject({ status: 'ERROR', description: 'Ey, this is a DEMO!!' });

  await page.reload();
  const reopened = await openProtectedUser();
  await expect(reopened.locator('input[name="login"]')).toHaveValue(DEMO_CREDENTIALS.login);
  await expect(reopened.locator('input[name="name"]')).toHaveValue(originalName);
  await expect(reopened.locator('input[name="email"]')).toHaveValue(originalEmail);
});

test('delegated User Edit saves name and notes and rejects account permission changes', async ({ page, browser, baseURL }) => {
  test.skip(provider !== 'browser' || process.env.SP_UI_DELEGATED_USER_EDIT_CHECK !== '1', 'Uses the synthetic delegated user manager');
  if (!baseURL) throw new Error('Missing runner-owned origin');
  test.setTimeout(75_000);
  const targetId = FIXTURE.ids.users.demo;
  const saveRoute = `user/saveEdit/${targetId}`;
  const signIn = async (sessionPage: Page, credential: FixtureCredential) => {
    await submitPrimary(sessionPage, credential, 'challenge');
    await sessionPage.locator('input[name="verificationCode"]').fill(authenticatorCode(FIXTURE.totpSeed));
    await sessionPage.getByRole('button', { name: 'Sign in', exact: true }).click();
    await sessionPage.waitForURL(/r=index$/);
  };
  const openEdit = async (sessionPage: Page) => {
    await sessionPage.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await sessionPage.locator('#btn-5002').click();
    await sessionPage.getByRole('tab', { name: 'Users' }).click();
    const row = sessionPage.getByRole('tabpanel', { name: 'Users' }).locator(`tr[data-item-id="${targetId}"]`);
    await row.locator('[data-action-route="user/edit"]').click();
    const form = sessionPage.locator('#frmUsers');
    await expect(form).toBeVisible();
    return form;
  };
  const readPermissions = async () => {
    const form = await openEdit(page);
    return form.evaluate((element: HTMLFormElement) => {
      const read = (field: string) => {
        const control = element.elements.namedItem(field) as HTMLInputElement | null;
        if (!control) throw new Error(`Missing account security field: ${field}`);
        return control.type === 'checkbox' ? control.checked : control.value;
      };
      return Object.fromEntries([
        'adminapp_enabled', 'adminacc_enabled', 'userprofile_id', 'usergroup_id', 'login', 'email', 'disabled', 'isLdap',
      ].map(field => [field, read(field)]));
    });
  };
  await signIn(page, ADMIN_CREDENTIALS);
  const originalPermissions = await readPermissions();
  expect(originalPermissions.adminapp_enabled).toBe(false);
  expect(originalPermissions.adminacc_enabled).toBe(false);
  expect(originalPermissions.userprofile_id).toBe(String(FIXTURE.ids.profiles.demo));

  const managerContext = await browser.newContext({
    baseURL,
    httpCredentials: { username: DEMO_CREDENTIALS.login, password: DEMO_CREDENTIALS.password },
  });
  try {
    const manager = await managerContext.newPage();
    await signIn(manager, DEMO_CREDENTIALS);
    const form = await openEdit(manager);
    await expect(form.locator('[name="adminapp_enabled"], [name="userprofile_id"], [name="email"]')).toHaveCount(0);
    const name = 'Delegated edit name';
    const notes = 'Delegated edit notes';
    await form.locator('[name="name"]').fill(name);
    await form.locator('[name="notes"]').fill(notes);
    const saved = manager.waitForResponse(response => response.request().method() === 'POST'
      && new URL(response.url()).searchParams.get('r') === saveRoute);
    await manager.locator('button[type="submit"][form="frmUsers"]').click();
    expect(await (await saved).json()).toMatchObject({ status: 'OK' });

    const rejected = await manager.evaluate(async (route) => {
      const app = (0, eval)('sysPassApp');
      const response = await fetch(`/index.php?r=${route}`, {
        method: 'POST',
        headers: { 'X-CSRF': app.config.CSRF },
        body: new URLSearchParams({
          name: 'Rejected mixed edit',
          login: 'rejected-edit',
          notes: 'Rejected mixed notes',
          adminapp_enabled: '1',
          adminacc_enabled: '1',
          userprofile_id: '1',
          usergroup_id: '1',
          email: 'rejected@example.test',
          isAjax: '1',
          sk: app.sk.get(),
        }),
      });
      return { status: response.status, result: await response.json() };
    }, saveRoute);
    expect(rejected).toMatchObject({
      status: 200,
      result: { status: 'ERROR', description: 'Only application administrators can change account security fields' },
    });

    await page.reload();
    expect(await readPermissions()).toEqual(originalPermissions);
    await expect(page.locator('#frmUsers [name="name"]')).toHaveValue(name);
    await expect(page.locator('#frmUsers [name="notes"]')).toHaveValue(notes);
  } finally {
    await managerContext.close();
  }
});

test('regeneration verifies a fresh authenticator code in the active Security tab', async ({ page }) => {
  test.skip(provider !== 'local' || process.env.SP_UI_INLINE_REGENERATION_CHECK !== '1', 'Uses a fresh synthetic local enrollment');
  test.setTimeout(100_000);
  await primaryLogin(page);
  const codeGeneratedAt = Date.now();
  const usedCode = authenticatorCode(FIXTURE.totpSeed);
  await page.locator('input[name="verificationCode"]').fill(usedCode);
  await page.getByRole('button', { name: 'Sign in', exact: true }).click();
  await page.waitForURL(/r=index$/);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
  await openAuthenticatorRecovery(page);
  const region = page.getByRole('region', { name: 'Recovery codes', exact: true });
  const regenerate = region.getByRole('button', { name: 'Regenerate recovery codes' });
  await submitRecoveryForm(page, 'Regenerate recovery codes');
  await expect(region.locator('li code')).toHaveCount(10);
  await region.getByRole('button', { name: 'Done' }).click();
  await expect(regenerate).toBeFocused();
  await expect(region.locator('li code')).toHaveCount(0);

  await submitRecoveryForm(page, 'Regenerate recovery codes');
  const dialog = page.getByRole('dialog', { name: 'Verify recovery-code regeneration' });
  const password = dialog.getByLabel('Current password');
  const code = dialog.getByLabel('Authenticator code');
  const verify = dialog.getByRole('button', { name: 'Regenerate codes', exact: true });
  await expect(password).toBeFocused();
  await password.fill(ADMIN_CREDENTIALS.password);
  await code.fill(usedCode);
  await verify.click();
  await expect(dialog.getByRole('status')).toContainText('Verification failed');
  expect(Date.now() - codeGeneratedAt).toBeLessThan(30_000);
  await expect(password).toHaveValue('');
  await expect(code).toHaveValue('');
  await expect.poll(() => authenticatorCode(FIXTURE.totpSeed) !== usedCode, { timeout: 35_000 }).toBe(true);
  await password.fill(ADMIN_CREDENTIALS.password);
  await code.fill(authenticatorCode(FIXTURE.totpSeed));
  await verify.click();
  await expect(dialog).toHaveCount(0);
  await expect(region.locator('li code')).toHaveCount(10);
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await region.getByRole('button', { name: 'Done' }).click();
  await expect(regenerate).toBeFocused();
  await expect(region.locator('li code')).toHaveCount(0);
  expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin))
    .toBe(true);

  await page.context().clearCookies({ name: 'PHPSESSID' });
  await regenerate.press('Enter');
  await page.getByRole('dialog', { name: 'Regenerate recovery codes?' })
    .getByRole('button', { name: 'Regenerate codes', exact: true }).click();
  await expect(page.getByRole('button', { name: 'Sign in', exact: true })).toBeVisible();
});

test('challenge, recovery-code sign-in, and reset re-enrollment protect Web access', async ({ page, browser, playwright, baseURL }) => {
  test.skip(process.env.SP_UI_DISABLE_CHECK === '1' || process.env.SP_UI_SELF_INLINE_DISABLE_CHECK === '1'
    || process.env.SP_UI_ADMIN_DISABLE_CHECK === '1' || process.env.SP_UI_LDAP_INLINE_DISABLE_CHECK === '1'
    || process.env.SP_UI_REPLAY_DISABLE_CHECK === '1' || process.env.SP_UI_STALE_DISABLE_CHECK === '1'
    || process.env.SP_UI_DEMO_EDIT_CHECK === '1' || process.env.SP_UI_INVALIDATED_PROOF_CHECK === '1'
    || process.env.SP_UI_LDAP_FALLBACK_DISABLE_CHECK === '1' || process.env.SP_UI_DELEGATED_USER_EDIT_CHECK === '1'
    || process.env.SP_UI_INLINE_REGENERATION_CHECK === '1',
  'Runs separately from focused fixture scenarios');
  test.setTimeout(150_000);
  if (!baseURL) throw new Error('Missing runner-owned origin');
  await primaryLogin(page);
  await expect(page.getByRole('heading', { name: 'Two-factor verification' })).toBeVisible();
  await expectRecoveryStylesheets(page);
  await expect(page.locator('#box-login')).toBeVisible();
  await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(page.locator('.sp-auth-logo:visible')).toHaveJSProperty('complete', true);
  await expect.poll(() => page.locator('.sp-auth-logo:visible').evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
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
  await expect(shellRecoveryNotice(page)).toHaveCount(0);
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

  const selection = row.locator('label.mdl-checkbox');
  await selection.click();
  await expect(row).toHaveClass(/is-selected/);
  await row.evaluate(async element => {
    await Promise.all(element.getAnimations().map(animation => animation.finished));
  });
  expect(await measureContrast(page, [{
    selector: '#data-table-tblUsers tr.is-selected .sp-totp-status--active',
    minRatio: 4.5,
  }])).toEqual([]);
  await selection.click();

  const desktopViewport = page.viewportSize()!;
  try {
    await page.setViewportSize({ width: 360, height: 225 });
    await security.focus();
    await page.keyboard.press('Enter');
    await page.keyboard.press('Tab');
    await expect(disableAuthenticator).toBeFocused();
    await disableAuthenticator.scrollIntoViewIfNeeded();
    await expect(disableAuthenticator).toBeInViewport({ ratio: 0.99 });
    await page.keyboard.press('Escape');
    await expect(security).toBeFocused();
  } finally {
    await page.setViewportSize(desktopViewport);
  }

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
  await verifyInlineDisablePrompt(page, 'disable-user', async () => {
    await security.click();
    await disableAuthenticator.click();
    await confirmation.getByRole('button', { name: 'Disable authenticator' }).click();
  }, DEMO_CREDENTIALS.login);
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
  await verifyInlineRegenerationFailures(page);
  const originalUrl = page.url();
  const originalDocument = await page.evaluateHandle(() => document);
  const securityPanel = page.getByRole('tabpanel', { name: 'Security' });
  const recoveryRegion = securityPanel.getByRole('region', { name: 'Recovery codes', exact: true });
  await page.getByRole('tab', { name: 'Preferences' }).click();
  const resultsPerPage = page.locator('#resultsperpage');
  await resultsPerPage.fill('17');
  await page.getByRole('tab', { name: 'Security' }).click();
  const disableAcknowledgement = securityPanel.locator('[name="confirmDisable"]');
  await disableAcknowledgement.check();
  const codeHeaders = await submitRecoveryForm(page, 'Regenerate recovery codes');
  expect(codeHeaders['referrer-policy']).toBe('no-referrer');
  expect(page.url()).toBe(originalUrl);
  expect(await originalDocument.evaluate(doc => doc === document)).toBe(true);
  await originalDocument.dispose();
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await expect(resultsPerPage).toHaveValue('17');
  await expect(disableAcknowledgement).not.toBeChecked();
  await verifyIssuedRecoveryCodes(page);
  const [recoveryCode, unusedPreviousCode] = await recoveryRegion.locator('li code').allTextContents();
  if (!recoveryCode || !unusedPreviousCode) throw new Error('Missing synthetic recovery codes');
  await recoveryRegion.getByRole('button', { name: 'Done' }).press('Enter');
  await expect(recoveryRegion.getByRole('button', { name: 'Regenerate recovery codes' })).toBeFocused();
  await expect(page.locator('li code')).toHaveCount(0);
  await page.goto('/index.php?r=index');
  await expect(page.locator('li code')).toHaveCount(0);
  await page.goBack();
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('li code')).toHaveCount(0);
  await page.reload();
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('li code')).toHaveCount(0);
  await page.goForward();
  await expect(page.locator('li code')).toHaveCount(0);
  await page.goto('/index.php?r=userSettingsManager/index&tab=security');
  await expect(page.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
  await expect(page.locator('li code')).toHaveCount(0);

  const newContext = (credential: FixtureCredential) => browser.newContext({
    baseURL,
    ...(provider === 'browser' ? { httpCredentials: { username: credential.login, password: credential.password } } : {}),
  });
  const recoveryContext = checkRecoveryNoticeZoom
    ? await playwright.chromium.launchPersistentContext('', {
      baseURL,
      channel: 'chromium',
      ...(provider === 'browser' ? { httpCredentials: { username: ADMIN_CREDENTIALS.login, password: ADMIN_CREDENTIALS.password } } : {}),
    })
    : await newContext(ADMIN_CREDENTIALS);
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
    } else {
      await submitRecoveryForm(recoveryPage, 'Sign in with a recovery code', { recoveryCode }, ADMIN_CREDENTIALS);
      await recoveryPage.waitForURL(/r=index$/);
      await recoveryPage.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    }
    await expect(shellRecoveryNotice(recoveryPage)).toBeVisible();
    await recoveryPage.reload();
    await recoveryPage.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    await verifyRecoveryNotice(recoveryPage);
    if (provider !== 'local') {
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
      await expect(shellRecoveryNotice(recoveryPage)).toBeHidden();
      const codes = recoveryPage.getByRole('region', { name: 'Recovery codes', exact: true });
      await expect(codes.locator('li code')).toHaveCount(10);
      const newCode = await codes.locator('li code').first().textContent();
      recoveryPage.once('dialog', dialog => dialog.accept());
      await recoveryPage.getByRole('tab', { name: 'Preferences' }).click();
      await expect(recoveryPage.locator('li code')).toHaveCount(0);
      await recoveryPage.getByRole('tab', { name: 'Security' }).click();
      await expect(codes.locator('li code')).toHaveCount(0);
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
    const replacementDocument = await recoveryPage.evaluateHandle(() => document);
    const security = recoveryPage.getByRole('tabpanel', { name: 'Security' });
    const replace = security.getByRole('button', { name: 'Replace authenticator' });
    const setup = security.getByRole('region', { name: 'Set up your new authenticator' });
    const qr = setup.getByRole('img', { name: 'Authenticator setup QR code' });
    const code = setup.getByRole('textbox', { name: 'Authenticator code' });
    const seedHeaders = await submitRecoveryForm(recoveryPage, 'Replace authenticator');
    expect(seedHeaders['referrer-policy']).toBe('no-referrer');
    expect(await replacementDocument.evaluate(doc => doc === document)).toBe(true);
    await expect(setup.getByRole('heading')).toBeFocused();
    await expect(qr).toBeVisible();
    const viewport = recoveryPage.viewportSize()!;
    const notice = shellRecoveryNotice(recoveryPage);
    const body = recoveryPage.locator('body');
    const originalTheme = await body.getAttribute('data-theme');
    const originalSetup = await setup.elementHandle();
    await code.fill('123456');
    for (const theme of ['light', 'dark']) {
      await body.evaluate((element, value) => element.setAttribute('data-theme', value), theme);
      for (const width of [1440, 320]) {
        await recoveryPage.setViewportSize({ width, height: width === 320 ? 700 : 900 });
        await notice.getByRole('button').click();
        expect(await originalSetup.evaluate(element => element.isConnected && !element.hasAttribute('hidden'))).toBe(true);
        await expect(code).toHaveValue('123456');
        await expect(qr).toBeVisible();
        await expect(setup.getByRole('heading')).toBeFocused();
        await expect(setup.getByRole('heading')).toBeInViewport();
        await expect(notice.getByRole('button')).toHaveText('Recovery codes');
        expect(await notice.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
        const confirm = setup.getByRole('button', { name: 'Confirm authenticator' });
        await confirm.scrollIntoViewIfNeeded();
        await expect(confirm).toBeInViewport();
      }
    }
    await body.evaluate((element, value) => {
      if (value === null) element.removeAttribute('data-theme');
      else element.setAttribute('data-theme', value);
    }, originalTheme);
    await recoveryPage.setViewportSize({ width: 375, height: viewport.height });
    expect(await setup.evaluate(panel => panel.scrollWidth <= panel.clientWidth)).toBe(true);
    await recoveryPage.setViewportSize(viewport);
    await setup.getByRole('button', { name: 'Cancel' }).click();
    await expect(replace).toBeFocused();
    await expect(security.locator('img[alt="Authenticator setup QR code"]')).not.toHaveAttribute('src', /.+/);
    await submitRecoveryForm(recoveryPage, 'Replace authenticator');
    await expect(qr).toBeVisible();
    await code.fill('123456');
    await recoveryPage.getByRole('tab', { name: 'Preferences' }).click();
    await expect(recoveryPage.locator('img[alt="Authenticator setup QR code"]')).not.toHaveAttribute('src', /.+/);
    await recoveryPage.getByRole('tab', { name: 'Security' }).click();
    await expect(setup).toHaveCount(0);
    await submitRecoveryForm(recoveryPage, 'Replace authenticator');
    await expect(code).toHaveValue('');
    const replacementSeed = await scanAuthenticatorQr(recoveryPage);
    const validCode = authenticatorCode(replacementSeed);
    await submitRecoveryForm(recoveryPage, 'Confirm authenticator', {
      totpCode: validCode === '000000' ? '000001' : '000000',
    });
    await expect(security.getByRole('alert')).toContainText('Enter a new code and try again');
    await expect(shellRecoveryNotice(recoveryPage)).toBeVisible();
    await expect(security.getByRole('alert')).toBeFocused();
    await expect(code).toHaveValue('');
    await expect(qr).toBeVisible();
    const stalePage = await staleContext.newPage();
    if (provider === 'local') await primaryLogin(stalePage);
    if (!regeneratedContext) {
      // Earlier sign-in and recovery checks share the replacement attempt window.
      const remainingWindow = firstFactorAttemptFinished + 60_000 - Date.now();
      if (remainingWindow > 0) await new Promise(resolve => setTimeout(resolve, remainingWindow));
    }
    await code.fill(authenticatorCode(replacementSeed));
    const confirmation = recoveryPage.waitForResponse(response =>
      new URL(response.url()).searchParams.get('r') === 'login/recovery'
      && response.request().method() === 'POST'
      && new URLSearchParams(response.request().postData() ?? '').get('action') === 'confirm');
    await code.press('Enter');
    const confirmed = await confirmation;
    expect(confirmed.headers()['cache-control']).toContain('no-store');
    expect((await confirmed.json()).status).toBe('OK');
    expect(await replacementDocument.evaluate(doc => doc === document)).toBe(true);
    await replacementDocument.dispose();
    await expect(recoveryPage.getByRole('tab', { name: 'Security' })).toHaveAttribute('aria-selected', 'true');
    await expect(security.getByRole('heading', { name: 'New recovery codes' })).toBeFocused();
    await expect(security.locator('li code')).toHaveCount(10);
    await expect(setup).toHaveCount(0);
    await expect(security.locator('img[alt="Authenticator setup QR code"]')).not.toHaveAttribute('src', /.+/);
    await security.getByRole('button', { name: 'Done' }).click();
    await expect(security.locator('li code')).toHaveCount(0);
    await expect(shellRecoveryNotice(recoveryPage)).toBeHidden();
    await captureRecoveryNotice(recoveryPage, '06-after-remediation');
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
    const enrollmentBody = enrollmentPage.locator('body.sp-app');
    const enrollmentLogo = enrollmentPage.locator('.sp-auth-logo:visible');
    await expect(enrollmentBody).toHaveAttribute('data-theme', 'auto');
    await enrollmentPage.emulateMedia({ colorScheme: 'dark' });
    await expect(enrollmentLogo).toHaveAttribute('src', /syspass-stacked-reversed\.svg\?_v=2$/);
    await enrollmentPage.emulateMedia({ colorScheme: null });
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
    await expect(enrollmentPage.getByRole('heading', { name: 'Save your recovery codes', level: 1 })).toBeVisible();
    await expect(enrollmentPage.getByText('Your authenticator is now enabled.')).toBeVisible();
    await expect(enrollmentPage.getByText('These codes will not be shown again.', { exact: false })).toBeVisible();
    await expect(enrollmentPage.locator('script')).toHaveCount(0);
    const recoveryList = enrollmentPage.getByRole('list').filter({ has: enrollmentPage.locator('li code') });
    const continueLink = enrollmentPage.getByRole('link', { name: 'Continue to sysPass' });
    const originalViewport = enrollmentPage.viewportSize()!;
    for (const width of [1440, 1024, 768, 375, 320]) {
      await enrollmentPage.setViewportSize({ width, height: width <= 375 ? 360 : 900 });
      await expect(recoveryList).toHaveCSS('list-style-type', 'none');
      await expect(recoveryList).toHaveCSS('user-select', 'text');
      await expect(continueLink).toHaveCSS('text-transform', 'none');
      expect(await enrollmentPage.evaluate(() => document.documentElement.scrollWidth)).toBe(width);
      const { width: linkWidth, height: linkHeight } = (await continueLink.boundingBox())!;
      expect(linkWidth).toBeCloseTo((await recoveryList.boundingBox())!.width, 0);
      expect(linkHeight).toBeGreaterThanOrEqual(44);
      if (width === 1440) await captureRecoveryCodes(enrollmentPage, '01-enrollment-desktop');
      if (width === 320) await captureRecoveryCodes(enrollmentPage, '03-enrollment-narrow-mobile');
    }
    await enrollmentPage.setViewportSize(originalViewport);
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
    await enrollmentPage.keyboard.press('Tab');
    await expect(continueLink).toBeFocused();
    await expect(continueLink).toHaveCSS('outline-width', '3px');
    await captureRecoveryCodes(enrollmentPage, '05-keyboard-focus');

    await expect(enrollmentBody).toHaveAttribute('data-theme', 'light');
    await enrollmentBody.evaluate(body => { body.dataset.theme = 'dark'; });
    await expect(enrollmentLogo).toHaveAttribute('src', /syspass-stacked-reversed\.svg\?_v=2$/);
    await enrollmentPage.setViewportSize({ width: 1440, height: 900 });
    await expect(recoveryList).toHaveCSS('background-color', 'rgb(28, 41, 64)');
    await expect(continueLink).toBeFocused();
    await expect(continueLink).toHaveCSS('background-color', 'rgb(199, 209, 255)');
    await expect(continueLink).toHaveCSS('outline-color', 'rgb(184, 195, 255)');
    await expect(continueLink).toHaveCSS('color', 'rgb(19, 27, 43)');
    await captureRecoveryCodes(enrollmentPage, '02-enrollment-dark-token-preview');
    await enrollmentBody.evaluate(body => { body.dataset.theme = 'light'; });
    await enrollmentPage.setViewportSize(originalViewport);

    await enrollmentPage.keyboard.press('Enter');
    await expect(enrollmentPage.locator('#content')).toBeVisible();
    await captureRecoveryCodes(enrollmentPage, '07-authenticated-application');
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
    const cookiesBeforeLogout = await page.context().cookies();
    const previousSession = cookiesBeforeLogout.find(cookie => cookie.name === 'PHPSESSID');
    const completionCookieName = '__Secure-PHPSESSID-completion';
    expect(previousSession, 'Expected an authenticated session before sign-out').toBeDefined();
    expect(cookiesBeforeLogout.some(cookie => cookie.name === completionCookieName)).toBe(true);
    const response = await page.goto('/index.php?r=login/logout');
    if (!response) throw new Error('Missing logout response');
    const redirect = await response.request().redirectedFrom()?.response();
    expect(redirect?.status()).toBe(302);
    const responseHeaders = await redirect!.headersArray();
    const cookiesAfterLogout = await page.context().cookies();
    const completionExpired = responseHeaders.some(header => header.name.toLowerCase() === 'set-cookie'
      && header.value.startsWith(`${completionCookieName}=`) && /(?:^|;)\s*max-age=0(?:;|$)/i.test(header.value));
    expect(completionExpired, 'Logout should explicitly expire the completion cookie').toBe(true);
    expect(cookiesAfterLogout.some(cookie => cookie.name === completionCookieName)).toBe(false);
    expect(cookiesAfterLogout.some(cookie => cookie.name === 'PHPSESSID'
      && cookie.value === previousSession?.value)).toBe(false);
    const feedbackCookieExpired = (await response.headersArray()).some(header => header.name.toLowerCase() === 'set-cookie'
      && header.value.startsWith('PHPSESSID=') && /(?:^|;)\s*max-age=0(?:;|$)/i.test(header.value));
    expect(feedbackCookieExpired, 'Sign-in should expire the anonymous feedback cookie').toBe(true);
    await expect(page).toHaveURL(/loggedOut=1/);
    await expect(page.locator('#session-end-notice')).toHaveText('You have been signed out.');
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && Object.isFrozen(sysPassApp)");
    expect(loginRequestsAfterLogout).toBe(0);
    expect(await page.evaluate(async () => (await (await fetch('/index.php?r=bootstrap/getEnvironment')).json()).data.loggedin)).toBe(false);
    await expect(page.locator('#box-login')).toBeVisible();
  }
});
