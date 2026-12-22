// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { test, expect } from '../src/session';
import { RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';

test('denied page remains usable at supported widths and zoom', async ({ isolatedPage }, testInfo) => {
  const page = isolatedPage.page;
  await loginThroughUi(page, RESTRICTED_CREDENTIALS);
  await expect(page.locator('#btn-search-create')).toHaveCount(0);
  await page.waitForFunction('typeof sysPassApp !== "undefined" && sysPassApp.requests && sysPassApp.requests.history.length() > 0');
  const fragmentResponse = page.waitForResponse((response) =>
    new URL(response.url()).searchParams.get('r') === 'account/createFragment' && response.status() === 403,
  );
  await page.evaluate('void sysPassApp.actions.getContent({ r: "account/create" }, "")');
  const denied = await (await fragmentResponse).json();
  expect(denied.status).toBe('ERROR');
  expect(denied.data?.renderedMarkup).toBeUndefined();
  await expect(page.locator('.toast-error')).toBeVisible();
  await expect(page.locator('#content > [data-sp-mounted="account-search"]')).toHaveCount(1);
  await expect(page.locator('#frmAccount')).toHaveCount(0);
  const response = await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
  expect(response?.status()).toBe(403);
  const panel = page.locator('.sp-access-denied');
  const back = panel.getByRole('link', { name: 'Back' });
  await expect(panel.getByRole('heading', { name: 'Access denied' })).toBeVisible();
  await expect(panel.getByRole('alert')).toContainText('permission to access this page');
  await expect(page.locator('#frmAccount')).toHaveCount(0);
  const contrast = await panel.evaluate((element) => {
    const luminance = (color: string) => {
      const channels = (color.match(/[\d.]+/g) ?? []).slice(0, 3).map(Number).map((value) => {
        const channel = value / 255;
        return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
      });
      const [red, green, blue] = channels;
      if (red === undefined || green === undefined || blue === undefined) {
        throw new Error(`Invalid computed color: ${color}`);
      }
      return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
    };
    const foreground = luminance(getComputedStyle(element.querySelector('p')!).color);
    const background = luminance(getComputedStyle(element).backgroundColor);
    return (Math.max(foreground, background) + 0.05) / (Math.min(foreground, background) + 0.05);
  });
  expect(contrast).toBeGreaterThanOrEqual(4.5);
  for (const width of [375, 768, 1440]) {
    await page.setViewportSize({ width, height: 900 });
    await expect(back).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await panel.screenshot({ path: testInfo.outputPath(`access-denied-${width}.png`) });
  }
  await page.evaluate(() => { document.body.style.zoom = '2'; });
  await expect(back).toBeVisible();
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await back.focus();
  await expect(back).toBeFocused();
  const outline = await back.evaluate((element) => getComputedStyle(element).outlineStyle);
  expect(outline).not.toBe('none');
  await back.click();
  await expect(page.locator('.sp-access-denied')).toHaveCount(0);
});

test('back does not return to a restricted URL in browser history', async ({ isolatedPage }) => {
  const page = isolatedPage.page;
  await loginThroughUi(page, RESTRICTED_CREDENTIALS);
  await page.goto('/index.php?r=account/create');
  await page.goto('/index.php?r=account/create&history=1');
  await page.getByRole('link', { name: 'Back' }).click();
  await expect(page.locator('.sp-access-denied')).toHaveCount(0);
});
