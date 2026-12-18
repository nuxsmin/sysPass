// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
// Run only with the isolated UI runner and its synthetic fixture.

import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { openSeededShell, runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('sample settled and transitioning shared toasts', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
  } finally {
    tracker.dispose();
  }
  for (const [width, height] of [[360, 700], [320, 700], [390, 700], [768, 900], [1025, 800], [1280, 900], [1440, 900]]) {
    await page.setViewportSize({ width, height });
    for (const theme of ['light', 'dark']) {
      await page.emulateMedia({ colorScheme: theme });
      await page.evaluate(mode => (0, eval)('sysPassApp').theme.setAppearanceMode(mode), theme);
      await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', theme);
      const menu = page.locator('#users-menu-lower-right');
      const menuOpened = await menu.isVisible();
      const preferences = page.locator('#btnPrefs');
      if (menuOpened) {
        await menu.click();
        await expect(preferences).toBeVisible();
      }
      // Hovering a new toast interrupts its fade-in.
      await page.mouse.move(1, height / 2);
      const during = await page.evaluate(() => {
        (0, eval)('sysPassApp').msg.ok('Synthetic settings saved.');
        const home = document.querySelector('.sp-brand-home')!.getBoundingClientRect();
        return {
          opacity: Number(getComputedStyle(document.querySelector('.toast-success')!).opacity),
          home: !!document.elementFromPoint(home.x + home.width / 2, home.y + home.height / 2)?.closest('.sp-brand-home'),
        };
      });
      expect.soft(during.opacity).toBeLessThan(1);
      expect.soft(during.home).toBe(true);
      const success = page.locator('.toast-success').filter({ hasText: 'Synthetic settings saved.' });
      await expect(success).toHaveCSS('opacity', '1');
      const sample = await success.evaluate(toast => {
        const bounds = toast.getBoundingClientRect();
        const button = toast.querySelector<HTMLButtonElement>('.toast-close-button')!;
        const target = button.getBoundingClientRect();
        const controls = 'header button, #frmSearch #search, [for="users-menu-lower-right"] li, footer a, footer button';
        const blocked = [...document.querySelectorAll<HTMLElement>(controls)]
          .filter(element => {
            const rect = element.getBoundingClientRect();
            const style = getComputedStyle(element);
            if (!rect.width || !rect.height || style.visibility !== 'visible') return false;
            return Boolean(document.elementFromPoint(rect.x + rect.width / 2, rect.y + rect.height / 2)?.closest('#toast-container'));
          })
          .map(element => element.id || element.getAttribute('aria-label') || 'menu item');
        return {
          inside: bounds.top >= 0 && bounds.bottom <= innerHeight && bounds.left >= 0 && bounds.right <= innerWidth,
          closeInside: target.left >= bounds.left && target.right <= bounds.right
            && target.top >= bounds.top && target.bottom <= bounds.bottom,
          settled: getComputedStyle(toast).opacity,
          toast: { x: bounds.x, y: bounds.y, width: bounds.width, height: bounds.height },
          close: { width: target.width, height: target.height }, blocked,
        };
      });
      console.log(JSON.stringify({ width, theme, menuOpened, during, ...sample }));
      expect.soft(sample.blocked).toEqual([]);
      expect.soft(sample.inside).toBe(true);
      expect.soft(sample.closeInside).toBe(true);
      expect.soft(sample.close.width).toBeGreaterThanOrEqual(32);
      expect.soft(sample.close.height).toBeGreaterThanOrEqual(32);
      await success.locator('.toast-close-button').click();
      await expect(success).toHaveCount(0);
      if (menuOpened && await preferences.isVisible()) {
        await menu.click();
        await expect(preferences).toBeHidden();
      }
    }
  }
  await page.setViewportSize({ width: 320, height: 700 });
  await page.mouse.move(1, 350);
  await page.evaluate(() => (0, eval)('sysPassApp').msg.sticky('Synthetic persistent warning.'));
  const sticky = page.locator('.toast-warning').filter({ hasText: 'Synthetic persistent warning.' });
  await new Promise(resolve => setTimeout(resolve, 6200));
  await expect(sticky).toBeVisible();
  await page.locator('.sp-brand-home').click({ trial: true });
  await sticky.locator('.toast-close-button').click();
  await expect(sticky).toBeHidden();
});

test('render genuine Group Edit rejection and retry through the shared binder', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const groupId = FIXTURE.ids.groups.restricted;
  const readRoute = `userGroup/edit/${groupId}`;
  const saveRoute = `userGroup/saveEdit/${groupId}`;
  const form = page.locator('#box-popup #frmGroups');
  const name = form.locator('#name');
  const draft = 'Synthetic toast audit edit';
  const read = () => page.evaluate(async route => {
    const url = new URL('/index.php', window.location.origin);
    url.search = new URLSearchParams({ r: route, isAjax: '1' }).toString();
    const response = await fetch(url, {
      cache: 'no-store',
      headers: { 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF': (0, eval)('sysPassApp').config.CSRF },
    });
    const result = await response.json();
    const document = new DOMParser().parseFromString(result.data?.html ?? '', 'text/html');
    return {
      status: response.status, outcome: result.status,
      name: document.querySelector<HTMLInputElement>('#frmGroups #name')?.value,
      description: document.querySelector<HTMLInputElement>('#frmGroups #description')?.value,
    };
  }, readRoute);
  const submit = async () => {
    const response = page.waitForResponse(item => item.request().method() === 'POST' && new URL(item.url()).searchParams.get('r') === saveRoute);
    await page.locator('#box-popup button[form="frmGroups"]').click();
    return response;
  };

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblGroups');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    await grid.locator(`tr[data-item-id="${groupId}"] [data-action-route="userGroup/edit"]`).click();
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    const before = await read();
    expect(before).toMatchObject({ status: 200, outcome: 'OK' });
    expect(before.name).toBeTruthy();
    expect(before.description).not.toBe(draft);
    await name.fill('   ');
    await form.locator('#description').fill(draft);
    const rejected = await submit();
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toMatchObject({ status: 'ERROR', description: 'A group name is needed' });
    await expect(page.locator('.toast-error').filter({ hasText: 'A group name is needed' })).toBeVisible();
    await expect(form.locator('#description')).toHaveValue(draft);
    expect(await read()).toEqual(before);
    await name.fill(before.name!);
    const saved = await submit();
    expect(saved.status()).toBe(200);
    expect(await saved.json()).toMatchObject({ status: 'OK', description: 'Group updated' });
    await expect(page.locator('.toast-success').filter({ hasText: 'Group updated' })).toBeVisible();
    await expect(form).toBeHidden();
    expect(await read()).toEqual({ ...before, description: draft });
    console.log(JSON.stringify({ rejectionMs: rejected.request().timing().responseEnd, retryMs: saved.request().timing().responseEnd }));
  } finally {
    tracker.dispose();
  }
});
