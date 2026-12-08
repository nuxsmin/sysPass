// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Page, Request as PlaywrightRequest } from '@playwright/test';
import { accountCreateContract } from '../src/contracts';
import { FIXTURE, RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

async function createAccount(page: Page, tracker: ActionTracker, session: Parameters<typeof openSeededShell>[2]): Promise<number> {
  await openSeededShell(page, tracker, session);
  const contract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
  tracker.setContract(contract);
  const since = Date.now();
  await page.locator('.btn-menu[data-route="account/create"]').first().click();
  await tracker.waitForReady(contract, since);
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  await page.locator('#name').fill(`Edit fixture ${suffix}`);
  await page.locator('#login').fill(`edit-fixture-${suffix}`);
  for (const [selector, value] of [['#client_id', FIXTURE.ids.clients.primary], ['#category_id', FIXTURE.ids.categories.primary]] as const) {
    const applied = await page.locator(selector).evaluate((element, selected) => {
      const select = element as HTMLSelectElement & { selectize?: { setValue(value: string, silent?: boolean): void } };
      if (!select.selectize) return false;
      select.selectize.setValue(String(selected), true);
      return true;
    }, value);
    expect(applied).toBe(true);
  }
  await page.locator('#frmAccount input[name="password"]').fill(`Ed1t-${suffix}!`);
  await page.locator('#frmAccount input[name="password_repeat"]').fill(`Ed1t-${suffix}!`);
  const responsePromise = page.waitForResponse((response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'account/saveCreate');
  await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
  const response = await responsePromise;
  expect(response.status()).toBe(200);
  const envelope = await response.json();
  expect(envelope.status).toBe('OK');
  expect(envelope.data.itemId).toBeGreaterThan(0);
  await tracker.waitForQuiet(since);
  return envelope.data.itemId;
}

function matchesSave(url: string, id: number): boolean {
  return new URL(url).searchParams.get('r') === `account/saveEdit/${id}`;
}

test('account file upload dispatches and persists a synthetic file', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const name = `upload-${Date.now()}-${Math.random().toString(36).slice(2, 8)}.txt`;
  const uploadRoute = `accountFile/upload/${accountId}`;
  const listRoute = `accountFile/list/${accountId}`;
  try {
    await openSeededShell(page, tracker, session);
    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
    await page.locator('a[href="#file-panel"]').click();
    const drop = page.locator('#drop-account-files');
    await expect(drop).toHaveAttribute('data-action-route', 'accountFile/upload');
    await expect(drop).toHaveAttribute('data-item-id', String(accountId));
    await expect(page.locator('#list-account-files #files-wrap')).toBeVisible();
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const readFiles = async () => {
      const response = await page.request.get(`/index.php?r=${listRoute}&sk=${encodeURIComponent(sk)}&isAjax=1`);
      expect(response.status()).toBe(200);
      return response.text();
    };
    expect(await readFiles()).not.toContain(name);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const chooserPromise = page.waitForEvent('filechooser');
    await drop.click();
    const chooser = await chooserPromise;
    const uploadPromise = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === uploadRoute);
    const listPromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute);
    await chooser.setFiles({ name, mimeType: 'text/plain', buffer: Buffer.from('Synthetic upload fixture\n') });
    const upload = await uploadPromise;
    expect(upload.status()).toBe(200);
    expect((await upload.json()).status).toBe('OK');
    expect(upload.request().headers()['content-type']).toContain('multipart/form-data');
    expect((await listPromise).status()).toBe(200);
    await expect(page.locator('.toast-success')).toBeVisible();
    await expect(page.locator('#list-account-files')).toContainText(name);
    expect(await readFiles()).toContain(name);
  } finally {
    tracker.dispose();
  }
});

async function uploadSyntheticAccountFile(page: Page, accountId: number, name: string, content: string): Promise<{ sk: string; fileId: string }> {
  await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
  await page.locator('a[href="#file-panel"]').click();
  const drop = page.locator('#drop-account-files');
  await expect(drop).toHaveAttribute('data-action-route', 'accountFile/upload');
  await expect(drop).toHaveAttribute('data-item-id', String(accountId));
  await expect(page.locator('#list-account-files #files-wrap')).toBeVisible();
  const chooserPromise = page.waitForEvent('filechooser');
  await drop.click();
  const chooser = await chooserPromise;
  const uploadPromise = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === `accountFile/upload/${accountId}`);
  const listPromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `accountFile/list/${accountId}`);
  await chooser.setFiles({ name, mimeType: 'text/plain', buffer: Buffer.from(content) });
  const upload = await uploadPromise;
  expect(upload.status()).toBe(200);
  expect((await upload.json()).status).toBe('OK');
  expect((await listPromise).status()).toBe(200);
  const row = page.locator('#list-account-files li').filter({ hasText: name });
  await expect(row).toHaveCount(1);
  const fileId = await row.locator('[data-onclick="file/delete"]').getAttribute('data-item-id');
  expect(fileId).toMatch(/^\d+$/);
  const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
  return { sk, fileId: fileId! };
}

async function deleteSyntheticAccountFile(page: Page, fileId: string): Promise<void> {
  const csrf = await page.evaluate(() => (0, eval)('sysPassApp').config.CSRF as string);
  expect(Boolean(csrf), 'Fixture cleanup requires the current request token').toBe(true);
  const response = await page.request.get('/index.php', {
    params: { r: `accountFile/delete/${fileId}`, isAjax: '1' },
    headers: { 'X-CSRF': csrf },
  }).catch(() => {
    throw new Error('Deleting the synthetic Account File fixture failed');
  });
  expect(response.status()).toBe(200);
  expect((await response.json()).status).toBe('OK');
}

