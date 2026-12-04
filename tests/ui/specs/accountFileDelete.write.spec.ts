// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { randomUUID } from 'node:crypto';
import type { Request } from '@playwright/test';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

for (const mode of ['row', 'selection'] as const) {
  for (const outcome of ['cancel', 'rejection', 'success'] as const) {
    test(`Item Manager Files ${mode} delete verifies ${outcome}`, async ({ sessionPage: { page, context, session } }) => {
      const tracker = new ActionTracker(page, context, { sessionEstablished: false });
      const accountId = FIXTURE.ids.accounts.parent;
      const suffix = randomUUID().slice(0, 8);
      const names = [`af-${suffix}-a.txt`];
      if (mode === 'selection') names.push(`af-${suffix}-b.txt`);
      const rejection = "You don't have permission to access this account";
      const action = 'accountFile/delete';
      const manager = TIER_B_INDEX_CASES.itemManager;
      const requests: string[] = [];
      let submittedItems: string[] = [];
      const recordRequest = (request: Request): void => {
        const route = parseActionRoute(request.url());
        if (route === action) submittedItems = new URL(request.url()).searchParams.getAll('items[]');
        if (route === action || route === manager.route) requests.push(route);
      };
      let cleanup: (() => Promise<void>) | undefined;

      try {
        await openSeededShell(page, tracker, session);
        const security = await page.evaluate(() => {
          const app = (0, eval)('sysPassApp');
          return { sk: String(app.sk.get()), csrf: String(app.config.CSRF ?? '') };
        });
        expect(security.csrf.length > 0).toBe(true);

        const readAttachments = async (id: number): Promise<Record<string, string>> => {
          const query = new URLSearchParams({ r: `accountFile/list/${id}`, del: '1', isAjax: '1', sk: security.sk });
          const response = await page.request.get(`/index.php?${query}`);
          expect(response.status()).toBe(200);
          const html = await response.text();
          return page.evaluate((markup) => {
            const doc = new DOMParser().parseFromString(markup, 'text/html');
            return Object.fromEntries(Array.from(doc.querySelectorAll('li.sp-file-row'), (row) => [
              row.querySelector('.sp-file-row__name')?.textContent?.trim() ?? '',
              row.querySelector('[data-onclick="file/delete"]')?.getAttribute('data-item-id') ?? '',
            ]));
          }, html);
        };
        const childFiles = await readAttachments(FIXTURE.ids.accounts.child);
        expect(childFiles[FIXTURE.names.childFile]).toBe(String(FIXTURE.ids.files.childDocument));
        cleanup = async () => {
          const remaining = await readAttachments(accountId);
          for (const name of names) {
            const fileId = remaining[name];
            if (fileId === undefined) continue;
            expect(fileId).toMatch(/^\d+$/);
            const query = new URLSearchParams({ r: `${action}/${fileId}`, isAjax: '1', sk: security.sk });
            const response = await page.request.get(`/index.php?${query}`, { headers: { 'X-CSRF': security.csrf } });
            expect(response.status()).toBe(200);
            expect((await response.json()).status).toBe('OK');
          }
        };

        for (const name of names) {
          const upload = await page.request.post(`/index.php?r=accountFile/upload/${accountId}`, {
            headers: { 'X-CSRF': security.csrf },
            multipart: {
              inFile: { name, mimeType: 'text/plain', buffer: Buffer.from('Synthetic Item Manager file\n') },
              sk: security.sk,
              isAjax: '1',
            },
          });
          expect(upload.status()).toBe(200);
          expect((await upload.json()).status).toBe('OK');
        }
        const before = await readAttachments(accountId);
        const ids = names.map((name) => {
          expect(before[name]).toMatch(/^\d+$/);
          return before[name]!;
        });
        expect(new Set(ids).size).toBe(names.length);

        await navigateTierBIndex(page, tracker, manager);
        const grid = page.locator('#data-table-tblFiles');
        const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
        const tabId = await panel.getAttribute('id');
        const tabIndex = await panel.getAttribute('data-tab-index');
        await page.locator(`#tabsHeader a[href="#${tabId}"]`).click();
        await expect(grid).toBeVisible();
        const fileRow = (id: string) => grid.locator(`tbody tr[data-item-id="${id}"]`);
        for (const [index, id] of ids.entries()) {
          const row = fileRow(id);
          await expect(row).toContainText(names[index]!);
          if (mode === 'selection') {
            await row.locator('label.mdl-checkbox').click();
            await expect(row).toHaveClass(/is-selected/);
          }
        }
        const selector = '[data-onclick="appMgmt/delete"][data-action-route="accountFile/delete"]';
        const control = mode === 'row'
          ? fileRow(ids[0]!).locator(selector)
          : panel.locator(`${selector}[data-selection="#data-table-tblFiles"]`);
        if (mode === 'row') {
          await expect(control).toHaveAttribute('data-item-id', ids[0]!);
        } else {
          await page.locator('#menu-tblFiles-menu-lower-right').click();
        }

        const deleteRoute = mode === 'row' ? `${action}/${ids[0]}` : action;
        const matchesDelete = (url: URL): boolean => url.searchParams.get('r') === deleteRoute;
        if (outcome === 'rejection') {
          await page.route(matchesDelete, async (route) => {
            if (mode === 'row') {
              // Exercise the UI's error handling while retaining the real target for read-back.
              await route.fulfill({ json: { status: 'ERROR', description: rejection, data: null } });
            } else {
              // A stale ID alongside the real selection must be rejected by the server.
              const url = new URL(route.request().url());
              url.searchParams.append('items[]', '2147483647');
              await route.continue({ url: url.toString() });
            }
          }, { times: 1 });
        }
        await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
        page.on('request', recordRequest);
        await control.click();
        const dialog = page.locator('#orrsDiag');
        await expect(dialog.locator('#alert-text')).toBeVisible();
        if (outcome === 'cancel') {
          const button = dialog.locator('#negative');
          const label = (await button.innerText()).trim();
          expect(label.length).toBeGreaterThan(0);
          const since = Date.now();
          await button.click();
          await expect(dialog).toBeHidden();
          await expect(page.locator('.toast-error .toast-message')).toHaveText(label);
          await expect(page.locator('.toast-success')).toHaveCount(0);
          await tracker.waitForQuiet(since);
          expect(requests).toEqual([]);
        } else {
          const dispatched = page.waitForRequest((request) => matchesDelete(new URL(request.url())));
          const deleted = page.waitForResponse((response) => matchesDelete(new URL(response.url())));
          const refreshed = page.waitForResponse((response) => parseActionRoute(response.url()) === manager.route);
          await dialog.locator('#positive').click();
          const request = await dispatched;
          expect(request.method()).toBe('GET');
          expect((await request.headerValue('x-csrf')) === security.csrf).toBe(true);
          const query = new URL(request.url()).searchParams;
          expect(query.get('isAjax')).toBe('1');
          expect(submittedItems.sort()).toEqual(mode === 'selection' ? [...ids].sort() : []);

          const response = await deleted;
          expect(response.status()).toBe(200);
          const result = await response.json();
          expect(result.status).toBe(outcome === 'success' ? 'OK' : 'ERROR');
          const description = outcome === 'rejection' ? rejection : mode === 'row' ? 'File deleted' : 'Files deleted';
          expect(result.description).toBe(description);
          expect(result.data).toBeNull();
          const refresh = await refreshed;
          expect(refresh.status()).toBe(200);
          expect(refresh.request().method()).toBe('GET');
          expect(new URL(refresh.url()).searchParams.get('tabIndex')).toBe(tabIndex);
          expect(requests).toEqual([action, manager.route]);
          const toast = outcome === 'success' ? '.toast-success' : '.toast-error';
          await expect(page.locator(`${toast} .toast-message`)).toHaveText(description);
          if (outcome === 'rejection') await expect(page.locator('.toast-success')).toHaveCount(0);
        }

        await expect(grid).toBeVisible();
        for (const id of ids) await expect(fileRow(id)).toHaveCount(outcome === 'success' ? 0 : 1);
        const expected = { ...before };
        if (outcome === 'success') for (const name of names) delete expected[name];
        expect(await readAttachments(accountId)).toEqual(expected);
        expect(await readAttachments(FIXTURE.ids.accounts.child)).toEqual(childFiles);
      } finally {
        page.off('request', recordRequest);
        await page.unrouteAll({ behavior: 'wait' });
        try {
          await cleanup?.();
        } finally {
          tracker.dispose();
        }
      }
    });
  }
}
