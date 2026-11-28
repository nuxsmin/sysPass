// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { expect, test } from '../ui/src/session';
import { ActionTracker } from '../ui/src/readiness';
import { FIXTURE } from '../ui/src/fixture';
import { loginThroughUi } from '../ui/src/login';
import { navigateTierBIndex, runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';
import { SEEDED_SHELL_CONTRACT } from '../ui/src/seeded-shell';

const indexCase = TIER_B_INDEX_CASES.accessManager;

test('management menus open aligned with their triggers', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    for (const [index, id] of [[TIER_B_INDEX_CASES.accessManager, 'tblUsers'], [TIER_B_INDEX_CASES.itemManager, 'tblItemPreset']] as const) {
      await runTierBIndex(page, tracker, session, index);
      const panelId = await page.locator(`#data-table-${id}`).locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
      await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
      for (const width of [320, 375, 400, 420, 440, 460, 480, 481, 768, 1440, 1876]) {
        await page.setViewportSize({ width, height: 900 });
        const trigger = page.locator(`#menu-${id}-menu-lower-right`);
        const menu = page.locator(`#menu-${id}-list`);
        await trigger.click();
        await expect(trigger).toHaveAttribute('aria-expanded', 'true');
        const buttonBox = await trigger.boundingBox();
        const menuBox = await menu.boundingBox();
        expect(buttonBox).not.toBeNull();
        expect(menuBox).not.toBeNull();
        const rightEdge = Math.abs((menuBox!.x + menuBox!.width) - (buttonBox!.x + buttonBox!.width));
        const leftEdge = Math.abs(menuBox!.x - buttonBox!.x);
        expect(Math.min(leftEdge, rightEdge), `${id} at ${width}px`).toBeLessThanOrEqual(8);
        expect(Math.abs(menuBox!.y - (buttonBox!.y + buttonBox!.height)), `${id} vertical placement at ${width}px`).toBeLessThanOrEqual(2);
        expect(menuBox!.x).toBeGreaterThanOrEqual(0);
        expect(menuBox!.x + menuBox!.width).toBeLessThanOrEqual(width);
        await trigger.click();
        await expect(trigger).toHaveAttribute('aria-expanded', 'false');
      }
    }
  } finally {
    tracker.dispose();
  }
});

test('user selection controls expose names and reflect partial selection', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, indexCase);
    const grid = page.locator('#data-table-tblUsers');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const header = grid.locator('thead input[type=checkbox]');
    const rows = grid.locator('tbody tr[data-item-id] input[type=checkbox]');
    expect(await rows.count()).toBeGreaterThan(1);
    await expect(header).toHaveAccessibleName(/.+/);
    await expect(rows.first()).toHaveAccessibleName(/.+/);
    const before = await header.locator('..').screenshot({ animations: 'disabled' });
    await rows.first().locator('..').click();
    await expect(header).toHaveJSProperty('indeterminate', true);
    expect(await header.locator('..').screenshot({ animations: 'disabled' })).not.toEqual(before);
    const trigger = page.locator('#menu-tblUsers-menu-lower-right');
    const bulkDelete = page.locator('ul[for="menu-tblUsers-menu-lower-right"] [data-selection]');
    await trigger.click();
    await bulkDelete.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await expect.poll(() => page.locator('#orrsDiag').evaluate((dialog) => dialog.contains(document.activeElement))).toBe(true);
    await page.locator('#orrsDiag #negative').click();
    await header.locator('..').click();
    await header.locator('..').click();
    await trigger.click();
    await bulkDelete.click();
    await expect(page.locator('#orrsDiag #alert-text')).not.toBeVisible();
    await header.locator('..').click();
    for (const checkbox of await rows.all()) await expect(checkbox).toBeChecked();
    await rows.first().locator('..').click();
    await expect(header).toHaveJSProperty('indeterminate', true);
  } finally {
    tracker.dispose();
  }
});