test('account file delete dispatches and removes a persisted synthetic file', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const name = `delete-ok-${Date.now()}-${Math.random().toString(36).slice(2, 8)}.txt`;
  try {
    await openSeededShell(page, tracker, session);
    const { sk, fileId } = await uploadSyntheticAccountFile(page, accountId, name, 'Synthetic delete fixture\n');
    const listRoute = `accountFile/list/${accountId}`;
    const readFiles = async () => {
      const response = await page.request.get(`/index.php?r=${listRoute}&del=1&sk=${encodeURIComponent(sk)}&isAjax=1`);
      expect(response.status()).toBe(200);
      return response.text();
    };
    expect(await readFiles()).toContain(name);

    const row = page.locator('#list-account-files li').filter({ hasText: name });
    await expect(row).toHaveCount(1);
    const control = row.locator('[data-onclick="file/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'accountFile/delete');
    await expect(control).toHaveAttribute('data-item-id', fileId);
    const deleteRoute = `accountFile/delete/${fileId}`;

    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    const deletePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === deleteRoute);
    const listPromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === listRoute);
    await page.locator('#orrsDiag #positive').click();

    const deleteResponse = await deletePromise;
    expect(deleteResponse.status()).toBe(200);
    const deleteResult = (await deleteResponse.json()) as { status: string; description: string };
    expect(deleteResult.status).toBe('OK');
    expect(deleteResult.description).toBe('File deleted');
    expect((await listPromise).status()).toBe(200);
    const successToast = page.locator('#toast-container .toast-success .toast-message');
    await expect(successToast).toBeVisible();
    await expect(successToast).toHaveText(deleteResult.description);
    await expect(page.locator('#list-account-files')).not.toContainText(name);

    const afterMarkup = await readFiles();
    expect(afterMarkup).not.toContain(name);
    expect(afterMarkup).not.toContain(`data-item-id="${fileId}"`);
  } finally {
    tracker.dispose();
  }
});

test('account file delete cancellation leaves the persisted file intact', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const name = `delete-cancel-${Date.now()}-${Math.random().toString(36).slice(2, 8)}.txt`;
  let uploaded: { sk: string; fileId: string } | null = null;
  let deleteRequests = 0;
  const onRequest = (request: PlaywrightRequest) => {
    if (parseActionRoute(request.url()) === 'accountFile/delete') deleteRequests++;
  };

  try {
    await openSeededShell(page, tracker, session);
    uploaded = await uploadSyntheticAccountFile(page, accountId, name, 'Synthetic cancellation fixture\n');
    const { sk, fileId } = uploaded;
    const row = page.locator('#list-account-files li').filter({ hasText: name });
    const control = row.locator('[data-onclick="file/delete"]');
    await expect(control).toHaveAttribute('data-item-id', fileId);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    page.on('request', onRequest);
    await control.click();
    const dialog = page.locator('#orrsDiag');
    await expect(dialog.locator('#alert-text')).toBeVisible();
    const cancelButton = dialog.locator('#negative');
    const cancelLabel = await cancelButton.innerText();
    expect(cancelLabel.trim().length).toBeGreaterThan(0);
    const since = Date.now();
    await cancelButton.click();
    await expect(dialog).toBeHidden();
    const cancelToast = page.locator('#toast-container .toast-error .toast-message');
    await expect(cancelToast).toBeVisible();
    await expect(cancelToast).toHaveText(cancelLabel);
    await tracker.waitForQuiet(since);
    expect(deleteRequests).toBe(0);
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await expect(row).toBeVisible();

    const listResponse = await page.request.get(
      `/index.php?r=accountFile/list/${accountId}&del=1&sk=${encodeURIComponent(sk)}&isAjax=1`,
    ).catch(() => {
      throw new Error('Independent account file list request failed');
    });
    expect(listResponse.status()).toBe(200);
    const markup = await listResponse.text();
    expect(markup.includes(name) && markup.includes(`data-item-id="${fileId}"`)).toBe(true);
  } finally {
    page.off('request', onRequest);
    try {
      if (uploaded) await deleteSyntheticAccountFile(page, uploaded.fileId);
    } finally {
      tracker.dispose();
    }
  }
});

for (const outcome of ['ERROR', 'WARNING', 'transport'] as const) {
  test(`account file delete handles a ${outcome} outcome without reloading or deleting`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const accountId = FIXTURE.ids.accounts.parent;
    const name = `delete-${outcome}-${Date.now()}-${Math.random().toString(36).slice(2, 8)}.txt`;
    const message = `Synthetic file delete ${outcome}`;
    const reloads: PlaywrightRequest[] = [];
    const listRoute = `accountFile/list/${accountId}`;
    const onRequest = (request: PlaywrightRequest) => {
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute) reloads.push(request);
    };
    let uploaded: { sk: string; fileId: string } | null = null;

    try {
      await openSeededShell(page, tracker, session);
      uploaded = await uploadSyntheticAccountFile(page, accountId, name, `Synthetic delete ${outcome} fixture\n`);
      const { sk, fileId } = uploaded;
      const readFiles = async () => {
        const response = await page.request.get(`/index.php?r=${listRoute}&del=1&sk=${encodeURIComponent(sk)}&isAjax=1`);
        expect(response.status()).toBe(200);
        return response.text();
      };
      expect(await readFiles()).toContain(name);

      const row = page.locator('#list-account-files li').filter({ hasText: name });
      await expect(row).toHaveCount(1);
      const control = row.locator('[data-onclick="file/delete"]');
      await expect(control).toHaveAttribute('data-action-route', 'accountFile/delete');
      await expect(control).toHaveAttribute('data-item-id', fileId);
      const deleteRoute = `accountFile/delete/${fileId}`;

      await page.locator('#list-account-files #files-wrap').evaluate((el) => el.setAttribute('data-test-stale-files', 'true'));
      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === deleteRoute) {
          if (outcome === 'transport') await route.abort('failed');
          else await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: outcome, description: message, messages: [], data: null }) });
        } else await route.continue();
      });

      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      await control.click();
      await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
      page.on('request', onRequest);
      const requestPromise = page.waitForRequest((request) => request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === deleteRoute);
      const responsePromise = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === deleteRoute);
      await page.locator('#orrsDiag #positive').click();

      await requestPromise;
      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual({ status: outcome, description: message, messages: [], data: null });
        const toast = outcome === 'ERROR' ? '.toast-error' : '.toast-warning';
        await expect(page.locator(toast).filter({ hasText: message })).toBeVisible();
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
      }

      await expect(page.locator('.toast-success')).toHaveCount(0);
      await page.waitForTimeout(1000);
      expect(reloads).toHaveLength(0);
      await expect(page.locator('#list-account-files #files-wrap')).toHaveAttribute('data-test-stale-files', 'true');
      await expect(page.locator('#list-account-files')).toContainText(name);

      const afterMarkup = await readFiles();
      expect(afterMarkup).toContain(name);
      expect(afterMarkup).toContain(`data-item-id="${fileId}"`);
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      if (uploaded) {
        await deleteSyntheticAccountFile(page, uploaded.fileId);
      }
      tracker.dispose();
    }
  });
}

