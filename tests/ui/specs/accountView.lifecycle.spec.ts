// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { test, expect } from '../src/session';
import { FIXTURE } from '../src/fixture';
import { accountCreateContract, accountEditContract, accountViewContract } from '../src/contracts';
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

for (const action of ['create', 'view'] as const) {
  test(`Enter from Search focuses Name on account ${action} and keeps it through initialization`, async ({
    sessionPage: {page, context, session},
  }) => {
    const tracker = new ActionTracker(page, context);
    try {
      await openSeededShell(page, tracker, session);
      const contract = action === 'create'
        ? accountCreateContract({mode: 'in-shell', ...details})
        : accountViewContract({mode: 'in-shell', ...details});
      tracker.setContract(contract);
      const trigger = action === 'create'
        ? page.locator('#btn-search-create')
        : page.locator(`#search-rows button[data-onclick="account/view"][data-item-id="${accountId}"]:visible`).first();
      await trigger.focus();
      await expect(trigger).toBeFocused();
      const since = Date.now();
      await page.keyboard.press('Enter');
      const name = page.locator('#content #frmAccount input#name');
      await expect(name).toBeVisible();
      expect(await name.evaluate(node => node === document.activeElement)).toBe(true);
      await tracker.waitForReady(contract, since);
      await expect(name).toBeFocused();
    } finally {
      tracker.dispose();
    }
  });
}

for (const action of ['copy', 'editPass'] as const) {
  test(`Back from account ${action} returns directly to its launcher in Account Details`, async ({
    sessionPage: {page, context, session},
  }) => {
    const tracker = new ActionTracker(page, context);
    try {
      await openSeededShell(page, tracker, session);
      // The linked child gets its password from the parent and has no password editor.
      const sourceId = FIXTURE.ids.accounts.parent;
      await page.locator(`#search-rows button[data-onclick="account/view"][data-item-id="${sourceId}"]:visible`).first().click();
      const launcher = page.locator(`.item-actions [data-onclick="account/${action}"][data-item-id="${sourceId}"]`).first();
      if (action === 'copy') await page.locator('#actions-menu-account').click();
      await launcher.click();
      await expect(page.locator(action === 'copy' ? '#frmAccount[data-copy-source-id]' : '#frmEditPass')).toBeVisible();
      await page.evaluate(() => {
        document.addEventListener('focusin', event => {
          const target = event.target as HTMLElement;
          if (target.matches('#frmAccount #name')) target.dataset.receivedFocus = 'true';
        });
      });
      const back = Date.now();
      await page.locator('.sp-account-page .btn-back').first().press('Enter');
      await expect(page.locator(mounted + ' #frmAccount')).toHaveAttribute('data-item-id', String(sourceId));
      await tracker.waitForQuiet(back);
      await expect(launcher).toBeFocused();
      await expect(page.locator('#frmAccount #name')).not.toHaveAttribute('data-received-focus', 'true');
    } finally {
      tracker.dispose();
    }
  });
}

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
      ].every(renderedMarkup => binder.fragment({status: 'OK', data: {renderedMarkup}}, {view: 'account-view', id}) === null);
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

for (const action of ['create', 'edit'] as const) {
  const view = 'account-' + action;
  const route = 'account/' + action + 'Fragment';
  const pageRoute = 'account/' + action + (action === 'edit' ? '/' + accountId : '');
  const contract = action === 'edit'
    ? accountEditContract({mode: 'in-shell', ...details})
    : accountCreateContract({mode: 'in-shell', ...details});

  test(view + ' rejects missing dispatch in a Fragment and a missing direct binder', async ({
    sessionPage: {page, context, session},
  }) => {
    const tracker = new ActionTracker(page, context);
    try {
      await openSeededShell(page, tracker, session);
      tracker.setContract(contract);
      const old = await page.locator('#content > [data-sp-mounted="account-search"]').elementHandle();
      const trigger = page.locator('#btn-search-create');
      await trigger.focus();
      await page.route(url => parseActionRoute(url.href) === route, async intercepted => {
        const response = await intercepted.fetch();
        const json = await response.json();
        json.data.renderedMarkup = json.data.renderedMarkup.replace('data-onsubmit="account/save"', '');
        await intercepted.fulfill({response, json});
      });
      const since = Date.now();
      await page.evaluate(({action, accountId}) => {
        const r = action === 'edit' ? ['account/edit', accountId] : 'account/create';
        (0, eval)('sysPassApp').actions.getContent({r}, 'account');
      }, {action, accountId});
      await tracker.waitForActions([route], since, Date.now() + 5000);
      await expect(tracker.waitForReady(contract, since, Date.now() + 750)).rejects.toThrow();
      expect(await old!.evaluate(node => node.isConnected)).toBe(true);
      await expect(trigger).toBeFocused();
      expect(tracker.actionCount('items/accountsUser', since)).toBe(0);
    } finally {
      tracker.dispose();
    }
    const direct = new ActionTracker(page, context, {sessionEstablished: true});
    try {
      const expected = action === 'edit'
        ? accountEditContract({mode: 'direct', ...details})
        : accountCreateContract({mode: 'direct', ...details});
      direct.setContract(expected);
      await page.route(url => url.searchParams.get('r') === pageRoute, async intercepted => {
        const response = await intercepted.fetch();
        await intercepted.fulfill({response, body: (await response.text()).replace('data-sp-view', 'data-missing')});
      });
      const since = Date.now();
      await page.goto('/index.php?r=' + pageRoute);
      await expect(page.locator('#frmAccount')).toHaveCount(1);
      await expect(direct.waitForReady(expected, since, Date.now() + 750)).rejects.toThrow(/data-sp-view/);
      expect(direct.actionCount('items/accountsUser', since)).toBe(0);
      expect(direct.actionCount('accountFile/list', since)).toBe(0);
    } finally {
      direct.dispose();
    }
  });
}

