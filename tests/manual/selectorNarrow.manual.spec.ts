// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Locator, Page } from '@playwright/test';
import { loginThroughUi } from '../ui/src/login';
import { SEEDED_SHELL_CONTRACT } from '../ui/src/seeded-shell';
import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

async function openPanel(page: Page, grid: Locator) {
  const panel = grid.locator('xpath=ancestor::*[@role="tabpanel"][1]');
  const id = await panel.getAttribute('id');
  await page.locator(`[role="tab"][aria-controls="${id}"]`).click();
  return panel;
}

async function addLongFrenchOptions(account: Locator) {
  await account.evaluate(element => {
    const { selectize } = element as HTMLSelectElement & {
      selectize: { addOption(option: { id: string; name: string }): void };
    };
    for (let index = 1; index <= 16; index++) {
      selectize.addOption({
        id: String(9000 + index),
        name: `Équipe de coordination des opérations et de la maintenance — dossier synthétique ${index}`,
      });
    }
  });
}

async function measure(dialog: Locator, id: string, nextControl: Locator, longList = false) {
  const select = dialog.locator(`#${id}`);
  if (longList) await addLongFrenchOptions(select);
  const wrapper = dialog.locator(`#${id} + .selectize-control`);
  const control = wrapper.locator('.selectize-input');
  const dropdown = wrapper.locator('.selectize-dropdown');
  await expect(control).toBeVisible();
  await control.scrollIntoViewIfNeeded();
  const nextBefore = (await nextControl.boundingBox())!;
  if (!(await dropdown.isVisible())) await control.click();
  await expect(dropdown).toBeVisible();
  const list = dropdown.locator('.selectize-dropdown-content');
  await expect(list.locator('[data-selectable]').first()).toBeVisible();
  const nextAfter = (await nextControl.boundingBox())!;
  const listBox = (await dropdown.boundingBox())!;
  const field = (await control.boundingBox())!;
  const overlap = Math.max(0, Math.min(listBox.y + listBox.height, nextAfter.y + nextAfter.height) - Math.max(listBox.y, nextAfter.y));
  const overlapWidth = Math.max(0, Math.min(listBox.x + listBox.width, nextAfter.x + nextAfter.width) - Math.max(listBox.x, nextAfter.x));
  const round = (pixels: number) => Math.round(pixels * 10) / 10;

  const geometry = {
    dropdownPosition: await dropdown.evaluate(element => getComputedStyle(element).position),
    fieldWidth: round(field.width),
    listWidth: round(listBox.width),
    leftEdgeOffset: round(listBox.x - field.x),
    nextControlShift: round(nextAfter.y - nextBefore.y),
    nextControlOverlapHeight: overlapWidth > 0 ? round(overlap) : 0,
    nextControlOverlapWidth: overlap > 0 ? round(overlapWidth) : 0,
    listWithinViewportWidth: listBox.x >= -1 && listBox.x + listBox.width <= dialog.page().viewportSize()!.width + 1,
  };
  const lastFrenchOption = list.locator('[data-value="9016"]');
  if (longList) {
    await expect(list.locator('[data-selectable]')).toHaveCount(17);
    expect(await list.evaluate(element => element.scrollHeight > element.clientHeight)).toBe(true);
    expect(await lastFrenchOption.evaluate(element => element.scrollWidth - element.clientWidth)).toBe(0);
    await lastFrenchOption.click();
    await expect(select).toHaveValue('9016');
    expect(await control.evaluate(element => element.scrollWidth - element.clientWidth)).toBe(0);
  } else {
    await list.locator('[data-selectable][data-value]:not([data-value=""])').first().click();
  }
  await expect(dropdown).toBeHidden();
  await expect(dialog).toBeVisible();
  expect(Boolean(await select.inputValue())).toBe(true);
  await nextControl.scrollIntoViewIfNeeded();
  await expect(nextControl).toBeInViewport({ ratio: 0.99 });
  return geometry;
}

