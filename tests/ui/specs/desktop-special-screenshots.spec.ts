// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { writeFile } from 'node:fs/promises';
import path from 'node:path';
import type { Page } from '@playwright/test';

import { captureDesktopPair, desktopViewport as viewport } from '../src/desktop-screenshot';
import { DEMO_CREDENTIALS, FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell, runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const output = process.env.SP_UI_SCREENSHOT_DIR;
test.skip(!output || !path.isAbsolute(output), 'Set an absolute SP_UI_SCREENSHOT_DIR to capture the gallery');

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
    const panelId = await linksGrid.locator('xpath=ancestor::*[@role="tabpanel"][1]').getAttribute('id');
    await page.locator(`[data-tab-list] [aria-controls="${panelId}"]`).click();
    const row = linksGrid.getByRole('row').filter({ hasText: FIXTURE.names.parentAccount });
    await expect(row).toBeVisible();
    images.push(...await captureDesktopPair(page, output!, 'access-manager/tabs/public-links-populated'));
    for (const action of ['view', 'edit', 'create']) {
      const scope = action === 'create' ? page.locator(`[id="${panelId}"]`) : row;
      if (action === 'edit') {
        // The edit renderer has a route but the grid offers View and Renew.
        // Use the ordinary modal loader with the selected row's item ID.
        await row.locator('[data-action-route="publicLink/view"]').evaluate(control => {
          const app = (0, eval)('sysPassApp');
          const $control = (0, eval)('jQuery')(control);
          const route = $control.data('action-route');
          try {
            $control.data('action-route', 'publicLink/edit');
            app.actions.appMgmt.show($control);
          } finally {
            $control.data('action-route', route);
          }
        });
      } else {
        await scope.locator(`[data-action-route="publicLink/${action}"]`).click();
      }
      const dialog = page.locator('#box-popup');
      await expect(dialog.locator('#frmPublickLink')).toBeVisible();
      images.push(...await captureDesktopPair(page, output!, `access-manager/dialogs/public-link-${action}`));
      await page.keyboard.press('Escape');
      await expect(dialog).toBeHidden();
    }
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
