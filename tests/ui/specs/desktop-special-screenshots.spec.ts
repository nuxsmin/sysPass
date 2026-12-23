// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { writeFile } from 'node:fs/promises';
import path from 'node:path';
import type { Page, Request } from '@playwright/test';

import { captureDesktopPair, desktopViewport as viewport } from '../src/desktop-screenshot';
import { DEMO_CREDENTIALS, FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const output = process.env.SP_UI_SCREENSHOT_DIR;
test.skip(!output || !path.isAbsolute(output), 'Set an absolute SP_UI_SCREENSHOT_DIR to capture the gallery');

function measureContrast(element: Element, channel: 'text' | 'outline' | 'border'): number {
  const style = getComputedStyle(element);
  const backgrounds = ['white'];
  const paintedLayers: string[] = [];
  for (let layer: Element | null = element; layer; layer = layer.parentElement) {
    paintedLayers.unshift(getComputedStyle(layer).backgroundColor);
  }
  backgrounds.push(...paintedLayers);
  const canvas = document.createElement('canvas').getContext('2d', { willReadFrequently: true })!;
  const luminance = (foreground?: string) => {
    canvas.clearRect(0, 0, 1, 1);
    for (const color of foreground ? [...backgrounds, foreground] : backgrounds) {
      canvas.fillStyle = color;
      canvas.fillRect(0, 0, 1, 1);
    }
    const [red, green, blue] = Array.from(canvas.getImageData(0, 0, 1, 1).data).map(value => {
      const channel = value / 255;
      return channel <= 0.04045 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * red! + 0.7152 * green! + 0.0722 * blue!;
  };
  const foreground = {
    text: style.color,
    outline: style.outlineColor,
    border: style.borderTopColor,
  }[channel];
  const colors = [luminance(), luminance(foreground)];
  return (Math.max(...colors) + 0.05) / (Math.min(...colors) + 0.05);
}

async function postAsAdmin(page: Page, route: string, fields: Record<string, string>, status = 'OK') {
  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
  });
  const response = await page.request.post(`/index.php?r=${route}`, {
    headers: { 'X-CSRF': security.csrf, 'X-Requested-With': 'XMLHttpRequest' },
    form: { ...fields, isAjax: '1', sk: security.sk },
  });
  expect(response.status(), route).toBe(200);
  expect((await response.json()).status, route).toBe(status);
}

async function writeManifest(name: string, images: string[]) {
  await writeFile(path.join(output!, `${name}.json`), JSON.stringify({ viewport, images }, null, 2) + '\n');
}

test('capture the public link manager and an active public account link', async ({
  sessionPage: { page, context, session },
  isolatedPage: { page: visitor },
}) => {
  test.setTimeout(120_000);
  await page.setViewportSize(viewport);
  await visitor.setViewportSize(viewport);
  const tracker = new ActionTracker(page, context, { sessionEstablished: session.authenticated });
  const images: string[] = [];

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
    await page.getByRole('tab', { name: 'Accounts', exact: true }).click();
    const accountsForm = page.locator('#frmAccounts');
    await expect(accountsForm).toBeVisible();
    await accountsForm.locator('#publiclinks_enabled-label').click();
    await expect(accountsForm.locator('#publiclinks_enabled')).toBeChecked();
    const save = page.waitForResponse(response => parseActionRoute(response.url()) === 'configAccount/save');
    await page.locator('button[form="frmAccounts"][type="submit"]').click();
    expect((await (await save).json()).status).toBe('OK');

    await postAsAdmin(page, `publicLink/saveCreateFromAccount/${FIXTURE.ids.accounts.parent}/0`, {});
    await page.goto(`/index.php?r=account/view/${FIXTURE.ids.accounts.parent}`);
    const link = page.locator('a[title="Public Link"]');
    await expect(link).toBeVisible();
    const linkRoute = new URL(await link.getAttribute('href') ?? '', page.url()).searchParams.get('r');
    expect(Boolean(linkRoute?.startsWith('account/viewLink/'))).toBe(true);

    const publicResponse = await visitor.goto(`/index.php?r=${linkRoute}`, { waitUntil: 'domcontentloaded' });
    expect(publicResponse?.status()).toBe(200);
    await expect(visitor.locator('#actions.public-link input#name')).toHaveValue(FIXTURE.names.parentAccount);
    images.push(...await captureDesktopPair(visitor, output!, 'public-account-link'));

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const linksGrid = page.locator('#data-table-tblLinks');
    const linksPanel = linksGrid.locator('xpath=ancestor::*[@role="tabpanel"][1]');
    const selectPublicLinks = async () => {
      const panelId = await linksPanel.getAttribute('id');
      await page.locator(`[data-tab-list] [aria-controls="${panelId}"]`).click();
    };
    await selectPublicLinks();
    const row = linksGrid.getByRole('row').filter({ hasText: FIXTURE.names.parentAccount });
    await expect(row).toBeVisible();
    const viewLink = row.getByRole('button', { name: 'View Link', exact: true });
    const renewLink = row.getByRole('button', { name: 'Renew Link', exact: true });
    const deleteLink = row.getByRole('button', { name: 'Delete Link', exact: true });
    const newLink = linksPanel.locator('[data-action-route="publicLink/create"]');
    const dialog = page.locator('#box-popup');
    await expect(row.locator('.sp-row-action')).toHaveCount(3);

    for (const appearance of ['light', 'dark'] as const) {
      for (const profile of ['desktop', 'narrow', 'zoom'] as const) {
        await page.setViewportSize(profile === 'narrow' ? { width: 390, height: 700 } : viewport);
        await page.evaluate(zoom => { document.documentElement.style.zoom = zoom ? '2' : ''; }, profile === 'zoom');
        await page.emulateMedia({
          colorScheme: appearance,
          forcedColors: profile === 'narrow' ? 'active' : 'none',
          reducedMotion: 'reduce',
        });
        await page.evaluate(mode => (0, eval)('sysPassApp').theme.setAppearanceMode(mode), appearance);
        if (profile === 'narrow') {
          expect(await page.evaluate(() => matchMedia('(forced-colors: active)').matches)).toBe(true);
          await expect(page.locator('body.sp-app')).toHaveAttribute('data-theme', appearance);
        } else {
          await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', appearance);
        }
        await viewLink.focus();
        await page.keyboard.press('Tab');
        await expect(renewLink).toBeFocused();
        await expect(renewLink).toHaveCSS('outline-style', 'solid');
        if (profile !== 'narrow') {
          for (const action of [viewLink, renewLink, deleteLink]) {
            const name = await action.getAttribute('aria-label');
            await expect.poll(() => action.evaluate(measureContrast, 'text' as const), {
              message: `${name} icon contrast in ${appearance}, ${profile}`,
            }).toBeGreaterThanOrEqual(3);
          }
          await expect.poll(() => renewLink.evaluate(measureContrast, 'outline' as const), {
            message: `Renew focus contrast in ${appearance}, ${profile}`,
          }).toBeGreaterThanOrEqual(3);
        }
        await page.keyboard.press('Tab');
        await expect(deleteLink).toBeFocused();
        let deletionRequested = false;
        const noteDeletion = (request: Request) => {
          if (parseActionRoute(request.url())?.startsWith('publicLink/delete')) {
            deletionRequested = true;
          }
        };
        page.on('request', noteDeletion);
        try {
          await page.keyboard.press('Enter');
          const confirmation = page.locator('#orrsDiag_content[role="dialog"]');
          const cancel = confirmation.locator('#negative');
          await expect(confirmation.locator('#alert-text')).not.toBeEmpty();
          await expect(cancel).toBeFocused();
          await page.keyboard.press('Tab');
          await expect(confirmation.locator('#positive')).toBeFocused();
          await page.keyboard.press('Shift+Tab');
          await page.keyboard.press('Enter');
          await expect(confirmation).toBeHidden();
          await expect(deleteLink).toBeFocused();
          expect(deletionRequested).toBe(false);
          await expect(row).toBeVisible();
        } finally {
          page.off('request', noteDeletion);
        }
        await page.keyboard.press('Shift+Tab');
        await page.keyboard.press('Shift+Tab');
        await expect(viewLink).toBeFocused();
        await page.keyboard.press('Enter');
        const close = dialog.getByRole('button', { name: 'Close', exact: true });
        await expect(dialog).toHaveAttribute('role', 'dialog');
        await expect(dialog).toHaveAccessibleName('View Link');
        await expect(dialog.locator('#accountId')).toBeDisabled();
        await expect(dialog.getByRole('checkbox', { name: 'Notify', exact: true })).toHaveCount(0);
        const notifyValue = dialog.locator('.sp-readonly-value');
        await expect(notifyValue).toBeVisible();
        await expect(notifyValue).toHaveText('No');
        await expect(dialog.getByRole('button', { name: 'Save', exact: true })).toHaveCount(0);
        await close.focus();
        await page.keyboard.press('Enter');
        await expect(dialog).toBeHidden();
        await expect(viewLink).toBeFocused();

        await newLink.click();
        await expect(dialog).toHaveAccessibleName('New Public Link');
        const account = dialog.getByRole('combobox', { name: 'Account', exact: true });
        await expect(account).toBeVisible();
        await account.focus();
        await page.keyboard.press('ArrowDown');
        await expect(account).toHaveAttribute('aria-expanded', 'true');
        const accountOption = dialog.getByRole('option', { name: new RegExp(FIXTURE.names.parentAccount) });
        await expect(accountOption).toBeVisible();
        if (profile !== 'narrow') {
          expect(await accountOption.evaluate(measureContrast, 'text' as const), `Account option contrast in ${appearance}`)
            .toBeGreaterThanOrEqual(4.5);
        }
        const notify = dialog.getByRole('checkbox', { name: 'Notify', exact: true });
        const notifyLabel = dialog.locator('label[for="notify"]');
        const notifyTrack = notifyLabel.locator('.mdl-switch__track');
        await expect(notifyLabel).toBeVisible();
        await expect(notify).toBeEnabled();
        if (profile !== 'narrow') {
          expect(await notifyTrack.evaluate(measureContrast, 'border' as const), `Unchecked Notify contrast in ${appearance}`)
            .toBeGreaterThanOrEqual(3);
        }
        await notify.focus();
        await expect(notify).toBeFocused();
        await page.keyboard.press('Space');
        await expect(notify).toBeChecked();
        if (profile !== 'narrow') {
          expect(await notifyTrack.evaluate(measureContrast, 'border' as const), `Checked Notify contrast in ${appearance}`)
            .toBeGreaterThanOrEqual(3);
        }
        await page.keyboard.press('Space');
        await expect(notify).not.toBeChecked();
        const saveLink = dialog.getByRole('button', { name: 'Save', exact: true });
        await expect(saveLink).toBeVisible();
        const title = dialog.locator('#public-link-dialog-title');
        if (profile !== 'narrow') {
          expect(await title.evaluate(measureContrast, 'text' as const), `Dialog title contrast in ${appearance}`)
            .toBeGreaterThanOrEqual(4.5);
          expect(await notifyLabel.evaluate(measureContrast, 'text' as const), `Notify label contrast in ${appearance}`)
            .toBeGreaterThanOrEqual(4.5);
          for (const control of [saveLink, close]) {
            expect(await control.locator('.material-icons').evaluate(measureContrast, 'text' as const))
              .toBeGreaterThanOrEqual(3);
          }
        }
        if (profile === 'narrow') {
          await title.evaluate(element => { element.textContent = 'Eine neue öffentliche Verknüpfung für dieses Konto erstellen'; });
          const titleBox = await title.boundingBox();
          const dialogBox = await dialog.boundingBox();
          expect(titleBox!.x + titleBox!.width).toBeLessThanOrEqual(dialogBox!.x + dialogBox!.width);
        }
        await dialog.getByRole('button', { name: 'Close', exact: true }).focus();
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
      }
    }

    await page.setViewportSize(viewport);
    await page.evaluate(() => { document.documentElement.style.zoom = ''; });
    await page.emulateMedia({ forcedColors: 'none' });
    images.push(...await captureDesktopPair(page, output!, 'access-manager/tabs/public-links-populated'));
    for (const action of ['view', 'create']) {
      const scope = action === 'create' ? linksPanel : row;
      await scope.locator(`[data-action-route="publicLink/${action}"]`).click();
      await expect(dialog.locator('#frmPublickLink')).toBeVisible();
      images.push(...await captureDesktopPair(page, output!, `access-manager/dialogs/public-link-${action}`));
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
    }

    await openSeededShell(page, tracker, session);
    await page.locator('#users-menu-lower-right').click();
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.userSettingsManager);
    const originalPreferences = await page.locator('#frmPreferences').evaluate(form => {
      const fields = [
        'userlang', 'usertheme', 'themeMode', 'resultsperpage', 'account_link', 'sort_views',
        'top_navbar', 'optional_actions', 'resultsascards', 'check_notifications', 'show_account_search_filters',
      ];
      const data = new FormData(form as HTMLFormElement);
      return Object.fromEntries(fields.flatMap(field => {
        const value = data.get(field);
        return typeof value === 'string' ? [[field, value]] : [];
      }));
    });
    await postAsAdmin(page, 'userSettingsGeneral/save', { ...originalPreferences, userlang: 'de_DE' });
    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
      await selectPublicLinks();
      await page.setViewportSize({ width: 390, height: 700 });
      for (const appearance of ['light', 'dark'] as const) {
        await page.emulateMedia({ colorScheme: appearance, reducedMotion: 'reduce' });
        await page.evaluate(mode => (0, eval)('sysPassApp').theme.setAppearanceMode(mode), appearance);
        await newLink.click();
        await expect(dialog).toBeVisible();
        await expect(dialog).toHaveAccessibleName('Neuer öffentlicher Link');
        const localizedAccount = dialog.getByRole('combobox', { name: 'Konto', exact: true });
        const localizedSave = dialog.getByRole('button', { name: 'Speichern', exact: true });
        await expect(localizedAccount).toBeVisible();
        await expect(dialog.getByRole('checkbox', { name: 'Benachrichtigen', exact: true })).toBeEnabled();
        await expect(localizedSave).toBeVisible();
        for (const control of [localizedAccount, localizedSave, dialog.locator('label[for="notify"]')]) {
          expect(await control.evaluate(element => {
            const bounds = element.getBoundingClientRect();
            const popup = element.closest('#box-popup')!.getBoundingClientRect();
            return bounds.left >= Math.max(0, popup.left) && bounds.right <= Math.min(innerWidth, popup.right);
          })).toBe(true);
        }
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
      }
    } finally {
      await postAsAdmin(page, 'userSettingsGeneral/save', originalPreferences);
    }

    await page.setViewportSize(viewport);
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await selectPublicLinks();
    await newLink.click();
    const notifyDraft = dialog.getByRole('checkbox', { name: 'Notify', exact: true });
    const accountDraft = dialog.locator('select[name="accountId"]');
    await expect(accountDraft).toHaveValue('');
    await notifyDraft.focus();
    await page.keyboard.press('Space');
    await expect(notifyDraft).toBeChecked();
    // Keep this deliberate application error after the shell readiness checks.
    const rejectedSave = page.waitForResponse(response =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === 'publicLink/saveCreate'
    );
    await dialog.getByRole('button', { name: 'Save', exact: true }).click();
    const response = await rejectedSave;
    expect(response.status()).toBe(200);
    expect(await response.json()).toMatchObject({ status: 'ERROR', description: 'An account is needed' });
    await expect(page.getByText('An account is needed', { exact: true })).toBeVisible();
    await expect(dialog).toBeVisible();
    await expect(notifyDraft).toBeChecked();
    await expect(accountDraft).toHaveValue('');
  } finally {
    tracker.dispose();
  }
  await writeManifest('public-links', images);
});

