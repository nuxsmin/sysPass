// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Page } from '@playwright/test';

import { FIXTURE, RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell } from '../src/tier-b';

async function createDisposableAccount(
  page: Page,
  tracker: ActionTracker,
  session: Parameters<typeof openSeededShell>[2],
): Promise<{ id: number; sk: string; csrf: string }> {
  await openSeededShell(page, tracker, session);

  const createResponsePromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'GET' && parseActionRoute(response.url()) === 'account/create',
  );
  await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
  const createResponse = await createResponsePromise;
  expect(createResponse.status()).toBe(200);

  await expect(page.locator('#frmAccount')).toHaveAttribute('data-action-route', 'account/saveCreate');
  await expect(page.locator('#client_id + .selectize-control')).toHaveCount(1);
  await expect(page.locator('#category_id + .selectize-control')).toHaveCount(1);
  await expect(page.locator('#wrap-loading')).toBeHidden();
  const since = Date.now();

  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  await page.locator('#name').fill(`FilesEmpty ${suffix}`);
  await page.locator('#login').fill(`files-empty-${suffix}`);

  for (const [selector, value] of [
    ['#client_id', FIXTURE.ids.clients.primary],
    ['#category_id', FIXTURE.ids.categories.primary],
  ] as const) {
    const applied = await page.locator(selector).evaluate((element, selected) => {
      const select = element as HTMLSelectElement & {
        selectize?: { setValue(val: string, silent?: boolean): void };
      };
      if (!select.selectize) return false;
      select.selectize.setValue(String(selected), true);
      return true;
    }, value);
    expect(applied).toBe(true);
  }

  await page.locator('#frmAccount input[name="password"]').fill(`Empty-${suffix}!`);
  await page.locator('#frmAccount input[name="password_repeat"]').fill(`Empty-${suffix}!`);

  const responsePromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === 'account/saveCreate',
  );
  await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
  const response = await responsePromise;
  expect(response.status()).toBe(200);
  const envelope = (await response.json()) as { status?: string; data?: { itemId?: number } };
  expect(envelope.status).toBe('OK');
  expect(envelope.data?.itemId).toBeGreaterThan(0);

  await tracker.waitForQuiet(since);

  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
  });

  return { id: envelope.data!.itemId!, sk: security.sk, csrf: security.csrf };
}

async function deleteDisposableAccount(
  page: Page,
  account: Awaited<ReturnType<typeof createDisposableAccount>>,
): Promise<void> {
  const response = await page.request.post(`/index.php?r=account/saveDelete/${account.id}`, {
    headers: { 'X-CSRF': account.csrf },
    form: { sk: account.sk, isAjax: '1' },
  }).catch(() => {
    throw new Error('Deleting the disposable file-list account failed');
  });
  expect(response.status()).toBe(200);
  expect((await response.json()).status).toBe('OK');
}

test('accountFile/list loads the seeded file list on account/view and account/edit', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const childId = FIXTURE.ids.accounts.child;
  const listRoute = `accountFile/list/${childId}`;

  try {
    await openSeededShell(page, tracker, session);

    const viewListPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute,
    );
    const link = page
      .locator('#search-rows .account-label', { hasText: FIXTURE.names.childAccount })
      .locator('[data-onclick="account/view"]')
      .first();
    await link.click();

    const viewListResponse = await viewListPromise;
    expect(viewListResponse.status()).toBe(200);
    expect(new URL(viewListResponse.url()).searchParams.get('del')).toBe('0');

    await page.locator('a[href="#file-panel"]').click();
    await expect(page.locator('#list-account-files #files-wrap')).toBeVisible();
    await expect(page.locator('#list-account-files')).toContainText(FIXTURE.names.childFile);
    await expect(page.locator('#list-account-files [data-onclick="file/delete"]')).toHaveCount(0);
    await expect(page.locator('#list-account-files p.error')).toHaveCount(0);

    const editListPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute,
    );
    await page.locator('.item-actions [data-onclick="account/edit"]').first().click();

    const editListResponse = await editListPromise;
    expect(editListResponse.status()).toBe(200);
    expect(new URL(editListResponse.url()).searchParams.get('del')).toBe('1');

    await page.locator('a[href="#file-panel"]').click();
    await expect(page.locator('#list-account-files #files-wrap')).toBeVisible();
    await expect(page.locator('#list-account-files')).toContainText(FIXTURE.names.childFile);
    await expect(page.locator('#list-account-files [data-onclick="file/delete"]')).toHaveCount(1);
    await expect(page.locator('#list-account-files p.error')).toHaveCount(0);
  } finally {
    tracker.dispose();
  }
});

