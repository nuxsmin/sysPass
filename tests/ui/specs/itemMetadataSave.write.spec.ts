// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import type { Request } from '@playwright/test';

import { accountCreateContract } from '../src/contracts';
import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { openSeededShell, runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

const metadata = [
  { item: 'category', grid: 'Categories', search: 'Category', selector: 'category_id', items: 'categories', hasDescription: true },
  { item: 'client', grid: 'Clients', search: 'Client', selector: 'client_id', items: 'clients', hasDescription: true },
  { item: 'tag', grid: 'Tags', search: 'Tag', selector: 'tags', items: 'tags', hasDescription: false },
] as const;

for (const { item, grid: gridName, search: searchName, hasDescription } of metadata) {
  for (const theme of ['light', 'dark'] as const) {
    test(`${item} Save handles Create and Edit in the ${theme} theme`, async ({
      sessionPage: { page, context, session },
    }) => {
      const tracker = new ActionTracker(page, context, { sessionEstablished: false });
      const prefix = `E2E Save ${theme} ${Date.now()}`;
      const desktop = { width: 1440, height: 900 };
      const managerLoads: Request[] = [];
      const trackManager = (request: Request) => {
        if (parseActionRoute(request.url()) === 'itemManager/index') managerLoads.push(request);
      };
      const matchesRoute = (request: Request, action: string) =>
        new URL(request.url()).searchParams.get('r') === action;

      try {
        await page.setViewportSize(desktop);
        await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
        await page.evaluate(mode => (0, eval)('sysPassApp').theme.setAppearanceMode(mode), theme);
        await expect(page.locator('body')).toHaveCSS('color-scheme', theme);
        page.on('request', trackManager);
        const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);
        const grid = page.locator(`#data-table-tbl${gridName}`);
        const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
        const panelId = await panel.getAttribute('id');
        await page.locator(`[data-tab-list] a[href="#${panelId}"]`).click();

        const search = panel.locator(`#frmSearch${searchName} input[name="search"]`);
        await search.fill(prefix);
        const searched = page.waitForResponse(response => matchesRoute(response.request(), `${item}/search`));
        await search.press('Enter');
        await searched;

        const dialog = page.locator('#box-popup');
        const form = dialog.locator(`#frm${gridName}`);
        const name = form.locator('input[name="name"]');
        const description = form.locator('input[name="description"]');
        const global = form.locator('#isglobal');
        const save = dialog.getByRole('button', { name: 'Save', exact: true });
        const cancel = dialog.getByRole('button', { name: 'Cancel', exact: true });
        const alert = dialog.locator('[data-metadata-save-error]');
        const create = panel.locator(`[data-action-route="${item}/create"]`);
        const row = grid.locator('tr[data-item-id]').filter({ hasText: prefix });

        async function readBack(id: string) {
          const query = new URLSearchParams({ r: `${item}/edit/${id}`, sk, isAjax: '1' });
          const response = await page.request.get(`/index.php?${query}`);
          expect(response.status()).toBe(200);
          const body = await response.json();
          expect(body.status).toBe('OK');
          return page.evaluate((html: string) => {
            const document = new DOMParser().parseFromString(html, 'text/html');
            return {
              name: document.querySelector<HTMLInputElement>('input[name="name"]')?.value,
              description: document.querySelector<HTMLInputElement>('input[name="description"]')?.value,
              global: document.querySelector<HTMLInputElement>('#isglobal')?.checked,
            };
          }, body.data.html);
        }

        for (const mode of ['Create', 'Edit'] as const) {
          const opener = mode === 'Create' ? create : row.locator(`[data-action-route="${item}/edit"]`);
          const id = mode === 'Edit' ? await row.getAttribute('data-item-id') : null;
          const previous = id ? await readBack(id) : null;
          await opener.click();
          await expect(cancel).toBeFocused();
          if (theme === 'dark') await page.setViewportSize({ width: 390, height: 720 });
          await expect(save).toHaveClass(/sp-btn-primary/);
          await expect(save).toBeInViewport();
          await expect(cancel).toBeInViewport();
          await expect(save).toHaveAttribute('form', `frm${gridName}`);
          await expect(alert).toBeHidden();

          if (id) {
            await name.fill(`${prefix} cancelled`);
            await cancel.click();
            await expect(dialog).toHaveCount(0);
            await expect(opener).toBeFocused();
            expect(await readBack(id)).toEqual(previous);
            await page.setViewportSize(desktop);
            await opener.click();
            if (theme === 'dark') await page.setViewportSize({ width: 390, height: 720 });
          }

          await name.fill(' ');
          const draft = `Description ${mode}`;
          if (hasDescription) await description.fill(draft);
          if (item === 'client') {
            if (await global.isChecked() !== (mode === 'Create')) {
              await form.locator('label[for="isglobal"]').click();
            }
            await expect(global).toBeChecked({ checked: mode === 'Create' });
          }

          const action = `${item}/save${mode}${id ? `/${id}` : ''}`;
          const urlMatches = (url: URL) => url.searchParams.get('r') === action;
          let writes = 0;
          let release = () => {};
          const delay = new Promise<void>(resolve => { release = resolve; });
          await page.route(urlMatches, async route => {
            writes++;
            await delay;
            await route.continue();
          });
          try {
            const rejected = page.waitForResponse(response => matchesRoute(response.request(), action));
            await save.click();
            await expect(form).toHaveAttribute('aria-busy', 'true');
            await expect(save).toBeDisabled();
            await expect(cancel).toBeDisabled();
            await expect(dialog.getByRole('button', { name: 'Close', exact: true })).toBeDisabled();
            await page.keyboard.press('Escape');
            await expect(dialog).toBeVisible();
            await expect(dialog.getByRole('status')).not.toBeEmpty();
            await form.evaluate(node => (node as HTMLFormElement).requestSubmit());
            release();
            expect((await (await rejected).json()).status).toBe('ERROR');
            await expect(alert).toBeVisible();
            await expect(alert).toBeFocused();
            await expect(name).toHaveValue(' ');
            if (hasDescription) await expect(description).toHaveValue(draft);
            if (item === 'client') await expect(global).toBeChecked({ checked: mode === 'Create' });
            await expect(save).toBeEnabled();
            await expect(cancel).toBeEnabled();
            expect(writes).toBe(1);
            if (id) expect(await readBack(id)).toEqual(previous);
          } finally {
            release();
            await page.unroute(urlMatches);
          }

          const value = `${prefix} ${mode}`;
          await name.fill(value);
          const saved = page.waitForResponse(response => matchesRoute(response.request(), action));
          const refreshed = page.waitForResponse(response => matchesRoute(response.request(), `${item}/search`));
          await save.click();
          expect((await (await saved).json()).status).toBe('OK');
          expect(new URL((await refreshed).url()).searchParams.get('search')).toBe(prefix);
          await expect(dialog).toHaveCount(0);
          await expect(row).toContainText(value);
          const savedId = await row.getAttribute('data-item-id');
          expect(savedId).toMatch(/^\d+$/);
          expect(await readBack(savedId!)).toEqual({
            name: value,
            description: hasDescription ? draft : undefined,
            global: item === 'client' ? mode === 'Create' : undefined,
          });
          await page.setViewportSize(desktop);
        }

        await row.locator(`[data-action-route="${item}/delete"]`).click();
        await expect(page.locator('#orrsDiag #alert-text')).toBeVisible();
        expect(managerLoads).toHaveLength(0);
      } finally {
        page.off('request', trackManager);
        tracker.dispose();
      }
    });
  }
}

