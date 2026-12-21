// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

const childId = FIXTURE.ids.accounts.child;
const favorite = `#search-rows #btn-favorite-${childId}`;

test('a late sort cannot replace the filtered results or their live summary', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context);
  let release!: () => void;
  const pending = new Promise<void>(resolve => { release = resolve; });
  try {
    await openSeededShell(page, tracker, session);
    await expect(page.locator(favorite)).toHaveCount(1);
    let held = false;
    await page.route(url => parseActionRoute(url.href) === 'account/search', async route => {
      const response = await route.fetch();
      expect(response.ok()).toBe(true);
      held = true;
      await pending;
      await route.fulfill({ response });
    }, { times: 1 });

    const since = Date.now();
    await page.locator('#data-search-header .sp-sort-label').first().click();
    await expect.poll(() => held).toBe(true);
    await page.locator('#search').fill('E2E_No_Such_Account_2129');
    await page.locator('#frmSearch').evaluate(form => (form as HTMLFormElement).requestSubmit());
    const empty = page.locator('#res-content .sp-search-empty__summary');
    await expect(empty).toHaveCount(1);
    const summary = (await empty.innerText()).trim();
    release();
    await tracker.waitForQuiet(since);
    expect(tracker.actionCount('account/search', since)).toBe(2);
    await expect(page.locator(favorite)).toHaveCount(0);
    await expect(empty).toHaveText(summary);
    await expect(page.locator('#search-results-status')).toHaveText(summary);
  } finally {
    release();
    tracker.dispose();
  }
});

test('duplicate favorite clicks send one write and allow retry after rejection', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context);
  let release!: () => void;
  const pending = new Promise<void>(resolve => { release = resolve; });
  try {
    await openSeededShell(page, tracker, session);
    const button = page.locator(favorite);
    await expect(button).toHaveAttribute('aria-pressed', /^(true|false)$/);
    const initial = await button.getAttribute('aria-pressed');
    const action = `accountFavorite/${initial === 'true' ? 'unmark' : 'mark'}/${childId}`;
    const writes: string[] = [];
    // Keep every favorite POST local to the browser. The seeded account is unchanged.
    await page.route(url => url.pathname.endsWith('/index.php'), async route => {
      const request = route.request();
      const name = new URLSearchParams(request.postData() ?? '').get('r') ?? new URL(request.url()).searchParams.get('r');
      if (!name?.startsWith('accountFavorite/')) return route.fallback();
      expect(request.method()).toBe('POST');
      writes.push(name);
      const first = writes.length === 1;
      await pending;
      await route.fulfill({ json: { status: first ? 'ERROR' : 'OK', description: 'Synthetic favorite response' } });
    });

    await button.evaluate(node => {
      (node as HTMLButtonElement).click();
      (node as HTMLButtonElement).click();
    });
    await expect.poll(() => writes.length).toBeGreaterThan(0);
    release();
    await expect(page.locator('.toast-error')).toContainText('Synthetic favorite response');
    expect(writes).toEqual([action]);
    await expect(button).toHaveAttribute('aria-pressed', initial!);
    await button.click();
    await expect(button).toHaveAttribute('aria-pressed', initial === 'true' ? 'false' : 'true');
    expect(writes).toEqual([action, action]);
  } finally {
    release();
    tracker.dispose();
  }
});