for (const outcome of ['ERROR', 'WARNING', 'transport'] as const) {
  test(`account file upload handles a ${outcome} outcome without persisting or reloading`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const accountId = FIXTURE.ids.accounts.parent;
    const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
    const existingName = `bb-existing-${outcome}-${suffix}.txt`;
    const failedName = `aa-failed-${outcome}-${suffix}.txt`;
    const message = `Synthetic file upload ${outcome}`;
    const reloads: PlaywrightRequest[] = [];
    const listRoute = `accountFile/list/${accountId}`;
    const uploadRoute = `accountFile/upload/${accountId}`;
    const onRequest = (request: PlaywrightRequest) => {
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute) reloads.push(request);
    };
    let uploaded: { sk: string; fileId: string } | null = null;

    try {
      await openSeededShell(page, tracker, session);
      uploaded = await uploadSyntheticAccountFile(page, accountId, existingName, 'Baseline persisted file\n');
      const { sk } = uploaded;
      const readFiles = async () => {
        const response = await page.request.get(`/index.php?r=${listRoute}&sk=${encodeURIComponent(sk)}&isAjax=1`);
        expect(response.status()).toBe(200);
        return response.text();
      };
      const beforeMarkup = await readFiles();
      expect(beforeMarkup).toContain(existingName);
      expect(beforeMarkup).not.toContain(failedName);

      await page.locator('#list-account-files #files-wrap').evaluate((el) => el.setAttribute('data-test-stale-files', 'true'));
      await page.route('**/index.php?**', async (route) => {
        const request = route.request();
        if (request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === uploadRoute) {
          if (outcome === 'transport') await route.abort('failed');
          else await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify({ status: outcome, description: message, messages: [], data: null }) });
        } else await route.continue();
      });

      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
      page.on('request', onRequest);
      const chooserPromise = page.waitForEvent('filechooser');
      await page.locator('#drop-account-files').click();
      const chooser = await chooserPromise;
      const requestPromise = page.waitForRequest((request) => request.method() === 'POST' && new URL(request.url()).searchParams.get('r') === uploadRoute);
      const responsePromise = outcome === 'transport' ? null : page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === uploadRoute);
      await chooser.setFiles({ name: failedName, mimeType: 'text/plain', buffer: Buffer.from(`Failed upload ${outcome}\n`) });

      const request = await requestPromise;
      expect(request.headers()['content-type']).toContain('multipart/form-data');
      if (responsePromise) {
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual({ status: outcome, description: message, messages: [], data: null });
        const toast = outcome === 'ERROR' ? '.toast-error' : '.toast-warning';
        await expect(page.locator(toast).filter({ hasText: message })).toBeVisible();
      } else {
        await expect(page.locator('.toast-error')).toBeVisible();
      }

      await expect(page.locator('.toast-success')).toHaveCount(0);
      await page.waitForTimeout(1000);
      expect(reloads).toHaveLength(0);
      await expect(page.locator('#list-account-files #files-wrap')).toHaveAttribute('data-test-stale-files', 'true');
      await expect(page.locator('#list-account-files')).toContainText(existingName);
      await expect(page.locator('#list-account-files')).not.toContainText(failedName);

      const afterMarkup = await readFiles();
      expect(afterMarkup).toContain(existingName);
      expect(afterMarkup).not.toContain(failedName);
    } finally {
      page.off('request', onRequest);
      await page.unroute('**/index.php?**');
      if (uploaded) {
        await deleteSyntheticAccountFile(page, uploaded.fileId);
      }
      tracker.dispose();
    }
  });
}

test('account file upload shows a live MIME rejection without reloading or persisting', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  const existingName = `mime-existing-${suffix}.txt`;
  const rejectedName = `mime-rejected-${suffix}.bin`;
  const uploadRoute = `accountFile/upload/${accountId}`;
  const listRoute = `accountFile/list/${accountId}`;
  let uploaded: Awaited<ReturnType<typeof uploadSyntheticAccountFile>> | undefined;
  let reloads = 0;
  const countReloads = (request: PlaywrightRequest) => {
    if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === listRoute) reloads++;
  };

  try {
    await openSeededShell(page, tracker, session);
    uploaded = await uploadSyntheticAccountFile(page, accountId, existingName, 'Synthetic MIME baseline\n');
    const { sk, fileId } = uploaded;
    const readFiles = async () => {
      const response = await page.request.get('/index.php', { params: { r: listRoute, sk, isAjax: '1' } });
      expect(response.status()).toBe(200);
      return response.text();
    };
    const before = await readFiles();
    expect(before).toContain(existingName);
    expect(before).not.toContain(rejectedName);

    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', countReloads);
    const drop = page.locator('#drop-account-files');
    const upload = page.waitForResponse((response) =>
      response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === uploadRoute,
    );
    const since = Date.now();
    await drop.evaluate((target, name) => {
      const transfer = new DataTransfer();
      // An unknown browser MIME type defers validation to the server's file-type check.
      transfer.items.add(new File([new Uint8Array(64)], name));
      target.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: transfer }));
    }, rejectedName);

    const response = await upload;
    expect(response.status()).toBe(200);
    expect(response.request().headers()['content-type']).toContain('multipart/form-data');
    expect(Boolean(response.request().headers()['x-csrf'])).toBe(true);
    const envelope = await response.json();
    expect(envelope).toEqual({ status: 'ERROR', description: 'File type not allowed', data: null });
    await expect(page.locator('#toast-container .toast-error .toast-message')).toContainText(envelope.description);
    await tracker.waitForQuiet(since);
    expect(reloads).toBe(0);
    await expect(page.locator('#toast-container .toast-success')).toHaveCount(0);
    await expect(page.locator('#list-account-files')).toContainText(existingName);
    await expect(page.locator('#list-account-files')).not.toContainText(rejectedName);

    const after = await readFiles();
    expect(after).toContain(existingName);
    expect(after).toContain(`data-item-id="${fileId}"`);
    expect(after).not.toContain(rejectedName);
  } finally {
    page.off('request', countReloads);
    try {
      if (uploaded) await deleteSyntheticAccountFile(page, uploaded.fileId);
    } finally {
      tracker.dispose();
    }
  }
});