test('management menu restores focus when dismissed with Escape', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, indexCase);
    const grid = page.locator('#data-table-tblUsers');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const trigger = page.locator('#menu-tblUsers-menu-lower-right');
    await expect(trigger).toHaveAttribute('aria-haspopup', 'menu');
    await expect(trigger).toHaveAttribute('aria-controls', 'menu-tblUsers-list');
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('#menu-tblUsers-list')).toHaveAttribute('role', 'menu');
    await trigger.click();
    await expect(page.locator('ul[for="menu-tblUsers-menu-lower-right"]').locator('..')).toHaveClass(/is-visible/);
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');
    await trigger.press('ArrowDown');
    const item = page.locator('ul[for="menu-tblUsers-menu-lower-right"] .mdl-menu__item').first();
    await expect(item).toHaveAttribute('role', 'menuitem');
    await expect(item).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(trigger).toBeFocused();
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await trigger.click();
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');
    await page.locator('#tabsHeader').click();
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await trigger.click();
    await expect(trigger).toHaveAttribute('aria-expanded', 'true');
    await trigger.press('ArrowDown');
    await expect(item).toBeFocused();
    await page.keyboard.press('Enter');
    await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('#orrsDiag #alert-text')).not.toBeVisible();
    await expect(trigger).toBeFocused();
  } finally {
    tracker.dispose();
  }
});

test('user search filters the management table', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, indexCase);
    const grid = page.locator('#data-table-tblUsers');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const input = page.locator('#frmSearchUser input[name="search"]');
    await input.fill('E2E_Demo');
    const response = page.waitForResponse((res) => new URL(res.url()).searchParams.get('r') === 'user/search');
    await input.press('Enter');
    expect((await response).status()).toBe(200);
    await expect(grid.locator('tbody')).toContainText('E2E_Demo');
    await expect(grid.locator('tbody')).not.toContainText('E2E_Restricted');
    await expect(grid.locator('thead input[type=checkbox]')).toHaveAccessibleName(/.+/);
    await expect(grid.locator('tbody input[type=checkbox]').first()).toHaveAccessibleName(/.+/);
  } finally {
    tracker.dispose();
  }
});

test('search placeholder and keyboard focus remain perceptible', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, indexCase);
    const grid = page.locator('#data-table-tblUsers');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const input = page.locator('#frmSearchUser input[name="search"]');
    const ratio = await input.evaluate((element) => {
      const parse = (color: string) => (color.match(/[\d.]+/g) ?? []).map(Number);
      const foreground = parse(getComputedStyle(element, '::placeholder').color);
      let parent: Element | null = element;
      let background = [255, 255, 255, 1];
      while (parent) {
        const candidate = parse(getComputedStyle(parent).backgroundColor);
        if (candidate.length >= 3 && (candidate[3] ?? 1) === 1) { background = candidate; break; }
        parent = parent.parentElement;
      }
      const alpha = foreground[3] ?? 1;
      const linear = (value: number) => { value /= 255; return value <= 0.04045 ? value / 12.92 : ((value + 0.055) / 1.055) ** 2.4; };
      const luminance = (rgb: number[]) => 0.2126 * linear(rgb[0]!) + 0.7152 * linear(rgb[1]!) + 0.0722 * linear(rgb[2]!);
      const blended = [0, 1, 2].map((i) => foreground[i]! * alpha + background[i]! * (1 - alpha));
      const a = luminance(blended); const b = luminance(background);
      return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
    });
    expect(ratio, 'placeholder contrast').toBeGreaterThanOrEqual(4.5);
    await input.focus();
    await expect(input).toBeFocused();
    await expect(input.locator('xpath=ancestor::div[contains(concat(" ", normalize-space(@class), " "), " mdl-textfield ")][1]')).toHaveClass(/is-focused/);
  } finally {
    tracker.dispose();
  }
});

test('browser zoom exposes the management search', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, indexCase);
    await page.setViewportSize({ width: 1440, height: 900 });
    const initial = await page.evaluate(() => window.devicePixelRatio);
    for (let step = 0; step < 5; step++) await page.keyboard.press('Control+Shift+=');
    const zoom = (await page.evaluate(() => window.devicePixelRatio)) / initial;
    test.skip(zoom < 1.99, `headless Chromium did not apply browser zoom (measured ${zoom}x)`);
    expect(zoom).toBeCloseTo(2, 1);
    await expect(page.locator('.sp-management-tabs .mdl-tabs__panel.is-active input[name="search"]')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth)).toBe(false);
  } finally {
    tracker.dispose();
  }
});

