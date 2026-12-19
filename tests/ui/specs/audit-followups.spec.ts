// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { accountCreateContract } from '../src/contracts';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('Profile Close and Escape return focus to New Profile', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const panel = page.locator('#data-table-tblProfiles').locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    const open = page.getByRole('button', { name: 'New Profile', exact: true });
    const dialog = page.locator('#box-popup:has(#frmProfile)');
    await open.click();
    const close = dialog.getByRole('button', { name: 'Close', exact: true });
    await expect(close).toBeFocused();
    await expect(dialog).toHaveAccessibleName('New Profile');
    await close.press('Enter');
    await expect(dialog).toHaveCount(0);
    await expect(open).toBeFocused();

    await page.setViewportSize({ width: 390, height: 720 });
    await page.locator('body.sp-app').evaluate(body => body.setAttribute('data-theme', 'dark'));
    await open.press('Enter');
    await expect(close).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await expect(open).toBeFocused();
  } finally {
    tracker.dispose();
  }
});

test('New User validates Name after Save and keeps the safe draft', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.locator('[data-action-route="user/create"]:visible').click();
    const dialog = page.getByRole('dialog', { name: 'New User', exact: true });
    const name = dialog.locator('#name');
    const login = dialog.locator('#login');
    const save = dialog.getByRole('button', { name: 'Save', exact: true });
    const options = dialog.locator('a[href="#options-panel"]');
    await name.focus();
    const idleBorder = await name.evaluate(field => getComputedStyle(field).borderBottomColor);
    await page.keyboard.press('Tab');
    await expect(name).toHaveCSS('border-bottom-color', idleBorder);
    await login.fill('synthetic-name-validation-draft');
    await options.press('Enter');
    await expect(dialog.locator('#options-panel')).toBeVisible();
    await dialog.locator('a[href="#user-panel"]').press('Enter');
    await expect(name).toBeVisible();
    await expect(name).toHaveCSS('border-bottom-color', idleBorder);
    await expect(dialog.getByText('Required', { exact: true })).toBeHidden();

    let saveRequests = 0;
    page.on('request', request => {
      if (request.method() === 'POST' && parseActionRoute(request.url()) === 'user/saveCreate') saveRequests++;
    });
    await options.press('Enter');
    await expect(dialog.locator('#options-panel')).toBeVisible();
    await save.click();
    await expect(name).toBeFocused();
    await expect(name).toHaveAttribute('aria-invalid', 'true');
    await expect(name).toHaveAccessibleDescription('Required');
    await expect(dialog.getByText('Required', { exact: true })).toBeVisible();
    await expect(login).toHaveValue('synthetic-name-validation-draft');
    expect(saveRequests).toBe(0);
    await name.fill('Synthetic Name');
    await expect(name).not.toHaveAttribute('aria-invalid', 'true');
    await expect(dialog.getByText('Required', { exact: true })).toBeHidden();
  } finally {
    tracker.dispose();
  }
});

test('View Group has read-only fields and explains only marked members', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    const grid = page.locator('#data-table-tblGroups');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    const group = grid.locator(`tr[data-item-id="${FIXTURE.ids.groups.restricted}"]`);
    await group.locator('[data-action-route="userGroup/view"]').click();
    const dialog = page.locator('#box-popup:has(#frmGroups)');
    await expect(dialog.getByText('Used by', { exact: true }).filter({ visible: true })).toBeVisible();
    await expect(dialog.getByText('(*) Listed in group', { exact: true })).toHaveCount(0);
    await expect(dialog.locator('#name')).not.toBeEditable();
    await expect(dialog.locator('#description')).not.toBeEditable();
    await expect(dialog.locator('button[form="frmGroups"]')).toHaveCount(0);
    await page.keyboard.press('Escape');
    await group.locator('[data-action-route="userGroup/edit"]').click();
    await expect(page.locator('#box-popup #name')).toBeEditable();
    await expect(page.locator('#box-popup #description')).toBeEditable();
    await page.keyboard.press('Escape');

    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get() as string, csrf: app.config.CSRF as string };
    });
    const groupName = `Synthetic group legend ${Date.now()}`;
    const created = await page.request.post('/index.php', {
      params: { r: 'userGroup/saveCreate' },
      headers: { 'X-CSRF': security.csrf },
      form: { name: groupName, 'users[]': String(FIXTURE.ids.users.demo), sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.accessManager);
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    await grid.locator('tr').filter({ hasText: groupName }).locator('[data-action-route="userGroup/view"]').click();
    await expect(dialog.locator('.list-wrap li')).toHaveText(/\*\s*$/);
    await expect(dialog.getByText('(*) Listed in group', { exact: true })).toBeVisible();
  } finally {
    tracker.dispose();
  }
});

