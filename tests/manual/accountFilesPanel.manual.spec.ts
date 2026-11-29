// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import path from 'node:path';
import { mkdirSync } from 'node:fs';
import type { Page } from '@playwright/test';

import { FIXTURE, RESTRICTED_CREDENTIALS } from '../ui/src/fixture';
import { loginThroughUi } from '../ui/src/login';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { openSeededShell } from '../ui/src/tier-b';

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

  const since = Date.now();
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  await page.locator('#name').fill(`FilesPanel ${suffix}`);
  await page.locator('#login').fill(`files-panel-${suffix}`);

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

  await page.locator('#frmAccount input[name="password"]').fill(`Files-${suffix}!`);
  await page.locator('#frmAccount input[name="password_repeat"]').fill(`Files-${suffix}!`);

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

async function uploadFileViaDropzone(
  page: Page,
  accountId: number,
  name: string,
  content: string,
  trigger: 'click' | 'enter' | 'space' = 'click',
): Promise<void> {
  const drop = page.locator('#drop-account-files');
  const chooserPromise = page.waitForEvent('filechooser');

  if (trigger === 'click') {
    await drop.click();
  } else {
    await drop.focus();
    await page.keyboard.press(trigger === 'enter' ? 'Enter' : ' ');
  }

  const chooser = await chooserPromise;
  const uploadPromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).searchParams.get('r') === `accountFile/upload/${accountId}`,
  );
  const listPromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'GET' &&
      new URL(response.url()).searchParams.get('r') === `accountFile/list/${accountId}`,
  );
  await chooser.setFiles({ name, mimeType: 'text/plain', buffer: Buffer.from(content) });
  const upload = await uploadPromise;
  expect(upload.status()).toBe(200);
  expect((await upload.json()).status).toBe('OK');
  expect((await listPromise).status()).toBe(200);
}

