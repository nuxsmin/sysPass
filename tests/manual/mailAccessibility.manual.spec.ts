// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Page } from '@playwright/test';
import { chromium } from '../ui/node_modules/playwright/index.mjs';

import { BROWSER_LOCALE, FIXED_USER_AGENT } from '../ui/src/env';
import { FIXTURE } from '../ui/src/fixture';
import { loginThroughUi } from '../ui/src/login';
import { ActionTracker } from '../ui/src/readiness';
import { SEEDED_SHELL_CONTRACT } from '../ui/src/seeded-shell';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

const mailTab = (page: Page) => page.locator('.sp-config-tabs .mdl-tabs__tab-bar a').nth(3);

async function openMail(page: Page) {
  const tracker = new ActionTracker(page, page.context(), { sessionEstablished: false });
  try {
    const since = await loginThroughUi(page, FIXTURE.credentials.admin);
    tracker.setSessionEstablished(true);
    await tracker.waitForReady(SEEDED_SHELL_CONTRACT, since);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
    await mailTab(page).focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#frmMail')).toBeVisible();
  } finally {
    tracker.dispose();
  }
}

async function theme(page: Page, mode: 'light' | 'dark', forced = false, reduced = false) {
  await page.emulateMedia({ colorScheme: mode, forcedColors: forced ? 'active' : 'none', reducedMotion: reduced ? 'reduce' : 'no-preference' });
  await page.evaluate(value => (0, eval)('sysPassApp').theme.setAppearanceMode(value), mode);
  await expect(page.locator('.sp-app')).toHaveAttribute('data-theme', mode);
}

async function metrics(page: Page) {
  return page.locator('#frmMail').evaluate(form => {
    const scroll = [...(function* () { for (let node = form.parentElement; node; node = node.parentElement) yield node; })()]
      .find(node => /auto|scroll/.test(getComputedStyle(node).overflowY)) ?? document.scrollingElement!;
    const parse = (css: string) => (css.match(/[\d.]+/g) ?? []).map(Number);
    const luminance = (p: number[]) => p.slice(0, 3).map(v => {
      const v1 = v / 255;
      return v1 <= 0.04045 ? v1 / 12.92 : ((v1 + 0.055) / 1.055) ** 2.4;
    }).reduce((sum, v, i) => sum + v * [0.2126, 0.7152, 0.0722][i], 0);
    const sample = (selector: string, property: 'color' | 'borderBottomColor' = 'color', pseudo?: string) => {
      const node = form.querySelector(selector);
      if (!node) return null;
      const style = getComputedStyle(node, pseudo);
      const foreground = parse(style[property]);
      const opacity = Number(style.opacity || '1');
      const layers = [];
      for (let parent: Element | null = node; parent; parent = parent.parentElement) {
        layers.push(parse(getComputedStyle(parent).backgroundColor));
      }
      const background = layers.reverse().reduce((bg, fg) =>
        bg.map((color, i) => fg[i] * (fg[3] ?? 1) + color * (1 - (fg[3] ?? 1))), [255, 255, 255]);
      const alpha = (foreground[3] ?? 1) * opacity;
      const fs = foreground.slice(0, 3).map((value, i) => value * alpha + background[i] * (1 - alpha));
      const [a, b] = [luminance(fs), luminance(background)].sort((x, y) => y - x);
      return (a + 0.05) / (b + 0.05);
    };
    const bounds = scroll.getBoundingClientRect();
    const actions = [...form.querySelectorAll('.sp-cfg-actions button')].map(button => {
      const r = button.getBoundingClientRect();
      return { text: button.textContent?.trim(), top: r.top, bottom: r.bottom, inView: r.left >= -1 && r.right <= innerWidth + 1
        && r.top >= Math.max(0, bounds.top) - 1 && r.bottom <= Math.min(innerHeight, bounds.bottom) + 1 };
    });
    return {
      width: innerWidth, height: innerHeight, docOverflow: document.documentElement.scrollWidth - innerWidth,
      formOverflow: form.scrollWidth - form.clientWidth, scrollOverflow: scroll.scrollWidth - scroll.clientWidth,
      leftToScroll: Math.max(0, scroll.scrollHeight - scroll.clientHeight - scroll.scrollTop),
      scrollTopEdge: bounds.top, scrollBottomEdge: bounds.bottom,
      scrollLeftEdge: bounds.left, scrollRightEdge: bounds.right, actions,
      endSpacing: [...(function* () {
        for (let node: Element | null = form; node && node !== scroll; node = node.parentElement) yield node;
      })()].map(node => {
        const style = getComputedStyle(node);
        return [node.id || node.tagName, style.marginBottom, style.paddingBottom];
      }),
      overflowing: [...form.querySelectorAll('input,button,.selectize-control')].flatMap(el => {
        const rect = el.getBoundingClientRect();
        return rect.right > form.getBoundingClientRect().right + 1
          ? [{ id: el.id || el.className, over: Math.round(rect.right - form.getBoundingClientRect().right) }] : [];
      }),
      samples: {
        securityPlaceholder: sample('#sel-mailsecurity + .selectize-control input', 'color', '::placeholder'),
        securityUnderline: sample('#sel-mailsecurity + .selectize-control .selectize-input', 'borderBottomColor'),
        recipientHint: sample('#mail_recipients-hint'),
        serverUnderline: sample('#mail_server', 'borderBottomColor'),
        recipientUnderline: sample('#mail_recipients + .selectize-control .selectize-input', 'borderBottomColor'),
        testText: sample('[data-onclick="config/mailCheck"]'),
      },
    };
  });
}

