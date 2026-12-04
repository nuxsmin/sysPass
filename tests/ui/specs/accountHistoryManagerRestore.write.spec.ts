// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request } from '@playwright/test';

import {
  cleanupSyntheticAccountsAndHistory,
  createSyntheticAccount,
  extractRowIds,
  getSecurityContext,
  type SecurityContext,
  uniqueSuffix,
} from '../src/account-manager-fixtures';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

for (const stale of [false, true]) {
  test(stale
    ? 'Account History Manager shows a stale snapshot rejection and preserves the history tab'
    : 'Account History Manager restores a deleted account and reads it back', async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const suffix = uniqueSuffix();
    const name = `Restore-History-${suffix}`;
    const login = `restore-history-${suffix}`;
    let security: SecurityContext | undefined;
    const createdIds: number[] = [];
    let refreshes = 0;
    const recordRefresh = (request: Request) => {
      if (parseActionRoute(request.url()) === 'itemManager/index') refreshes++;
    };

    try {
      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      security = await getSecurityContext(page);
      const accountId = await createSyntheticAccount(page, security, {
        name,
        login,
        password: `Synthetic-Restore-${suffix}-1!`,
      });
      createdIds.push(accountId);
      const removed = await page.request.get('/index.php', {
        params: { r: `accountManager/delete/${accountId}`, sk: security.sk, isAjax: '1' },
        headers: { 'X-CSRF': security.csrf },
      });
      expect(removed.status()).toBe(200);
      expect(await removed.json()).toMatchObject({ status: 'OK' });

      const { sk } = security;
      const searchIds = async (route: 'accountManager/search' | 'accountHistoryManager/search') => {
        const response = await page.request.get('/index.php', {
          params: { r: route, search: name, sk, isAjax: '1' },
        });
        expect(response.status()).toBe(200);
        const body = await response.json();
        expect(body).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
        return extractRowIds(page, body.data.html);
      };
      expect(await searchIds('accountManager/search')).toEqual([]);

      await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
      const grid = page.locator('#data-table-tblAccountsHistory');
      const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
      const panelId = await panel.getAttribute('id');
      const tabIndex = await panel.getAttribute('data-tab-index');
      expect(tabIndex).toBeTruthy();
      await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();

      const searchForm = panel.locator('#frmSearchAccountHistory');
      await searchForm.locator('label[for^="search-"]').first().click();
      const search = searchForm.locator('input[name="search"]');
      await search.fill(name);
      const searchResponse = page.waitForResponse(
        (response) => response.request().method() === 'GET'
          && parseActionRoute(response.url()) === 'accountHistoryManager/search',
      );
      await search.press('Enter');
      expect((await searchResponse).status()).toBe(200);

      const row = grid.locator('tr[data-item-id]').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const historyId = await row.getAttribute('data-item-id');
      expect(historyId).toMatch(/^\d+$/);
      const restore = row.locator('[data-onclick="accountManager/restore"]');
      await expect(restore).toHaveAttribute('data-action-route', 'accountHistoryManager/restore');
      await expect(restore).toHaveAttribute('data-item-id', historyId!);

      if (stale) {
        // Remove the server-side row while leaving the rendered control in place.
        const deletion = await page.request.get('/index.php', {
          params: { r: `accountHistoryManager/delete/${historyId}`, sk, isAjax: '1' },
          headers: { 'X-CSRF': security.csrf },
        });
        expect(deletion.status()).toBe(200);
        expect(await deletion.json()).toMatchObject({ status: 'OK' });
        page.on('request', recordRefresh);
      }

      const restoreResponse = page.waitForResponse(
        (response) => new URL(response.url()).searchParams.get('r') === `accountHistoryManager/restore/${historyId}`,
      );
      const refreshResponse = stale ? null : page.waitForResponse(
        (response) => response.request().method() === 'GET'
          && parseActionRoute(response.url()) === 'itemManager/index'
          && new URL(response.url()).searchParams.get('tabIndex') === tabIndex,
      );
      await restore.click();
      const restored = await restoreResponse;
      expect(restored.request().method()).toBe('GET');
      expect(new URL(restored.url()).searchParams.get('isAjax')).toBe('1');
      const result = await restored.json();
      if (stale) {
        expect(restored.status()).toBe(500);
        expect(result).toEqual({ status: 'ERROR', description: expect.any(String), data: null });
        expect(result.description).not.toBe('');
        await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(result.description);
        await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
        expect(await searchIds('accountManager/search')).toEqual([]);
        expect(await searchIds('accountHistoryManager/search')).toEqual([]);
        await expect(panel).toHaveClass(/is-active/);
        await expect(search).toHaveValue(name);
        await expect(restore).toHaveAttribute('data-item-id', historyId!);
        expect(refreshes).toBe(0);
        return;
      }

      expect(restored.status()).toBe(200);
      expect(result).toEqual({ status: 'OK', description: expect.any(String), data: null });
      await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
      expect((await refreshResponse!).status()).toBe(200);
      await expect(panel).toHaveClass(/is-active/);

      const read = await page.request.get('/index.php', { params: { r: `account/view/${accountId}` } });
      expect(read.status()).toBe(200);
      const account = await page.evaluate((markup) => {
        const form = new DOMParser().parseFromString(markup, 'text/html').querySelector('#frmAccount');
        return {
          id: form?.getAttribute('data-item-id'),
          name: form?.querySelector<HTMLInputElement>('input[name="name"]')?.value,
          login: form?.querySelector<HTMLInputElement>('input[name="login"]')?.value,
          client: form?.querySelector<HTMLSelectElement>('select[name="client_id"]')?.value,
        };
      }, await read.text());
      expect(account).toEqual({ id: String(accountId), name, login, client: String(FIXTURE.ids.clients.primary) });
    } finally {
      page.off('request', recordRefresh);
      if (security) {
        await cleanupSyntheticAccountsAndHistory(page, security, createdIds, name);
      }
      tracker.dispose();
    }
  });
}
