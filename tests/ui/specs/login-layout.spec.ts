// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { expect, test } from '../src/session';
import { readFileSync } from 'node:fs';
import path from 'node:path';

const LOGIN_ROUTE = 'login/index';

test('expanded login controls retain labels, focus and responsive layout', async ({ isolatedPage: { page } }) => {
  await page.goto(`/index.php?r=${LOGIN_ROUTE}`, { waitUntil: 'domcontentloaded' });
  await page.evaluate(() => {
    for (const id of ['soldpass', 'smpass']) document.getElementById(id)!.style.display = 'block';
  });
  for (const id of ['oldpass', 'masterpass_type', 'mpass']) {
    await expect(page.locator(`label[for="${id}"]`)).toBeVisible();
    await page.locator(`#${id}`).focus();
    if (id === 'masterpass_type') {
      expect(await page.locator(`#${id}`).evaluate((element) => getComputedStyle(element).outlineStyle)).not.toBe('none');
    } else {
      await expect.poll(() => page.locator(`#${id}`).evaluate((element) => {
        const underline = getComputedStyle(element.parentElement!, '::after');
        return [getComputedStyle(element).outlineStyle, underline.height, underline.transform];
      })).toEqual(['none', '2px', 'matrix(1, 0, 0, 1, 0, 0)']);
    }
  }
  await page.locator('#pass').focus();
  for (const id of ['oldpass', 'masterpass_type', 'mpass', 'btnLogin']) {
    await page.keyboard.press('Tab');
    await expect(page.locator(`#${id}`)).toBeFocused();
  }
  await page.locator('#masterpass_type').focus();
  await page.keyboard.press('ArrowDown');
  await expect(page.locator('#masterpass_type')).toHaveValue('temporary');
  await page.evaluate(() => {
    document.querySelector('#frmLogin')!.addEventListener('submit', (event) => {
      event.preventDefault();
      event.stopImmediatePropagation();
      document.documentElement.dataset.testSubmitted = 'true';
    }, { capture: true });
  });
  await page.locator('#mpass').focus();
  await page.keyboard.press('Enter');
  await expect(page.locator('html')).toHaveAttribute('data-test-submitted', 'true');
  for (const width of [375, 768, 1440, 720]) {
    await page.setViewportSize({ width, height: 812 });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    const select = await page.locator('#masterpass_type').boundingBox();
    const master = await page.locator('#mpass').boundingBox();
    expect(select && master).toBeTruthy();
    expect(select!.width).toBeCloseTo(master!.width, 0);
    expect(select!.height).toBe(master!.height);
    expect(master!.y).toBeGreaterThan(select!.y);
  }
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.evaluate(() => { document.body.style.zoom = '2'; });
  expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
  await expect(page.locator('#btnLogin')).toBeVisible();
  await page.evaluate(() => { document.body.style.zoom = ''; });

  // Exercise the actual translated strings in the rendered layout without
  // changing the shared synthetic installation's configured locale.
  const keys = [
    'Previous login password',
    'Master Password type',
    'Enter either your previous password or your Master Password, not both',
    'If you received a temporary password, select Temporary Master Password.',
  ];
  await page.setViewportSize({ width: 375, height: 812 });
  for (const locale of ['ca_ES', 'da', 'de_DE', 'en_US', 'es_ES', 'fo', 'fr_FR', 'hu_HU', 'it_IT', 'ja_JP', 'nl_NL', 'pl_PL', 'pt_BR', 'ru_RU']) {
    const catalog = readFileSync(path.join(process.cwd(), '..', '..', 'app', 'locales', locale, 'LC_MESSAGES', 'messages.po'), 'utf8');
    const values = keys.map((key) => {
      const entry = catalog.match(new RegExp(`msgid ${JSON.stringify(key)}\\nmsgstr (".*")`));
      if (!entry?.[1]) throw new Error(`Missing login translation for ${locale}: ${key}`);
      return JSON.parse(entry[1]) as string;
    });
    await page.evaluate((texts) => {
      const selectors = ['label[for="oldpass"]', 'label[for="masterpass_type"]', '#oldpass-hint', '#masterpass-type-hint'];
      selectors.forEach((selector, index) => { document.querySelector(selector)!.textContent = texts[index]!; });
    }, values);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), locale).toBe(true);
    for (const selector of ['label[for="oldpass"]', 'label[for="masterpass_type"]', '#oldpass-hint', '#masterpass-type-hint']) {
      expect(await page.locator(selector).evaluate((el) => el.scrollWidth <= el.clientWidth + 1), `${locale}: ${selector}`).toBe(true);
    }
  }
});