test('accountFile/list renders the empty-state no_records_found message for an account with no files', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  let created: { id: number; sk: string; csrf: string } | null = null;

  try {
    created = await createDisposableAccount(page, tracker, session);
    const listRoute = `accountFile/list/${created.id}`;

    const listPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute,
    );
    await page.goto(`/index.php?r=account/view/${created.id}`, { waitUntil: 'domcontentloaded' });
    const listResponse = await listPromise;
    expect(listResponse.status()).toBe(200);

    await page.locator('a[href="#file-panel"]').click();
    await expect(page.locator('#list-account-files #files-wrap')).toBeAttached();
    await expect(page.locator('#list-account-files .noRes')).toBeVisible();
    await expect(page.locator('#list-account-files .noRes')).toContainText(
      'There are no linked files for the account',
    );
    await expect(page.locator('#list-account-files p.error')).toHaveCount(0);
  } finally {
    try {
      if (created) await deleteDisposableAccount(page, created);
    } finally {
      tracker.dispose();
    }
  }
});

for (const mode of ['view', 'edit'] as const) {
  test(`accountFile/list shows the live missing-account rejection on account/${mode}`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    let created: Awaited<ReturnType<typeof createDisposableAccount>> | null = null;
    let releaseList: (() => void) | undefined;
    const listGate = new Promise<void>((resolve) => { releaseList = resolve; });
    const pattern = '**/index.php?**';

    try {
      created = await createDisposableAccount(page, tracker, session);
      const { id } = created;
      const listRoute = `accountFile/list/${id}`;
      const matchesList = (method: string, url: string) =>
        method === 'GET' && new URL(url).searchParams.get('r') === listRoute;
      await page.route(pattern, async (route) => {
        const request = route.request();
        if (matchesList(request.method(), request.url())) await listGate;
        await route.continue();
      });

      const pendingList = page.waitForRequest((request) => matchesList(request.method(), request.url()));
      await page.goto(`/index.php?r=account/${mode}/${id}`, { waitUntil: 'domcontentloaded' });
      const request = await pendingList;
      expect(new URL(request.url()).searchParams.get('del')).toBe(mode === 'edit' ? '1' : '0');
      const accountForm = page.locator('#content #frmAccount');
      await expect(accountForm).toHaveAttribute('data-item-id', String(id));
      const name = await accountForm.locator('#name').inputValue();
      expect(name).toMatch(/^FilesEmpty /);
      await expect(page.locator('#list-account-files')).toHaveAttribute('data-action-route', 'accountFile/list');

      // Re-create a stale page by deleting the account while its original list request is paused.
      await deleteDisposableAccount(page, created);
      created = null;
      const pendingResponse = page.waitForResponse((response) =>
        matchesList(response.request().method(), response.url()),
      );
      releaseList?.();
      const response = await pendingResponse;
      expect(response.status()).toBe(200);
      const denial = await response.text();
      expect(denial).toBe("You don't have permission to access this account");

      await expect(page.locator('#toast-container .toast-error .toast-message')).toHaveText(denial);
      await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
      await page.locator('a[href="#file-panel"]').click();
      await expect(page.locator('#list-account-files p.error.round')).toHaveText(denial);
      await expect(page.locator('#list-account-files #files-wrap')).toHaveCount(0);
      await expect(accountForm).toHaveAttribute('data-item-id', String(id));
      await expect(accountForm.locator('#name')).toHaveValue(name);
    } finally {
      releaseList?.();
      try {
        await page.unroute(pattern);
        if (created) await deleteDisposableAccount(page, created);
      } finally {
        tracker.dispose();
      }
    }
  });
}

