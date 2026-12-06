// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import path from 'node:path';

import { test, expect } from '../src/session';
import { FIXTURE } from '../src/fixture';
import { accountCreateContract, accountEditContract, accountViewContract } from '../src/contracts';
import { ActionTracker } from '../src/readiness';
import { openSeededShell, navigateTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';
import { openSeededShellPage } from '../src/seeded-shell';

test('workspace and management tables remain usable at supported widths', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const captureDir = process.env.SP_UI_REFINEMENT_CAPTURE_DIR;

  async function capture(name: string, label: string): Promise<void> {
    if (captureDir) {
      await page.screenshot({
        path: path.join(captureDir, `${process.env.SP_UI_REFINEMENT_CAPTURE_PREFIX ?? ''}${name}-${label}.png`),
        fullPage: true,
        animations: 'disabled',
        mask: [page.locator('input[type="password"]')],
      });

    }
  }

  try {
    await openSeededShell(page, tracker, session);
    for (const [width, label] of [[1440, 'desktop'], [1024, 'narrow-desktop'], [768, 'tablet'], [375, 'mobile']] as const) {
      await page.setViewportSize({ width, height: 900 });
      await capture('phase1-workspace', label);
      await expect(page.locator('#search')).toBeVisible();
      await expect(page.locator('#client + .selectize-control')).toBeVisible();
      await expect(page.locator('#category + .selectize-control')).toBeVisible();
      await expect(page.locator('#btn-search-create')).toBeVisible();
      await expect(page.locator('footer #secure-info')).toBeVisible();
      await expect(page.locator('footer #app-info')).toBeVisible();
      await expect(page.locator('footer #app-info')).toHaveAttribute('rel', /noopener/);
      expect(await page.locator('footer').evaluate((footer) => {
        const bounds = footer.getBoundingClientRect();
        return bounds.bottom <= window.innerHeight + 1 && bounds.top > window.innerHeight / 2;
      })).toBe(true);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);

      if (width >= 1024) {
        const headerBoxes = await page.evaluate(() => {
          const items = Array.from(document.querySelectorAll<HTMLElement>('#data-search-header li[role="columnheader"]'));
          return items.map((li) => {
            const rect = li.getBoundingClientRect();
            const labelEl = li.querySelector<HTMLElement>('.sp-sort-label');
            const arrowsEl = li.querySelector<HTMLElement>('.sp-sort-arrows');
            const contentRight = Math.max(
              labelEl ? labelEl.getBoundingClientRect().right : rect.right,
              arrowsEl ? arrowsEl.getBoundingClientRect().right : rect.right,
            );
            return {
              left: rect.left,
              right: rect.right,
              contentRight,
            };
          });
        });
        expect(headerBoxes.length).toBe(5);
        for (let i = 0; i < headerBoxes.length - 1; i++) {
          expect(headerBoxes[i]!.contentRight, `header ${i} at width ${width} overlaps next column`).toBeLessThanOrEqual(headerBoxes[i + 1]!.left + 1);
        }
      }
    }

    await page.setViewportSize({ width: 1440, height: 900 });

    // Flat row structure, client avatar without pill chrome, tags under name, and button actions
    const firstRow = page.locator('#search-rows .account-label').first();
    await expect(firstRow).toHaveCSS('box-shadow', 'none');
    await expect(firstRow.locator('.field-customer .mdl-chip')).toHaveCount(0);
    await expect(firstRow.locator('.field-customer .mdl-chip__contact')).toBeVisible();
    await expect(firstRow.locator('.account-actions button.sp-row-action-btn').first()).toBeVisible();
    await expect(firstRow.locator('.account-actions button.sp-row-action-btn.mdl-button')).toHaveCount(0);
    await expect(firstRow.locator('.account-info button.icon-favorite')).toHaveAttribute('aria-pressed', /^(true|false)$/);

    // Sort directional buttons satisfy WCAG 24x24 minimum target size
    const sortArrowSizes = await page.locator('#data-search-header button.sort-down, #data-search-header button.sort-up').evaluateAll((els) =>
      els.map((el) => {
        const r = el.getBoundingClientRect();
        return { width: r.width, height: r.height };
      }),
    );
    expect(sortArrowSizes.length).toBeGreaterThan(0);
    for (const box of sortArrowSizes) {
      expect(box.width).toBeGreaterThanOrEqual(24);
      expect(box.height).toBeGreaterThanOrEqual(24);
    }

    // Column heading left edges align 1:1 with data cell left edges on desktop
    const colAlignment = await page.evaluate(() => {
      const headers = Array.from(document.querySelectorAll<HTMLElement>('#data-search-header li[role="columnheader"]'));
      const row = document.querySelector('#search-rows .account-label');
      if (!row || headers.length < 5) return [];
      const cells = [
        row.querySelector<HTMLElement>('.field-customer'),
        row.querySelector<HTMLElement>('.field-account'),
        row.querySelector<HTMLElement>('.field-category'),
        row.querySelector<HTMLElement>('.field-user'),
        row.querySelector<HTMLElement>('.field-url'),
      ];
      return headers.slice(0, 5).map((header, idx) => {
        const cell = cells[idx];
        return {
          idx,
          headerLeft: Math.round(header.getBoundingClientRect().left),
          cellLeft: cell ? Math.round(cell.getBoundingClientRect().left) : -1,
        };
      });
    });
    expect(colAlignment.length).toBe(5);
    for (const pair of colAlignment) {
      expect(Math.abs(pair.headerLeft - pair.cellLeft), `column ${pair.idx} alignment`).toBeLessThanOrEqual(2);
    }

    // Toolbar density readout, favorites filter state, tag drawer toggle, and sort heading button
    await expect(page.locator('#txt-slider')).toHaveText(/^\d+$/);
    const btnFilters = page.locator('button#btn-filters');
    await expect(btnFilters).toHaveAttribute('aria-expanded', 'false');
    await btnFilters.click();
    await expect(btnFilters).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('#search-filters-tags')).toBeVisible();
    await btnFilters.click();
    await expect(btnFilters).toHaveAttribute('aria-expanded', 'false');

    const favToggle = page.locator('#btn-favorite');
    await expect(favToggle).toHaveAttribute('aria-pressed', 'false');
    await favToggle.click();
    await expect(favToggle).toHaveAttribute('aria-pressed', 'true');
    await expect(favToggle).toHaveClass(/is-active/);
    await favToggle.click();
    await expect(favToggle).toHaveAttribute('aria-pressed', 'false');

    const sort = page.locator('#data-search-header button.sort-up').first();
    await expect(sort).toHaveAttribute('aria-label', /.+/);
    await sort.focus();
    await sort.press('Enter');
    await expect(page.locator('#data-search-header button.sort-up').first()).toHaveAttribute('aria-pressed', 'true');
    await expect(page.locator('#data-search-header li[role="columnheader"]').first()).toHaveAttribute('aria-sort', 'descending');

    const sortNameBtn = page.locator('#data-search-header button#btn-order-1');
    await sortNameBtn.focus();
    await sortNameBtn.press('Enter');
    await expect(page.locator('#data-search-header li[role="columnheader"]').nth(1)).toHaveAttribute('aria-sort', 'ascending');

    await page.locator('#search').fill(FIXTURE.names.childAccount);
    await page.locator('#search').press('Enter');
    await expect(page.locator('#search-rows .account-label', { hasText: FIXTURE.names.childAccount })).toBeVisible();
    await expect(page.locator('#search-rows .account-label', { hasText: FIXTURE.names.parentAccount })).toHaveCount(0);

    // Empty search result & reset recovery
    await page.locator('#search').fill('zzzz-nonexistent-query-9999');
    await page.locator('#search').press('Enter');
    await expect(page.locator('#search-rows .account-label')).toHaveCount(0);
    await page.locator('#btn-reset').click();
    await page.locator('#search').press('Enter');
    await expect(page.locator('#search-rows .account-label').first()).toBeVisible();

    // Dark mode and 200% zoom smoke checks on account listing
    await page.evaluate(() => {
      document.documentElement.querySelector('.sp-app')?.setAttribute('data-theme', 'dark');
    });
    await capture('phase1-workspace', 'dark');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.evaluate(() => {
      document.documentElement.querySelector('.sp-app')?.setAttribute('data-theme', 'light');
      document.body.style.zoom = '2';
    });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await page.evaluate(() => {
      document.body.style.zoom = '';
    });

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.accessManager);
    const table = page.locator('.mdl-tabs__panel.is-active .data-table').first();
    await expect(table).toBeVisible();
    await expect(table.locator('thead th').first()).not.toHaveCSS('background-color', 'rgb(57, 73, 171)');
    for (const [width, label] of [[1440, 'desktop'], [768, 'tablet'], [375, 'mobile']] as const) {
      await page.setViewportSize({ width, height: 900 });
      await capture('phase1-management', label);
      await expect(table).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      if (width === 375) {
        const scroll = page.locator('.mdl-tabs__panel.is-active .sp-table-scroll').first();
        await expect(scroll).toHaveAttribute('tabindex', '0');
        expect(await scroll.evaluate((element) => element.scrollWidth > element.clientWidth)).toBe(true);
        await expect(table.locator('tbody td.cell-data').first()).toHaveCSS('text-overflow', 'clip');
      }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    const selectAll = table.locator('thead input[type="checkbox"]');
    await selectAll.focus();
    await selectAll.press('Space');
    await expect(table.locator('tbody input[type="checkbox"]').first()).toBeChecked();
    await selectAll.press('Space');
    const viewUser = table.getByRole('button', { name: 'View User Details' }).first();
    await viewUser.focus();
    await viewUser.press('Enter');
    await expect(page.locator('#box-popup')).toBeVisible();
  } finally {
    tracker.dispose();
  }
});

