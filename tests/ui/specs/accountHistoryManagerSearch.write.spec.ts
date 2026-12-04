// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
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

test('Account History Manager search and pager render results and rejection feedback', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const token = `History-Search-${uniqueSuffix()}`;
  const names = [`${token}-A`, `${token}-B`];
  const createdIds: number[] = [];
  let security: SecurityContext | undefined;
  const route = 'accountHistoryManager/search';
  const matchesSearch = (url: URL) => parseActionRoute(url.href) === route;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    security = await getSecurityContext(page);
    for (const name of names) {
      const id = await createSyntheticAccount(page, security, {
        name,
        login: name,
        password: `Synthetic-${name}-1!`,
      });
      createdIds.push(id);
      const deletion = await page.request.get('/index.php', {
        params: { r: `accountManager/delete/${id}`, sk: security.sk, isAjax: '1' },
        headers: { 'X-CSRF': security.csrf },
      });
      expect(deletion.status()).toBe(200);
      expect(await deletion.json()).toMatchObject({ status: 'OK' });
    }

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblAccountsHistory');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();

    const form = panel.locator('#frmSearchAccountHistory');
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/search');
    await expect(form).toHaveAttribute('data-action-route', route);
    await expect(form).toHaveAttribute('data-target', '#data-table-tblAccountsHistory');
    await form.locator('label[for^="search-"]').first().click();
    const input = form.locator('input[name="search"]');
    // Two snapshots suffice when the search requests one row per page.
    await form.locator('input[name="count"]').evaluate((element: HTMLInputElement) => { element.value = '1'; });

    const submit = async (control: () => Promise<void>, query: string, start: string) => {
      const responsePromise = page.waitForResponse((response) => matchesSearch(new URL(response.url())));
      await control();
      const response = await responsePromise;
      const params = new URL(response.url()).searchParams;
      expect(response.request().method()).toBe('GET');
      expect(params.get('search')).toBe(query);
      expect(params.get('start')).toBe(start);
      expect(params.get('count')).toBe('1');
      expect(params.get('isAjax')).toBe('1');
      expect(response.status()).toBe(200);
      return response.json();
    };

    const readResult = async (body: { status: string; data: { html: string } }) => {
      expect(body).toMatchObject({ status: 'OK', data: { html: expect.any(String) } });
      const rows = await extractRowIds(page, body.data.html);
      expect(rows).toHaveLength(1);
      const renderedRow = grid.locator(`tr[data-item-id="${rows[0]}"]`);
      await expect(renderedRow).toBeVisible();
      await expect(grid.locator('tr[data-item-id]')).toHaveCount(1);
      return { id: rows[0], text: await renderedRow.innerText() };
    };

    await input.fill(token);
    const first = await readResult(await submit(() => input.press('Enter'), token, '0'));
    const next = grid.locator('#btn-pager-next[data-onclick="appMgmt/nav"]');
    await expect(next).toHaveAttribute('data-action-form', 'frmSearchAccountHistory');
    await expect(next).toHaveAttribute('data-start', '1');
    await expect(next).toHaveAttribute('data-count', '1');
    const second = await readResult(await submit(() => next.click(), token, '1'));
    expect(second.id).not.toBe(first.id);
    for (const name of names) {
      expect([first.text, second.text].filter((text) => text.includes(name))).toHaveLength(1);
    }

    let message = 'Synthetic history pager rejection';
    await page.route(matchesSearch, (intercepted) => intercepted.fulfill({
      status: 200,
      json: { status: 'ERROR', description: message, data: null },
    }));
    const assertRejection = async (body: unknown, query: string) => {
      expect(body).toEqual({ status: 'ERROR', description: message, data: null });
      await expect(grid.locator('p.error.round')).toContainText(message);
      await expect(grid.locator('tr[data-item-id]')).toHaveCount(0);
      await expect(panel).toHaveClass(/is-active/);
      await expect(input).toHaveValue(query);
    };

    const previous = grid.locator('#btn-pager-prev[data-onclick="appMgmt/nav"]');
    await expect(previous).toHaveAttribute('data-action-form', 'frmSearchAccountHistory');
    await assertRejection(await submit(() => previous.click(), token, '0'), token);

    message = 'Synthetic history search rejection';
    const rejectedQuery = `${token}-Rejected`;
    await input.fill(rejectedQuery);
    await assertRejection(await submit(() => input.press('Enter'), rejectedQuery, '0'), rejectedQuery);
  } finally {
    await page.unroute(matchesSearch);
    if (security) {
      await cleanupSyntheticAccountsAndHistory(page, security, createdIds, token);
    }
    tracker.dispose();
  }
});
