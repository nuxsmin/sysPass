// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { test, expect } from '../src/session';
import { FIXTURE } from '../src/fixture';
import { accountViewContract } from '../src/contracts';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { openSeededShell } from '../src/tier-b';

const accountId = FIXTURE.ids.accounts.child;
const details = {
  accountId,
  accountName: FIXTURE.names.childAccount,
  parentAccount: FIXTURE.names.parentAccount,
  childFile: FIXTURE.names.childFile,
};
const mounted = '#content > [data-sp-view="account-view"][data-sp-mounted="account-view"]';

test('account view mounts once, rejects invalid roots and clears reveal on dismissal and replacement', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context);
  try {
    await openSeededShell(page, tracker, session);
    const direct = accountViewContract({mode: 'direct', ...details});
    tracker.setContract(direct);
    const start = Date.now();
    await page.goto(`/index.php?r=account/view/${accountId}`);
    await tracker.waitForReady(direct, start);

    expect(await page.evaluate(id => {
      const binder = (0, eval)('sysPass').viewBinders;
      const root = document.querySelector('#content > [data-sp-view]')!;
      const html = root.outerHTML;
      return [
        html.replace('data-sp-view', 'data-missing'),
        html.replace('account-view', 'constructor'),
        html.replace('account-view', 'account-search'),
        html + '<div></div>',
        html + 'stray text',
        '<div data-sp-view="account-view">' + html + '</div>',
      ].every(renderedMarkup => binder.accountFragment({status: 'OK', data: {renderedMarkup}}, id) === null);
    }, accountId)).toBe(true);

    const contract = accountViewContract({mode: 'in-shell', ...details});
    tracker.setContract(contract);
    for (const action of ['close', 'escape', 'navigate']) {
      const root = page.locator(mounted);
      const old = await root.elementHandle();
      expect(await root.evaluate(node => {
        const binder = (0, eval)('sysPass').viewBinders;
        return binder.mount(node.parentElement, 'account-view') && binder.mount(node.parentElement, 'account-view');
      })).toBe(true);
      const since = Date.now();
      await root.locator('[data-onclick="account/viewPass"]').first().evaluate(node => (node as HTMLElement).click());
      const dialog = page.locator('#box-popup.sp-account-password-reveal');
      await expect(dialog).toBeVisible();
      const retained = await dialog.elementHandle();
      expect(tracker.actionCount('account/viewPass', since)).toBe(1);
      if (action === 'close') await dialog.locator('.btn-popup-close').click();
      if (action === 'escape') await page.keyboard.press('Escape');
      if (action !== 'navigate') await expect(dialog).toHaveCount(0);

      const navigation = Date.now();
      await page.evaluate(id => {
        (0, eval)('sysPassApp').actions.getContent({r: ['account/view', id]}, 'account');
      }, accountId);
      await tracker.waitForReady(contract, navigation);
      await expect(dialog).toHaveCount(0);
      expect(await retained!.evaluate(node => !node.isConnected && !node.childNodes.length)).toBe(true);
      expect(await old!.evaluate(node => !node.isConnected && !node.hasAttribute('data-sp-mounted')
        && !node.querySelector('select.selectized'))).toBe(true);
    }
    expect(tracker.actionCount('accountFile/list', start)).toBe(4);
    expect(tracker.actionCount('items/accountsUser', start)).toBe(4);
  } finally {
    tracker.dispose();
  }
});

for (const mode of ['direct', 'in-shell'] as const) {
  test(`account readiness rejects suppressed ${mode} initialization with the title present`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context);
    try {
      await openSeededShell(page, tracker, session);
      const contract = accountViewContract({mode, ...details});
      tracker.setContract(contract);
      const since = Date.now();
      if (mode === 'direct') {
        await page.route(url => parseActionRoute(url.href) === 'account/view', async route => {
          const response = await route.fetch();
          await route.fulfill({response, body: (await response.text()).replace('data-sp-view="account-view"', '')});
        });
        await page.goto(`/index.php?r=account/view/${accountId}`);
        await expect(page.locator(mounted)).toHaveCount(0);
      } else {
        await page.evaluate(() => { (0, eval)('sysPassApp').actions.account.listFiles = () => {}; });
        await page.locator(`#search-rows [data-onclick="account/view"][data-item-id="${accountId}"]`).first().click();
        await expect(page.locator(mounted)).toHaveCount(1);
        await tracker.waitForActions(['account/viewFragment', 'items/accountsUser'], since, Date.now() + 5000);
      }
      await expect(page.locator('#title')).toContainText('Account Details');
      await expect(tracker.waitForReady(contract, since, Date.now() + 750)).rejects.toThrow(
        mode === 'direct' ? /data-sp-view/ : /accountFile\/list/,
      );
      expect(tracker.actionCount('accountFile/list', since)).toBe(0);
    } finally {
      tracker.dispose();
    }
  });
}