test('Account History identifies the selected revision across both tabs', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    const createContract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
    tracker.setContract(createContract);
    const beforeCreate = Date.now();
    await page.locator('.btn-menu[data-route="account/create"]').first().click();
    await tracker.waitForReady(createContract, beforeCreate);
    const suffix = Date.now();
    const formerName = `Synthetic History ${suffix}`;
    const form = page.locator('#frmAccount');
    await form.locator('#name').fill(formerName);
    await form.locator('#login').fill(`synthetic-history-${suffix}`);
    for (const [selector, value] of [['#client_id', FIXTURE.ids.clients.primary], ['#category_id', FIXTURE.ids.categories.primary]] as const) {
      await form.locator(selector).evaluate((element, id) => {
        const select = element as HTMLSelectElement & { selectize: { setValue(value: string): void } };
        select.selectize.setValue(String(id));
      }, value);
    }
    await form.locator('[name="password"]').fill(`Synthetic-History-${suffix}!`);
    await form.locator('[name="password_repeat"]').fill(`Synthetic-History-${suffix}!`);
    const createResponse = page.waitForResponse(response => parseActionRoute(response.url()) === 'account/saveCreate');
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    const created = await (await createResponse).json();
    expect(created.status).toBe('OK');
    const accountId = created.data.itemId as number;
    expect(accountId).toBeGreaterThan(0);
    await tracker.waitForQuiet(beforeCreate);

    const beforeEdit = Date.now();
    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
    await tracker.waitForReady({
      name: 'new history fixture ready for editing',
      actions: [{ route: 'items/accountsUser', format: 'json' }],
      conditions: [
        { kind: 'attribute', selector: '#frmAccount', name: 'data-item-id', value: String(accountId) },
        { kind: 'visible', selector: '#frmAccount[data-hash]:not([data-hash=""])' },
      ],
    }, beforeEdit);
    await form.locator('#name').fill(`${formerName} updated`);
    const saved = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === `account/saveEdit/${accountId}`);
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    expect((await (await saved).json()).status).toBe('OK');
    await expect(page.locator('#title')).toContainText('Account Details');

    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblAccountsHistory');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    const row = grid.locator('tbody tr').filter({ hasText: formerName });
    const historyId = await row.getAttribute('data-item-id');
    expect(historyId).toMatch(/^\d+$/);
    const snapshot = await page.goto(`/index.php?r=account/viewHistory/${historyId}`, { waitUntil: 'domcontentloaded' });
    expect(snapshot?.status()).toBe(200);
    const expiry = await page.locator('#password_date_expire').inputValue();
    expect(expiry).not.toMatch(/^(1969-12-31|1970-01-01)$/);
    const selector = page.locator('#history_id');
    await expect(selector).toHaveValue(historyId!);
    const selected = await selector.locator('option:checked').innerText();
    const revision = page.locator('#history-revision');
    await expect(revision).toBeVisible();
    await expect(revision).toContainText(selected.trim());
    await page.locator('a[href="#detail-panel"].mdl-tabs__tab').press('Enter');
    await expect(page.locator('#detail-panel')).toBeVisible();
    await expect(revision).toBeVisible();
    await expect(revision).toContainText(selected.trim());
    const details = page.locator('#data-details');
    const value = (field: string) => details.locator('tr').filter({
      has: page.locator('td.descField').and(page.getByText(field, { exact: true })),
    }).locator('td.valField');
    if (expiry) {
      await expect(value('Password Expiry Date')).toContainText(expiry);
    } else {
      await expect(value('Password Expiry Date')).toHaveCount(0);
    }
    const checkDetails = async (label: string, id: string) => {
      await expect(value(label)).toHaveText(`${label} ${id}`);
      await expect(value('Views')).toHaveText(/^\s*Views\s+\d+\s*$/);
      await expect(value('Password decryptions')).toHaveText(/^\s*Password decryptions\s+0\s*$/);
      await expect(value('Password Date')).toHaveText(/^\s*Password Date\s+\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\s*$/);
      for (const field of ['Owner', 'Main Group']) {
        await expect(value(field)).not.toContainText('Unavailable');
        await expect(value(field)).not.toHaveText(field);
      }
      for (const theme of ['light', 'dark']) {
        await page.locator('body').evaluate((body, mode) => body.setAttribute('data-theme', mode), theme);
        for (const width of [1440, 320]) {
          await page.setViewportSize({ width, height: width === 320 ? 700 : 900 });
          for (const field of [label, 'Views', 'Password decryptions', 'Owner', 'Main Group', 'Password Date']) {
            await expect(value(field)).toBeVisible();
            await expect(details.getByText(field, { exact: true }).filter({ visible: true })).toHaveCount(1);
          }
          expect(await details.evaluate(element => element.scrollWidth <= element.clientWidth)).toBe(true);
        }
      }
    };
    await checkDetails('Revision ID', historyId!);
    await page.locator('a[href="#account-panel"].mdl-tabs__tab').press('Enter');
    await expect(selector).toHaveValue(historyId!);
    const current = await page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
    expect(current?.status()).toBe(200);
    await page.locator('a[href="#detail-panel"].mdl-tabs__tab').click();
    await checkDetails('Account ID', String(accountId));
  } finally {
    tracker.dispose();
  }
});