async function inspectLayout(page: Page, label: string) {
  const form = page.locator('#frmMail');
  const back = form.locator('#btnBack-mail');
  const testSend = form.locator('[data-onclick="config/mailCheck"]');
  const save = form.locator('button[type="submit"]');
  const reached: string[] = [];
  await form.locator('#mail_enabled').focus();
  for (let i = 0; i < 30; i++) {
    const active = await page.evaluate(() => {
      const el = document.activeElement as HTMLElement;
      return { id: el.id || el.getAttribute('data-onclick') || el.getAttribute('form') || el.tagName,
        focusVisible: el.matches(':focus-visible') };
    });
    reached.push(active.id);
    if (active.id === 'btnBack-mail') break;
    await page.keyboard.press('Tab');
  }
  await expect(back).toBeFocused();
  await page.keyboard.press('Shift+Tab');
  await expect(testSend).toBeFocused();
  await page.keyboard.press('Shift+Tab');
  await expect(save).toBeFocused();
  await back.focus();
  await page.keyboard.press('End');
  await page.waitForTimeout(450);
  const result = await metrics(page);
  await expect(back).toBeFocused();
  const focus = await back.evaluate(el => {
    const css = getComputedStyle(el);
    const width = Number.parseFloat(css.outlineWidth);
    const extent = Math.max(0, width + Number.parseFloat(css.outlineOffset));
    const { top, bottom, left, right } = el.getBoundingClientRect();
    return {
      visible: el.matches(':focus-visible'), width, style: css.outlineStyle,
      top: top - extent, bottom: bottom + extent, left: left - extent, right: right + extent,
    };
  });
  expect.soft(result.samples.securityPlaceholder, `${label} Security placeholder contrast`).toBeGreaterThanOrEqual(4.5);
  expect.soft(result.samples.recipientUnderline, `${label} Recipients underline contrast`).toBeGreaterThanOrEqual(3);
  expect.soft(result.leftToScroll, `${label} End reaches the scroll limit`).toBeLessThanOrEqual(1);
  expect.soft(result.actions[2].inView, `${label} End keeps focused Back in view`).toBe(true);
  expect.soft(focus.visible, `${label} Back shows keyboard focus`).toBe(true);
  expect.soft(focus.width, `${label} Back outline width`).toBeGreaterThan(0);
  expect.soft(focus.style, `${label} Back outline style`).not.toBe('none');
  expect.soft(
    focus.top >= Math.max(0, result.scrollTopEdge) &&
      focus.bottom <= Math.min(result.height, result.scrollBottomEdge) &&
      focus.left >= Math.max(0, result.scrollLeftEdge) &&
      focus.right <= Math.min(result.width, result.scrollRightEdge),
    `${label} End keeps the Back focus outline inside the scrollport`,
  ).toBe(true);
  const actionFocus = [];
  for (const [action, locator] of [['Test', testSend], ['Save', save]] as const) {
    await page.keyboard.press('Shift+Tab');
    await expect(locator).toBeFocused();
    await page.waitForTimeout(150);
    const actionPosition = await metrics(page);
    const inView = actionPosition.actions[action === 'Test' ? 1 : 0].inView;
    actionFocus.push({ action, inView });
    expect.soft(inView, `${label} Shift+Tab brings ${action} into view`).toBe(true);
  }
  console.log(`MAIL_BROWSER ${label} ${JSON.stringify({ ...result, reached, focus, actionFocus })}`);
}