test('account modification request displays a synthetic error without navigation', async ({ sessionPage: admin, isolatedPage: restricted }) => {
  const tracker = new ActionTracker(restricted.page, restricted.context, { sessionEstablished: false });
  const adminTracker = new ActionTracker(admin.page, admin.context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const description = `RequestProbe${Date.now()}${Math.random().toString(36).slice(2, 8)}`;
  const message = 'Synthetic account request error';
  const envelope = { status: 'ERROR', description: message, messages: [], data: { itemId: accountId, nextAction: 'account/index' } };
  let saves = 0;
  let navigations = 0;
  try {
    await openSeededShell(admin.page, adminTracker, admin.session);
    const sk = await admin.page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const readNotifications = async () => {
      const response = await admin.page.request.get(`/index.php?r=notification/search&count=1000&sk=${encodeURIComponent(sk)}&isAjax=1`);
      expect(response.status()).toBe(200);
      const data = await response.json();
      expect(data.status).toBe('OK');
      expect(typeof data.data.html).toBe('string');
      const count = await admin.page.evaluate((html) => new DOMParser().parseFromString(html, 'text/html').querySelectorAll('tr[data-item-id]').length, data.data.html);
      expect(count).toBeLessThan(1000);
      expect(data.data.html).not.toContain(description);
    };
    await readNotifications();
    await loginThroughUi(restricted.page, RESTRICTED_CREDENTIALS);
    await restricted.page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
    const control = restricted.page.locator('.item-actions [data-action-route="account/requestAccess"]');
    await expect(control).toHaveAttribute('data-onclick', 'account/view');
    await expect(control).toHaveAttribute('type', 'button');
    await expect(control).toHaveAttribute('data-item-id', String(accountId));
    const requestForm = restricted.page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `account/requestAccess/${accountId}`);
    await control.click();
    expect((await requestForm).status()).toBe(200);
    const form = restricted.page.locator('#frmRequestModify');
    await expect(form).toHaveAttribute('data-onsubmit', 'account/request');
    await expect(form).toHaveAttribute('data-action-route', 'account/saveRequest');
    await expect(form).toHaveAttribute('data-item-id', String(accountId));
    await form.locator('[name="description"]').fill(description);
    await restricted.page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const saveRoute = `account/saveRequest/${accountId}`;
    restricted.page.on('request', (request) => {
      const route = new URL(request.url()).searchParams.get('r');
      if (request.method() === 'POST' && route === saveRoute) saves++;
      if (request.method() === 'GET' && route === 'account/index') navigations++;
    });
    await restricted.page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'POST' && new URL(route.request().url()).searchParams.get('r') === saveRoute) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    const since = Date.now();
    const saveResponse = restricted.page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute);
    await restricted.page.locator('button[form="frmRequestModify"]').click();
    const response = await saveResponse;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    expect(new URLSearchParams(response.request().postData() ?? '').get('description')).toBe(description);
    await expect(restricted.page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(restricted.page.locator('.toast-success')).toHaveCount(0);
    await tracker.waitForQuiet(since);
    expect(saves).toBe(1);
    expect(navigations).toBe(0);
    await expect(form.locator('[name="description"]')).toHaveValue(description);
    await readNotifications();
  } finally {
    await restricted.page.unroute('**/index.php?**');
    tracker.dispose();
    adminTracker.dispose();
  }
});

test('account copy displays a synthetic error without navigating or creating a copy', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const sourceId = FIXTURE.ids.accounts.parent;
  const name = `Copy error fixture ${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  const message = 'Synthetic account copy error';
  const password = `Copy-${Date.now()}-fixture!`;
  const envelope = { status: 'ERROR', description: message, messages: [], data: { itemId: sourceId, nextAction: 'account/view' } };
  let saves = 0;
  let navigations = 0;
  try {
    await openSeededShell(page, tracker, session);
    await page.goto(`/index.php?r=account/view/${sourceId}`, { waitUntil: 'domcontentloaded' });
    await page.locator('#actions-menu-account').click();
    const control = page.locator('.item-actions [data-onclick="account/copy"]');
    await expect(control).toHaveAttribute('data-action-route', 'account/copy');
    await expect(control).toHaveAttribute('data-item-id', String(sourceId));
    const copyResponse = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `account/copy/${sourceId}`);
    await control.click();
    expect((await copyResponse).status()).toBe(200);
    const form = page.locator('#frmAccount');
    await expect(form).toHaveAttribute('data-action-route', 'account/saveCopy');
    await form.locator('#name').fill(name);
    await form.locator('input[name="password"]').fill(password);
    await form.locator('input[name="password_repeat"]').fill(password);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', (request) => {
      if (request.method() === 'POST' && parseActionRoute(request.url()) === 'account/saveCopy') saves++;
      if (request.method() === 'GET' && parseActionRoute(request.url()) === 'account/view') navigations++;
    });
    await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'POST' && parseActionRoute(route.request().url()) === 'account/saveCopy') {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    const since = Date.now();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'account/saveCopy');
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    expect(new URL(response.url()).searchParams.get('r')).toBe('account/saveCopy');
    const fields = new URLSearchParams(response.request().postData() ?? '');
    expect(fields.get('name')).toBe(name);
    for (const field of ['password', 'password_repeat']) {
      expect(Boolean(fields.get(field))).toBe(true);
      expect(fields.get(field) === password).toBe(false);
    }
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await tracker.waitForQuiet(since);
    expect(saves).toBe(1);
    expect(navigations).toBe(0);
    await expect(form).toHaveAttribute('data-action-route', 'account/saveCopy');
    await expect(form.locator('#name')).toHaveValue(name);
    const read = await page.request.get(`/index.php?r=account/search&search=${encodeURIComponent(name)}`);
    expect(read.status()).toBe(200);
    const result = await read.json();
    expect(result.status).toBe('OK');
    expect(typeof result.data.html).toBe('string');
    expect(result.data.html).not.toContain(name);
  } finally {
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

async function renameSyntheticAccount(page: Page, tracker: ActionTracker, id: number, currentName: string) {
  await page.goto(`/index.php?r=account/edit/${id}`, { waitUntil: 'domcontentloaded' });
  await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(id));
  const historicalName = await page.locator('#name').inputValue();
  await page.locator('#name').fill(currentName);
  const sinceSave = Date.now();
  const save = page.waitForResponse((response) => response.request().method() === 'POST' && matchesSave(response.url(), id));
  await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
  expect((await (await test.step('save the changed account', () => save, { timeout: 15_000 })).json()).status).toBe('OK');
  await test.step('wait for save navigation', async () => {
    await tracker.waitForActions(['account/view'], sinceSave, Date.now() + 15_000);
    await tracker.waitForQuiet(sinceSave);
  }, { timeout: 20_000 });
  await expect(page.locator('#frmAccount #name')).toHaveValue(currentName);
  return historicalName;
}

test('the account history selector opens another snapshot in the shell', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const id = await test.step('create the disposable account', () => createAccount(page, tracker, session), { timeout: 20_000 });
    const firstEditName = `History fixture ${id} first edit`;
    const historicalName = await renameSyntheticAccount(page, tracker, id, firstEditName);
    const history = page.locator('#content #history_id[data-action-route="account/viewHistory"]');
    const control = page.locator('#content #history_id + .selectize-control');
    const options = control.locator('.selectize-dropdown [data-selectable]');
    await control.locator('.selectize-input').click();
    const firstSnapshotId = await options.getAttribute('data-value');
    expect(firstSnapshotId).toMatch(/^\d+$/);

    await renameSyntheticAccount(page, tracker, id, `History fixture ${id} second edit`);
    await control.locator('.selectize-input').click();
    const secondSnapshotId = await options.and(page.locator(`[data-value]:not([data-value="${firstSnapshotId}"])`)).getAttribute('data-value');
    expect(secondSnapshotId).toMatch(/^\d+$/);

    // Load the second snapshot as setup so the tested control comes from account-history.inc.
    await page.goto(`/index.php?r=account/viewHistory/${secondSnapshotId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#content #frmAccount #name')).toHaveValue(firstEditName);
    await expect(history).toHaveValue(secondSnapshotId!);
    await expect(history).toHaveAttribute('data-onchange', 'account/viewHistory');

    const shellUrl = page.url();
    const route = `account/viewHistory/${firstSnapshotId}`;
    const historyResponse = page.waitForResponse((response) =>
      new URL(response.url()).searchParams.get('r') === route,
    );
    await control.locator('.selectize-input').click();
    await control.locator(`.selectize-dropdown [data-selectable][data-value="${firstSnapshotId}"]`).click();

    const response = await historyResponse;
    expect(response.status()).toBe(200);
    expect(response.request().method()).toBe('GET');
    const url = new URL(response.url());
    expect(url.pathname).toBe('/index.php');
    expect(url.searchParams.get('isAjax')).toBe('1');
    expect(Boolean(url.searchParams.get('sk'))).toBe(true);
    await expect(page).toHaveURL(shellUrl);
    await expect(page.locator('#content #frmAccount')).toHaveAttribute('data-item-id', String(id));
    await expect(page.locator('#content #frmAccount #name')).toHaveValue(historicalName);
    await expect(history).toHaveValue(firstSnapshotId!);
  } finally {
    tracker.dispose();
  }
});