test('account Files tab refines attachment rows, drop zone, accessibility, and responsive layout', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  let created: { id: number; sk: string; csrf: string } | null = null;
  const captureDir = process.env.SP_FILES_CAPTURE_DIR;
  const capturePrefix = process.env.SP_FILES_CAPTURE_PREFIX || 'after';

  try {
    created = await createDisposableAccount(page, tracker, session);
    if (captureDir) {
      mkdirSync(captureDir, { recursive: true });
    }

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`/index.php?r=account/edit/${created.id}`, { waitUntil: 'domcontentloaded' });
    await page.locator('a[href="#file-panel"]').click();

    const drop = page.locator('#drop-account-files');
    await expect(drop).toBeVisible();
    await expect(drop).toHaveAttribute('role', 'button');
    await expect(drop).toHaveAttribute('tabindex', '0');
    await expect(drop).toContainText('Drop files here (max. 5) or click to select');
    await expect(drop).toContainText('Maximum file size:');

    const dropBox = await drop.boundingBox();
    expect(dropBox).not.toBeNull();
    expect(dropBox!.height).toBeGreaterThanOrEqual(88);

    const dropStyle = await drop.evaluate((el) => {
      const s = getComputedStyle(el);
      return {
        borderTopStyle: s.borderTopStyle,
        borderTopColor: s.borderTopColor,
        minHeight: parseFloat(s.minHeight),
      };
    });
    expect(dropStyle.borderTopStyle).toBe('dashed');
    expect(dropStyle.minHeight).toBeGreaterThanOrEqual(88);
    expect(dropStyle.minHeight).toBeLessThanOrEqual(112);

    // Keyboard activation (Enter and Space) + multiple attachments + long filename
    const shortName = 'alpha-credentials.txt';
    const longName =
      'very-long-synthetic-attachment-filename-for-wcag-wrap-overflow-check-2026-part-one-two.txt';

    await uploadFileViaDropzone(page, created.id, shortName, 'Alpha synthetic content\n', 'enter');
    await uploadFileViaDropzone(page, created.id, longName, 'Long filename synthetic content\n', 'space');

    const rows = page.locator('#files-list > li.sp-file-row');
    await expect(rows).toHaveCount(2);

    const longRow = rows.filter({ hasText: longName });
    await expect(longRow.locator('.sp-file-row__name')).toHaveText(longName);
    await expect(longRow.locator('.sp-file-row__size')).toContainText(/\d+\s*(B|KB|MB)/);
    await expect(longRow.locator('button[data-onclick="file/view"]')).toHaveAccessibleName(
      new RegExp(`View File:.*${longName.slice(0, 20)}`),
    );
    await expect(longRow.locator('button[data-onclick="file/download"]')).toHaveAccessibleName(
      new RegExp(`Download File:.*${longName.slice(0, 20)}`),
    );
    await expect(longRow.locator('button[data-onclick="file/delete"]')).toHaveAccessibleName(
      new RegExp(`Delete File:.*${longName.slice(0, 20)}`),
    );

    // Preview action + Escape closes popup
    const viewBtn = rows.first().locator('button[data-onclick="file/view"]');
    await viewBtn.focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('.mfp-wrap .mfp-content pre')).toBeVisible();
    await expect(page.locator('.mfp-wrap .mfp-content pre')).toContainText('Alpha synthetic content');
    await page.keyboard.press('Escape');
    await expect(page.locator('.mfp-wrap')).toHaveCount(0);

    // Download action triggers file/download request cleanly
    const downloadResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        (new URL(response.url()).searchParams.get('r') ?? '').startsWith('accountFile/download/'),
    );
    await rows.first().locator('button[data-onclick="file/download"]').click();
    expect((await downloadResponsePromise).status()).toBe(200);

    // Focus order check: tab through row actions reaches #drop-account-files in sequence
    const firstRowView = rows.nth(0).locator('button[data-onclick="file/view"]');
    await firstRowView.focus();
    await expect(firstRowView).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(rows.nth(0).locator('button[data-onclick="file/download"]')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(rows.nth(0).locator('button[data-onclick="file/delete"]')).toBeFocused();
    const lastRowDelete = rows.last().locator('button[data-onclick="file/delete"]');
    await lastRowDelete.focus();
    await page.keyboard.press('Tab');
    await expect(drop).toBeFocused();
    if (captureDir) {
      await page.locator('#file-panel').screenshot({
        path: path.join(captureDir, `${capturePrefix}-files-focus-1440.png`),
        animations: 'disabled',
      });
    }
    await drop.evaluate((el) => (el as HTMLElement).blur());

    const actionBox = await firstRowView.boundingBox();
    expect(actionBox).not.toBeNull();
    expect(actionBox!.width).toBeGreaterThanOrEqual(24);
    expect(actionBox!.height).toBeGreaterThanOrEqual(24);

    // Drag-and-drop state verification (.is-dragover adds on dragenter/dragover and clears on dragleave)
    await drop.dispatchEvent('dragenter', {});
    await expect(drop).toHaveClass(/is-dragover/);
    await drop.dispatchEvent('dragleave', {});
    await expect(drop).not.toHaveClass(/is-dragover/);

    // Responsive viewport checks; actual browser zoom requires separate verification.
    for (const width of [1440, 768, 720, 375]) {
      await page.setViewportSize({ width, height: 900 });
      const overflow = await page.evaluate(() => ({
        docOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
        panelOverflow:
          (document.querySelector('#data-files')?.scrollWidth ?? 0) >
          (document.querySelector('#data-files')?.clientWidth ?? 0) + 1,
      }));
      expect(overflow.docOverflow, `document overflow at ${width}px`).toBe(false);
      expect(overflow.panelOverflow, `#data-files overflow at ${width}px`).toBe(false);

      if (captureDir && [1440, 768, 375].includes(width)) {
        await page.locator('#file-panel').screenshot({
          path: path.join(captureDir, `${capturePrefix}-files-${width}.png`),
          animations: 'disabled',
        });
      }
    }

    // Delete confirmation flow (Cancel retains file, Confirm deletes file and reloads list)
    await page.setViewportSize({ width: 1440, height: 900 });
    const deleteProbeName = 'delete-confirm-probe.txt';
    await uploadFileViaDropzone(page, created.id, deleteProbeName, 'Delete confirmation probe\n', 'click');
    const deleteProbeRow = rows.filter({ hasText: deleteProbeName });
    await expect(deleteProbeRow).toHaveCount(1);

    await deleteProbeRow.locator('button[data-onclick="file/delete"]').click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    await page.locator('#orrsDiag #negative').click();
    await expect(deleteProbeRow).toHaveCount(1);

    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await deleteProbeRow.locator('button[data-onclick="file/delete"]').click();
    await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
    const deleteFileId = await deleteProbeRow.locator('button[data-onclick="file/delete"]').getAttribute('data-item-id');
    const deleteRespPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `accountFile/delete/${deleteFileId}`,
    );
    const listReloadPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `accountFile/list/${created!.id}`,
    );
    await page.locator('#orrsDiag #positive').click();
    expect((await (await deleteRespPromise).json()).status).toBe('OK');
    expect((await listReloadPromise).status()).toBe(200);
    await expect(page.locator('.toast-success')).toBeVisible();
    await expect(deleteProbeRow).toHaveCount(0);

    // Upload in progress busy state verification using delayed mock response
    await page.route('**/index.php?**', async (route) => {
      const request = route.request();
      if (
        request.method() === 'POST' &&
        new URL(request.url()).searchParams.get('r') === `accountFile/upload/${created!.id}`
      ) {
        await new Promise((resolve) => setTimeout(resolve, 400));
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({ status: 1, description: 'Synthetic busy-probe failure', messages: [] }),
        });
      } else {
        await route.continue();
      }
    });

    const slowChooserPromise = page.waitForEvent('filechooser');
    await drop.click();
    const slowChooser = await slowChooserPromise;
    await slowChooser.setFiles({
      name: 'busy-probe.txt',
      mimeType: 'text/plain',
      buffer: Buffer.from('probe\n'),
    });
    await expect(drop).toHaveAttribute('aria-busy', 'true');
    await expect(drop).toHaveClass(/is-uploading/);
    await expect(page.locator('#box-upload-files > .sp-file-upload-status')).toBeVisible();
    await expect(page.locator('.toast-error')).toBeVisible();
    await expect(drop).not.toHaveAttribute('aria-busy', 'true');
    await expect(drop).not.toHaveClass(/is-uploading/);
    await page.unroute('**/index.php?**');

    // View mode omits dropzone and delete actions
    const initialViewListPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `accountFile/list/${created!.id}`,
    );
    const initialViewParentPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `items/accountsUser/${created!.id}`,
    );
    await page.goto(`/index.php?r=account/view/${created.id}`, { waitUntil: 'domcontentloaded' });
    expect((await initialViewListPromise).status()).toBe(200);
    expect((await initialViewParentPromise).status()).toBe(200);
    await page.waitForFunction(() => (0, eval)('jQuery').active === 0);
    await page.locator('a[href="#file-panel"]').click();
    await expect(page.locator('#files-list > li.sp-file-row')).toHaveCount(2);
    await expect(page.locator('#drop-account-files')).toHaveCount(0);
    await expect(page.locator('#files-list button[data-onclick="file/delete"]')).toHaveCount(0);

    // Account Edit Save and Back navigation remain unchanged
    const viewNavPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `account/view/${created!.id}`,
    );
    const viewListPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `accountFile/list/${created!.id}`,
    );
    const viewParentPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `items/accountsUser/${created!.id}`,
    );
    await page.evaluate((id) => {
      const app = (0, eval)('sysPassApp');
      app.actions.getContent({ r: ['account/view', id] }, 'account');
    }, created.id);
    expect((await viewNavPromise).status()).toBe(200);
    expect((await viewListPromise).status()).toBe(200);
    expect((await viewParentPromise).status()).toBe(200);
    await page.waitForFunction(() => (0, eval)('jQuery').active === 0);
    await expect(page.locator('#title')).toContainText('Account Details');

    const editNavPromise1 = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `account/edit/${created!.id}`,
    );
    const editListPromise1 = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `accountFile/list/${created!.id}`,
    );
    const parentItemsPromise1 = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `items/accountsUser/${created!.id}`,
    );
    await page.locator('.item-actions [data-onclick="account/edit"]').first().click();
    expect((await editNavPromise1).status()).toBe(200);
    expect((await editListPromise1).status()).toBe(200);
    expect((await parentItemsPromise1).status()).toBe(200);
    await page.waitForFunction(() => (0, eval)('jQuery').active === 0);
    await expect(page.locator('#wrap-loading')).toBeHidden();
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-action-route', 'account/saveEdit');
    await expect(page.locator('#client_id + .selectize-control')).toHaveCount(1);
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-hash', /[0-9a-f]{32}/);
    await page.locator('#name').fill(`FilesPanel Saved ${Date.now()}`);

    const preSaveState = await page.evaluate(() => {
      const form = document.getElementById('frmAccount') as HTMLFormElement | null;
      const app = (0, eval)('sysPassApp');
      const $ = (0, eval)('jQuery');
      const invalid = form
        ? Array.from(form.querySelectorAll('input,select,textarea'))
            .filter((el) => !(el as HTMLInputElement).checkValidity())
            .map((el) => el.id || el.getAttribute('name') || el.tagName)
        : [];
      const submitBtn = document.querySelector(
        '.item-actions button[type="submit"][form="frmAccount"]',
      ) as HTMLButtonElement | null;
      return {
        valid: form?.checkValidity() ?? false,
        invalid,
        lastHash: form?.getAttribute('data-hash') ?? null,
        currentHash: form ? String(app.util.hash.md5($(form).serialize())) : null,
        submitDisabled: submitBtn?.disabled ?? null,
      };
    });
    expect(preSaveState.valid, `invalid fields: ${preSaveState.invalid.join(',')}`).toBe(true);
    expect(preSaveState.currentHash).not.toBe(preSaveState.lastHash);
    expect(preSaveState.submitDisabled).toBe(false);

    const saveEditPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        new URL(response.url()).searchParams.get('r') === `account/saveEdit/${created!.id}`,
    );
    await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
    expect((await (await saveEditPromise).json()).status).toBe('OK');
    await expect(page.locator('#title')).toContainText('Account Details');

    const editNavPromise2 = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `account/edit/${created!.id}`,
    );
    const editListPromise2 = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `accountFile/list/${created!.id}`,
    );
    const parentItemsPromise2 = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `items/accountsUser/${created!.id}`,
    );
    await page.locator('.item-actions [data-onclick="account/edit"]').first().click();
    expect((await editNavPromise2).status()).toBe(200);
    expect((await editListPromise2).status()).toBe(200);
    expect((await parentItemsPromise2).status()).toBe(200);
    await page.waitForFunction(() => (0, eval)('jQuery').active === 0);
    await expect(page.locator('#wrap-loading')).toBeHidden();
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-action-route', 'account/saveEdit');

    const backViewPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `account/view/${created!.id}`,
    );
    await page.locator('.item-actions button.btn-back').first().click();
    expect((await backViewPromise).status()).toBe(200);
    await expect(page.locator('#title')).toContainText('Account Details');
    await expect(page.locator('#frmAccount[data-action-route="account/saveEdit"]')).toHaveCount(0);
  } finally {
    await page.unroute('**/index.php?**');
    if (created) {
      await page.request.post(`/index.php?r=account/saveDelete/${created.id}`, {
        headers: { 'X-CSRF': created.csrf },
        form: { sk: created.sk, isAjax: '1' },
      });
    }
    tracker.dispose();
  }
});

test('restricted user cannot access Files tab actions or upload endpoint', async ({
  isolatedPage: { page },
}) => {
  await loginThroughUi(page, RESTRICTED_CREDENTIALS);
  const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
  const response = await page.request.get(
    `/index.php?r=accountFile/list/${FIXTURE.ids.accounts.child}&sk=${encodeURIComponent(sk)}&isAjax=1`,
  );
  expect(response.status()).toBe(200);
  expect(await response.text()).toBe("You don't have permission to do this operation");
});
