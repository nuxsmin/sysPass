/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 */
import { randomUUID } from 'node:crypto';

import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

test('Category Save refreshes the active tab and persists the edited fields', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const suffix = randomUUID().slice(0, 8);
  const initialName = `E2E Category ${suffix}`;
  const updatedName = `E2E Updated Category ${suffix}`;
  const updatedDescription = 'Updated synthetic category description';

  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const security = await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
    });
    const created = await page.request.post('/index.php?r=category/saveCreate', {
      headers: { 'X-CSRF': security.csrf },
      form: { name: initialName, description: 'Original synthetic description', sk: security.sk, isAjax: '1' },
    });
    expect(created.status()).toBe(200);
    expect((await created.json()).status).toBe('OK');

    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblCategories');
    const panel = grid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    const panelId = await panel.getAttribute('id');
    const tabIndex = await panel.getAttribute('data-tab-index');
    expect(tabIndex).toBeTruthy();
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();

    const row = grid.locator('tr[data-item-id]').filter({ hasText: initialName });
    await expect(row).toHaveCount(1);
    const id = await row.getAttribute('data-item-id');
    expect(id).toMatch(/^\d+$/);
    const [opened] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'GET'
        && new URL(response.url()).searchParams.get('r') === `category/edit/${id}`),
      row.locator('[data-onclick="appMgmt/show"][data-action-route="category/edit"]').click(),
    ]);
    expect(opened.status()).toBe(200);

    const form = page.locator('#frmCategories');
    const saveRoute = `category/saveEdit/${id}`;
    await expect(form).toHaveAttribute('data-onsubmit', 'appMgmt/save');
    await expect(form).toHaveAttribute('data-action-route', saveRoute);
    await expect(form.locator('[name="name"]')).toHaveValue(initialName);
    await form.locator('[name="name"]').fill(updatedName);
    await form.locator('[name="description"]').fill(updatedDescription);
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const [saved, refreshed] = await Promise.all([
      page.waitForResponse((response) =>
        response.request().method() === 'POST' && new URL(response.url()).searchParams.get('r') === saveRoute),
      page.waitForResponse((response) =>
        response.request().method() === 'GET' && parseActionRoute(response.url()) === 'itemManager/index'),
      page.locator('button[form="frmCategories"]').click(),
    ]);
    const payload = new URLSearchParams(saved.request().postData() ?? '');
    expect(payload.getAll('name')).toEqual([updatedName]);
    expect(payload.getAll('description')).toEqual([updatedDescription]);
    expect(payload.getAll('isAjax')).toEqual(['1']);
    expect(saved.status()).toBe(200);
    const result = await saved.json();
    expect(result).toEqual({ status: 'OK', description: 'Category updated', data: null });
    await expect(page.locator('#toast-container .toast-success .toast-message')).toHaveText(result.description);
    await expect(form).toBeHidden();
    expect(refreshed.status()).toBe(200);
    expect(new URL(refreshed.url()).searchParams.get('tabIndex')).toBe(tabIndex);
    const updatedRow = grid.locator(`tr[data-item-id="${id}"]`);
    await expect(updatedRow).toContainText(updatedName);
    await expect(updatedRow).toContainText(updatedDescription);

    const read = await page.request.get('/index.php', {
      params: { r: 'category/search', sk: security.sk, isAjax: '1', search: updatedName },
    });
    expect(read.status()).toBe(200);
    const readback = await read.json();
    expect(readback.status).toBe('OK');
    const persistedFields = await page.evaluate(({ html, itemId }) => {
      const parsed = new DOMParser().parseFromString(html, 'text/html');
      const persistedRow = parsed.querySelector<HTMLTableRowElement>(`tr[data-item-id="${itemId}"]`);
      return Array.from(persistedRow?.cells ?? [], (cell) => cell.textContent?.trim());
    }, { html: readback.data.html as string, itemId: id });
    expect(persistedFields).toContain(updatedName);
    expect(persistedFields).toContain(updatedDescription);
  } finally {
    tracker.dispose();
  }
});
