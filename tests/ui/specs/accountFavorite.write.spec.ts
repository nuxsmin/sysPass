// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Route } from '@playwright/test';
import { createSyntheticAccount, getSecurityContext, uniqueSuffix } from '../src/account-manager-fixtures';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

test('mark and unmark a favorite through the rendered search result', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });

  try {
    await openSeededShell(page, tracker, session);
    const suffix = uniqueSuffix();
    const name = `Synthetic favorite ${suffix}`;
    const itemId = await createSyntheticAccount(page, await getSecurityContext(page), {
      name,
      login: `ui-favorite-${suffix}`,
      password: `Favorite1-${suffix}!`,
    });

    await page.locator('#search').fill(name);
    const [search] = await Promise.all([
      page.waitForResponse(response => response.request().method() === 'GET'
        && parseActionRoute(response.url()) === 'account/search'),
      page.locator('#search').press('Enter'),
    ]);
    expect(search.status()).toBe(200);

    const selector = `button#btn-favorite-${itemId}.icon-favorite`;
    const favorite = page.locator(`#search-rows ${selector}`);
    await expect(favorite).toHaveAttribute('data-item-id', String(itemId));
    await expect(favorite).toHaveAttribute('data-status', 'off');
    await expect(favorite).toHaveAttribute('aria-pressed', 'false');
    await expect(favorite).toHaveAttribute('data-action-route-on', 'accountFavorite/mark');
    await expect(favorite).toHaveAttribute('data-action-route-off', 'accountFavorite/unmark');

    for (const [action, state, icon] of [
      ['mark', 'on', 'star'],
      ['unmark', 'off', 'star_border'],
    ] as const) {
      const route = `accountFavorite/${action}/${itemId}`;
      await test.step(`reject ${action}`, async () => {
        await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        const rejected = { status: 'ERROR', description: `Synthetic favorite ${action} rejected`, data: null };
        let interceptions = 0;
        const rejectFavorite = async (requestRoute: Route) => {
          const request = requestRoute.request();
          const payload = new URLSearchParams(request.postData() ?? '');
          if (request.method() !== 'POST' || payload.get('r') !== route) {
            await requestRoute.fallback();
            return;
          }
          expect(payload.getAll('r')).toEqual([route]);
          expect(payload.getAll('isAjax')).toEqual(['1']);
          interceptions++;
          await requestRoute.fulfill({ status: 200, json: rejected });
        };
        await page.route('**/index.php', rejectFavorite);
        const since = Date.now();
        try {
          await favorite.click();
          await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(rejected.description);
          await tracker.waitForQuiet(since);
          await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
          await expect(favorite).toHaveText(action === 'mark' ? 'star_border' : 'star');
          await expect(favorite).toHaveAttribute('aria-pressed', String(action === 'unmark'));
          expect(interceptions).toBe(1);
        } finally {
          await page.unroute('**/index.php', rejectFavorite);
        }
      });

      await test.step(action, async () => {
        await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        const { sk } = await getSecurityContext(page);
        const [response] = await Promise.all([
          page.waitForResponse(candidate => candidate.request().method() === 'POST'
            && new URLSearchParams(candidate.request().postData() ?? '').get('r') === route),
          favorite.click(),
        ]);
        const payload = new URLSearchParams(response.request().postData() ?? '');
        expect(new URL(response.url()).pathname).toMatch(/\/index\.php$/);
        expect(payload.getAll('r')).toEqual([route]);
        expect(payload.getAll('isAjax')).toEqual(['1']);
        expect([...payload.keys()].every(key => ['r', 'isAjax', 'sk'].includes(key))).toBe(true);
        expect(response.status()).toBe(200);
        const result = await response.json();
        expect(result).toEqual({ status: 'OK', description: expect.any(String), data: null });
        expect(result.description.trim()).not.toBe('');
        await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
        await expect(favorite).toHaveText(icon);
        await expect(favorite).toHaveAttribute('aria-pressed', String(state === 'on'));

        const read = await page.request.get('/index.php', {
          params: { r: 'account/search', search: name, isAjax: '1', sk: sk ?? '' },
        });
        expect(read.status()).toBe(200);
        const persisted = await read.json();
        expect(persisted.status).toBe('OK');
        expect(typeof persisted.data?.html).toBe('string');
        const persistedState = await page.evaluate(({ html, selector }) => {
          const document = new DOMParser().parseFromString(html, 'text/html');
          return document.querySelector(selector)?.getAttribute('data-status');
        }, { html: persisted.data.html as string, selector });
        expect(persistedState).toBe(state);
      });
    }
  } finally {
    tracker.dispose();
  }
});
