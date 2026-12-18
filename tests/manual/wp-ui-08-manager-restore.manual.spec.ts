// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { accountCreateContract } from '../ui/src/contracts';
import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('Management grid restores a modified revision only after confirmation', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    const createContract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
    tracker.setContract(createContract);
    const beforeCreate = Date.now();
    await page.locator('.btn-menu[data-route="account/create"]').first().click();
    await tracker.waitForReady(createContract, beforeCreate);
    const suffix = Date.now();
    const historicalName = `Synthetic Grid History ${suffix}`;
    const currentName = `Synthetic Grid Current ${suffix}`;
    const form = page.locator('#frmAccount');
    await form.locator('#name').fill(historicalName);
    await form.locator('#login').fill(`synthetic-grid-history-${suffix}`);
    for (const [selector, value] of [['#client_id', FIXTURE.ids.clients.primary], ['#category_id', FIXTURE.ids.categories.primary]] as const) {
      await form.locator(selector).evaluate((element, id) => {
        const select = element as HTMLSelectElement & { selectize: { setValue(value: string): void } };
        select.selectize.setValue(String(id));
      }, value);
    }
    await form.locator('[name="password"]').fill(`Synthetic-History-${suffix}!`);
    await form.locator('[name="password_repeat"]').fill(`Synthetic-History-${suffix}!`);
    const submit = page.locator('.item-actions button[type="submit"][form="frmAccount"]').first();
    const create = page.waitForResponse(response => parseActionRoute(response.url()) === 'account/saveCreate');
    await submit.click();
    const created = await (await create).json();
    expect(created.status).toBe('OK');
    const accountId = created.data.itemId as number;
    expect(accountId).toBeGreaterThan(0);
    await tracker.waitForQuiet(beforeCreate);

    const beforeEdit = Date.now();
    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
    await tracker.waitForReady({
      name: 'synthetic account ready for edit',
      actions: [{ route: 'items/accountsUser', format: 'json' }],
      conditions: [
        { kind: 'attribute', selector: '#frmAccount', name: 'data-item-id', value: String(accountId) },
        { kind: 'visible', selector: '#frmAccount[data-hash]:not([data-hash=""])' },
      ],
    }, beforeEdit);
    await form.locator('#name').fill(currentName);
    const saved = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === `account/saveEdit/${accountId}`);
    await submit.click();
    expect((await (await saved).json()).status).toBe('OK');
    await expect(page.locator('#title')).toContainText('Account Details');

    const readAccount = async (expected: string, excluded: string) => {
      const read = await page.request.get(`/index.php?r=account/view/${accountId}`, {
        headers: { 'cache-control': 'no-cache' },
      });
      expect(read.status()).toBe(200);
      const markup = await read.text();
      expect(markup.includes(expected)).toBe(true);
      expect(markup.includes(excluded)).toBe(false);
    };
    await readAccount(currentName, historicalName);

    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblAccountsHistory');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toMatch(/^\d+$/);
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const row = grid.locator('tbody tr').filter({ hasText: historicalName });
    await expect(row).toHaveCount(1);
    await expect(row.locator('[title="Modified"]')).toHaveCount(1);
    const historyId = await row.getAttribute('data-item-id');
    expect(historyId).toMatch(/^\d+$/);
    const control = row.locator('[data-onclick="accountManager/restore"]');
    await expect(control).toHaveAttribute('data-item-id', historyId!);
    await expect(control).toHaveAttribute('data-action-route', 'accountHistoryManager/restore');
    const dialog = page.locator('#orrsDiag');
    await expect(dialog).toHaveCount(0);

    const restoreRoute = `accountHistoryManager/restore/${historyId}`;
    const nativeDialogs: string[] = [];
    let requests = 0;
    page.on('dialog', async dialog => {
      nativeDialogs.push(dialog.type());
      await dialog.dismiss();
    });
    page.on('request', request => {
      if (new URL(request.url()).searchParams.get('r') === restoreRoute) requests++;
    });
    await control.click();
    await expect(dialog).toBeVisible({ timeout: 5_000 });
    await expect(dialog).toContainText('Restore this account from the selected revision?');
    expect(requests).toBe(0);
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
    await expect(dialog).toHaveCount(0);
    await readAccount(currentName, historicalName);
    expect(requests).toBe(0);
    await expect(grid).toBeVisible();

    await control.click();
    await expect(dialog).toBeVisible();
    expect(requests).toBe(0);
    const restore = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === restoreRoute);
    const refresh = page.waitForResponse(response => parseActionRoute(response.url()) === 'accountHistoryManager/search');
    const started = Date.now();
    await dialog.getByRole('button', { name: 'Restore', exact: true }).click();
    const response = await restore;
    const elapsedMs = Date.now() - started;
    expect(response.request().method()).toBe('GET');
    expect(response.status()).toBe(200);
    expect(await response.json()).toMatchObject({ status: 'OK', description: 'Account restored' });
    const refreshed = await refresh;
    expect(refreshed.status()).toBe(200);
    expect((await refreshed.json()).status).toBe('OK');
    await expect(panel).toBeVisible();
    await expect(grid).toBeVisible();
    await expect(page.locator('.toast-success').filter({ hasText: 'Account restored' })).toBeVisible();
    await expect(dialog).toHaveCount(0);
    expect(nativeDialogs).toEqual([]);
    expect(requests).toBe(1);
    await readAccount(historicalName, currentName);
    await test.info().attach('sanitized-restore-observation', {
      body: JSON.stringify({ method: 'GET', restoreHttpStatus: 200, actionStatus: 'OK', elapsedMs, requests, nativeDialogs, refreshedHistoryTab: true, independentAccountRead: true, cancelLeftAccountUnchanged: true }),
      contentType: 'application/json',
    });
  } finally {
    tracker.dispose();
  }
});