test('account labels and actions remain usable in view, edit and create', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: session.authenticated });
  const options = {
    mode: 'in-shell' as const,
    accountId: FIXTURE.ids.accounts.child,
    accountName: FIXTURE.names.childAccount,
    parentAccount: FIXTURE.names.parentAccount,
    childFile: FIXTURE.names.childFile,
  };
  try {
    await openSeededShell(page, tracker, session);
    const view = accountViewContract(options);
    tracker.setContract(view);
    let since = Date.now();
    const childViewTrigger = page.locator('#search-rows .account-label', { hasText: FIXTURE.names.childAccount })
      .locator('button[data-onclick="account/view"]').first();
    await childViewTrigger.focus();
    await childViewTrigger.press('Enter');
    await tracker.waitForReady(view, since);

    for (const [width, label] of [[1440, 'desktop'], [768, 'tablet'], [375, 'mobile']] as const) {
      await page.setViewportSize({ width, height: 900 });
      await expect(page.locator('#account-panel tr').filter({ has: page.locator('#name') }).locator('.descField')).toBeVisible();
      await expect(page.locator('label[for="client_id-selectized"]')).toBeVisible();
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
      if (width === 375) {
        const linked = page.locator('#parent_account_id + .selectize-control .selectize-input');
        expect(await linked.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
        const selected = linked.locator('[data-value]').first();
        await expect(selected).toBeVisible();
        expect(await selected.evaluate((element) => element.scrollWidth <= element.clientWidth)).toBe(true);
        const bounds = await selected.evaluate((element) => {
          const item = element.getBoundingClientRect();
          const parent = element.parentElement!.getBoundingClientRect();
          const row = element.closest('tr')!.getBoundingClientRect();
          return { item: item.right, parent: parent.right, row: row.right, viewport: document.documentElement.clientWidth };
        });
        expect(bounds.item, JSON.stringify(bounds)).toBeLessThanOrEqual(Math.min(bounds.parent + 1, bounds.viewport));
      }
      if (process.env.SP_UI_REFINEMENT_CAPTURE_DIR) {
        await page.screenshot({
          path: path.join(process.env.SP_UI_REFINEMENT_CAPTURE_DIR, `phase2-account-${label}.png`),
          fullPage: true,
          animations: 'disabled',
          mask: [page.locator('input[type="password"]')],
        });

      }
    }

    await page.setViewportSize({ width: 1440, height: 900 });
    const edit = accountEditContract(options);
    tracker.setContract(edit);
    since = Date.now();
    await page.locator('.item-actions [data-onclick="account/edit"]').first().click();
    await tracker.waitForReady(edit, since);
    await expect(page.getByLabel('Account name')).toBeVisible();
    await expect(page.locator('.item-actions button[type="submit"]')).toBeVisible();

    await openSeededShellPage(page, tracker);
    const create = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
    tracker.setContract(create);
    since = Date.now();
    await page.locator('.btn-menu[data-route="account/create"]').first().click();
    await tracker.waitForReady(create, since);
    await expect(page.getByLabel('Account name')).toBeVisible();
    await expect(page.locator('label[for="client_id-selectized"]')).toBeVisible();
  } finally {
    tracker.dispose();
  }
});

