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
        const helpTrigger = page.locator('#customfield-panel [data-help-trigger]');
        await expect(helpTrigger).toBeVisible();
        await helpTrigger.focus();
        await page.keyboard.press('Enter');
        await expect(page.locator('#customfield-panel [data-help-popover]')).toBeVisible();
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

test('populated account listing handles long values, multiple tags, properties, pagination, card mode, and responsive viewports', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(150_000);
  let tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const captureDir = process.env.SP_UI_REFINEMENT_CAPTURE_DIR;
  if (captureDir) {
    mkdirSync(captureDir, { recursive: true });
  }

  async function runSearch(action: () => Promise<void>): Promise<void> {
    const resp = page.waitForResponse((res) => new URL(res.url()).searchParams.get('r') === 'account/search');
    await action();
    expect((await resp).status()).toBe(200);
  }

  async function capture(name: string): Promise<void> {
    if (captureDir) {
      await page.screenshot({
        path: path.join(captureDir, `${process.env.SP_UI_REFINEMENT_CAPTURE_PREFIX ?? ''}${name}.png`),
        fullPage: true,
        animations: 'disabled',
        mask: [page.locator('input[type="password"]')],
      });
    }
  }

  async function clearToasts(): Promise<void> {
    await page.mouse.move(0, 0);
    await page.evaluate(() => {
      (window as Window & { toastr?: { clear(): void } }).toastr?.clear();
    });
    await expect(page.locator('.toast')).toHaveCount(0);
  }

  try {
    await page.setViewportSize({ width: 1440, height: 900 });
    await openSeededShell(page, tracker, session);

    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get() as string, csrf: app.config.CSRF as string };
    });

    const extraClientName = 'Northwind Global Infrastructure Operations';
    const extraClientResp = await page.request.post('/index.php?r=client/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: {
        name: extraClientName,
        description: 'Synthetic enterprise client',
        isGlobal: '0',
        sk: security.sk,
        isAjax: '1',
      },
    });
    const extraClientJson = await extraClientResp.json() as { status: string };
    expect(extraClientJson.status).toBe('OK');

    const extraTagNames = ['prod-critical', 'multi-region', 'tls-managed'];
    for (const tagName of extraTagNames) {
      const tagResp = await page.request.post('/index.php?r=tag/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { name: tagName, sk: security.sk, isAjax: '1' },
      });
      const tagJson = await tagResp.json() as { status: string };
      expect(tagJson.status).toBe('OK');
    }

    await page.locator('#btn-search-create').click();
    await expect(page.locator('#frmAccount')).toBeVisible();
    await expect(page.locator('#frmAccount #client_id + .selectize-control')).toHaveCount(1);
    await expect(page.locator('#frmAccount #tags + .selectize-control')).toHaveCount(1);

    const longClientId = await page.locator('#frmAccount #client_id').evaluate((el, name) => {
      const select = el as HTMLSelectElement & {
        selectize?: { options: Record<string, { name?: string; text?: string; value?: string }> };
      };
      const entry = Object.entries(select.selectize?.options ?? {}).find(
        ([, opt]) => (opt.name ?? opt.text ?? '').trim() === name,
      );
      if (entry) {
        return Number(entry[0]);
      }
      const option = Array.from(select.options).find((opt) => opt.textContent?.trim() === name);
      return option?.value ? Number(option.value) : 0;
    }, extraClientName);
    expect(longClientId).toBeGreaterThan(0);

    const tagIds = await page.locator('#frmAccount #tags').evaluate((el, names) => {
      const select = el as HTMLSelectElement & {
        selectize?: { options: Record<string, { name?: string; text?: string; value?: string }> };
      };
      const resolved: number[] = [];
      for (const targetName of names) {
        const entry = Object.entries(select.selectize?.options ?? {}).find(
          ([, opt]) => (opt.name ?? opt.text ?? '').trim() === targetName,
        );
        if (entry) {
          resolved.push(Number(entry[0]));
          continue;
        }
        const option = Array.from(select.options).find((opt) => opt.textContent?.trim() === targetName);
        if (option?.value) {
          resolved.push(Number(option.value));
        }
      }
      return resolved;
    }, ['E2E_Tag', ...extraTagNames]);
    expect(tagIds.length).toBeGreaterThanOrEqual(4);

    const sampleAccounts = [
      {
        name: 'Primary Kubernetes Production Control Plane Gateway Cluster',
        clientId: longClientId,
        login: 'k8s-platform-breakglass-administrator@prod.internal',
        url: 'https://control-plane.eu-west-1.internal.northwind.example/auth/sso',
        notes: 'Requires hardware MFA confirmation during maintenance windows.',
        tags: tagIds,
        isPrivate: false,
      },
      {
        name: 'Core PostgreSQL Read-Replica Vault Credential',
        clientId: FIXTURE.ids.clients.primary,
        login: 'svc_postgres_replicator',
        url: 'https://pg-replica.internal.example:5432',
        notes: 'Rotated quarterly',
        tags: tagIds.slice(0, 2),
        isPrivate: true,
      },
      {
        name: 'Legacy Payment Settlement SFTP Batch Exchange',
        clientId: FIXTURE.ids.clients.secondary,
        login: 'settlement_batch_usr',
        url: 'https://sftp-gateway.finance.internal.example',
        notes: '',
        tags: tagIds.slice(1, 3),
        isPrivate: false,
      },
      {
        name: 'Edge CDN TLS Certificate Automation Token',
        clientId: FIXTURE.ids.clients.primary,
        login: 'acme-dns-bot',
        url: 'https://api.edge.internal.example/v2/zones',
        notes: 'DNS-01 validation token',
        tags: [tagIds[0]!],
        isPrivate: false,
      },
    ];

    for (let i = 0; i < sampleAccounts.length; i += 1) {
      const spec = sampleAccounts[i]!;
      if (i > 0) {
        const createSince = Date.now();
        await page.locator('.btn-menu[data-route="account/create"]').first().click();
        await tracker.waitForActions(['account/create'], createSince, Date.now() + 15_000);
        await expect(page.locator('#frmAccount')).toBeVisible();
        await expect(page.locator('#frmAccount #client_id + .selectize-control')).toHaveCount(1);
        await expect(page.locator('#frmAccount #tags + .selectize-control')).toHaveCount(1);
      }
      await page.locator('#name').fill(spec.name);
      await page.locator('#frmAccount #client_id').evaluate((el, id) => {
        (el as HTMLSelectElement & { selectize: { setValue(v: string): void } }).selectize.setValue(String(id));
      }, spec.clientId);
      await page.locator('#frmAccount #category_id').evaluate((el, id) => {
        (el as HTMLSelectElement & { selectize: { setValue(v: string): void } }).selectize.setValue(String(id));
      }, FIXTURE.ids.categories.primary);
      await page.locator('#login').fill(spec.login);
      await page.locator('#url').fill(spec.url);
      if (spec.notes) {
        await page.locator('#notes').fill(spec.notes);
      }
      if (spec.tags.length > 0) {
        await page.locator('#frmAccount #tags').evaluate((el, ids) => {
          const s = (el as HTMLSelectElement & { selectize: { addItem(v: string): void } }).selectize;
          ids.forEach((id) => s.addItem(String(id)));
        }, spec.tags);
      }
      if (spec.isPrivate) {
        await page.locator('a[href="#permission-panel"]').click();
        await page.locator('label[for="private_enabled"]').click();
        await page.locator('a[href="#account-panel"]').click();
      }
      await page.locator('#frmAccount input[name="password"]').fill('Synthetic!Populated42');
      await page.locator('#frmAccount input[name="password_repeat"]').fill('Synthetic!Populated42');
      const submitSince = Date.now();
      const saveResp = page.waitForResponse((res) => res.request().method() === 'POST'
        && new URL(res.url()).searchParams.get('r') === 'account/saveCreate');
      await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
      const env = validateCreateEnvelope(await (await saveResp).json());
      expect(env.ok, env.ok ? '' : env.message).toBe(true);
      if (env.ok) {
        await tracker.waitForActions([env.nextAction], submitSince, Date.now() + 15_000);
        await tracker.waitForQuiet(submitSince);
      }
    }

    await openSeededShell(page, tracker, session);

    // Populated listing assertions across responsive widths
    for (const [width, label] of [[1440, 'desktop'], [768, 'tablet'], [375, 'mobile']] as const) {
      await page.setViewportSize({ width, height: 900 });
      await expect(page.locator('#search-rows .account-label').first()).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), `overflow at ${width}`).toBe(true);

      if (width === 1440) {
        const hasOverlap = await page.evaluate(() => {
          const rows = Array.from(document.querySelectorAll('#search-rows .account-label'));
          return rows.some((row) => {
            const info = row.querySelector('.account-info')?.getBoundingClientRect();
            const actions = row.querySelector('.account-actions')?.getBoundingClientRect();
            if (!info || !actions || info.width === 0 || actions.width === 0) return false;
            const verticalOverlap = !(info.bottom <= actions.top + 1 || info.top >= actions.bottom - 1);
            const horizontalOverlap = !(info.right <= actions.left + 1 || info.left >= actions.right - 1);
            return verticalOverlap && horizontalOverlap;
          });
        });
        expect(hasOverlap, 'account-info and account-actions must not overlap').toBe(false);
      }

      await capture(`populated-listing-${label}`);
    }

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.evaluate(() => {
      document.documentElement.querySelector('.sp-app')?.setAttribute('data-theme', 'dark');
    });
    await capture('populated-listing-dark');
    await page.evaluate(() => {
      document.documentElement.querySelector('.sp-app')?.setAttribute('data-theme', 'light');
    });

    // Ensure password never appears in search-row markup or tooltips
    const rowHtml = await page.locator('#search-rows').innerHTML();
    expect(rowHtml).not.toContain('Synthetic!Populated42');

    // Toggle favorite on a populated row and verify semantic gold star is retained on account rows
    const syntheticRow = page.locator('#search-rows .account-label', { hasText: 'Primary Kubernetes Production Control Plane Gateway Cluster' }).first();
    const rowFavBtn = syntheticRow.locator('button.icon-favorite');
    await expect(rowFavBtn).toHaveAttribute('aria-pressed', 'false');
    await rowFavBtn.click();
    await expect(rowFavBtn).toHaveAttribute('aria-pressed', 'true');
    await expect(rowFavBtn.locator('i')).toHaveClass(/sp-color-text--warning/);
    await clearToasts();
    await rowFavBtn.evaluate((el) => (el as HTMLElement).blur());
    await capture('populated-listing-favorite-row');
    await rowFavBtn.click();
    await expect(rowFavBtn).toHaveAttribute('aria-pressed', 'false');

    // Open overflow menu and verify secondary actions, then close
    const overflowBtn = syntheticRow.locator('.account-actions button.mdl-button[aria-label="More Actions"]');
    await overflowBtn.click();
    await expect(syntheticRow.locator('.mdl-menu__container.is-visible .mdl-menu__item').first()).toBeVisible();
    await page.keyboard.press('Escape');

    // Exercise viewPass dialog and copyPass dispatch on synthetic account
    const viewPassResp = page.waitForResponse((res) => new URL(res.url()).searchParams.get('r')?.startsWith('account/viewPass') ?? false);
    await syntheticRow.locator('button[data-action-route="account/viewPass"]').click();
    expect((await (await viewPassResp).json()).status).toBe('OK');
    await expect(page.locator('#box-popup')).toBeVisible();
    await expect(page.locator('#box-popup .dialog-pass-text')).toContainText('Synthetic!Populated42');
    await page.keyboard.press('Escape');
    await expect(page.locator('#box-popup')).toHaveCount(0);

    const copyPassResp = page.waitForResponse((res) => new URL(res.url()).searchParams.get('r')?.startsWith('account/copyPass') ?? false);
    await syntheticRow.locator('button[data-action-route="account/copyPass"]').click();
    expect((await (await copyPassResp).json()).status).toBe('OK');

    // Keyboard Enter on a tag chip under Account Name filters results with inline chip without expanding drawer
    const tagChip = syntheticRow.getByRole('button', { name: 'E2E_Tag', exact: true });
    await expect(tagChip).toBeVisible();
    const chosenTagId = await tagChip.getAttribute('data-tag-id');
    const chosenTagName = (await tagChip.textContent())?.trim() ?? '';
    await tagChip.focus();
    await runSearch(() => tagChip.press('Enter'));
    await expect(page.locator('button#btn-filters')).toHaveAttribute('aria-expanded', 'false');
    await expect(page.locator('button#btn-filters')).toHaveClass(/is-active/);
    await expect(page.locator('#search-filters-tags')).toBeHidden();
    const chosenSelectedChip = page.locator(`#search-selected-tags .sp-selected-tag[data-tag-id="${chosenTagId}"]`);
    await expect(chosenSelectedChip).toBeVisible();
    await expect(chosenSelectedChip).toContainText(chosenTagName);
    await expect(chosenSelectedChip).not.toHaveText(/^\d+$/);
    await expect.poll(async () => page.locator('#tags').evaluate((el) => Array.from((el as HTMLSelectElement).selectedOptions).map((o) => o.value))).toContain(chosenTagId);

    // Selecting multiple tags wraps naturally; removing one chip keeps remaining filter, Clear filters resets all
    const secondTagChip = syntheticRow.getByRole('button', { name: 'prod-critical', exact: true });
    const secondSelectedChip = page.locator(`#search-selected-tags .sp-selected-tag[data-tag-id="${tagIds[1]}"]`);
    await runSearch(() => secondTagChip.click());
    await expect(secondSelectedChip).toBeVisible();
    await expect(secondSelectedChip).toContainText('prod-critical');
    await expect(page.locator('#search-rows .account-label')).toHaveCount(2);
    await expect(page.locator('.sp-pager__summary')).toHaveText('Showing 1–2 of 2 accounts');
    await clearToasts();
    await capture('populated-listing-multi-tag');
    await runSearch(() => secondSelectedChip.press('Enter'));
    await expect(secondSelectedChip).toHaveCount(0);
    await expect(chosenSelectedChip).toBeFocused();
    await runSearch(() => chosenSelectedChip.press('Space'));
    await expect(chosenSelectedChip).toHaveCount(0);
    await expect(page.locator('#btn-filters')).toBeFocused();

    // Reset and exercise multi-page pagination via RPP=3
    await runSearch(() => page.locator('#btn-reset').click());
    await runSearch(() => page.locator('#rpp').evaluate((el) => {
      const input = el as HTMLInputElement;
      input.value = '3';
      input.dispatchEvent(new Event('input', { bubbles: true }));
      input.dispatchEvent(new Event('change', { bubbles: true }));
    }));
    await expect(page.locator('#txt-slider')).toHaveText('3');
    await expect(page.locator('#search-rows .account-label')).toHaveCount(3);
    await expect(page.locator('.sp-pager__summary')).toHaveText(/Showing 1–3 of \d+ accounts?/);
    await expect(page.locator('.sp-pager__pages')).toHaveText(/Page 1 of \d+/);
    await runSearch(() => page.locator('#btn-pager-next').click());
    await expect(page.locator('.sp-pager__summary')).toHaveText(/Showing 4–\d+ of \d+ accounts?/);
    await expect(page.locator('.sp-pager__pages')).toHaveText(/Page 2 of \d+/);
    await runSearch(() => page.locator('#btn-pager-prev').click());
    await expect(page.locator('.sp-pager__summary')).toHaveText(/Showing 1–3 of \d+ accounts?/);

    // Toggle card mode in User Settings and verify card layout without overflow
    await page.locator('#users-menu-lower-right').click();
    await page.locator('#btnPrefs').click();
    await expect(page.locator('label[for="resultsascards"]')).toBeVisible();
    await page.locator('label[for="resultsascards"]').click();
    const saveCardsReload = page.waitForEvent('framenavigated', (frame) => frame === page.mainFrame());
    const saveCardsResp = page.waitForResponse((res) => res.request().method() === 'POST'
      && new URL(res.url()).searchParams.get('r') === 'userSettingsGeneral/save');
    await page.locator('button[form="frmPreferences"]').click();
    expect((await (await saveCardsResp).json()).status).toBe('OK');
    await saveCardsReload;
    await page.waitForLoadState('networkidle');
    await openSeededShell(page, tracker, session);
    await expect(page.locator('#search-rows .account-label').first()).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await capture('populated-listing-cards');

    // Restore grid mode so subsequent tests keep default grid mode
    await page.locator('#users-menu-lower-right').click();
    await page.locator('#btnPrefs').click();
    await expect(page.locator('label[for="resultsascards"]')).toBeVisible();
    await page.locator('label[for="resultsascards"]').click();
    const restoreReload = page.waitForEvent('framenavigated', (frame) => frame === page.mainFrame());
    const restoreResp = page.waitForResponse((res) => res.request().method() === 'POST'
      && new URL(res.url()).searchParams.get('r') === 'userSettingsGeneral/save');
    await page.locator('button[form="frmPreferences"]').click();
    expect((await (await restoreResp).json()).status).toBe('OK');
    await restoreReload;
    await page.waitForLoadState('networkidle');
  } finally {
    tracker.dispose();
  }
});
