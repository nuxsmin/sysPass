// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { mkdir, writeFile } from 'node:fs/promises';
import path from 'node:path';
import type { Locator, Page } from '@playwright/test';

import { captureDesktopPair, captureToastPairs, desktopViewport as viewport, signedOutViews } from '../src/desktop-screenshot';
import { ADMIN_CREDENTIALS, FIXTURE, RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

const output = process.env.SP_UI_SCREENSHOT_DIR;
const key = (label: string) => label.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '');

async function seedManagementRows(page: Page) {
  const { sk, csrf } = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: app.sk.get() as string, csrf: app.config.CSRF as string };
  });
  const create = async (route: string, fields: Record<string, string>) => {
    const response = await page.request.post(`/index.php?r=${route}`, {
      headers: { 'X-CSRF': csrf },
      form: { ...fields, isAjax: '1', sk },
    });
    expect(response.status(), route).toBe(200);
    expect((await response.json()).status, route).toBe('OK');
  };
  await create('notification/saveCreate', {
    notification_type: 'Reminder',
    notification_component: 'Account review',
    notification_description: 'Review access to the sample accounts.',
    notification_user: String(FIXTURE.ids.users.admin),
  });
  await create('authToken/saveCreate', {
    users: String(FIXTURE.ids.users.admin),
    actions: '2', // Account search, which does not require the Master Password.
    pass: '',
  });
  const fieldForm = await page.request.get(
    `/index.php?r=customField/create&isAjax=1&sk=${encodeURIComponent(sk)}`,
  );
  const { data } = await fieldForm.json();
  const { type, module } = await page.evaluate((html: string) => {
    const form = new DOMParser().parseFromString(html, 'text/html');
    return {
      type: form.querySelector<HTMLOptionElement>('#sel-type option[value]:not([value=""])')?.value,
      module: form.querySelector<HTMLOptionElement>('#sel-module option[value]:not([value=""])')?.value,
    };
  }, data.html);
  expect(type && module, 'Custom field form options').toBeTruthy();
  await create('customField/saveCreate', {
    name: 'Support reference', type: type!, module: module!, help: 'Reference for the service desk.',
  });
}

function gallery(page: Page) {
  const images: string[] = [];
  const failed: string[] = [];

  async function capture(name: string, marker: Locator) {
    await expect(marker).toBeVisible();
    images.push(...await captureDesktopPair(page, output!, name));
  }

  async function section(name: string, run: () => Promise<void>) {
    try {
      await test.step(name, run);
    } catch (error) {
      console.error(`Screenshot section failed: ${name}\n${error instanceof Error ? error.message : String(error)}`);
      failed.push(name);
    }
  }

  async function visit(route: string, status = 200) {
    const response = await page.goto(`/index.php?r=${route}`);
    expect(response?.status(), route).toBe(status);
  }

  async function tabs(name: string, scope: Locator) {
    const links = scope.locator('[role="tab"][aria-controls]:visible, .mdl-tabs__tab[href^="#"]:visible');
    for (const tab of await links.all()) {
      const label = key(await tab.innerText());
      const panelId = await tab.getAttribute('aria-controls') ?? (await tab.getAttribute('href'))?.slice(1);
      if (!panelId || !label) {
        throw new Error(`Tab without a panel or label in ${name}`);
      }
      await tab.click();
      await capture(`${name}/tabs/${label}`, scope.locator(`[id="${panelId}"]`));
    }
  }

  async function dialogs(name: string, scope: Locator) {
    // These handlers open forms or details. Submit and confirmation actions
    // are intentionally handled outside this list.
    const controls = scope.locator(
      '[data-onclick="appMgmt/show"][data-action-route]:visible, ' +
      '[data-onclick="notification/show"][data-action-route]:visible, ' +
      '[data-onclick="file/view"][data-action-route]:visible',
    );
    const routes = new Set<string>();
    for (const control of await controls.all()) {
      const route = (await control.getAttribute('data-action-route')) ?? '';
      if (!/^[a-z]+\/(?:create|view|edit|editPass|show|bulkEdit)(?:\/[a-z.]+)?$/i.test(route) || routes.has(route)) {
        continue;
      }
      routes.add(route);
      await control.click();
      const popup = page.locator('#box-popup');
      await capture(`${name}/dialogs/${route}`, popup);
      await tabs(`${name}/dialogs/${route}`, popup);
      await popup.locator('.btn-popup-close:visible').first().click();
      await expect(popup).toBeHidden();
    }
  }

  async function finish(name: string) {
    await mkdir(output!, { recursive: true });
    await writeFile(path.join(output!, `${name}.json`), JSON.stringify({ viewport, images, failed }, null, 2) + '\n');
    expect(failed, 'Screenshot sections that failed').toEqual([]);
  }

  async function toasts() {
    images.push(...await captureToastPairs(page, output!));
  }

  return { capture, section, visit, tabs, dialogs, toasts, finish };
}