async function inspectSecurityMenu(page: Page, label: string) {
  const control = page.locator('#sel-mailsecurity + .selectize-control');
  await control.locator('input').focus();
  await page.keyboard.press('ArrowDown');
  const menu = control.locator('.selectize-dropdown');
  await expect(menu).toBeVisible({ timeout: 5000 });
  const contents = await menu.locator('[data-selectable]').allTextContents();
  expect(contents).toContain('SSL');
  expect(contents).toContain('TLS');
  const width = await page.evaluate(() => innerWidth);
  const rect = (await menu.boundingBox())!;
  await page.keyboard.press('Escape');
  await expect(menu).not.toBeVisible();
  await expect(control.locator('input')).toBeFocused();
  console.log(`MAIL_MENU ${label} ${JSON.stringify({ width, left: rect.x, right: rect.x + rect.width })}`);
}

test('Mail layout, keyboard focus, contrast and scroll end in browser profiles', async ({ isolatedPage: { page } }) => {
  test.setTimeout(90_000);
  await openMail(page);
  const form = page.locator('#frmMail');
  const enable = form.locator('#mail_enabled');
  const auth = form.locator('#mail_auth_enabled');
  await expect(enable).not.toBeChecked();
  await expect(auth).not.toBeChecked();
  await expect(form.locator('#mail_requests_enabled')).toBeChecked();
  await expect(form.locator('#mail_user')).toBeEnabled();
  await enable.focus();
  await page.keyboard.press('Space');
  await expect(enable).toBeChecked();
  await auth.focus();
  await page.keyboard.press('Space');
  await expect(auth).toBeChecked();
  for (const mode of ['light', 'dark'] as const) {
    for (const width of [1440, 768, 390, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await theme(page, mode);
      await inspectLayout(page, `${mode}-${width}`);
      if (width === 320) await inspectSecurityMenu(page, `${mode}-${width}`);
    }
    for (const width of [1440, 320]) {
      await page.setViewportSize({ width, height: 900 });
      await theme(page, mode, true, true);
      await inspectLayout(page, `${mode}-${width}-forced-reduced`);
    }
    await theme(page, mode, false, true);
    await inspectLayout(page, `${mode}-320-reduced`);
  }
});

test('French Mail at narrow widths and actual Chromium browser zoom', async ({ baseURL, isolatedPage: { page } }) => {
  test.setTimeout(90_000);
  await openMail(page);
  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: app.sk.get(), csrf: app.config.CSRF };
  });
  const response = await page.request.post('/index.php?r=userSettingsGeneral/save', {
    headers: { 'X-CSRF': security.csrf },
    form: { userlang: 'fr_FR', usertheme: 'material-blue', sk: security.sk, isAjax: '1' },
  });
  expect((await response.json()).status).toBe('OK');

  const context = await chromium.launchPersistentContext('', {
    baseURL, locale: BROWSER_LOCALE, userAgent: FIXED_USER_AGENT, viewport: { width: 1280, height: 900 },
    executablePath: process.env.SP_UI_CHROMIUM_EXECUTABLE, serviceWorkers: 'block',
  });
  try {
    const page = await context.newPage();
    await openMail(page);
    await expect(page.locator('#mail_enabled-label')).toHaveText('Activer les notifications par courriel');
    for (const mode of ['light', 'dark'] as const) {
      await theme(page, mode);
      await page.setViewportSize({ width: 320, height: 900 });
      await inspectLayout(page, `fr-FR-${mode}-320`);
      await page.setViewportSize({ width: 1280, height: 900 });
      const settings = await context.newPage();
      await settings.goto('chrome://settings/appearance');
      try {
        for (const zoom of [2, 4]) {
          await settings.evaluate(value => (globalThis as any).chrome.settingsPrivate.setDefaultZoom(value), zoom);
          await page.bringToFront();
          await expect.poll(() => page.evaluate(() => innerWidth)).toBe(1280 / zoom);
          await inspectLayout(page, `fr-FR-${mode}-zoom-${zoom}`);
        }
      } finally {
        await settings.evaluate(() => (globalThis as any).chrome.settingsPrivate.setDefaultZoom(1));
        await settings.close();
      }
    }
  } finally {
    await context.close();
  }
});