test('replacing Edit clears its reveal, password fields, handlers and widgets before Create mounts once', async ({
  sessionPage: {page, context, session},
}) => {
  const tracker = new ActionTracker(page, context);
  try {
    await openSeededShell(page, tracker, session);
    const edit = accountEditContract({mode: 'direct', ...details});
    tracker.setContract(edit);
    const start = Date.now();
    await page.goto('/index.php?r=account/edit/' + accountId);
    await tracker.waitForReady(edit, start);
    const old = await page.locator('#content > [data-sp-mounted="account-edit"]').elementHandle();
    const fields = await old!.evaluateHandle(node => {
      for (const field of Array.from(node.querySelectorAll<HTMLInputElement>('input[type=password]'))) {
        field.value = 'synthetic';
        field.dispatchEvent(new Event('input'));
      }
      // Model prefilled custom fields independently of the seeded account's configuration.
      const form = node.querySelector('#frmAccount')!;
      const field = (type: string, className = '') => {
        const input = document.createElement('input');
        input.type = type;
        input.className = className;
        input.defaultValue = 'synthetic-default';
        input.value = 'synthetic-edit';
        form.append(input);
        return input;
      };
      const masked = field('password');
      const revealed = field('password', 'passwordfield__input');
      revealed.type = 'text';
      Object.assign(revealed.dataset, {pass: revealed.value, encryptedPass: 'synthetic-copy', length: '14'});
      const readonly = field('password', 'passwordfield__input-show');
      readonly.readOnly = true;
      readonly.type = 'text';
      return {sensitive: [masked, revealed, readonly], ordinary: field('text')};
    });
    await page.locator('#content [data-onclick="account/viewPass"]').first().evaluate(node => (node as HTMLElement).click());
    const dialog = page.locator('#box-popup.sp-account-password-reveal');
    await expect(dialog).toBeVisible();
    const retained = await dialog.elementHandle();
    const create = accountCreateContract({mode: 'in-shell', ...details});
    tracker.setContract(create);
    const since = Date.now();
    await page.evaluate(() => {
      (0, eval)('sysPassApp').actions.getContent({r: 'account/create'}, 'account');
    });
    await tracker.waitForReady(create, since);
    expect(await retained!.evaluate(node => !node.isConnected && !node.childNodes.length)).toBe(true);
    expect(await fields.evaluate(({sensitive, ordinary}) => ({
      cleared: sensitive.every(input => !input.value && !input.defaultValue && !input.hasAttribute('value')
        && !input.matches('[data-pass], [data-encrypted-pass], [data-length]')),
      preserved: ordinary.value === 'synthetic-edit' && ordinary.defaultValue === 'synthetic-default',
    }))).toEqual({cleared: true, preserved: true});
    expect(await old!.evaluate(node => !node.isConnected && !node.hasAttribute('data-sp-mounted')
      && !node.querySelector('select.selectized, input[data-pass], input[data-encrypted-pass]')
      && Array.from(node.querySelectorAll<HTMLInputElement>('input[type=password]')).every(field => !field.value))).toBe(true);
    expect(tracker.actionCount('items/accountsUser', since)).toBe(1);
    expect(tracker.actionCount('accountFile/list', since)).toBe(0);
  } finally {
    tracker.dispose();
  }
});
