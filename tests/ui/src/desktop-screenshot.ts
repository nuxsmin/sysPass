// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import path from 'node:path';
import { expect, type Page } from '@playwright/test';

export const desktopViewport = { width: 1440, height: 900 };
export const signedOutViews = [
  ['login', 'login/index', '#frmLogin'],
  ['password-reset-invalid-link', 'userPassReset/reset', 'li.msg-warning'],
  ['upgrade', 'upgrade/index', '#frmUpgrade'],
  ['errors/generic', 'error/index', '#generic-error-title'],
  ['errors/database', 'error/databaseError', 'li.msg-critical'],
  ['errors/database-connection', 'error/databaseConnection', 'li.msg-critical'],
  ['errors/maintenance', 'error/maintenanceError', '#maintenance-title'],
] as const;

declare const sysPassApp: {
  theme?: { setAppearanceMode?: (value: string) => void };
  msg: Record<string, (text: string) => void>;
};

export async function captureDesktopPair(page: Page, directory: string, name: string) {
  const images: string[] = [];
  await expect(page.locator('#wrap-loading:visible')).toHaveCount(0);
  await page.evaluate(() => document.fonts.ready.then(() => undefined));
  for (const appearance of ['light', 'dark'] as const) {
    await page.emulateMedia({ colorScheme: appearance, reducedMotion: 'reduce' });
    await page.evaluate(mode => {
      if (typeof sysPassApp !== 'undefined' && sysPassApp.theme?.setAppearanceMode) {
        sysPassApp.theme.setAppearanceMode(mode);
      } else {
        document.body.dataset.theme = mode;
      }
    }, appearance);
    await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', appearance);
    const file = `${appearance}/${name}.png`;
    await page.screenshot({
      path: path.join(directory, file),
      animations: 'disabled',
      caret: 'hide',
      maskColor: appearance === 'dark' ? '#536179' : '#c5ceda',
      mask: [page.locator([
        'input[type="password"]:visible',
        '.dialog-pass-text:visible',
        '[data-sensitive]:not([data-totp-code-list], [data-totp-issued-codes]):visible',
        '[data-totp-code-list] code:visible',
        '.account-pass-image:visible',
        '.sp-public-password input:visible',
        '#frmPublickLink a[href*="account/viewLink/"]:visible',
        '#frmPublickLink tr:has(.descField:text-is("Hash")) .valField:visible',
      ].join(', '))],
    });
    images.push(file);
  }
  return images;
}

export async function captureToastPairs(page: Page, directory: string) {
  const images: string[] = [];
  await page.waitForFunction('typeof sysPassApp !== "undefined" && Boolean(sysPassApp.msg)');
  for (const [category, method, variant, message] of [
    ['success', 'ok', 'success', 'Settings saved.'],
    ['error', 'error', 'error', 'The request could not be completed.'],
    ['warning', 'warn', 'warning', 'Review the account permissions.'],
    ['info', 'info', 'info', 'A new notification is available.'],
    ['sticky', 'sticky', 'warning', 'Your attention is required.'],
  ] as const) {
    await page.evaluate(({ method, message }) => {
      sysPassApp.msg[method]!(message);
    }, { method, message });
    const toast = page.locator(`.toast-${variant}`).filter({ hasText: message });
    await expect(toast).toHaveCSS('opacity', '1');
    images.push(...await captureDesktopPair(page, directory, `toasts/${category}`));
    await toast.locator('.toast-close-button').click();
    await expect(toast).toBeHidden();
  }
  return images;
}