test('configuration tabs and settings remain usable at supported widths', async ({ sessionPage: { page, context, session } }) => {
  test.setTimeout(90_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
    for (const [width, label] of [[1440, 'desktop'], [768, 'tablet'], [375, 'mobile']] as const) {
      await page.setViewportSize({ width, height: 900 });
      if (process.env.SP_UI_REFINEMENT_CAPTURE_DIR) {
        await page.screenshot({
          path: path.join(process.env.SP_UI_REFINEMENT_CAPTURE_DIR, `${process.env.SP_UI_REFINEMENT_CAPTURE_PREFIX ?? ''}configuration-${label}.png`),
          fullPage: true,
          animations: 'disabled',
          mask: [page.locator('input[type="password"]')],
        });
      }
    }

    const config = page.locator('.sp-config-tabs');
    const tabs = config.locator('.mdl-tabs__tab-bar');
    await expect(config.locator('#frmConfig')).toBeVisible();
    await expect(config.locator('label[for="sel-sitelang-selectized"]')).toBeVisible();
    await expect(config.locator('label[for="sel-sitetheme-selectized"]')).toBeVisible();
    await expect(page.getByRole('checkbox', { name: 'Force HTTPS' })).toHaveCount(1);
    const debug = page.getByRole('checkbox', { name: 'Enable debug' });
    const initiallyChecked = await debug.isChecked();
    await debug.focus();
    await debug.press('Space');
    expect(await debug.isChecked()).toBe(!initiallyChecked);
    await debug.press('Space');
    expect(await debug.isChecked()).toBe(initiallyChecked);
    const rows = config.locator('#frmConfig .sp-cfg-row');
    const rowBounds = await rows.evaluateAll((elements) => elements.map((element) => {
      const rect = element.getBoundingClientRect();
      return { top: rect.top, bottom: rect.bottom };
    }));
    for (const [index, row] of rowBounds.entries()) {
      if (index === 0) continue;
      const previous = rowBounds[index - 1];
      if (!previous) throw new Error('Missing previous configuration row');
      expect(row.top).toBeGreaterThanOrEqual(previous.bottom - 1);
    }
    await expect(config.locator('#frmConfig .sp-cfg-section__title').first()).not.toHaveCSS('background-color', 'rgb(57, 73, 171)');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth)).toBe(true);
    await expect(tabs).toHaveCSS('flex-wrap', 'nowrap');
    const unlabeledSwitches = await config.locator('.mdl-switch__input').evaluateAll((elements) =>
      elements.filter((element) => !element.getAttribute('aria-label') && !element.getAttribute('aria-labelledby')).length);
    expect(unlabeledSwitches).toBe(0);
    const lastTab = tabs.locator('a').last();
    await lastTab.focus();
    await lastTab.press('Enter');
    await expect(lastTab).toHaveClass(/is-active/);
    expect(await lastTab.evaluate((element) => {
      const tab = element.getBoundingClientRect();
      const bar = element.parentElement!.getBoundingClientRect();
      return tab.left >= bar.left - 1 && tab.right <= bar.right + 1;
    })).toBe(true);
    for (const width of [375, 768, 1440]) {
      await page.setViewportSize({ width, height: 900 });
      for (let index = 0; index < await tabs.locator('a').count(); index += 1) {
        const tab = tabs.locator('a').nth(index);
        await tab.click();
        await expect(tab).toHaveClass(/is-active/);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
      }
    }
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.evaluate(() => { document.body.style.zoom = '2'; });
    await expect(tabs).toHaveCSS('flex-wrap', 'nowrap');
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await page.evaluate(() => { document.body.style.zoom = ''; });
  } finally {
    tracker.dispose();
  }
});
