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
      const staleRow = mode === 'row' && outcome === 'rejection';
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
      let failed = false;

      try {
        await openSeededShell(page, tracker, session);
        const security = await page.evaluate(() => {
          const app = (0, eval)('sysPassApp');
          return { sk: String(app.sk.get()), csrf: String(app.config.CSRF ?? '') };
        });
        expect(security.csrf.length > 0).toBe(true);

        const readAttachments = async (id: number): Promise<{ name: string; id: string }[]> => {
          const query = new URLSearchParams({ r: `accountFile/list/${id}`, del: '1', isAjax: '1', sk: security.sk });
          const response = await page.request.get(`/index.php?${query}`);
          expect(response.status()).toBe(200);
          const html = await response.text();
          const attachments = await page.evaluate((markup) => {
            const doc = new DOMParser().parseFromString(markup, 'text/html');
            const list = doc.querySelector('#files-wrap #files-list');
            if (!list) return null;
            return Array.from(list.querySelectorAll('li.sp-file-row'), (row) => ({
              name: row.querySelector('.sp-file-row__name')?.textContent?.trim() ?? '',
              id: row.querySelector('[data-onclick="file/delete"]')?.getAttribute('data-item-id') ?? '',
            }));
          }, html);
          if (!attachments || attachments.some(({ name, id }) => !name || !/^\d+$/.test(id))) {
            throw new Error('Expected the authorized attachment list with file names and IDs');
          }
          return attachments;
        };
        const childFiles = await readAttachments(FIXTURE.ids.accounts.child);
        expect(childFiles).toContainEqual({ name: FIXTURE.names.childFile, id: String(FIXTURE.ids.files.childDocument) });
        const baseline = await readAttachments(accountId);
        expect(baseline.some(({ name }) => names.includes(name))).toBe(false);
        const caseFiles = ({ name, id }: { name: string; id: string }): boolean =>
          names.includes(name) && !baseline.some((file) => file.id === id);
        const deleteAttachment = async (id: string): Promise<void> => {
          const query = new URLSearchParams({ r: `${action}/${id}`, isAjax: '1', sk: security.sk });
          const response = await page.request.get(`/index.php?${query}`, { headers: { 'X-CSRF': security.csrf } });
          expect(response.status()).toBe(200);
          expect((await response.json()).status === 'OK', 'The fixture attachment deletion must succeed').toBe(true);
        };
        cleanup = async () => {
          const remaining = await readAttachments(accountId);
          for (const { id } of remaining.filter(caseFiles)) await deleteAttachment(id);
          expect((await readAttachments(accountId)).some(caseFiles), 'No attempt-owned files may remain').toBe(false);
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
          expect((await upload.json()).status === 'OK', 'The synthetic attachment upload must succeed').toBe(true);
        }
        const before = await readAttachments(accountId);
        const ids = names.map((name) => {
          const matches = before.filter((file) => file.name === name && caseFiles(file));
          expect(matches).toHaveLength(1);
          return matches[0]!.id;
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
        const survivors = before.filter(({ id }) => !ids.includes(id));
        if (staleRow) {
          // Remove the disposable file after rendering so the original grid control submits a stale ID.
          await deleteAttachment(ids[0]!);
          expect(await readAttachments(accountId)).toEqual(survivors);
          await expect(control).toBeVisible();
        }

        const deleteRoute = mode === 'row' ? `${action}/${ids[0]}` : action;
        const matchesDelete = (url: URL): boolean => url.searchParams.get('r') === deleteRoute;
        if (outcome === 'rejection' && mode === 'selection') {
          await page.route(matchesDelete, async (route) => {
            // A stale ID alongside the real selection must be rejected by the server.
            const url = new URL(route.request().url());
            url.searchParams.append('items[]', '2147483647');
            await route.continue({ url: url.toString() });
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
          const description = outcome === 'rejection' ? rejection : mode === 'row' ? 'File deleted' : 'Files deleted';
          expect(
            result?.status === (outcome === 'success' ? 'OK' : 'ERROR')
            && result.description === description && result.data === null,
            'The file deletion response must have the expected status, description, and empty data',
          ).toBe(true);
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
        const fileAbsent = staleRow || outcome === 'success';
        for (const id of ids) await expect(fileRow(id)).toHaveCount(fileAbsent ? 0 : 1);
        const expected = fileAbsent ? survivors : before;
        expect(await readAttachments(accountId)).toEqual(expected);
        expect(await readAttachments(FIXTURE.ids.accounts.child)).toEqual(childFiles);
      } catch (error) {
        failed = true;
        throw error;
      } finally {
        page.off('request', recordRequest);
        try {
          if (mode === 'selection' && outcome === 'rejection') await page.unrouteAll({ behavior: 'wait' });
          await cleanup?.();
        } catch (error) {
          if (!failed) throw error;
          console.warn('Synthetic attachment cleanup also failed');
        } finally {
          tracker.dispose();
        }
      }
    });
  }
}