test('management views remain usable at compact viewport widths', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    for (const [name, index] of [['users', TIER_B_INDEX_CASES.accessManager], ['items', TIER_B_INDEX_CASES.itemManager]] as const) {
      await runTierBIndex(page, tracker, session, index);
      const tableId = name === 'users' ? 'tblUsers' : 'tblItemPreset';
      const panel = page.locator(`#data-table-${tableId}`).locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const panelId = await panel.getAttribute('id');
      await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
      for (const width of [375, 768, 1440]) {
        await page.setViewportSize({ width, height: 900 });
        if (process.env.SP_UI_STABILIZATION_SCREENSHOTS === '1') {
          await page.screenshot({ path: `/tmp/syspass-stabilization/${name}-${width}.png` });
        }
        await expect(page.locator('.sp-management-tabs .mdl-tabs__panel.is-active input[name="search"]')).toHaveAccessibleName(/.+/);
        const overflow = await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth);
        expect(overflow, `${name} at ${width}px`).toBe(false);
      }
      await page.setViewportSize({ width: 1440, height: 900 });
      await page.evaluate(() => { document.body.style.zoom = '2'; });
      await expect(page.locator('.sp-management-tabs .mdl-tabs__panel.is-active input[name="search"]')).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth > document.documentElement.clientWidth), `${name} at 2x CSS zoom`).toBe(false);
      if (process.env.SP_UI_STABILIZATION_SCREENSHOTS === '1') {
        await page.screenshot({ path: `/tmp/syspass-stabilization/${name}-css-zoom-200.png` });
      }
      await page.evaluate(() => { document.body.style.zoom = ''; });
      if (name === 'items' && process.env.SP_UI_STABILIZATION_SCREENSHOTS === '1') {
        await page.locator('#menu-tblItemPreset-menu-lower-right').click();
        await expect(page.locator('ul[for="menu-tblItemPreset-menu-lower-right"] .mdl-menu__item').first()).toBeVisible();
        await page.screenshot({ path: '/tmp/syspass-stabilization/items-menu-1440.png', animations: 'disabled' });
      }
    }
  } finally {
    tracker.dispose();
  }
});

test('preset selection and zero priority use the real rendered table', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const response = await page.request.post('/index.php?r=itemPreset/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { type: 'session.timeout', user_id: String(FIXTURE.ids.users.admin), ip_address: '127.0.0.1', timeout: '300', priority: '0', sk: security.sk, isAjax: '1' },
    });
    expect((await response.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblItemPreset');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const row = grid.locator('tbody tr[data-item-id]').filter({ hasText: 'session.timeout' });
    await expect(row).toHaveCount(1);
    await expect(row.locator('td.cell-data').nth(4)).toHaveText('0');
    await expect(row.locator('td.cell-nodata i')).toHaveAccessibleName('No');
    await expect(row.locator('td.cell-nodata i')).toHaveClass(/sp-color-text--muted/);
    await expect(row.locator('td.cell-nodata i')).toHaveText('remove');
    await expect(row.locator('button.sp-row-action')).toHaveCount(2);
    for (const action of await row.locator('button.sp-row-action').all()) await expect(action).toHaveAccessibleName(/.+/);
    const actions = row.locator('button.sp-row-action');
    await actions.first().focus();
    await page.keyboard.press('Tab');
    await expect(actions.nth(1)).toBeFocused();
    const checkbox = row.locator('input[type=checkbox]');
    await checkbox.locator('..').click();
    await expect(row).toHaveClass(/is-selected/);
    await page.locator('#menu-tblItemPreset-menu-lower-right').click();
    await page.locator('ul[for="menu-tblItemPreset-menu-lower-right"] [data-selection]').click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    await page.locator('#orrsDiag #negative').click();
  } finally {
    tracker.dispose();
  }
});

test('Spanish selection labels are read from the compiled catalog', async ({ sessionPage: { page, context, session }, isolatedPage }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const translatedTracker = new ActionTracker(isolatedPage.page, isolatedPage.context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const response = await page.request.post('/index.php?r=userSettingsGeneral/save', {
      headers: { 'X-CSRF': security.csrf },
      form: { userlang: 'es_ES', usertheme: 'material-blue', sk: security.sk, isAjax: '1' },
    });
    expect((await response.json()).status).toBe('OK');
    const since = await loginThroughUi(isolatedPage.page, FIXTURE.credentials.admin);
    translatedTracker.setSessionEstablished(true);
    await translatedTracker.waitForReady(SEEDED_SHELL_CONTRACT, since);
    await navigateTierBIndex(isolatedPage.page, translatedTracker, TIER_B_INDEX_CASES.accessManager);
    const grid = isolatedPage.page.locator('#data-table-tblUsers');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await isolatedPage.page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    await expect(grid.locator('thead input[type=checkbox]')).toHaveAccessibleName('Seleccionar todas las filas');
    await expect(grid.locator('tbody input[type=checkbox]').first()).toHaveAccessibleName(/^Seleccionar fila:/);
  } finally {
    tracker.dispose();
    translatedTracker.dispose();
  }
});

