// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { randomUUID } from 'node:crypto';

import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('History restore preserves the submitted filter and second page', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(60_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const filter = 'Synthetic Paged History';
  const [oldest, selected, newest, current] = ['Alpha', 'Bravo', 'Charlie', 'Live'].map(label => `${filter} ${label}`);
  const historySearch = 'accountHistoryManager/search';
  const waitForHistorySearch = () => page.waitForResponse(response => parseActionRoute(response.url()) === historySearch);
  const checkAction = async (response: { status(): number; json(): Promise<{ status: string }> }) => {
    expect(response.status()).toBe(200);
    expect((await response.json()).status).toBe('OK');
  };

  try {
    await openSeededShell(page, tracker, session);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    const headers = { 'X-CSRF': security.csrf };
    const form = {
      client_id: String(FIXTURE.ids.clients.primary),
      category_id: String(FIXTURE.ids.categories.primary),
      sk: security.sk,
      isAjax: '1',
    };
    const syntheticPassword = randomUUID();
    const created = await page.request.post('/index.php?r=account/saveCreate', {
      headers,
      form: {
        ...form, name: oldest, login: 'synthetic-paged-history',
        password: syntheticPassword, password_repeat: syntheticPassword,
      },
    });
    await checkAction(created);
    const accountId = (await created.json()).data.itemId as number;
    expect(accountId).toBeGreaterThan(0);
    for (const name of [selected, newest, current]) {
      await checkAction(await page.request.post('/index.php?r=account/saveEdit/' + accountId, {
        headers, form: { ...form, name },
      }));
    }

    const gridRead = async (route: string) => {
      const read = await page.request.get('/index.php', {
        params: { r: route, search: filter, sk: security.sk, isAjax: '1' },
        headers: { 'Cache-Control': 'no-cache' },
      });
      await checkAction(read);
      return (await read.json()).data.html as string;
    };
    const readLiveName = async (expected: string) => {
      const read = await page.request.get(`/index.php?r=account/view/${accountId}`, {
        headers: { 'Cache-Control': 'no-cache' },
      });
      expect(read.status()).toBe(200);
      const live = await page.evaluate(markup => {
        const document = new DOMParser().parseFromString(markup, 'text/html');
        return {
          id: document.querySelector('#frmAccount')?.getAttribute('data-item-id'),
          name: document.querySelector('#frmAccount input#name')?.getAttribute('value'),
        };
      }, await read.text());
      expect(live).toEqual({ id: String(accountId), name: expected });
    };
    await readLiveName(current);

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblAccountsHistory');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const searchForm = panel.locator('#frmSearchAccountHistory');
    const query = searchForm.locator('input[name="search"]');
    const offset = searchForm.locator('input[name="start"]');
    const count = searchForm.locator('input[name="count"]');
    const rows = grid.locator('tbody tr[data-item-id]');
    const filterBadge = grid.locator('.filter-on');
    await count.evaluate((input: HTMLInputElement) => { input.value = '1'; });
    await searchForm.locator('label[for^="search-"]').first().click();
    await query.fill(filter);
    const search = waitForHistorySearch();
    await query.press('Enter');
    await checkAction(await search);
    await expect(filterBadge).toBeVisible();
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText(newest);

    const next = waitForHistorySearch();
    await panel.locator('#btn-pager-next').click();
    await checkAction(await next);
    await expect(offset).toHaveValue('1');
    await expect(count).toHaveValue('1');
    await expect(query).toHaveValue(filter);
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText(selected);
    const historyId = await rows.first().getAttribute('data-item-id');
    expect(historyId).toMatch(/^\d+$/);
    const control = rows.first().locator('[data-onclick="accountManager/restore"]');
    await expect(control).toHaveAttribute('data-item-id', historyId!);

    const restoreRoute = `accountHistoryManager/restore/${historyId}`;
    let restoreRequests = 0;
    page.on('request', request => {
      if (new URL(request.url()).searchParams.get('r') === restoreRoute) restoreRequests++;
    });
    await control.press('Enter');
    const confirmation = page.locator('#orrsDiag');
    await expect(confirmation).toBeVisible();
    expect(restoreRequests).toBe(0);
    const restore = page.waitForResponse(response => new URL(response.url()).searchParams.get('r') === restoreRoute);
    const refresh = page.waitForResponse(response => {
      const route = parseActionRoute(response.url());
      return route === historySearch || route === 'itemManager/index';
    });
    const started = Date.now();
    await confirmation.getByRole('button', { name: 'Restore', exact: true }).click();
    const restored = await restore;
    const restoreMs = Date.now() - started;
    expect(restored.request().method()).toBe('GET');
    expect(restored.status()).toBe(200);
    expect(await restored.json()).toMatchObject({ status: 'OK', description: 'Account restored' });
    const refreshed = await refresh;
    expect(refreshed.status()).toBe(200);
    await expect(grid).toBeVisible();
    await expect(confirmation).toHaveCount(0);
    expect(restoreRequests).toBe(1);
    await readLiveName(selected);
    await expect(query).toHaveValue(filter, { timeout: 5_000 });
    await expect(filterBadge).toBeVisible();
    await expect(offset).toHaveValue('1');
    await expect(count).toHaveValue('1');
    await expect(rows).toHaveCount(1);
    await expect(rows.first()).toContainText(newest);
    const refreshUrl = new URL(refreshed.url());
    expect(parseActionRoute(refreshed.url())).toBe(historySearch);
    expect(refreshed.request().method()).toBe('GET');
    expect(refreshUrl.searchParams.get('search')).toBe(filter);
    expect(refreshUrl.searchParams.get('start')).toBe('1');
    expect(refreshUrl.searchParams.get('count')).toBe('1');
    await checkAction(refreshed);
    await expect(grid.locator('.sp-table-scroll')).toBeFocused();
    expect(await gridRead(historySearch)).toContain(current);

    const accounts = page.locator('#data-table-tblAccounts');
    const accountsPanel = accounts.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const accountsPanelId = await accountsPanel.getAttribute('id');
    await page.locator(`[data-tab-list] a[href="#${accountsPanelId}"]`).click();
    await expect(accounts.locator(`tr[data-item-id="${accountId}"]`)).toContainText(selected);
    console.log('SANITIZED_FILTERED_HISTORY_RESTORE', context.browser()?.version(), {
      restoreMs, restoreRequests, filterPreserved: true, offset: 1, pageSize: 1,
      independentLiveRead: true, displacedLiveSnapshot: true, accountsGridUpdated: true, resultsFocus: true,
    });
  } finally {
    tracker.dispose();
  }
});
