// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import path from 'node:path';
import { mkdirSync } from 'node:fs';
import type { Request } from '@playwright/test';
import { validateCreateEnvelope } from '../src/account-create-contract';
import { accountCreateContract } from '../src/contracts';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

test('Back leaves a directly loaded new account page', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
    await page.locator('#name').fill('Synthetic cancelled account');
    await page.locator('.item-actions button.btn-back').click();
    await expect(page).toHaveURL(/\/index\.php$/);
    await expect(page.locator('#frmAccount')).toHaveCount(0);
  } finally {
    tracker.dispose();
  }
});

test('inline Category Save keeps the dialog and account draft after a duplicate-name rejection', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const duplicateName = FIXTURE.names.category;
  const description = 'Synthetic rejected category description';
  const draftName = 'Synthetic account draft';
  const isSave = (request: Request) =>
    request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === 'category/saveCreate';
  let saves = 0;
  let categoryRefreshes = 0;
  const recordRequest = (request: Request) => {
    if (isSave(request)) saves++;
    if (request.method() === 'GET' && parseActionRoute(request.url()) === 'items/categories') categoryRefreshes++;
  };

  try {
    await openSeededShell(page, tracker, session);
    await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
    const account = page.locator('#frmAccount');
    await account.locator('[name="name"]').fill(draftName);
    const category = account.locator('#category_id');
    const categoryInput = account.locator('#category_id + .selectize-control input');
    await categoryInput.fill(duplicateName);
    await page.locator('.selectize-dropdown:visible').getByText(duplicateName, { exact: true }).click();
    await expect(category).toHaveValue(String(FIXTURE.ids.categories.primary));

    await account.locator('[data-onclick="appMgmt/show"][data-item-route="items/categories"]').click();
    const dialog = page.locator('#box-popup #frmCategories');
    await expect(dialog).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(dialog).toHaveAttribute('data-action-route', 'category/saveCreate');
    await dialog.locator('[name="name"]').fill(duplicateName);
    await dialog.locator('[name="description"]').fill(description);
    await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));

    page.on('request', recordRequest);
    const submittedAt = Date.now();
    const save = page.locator('#box-popup button[form="frmCategories"]');
    const [rejected] = await Promise.all([
      page.waitForResponse(response => isSave(response.request())),
      save.click(),
    ]);
    const payload = new URLSearchParams(rejected.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([duplicateName]);
    expect(payload.getAll('description')).toEqual([description]);
    expect(rejected.status()).toBe(400);
    const error = await rejected.json();
    expect(error).toEqual({ status: 'ERROR', description: 'Duplicated category', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(error.description);
    await tracker.waitForQuiet(submittedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('[name="name"]')).toHaveValue(duplicateName);
    await expect(dialog.locator('[name="description"]')).toHaveValue(description);
    await expect(save).toBeEnabled();
    await expect(account.locator('[name="name"]')).toHaveValue(draftName);
    await expect(category).toHaveValue(String(FIXTURE.ids.categories.primary));
    expect(saves).toBe(1);
    expect(categoryRefreshes).toBe(0);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
  }
});