for (const [locale, label, scope] of [
  ['ja_JP', 'いいえ', { user_id: String(FIXTURE.ids.users.admin) }],
  ['hu_HU', 'Nem', { user_id: String(FIXTURE.ids.users.demo) }],
  ['pl_PL', 'Nie', { user_id: String(FIXTURE.ids.users.restricted) }],
  ['pt_BR', 'Não', { user_group_id: String(FIXTURE.ids.groups.demo) }],
] as const) {
test(`${locale} preset state uses the compiled translation`, async ({ sessionPage: { page, context, session }, isolatedPage }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const translatedTracker = new ActionTracker(isolatedPage.page, isolatedPage.context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const created = await page.request.post('/index.php?r=itemPreset/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { type: 'account.private', ...scope, priority: '17', sk: security.sk, isAjax: '1' },
    });
    expect((await created.json()).status).toBe('OK');
    const preferences = await page.request.post('/index.php?r=userSettingsGeneral/save', {
      headers: { 'X-CSRF': security.csrf },
      form: { userlang: locale, usertheme: 'material-blue', sk: security.sk, isAjax: '1' },
    });
    expect((await preferences.json()).status).toBe('OK');
    const since = await loginThroughUi(isolatedPage.page, FIXTURE.credentials.admin);
    translatedTracker.setSessionEstablished(true);
    await translatedTracker.waitForReady(SEEDED_SHELL_CONTRACT, since);
    await navigateTierBIndex(isolatedPage.page, translatedTracker, TIER_B_INDEX_CASES.itemManager);
    const grid = isolatedPage.page.locator('#data-table-tblItemPreset');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await isolatedPage.page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    const stateIcons = grid.locator('tbody tr[data-item-id]').filter({ hasText: 'account.private' }).locator('td.cell-nodata i');
    await expect(stateIcons.first()).toHaveAccessibleName(label);
  } finally {
    tracker.dispose();
    translatedTracker.dispose();
  }
});
}

test('French preset menu fits narrow viewports', async ({ sessionPage: { page, context, session }, isolatedPage }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const translatedTracker = new ActionTracker(isolatedPage.page, isolatedPage.context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const preferences = await page.request.post('/index.php?r=userSettingsGeneral/save', {
      headers: { 'X-CSRF': security.csrf },
      form: { userlang: 'fr_FR', usertheme: 'material-blue', sk: security.sk, isAjax: '1' },
    });
    expect((await preferences.json()).status).toBe('OK');
    const since = await loginThroughUi(isolatedPage.page, FIXTURE.credentials.admin);
    translatedTracker.setSessionEstablished(true);
    await translatedTracker.waitForReady(SEEDED_SHELL_CONTRACT, since);
    await navigateTierBIndex(isolatedPage.page, translatedTracker, TIER_B_INDEX_CASES.itemManager);
    const grid = isolatedPage.page.locator('#data-table-tblItemPreset');
    const panelId = await grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]').getAttribute('id');
    await isolatedPage.page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
    for (const width of [320, 375, 400, 460, 480]) {
      await isolatedPage.page.setViewportSize({ width, height: 900 });
      const trigger = isolatedPage.page.locator('#menu-tblItemPreset-menu-lower-right');
      await trigger.click();
      await expect(trigger).toHaveAttribute('aria-expanded', 'true');
      const menu = isolatedPage.page.locator('#menu-tblItemPreset-list');
      const box = await menu.boundingBox();
      expect(box!.x, `French menu left edge at ${width}px`).toBeGreaterThanOrEqual(0);
      expect(box!.x + box!.width, `French menu right edge at ${width}px`).toBeLessThanOrEqual(width);
      for (const item of await menu.locator('[role="menuitem"]').all()) {
        expect(await item.evaluate((el) => el.scrollWidth <= el.clientWidth), `French menu text at ${width}px`).toBe(true);
      }
      await trigger.click();
      await expect(trigger).toHaveAttribute('aria-expanded', 'false');
    }
  } finally {
    tracker.dispose();
    translatedTracker.dispose();
  }
});