test.skip(!output || !path.isAbsolute(output), 'Set an absolute SP_UI_SCREENSHOT_DIR to capture the gallery');

test('capture signed-out views', async ({ isolatedPage: { page } }) => {
  test.setTimeout(120_000);
  await page.setViewportSize(viewport);
  const { capture, section, visit, finish } = gallery(page);
  for (const [name, route, selector] of signedOutViews) {
    await section(name, async () => {
      await visit(route);
      await capture(name, page.locator(selector).first());
    });
  }
  await finish('signed-out');
});

test('capture administrator views and toast categories', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(600_000);
  await page.setViewportSize(viewport);
  const { capture, section, visit, tabs, dialogs, toasts, finish } = gallery(page);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const content = page.locator('#content');

  try {
    await openSeededShell(page, tracker, session);
    await section('account-search', async () => {
      await capture('account-search', page.locator('#search-rows'));
      await page.locator('#users-menu-lower-right').click();
      await capture('account-search/user-menu', page.locator('#btnPrefs'));
      await page.keyboard.press('Escape');
    });
    await section('management-fixtures', () => seedManagementRows(page));
    await section('toasts', toasts);
    await section('account-password-dialog', async () => {
      await page.locator('#search-rows button[data-action-route="account/viewPass"]:visible').first().click();
      const popup = page.locator('#box-popup');
      await capture('account-search/password-dialog', popup.locator('.dialog-pass-text').first());
    });

    for (const [name, route, marker] of [
      ['account-details', `account/view/${FIXTURE.ids.accounts.child}`, '#frmAccount'],
      ['account-edit', `account/edit/${FIXTURE.ids.accounts.child}`, '#frmAccount'],
      ['account-create', 'account/create', '#frmAccount'],
      ['account-copy', `account/copy/${FIXTURE.ids.accounts.child}`, '#frmAccount'],
      ['account-request-access', `account/requestAccess/${FIXTURE.ids.accounts.child}`, '#frmRequestModify'],
      ['account-password-edit', `account/editPass/${FIXTURE.ids.accounts.child}`, '#frmEditPass'],
    ] as const) {
      await section(name, async () => {
        await visit(route);
        await capture(name, page.locator(marker));
        await tabs(name, content);
        if (name === 'account-details') {
          await content.locator('a[href="#file-panel"]').click();
          await expect(content.locator('#list-account-files')).toContainText(FIXTURE.names.childFile);
          await dialogs(`${name}/files`, content.locator('#list-account-files'));
        }
      });
    }

    await section('linked-accounts', async () => {
      await visit(`account/view/${FIXTURE.ids.accounts.parent}`);
      await content.locator('a[href="#linked-panel"]').click();
      await expect(content.locator('#linked-panel')).toContainText(FIXTURE.names.childAccount);
      await capture('account-details/tabs/linked-accounts', content.locator('#linked-panel'));
    });

    await section('account-history', async () => {
      const id = FIXTURE.ids.accounts.child;
      await visit(`account/edit/${id}`);
      await page.locator('#notes').fill('Updated service desk reference for this synthetic account.');
      const saved = page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).searchParams.get('r') === `account/saveEdit/${id}`);
      await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
      expect((await (await saved).json()).status).toBe('OK');
      await visit(`account/view/${id}`);
      await page.locator('#history_id + .selectize-control input').click();
      const historyOption = page.locator('.selectize-dropdown:visible [data-selectable][data-value]').first();
      await expect(historyOption).toBeVisible();
      const historyId = await historyOption.getAttribute('data-value');
      expect(historyId).toMatch(/^\d+$/);
      await visit(`account/viewHistory/${historyId}`);
      await capture('account-history', page.locator('#frmAccount'));
      await tabs('account-history', content);
    });

    for (const [name, index] of Object.entries(TIER_B_INDEX_CASES)) {
      await section(name, async () => {
        await visit('index');
        await expect(page.locator('#search-rows')).toBeVisible();
        if (name === 'userSettingsManager') {
          await page.locator('#users-menu-lower-right').click();
        }
        await navigateTierBIndex(page, tracker, index);
        const viewName = key(name.replace(/[A-Z]/g, letter => `-${letter}`));
        await capture(viewName, content);
        const tabLinks = content.locator('[data-tab-list] [role="tab"]:visible');
        for (const tab of await tabLinks.all()) {
          const panelId = await tab.getAttribute('aria-controls');
          await tab.click();
          await expect(tab).toHaveAttribute('aria-selected', 'true');
          const panel = content.locator(`[id="${panelId}"]`);
          const nameForTab = `${viewName}/tabs/${key(await tab.innerText())}`;
          await capture(nameForTab, panel);
          await dialogs(nameForTab, panel);
          if (await panel.locator('#data-table-tblItemPreset').count()) {
            const menu = panel.locator('#menu-tblItemPreset-menu-lower-right');
            const items = panel.locator('#menu-tblItemPreset-list [data-action-route^="itemPreset/create/"]');
            await expect(items).toHaveCount(4);
            for (const [index, item] of (await items.all()).entries()) {
              await menu.click();
              if (index === 0) {
                await capture(`${nameForTab}/actions-menu`, item);
              }
              const route = await item.getAttribute('data-action-route');
              await item.click();
              const popup = page.locator('#box-popup');
              await capture(`${nameForTab}/dialogs/${route}`, popup.locator('#frmItemPreset'));
              await popup.locator('.btn-popup-close:visible').first().click();
              await expect(popup).toBeHidden();
            }
          }
        }
        if (!(await tabLinks.count())) {
          await dialogs(viewName, content);
        }
      });
    }
    await section('account-search-cards', async () => {
      await visit('index');
      await expect(page.locator('#search-rows')).toBeVisible();
      await page.locator('#users-menu-lower-right').click();
      await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.userSettingsManager);
      await page.locator('label[for="resultsascards"]').click();
      const saved = page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).searchParams.get('r') === 'userSettingsGeneral/save');
      const reloaded = page.waitForEvent('framenavigated', frame => frame === page.mainFrame());
      await page.locator('button[form="frmPreferences"]').click();
      expect((await (await saved).json()).status).toBe('OK');
      await reloaded;
      await capture('account-search/cards', page.locator('#search-rows .account-label').first());
    });
  } finally {
    tracker.dispose();
  }
  await finish('administrator');
});

test('capture restricted account search', async ({ isolatedPage: { page } }) => {
  await page.setViewportSize(viewport);
  const { capture, section, visit, finish } = gallery(page);
  await section('restricted-account-search', async () => {
    await loginThroughUi(page, RESTRICTED_CREDENTIALS);
    await capture('restricted/account-search', page.locator('#search-rows'));
  });
  await section('restricted-account-details', async () => {
    await visit(`account/view/${FIXTURE.ids.accounts.child}`);
    await capture('restricted/account-details', page.locator('#frmAccount'));
  });
  await section('access-denied', async () => {
    await visit('account/create', 403);
    await capture('restricted/access-denied', page.locator('.sp-access-denied'));
  });
  await finish('restricted');
});
