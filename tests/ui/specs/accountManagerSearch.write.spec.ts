// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Route } from '@playwright/test';
import {
  cleanupSyntheticAccountsAndHistory,
  createSyntheticAccount,
  extractRowIds,
  getSecurityContext,
  type SecurityContext,
  uniqueSuffix,
} from '../src/account-manager-fixtures';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('Account Manager search and pager render results and error feedback', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const token = `Manager-Search-${uniqueSuffix()}`;
  const ids: number[] = [];
  let security: SecurityContext | undefined;
  const route = 'accountManager/search';
  const matchesSearch = (url: URL) => parseActionRoute(url.href) === route;
  let message = 'Synthetic Account Manager pager error';
  const replyWithError = (request: Route) => request.fulfill({
    status: 200,
    json: { status: 'ERROR', description: message, data: null },
  });

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await getSecurityContext(page);
    for (const suffix of ['A', 'B']) {
      const name = `${token}-${suffix}`;
      ids.push(await createSyntheticAccount(page, security, {
        name,
        login: name,
        password: `Synthetic-${name}-1!`,
      }));
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblAccounts');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();

    const form = panel.locator('#frmSearchAccount');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/search');
    await expect(form).toHaveAttribute('data-action-route', route);
    await expect(form).toHaveAttribute('data-target', '#data-table-tblAccounts');
    await form.locator('label[for^="search-"]').first().click();
    const input = form.locator('input[name="search"]');
    // Two synthetic accounts exercise the real pager with one result per page.
    await form.locator('input[name="count"]').evaluate((element: HTMLInputElement) => { element.value = '1'; });

    const dispatch = async (control: () => Promise<void>, query: string, start: string) => {
      const pendingResponse = page.waitForResponse((response) => matchesSearch(new URL(response.url())));
      await control();
      const response = await pendingResponse;
      const params = new URL(response.url()).searchParams;
      expect(response.request().method()).toBe('GET');
      expect(params.get('search')).toBe(query);
      expect(params.get('start')).toBe(start);
      expect(params.get('count')).toBe('1');
      expect(params.get('isAjax')).toBe('1');
      expect(response.status()).toBe(200);
      return response.json();
    };

    const assertPage = async (body: { status: string; data: { html: string } }, index: number) => {
      expect(body).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
      expect(await extractRowIds(page, body.data.html)).toEqual([String(ids[index])]);
      await expect(grid.locator('tr[data-item-id]')).toHaveCount(1);
      await expect(grid.locator(`tr[data-item-id="${ids[index]}"]`)).toBeVisible();
    };

    await input.fill(token);
    await assertPage(await dispatch(() => input.press('Enter'), token, '0'), 0);

    const next = grid.locator('#btn-pager-next[data-onclick="appMgmt/nav"]');
    await expect(next).toHaveAttribute('data-action-form', 'frmSearchAccount');
    await expect(next).toHaveAttribute('data-start', '1');
    await expect(next).toHaveAttribute('data-count', '1');
    await assertPage(await dispatch(() => next.click(), token, '1'), 1);

    await page.route(matchesSearch, replyWithError);
    const assertError = async (body: unknown, query: string) => {
      expect(body).toEqual({ status: 'ERROR', description: message, data: null });
      await expect(grid.locator('p.error.round')).toContainText(message);
      await expect(grid.locator('tr[data-item-id]')).toHaveCount(0);
      await expect(panel).toHaveClass(/is-active/);
      await expect(input).toHaveValue(query);
    };

    const previous = grid.locator('#btn-pager-prev[data-onclick="appMgmt/nav"]');
    await expect(previous).toHaveAttribute('data-action-form', 'frmSearchAccount');
    await assertError(await dispatch(() => previous.click(), token, '0'), token);

    message = 'Synthetic Account Manager form error';
    const attemptedQuery = `${token}-Error`;
    await input.fill(attemptedQuery);
    await assertError(await dispatch(() => input.press('Enter'), attemptedQuery, '0'), attemptedQuery);
  } finally {
    await page.unroute(matchesSearch, replyWithError);
    if (security) {
      await cleanupSyntheticAccountsAndHistory(page, security, ids, token);
    }
    tracker.dispose();
  }
});