test('new account layout and controls', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(120_000);
  let tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await page.setViewportSize({ width: 1440, height: 900 });
    await openSeededShell(page, tracker, session);
    await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#frmAccount input[name="password"]')).toBeVisible();
    const captureDir = process.env.SP_ACCOUNT_CAPTURE_DIR;
    if (captureDir) {
      for (const width of [1440, 375]) {
        await page.setViewportSize({ width, height: 900 });
        await page.screenshot({
          path: path.join(captureDir, `${process.env.SP_ACCOUNT_CAPTURE_PREFIX}-${width}.png`),
          fullPage: true,
          animations: 'disabled',
          mask: [page.locator('input[name="password"], input[name="password_repeat"]')],
        });
      }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    const password = page.locator('#frmAccount input[name="password"]');
    const toggle = page.locator('#account-panel button.showpass');
    const options = page.locator('#account-panel button[id^="menu-password-"]');
    await page.locator('#name').focus();
    await page.keyboard.press('Tab');
    await expect(page.locator('#client_id + .selectize-control input')).toBeFocused();
    expect(await page.evaluate(() => document.activeElement?.matches(':focus-visible'))).toBe(true);
    await page.keyboard.press('Tab');
    await expect(page.locator('button.btn-add-select[data-item-dst="client_id"]')).toBeFocused();
    await expect(toggle).toHaveAccessibleName(/\S/);
    await expect(options).toHaveAccessibleName(/\S/);
    await toggle.focus();
    await page.keyboard.press('Enter');
    await expect(password).toHaveAttribute('type', 'text');
    await page.keyboard.press('Enter');
    await expect(password).toHaveAttribute('type', 'password');
    for (const [dest, kind] of [['client_id', 'client'], ['category_id', 'category'], ['tags', 'tag']] as const) {
      const add = page.locator(`button.btn-add-select[data-item-dst="${dest}"]`);
      await add.focus();
      const openedCategory = kind === 'category' ? page.waitForResponse(response =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'category/create') : null;
      await page.keyboard.press('Enter');
      await expect(page.locator('#box-popup')).toBeVisible();
      if (openedCategory) {
        const response = await openedCategory;
        expect(response.status()).toBe(200);
        expect((await response.json()).status).toBe('OK');
        await expect(page.locator('#box-popup #frmCategories')).toHaveAttribute('data-action-route', 'category/saveCreate');
      }
      const itemName = `Synthetic ${kind} ${Date.now()}`;
      await page.locator('#box-popup input[name="name"]').fill(itemName);
      const saved = page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).searchParams.get('r') === `${kind}/saveCreate`);
      await page.locator('#box-popup .action-in-box button').click();
      expect((await (await saved).json()).status).toBe('OK');
      await expect(page.locator('#box-popup')).toHaveCount(0);
      await expect.poll(() => page.locator(`#${dest}`).evaluate((element, name) => {
        const select = element as HTMLSelectElement & { selectize?: { options: Record<string, { name: string }> } };
        return Object.values(select.selectize?.options ?? {}).some(option => option.name === name);
      }, itemName)).toBe(true);
      const control = page.locator(`#${dest} + .selectize-control input`);
      await control.fill(itemName);
      await page.locator('.selectize-dropdown:visible').getByText(itemName, { exact: true }).click();
      await expect(page.locator(`#${dest} + .selectize-control .item`).filter({ hasText: itemName })).toBeVisible();
    }
    const parent = page.locator('#parent_account_id + .selectize-control input');
    await parent.fill(FIXTURE.names.parentAccount);
    await expect(page.locator('.selectize-dropdown').getByText(FIXTURE.names.parentAccount)).toBeVisible();
    await page.locator('.selectize-dropdown').getByText(FIXTURE.names.parentAccount).click();
    await expect(page.locator('#parent_account_id')).toHaveValue(String(FIXTURE.ids.accounts.parent));
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get() as string, csrf: app.config.CSRF as string };
    });
    const definition = await page.request.get(`/index.php?r=customField/create&sk=${encodeURIComponent(security.sk)}&isAjax=1`);
    const definitionBody = await definition.json();
    const choices = await page.evaluate((html: string) => {
      const doc = new DOMParser().parseFromString(html, 'text/html');
      const find = (selector: string, text: RegExp) => Array.from(doc.querySelectorAll<HTMLOptionElement>(`${selector} option`)).find(option => text.test(option.textContent ?? ''))?.value;
      const type = Array.from(doc.querySelectorAll<HTMLOptionElement>('#sel-type option')).find(option => Number(option.value) > 0)?.value;
      return { type, module: find('#sel-module', /account/i) };
    }, definitionBody.data.html);
    expect(choices.type).toBeTruthy();
    expect(choices.module).toBeTruthy();
    const created = await page.request.post('/index.php?r=customField/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: {
        name: 'Synthetic visual field',
        type: choices.type!,
        module: choices.module!,
        help: 'Synthetic custom field help',
        encrypted: '1',
        sk: security.sk,
        isAjax: '1',
      },
    });
    expect((await created.json()).status).toBe('OK');
    await page.reload({ waitUntil: 'domcontentloaded' });
    await page.locator('a[href="#customfield-panel"]').click();
    const custom = page.locator('#customfield-panel input[name^="customfield["]');
    await expect(custom).toBeVisible();
    await custom.fill('synthetic value');
    await page.locator('a[href="#permission-panel"]').click();
    await expect(page.locator('#other_users_view + .selectize-control')).toBeVisible();
    for (const [id, name] of [
      ['other_users_view', 'Users - View'], ['other_users_edit', 'Users - Edit'],
      ['other_usergroups_view', 'Groups - View'], ['other_usergroups_edit', 'Groups - Edit'],
      ['owner_id', 'Owner'], ['main_usergroup_id', 'Main Group'],
    ] as const) {
      await expect(page.locator(`#${id}-selectized`)).toHaveAccessibleName(name);
    }
    for (const id of ['private_enabled', 'private_group_enabled']) {
      await expect(page.locator(`#${id}`)).toHaveAccessibleName(/Private/);
    }
    const reviewDir = process.env.SP_ACCOUNT_REVIEW_DIR;
    if (reviewDir) mkdirSync(reviewDir, { recursive: true });
    for (const width of [375, 768, 1440, 720]) {
      await page.setViewportSize({ width, height: 900 });
      for (const panel of ['customfield', 'permission']) {
        await page.locator(`a[href="#${panel}-panel"]`).click();
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `${panel} at ${width}px`).toBe(true);
        await expect(page.locator(`#${panel}-panel td.descField`).first()).toBeVisible();
        const borderWidths = await page.locator(`#${panel}-panel td.descField`).evaluateAll(nodes =>
          nodes.map(node => getComputedStyle(node).borderRightWidth));
        expect(borderWidths.every(bw => bw === '0px'), `${panel} descField border-right at ${width}px: ${JSON.stringify(borderWidths)}`).toBe(true);
        if (panel === 'permission') {
          await expect(page.locator('label[for="owner_id-selectized"]')).toBeVisible();
          await expect(page.locator('label[for="main_usergroup_id-selectized"]')).toBeVisible();
        }
        if (reviewDir) {
          await page.locator(`#${panel}-panel`).screenshot({
            path: path.join(reviewDir, `after-${panel}-${width}.png`), animations: 'disabled',
            mask: [page.locator(`#${panel}-panel input`), page.locator(`#${panel}-panel textarea`)],
          });
        }
      }
    }
    const labels = page.locator('#permission-panel .tag-list-box > label');
    const originalLabels = await labels.allTextContents();
    await labels.evaluateAll(nodes => nodes.forEach(node => { node.textContent = 'Long translated access permission label for a user or group'; }));
    for (const width of [375, 768, 1440, 720]) {
      await page.setViewportSize({ width, height: 900 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `long permission labels at ${width}px`).toBe(true);
    }
    await labels.evaluateAll((nodes, originals) => nodes.forEach((node, i) => { node.textContent = originals[i] ?? null; }), originalLabels);
    await page.locator('a[href="#customfield-panel"]').click();
    const customDescription = page.locator('#customfield-panel td.descField').first();
    const originalDescriptionHtml = await customDescription.innerHTML();
    await customDescription.evaluate(node => { node.textContent = 'A long translated custom field description for a synthetic account'; });
    for (const width of [375, 768, 1440, 720]) {
      await page.setViewportSize({ width, height: 900 });
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `long custom field label at ${width}px`).toBe(true);
    }
    await customDescription.evaluate((node, original) => { node.innerHTML = original; }, originalDescriptionHtml);
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.locator('a[href="#customfield-panel"]').click();
    await expect(custom).toHaveValue('synthetic value');
    await page.locator('a[href="#account-panel"]').click();
    await page.setViewportSize({ width: 720, height: 900 }); // 1440 CSS pixels at 200% reflow
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.locator('#account-panel td.descField').evaluateAll((nodes) => {
      nodes.forEach(node => {
        const label = node.querySelector('label') ?? node;
        label.textContent = 'Long translated account field label';
      });
    });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    expect(await page.locator('#account-panel td.descField').evaluateAll((nodes) => nodes.every((node) => node.scrollWidth <= node.clientWidth + 1))).toBe(true);
    const save = page.locator('.item-actions button[type="submit"][form="frmAccount"]');
    await expect(save).toBeVisible();
    await page.locator('#name').fill(`Synthetic custom field account ${Date.now()}`);
    for (const [selector, value] of [['#client_id', FIXTURE.ids.clients.primary], ['#category_id', FIXTURE.ids.categories.primary]] as const) {
      await page.locator(selector).evaluate((element, id) => {
        (element as HTMLSelectElement & { selectize: { setValue(value: string): void } }).selectize.setValue(String(id));
      }, value);
    }
    await page.locator('#frmAccount input[name="password"]').fill('Synthetic!Password42');
    await page.locator('#frmAccount input[name="password_repeat"]').fill('Synthetic!Password42');
    const response = page.waitForResponse(result => result.request().method() === 'POST'
      && new URL(result.url()).searchParams.get('r') === 'account/saveCreate');
    await save.click();
    const envelope = validateCreateEnvelope(await (await response).json());
    expect(envelope.ok).toBe(true);
    if (!envelope.ok) throw new Error(envelope.message);
    await page.goto(`/index.php?r=account/edit/${envelope.itemId}`, { waitUntil: 'domcontentloaded' });
    await page.locator('a[href="#customfield-panel"]').click();
    await expect(page.locator('#customfield-panel input[name^="customfield["]')).toHaveValue('synthetic value');

    await page.goto(`/index.php?r=account/view/${envelope.itemId}`, { waitUntil: 'domcontentloaded' });
    await page.setViewportSize({ width: 1440, height: 900 });
    for (const panel of ['customfield', 'permission', 'detail'] as const) {
      const tab = page.locator(`a[href="#${panel}-panel"]`);
      await tab.focus();
      await page.keyboard.press('Enter');
      await expect(page.locator(`#${panel}-panel`)).toHaveClass(/is-active/);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `view ${panel} at 1440px`).toBe(true);

      const desktopLayout = await page.locator(`#${panel}-panel`).evaluate((panelEl) => {
        const rows = Array.from(panelEl.querySelectorAll('table.data > tbody > tr'));
        return rows.map((row) => {
          const desc = row.querySelector('td.descField') as HTMLElement | null;
          const val = row.querySelector('td.valField') as HTMLElement | null;
          const descStyle = desc ? getComputedStyle(desc) : null;
          const descRect = desc?.getBoundingClientRect();
          const valRect = val?.getBoundingClientRect();
          return {
            borderRightWidth: descStyle?.borderRightWidth ?? null,
            textAlign: descStyle?.textAlign ?? null,
            alignedSideBySide: Boolean(descRect && valRect && descRect.right <= valRect.left + 1),
          };
        });
      });
      expect(desktopLayout.length).toBeGreaterThan(0);
      for (const row of desktopLayout) {
        expect(row.borderRightWidth, `view ${panel} desktop borderRightWidth`).toBe('0px');
        expect(row.textAlign, `view ${panel} desktop label alignment`).toBe('right');
        expect(row.alignedSideBySide, `view ${panel} label/value side-by-side`).toBe(true);
      }

      if (panel === 'customfield') {
        await expect(page.locator('#customfield-panel td.descField i.sp-color-text--success')).toBeVisible();
        const helpSummary = page.locator('#customfield-panel details.custom-field-help summary');
        await expect(helpSummary).toBeVisible();
        await helpSummary.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#customfield-panel details.custom-field-help > div')).toBeVisible();
        await page.keyboard.press('Enter');
      }

      if (panel === 'permission') {
        const permGroups = page.locator('#permission-panel .account-permissions .tag-list-box');
        await expect(permGroups).toHaveCount(4);
      }

      if (panel === 'detail') {
        await expect(page.locator('#detail-panel td.valField.sp-tabular').first()).toBeVisible();
      }
    }

    await page.setViewportSize({ width: 375, height: 900 });
    for (const panel of ['customfield', 'permission', 'detail'] as const) {
      await page.locator(`a[href="#${panel}-panel"]`).click();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth), `view ${panel} at 375px`).toBe(true);
      if (panel === 'detail') {
        await expect(page.locator('#detail-panel td.descField').first()).toBeHidden();
        await expect(page.locator('#detail-panel td.valField .lowres-title').first()).toBeVisible();
      } else {
        await expect(page.locator(`#${panel}-panel td.descField`).first()).toBeVisible();
        const mobileBorder = await page.locator(`#${panel}-panel td.descField`).first().evaluate(node => getComputedStyle(node).borderRightWidth);
        expect(mobileBorder).toBe('0px');
      }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    tracker.dispose();
    tracker = new ActionTracker(page, context, { sessionEstablished: false });
    await openSeededShell(page, tracker, session);
    const contract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
    tracker.setContract(contract);
    const since = Date.now();
    await page.locator('.btn-menu[data-route="account/create"]').first().click();
    await tracker.waitForReady(contract, since);
    await page.locator('#name').fill('Synthetic cancelled account');
    let saveRequests = 0;
    page.on('request', request => {
      if (request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === 'account/saveCreate') saveRequests++;
    });
    const back = page.locator('.item-actions button.btn-back');
    await expect(back).toBeVisible();
    await back.click();
    await expect(page.locator('#frmAccount')).toHaveCount(0);
    expect(saveRequests).toBe(0);
  } finally {
    tracker.dispose();
  }
});