for (const outcome of ['ERROR', 'WARNING'] as const) {
  test(`accountFile/list rejects JSON ${outcome} envelope without injecting raw JSON or overwriting #content`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const childId = FIXTURE.ids.accounts.child;
    const listRoute = `accountFile/list/${childId}`;
    const message = `Synthetic file list ${outcome}`;
    const envelope = { status: outcome, description: message, messages: [], data: null };

    try {
      await openSeededShell(page, tracker, session);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute) {
          await route.fulfill({
            status: 200,
            contentType: 'application/json',
            body: JSON.stringify(envelope),
          });
        } else {
          await route.continue();
        }
      });

      const listPromise = page.waitForResponse(
        (response) =>
          response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute,
      );
      await page.goto(`/index.php?r=account/view/${childId}`, { waitUntil: 'domcontentloaded' });
      const listResponse = await listPromise;
      expect(listResponse.status()).toBe(200);

      const toastSelector = outcome === 'ERROR' ? '.toast-error' : '.toast-warning';
      await expect(page.locator(toastSelector).filter({ hasText: message })).toBeVisible();
      await expect(page.locator('.toast-success')).toHaveCount(0);

      await expect(page.locator('#title')).toContainText('Account Details');
      await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(childId));

      await page.locator('a[href="#file-panel"]').click();
      const errorBox = page.locator('#list-account-files p.error.round');
      await expect(errorBox).toBeVisible();
      await expect(errorBox).toHaveText(message);
      await expect(page.locator('#list-account-files #files-wrap')).toHaveCount(0);

      const containerText = await page.locator('#list-account-files').innerText();
      expect(containerText).not.toContain('"status"');
      expect(containerText).not.toContain('{');
      expect(containerText).not.toContain(FIXTURE.names.childFile);
    } finally {
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}

test('accountFile/list handles plain-text denied responses without raw HTML injection or overwriting #content', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const childId = FIXTURE.ids.accounts.child;
  const listRoute = `accountFile/list/${childId}`;
  const deniedText = "You don't have permission to access this account";

  try {
    await openSeededShell(page, tracker, session);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute) {
        await route.fulfill({
          status: 200,
          contentType: 'text/plain; charset=utf-8',
          body: deniedText,
        });
      } else {
        await route.continue();
      }
    });

    const listPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute,
    );
    await page.goto(`/index.php?r=account/edit/${childId}`, { waitUntil: 'domcontentloaded' });
    const listResponse = await listPromise;
    expect(listResponse.status()).toBe(200);

    await expect(page.locator('.toast-error').filter({ hasText: deniedText })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await expect(page.locator('#title')).toContainText('Edit Account');
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-action-route', 'account/saveEdit');

    await page.locator('a[href="#file-panel"]').click();
    const errorBox = page.locator('#list-account-files p.error.round');
    await expect(errorBox).toBeVisible();
    await expect(errorBox).toHaveText(deniedText);
    await expect(page.locator('#list-account-files #files-wrap')).toHaveCount(0);
  } finally {
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

for (const mode of ['403', '500', 'transport'] as const) {
  test(`accountFile/list handles ${mode} failure without overwriting #content`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const childId = FIXTURE.ids.accounts.child;
    const listRoute = `accountFile/list/${childId}`;

    try {
      await openSeededShell(page, tracker, session);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute) {
          if (mode === 'transport') {
            await route.abort('failed');
          } else if (mode === '403') {
            await route.fulfill({
              status: 403,
              contentType: 'text/plain; charset=utf-8',
              body: "You don't have permission to do this operation",
            });
          } else {
            await route.fulfill({
              status: 500,
              contentType: 'text/plain; charset=utf-8',
              body: 'Internal error',
            });
          }
        } else {
          await route.continue();
        }
      });

      const requestPromise = page.waitForRequest(
        (request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute,
      );
      const responsePromise =
        mode === 'transport'
          ? null
          : page.waitForResponse(
              (response) =>
                response.request().method() === 'GET' &&
                new URL(response.url()).searchParams.get('r') === listRoute,
            );

      await page.goto(`/index.php?r=account/edit/${childId}`, { waitUntil: 'domcontentloaded' });
      await requestPromise;
      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(mode === '403' ? 403 : 500);
      }

      await expect(page.locator('.toast-error')).toBeVisible();
      await expect(page.locator('.toast-success')).toHaveCount(0);
      await expect(page.locator('#title')).toContainText('Edit Account');
      await expect(page.locator('#frmAccount')).toHaveAttribute('data-action-route', 'account/saveEdit');
      await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(childId));

      await page.locator('a[href="#file-panel"]').click();
      const errorBox = page.locator('#list-account-files p.error.round');
      await expect(errorBox).toBeVisible();
      await expect(errorBox).toHaveText('There was an error');
      await expect(page.locator('#list-account-files #files-wrap')).toHaveCount(0);
    } finally {
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}