async function openSyntheticAccountHistory(
  page: Page,
  tracker: ActionTracker,
  session: Parameters<typeof openSeededShell>[2],
) {
  const id = await test.step('create the disposable account', () => createAccount(page, tracker, session), { timeout: 20_000 });
  const currentName = `Restorable fixture ${Date.now()}`;
  const historicalName = await renameSyntheticAccount(page, tracker, id, currentName);
  // Find the generated history row via the manager; this bypasses the account-view history selector.
  await test.step('reopen the authenticated shell', () => openSeededShell(page, tracker, session), { timeout: 20_000 });
  await test.step('open the account history manager', () => navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager), { timeout: 20_000 });
  const grid = page.locator('#data-table-tblAccountsHistory');
  const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
  const panelId = await panel.getAttribute('id');
  await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
  const searchForm = page.locator('#frmSearchAccountHistory');
  await searchForm.locator('label[for^="search-"]').first().click();
  await searchForm.locator('input[name="search"]').fill(historicalName);
  const searchResponse = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accountHistoryManager/search');
  await searchForm.locator('input[name="search"]').press('Enter');
  expect((await test.step('search account history', () => searchResponse, { timeout: 15_000 })).status()).toBe(200);
  const row = grid.locator('tr').filter({ hasText: historicalName });
  await expect(row).toHaveCount(1);
  const historyId = await row.getAttribute('data-item-id');
  expect(historyId).toMatch(/^\d+$/);
  const historyResponse = await page.goto(`/index.php?r=account/viewHistory/${historyId}`, { waitUntil: 'domcontentloaded' });
  expect(historyResponse?.status()).toBe(200);
  const control = page.locator('.item-actions [data-onclick="account/saveEditRestore"]');
  await expect(control).toHaveAttribute('data-action-route', 'account/saveEditRestore');
  await expect(control).toHaveAttribute('data-history-id', historyId!);
  await expect(control).toHaveAttribute('data-item-id', String(id));
  return { id, historyId, historicalName, currentName, control, restoreRoute: `account/saveEditRestore/${historyId}/${id}` };
}

function matchesRestore(request: PlaywrightRequest, restoreRoute: string): boolean {
  return request.method() === 'POST'
    && new URL(request.url()).pathname === '/index.php'
    && new URLSearchParams(request.postData() ?? '').get('r') === restoreRoute;
}

async function readAccountName(page: Page, id: number) {
  const response = await page.request.get('/index.php', { params: { r: `account/view/${id}` } });
  expect(response.status()).toBe(200);
  return page.evaluate((markup) => {
    const document = new DOMParser().parseFromString(markup, 'text/html');
    const form = document.querySelector('#frmAccount');
    return {
      id: form?.getAttribute('data-item-id'),
      name: form?.querySelector<HTMLInputElement>('#name')?.value,
    };
  }, await response.text());
}

