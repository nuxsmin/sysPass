// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { expect, test } from '../src/session';
import { measureContrast } from '../src/contrast';

const renderFault = process.env.SP_UI_ERROR_RENDER_FAULT === '1';

for (const theme of ['light', 'dark'] as const) {
  for (const viewport of [{ width: 1440, height: 900 }, { width: 320, height: 640 }]) {
    test(`generic error fallback in ${theme} at ${viewport.width}px`, async ({ isolatedPage: { page } }) => {
      await page.setViewportSize(viewport);
      await page.emulateMedia({ colorScheme: theme, reducedMotion: 'reduce' });
      const failures: string[] = [];
      page.on('pageerror', error => failures.push(error.name));
      const response = await page.goto('/index.php?r=error/index');
      expect(response?.status()).toBe(renderFault ? 500 : 200);
      if (renderFault) {
        expect(response?.headers()['content-type']).toMatch(/^text\/html;\s*charset=utf-8$/i);
        const html = await response!.text();
        expect(html.trimStart()).toMatch(/^<!DOCTYPE html>/i);
        expect(html.match(/<!DOCTYPE html>/gi)).toHaveLength(1);
        expect(html).not.toMatch(/synthetic-partial-layout|synthetic-render-detail|<script\b/i);
        await expect(page.locator('body.sp-app')).toHaveCount(0);
        const background = await page.locator('html').evaluate(root => getComputedStyle(root).backgroundColor);
        const firstChannel = Number(background.match(/^rgb\((\d+),/)?.[1]);
        if (theme === 'dark') expect(firstChannel).toBeLessThan(128);
        else expect(firstChannel).toBeGreaterThan(127);
      } else {
        await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', theme);
        await expect(page.locator('#wrap-loading:visible')).toHaveCount(0);
      }
      await page.evaluate(() => document.fonts.ready.then(() => undefined));
      const region = page.getByRole('region', { name: 'Internal error' });
      const heading = region.getByRole('heading', { name: 'Internal error', level: 1 });
      const explanation = region.getByText('The request could not be completed. Please try again.');
      const recovery = region.getByRole('link', { name: 'Continue to sysPass' });
      await expect(heading).toBeInViewport();
      await expect(explanation).toBeInViewport();
      await expect(recovery).toBeInViewport();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth)).toBe(true);

      expect(await measureContrast(page, ['h1', 'p', 'a'].map(tag => ({
        selector: `[aria-labelledby="generic-error-title"] ${tag}`,
        minRatio: 4.5,
      })))).toEqual([]);

      for (let steps = 0; steps < 8; steps++) {
        await page.keyboard.press('Tab');
        if (await recovery.evaluate(link => link === document.activeElement)) break;
      }
      await expect(recovery).toBeFocused();
      expect(await recovery.evaluate(link => link.matches(':focus-visible'))).toBe(true);
      const indicator = await recovery.evaluate(link => {
        const style = getComputedStyle(link);
        return { outline: style.outlineStyle, width: style.outlineWidth, shadow: style.boxShadow };
      });
      expect(
        (indicator.outline !== 'none' && Number.parseFloat(indicator.width) > 0) || indicator.shadow !== 'none',
      ).toBe(true);
      await page.keyboard.press('Tab');
      await page.keyboard.press('Shift+Tab');
      await expect(recovery).toBeFocused();
      await page.keyboard.press('Enter');
      await expect(page.locator('#frmLogin')).toBeVisible();
      expect(failures).toEqual([]);
      console.log('WP-SYS-01-FALLBACK ' + JSON.stringify({
        theme, viewport, status: response?.status(), minimumTextContrast: 4.5, indicator,
        recoveryReachedSignIn: true, uncaughtPageErrors: failures.length,
      }));
    });
  }
}