test('accountFile/list denies a restricted user without files permission on the real backend', async ({
  isolatedPage: { page },
}) => {
  await loginThroughUi(page, RESTRICTED_CREDENTIALS);
  const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));

  const response = await page.request.get(
    `/index.php?r=accountFile/list/${FIXTURE.ids.accounts.child}&sk=${encodeURIComponent(sk)}&isAjax=1`,
  );
  expect(response.status()).toBe(200);
  const body = await response.text();
  expect(body).toBe("You don't have permission to do this operation");
  expect(body).not.toContain(FIXTURE.names.childFile);
});

test('the account file row previews and downloads the seeded attachment', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const fileId = FIXTURE.ids.files.childDocument;
  const fileName = FIXTURE.names.childFile;
  const fileText = FIXTURE.content.childFileText;
  const fileRow = page.locator('#list-account-files .sp-file-row').filter({
    has: page.locator('.sp-file-row__name', { hasText: fileName }),
  });

  try {
    await openSeededShell(page, tracker, session);
    await page
      .locator('#search-rows .account-label', { hasText: FIXTURE.names.childAccount })
      .locator('[data-onclick="account/view"]')
      .first()
      .click();
    await page.locator('a[href="#file-panel"]').click();

    const previewButton = fileRow.locator('.list-actions [data-onclick="file/view"]');
    await expect(previewButton).toHaveAttribute('data-action-route', 'accountFile/view');
    await expect(previewButton).toHaveAttribute('data-item-id', String(fileId));
    const [previewResponse] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && new URL(response.url()).searchParams.get('r') === `accountFile/view/${fileId}`),
      previewButton.click(),
    ]);
    expect(new URL(previewResponse.url()).pathname).toBe('/index.php');
    expect(Boolean(new URL(previewResponse.url()).searchParams.get('sk'))).toBe(true);
    expect(await previewResponse.request().headerValue('x-requested-with')).toBe('XMLHttpRequest');
    expect(previewResponse.status()).toBe(200);
    expect(previewResponse.headers()['content-type']).toContain('application/json');
    expect(await previewResponse.json()).toEqual({
      status: 'OK',
      description: '',
      data: { html: expect.stringContaining(fileName) },
    });

    const preview = page.getByRole('dialog', { name: fileName, exact: true });
    await expect(preview).toBeVisible();
    expect(await preview.locator('pre').textContent()).toBe(fileText);
    await preview.locator('.sp-attachment-preview__close').click();
    await expect(preview).toBeHidden();

    const downloadButton = fileRow.locator('.list-actions [data-onclick="file/download"]');
    await expect(downloadButton).toHaveAttribute('data-action-route', 'accountFile/download');
    await expect(downloadButton).toHaveAttribute('data-item-id', String(fileId));
    const startedMessage = await page.evaluate(() => String((0, eval)('sysPassApp').config.LANG[80]));
    const [downloadResponse, download] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && new URL(response.url()).searchParams.get('r') === `accountFile/download/${fileId}`),
      page.waitForEvent('download'),
      downloadButton.click(),
    ]);
    await expect(fileRow.locator('[data-file-download-status]')).toHaveText(startedMessage);
    const downloadUrl = new URL(downloadResponse.url());
    expect(downloadUrl.pathname).toBe('/index.php');
    expect([...downloadUrl.searchParams.keys()]).toEqual(['r']);
    expect(await downloadResponse.request().headerValue('x-requested-with')).toBe('XMLHttpRequest');
    expect(downloadResponse.status()).toBe(200);
    expect(downloadResponse.headers()['content-type']).toContain('text/plain');
    expect(downloadResponse.headers()['content-disposition']).toMatch(/^attachment;/i);
    expect(download.suggestedFilename()).toBe(fileName);
    const chunks: Buffer[] = [];
    for await (const chunk of await download.createReadStream()) {
      chunks.push(chunk);
    }
    expect(Buffer.concat(chunks)).toEqual(Buffer.from(fileText));
  } finally {
    tracker.dispose();
  }
});