test('inline Category open shows the rejection and keeps the account draft', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const matchesCreate = (url: URL) => parseActionRoute(url.href) === 'category/create';
  const message = 'Synthetic inline Category open error';
  const error = { status: 'ERROR', description: message, data: null };
  let opens = 0;
  let refreshes = 0;
  let saves = 0;
  const recordRequest = (request: Request) => {
    const action = parseActionRoute(request.url());
    if (request.method() === 'GET' && action === 'items/categories') refreshes++;
    if (request.method() === 'POST' && action === 'category/saveCreate') saves++;
  };

  try {
    await openSeededShell(page, tracker, session);
    await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
    const account = page.locator('#frmAccount');
    const draft = account.locator('[name="name"]');
    const draftName = 'Synthetic account draft before category open';
    await draft.fill(draftName);
    const category = account.locator('#category_id');
    await account.locator('#category_id + .selectize-control input').fill(FIXTURE.names.category);
    await page.locator('.selectize-dropdown:visible').getByText(FIXTURE.names.category, { exact: true }).click();
    await expect(category).toHaveValue(String(FIXTURE.ids.categories.primary));
    const accountUrl = page.url();

    await page.route(matchesCreate, async route => {
      if (route.request().method() === 'GET') {
        opens++;
        await route.fulfill({ status: 200, json: error });
      } else {
        await route.continue();
      }
    });
    page.on('request', recordRequest);
    const openedAt = Date.now();
    const [rejected] = await Promise.all([
      page.waitForResponse(response =>
        response.request().method() === 'GET' && matchesCreate(new URL(response.url()))),
      account.locator('[data-onclick="appMgmt/show"][data-item-route="items/categories"]').click(),
    ]);
    expect(rejected.status()).toBe(200);
    expect(await rejected.json()).toEqual(error);
    await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(message);
    await tracker.waitForQuiet(openedAt);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(page.locator('#box-popup')).toHaveCount(0);
    await expect(page).toHaveURL(accountUrl);
    await expect(draft).toHaveValue(draftName);
    await expect(category).toHaveValue(String(FIXTURE.ids.categories.primary));
    expect(opens).toBe(1);
    expect(saves).toBe(0);
    expect(refreshes).toBe(0);
  } finally {
    page.off('request', recordRequest);
    tracker.dispose();
    await page.unroute(matchesCreate);
  }
});