test('account history restore dispatches and independently reads back the restored account', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const { id, historicalName, currentName, control, restoreRoute } = await openSyntheticAccountHistory(page, tracker, session);
    const viewRoute = `account/view/${id}`;

    expect(await readAccountName(page, id)).toEqual({ id: String(id), name: currentName });
    expect(currentName).not.toBe(historicalName);

    const successToast = page.locator('#toast-container .toast-success .toast-message');
    await expect(successToast).toHaveCount(0);

    const restoreRequests: PlaywrightRequest[] = [];
    page.on('request', (request) => {
      if (matchesRestore(request, restoreRoute)) restoreRequests.push(request);
    });
    const restoreResponse = page.waitForResponse((response) => matchesRestore(response.request(), restoreRoute));
    const followUpResponse = page.waitForResponse((response) =>
      response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === viewRoute,
    );
    const since = Date.now();
    await control.click();

    const response = await restoreResponse;
    expect(response.status()).toBe(200);
    const envelope = await response.json();
    expect(envelope).toMatchObject({
      status: 'OK',
      description: expect.any(String),
      data: { itemId: id, nextAction: 'account/view' },
    });
    const headers = response.request().headers();
    expect(headers['content-type']).toContain('application/x-www-form-urlencoded');
    expect(Boolean(headers['x-csrf'])).toBe(true);
    expect((await followUpResponse).status()).toBe(200);
    await expect(successToast).toBeVisible();
    await expect(successToast).toHaveText(envelope.description);
    const account = page.locator('#content #frmAccount');
    await expect(account).toHaveAttribute('data-item-id', String(id));
    await expect(account.locator('#name')).toHaveValue(historicalName);
    await tracker.waitForQuiet(since);
    expect(restoreRequests).toHaveLength(1);

    expect(await readAccountName(page, id)).toEqual({ id: String(id), name: historicalName });
  } finally {
    tracker.dispose();
  }
});

test('account history restore shows a live rejection when the open snapshot has been deleted', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const { id, historyId, currentName, control, restoreRoute } = await openSyntheticAccountHistory(page, tracker, session);
    const before = { id: String(id), name: currentName };
    expect(await readAccountName(page, id)).toEqual(before);

    // Leave the rendered restore control open while the disposable history row is removed.
    const csrf = await page.evaluate(() => (0, eval)('sysPassApp').config.CSRF as string);
    expect(Boolean(csrf)).toBe(true);
    const deleted = await page.request.get('/index.php', {
      params: { r: `accountHistoryManager/delete/${historyId}`, isAjax: '1' },
      headers: { 'X-CSRF': csrf },
    }).catch(() => {
      throw new Error('Deleting the disposable snapshot failed');
    });
    expect(deleted.status()).toBe(200);
    expect((await deleted.json()).status).toBe('OK');

    const viewRoute = `account/view/${id}`;
    const errorToast = page.locator('#toast-container .toast-error .toast-message');
    const successToast = page.locator('#toast-container .toast-success');
    await expect(errorToast).toHaveCount(0);
    await expect(successToast).toHaveCount(0);
    let restores = 0;
    let navigations = 0;
    page.on('request', (request) => {
      if (matchesRestore(request, restoreRoute)) restores++;
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === viewRoute) navigations++;
    });

    const rejection = page.waitForResponse((response) => matchesRestore(response.request(), restoreRoute));
    const since = Date.now();
    await control.click();
    const response = await rejection;
    expect(response.status()).toBe(500);
    expect(Boolean(response.request().headers()['x-csrf'])).toBe(true);
    const envelope = await response.json();
    expect(envelope).toEqual({ status: 'ERROR', description: expect.any(String), data: null });
    expect(envelope.description).not.toBe('');
    await expect(errorToast).toContainText(envelope.description);
    await tracker.waitForQuiet(since);
    expect(restores).toBe(1);
    expect(navigations).toBe(0);
    await expect(successToast).toHaveCount(0);
    await expect(control).toHaveAttribute('data-history-id', String(historyId));
    expect(await readAccountName(page, id)).toEqual(before);
  } finally {
    tracker.dispose();
  }
});

test('account history restore displays a synthetic error without navigating or changing the account', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const message = 'Synthetic account restore error';
  let saves = 0;
  let navigations = 0;
  let failure: unknown;
  try {
    const { id, historicalName, currentName, control, restoreRoute } = await openSyntheticAccountHistory(page, tracker, session);
    const envelope = { status: 'ERROR', description: message, messages: [], data: { itemId: id, nextAction: 'account/view' } };
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    page.on('request', (request) => {
      if (matchesRestore(request, restoreRoute)) saves++;
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === `account/view/${id}`) navigations++;
    });
    await page.route('**/index.php', async (route) => {
      const request = route.request();
      if (matchesRestore(request, restoreRoute)) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    const since = Date.now();
    const restoreResponse = page.waitForResponse((response) => matchesRestore(response.request(), restoreRoute));
    await control.click();
    const response = await test.step('receive the intercepted restore response', () => restoreResponse, { timeout: 15_000 });
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await tracker.waitForQuiet(since);
    expect(saves).toBe(1);
    expect(navigations).toBe(0);
    await expect(control).toBeVisible();
    const read = await page.request.get(`/index.php?r=account/view/${id}`);
    expect(read.status()).toBe(200);
    const markup = await read.text();
    expect(markup).toContain(currentName);
    expect(markup).not.toContain(historicalName);
  } catch (error) {
    failure = error;
    throw error;
  } finally {
    try {
      await page.unroute('**/index.php');
    } catch (error) {
      if (failure === undefined) throw error;
    }
    tracker.dispose();
  }
});

test('account password edit displays a synthetic error without navigating', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const message = 'Synthetic account password edit error';
  const password = `Changed-${Date.now()}-fixture!`;
  let saves = 0;
  let navigations = 0;
  try {
    const id = await createAccount(page, tracker, session);
    await page.goto(`/index.php?r=account/view/${id}`, { waitUntil: 'domcontentloaded' });
    const control = page.locator('.item-actions [data-onclick="account/editPass"]').first();
    await expect(control).toHaveAttribute('data-action-route', 'account/editPass');
    const formResponse = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === `account/editPass/${id}`);
    await control.click();
    expect((await formResponse).status()).toBe(200);
    const form = page.locator('#frmEditPass');
    await expect(form).toHaveAttribute('data-action-route', 'account/saveEditPass');
    await expect(form).toHaveAttribute('data-item-id', String(id));
    await form.locator('input[name="password"]').fill(password);
    await form.locator('input[name="password_repeat"]').fill(password);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const saveRoute = `account/saveEditPass/${id}`;
    const envelope = { status: 'ERROR', description: message, messages: [], data: null };
    page.on('request', (request) => {
      const route = new URL(request.url()).searchParams.get('r');
      if (request.method() === 'POST' && route === saveRoute) saves++;
      if (request.method() === 'GET' && route === `account/view/${id}`) navigations++;
    });
    await page.route('**/index.php?**', async (route) => {
      if (route.request().method() === 'POST' && new URL(route.request().url()).searchParams.get('r') === saveRoute) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    const since = Date.now();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute);
    await page.locator('button[type="submit"][form="frmEditPass"]').click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(await response.json()).toEqual(envelope);
    const fields = new URLSearchParams(response.request().postData() ?? '');
    for (const field of ['password', 'password_repeat']) {
      expect(Boolean(fields.get(field))).toBe(true);
      expect(fields.get(field) === password).toBe(false);
    }
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    await tracker.waitForQuiet(since);
    expect(saves).toBe(1);
    expect(navigations).toBe(0);
    await expect(form).toHaveAttribute('data-item-id', String(id));
  } finally {
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});