test('capture password reset request, confirmation and a valid token form', async ({
  sessionPage: { page, context, session },
  isolatedPage: { page: visitor },
}) => {
  test.setTimeout(120_000);
  await visitor.setViewportSize(viewport);
  const tracker = new ActionTracker(page, context, { sessionEstablished: session.authenticated });
  const images: string[] = [];

  try {
    await openSeededShell(page, tracker, session);
    await postAsAdmin(page, 'configMail/save', {
      mail_enabled: '1',
      mail_server: '127.0.0.1',
      mail_port: '1',
      mail_from: 'gallery@example.invalid',
    });

    await visitor.goto('/index.php?r=userPassReset');
    const request = visitor.locator('#frmPassReset');
    await expect(request).toBeVisible();
    images.push(...await captureDesktopPair(visitor, output!, 'password-reset-request'));
    // Unknown synthetic account exercises the public confirmation without sending mail.
    await request.locator('#login').fill('gallery-unlisted-user');
    await request.locator('#email').fill('gallery-unlisted-user@example.invalid');
    await request.locator('#btnRequest').click();
    await expect(visitor.locator('#reset-confirmation')).toBeVisible();
    images.push(...await captureDesktopPair(visitor, output!, 'password-reset-request-confirmation'));

    // Force the demo fixture through the real reset flow. The resulting email
    // can connect only to the closed loopback port configured above.
    await postAsAdmin(page, `user/saveEdit/${FIXTURE.ids.users.demo}`, {
      name: FIXTURE.names.demoProfile,
      login: DEMO_CREDENTIALS.login,
      email: 'gallery-reset@example.invalid',
      userprofile_id: String(FIXTURE.ids.profiles.demo),
      usergroup_id: String(FIXTURE.ids.groups.demo),
      changepass_enabled: '1',
    }, 'WARNING');

    await visitor.goto('/index.php?r=login/index');
    await visitor.waitForFunction(
      'typeof sysPassApp !== "undefined" && sysPassApp.config?.PKI?.AVAILABLE === true',
    );
    await visitor.locator('#user').fill(DEMO_CREDENTIALS.login);
    await visitor.locator('#pass').fill(DEMO_CREDENTIALS.password);
    await visitor.locator('#pass').press('Tab');
    await visitor.locator('#btnLogin').click();
    const reset = visitor.locator('#frmUserPassReset');
    await expect(reset).toBeVisible();
    // Compare validity as a boolean so failure output never prints the token.
    expect(/^[a-f0-9]{32}$/.test(await reset.locator('input[name="hash"]').inputValue())).toBe(true);
    images.push(...await captureDesktopPair(visitor, output!, 'password-reset-valid-link'));

    await visitor.waitForFunction(
      'typeof sysPassApp !== "undefined" && sysPassApp.config?.PKI?.AVAILABLE === true',
    );
    const replacement = 'Synthetic-gallery-reset-4bG!';
    await reset.locator('#password').fill(replacement);
    await reset.locator('#password_repeat').fill(replacement);
    await reset.locator('#password_repeat').press('Tab');
    const updated = visitor.waitForResponse(response => parseActionRoute(response.url()) === 'userPassReset/saveReset');
    await reset.locator('#btnChange').click();
    expect((await (await updated).json()).status).toBe('OK');
  } finally {
    tracker.dispose();
  }
  await writeManifest('password-reset', images);
});
