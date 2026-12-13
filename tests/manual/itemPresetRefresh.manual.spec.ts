// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { test, expect } from '../ui/src/session';
import { ActionTracker } from '../ui/src/readiness';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

for (const [theme, priority] of [['light', 210], ['dark', 230]] as const) {
  test(`permission preset save and grid refresh in ${theme}`, async ({ sessionPage: { page, context, session } }) => {
    test.setTimeout(60_000);
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const routeIs = (url: string, route: string) => new URL(url).searchParams.get('r') === route;
    const grid = page.locator('#data-table-tblItemPreset');
    const search = page.locator('#frmSearchItemPreset');
    const menu = page.locator('#menu-tblItemPreset-menu-lower-right');
    const dialog = page.locator('.sp-permission-preset');
    const close = dialog.getByRole('button', { name: 'Close' });
    const open = async () => {
      await menu.click();
      await page.getByRole('menuitem', { name: 'Permission Preset', exact: true }).click();
      await expect(dialog).toBeVisible();
    };
    const pick = async (id: string) => {
      const chooser = dialog.locator(id + ' + .selectize-control');
      await chooser.locator('.selectize-input').click();
      await chooser.locator('.option[data-value]:not([data-value=""])').first().click();
    };
    const post = (route: string) => page.waitForResponse(r => r.request().method() === 'POST' && routeIs(r.url(), route));
    const submit = () => dialog.locator('form').evaluate((form: HTMLFormElement) => form.requestSubmit());
    try {
      await openSeededShell(page, tracker, session);
      await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager);
      await page.locator('body.sp-app').evaluate((body, theme) => { body.dataset.theme = theme; }, theme);
      const panel = grid.locator('xpath=ancestor::*[@role="tabpanel"][1]');
      const panelId = await panel.getAttribute('id');
      const tab = page.locator(`#content [role=tab][aria-controls="${panelId}"]`);
      await tab.click();
      await open();
      const priorityField = dialog.locator('#priority');
      const generalTab = dialog.getByRole('tab', { name: 'General' });
      const grantsTab = dialog.getByRole('tab', { name: 'Permission Preset' });
      const save = dialog.locator('button[form="frmItemPreset"]');
      await priorityField.fill(String(priority));
      await grantsTab.click();
      await pick('#users_view');
      const grant = dialog.locator('#users_view + .selectize-control .item');
      const selectedGrant = (await grant.getAttribute('data-value')) ?? '';
      expect(selectedGrant).not.toBe('');

      const createRoute = 'itemPreset/saveCreate';
      let writes = 0;
      let releaseWrite!: () => void;
      let writeStarted!: () => void;
      const holdWrite = new Promise<void>(resolve => { releaseWrite = resolve; });
      const started = new Promise<void>(resolve => { writeStarted = resolve; });
      await page.route('**/index.php?**', async route => {
        if (route.request().method() === 'POST' && routeIs(route.request().url(), createRoute)) {
          writes++;
          writeStarted();
          await holdWrite;
        }
        await route.continue();
      });
      try {
        const rejected = post(createRoute);
        await submit();
        await started;
        await submit();
        await expect(dialog.locator('form')).toHaveAttribute('aria-busy', 'true', { timeout: 1000 });
        releaseWrite();
        const rejection = await rejected;
        expect(rejection.status()).toBe(200);
        expect((await rejection.json()).status).toBe('ERROR');
      } finally {
        releaseWrite();
      }
      await expect(dialog.locator('form')).not.toHaveAttribute('aria-busy', 'true');
      expect(writes).toBe(1);
      await expect(grant).toHaveAttribute('data-value', selectedGrant);
      await generalTab.click();
      await expect(priorityField).toHaveValue(String(priority));
      await pick('#selUser');
      await priorityField.fill('256');
      await grantsTab.click();
      await save.press('Enter');
      await expect(generalTab).toHaveAttribute('aria-selected', 'true', { timeout: 1500 });
      await expect(priorityField).toBeFocused();
      await expect(priorityField).toHaveValue('256');
      await grantsTab.click();
      await expect(grant).toHaveAttribute('data-value', selectedGrant);
      expect(writes).toBe(1);

      await generalTab.click();
      await priorityField.fill(String(priority));
      await grantsTab.click();
      const create = post(createRoute);
      await save.press('Enter');
      const created = await create;
      expect(created.status()).toBe(200);
      expect((await created.json()).status).toBe('OK');
      expect(writes).toBe(2);
      await page.unroute('**/index.php?**');
      await expect(dialog).toHaveCount(0);
      await expect(grid.locator('td.cell-data').filter({ hasText: new RegExp(`^${priority}$`) })).toBeVisible();

      // Seed a second matching row through the authenticated Web action.
      expect(await page.evaluate(async p => {
        const app = (0, eval)('sysPassApp');
        const data = new URLSearchParams({ type: 'account.permission', priority: String(p), user_id: '1', 'users_view[]': '2', sk: app.sk.get(), isAjax: '1' });
        const result = await fetch('/index.php?r=itemPreset/saveCreate', {
          method: 'POST', headers: { 'X-CSRF': app.config.CSRF }, body: data,
        });
        return (await result.json()).status;
      }, priority + 1)).toBe('OK');
      await search.evaluate((form: HTMLFormElement) => {
        (form.elements.namedItem('search') as HTMLInputElement).value = 'account.permission';
        (form.elements.namedItem('count') as HTMLInputElement).value = '1';
        form.requestSubmit();
      });
      const first = grid.locator('td.cell-data').filter({ hasText: new RegExp(`^${priority + 1}$`) });
      await expect(first).toBeVisible();
      await grid.locator('#btn-pager-next').click();
      const row = grid.locator('tr[data-item-id]').filter({
        has: page.locator('td.cell-data', { hasText: new RegExp(`^${priority}$`) }),
      });
      await expect(row).toBeVisible();
      await search.locator('[name=search]').fill('unsubmitted filter draft');
      const id = await row.getAttribute('data-item-id');
      const edit = grid.locator(`tr[data-item-id="${id}"] [data-action-route="itemPreset/edit"]`);
      await page.setViewportSize({ width: 590, height: 860 });
      const scroller = grid.locator('.sp-table-scroll');
      await scroller.evaluate((element: HTMLElement) => { element.style.maxWidth = '240px'; });
      expect(await scroller.evaluate(element => element.scrollWidth - element.clientWidth)).toBeGreaterThanOrEqual(32);
      const historyLength = () => page.evaluate(() => (0, eval)('sysPassApp').requests.history.length());
      const historyBefore = await historyLength();
      await edit.click();
      await dialog.locator('#fixed_enabled').press('Space');
      const editRoute = `itemPreset/saveEdit/${id}`;
      let releaseRead!: () => void;
      let readStarted!: () => void;
      const holdRead = new Promise<void>(resolve => { releaseRead = resolve; });
      const reading = new Promise<void>(resolve => { readStarted = resolve; });
      let appliedCriteria: Record<string, string> = {};
      await page.route('**/index.php?**', async route => {
        if (route.request().method() === 'GET' && routeIs(route.request().url(), 'itemPreset/search')) {
          appliedCriteria = Object.fromEntries(new URL(route.request().url()).searchParams);
          readStarted();
          await holdRead;
        }
        await route.continue();
      });
      try {
        const update = post(editRoute);
        await submit();
        expect((await (await update).json()).status).toBe('OK');
        await reading;
        await expect(dialog).toHaveCount(0);
        await expect(edit).toBeFocused();
        await scroller.evaluate(element => { element.scrollLeft = 32; });
        await expect.poll(() => scroller.evaluate(element => element.scrollLeft)).toBe(32);
        const other = page.locator(`#content [role=tab][aria-controls]:not([aria-controls="${panelId}"])`).first();
        await other.click();
        const read = page.waitForResponse(r => routeIs(r.url(), 'itemPreset/search'));
        releaseRead();
        expect((await read).status()).toBe(200);
        await page.waitForLoadState('networkidle');
        await expect(other).toBeFocused();
        await expect(other).toHaveAttribute('aria-selected', 'true');
      } finally {
        releaseRead();
      }
      expect(appliedCriteria).toMatchObject({ search: 'account.permission', start: '1', count: '1' });
      await expect(search.locator('[name=search]')).toHaveValue('unsubmitted filter draft');
      expect(await historyLength()).toBe(historyBefore);
      await tab.click();
      await expect(row).toBeVisible();
      await expect.poll(() => scroller.evaluate(element => element.scrollLeft)).toBe(32);
      await expect(row.getByTitle('Yes', { exact: true })).toBeVisible();
      await edit.click();
      await expect(dialog.locator('#fixed_enabled')).toBeChecked();
      await grantsTab.click();
      await expect(grant).toHaveAttribute('data-value', selectedGrant);
      await close.click();
      await expect(edit).toBeFocused();
      await page.unroute('**/index.php?**');

      for (const gridFirst of [false, true]) {
        await edit.click();
        await dialog.locator('#fixed_enabled').press('Space');
        let releaseReopen!: () => void;
        let releaseDialog!: () => void;
        let reopenReadStarted!: () => void;
        const holdReopen = new Promise<void>(resolve => { releaseReopen = resolve; });
        const holdDialog = new Promise<void>(resolve => { releaseDialog = resolve; });
        const readingReopen = new Promise<void>(resolve => { reopenReadStarted = resolve; });
        await page.route('**/index.php?**', async route => {
          if (route.request().method() === 'GET' && routeIs(route.request().url(), 'itemPreset/search')) {
            reopenReadStarted();
            await holdReopen;
          }
          if (gridFirst && routeIs(route.request().url(), `itemPreset/edit/${id}`)) {
            await holdDialog;
          }
          await route.continue();
        });
        try {
          const update = post(editRoute);
          await submit();
          expect((await (await update).json()).status).toBe('OK');
          await readingReopen;
          await expect(edit).toBeFocused();
          const opening = page.waitForRequest(request => routeIs(request.url(), `itemPreset/edit/${id}`));
          await edit.press('Enter');
          await opening;
          if (!gridFirst) await expect(close).toBeFocused();
          const read = page.waitForResponse(r => routeIs(r.url(), 'itemPreset/search'));
          releaseReopen();
          expect((await read).status()).toBe(200);
          await expect(row.getByTitle(gridFirst ? 'Yes' : 'No', { exact: true })).toBeVisible();
          releaseDialog();
          await expect(close).toBeFocused();
          await close.press('Enter');
          await expect(edit).toBeFocused();
        } finally {
          releaseReopen();
          releaseDialog();
          await page.unroute('**/index.php?**');
        }
      }

      const next = page.waitForResponse(response => routeIs(response.url(), 'accessManager/index'));
      await page.setViewportSize({ width: 1280, height: 720 });
      await page.locator(TIER_B_INDEX_CASES.accessManager.trigger).click();
      expect((await next).status()).toBe(200);
      await expect(page.locator('#content #data-table-tblUsers')).toBeAttached();
      const back = page.waitForResponse(response => routeIs(response.url(), 'itemManager/index'));
      await page.locator('#content .btn-back:visible').first().click();
      expect((await back).status()).toBe(200);
      await expect(menu).toBeAttached();
      console.log(JSON.stringify({ theme, invalidPriorityPosts: 0, rejected: 200, writes, read: '200', start: appliedCriteria.start, historyUnchanged: true }));
    } finally {
      tracker.dispose();
    }
  });
}