async function checkDialogs(page: Page, french: boolean) {
  const tokens = page.locator('#data-table-tblTokens');
  const links = page.locator('#data-table-tblLinks');
  const dialog = page.locator('#box-popup');
  const scenarios = [
    { name: 'Create Authorization', grid: tokens, route: 'authToken/create' },
    { name: 'Edit Authorization', grid: tokens, route: 'authToken/edit' },
    { name: 'New Public Link', grid: links, route: 'publicLink/create' },
  ];
  for (const mode of ['light', 'dark']) {
    await page.evaluate(appearance => (0, eval)('sysPassApp').theme.setAppearanceMode(appearance), mode);
    await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', mode);
    for (const width of [390, 320]) {
      await page.setViewportSize({ width, height: 640 });
      for (const scenario of scenarios) {
        const panel = await openPanel(page, scenario.grid);
        const launcher = panel.locator(`[data-action-route="${scenario.route}"]`);
        await expect(launcher).toHaveCount(1);
        const request = page.waitForResponse(response => {
          const route = parseActionRoute(response.url());
          return response.request().method() === 'GET' &&
            (route === scenario.route || route?.startsWith(scenario.route + '/')) === true;
        });
        await launcher.click();
        const response = await request;
        const envelope = (await response.json()).status;
        expect(response.status()).toBe(200);
        expect(envelope).toBe('OK');
        await expect(dialog).toBeVisible();
        await dialog.evaluate(() => document.fonts.ready.then(() => undefined));
        const account = scenario.grid === links;
        const save = dialog.locator(`button[form="${account ? 'frmPublickLink' : 'frmTokens'}"]`);
        await expect(save).toHaveJSProperty('type', 'submit');
        const password = dialog.locator('input[type="password"]');
        const next = account ? dialog.locator('label[for="notify"]') : password;
        if (!account) {
          await expect(password).toHaveCount(1);
          await password.scrollIntoViewIfNeeded();
        }
        const userSelector = account ? null : await measure(dialog, 'selUsers',
          dialog.locator('#selActions + .selectize-control .selectize-input'));
        const metrics = {
          dialogOverflow: await dialog.evaluate(element => element.scrollWidth - element.clientWidth),
          userSelector,
          selector: await measure(dialog, account ? 'accountId' : 'selActions', next, account && french),
        };
        await save.scrollIntoViewIfNeeded();
        await expect(save).toBeInViewport({ ratio: 0.99 });
        const passwordWidth = account ? null : Math.round((await password.boundingBox())!.width);
        console.log(JSON.stringify({ dialog: scenario.name, locale: french ? 'fr' : 'en', mode, width, status: response.status(), envelope,
          responseMs: Math.round(response.request().timing().responseEnd), passwordWidth, ...metrics }));
        const label = `${scenario.name}, ${french ? 'French' : 'English'}, ${mode}, ${width} px`;
        expect.soft(metrics.dialogOverflow, `${label}: dialog horizontal overflow`).toBe(0);
        for (const selector of [metrics.userSelector, metrics.selector]) {
          if (selector === null) continue;
          expect.soft(selector.listWithinViewportWidth, `${label}: dropdown within viewport`).toBe(true);
          expect.soft(selector.nextControlOverlapHeight, `${label}: dropdown overlap`).toBe(0);
        }
        await dialog.locator(':scope > h2 .btn-popup-close').click();
        await expect(dialog).toHaveCount(0);
      }
    }
  }
}

test('compare selector layout in Create Authorization, Edit Authorization and New Public Link', async ({
  sessionPage: { page, context, session }, isolatedPage: { page: frenchPage, context: frenchContext },
}) => {
  test.setTimeout(110_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: session.authenticated });
  const frenchTracker = new ActionTracker(frenchPage, frenchContext, { sessionEstablished: false });
  try {
    // Access Management exposes Public Links only after the disposable site enables them.
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
    await page.getByRole('tab', { name: 'Accounts', exact: true }).click();
    const accountsForm = page.locator('#frmAccounts');
    const publicLinksEnabled = accountsForm.locator('#publiclinks_enabled');
    if (!(await publicLinksEnabled.isChecked())) {
      await accountsForm.locator('#publiclinks_enabled-label').click();
      await expect(publicLinksEnabled).toBeChecked();
      const saved = page.waitForResponse(response => parseActionRoute(response.url()) === 'configAccount/save');
      await page.locator('button[form="frmAccounts"][type="submit"]').click();
      const response = await saved;
      expect(response.status()).toBe(200);
      expect((await response.json()).status).toBe('OK');
    }
    // Prepare the same non-key-dependent synthetic authorization as the existing write fixture.
    const seeded = await page.evaluate(async (userId) => {
      const app = (0, eval)('sysPassApp');
      const response = await fetch('/index.php?r=authToken/saveCreate', {
        method: 'POST',
        headers: { 'X-CSRF': app.config.CSRF },
        body: new URLSearchParams({ users: String(userId), actions: '2', pass: '', sk: app.sk.get(), isAjax: '1' }),
      });
      return { http: response.status, envelope: (await response.json()).status };
    }, FIXTURE.ids.users.admin);
    expect(seeded).toEqual({ http: 200, envelope: 'OK' });
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.accessManager);
    await checkDialogs(page, false);

    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const preferences = await page.request.post('/index.php?r=userSettingsGeneral/save', {
      headers: { 'X-CSRF': security.csrf },
      form: { userlang: 'fr_FR', usertheme: 'material-blue', sk: security.sk, isAjax: '1' },
    });
    expect(preferences.status()).toBe(200);
    expect((await preferences.json()).status).toBe('OK');

    const since = await loginThroughUi(frenchPage, FIXTURE.credentials.admin);
    frenchTracker.setSessionEstablished(true);
    await frenchTracker.waitForReady(SEEDED_SHELL_CONTRACT, since);
    await expect(frenchPage.locator('html')).toHaveAttribute('lang', /^fr/i);
    await navigateTierBIndex(frenchPage, frenchTracker, TIER_B_INDEX_CASES.accessManager);
    await checkDialogs(frenchPage, true);
  } finally {
    tracker.dispose();
    frenchTracker.dispose();
  }
});
