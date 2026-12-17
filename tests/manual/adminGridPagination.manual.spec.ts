// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { BrowserContext, Page } from '@playwright/test';
import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

const grids = [
  { index: TIER_B_INDEX_CASES.itemManager, id: 'tblItemPreset', route: 'itemPreset/search' },
  { index: TIER_B_INDEX_CASES.securityManager, id: 'tblTracks', route: 'track/search' },
];
const themes = ['light', 'dark'];

function actionIs(url: string, route: string) {
  return new URL(url).searchParams.get('r') === route;
}

async function openGrid(page: Page, context: BrowserContext, spec: typeof grids[number], theme: string) {
  const tracker = new ActionTracker(page, context, { sessionEstablished: true });
  try {
    await navigateTierBIndex(page, tracker, spec.index);
  } finally {
    tracker.dispose();
  }
  await page.locator('body.sp-app').evaluate((body, palette) => { body.dataset.theme = palette; }, theme);
  const grid = page.locator(`#data-table-${spec.id}`);
  const panel = await grid.locator('xpath=ancestor::*[@role="tabpanel"][1]').getAttribute('id');
  await page.locator(`[role="tab"][aria-controls="${panel}"]`).click();
  return { grid, form: page.locator(`form[data-action-route="${spec.route}"]`) };
}

test('administrative grids distinguish empty, filtered, populated and failed reads', async ({
  sessionPage: { page, context, session }, isolatedPage,
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
  } finally {
    tracker.dispose();
  }

  await test.step('Read both grids in both palettes', async () => {
    for (const theme of themes) {
      for (const spec of grids) {
        const { grid } = await openGrid(page, context, spec, theme);
        await expect(grid.locator('.sp-pager__summary')).toHaveText('Results: 0');
        await expect(grid.locator('.sp-pager__pages, .btn-action-pager, .sp-pager__filter')).toHaveCount(0);
      }
    }

    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: app.sk.get(), csrf: app.config.CSRF };
    });
    for (const priority of ['121', '122']) {
      const response = await page.request.post('/index.php?r=itemPreset/saveCreate', {
        headers: { 'X-CSRF': security.csrf },
        form: { type: 'session.timeout', user_id: String(FIXTURE.ids.users.admin), ip_address: '127.0.0.1',
          timeout: '300', priority, sk: security.sk, isAjax: '1' },
      });
      expect(response.status()).toBe(200);
      expect((await response.json()).status).toBe('OK');
    }

    const login = isolatedPage.page;
    await login.goto('/index.php?r=login/index', { waitUntil: 'domcontentloaded' });
    await login.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true");
    await login.locator('#user').fill('synthetic-invalid-user');
    await login.locator('#pass').fill('synthetic-invalid-password');
    const rejectedLogin = login.waitForResponse(response => actionIs(response.url(), 'login/login'));
    await login.locator('#btnLogin').click();
    expect((await (await rejectedLogin).json()).status).toBe('ERROR');

    for (const theme of themes) {
      for (const spec of grids) {
        const { grid, form } = await openGrid(page, context, spec, theme);
        const summary = grid.locator('.sp-pager__summary');
        const pager = grid.locator('.sp-pager__pages');
        const search = form.locator('[name="search"]');
        const waitForRead = () => page.waitForResponse(response => actionIs(response.url(), spec.route));
        const submit = () => form.evaluate((element: HTMLFormElement) => element.requestSubmit());
        const successfulRead = async (trigger: () => Promise<unknown>) => {
          const reading = waitForRead();
          await trigger();
          const response = await reading;
          expect(response.status()).toBe(200);
          expect((await response.json()).status).toBe('OK');
        };

        await expect(summary).toHaveText(/^\s*Results: 1–\d+ \/ [1-9]\d*\s*$/);
        await expect(pager).toHaveText(/^\s*Page 1 \/ [1-9]\d* \(\d+\)\s*$/);
        if (spec.id === 'tblItemPreset') {
          await form.locator('[name="count"]').evaluate(element => { (element as HTMLInputElement).value = '1'; });
          await successfulRead(submit);
          await expect(pager).toHaveText('Page 1 / 2 (1)');
          await successfulRead(() => grid.locator('#btn-pager-next').click());
          await expect(pager).toHaveText('Page 2 / 2 (1)');
          await successfulRead(() => grid.locator('#btn-pager-first').click());
          await expect(pager).toHaveText('Page 1 / 2 (1)');
        }

        const populatedSummary = (await summary.innerText()).trim();
        await form.locator('label[id^="btn-search-"]').click();
        await search.fill('pager-audit-no-matching-result');
        await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        const badToken = '**/index.php?**';
        await page.route(badToken, async route => {
          const request = route.request();
          await route.continue(actionIs(request.url(), spec.route)
            ? { headers: { ...request.headers(), 'x-csrf': 'invalid-synthetic-token' } }
            : {});
        });
        try {
          const reading = waitForRead();
          await submit();
          const rejected = await reading;
          expect(rejected.status()).toBe(500);
          expect(await rejected.json()).toMatchObject({ status: 'ERROR', description: 'Invalid request token' });
          await expect(page.locator('.toast-error').last()).toBeVisible();
          await expect(summary).toHaveText(populatedSummary);
          await expect(search).toHaveValue('pager-audit-no-matching-result');
        } finally {
          await page.unroute(badToken);
          await page.locator('#toast-container').evaluateAll(nodes => nodes.forEach(node => node.remove()));
        }

        await successfulRead(submit);
        await expect(summary).toHaveText('Results: 0');
        await expect(grid.locator('.sp-pager__filter')).toHaveText('Filter ON');
        await expect(grid.locator('.sp-pager__pages, .btn-action-pager')).toHaveCount(0);
        await successfulRead(() => form.locator('button[type="reset"]').click());
        await expect(summary).toHaveText(populatedSummary);
        await expect(pager).toBeVisible();
      }
    }
  });
});