test('Custom Field Create and Edit Save dispatch, recover from rejection, and persist', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const prefix = `E2E Field ${Date.now()}`;

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);
    const grid = page.locator('#data-table-tblCustomFields');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await panel.getAttribute('id')}"]`).click();
    const search = panel.locator('#frmSearchCustomField');
    await search.locator('label.mdl-button').click();
    await search.locator('input[name="search"]').fill(prefix);
    const searched = page.waitForResponse(response => parseActionRoute(response.url()) === 'customField/search');
    await search.locator('input[name="search"]').press('Enter');
    expect((await searched).status()).toBe(200);

    const row = grid.locator('tr[data-item-id]').filter({ hasText: prefix });
    const dialog = page.locator('#box-popup');
    const form = dialog.locator('#frmCustomFields');
    const name = form.locator('input[name="name"]');
    const help = form.locator('input[name="help"]');
    const save = dialog.getByRole('button', { name: 'Save', exact: true });
    const cancel = dialog.getByRole('button', { name: 'Cancel', exact: true });

    async function readBack(id: string) {
      const query = new URLSearchParams({ r: `customField/edit/${id}`, sk, isAjax: '1' });
      const response = await page.request.get(`/index.php?${query}`);
      expect(response.status()).toBe(200);
      const body = await response.json();
      expect(body.status).toBe('OK');
      return page.evaluate((html: string) => {
        const document = new DOMParser().parseFromString(html, 'text/html');
        const form = document.querySelector<HTMLFormElement>('#frmCustomFields')!;
        const fields: Record<string, FormDataEntryValue> = {};
        new FormData(form).forEach((value, key) => { fields[key] = value; });
        return fields;
      }, body.data.html);
    }

    for (const mode of ['Create', 'Edit'] as const) {
      const id = mode === 'Edit' ? await row.getAttribute('data-item-id') : null;
      const opener = id
        ? row.locator('[data-action-route="customField/edit"]')
        : panel.locator('[data-action-route="customField/create"]');
      await opener.click();
      const previous = id ? await readBack(id) : null;
      const action = `customField/save${mode}${id ? `/${id}` : ''}`;
      const isSave = (url: string) => new URL(url).searchParams.get('r') === action;
      function assertSaveRequest(request: Request, settings: Record<string, FormDataEntryValue>) {
        expect(request.method()).toBe('POST');
        const fields = new URLSearchParams(request.postData() ?? '');
        for (const [field, value] of Object.entries(settings)) {
          expect(fields.get(field), `Submitted ${field}`).toBe(value);
        }
      }

      if (id) {
        await name.fill(`${prefix} cancelled`);
        await cancel.click();
        await expect(dialog).toHaveCount(0);
        expect(await readBack(id)).toEqual(previous);
        await opener.click();
      }

      const draft = `Synthetic ${mode} field help`;
      await name.fill(' ');
      await help.fill(draft);
      const flag = mode === 'Create' ? 'required' : 'encrypted';
      await form.locator(`label[for="${flag}"]`).click();
      await expect(form.locator(`input[name="${flag}"]`)).toBeChecked();
      const rejected = page.waitForResponse(response => isSave(response.url()));
      await save.click();
      const rejection = await rejected;
      assertSaveRequest(rejection.request(), { name: ' ', help: draft });
      expect(rejection.status()).toBe(200);
      const rejectedSave = await rejection.json();
      expect(rejectedSave.status).toBe('ERROR');
      await expect(page.locator('.toast-error').last()).toContainText(rejectedSave.description);
      await expect(name).toHaveValue(' ');
      await expect(help).toHaveValue(draft);
      await expect(form.locator(`input[name="${flag}"]`)).toBeChecked();
      await expect(save).toBeEnabled();
      if (id) expect(await readBack(id)).toEqual(previous);

      const value = `${prefix} ${mode}`;
      await name.fill(value);
      const settings = await form.evaluate(node => {
        const fields: Record<string, FormDataEntryValue> = {};
        new FormData(node as HTMLFormElement).forEach((value, key) => { fields[key] = value; });
        return fields;
      });
      const saved = page.waitForResponse(response => isSave(response.url()));
      const refreshed = page.waitForResponse(response => parseActionRoute(response.url()) === 'customField/search');
      await save.click();
      const confirmation = await saved;
      assertSaveRequest(confirmation.request(), settings);
      expect(confirmation.status()).toBe(200);
      expect((await confirmation.json()).status).toBe('OK');
      expect(new URL((await refreshed).url()).searchParams.get('search')).toBe(prefix);
      await expect(dialog).toHaveCount(0);
      await expect(row).toContainText(value);
      const savedId = await row.getAttribute('data-item-id');
      expect(savedId).toMatch(/^\d+$/);
      expect(await readBack(savedId!)).toEqual(settings);
    }
  } finally {
    tracker.dispose();
  }
});

