// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

test('linked account identifies its password source and hides password editing', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await page.goto(`/index.php?r=account/view/${FIXTURE.ids.accounts.child}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('.item-actions [data-onclick="account/editPass"]')).toHaveCount(0);
    await expect(page.locator('#password-source-account')).toHaveText(FIXTURE.names.parentAccount);
  } finally {
    tracker.dispose();
  }
});

const sourceId = FIXTURE.ids.accounts.parent;
const childId = FIXTURE.ids.accounts.child;
const exactRoute = (url: string) => new URL(url).searchParams.get('r')?.replace(/\/$/, '');

for (const mode of ['light', 'dark'] as const) {
  test(`linked row and password editor keyboard focus in ${mode}`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    try {
      await openSeededShell(page, tracker, session);
      if (mode === 'dark') {
        await page.locator('#users-menu-lower-right').click();
        await page.locator('#btnPrefs').click();
        const appearance = page.locator('#frmPreferences').getByRole('combobox', { name: 'Appearance', exact: true });
        await appearance.focus();
        if (await appearance.getAttribute('aria-expanded') === 'false') await appearance.press('ArrowDown');
        for (let step = 0; step < 3; step++) await appearance.press('ArrowUp');
        await appearance.press('ArrowDown');
        await appearance.press('ArrowDown');
        await appearance.press('Enter');
        await expect(page.locator('#settings-theme-mode')).toHaveValue('dark');
        const saved = page.waitForResponse(response => parseActionRoute(response.url()) === 'userSettingsGeneral/save');
        await page.locator('button[form="frmPreferences"]').click();
        expect((await (await saved).json()).status).toBe('OK');
      }

      await page.goto(`/index.php?r=account/view/${sourceId}`);
      await expect(page.locator('body.sp-app')).toHaveAttribute('data-theme', mode);
      const tab = page.locator('a[href="#linked-panel"]');
      await tab.focus();
      await tab.press('Enter');
      const row = page.locator('#linked-panel .mdl-list__item').first();
      for (const [action, name] of [['edit', 'Edit Account'], ['view', 'Account Details']] as const) {
        const control = row.locator(`[data-onclick="account/${action}"]`);
        await expect.soft(control).toHaveRole('button', { timeout: 500 });
        await expect.soft(control).toHaveAccessibleName(new RegExp(`^${name}: .+`), { timeout: 500 });
        expect.soft(await control.evaluate(node => (node as HTMLElement).tabIndex)).toBe(0);
        const ratio = await control.evaluate(node => {
          const icon = node.querySelector('.material-icons') ?? node;
          type Color = [number, number, number, number?];
          const color = (value: string): Color => {
            const [r, g, b, alpha = 1] = (value.match(/[\d.]+/g) ?? []).map(Number);
            if (r === undefined || g === undefined || b === undefined) throw new Error('Expected an RGB color');
            return [r, g, b, alpha];
          };
          const mix = (front: Color, back: Color, alpha: number): Color => {
            const blend = (i: 0 | 1 | 2) => back[i] * (1 - alpha) + front[i] * alpha;
            return [blend(0), blend(1), blend(2)];
          };
          const layers: Color[] = [];
          for (let element: Element | null = icon; element; element = element.parentElement) {
            layers.unshift(color(getComputedStyle(element).backgroundColor));
          }
          const background = layers.reduce((base, layer) => mix(layer, base, layer[3] ?? 1), [255, 255, 255]);
          const style = getComputedStyle(icon);
          const rgb = color(style.color);
          const foreground = mix(rgb, background, (rgb[3] ?? 1) * Number(style.opacity));
          const linear = (channel: number) => {
            const value = channel / 255;
            return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4;
          };
          const luminance = ([r, g, b]: Color) => 0.2126 * linear(r) + 0.7152 * linear(g) + 0.0722 * linear(b);
          const a = luminance(foreground);
          const b = luminance(background);
          return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        });
        expect.soft(ratio, `${mode} ${action} icon contrast`).toBeGreaterThanOrEqual(3);
      }
      if (await row.getByRole('button').count() === 2) {
        await page.setViewportSize({ width: 375, height: 900 });
        const edit = row.getByRole('button', { name: /^Edit Account:/ });
        const details = row.getByRole('button', { name: /^Account Details:/ });
        for (const control of [edit, details]) {
          expect(await control.evaluate(node => {
            const bounds = node.getBoundingClientRect();
            return bounds.left >= 0 && bounds.right <= window.innerWidth;
          })).toBe(true);
        }
        await edit.focus();
        await page.keyboard.press('Tab');
        await expect(details).toBeFocused();
        expect(await details.evaluate(node => node.matches(':focus-visible') && getComputedStyle(node).outlineStyle !== 'none')).toBe(true);
        const childSince = Date.now();
        const navigated = page.waitForResponse(response => exactRoute(response.url()) === `account/viewFragment/${childId}`);
        await page.keyboard.press('Enter');
        expect((await navigated).status()).toBe(200);
        await expect(page.locator('#password-source-account')).toHaveText(FIXTURE.names.parentAccount);
        await tracker.waitForActions(['accountFile/list', 'items/accountsUser'], childSince, Date.now() + 10_000);
        await tracker.waitForQuiet(childSince);
      }

      await page.setViewportSize({ width: 375, height: 900 });
      // Exercise Back with both direct-loaded and in-shell Account Details.
      if (mode === 'light') {
        await page.goto(`/index.php?r=account/view/${sourceId}`);
      } else {
        await openSeededShell(page, tracker, session);
        const source = page.locator('#search-rows .account-label', { hasText: FIXTURE.names.parentAccount })
          .locator('[data-onclick="account/view"]').first();
        const viewed = page.waitForResponse(response => exactRoute(response.url()) === `account/viewFragment/${sourceId}`);
        await source.click();
        expect((await viewed).status()).toBe(200);
      }
      const launcher = page.locator('.item-actions [data-onclick="account/editPass"]').first();
      await launcher.focus();
      const loaded = page.waitForResponse(response => exactRoute(response.url()) === `account/editPassFragment/${sourceId}`);
      await launcher.press('Enter');
      expect((await loaded).status()).toBe(200);
      const form = page.locator('#frmEditPass');
      const password = form.locator('input[name="password"]');
      const repeat = form.locator('input[name="password_repeat"]');
      const save = form.getByRole('button', { name: 'Save' });
      const draft = 'synthetic-only-account-draft';
      await password.fill(draft);
      await repeat.fill(draft);
      let serialized: [string | null, string | null] = [null, null];
      await page.route(url => exactRoute(url.href) === `account/saveEditPass/${sourceId}`, async request => {
        const fields = new URLSearchParams(request.request().postData() ?? '');
        serialized = [fields.get('password'), fields.get('password_repeat')];
        fields.set('password_repeat', '');
        await request.continue({ postData: fields.toString() });
      }, { times: 1 });
      const rejected = page.waitForResponse(response => exactRoute(response.url()) === `account/saveEditPass/${sourceId}`);
      await save.focus();
      await save.press('Enter');
      expect((await rejected).status()).toBe(400);
      await expect(page.locator('#toast-container .toast-error .toast-message').last()).toContainText('Passwords do not match');
      await expect(save).toBeEnabled();
      await expect.soft(save).toBeFocused({ timeout: 500 });
      expect(await password.inputValue() === serialized[0] && await repeat.inputValue() === serialized[1]).toBe(true);
      for (const input of [password, repeat]) {
        await expect(input).toHaveAttribute('type', 'password');
      }
      const back = page.waitForResponse(response => exactRoute(response.url()) === `account/viewFragment/${sourceId}`);
      await form.getByRole('button', { name: 'Back' }).click();
      expect((await back).status()).toBe(200);
      await expect(form).toHaveCount(0);
      await expect.soft(launcher).toBeFocused({ timeout: 500 });
    } finally {
      tracker.dispose();
    }
  });
}