for (const outcome of ['WARNING', 'ERROR'] as const) {
  test(`account edit displays a synthetic ${outcome.toLowerCase()} without navigating or persisting`, async ({ sessionPage: { page, context, session } }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    try {
      const id = await createAccount(page, tracker, session);
      const editUrl = `/index.php?r=account/edit/${id}`;
      const viewRoute = `account/view/${id}`;
      await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
      const form = page.locator('#frmAccount');
      await expect(form).toHaveAttribute('data-action-route', 'account/saveEdit');
      await expect(form).toHaveAttribute('data-item-id', String(id));
      const renderedEditUrl = page.url();
      const nameField = form.locator('#name');
      const oldName = await nameField.inputValue();
      expect(oldName).not.toBe('');
      const newName = `Synthetic proposed ${outcome.toLowerCase()} edit ${Date.now()}`;
      const assertPersistedName = async () => {
        const read = await page.request.get(`/index.php?r=${viewRoute}`);
        expect(read.status()).toBe(200);
        const markup = await read.text();
        expect(markup.includes(oldName), 'the account view contains the original name').toBe(true);
        expect(markup.includes(newName), 'the account view excludes the proposed name').toBe(false);
      };
      await assertPersistedName();
      await nameField.fill(newName);
      await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

      const message = `Synthetic edit ${outcome.toLowerCase()}`;
      const envelope = {
        status: outcome,
        description: message,
        messages: [],
        data: outcome === 'WARNING' ? { itemId: id, nextAction: 'account/view' } : null,
      };
      const isSaveRequest = (request: PlaywrightRequest) =>
        request.method() === 'POST' && matchesSave(request.url(), id);
      await page.route('**/index.php?**', async (route) => {
        if (isSaveRequest(route.request())) {
          await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
        } else await route.continue();
      });

      let saves = 0;
      let viewRequests = 0;
      const observeRequest = (request: PlaywrightRequest) => {
        if (isSaveRequest(request)) saves++;
        if (request.method() === 'GET' && parseActionRoute(request.url()) === 'account/view') viewRequests++;
      };
      page.on('request', observeRequest);
      try {
        const since = Date.now();
        const responsePromise = page.waitForResponse((response) => isSaveRequest(response.request()));
        await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
        const response = await responsePromise;
        expect(response.status()).toBe(200);
        expect(await response.json()).toEqual(envelope);
        expect(new URLSearchParams(response.request().postData() ?? '').get('name')).toBe(newName);
        await expect(page.locator(`.toast-${outcome.toLowerCase()}`).filter({ hasText: message })).toBeVisible();
        await tracker.waitForQuiet(since);
        await expect(page.locator('.toast-success')).toHaveCount(0);
        await expect(page).toHaveURL(renderedEditUrl);
        await expect(form).toHaveAttribute('data-item-id', String(id));
        await expect(nameField).toHaveValue(newName);
        expect(saves).toBe(1);
        expect(viewRequests).toBe(0);
      } finally {
        page.off('request', observeRequest);
      }
      await assertPersistedName();
    } finally {
      await page.unroute('**/index.php?**');
      tracker.dispose();
    }
  });
}

test('account edit dispatches and persists the changed name', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const id = await createAccount(page, tracker, session);
    await page.goto(`/index.php?r=account/edit/${id}`, { waitUntil: 'domcontentloaded' });
    const form = page.locator('#frmAccount');
    await expect(form).toHaveAttribute('data-onsubmit', 'account/save');
    await expect(form).toHaveAttribute('data-action-route', 'account/saveEdit');
    await expect(form).toHaveAttribute('data-item-id', String(id));
    const name = `Synthetic edit ${Date.now()}`;
    await form.locator('#name').fill(name);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const isSaveRequest = (request: PlaywrightRequest) =>
      request.method() === 'POST' && matchesSave(request.url(), id);
    let saves = 0;
    const countSave = (request: PlaywrightRequest) => {
      if (isSaveRequest(request)) saves++;
    };
    page.on('request', countSave);
    try {
      const since = Date.now();
      const saveResponse = page.waitForResponse((response) => isSaveRequest(response.request()));
      const viewResponse = page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && new URL(response.url()).searchParams.get('r') === `account/view/${id}`
      );
      await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
      const [saved, viewed] = await Promise.all([saveResponse, viewResponse]);
      expect(saved.status()).toBe(200);
      expect(new URLSearchParams(saved.request().postData() ?? '').get('name')).toBe(name);
      expect(await saved.json()).toEqual({
        status: 'OK',
        description: 'Account updated',
        data: { itemId: id, nextAction: 'account/view' },
      });
      expect(viewed.status()).toBe(200);
      await expect(page.locator('.toast-success').filter({ hasText: 'Account updated' })).toBeVisible();
      await expect(form).toHaveAttribute('data-action-route', '');
      await expect(form).toHaveAttribute('data-item-id', String(id));
      await expect(form.locator('#name')).toHaveValue(name);
      await expect(form.locator('#name')).not.toBeEditable();
      await tracker.waitForQuiet(since);
      expect(saves).toBe(1);
    } finally {
      page.off('request', countSave);
    }

    const read = await page.request.get(`/index.php?r=account/view/${id}`);
    expect(read.status()).toBe(200);
    expect((await read.text()).includes(name), 'the independent account view contains the saved name').toBe(true);
  } finally {
    tracker.dispose();
  }
});