test('inline metadata Save refreshes account selectors and preserves the account draft', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    const contract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
    tracker.setContract(contract);
    const since = Date.now();
    await page.locator('.btn-menu[data-route="account/create"]').first().click();
    await tracker.waitForReady(contract, since);
    const account = page.locator('#frmAccount');
    const accountName = account.locator('input[name="name"]');
    await accountName.fill('Synthetic account draft');
    const dialog = page.locator('#box-popup');

    for (const { item, selector, items } of metadata) {
      const field = account.locator(`#${selector}`);
      const fixtureIds = {
        category: FIXTURE.ids.categories.primary,
        client: FIXTURE.ids.clients.primary,
        tag: FIXTURE.ids.tags.primary,
      };
      const selection = await field.evaluate((node, id) => {
        const control = node as HTMLSelectElement & { selectize: { setValue(value: string, silent: boolean): void } };
        control.selectize.setValue(String(id), true);
        return Array.from(control.selectedOptions, option => option.value);
      }, fixtureIds[item]);
      expect(selection).toEqual([String(fixtureIds[item])]);
      const opener = account.locator(`button[data-item-dst="${selector}"]`);
      await opener.click();
      const name = `E2E inline ${item} ${Date.now()}`;
      await dialog.locator('input[name="name"]').fill(name);
      const refreshed = page.waitForResponse(response => parseActionRoute(response.url()) === `items/${items}`);
      await dialog.getByRole('button', { name: 'Save', exact: true }).click();
      expect((await refreshed).status()).toBe(200);
      await expect(dialog).toHaveCount(0);
      await expect(opener).toBeFocused();
      await expect(accountName).toHaveValue('Synthetic account draft');
      await expect.poll(() => field.evaluate(node =>
        Array.from((node as HTMLSelectElement).selectedOptions, option => option.value))).toEqual(selection);
      await expect.poll(() => field.evaluate((node, label) => {
        const control = node as HTMLSelectElement & { selectize: { options: Record<string, { name: string }> } };
        return Object.values(control.selectize.options).some(option => option.name === label);
      }, name)).toBe(true);
    }
  } finally {
    tracker.dispose();
  }
});
