// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Page } from '@playwright/test';

import {
  cleanupSyntheticAccountsAndHistory,
  createSyntheticAccount,
  getSecurityContext,
  type SecurityContext,
  uniqueSuffix,
} from '../src/account-manager-fixtures';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

async function readAccountClient(page: Page, id: number) {
  const response = await page.request.get('/index.php', { params: { r: `account/view/${id}` } });
  expect(response.status()).toBe(200);
  return page.evaluate((markup) => {
    const form = new DOMParser().parseFromString(markup, 'text/html').querySelector('#frmAccount');
    return {
      id: form?.getAttribute('data-item-id'),
      client: form?.querySelector<HTMLSelectElement>('select[name="client_id"]')?.value,
    };
  }, await response.text());
}

test('bulk Account Manager edit updates the selected accounts and refreshes the active tab', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const token = `BULK-EDIT-${uniqueSuffix()}`;
  const createdIds: number[] = [];
  let security: SecurityContext | undefined;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await getSecurityContext(page);
    for (const index of [1, 2]) {
      const id = await createSyntheticAccount(page, security, {
        name: `${token}-${index}`,
        login: `${token}-${index}`,
        password: `Synthetic-${token}-${index}!`,
      });
      createdIds.push(id);
      expect(await readAccountClient(page, id)).toEqual({
        id: String(id),
        client: String(FIXTURE.ids.clients.primary),
      });
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblAccounts');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();

    const searchForm = panel.locator('#frmSearchAccount');
    await searchForm.locator('label[for^="search-"]').first().click();
    const search = searchForm.locator('input[name="search"]');
    await search.fill(token);
    const searchResponse = page.waitForResponse(
      (response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accountManager/search',
    );
    await search.press('Enter');
    expect((await searchResponse).status()).toBe(200);
    for (const id of createdIds) {
      await grid.locator(`tr[data-item-id="${id}"] label.mdl-checkbox`).click();
    }

    await panel.locator('#menu-tblAccounts-menu-lower-right').click();
    await panel.locator('[data-onclick="appMgmt/show"][data-action-route="accountManager/bulkEdit"]').click();
    const form = page.locator('#frmAccountBulkEdit');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', 'accountManager/saveBulkEdit');
    const clientId = String(FIXTURE.ids.clients.secondary);
    const client = form.locator('select[name="client_id"]');
    await expect(client).toHaveClass(/selectized/);
    await client.evaluate((element, value) => {
      const select = element as HTMLSelectElement & { selectize: { setValue(value: string): void } };
      select.selectize.setValue(value);
    }, clientId);
    await expect(client).toHaveValue(clientId);

    const saveResponse = page.waitForResponse(
      (response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'accountManager/saveBulkEdit',
    );
    const refreshResponse = page.waitForResponse(
      (response) => response.request().method() === 'GET'
        && parseActionRoute(response.url()) === 'itemManager/index'
        && new URL(response.url()).searchParams.get('tabIndex') === tabIndex,
    );
    await page.locator('button[form="frmAccountBulkEdit"]').click();
    const saved = await saveResponse;
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(saved.request().headers()['content-type']).toContain('application/x-www-form-urlencoded');
    expect(payload.get('itemsId')?.split(',').sort()).toEqual(createdIds.map(String).sort());
    expect(payload.get('client_id')).toBe(clientId);
    expect(payload.get('isAjax')).toBe('1');
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: expect.any(String), data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toHaveCount(0);
    expect((await refreshResponse).status()).toBe(200);

    for (const id of createdIds) {
      expect(await readAccountClient(page, id)).toEqual({ id: String(id), client: clientId });
    }
  } finally {
    if (security) {
      await cleanupSyntheticAccountsAndHistory(page, security, createdIds, token);
    }
    tracker.dispose();
  }
});
