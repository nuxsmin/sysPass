// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Page, Request, Route } from '@playwright/test';

import { ADMIN_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { expect, test } from '../src/session';

const configRoute = (url: URL) => url.searchParams.get('r') === 'configGeneral/save';
const preferenceRoute = (url: URL) => url.searchParams.get('r') === 'userSettingsGeneral/save';

async function holdSave(page: Page, matches: (url: URL) => boolean, phase: 'request' | 'response' = 'response') {
  let release!: () => void;
  const held = new Promise<void>(resolve => { release = resolve; });
  let markDispatched!: () => void;
  const dispatched = new Promise<void>(resolve => { markDispatched = resolve; });
  let markSaved!: () => void;
  const savedOnServer = new Promise<void>(resolve => { markSaved = resolve; });
  let writes = 0;
  const handler = async (route: Route) => {
    if (++writes > 1) {
      await route.continue();
      return;
    }
    markDispatched();
    if (phase === 'request') {
      await held;
    }
    const saved = await route.fetch();
    markSaved();
    if (phase === 'response') {
      await held;
    }
    await route.fulfill({ response: saved });
  };
  await page.route(matches, handler);
  const response = page.waitForResponse(response => matches(new URL(response.url())));
  return {
    release, dispatched, savedOnServer,
    async checkSavedOnce() {
      expect((await (await response).json()).status).toBe('OK');
      expect(writes).toBe(1);
      await page.unroute(matches, handler);
    },
  };
}

function appearanceControls(page: Page) {
  const body = page.locator('body.sp-app');
  const userMenu = page.getByRole('button', { name: 'User menu' });
  const menuItems = page.locator('.mdl-menu__container ul[for="users-menu-lower-right"]');
  const globalMode = page.locator('#sel-site-theme-mode');
  const userMode = page.locator('#settings-theme-mode');
  const userPicker = page.locator('#frmPreferences').getByRole('combobox', { name: 'Appearance', exact: true });
  const configSave = page.locator('button[form="frmConfig"]');
  const userSave = page.locator('button[form="frmPreferences"]');
  const configStatus = page.locator('[data-appearance-save-status="frmConfig"]');
  const userStatus = page.locator('[data-appearance-save-status="frmPreferences"]');
  const globalPicker = page.locator('#frmConfig').getByRole('combobox', { name: 'Appearance', exact: true });
  const selectAppearance = async (picker: typeof globalPicker, firstMode: string, mode: string) => {
    const modes = [firstMode, 'light', 'dark', 'auto'];
    await expect(picker).toBeVisible();
    await picker.focus();
    await expect(picker).toBeFocused();
    if (await picker.getAttribute('aria-expanded') === 'false') {
      await picker.press('ArrowDown');
    }
    await expect(picker).toHaveAttribute('aria-expanded', 'true');
    for (let step = 1; step < modes.length; step++) {
      await picker.press('ArrowUp');
    }
    for (let step = 0; step < modes.indexOf(mode); step++) {
      await picker.press('ArrowDown');
    }
    await picker.press('Enter');
  };
  const selectGlobal = async (mode: 'default' | 'light' | 'dark' | 'auto') => {
    await selectAppearance(globalPicker, 'default', mode);
    await expect(globalMode).toHaveValue(mode);
  };
  const openUserMenu = async () => {
    await expect(menuItems).toBeAttached();
    if (!await menuItems.isVisible()) {
      await userMenu.click();
    }
    await expect(menuItems).toBeVisible();
  };
  const openPreferences = async () => {
    await openUserMenu();
    await page.locator('#btnPrefs').click();
    await expect(userPicker).toBeVisible();
  };
  const selectUser = async (mode: string) => {
    await selectAppearance(userPicker, '', mode);
    await expect(userMode).toHaveValue(mode);
  };
  const saveUser = async (mode: string) => {
    await selectUser(mode);
    const saved = page.waitForResponse(response => preferenceRoute(new URL(response.url())));
    await userSave.click();
    return (await (await saved).json()).status;
  };
  return {
    body, globalMode, userMode, configSave, userSave, configStatus, userStatus,
    selectGlobal, selectUser, userPicker, openUserMenu, openPreferences, saveUser, menuItems,
  };
}

test('site appearance applies globally and User Preferences can override or inherit it', async ({
  isolatedPage: { page },
}) => {
  await page.emulateMedia({ colorScheme: 'dark' });
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Boolean(sysPassApp.config.CSRF)");
  const {
    body, globalMode, userMode, configSave, userSave, configStatus, userStatus,
    selectGlobal, selectUser, userPicker, openUserMenu, openPreferences, saveUser, menuItems,
  } = appearanceControls(page);

  await expect(body).toHaveAttribute('data-theme', 'light');
  await expect(page.locator('#shell-theme-mode')).toHaveCount(0);

  const firstSave = await holdSave(page, configRoute, 'request');
  try {
    await page.locator('#btn-config').click();
    await selectGlobal('dark');
    await configSave.click();
    await firstSave.dispatched;
    await expect(configStatus).toHaveText('Saving settings…');
    await expect(configSave).toBeDisabled();
    await openPreferences();
    await expect(userStatus).toHaveText('Saving settings…');
    await expect(userSave).toBeDisabled();
    await page.locator('#btn-config').click();
    await expect(globalMode).toHaveValue('default');
    await expect(configStatus).toHaveText('Saving settings…');
    await expect(configSave).toBeDisabled();
    await configSave.press('Enter');
    await expect(configSave).toBeFocused();
    await expect(page.getByText('No changes', { exact: true })).toHaveCount(0);
    await expect(configStatus).toHaveText('Saving settings…');
    await selectGlobal('auto');
    await configSave.press('Enter');
  } finally {
    firstSave.release();
  }
  await expect(configStatus).toBeEmpty();
  await expect(configSave).toBeEnabled();
  await firstSave.checkSavedOnce();
  await expect(body).toHaveAttribute('data-theme', 'dark');
  await expect(body).toHaveCSS('color-scheme', 'dark');
  await expect(globalMode).toHaveValue('auto');

  await openPreferences();
  await expect(userMode).toHaveValue('');
  await page.route(preferenceRoute, route => route.fulfill({
    json: { status: 'ERROR', description: 'Appearance save rejected' },
  }));
  expect(await saveUser('light')).toBe('ERROR');
  await expect(page.getByText('Appearance save rejected')).toBeVisible();
  await expect(body).toHaveAttribute('data-theme', 'dark');
  await page.unroute(preferenceRoute);

  const personalSave = await holdSave(page, preferenceRoute);
  let documentRequests = 0;
  const countNavigation = (request: Request) => {
    if (request.isNavigationRequest() && request.frame() === page.mainFrame()) {
      documentRequests++;
    }
  };
  try {
    await selectUser('auto');
    await userSave.click();
    await personalSave.savedOnServer;
    await expect(userStatus).toHaveText('Saving settings…');
    await page.locator('#btn-config').click();
    await expect(configStatus).toHaveText('Saving settings…');
    await expect(configSave).toBeDisabled();
    await openPreferences();
    await expect(userMode).toHaveValue('auto');
    await page.locator('#resultsperpage').fill('37');
    await expect(userSave).toBeDisabled();
    await page.clock.install();
    page.on('request', countNavigation);
  } finally {
    personalSave.release();
  }
  await expect(userStatus).toBeEmpty();
  await personalSave.checkSavedOnce();
  await page.clock.fastForward(2500);
  await expect(page.locator('#resultsperpage')).toHaveValue('37');
  await expect(userSave).toBeEnabled();
  await expect(body).toHaveAttribute('data-theme', 'auto');
  expect(documentRequests).toBe(0);
  page.off('request', countNavigation);
  await page.emulateMedia({ colorScheme: 'light' });
  await expect(body).toHaveCSS('color-scheme', 'light');

  await openUserMenu();
  await menuItems.locator('[data-onclick="main/logout"]').click();
  await expect(page.locator('#frmLogin')).toBeVisible();
  await expect(body).toHaveAttribute('data-theme', 'dark');
  await expect(page.locator('.sp-auth-logo:visible')).toHaveAttribute('src', /syspass-stacked-reversed\.svg\?_v=2$/);
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await expect(body).toHaveAttribute('data-theme', 'auto');

  await openPreferences();
  expect(await saveUser('')).toBe('OK');
  await expect(body).toHaveAttribute('data-theme', 'dark');
  await expect(userPicker).toBeVisible();
  await page.locator('#btn-config').click();
  await selectGlobal('default');
  const reset = page.waitForResponse(response => configRoute(new URL(response.url())));
  await configSave.click();
  expect((await (await reset).json()).status).toBe('OK');
  await expect(body).toHaveAttribute('data-theme', 'light');
});

test('a Preferences form opened before commit updates its untouched Appearance and keeps its draft', async ({
  isolatedPage: { page },
}) => {
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Boolean(sysPassApp.config.CSRF)");
  const { body, openPreferences, selectUser, userMode, userPicker, userSave, userStatus } = appearanceControls(page);
  const resultsPerPage = page.locator('#resultsperpage');

  await openPreferences();
  const savedRows = await resultsPerPage.inputValue();
  const draftRows = String(Number(savedRows) + 6);
  const savedMode = await userMode.inputValue();
  const newMode = savedMode === 'dark' ? 'light' : 'dark';
  const firstSave = await holdSave(page, preferenceRoute, 'request');
  try {
    await selectUser(newMode);
    await userSave.click();
    await firstSave.dispatched;
    await page.locator('#btn-config').click();
    await expect(page.locator('#frmConfig')).toBeVisible();
    await openPreferences();
    await expect(userMode).toHaveValue(savedMode);
    await resultsPerPage.fill(draftRows);
    await expect(userStatus).toHaveText('Saving settings…');
    await expect(resultsPerPage).toBeFocused();
  } finally {
    firstSave.release();
  }
  await firstSave.checkSavedOnce();
  await expect(userStatus).toBeEmpty();
  await expect(body).toHaveAttribute('data-theme', newMode);
  await expect(userMode).toHaveValue(newMode);
  await expect(userPicker).toHaveAccessibleDescription(newMode === 'dark' ? 'Dark' : 'Light');
  await expect(resultsPerPage).toHaveValue(draftRows);
  await expect(resultsPerPage).toBeFocused();

  const saveDraft = page.waitForResponse(response => preferenceRoute(new URL(response.url())));
  const reloaded = page.waitForEvent('framenavigated', frame => frame === page.mainFrame());
  await userSave.click();
  expect(await (await saveDraft).json()).toMatchObject({ status: 'OK', data: { themeMode: newMode } });
  await reloaded;
  await expect(body).toHaveAttribute('data-theme', newMode);

  await openPreferences();
  await expect(resultsPerPage).toHaveValue(draftRows);
  await resultsPerPage.fill(savedRows);
  await selectUser(savedMode);
  const reset = page.waitForResponse(response => preferenceRoute(new URL(response.url())));
  const resetReload = page.waitForEvent('framenavigated', frame => frame === page.mainFrame());
  await userSave.click();
  const restored = await (await reset).json();
  expect(restored.status).toBe('OK');
  await resetReload;
  await expect(body).toHaveAttribute('data-theme', restored.data.themeMode);
});

test('refreshing General after saving retains a Backup draft, focus and scroll', async ({
  isolatedPage: { page },
}) => {
  await page.setViewportSize({ width: 1280, height: 640 });
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Boolean(sysPassApp.config.CSRF)");
  const { body, configSave, configStatus, selectGlobal } = appearanceControls(page);
  const generalTab = page.getByRole('tab', { name: 'General', exact: true });
  const backupTab = page.getByRole('tab', { name: 'Backup', exact: true });
  const backupDraft = page.locator('#frmExport input[name="exportPwd"]');
  const sessionTimeout = page.locator('#session_timeout');
  const form = page.locator('#frmConfig');
  const scroller = page.locator('.mdl-layout__content');

  await page.locator('#btn-config').click();
  const savedTimeout = await sessionTimeout.inputValue();
  await sessionTimeout.fill(String(Number(savedTimeout) + 300));
  await selectGlobal('dark');
  const save = await holdSave(page, configRoute);
  let scrollBefore: number;
  let retainedDraft: string;
  const refreshed = page.waitForResponse(response => {
    const url = new URL(response.url());
    return url.searchParams.get('r') === 'configManager/index' && response.request().method() === 'GET';
  });
  try {
    await configSave.click();
    await save.savedOnServer;
    await backupTab.click();
    await backupDraft.fill('unsaved-example');
    await generalTab.click();
    retainedDraft = await backupDraft.inputValue();
    await configSave.focus();
    await expect(configSave).toBeFocused();
    scrollBefore = await scroller.evaluate(element => {
      element.scrollTop -= 80;
      return element.scrollTop;
    });
    expect(scrollBefore).toBeGreaterThan(0);
    await form.evaluate(element => element.setAttribute('data-awaiting-refresh', ''));
  } finally {
    save.release();
  }
  await save.checkSavedOnce();
  expect((await refreshed).ok()).toBe(true);
  await expect(page.locator('#frmConfig[data-awaiting-refresh]')).toHaveCount(0);
  await expect(configStatus).toBeEmpty();
  await expect(generalTab).toHaveAttribute('aria-selected', 'true');
  await expect(configSave).toBeFocused();
  expect(await scroller.evaluate(element => element.scrollTop)).toBeCloseTo(scrollBefore!, 0);

  await backupTab.click();
  await expect(backupDraft).toHaveValue(retainedDraft!);
  await generalTab.click();
  await selectGlobal('default');
  await sessionTimeout.fill(savedTimeout);
  const reset = page.waitForResponse(response => configRoute(new URL(response.url())));
  await configSave.click();
  expect((await (await reset).json()).status).toBe('OK');
  await expect(body).toHaveAttribute('data-theme', 'light');
});

test('saving global appearance preserves an active Configuration tab and its draft', async ({
  isolatedPage: { page },
}) => {
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Boolean(sysPassApp.config.CSRF)");
  const { body, configSave, configStatus, selectGlobal } = appearanceControls(page);
  const accountsTab = page.getByRole('tab', { name: 'Accounts', exact: true });
  const accountsDraft = page.locator('#account_count');
  const sessionTimeout = page.locator('#session_timeout');

  await page.locator('#btn-config').click();
  const previousTimeout = await sessionTimeout.inputValue();
  await sessionTimeout.fill(String(Number(previousTimeout) + 300));
  await selectGlobal('dark');
  const save = await holdSave(page, configRoute);
  let configurationReads = 0;
  const countConfigurationRead = (request: Request) => {
    if (new URL(request.url()).searchParams.get('r') === 'configManager/index') {
      configurationReads++;
    }
  };
  try {
    await configSave.click();
    await save.savedOnServer;
    await accountsTab.click();
    await accountsDraft.fill('24');
    await expect(accountsDraft).toBeFocused();
    page.on('request', countConfigurationRead);
  } finally {
    save.release();
  }
  await expect(configStatus).toBeEmpty();
  await save.checkSavedOnce();
  await expect(body).toHaveAttribute('data-theme', 'dark');
  await expect(accountsTab).toHaveAttribute('aria-selected', 'true');
  await expect(accountsDraft).toHaveValue('24');
  await expect(accountsDraft).toBeFocused();
  expect(configurationReads).toBe(0);
  page.off('request', countConfigurationRead);

  await page.getByRole('tab', { name: 'General', exact: true }).click();
  await selectGlobal('default');
  await sessionTimeout.fill(previousTimeout);
  const reset = page.waitForResponse(response => configRoute(new URL(response.url())));
  await configSave.click();
  expect((await (await reset).json()).status).toBe('OK');
  await expect(body).toHaveAttribute('data-theme', 'light');
});

test('a late Preferences save only reloads when its original form is still current', async ({
  isolatedPage: { page },
}) => {
  await loginThroughUi(page, ADMIN_CREDENTIALS);
  await page.waitForFunction("typeof sysPassApp !== 'undefined' && Boolean(sysPassApp.config.CSRF)");
  const { openPreferences, userSave, userStatus } = appearanceControls(page);
  const resultsPerPage = page.locator('#resultsperpage');

  await openPreferences();
  const initialValue = await resultsPerPage.inputValue();
  const savedValue = String(Number(initialValue) + 6);
  const draftValue = String(Number(initialValue) + 12);
  await resultsPerPage.fill(savedValue);
  const save = await holdSave(page, preferenceRoute);
  try {
    await userSave.click();
    await save.savedOnServer;
    await page.locator('#btn-config').click();
    await openPreferences();
    await expect(resultsPerPage).toHaveValue(savedValue);
    await resultsPerPage.fill(draftValue);
    await expect(userSave).toBeDisabled();
    await page.clock.install();
  } finally {
    save.release();
  }
  await expect(userStatus).toBeEmpty();
  await save.checkSavedOnce();
  await page.clock.fastForward(2500);
  await expect(resultsPerPage).toHaveValue(draftValue);

  await resultsPerPage.fill(initialValue);
  const reset = page.waitForResponse(response => preferenceRoute(new URL(response.url())));
  const reloaded = page.waitForEvent('framenavigated', frame => frame === page.mainFrame());
  await userSave.click();
  expect((await (await reset).json()).status).toBe('OK');
  await expect(userStatus).toBeEmpty();
  await page.clock.fastForward(2500);
  await reloaded;
  await expect(page.locator('#frmSearch')).toBeVisible();
});