test('single account history delete displays a synthetic ERROR and reloads the active tab', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const message = 'Synthetic account history delete error';
  const envelope = { status: 'ERROR', description: message, messages: [], data: null };
  let failure: unknown;
  try {
    const accountId = await createAccount(page, tracker, session);
    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(accountId));
    const historyName = await page.locator('#name').inputValue();
    await page.locator('#name').fill(`Edited ${historyName}`);
    const sinceSave = Date.now();
    const savePromise = page.waitForResponse((response) => response.request().method() === 'POST' && matchesSave(response.url(), accountId));
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    expect((await (await savePromise).json()).status).toBe('OK');
    await test.step('wait for save navigation', async () => {
      await tracker.waitForActions(['account/view'], sinceSave, Date.now() + 15_000);
      await tracker.waitForQuiet(sinceSave);
    }, { timeout: 20_000 });

    await test.step('reopen the authenticated shell', () => openSeededShell(page, tracker, session), { timeout: 20_000 });
    await test.step('open the account history manager', () => navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager), { timeout: 20_000 });
    const grid = page.locator('#data-table-tblAccountsHistory');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();
    const form = page.locator('#frmSearchAccountHistory');
    await form.locator('label[for^="search-"]').first().click();
    await form.locator('input[name="search"]').fill(historyName);
    const searchPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accountHistoryManager/search');
    await form.locator('input[name="search"]').press('Enter');
    expect((await searchPromise).status()).toBe(200);
    const row = grid.locator('tr').filter({ hasText: historyName });
    await expect(row).toHaveCount(1);
    const historyId = await row.getAttribute('data-item-id');
    expect(historyId).toMatch(/^\d+$/);
    const control = row.locator('[data-onclick="appMgmt/delete"]');
    await expect(control).toHaveAttribute('data-action-route', 'accountHistoryManager/delete');
    await expect(control).toHaveAttribute('data-item-id', historyId!);
    const deleteRoute = `accountHistoryManager/delete/${historyId}`;
    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (request.method() === 'GET' && new URL(request.url()).searchParams.get('r') === deleteRoute) {
        await route.fulfill({ status: 200, contentType: 'application/json', body: JSON.stringify(envelope) });
      } else await route.continue();
    });
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await control.click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    const responsePromise = page.waitForResponse((response) => response.request().method() === 'GET' && new URL(response.url()).searchParams.get('r') === deleteRoute);
    const refreshPromise = page.waitForResponse((response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index');
    await page.locator('#orrsDiag #positive').click();
    const response = await responsePromise;
    expect(response.status()).toBe(200);
    expect(new URL(response.url()).searchParams.get('isAjax')).toBe('1');
    expect(await response.json()).toEqual(envelope);
    // This records current browser behaviour, not a real server rollback guarantee.
    const refresh = await refreshPromise;
    expect(refresh.status()).toBe(200);
    expect(new URL(refresh.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    await expect(page.locator('.toast-error').filter({ hasText: message })).toBeVisible();
    await expect(page.locator('.toast-success')).toHaveCount(0);
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get());
    const read = await page.request.get(`/index.php?r=accountHistoryManager/search&search=${encodeURIComponent(historyName)}&sk=${encodeURIComponent(sk)}&isAjax=1`);
    expect(read.status()).toBe(200);
    const result = await read.json();
    expect(result.status).toBe('OK');
    expect(result.data.html).toContain(historyName);
    expect(result.data.html).toContain(`data-item-id="${historyId}"`);
  } catch (error) {
    failure = error;
    throw error;
  } finally {
    try {
      await page.unroute('**/index.php?**');
    } catch (error) {
      if (failure === undefined) throw error;
    }
    tracker.dispose();
  }
});

test('account edit recovers from a transport failure without retrying or navigating', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false, quietWindowMs: 1000 });
  try {
    const id = await createAccount(page, tracker, session);
    await page.goto(`/index.php?r=account/edit/${id}`, { waitUntil: 'domcontentloaded' });
    const form = page.locator('#frmAccount');
    await expect(form).toHaveAttribute('data-action-route', 'account/saveEdit');
    await expect(form).toHaveAttribute('data-item-id', String(id));
    const editUrl = page.url();
    const nameField = form.locator('#name');
    const loginField = form.locator('#login');
    const originalName = await nameField.inputValue();
    const proposedName = `Synthetic transport edit ${Date.now()}`;
    const proposedLogin = `transport-edit-${Date.now()}`;
    await nameField.fill(proposedName);
    await loginField.fill(proposedLogin);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const isSaveRequest = (request: PlaywrightRequest) =>
      request.method() === 'POST' && matchesSave(request.url(), id);
    await page.route('**/index.php?**', async (route) => {
      if (isSaveRequest(route.request())) {
        await route.abort('failed');
      } else await route.continue();
    });

    let mutations = 0;
    let viewRequests = 0;
    const observeRequest = (request: PlaywrightRequest) => {
      const action = parseActionRoute(request.url());
      if (request.method() === 'POST' && action?.startsWith('account/save')) mutations++;
      if (request.method() === 'GET' && action === 'account/view') viewRequests++;
    };
    page.on('request', observeRequest);
    try {
      const since = Date.now();
      const failedSave = page.waitForEvent('requestfailed', { predicate: isSaveRequest });
      const submit = page.locator('.item-actions button[type="submit"][form="frmAccount"]').first();
      await submit.click();
      const request = await failedSave;
      const fields = new URLSearchParams(request.postData() ?? '');
      expect(fields.get('name')).toBe(proposedName);
      expect(fields.get('login')).toBe(proposedLogin);
      await expect(page.locator('.toast-error').filter({ hasText: 'There was an error' })).toBeVisible();
      await expect(submit).toBeEnabled();
      await expect(submit).not.toHaveAttribute('aria-busy', 'true');
      await expect(form).not.toHaveAttribute('data-submitting', '1');

      await tracker.waitForQuiet(since);
      await expect(page.locator('.toast-success')).toHaveCount(0);
      await expect(page).toHaveURL(editUrl);
      await expect(form).toHaveAttribute('data-action-route', 'account/saveEdit');
      await expect(form).toHaveAttribute('data-item-id', String(id));
      await expect(nameField).toHaveValue(proposedName);
      await expect(loginField).toHaveValue(proposedLogin);
      expect(mutations).toBe(1);
      expect(viewRequests).toBe(0);
    } finally {
      page.off('request', observeRequest);
    }

    const read = await page.request.get(`/index.php?r=account/view/${id}`);
    expect(read.status()).toBe(200);
    const markup = await read.text();
    expect(originalName).not.toBe('');
    expect(markup.includes(originalName), 'the account view retains the original name').toBe(true);
    expect(markup.includes(proposedName), 'the account view excludes the intercepted edit').toBe(false);
  } finally {
    await page.unroute('**/index.php?**');
    tracker.dispose();
  }
});
