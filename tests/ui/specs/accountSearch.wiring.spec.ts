// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { createSyntheticAccount, getSecurityContext, uniqueSuffix } from '../src/account-manager-fixtures';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

test('account search controls apply client, favorites and page-size filters', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const results = page.locator('#res-content');
  const rows = results.locator('#search-rows .account-label');
  const liveStatus = page.locator('#search-results-status');

  async function search(parameter: string, value: string, activate: () => Promise<void>): Promise<void> {
    const [response] = await Promise.all([
      page.waitForResponse(candidate => parseActionRoute(candidate.url()) === 'account/search'),
      activate(),
    ]);
    expect(response.request().method()).toBe('GET');
    expect(new URL(response.url()).searchParams.getAll(parameter)).toEqual([value]);
    expect(response.status()).toBe(200);
    const body = await response.json();
    expect(body.status).toBe('OK');
    expect(typeof body.data?.html).toBe('string');
    const summary = await page.evaluate((html: string) => {
      const fragment = new DOMParser().parseFromString(html, 'text/html');
      return fragment.querySelector('.sp-pager__summary, .sp-search-empty__summary')?.textContent?.trim() ?? '';
    }, body.data.html);
    expect(summary).not.toBe('');
    await expect(liveStatus).toHaveText(summary);
  }

  try {
    await openSeededShell(page, tracker, session);
    const security = await getSecurityContext(page);
    const prefix = `Synthetic search ${uniqueSuffix()}`;
    for (let index = 1; index <= 4; index++) {
      await createSyntheticAccount(page, security, {
        name: `${prefix} ${index}`,
        login: `${prefix} login ${index}`,
        password: `SyntheticSearch1-${index}!`,
      });
    }

    await page.locator('#search').fill(prefix);
    await search('search', prefix, () => page.locator('#search').press('Enter'));
    await expect(rows).toHaveCount(4);

    await test.step('change the results per page', async () => {
      await search('rpp', '3', () => page.locator('#rpp').press('Home'));
      await expect(rows).toHaveCount(3);
      await expect(results.locator('#btn-pager-next')).toBeEnabled();
      await expect(page.locator('#txt-slider')).toHaveText('3');
    });

    await test.step('toggle the favorites filter', async () => {
      const favorites = page.locator('#btn-favorite');
      await expect(favorites).toHaveAttribute('aria-pressed', 'false');
      await search('searchfav', '1', () => favorites.click());
      await expect(favorites).toHaveAttribute('aria-pressed', 'true');
      await expect(results.locator('.sp-search-empty')).toBeVisible();
      await expect(rows).toHaveCount(0);
      await search('searchfav', '0', () => favorites.click());
      await expect(favorites).toHaveAttribute('aria-pressed', 'false');
      await expect(rows).toHaveCount(3);
    });

    await test.step('select a client with no matching accounts', async () => {
      const client = String(FIXTURE.ids.clients.secondary);
      await page.locator('#client + .selectize-control .selectize-input').click();
      await search('client', client, () =>
        page.locator(`.selectize-dropdown:visible [data-selectable][data-value="${client}"]`).click(),
      );
      await expect(page.locator('#client')).toHaveValue(client);
      await expect(results.locator('.sp-search-empty')).toBeVisible();
      await expect(rows).toHaveCount(0);
    });
  } finally {
    tracker.dispose();
  }
});
