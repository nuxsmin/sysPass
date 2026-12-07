// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { mkdirSync } from 'node:fs';
import path from 'node:path';

import type { Locator, Page } from '@playwright/test';
import { test, expect } from '../src/session';
import { ActionTracker } from '../src/readiness';
import { openSeededShell, navigateTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

interface ContrastFailure {
  selector: string;
  fg: string;
  bg: string;
  ratio: number;
  minRatio: number;
}

async function measureContrast(
  page: Page,
  checks: Array<{ selector: string; minRatio: number }>,
): Promise<ContrastFailure[]> {
  return page.evaluate((items) => {
    const parseColor = (raw: string): [number, number, number, number] => {
      const m = raw.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
      if (!m) return [0, 0, 0, 0];
      return [Number(m[1]), Number(m[2]), Number(m[3]), m[4] === undefined ? 1 : Number(m[4])];
    };
    const composite = (
      fg: [number, number, number, number],
      bg: [number, number, number, number],
    ): [number, number, number, number] => {
      const a = fg[3];
      if (a >= 0.999) return fg;
      const outA = a + bg[3] * (1 - a);
      if (outA <= 0) return [0, 0, 0, 0];
      return [
        Math.round((fg[0] * a + bg[0] * bg[3] * (1 - a)) / outA),
        Math.round((fg[1] * a + bg[1] * bg[3] * (1 - a)) / outA),
        Math.round((fg[2] * a + bg[2] * bg[3] * (1 - a)) / outA),
        outA,
      ];
    };
    const luminance = ([r, g, b]: [number, number, number, number]): number => {
      const channel = (c: number) => {
        const v = c / 255;
        return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4);
      };
      return 0.2126 * channel(r) + 0.7152 * channel(g) + 0.0722 * channel(b);
    };
    const resolveBg = (el: Element): [number, number, number, number] => {
      const layers: Array<[number, number, number, number]> = [];
      let cur: Element | null = el;
      while (cur) {
        layers.push(parseColor(getComputedStyle(cur).backgroundColor));
        cur = cur.parentElement;
      }
      layers.push([255, 255, 255, 1]);
      return layers.reduceRight((acc, layer) => composite(layer, acc), [255, 255, 255, 1]);
    };

    const failures: ContrastFailure[] = [];
    for (const item of items) {
      const el = document.querySelector(item.selector);
      if (!el) continue;
      const style = getComputedStyle(el);
      if (style.display === 'none' || style.visibility === 'hidden') continue;
      const bg = resolveBg(el);
      const fg = composite(parseColor(style.color), bg);
      const l1 = luminance(fg);
      const l2 = luminance(bg);
      const ratio = (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
      if (ratio < item.minRatio) {
        failures.push({
          selector: item.selector,
          fg: `rgb(${fg[0]}, ${fg[1]}, ${fg[2]})`,
          bg: `rgb(${bg[0]}, ${bg[1]}, ${bg[2]})`,
          ratio: Number(ratio.toFixed(2)),
          minRatio: item.minRatio,
        });
      }
    }
    return failures;
  }, checks);
}

async function capture(page: Page, name: string): Promise<void> {
  const dir = process.env.SP_UI_REFINEMENT_CAPTURE_DIR;
  if (!dir) return;
  mkdirSync(dir, { recursive: true });
  await page.screenshot({
    path: path.join(dir, `${process.env.SP_UI_REFINEMENT_CAPTURE_PREFIX ?? ''}${name}.png`),
    fullPage: false,
    animations: 'disabled',
    mask: [page.locator('input[type="password"]')],
  });
}

async function boxOf(locator: Locator): Promise<{ left: number; top: number; right: number; bottom: number; width: number; height: number }> {
  return locator.evaluate((el) => {
    const r = el.getBoundingClientRect();
    return {
      left: Math.round(r.left),
      top: Math.round(r.top),
      right: Math.round(r.right),
      bottom: Math.round(r.bottom),
      width: Math.round(r.width),
      height: Math.round(r.height),
    };
  });
}

test('configuration contextual help popovers preserve layout geometry, accessibility, and multi-viewport usability across all tabs', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(180_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const unexpectedRequests: string[] = [];
  const trackConfigMutation = (request: { url(): string }) => {
    const url = request.url();
    const route = new URL(url).searchParams.get('r') ?? new URL(url).pathname;
    if (/(^|\/)config[A-Z][a-z]+\/(save|import|fileBackup|xmlExport)/.test(route)) {
      unexpectedRequests.push(url);
    }
  };
  page.on('request', trackConfigMutation);

  try {
    await openSeededShell(page, tracker, session);
    await page.setViewportSize({ width: 1440, height: 900 });
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);

    await page.evaluate(() => {
      document.documentElement.dataset.helpTestSubmissions = '0';
      document.addEventListener('submit', () => {
        const data = document.documentElement.dataset;
        data.helpTestSubmissions = String(Number(data.helpTestSubmissions) + 1);
      }, true);
    });

    const config = page.locator('.sp-config-tabs');
    const tabLinks = config.locator('.mdl-tabs__tab-bar .mdl-tabs__tab');
    await expect(tabLinks).toHaveCount(8);

    // 1. Accounts -> Results per page (#account_count): exact geometry preservation & repeated click toggle
    await tabLinks.nth(1).click();
    const accountsPanel = config.locator('.mdl-tabs__panel.is-active');
    const resultsInput = accountsPanel.locator('#account_count');
    const resultsTrigger = accountsPanel.locator('button[aria-controls="account_count-help"]');
    const resultsPopover = accountsPanel.locator('#account_count-help');
    const nextRow = accountsPanel.locator('#account_link_enabled').locator('xpath=ancestor::*[contains(@class,"sp-cfg-row") or contains(@class,"sp-cfg-switch")][1]');

    await resultsInput.fill('42');
    const triggerBefore = await boxOf(resultsTrigger);
    const nextRowBefore = await boxOf(nextRow);
    await capture(page, 'after-accounts-closed');

    expect(triggerBefore.width).toBeGreaterThanOrEqual(24);
    expect(triggerBefore.height).toBeGreaterThanOrEqual(24);

    const clickX = triggerBefore.left + triggerBefore.width / 2;
    const clickY = triggerBefore.top + triggerBefore.height / 2;
    await page.mouse.click(clickX, clickY);
    await expect(resultsPopover).toBeVisible();
    await expect(resultsTrigger).toHaveAttribute('aria-expanded', 'true');
    await expect(page.locator('[data-help-popover]:popover-open')).toHaveCount(1);

    const triggerOpen = await boxOf(resultsTrigger);
    const nextRowOpen = await boxOf(nextRow);
    const popoverBox = await boxOf(resultsPopover);
    expect(triggerOpen).toEqual(triggerBefore);
    expect(nextRowOpen.top).toBe(nextRowBefore.top);
    expect(popoverBox.left).toBeGreaterThanOrEqual(0);
    expect(popoverBox.top).toBeGreaterThanOrEqual(0);
    expect(popoverBox.right).toBeLessThanOrEqual(1440);
    expect(popoverBox.bottom).toBeLessThanOrEqual(900);
    await capture(page, 'after-accounts-open');

    // Inside click keeps popover open
    await resultsPopover.locator('p').click();
    await expect(resultsPopover).toBeVisible();

    // Repeated click at the exact original coordinates closes it immediately
    await page.mouse.click(clickX, clickY);
    await expect(resultsPopover).toBeHidden();
    await expect(resultsTrigger).toHaveAttribute('aria-expanded', 'false');
    expect(await boxOf(resultsTrigger)).toEqual(triggerBefore);
    expect((await boxOf(nextRow)).top).toBe(nextRowBefore.top);
    expect(await resultsInput.inputValue()).toBe('42');

    // 2. Keyboard interactions (Enter, Space, Escape, Tab without focus trap) + CDP AX check
    await resultsTrigger.focus();
    await page.keyboard.press('Enter');
    await expect(resultsPopover).toBeVisible();
    await expect(resultsTrigger).toHaveAttribute('aria-expanded', 'true');

    const cdp = await context.newCDPSession(page);
    const { root } = await cdp.send('DOM.getDocument');
    const { nodeId: triggerNodeId } = await cdp.send('DOM.querySelector', {
      nodeId: root.nodeId,
      selector: 'button[aria-controls="account_count-help"]',
    });
    const { nodes: [axTrigger] } = await cdp.send('Accessibility.getPartialAXTree', {
      nodeId: triggerNodeId,
      fetchRelatives: false,
    });
    expect(axTrigger).toBeDefined();
    if (!axTrigger) throw new Error('Missing accessibility node for account_count help trigger');
    expect(axTrigger.role?.value).toBe('button');
    expect(axTrigger.name?.value).toBe('Help – Results per page');
    expect(axTrigger.properties?.find((p) => p.name === 'expanded')?.value.value).toBe(true);
    await cdp.detach();

    // Tabbing past help leaves the following control visible, including on narrow screens.
    await page.keyboard.press('Tab');
    await expect(accountsPanel.locator('#account_link_enabled')).toBeFocused();
    await expect(resultsPopover).toBeHidden();
    await page.setViewportSize({width: 320, height: 450});
    await resultsTrigger.press('Enter');
    await expect(resultsPopover).toBeVisible();
    await page.keyboard.press('Tab');
    await expect(accountsPanel.locator('#account_link_enabled')).toBeFocused();
    await expect(resultsPopover).toBeHidden();
    await page.setViewportSize({width: 1440, height: 900});

    await resultsTrigger.press('Enter');
    await expect(resultsPopover).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(resultsPopover).toBeHidden();
    await expect(resultsTrigger).toHaveAttribute('aria-expanded', 'false');
    await expect(resultsTrigger).toBeFocused();

    // Space opens & closes when trigger is focused
    await resultsTrigger.focus();
    await page.keyboard.press('Space');
    await expect(resultsPopover).toBeVisible();
    await page.keyboard.press('Space');
    await expect(resultsPopover).toBeHidden();

    // Outside interaction closes popover
    await resultsTrigger.click();
    await expect(resultsPopover).toBeVisible();

    // Help inside a native modal gets the first Escape.
    await page.evaluate(() => {
      const dialog = document.createElement('dialog');
      dialog.id = 'test-help-dialog';
      const field = document.querySelector('#account_count')!.cloneNode() as HTMLInputElement;
      field.id = 'test-dialog-input';
      field.value = '42';
      const help = document.querySelector('[aria-controls="account_count-help"]')!.parentElement!.cloneNode(true) as HTMLElement;
      const button = help.querySelector('button')!;
      const panel = help.querySelector('[id]')!;
      panel.id = 'test-dialog-help';
      panel.setAttribute('hidden', '');
      button.setAttribute('aria-controls', panel.id);
      button.setAttribute('aria-expanded', 'false');
      dialog.append(field, help);
      document.querySelector('.sp-app')!.append(dialog);
      dialog.showModal();
    });
    const dialog = page.locator('#test-help-dialog');
    await dialog.locator('button').click();
    await expect(dialog.locator('#test-dialog-help')).toBeVisible();
    await dialog.locator('button').focus();
    await page.keyboard.press('Escape');
    await expect(dialog.locator('#test-dialog-help')).toBeHidden();
    await expect(dialog).toBeVisible();
    await expect(dialog.locator('button')).toBeFocused();
    await expect(dialog.locator('input')).toHaveValue('42');
    await page.keyboard.press('Escape');
    await expect(dialog).toBeHidden();
    await dialog.evaluate((el) => el.remove());
    await resultsTrigger.click();
    await expect(resultsPopover).toBeVisible();
    await accountsPanel.locator('#accounts-searching-title').click();
    await expect(resultsPopover).toBeHidden();

    // 3. Single-open enforcement & scroll behavior inside .mdl-layout__content
    await page.setViewportSize({ width: 1440, height: 520 });
    await resultsTrigger.click();
    const expireTrigger = accountsPanel.locator('button[aria-controls="account_expire_time-help"]');
    const expirePopover = accountsPanel.locator('#account_expire_time-help');
    await expireTrigger.click();
    await expect(resultsPopover).toBeHidden();
    await expect(expirePopover).toBeVisible();
    await expect(page.locator('[data-help-popover]:popover-open')).toHaveCount(1);

    const expireBeforeScroll = await boxOf(expirePopover);
    await page.evaluate(() => {
      const scroller = document.querySelector('.mdl-layout__content') as HTMLElement | null;
      if (scroller) scroller.scrollTop += 40;
    });
    const expireTriggerAfterScroll = await boxOf(expireTrigger);
    const expireAfterScroll = await boxOf(expirePopover);
    expect(Math.abs(expireAfterScroll.top - expireBeforeScroll.top)).toBeGreaterThan(20);
    expect(expireAfterScroll.top >= expireTriggerAfterScroll.bottom || expireAfterScroll.bottom <= expireTriggerAfterScroll.top).toBe(true);

    // Scroll far down so trigger exits scroll viewport -> popover closes cleanly
    await page.evaluate(() => {
      const scroller = document.querySelector('.mdl-layout__content') as HTMLElement | null;
      if (scroller) scroller.scrollTop = scroller.scrollHeight;
    });
    await expect(expirePopover).toBeHidden();
    await page.evaluate(() => {
      const scroller = document.querySelector('.mdl-layout__content') as HTMLElement | null;
      if (scroller) scroller.scrollTop = 0;
    });
    await page.setViewportSize({ width: 1440, height: 900 });

    // 4. Exhaustive sweep across all 8 Configuration Management tabs
    // Force hidden dependent fieldsets open temporarily in DOM only to exercise hidden-by-default triggers (Wiki/LDAP/Mail/Backup)
    for (let tabIndex = 0; tabIndex < 8; tabIndex += 1) {
      await tabLinks.nth(tabIndex).click();
      const panel = config.locator('.mdl-tabs__panel.is-active');
      await expect(panel).toBeVisible();

      if ([1, 2, 3, 5].includes(tabIndex)) {
        await panel.evaluate((el) => {
          el.querySelectorAll<HTMLElement>('.sp-cfg-dependents[hidden]').forEach((dep) => {
            dep.hidden = false;
            dep.dataset.testRevealed = '1';
          });
        });
      }

      const triggers = panel.locator('[data-help-trigger]');
      const count = await triggers.count();
      for (let i = 0; i < count; i += 1) {
        const trigger = triggers.nth(i);
        if (!(await trigger.isVisible())) continue;

        const controlsId = await trigger.getAttribute('aria-controls');
        expect(controlsId, `tab ${tabIndex} trigger ${i} aria-controls`).toBeTruthy();
        expect(await trigger.getAttribute('type')).toBe('button');
        expect((await trigger.getAttribute('aria-label'))?.trim()).toMatch(/^Help – .+/);

        await trigger.scrollIntoViewIfNeeded();
        const tBefore = await boxOf(trigger);
        expect(tBefore.width).toBeGreaterThanOrEqual(24);
        expect(tBefore.height).toBeGreaterThanOrEqual(24);

        await trigger.click();
        const popover = panel.locator(`#${controlsId}`);
        await expect(popover).toBeVisible();
        await expect(trigger).toHaveAttribute('aria-expanded', 'true');
        await expect(page.locator('[data-help-popover]:popover-open')).toHaveCount(1);

        const tAfter = await boxOf(trigger);
        const pBox = await boxOf(popover);
        expect(Math.abs(tAfter.left - tBefore.left)).toBeLessThanOrEqual(1);
        expect(Math.abs(tAfter.top - tBefore.top)).toBeLessThanOrEqual(1);
        expect(pBox.left).toBeGreaterThanOrEqual(0);
        expect(pBox.top).toBeGreaterThanOrEqual(0);
        expect(pBox.right).toBeLessThanOrEqual(1440);
        expect(pBox.bottom).toBeLessThanOrEqual(900);
        expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);

        if (tabIndex === 6 && i === 0) {
          await capture(page, 'after-import-open');
        } else if (tabIndex === 7 && i === 0) {
          await capture(page, 'after-info-open');
        }

        await page.keyboard.press('Escape');
        await expect(popover).toBeHidden();
        await expect(trigger).toHaveAttribute('aria-expanded', 'false');
      }

      if ([1, 2, 3, 5].includes(tabIndex)) {
        await panel.evaluate((el) => {
          el.querySelectorAll<HTMLElement>('.sp-cfg-dependents[data-test-revealed="1"]').forEach((dep) => {
            dep.hidden = true;
            delete dep.dataset.testRevealed;
          });
        });
      }
    }

    // 5. Important inline security descriptions and Information diagnostic disclosures remain visible/functional
    await tabLinks.nth(4).click();
    await expect(config.locator('#config-encryption .sp-cfg-notice, #config-encryption .sp-cfg-section__intro').first()).toBeVisible();

    await tabLinks.nth(5).click();
    const exportDescription = config.locator('#frmExport .sp-cfg-notice');
    for (const name of ['exportPwd', 'exportPwdR']) {
      await expect(config.locator(`#frmExport input[name="${name}"]`)).toHaveAttribute(
        'aria-describedby', 'export-password-guidance',
      );
    }
    await expect(exportDescription).toBeVisible();
    await expect(exportDescription).toContainText('exported in an encrypted way');

    await tabLinks.nth(6).click();
    for (const [id, text] of [
      ['importPwd', /XML files that have been encrypted/],
      ['importMasterPwd', /different master password/],
    ] as const) {
      await expect(config.locator(`#${id}-hint`)).toBeVisible();
      await expect(config.locator(`#${id}`)).toHaveAccessibleDescription(text);
    }
    await expect(config.locator('#config-import-workflow .sp-cfg-section__intro')).toContainText('created automatically');

    await tabLinks.nth(7).click();
    const infoDbSummary = config.locator('#info-db-statistics > summary');
    await infoDbSummary.click();
    await expect(config.locator('#info-db-statistics')).toHaveAttribute('open', '');
    await infoDbSummary.click();

    // 6. Tab switch dismisses open popover automatically
    await config.locator('button[aria-controls="info-locale-help"]').click();
    await expect(config.locator('#info-locale-help')).toBeVisible();
    await tabLinks.nth(0).click();
    await expect(page.locator('[data-help-popover]:popover-open')).toHaveCount(0);

    // 7. Fragment navigation replacement leaves no orphaned popovers or duplicate listeners
    await tabLinks.nth(1).click();
    await resultsTrigger.click();
    await expect(resultsPopover).toBeVisible();
    const previousPosition = await boxOf(resultsTrigger);
    const previousPopover = await boxOf(resultsPopover);
    await resultsTrigger.evaluate(trigger => {
      const row = trigger.closest('.sp-cfg-row')!;
      requestAnimationFrame(() => {
        const spacer = document.createElement('div');
        spacer.id = 'test-async-help-spacer';
        spacer.style.height = '60px';
        row.before(spacer);
      });
    });
    await expect.poll(async () => (await boxOf(resultsTrigger)).top - previousPosition.top).toBeGreaterThan(50);
    await expect.poll(async () => (await boxOf(resultsPopover)).top - previousPopover.top).toBeGreaterThan(50);
    await page.locator('#test-async-help-spacer').evaluate(spacer => spacer.remove());

    for (let attempt = 0; attempt < 2; attempt++) {
      const oldTrigger = await resultsTrigger.elementHandle();
      await expect(resultsPopover).toBeVisible();
      await oldTrigger.evaluate(trigger => {
        const region = trigger.closest('.sp-help')!;
        const replacement = region.cloneNode(true) as HTMLElement;
        replacement.querySelector('button')!.setAttribute('aria-expanded', 'false');
        replacement.querySelector('[data-help-popover]')!.setAttribute('hidden', '');
        requestAnimationFrame(() => region.replaceWith(replacement));
      });
      await expect.poll(() => oldTrigger.evaluate(trigger => ({
        connected: trigger.isConnected,
        expanded: trigger.getAttribute('aria-expanded'),
        panelHidden: trigger.nextElementSibling?.hasAttribute('hidden'),
      }))).toEqual({connected: false, expanded: 'false', panelHidden: true});
      await oldTrigger.dispose();
      await expect(page.locator('[data-help-popover]:popover-open')).toHaveCount(0);
      await resultsTrigger.click();
      await expect(resultsPopover).toBeVisible();
    }

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.accessManager);
    await expect(page.locator('[data-help-popover]:popover-open')).toHaveCount(0);

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
    await tabLinks.nth(1).click();
    await resultsTrigger.click();
    await expect(resultsPopover).toBeVisible();
    await resultsTrigger.click();
    await expect(resultsPopover).toBeHidden();

    // 8. Dark & Light contrast checks + keyboard focus-visible outline
    await resultsInput.focus();
    await page.keyboard.press('Tab');
    await expect(resultsTrigger).toBeFocused();
    const outlineStyle = await resultsTrigger.evaluate((el) => getComputedStyle(el).outlineStyle);
    expect(outlineStyle).toBe('solid');
    await resultsTrigger.click();
    await expect(resultsPopover).toBeVisible();
    expect(await measureContrast(page, [
      { selector: 'button[aria-controls="account_count-help"]', minRatio: 3.0 },
      { selector: '#account_count-help', minRatio: 4.5 },
    ])).toEqual([]);

    await page.evaluate(() => {
      document.querySelector('.sp-app')?.setAttribute('data-theme', 'dark');
    });
    expect(await measureContrast(page, [
      { selector: 'button[aria-controls="account_count-help"]', minRatio: 3.0 },
      { selector: '#account_count-help', minRatio: 4.5 },
    ])).toEqual([]);
    await capture(page, 'after-dark-accounts-open');
    await resultsTrigger.click();
    await page.evaluate(() => {
      document.querySelector('.sp-app')?.removeAttribute('data-theme');
    });

    // 9. Long localized string & narrow mobile viewports (375px, 320px) & 200%/400% zoom
    await resultsPopover.evaluate((el) => {
      const p = el.querySelector('p');
      if (p) {
        p.dataset.original = p.textContent ?? '';
        p.textContent = 'Superlongtranslationtokenwithoutbreaks_'.repeat(4)
          + ' Anzahl der Ergebnisse pro Seite bei einer Suchanfrage in der Kontenansicht.';
      }
    });

    for (const width of [375, 320]) {
      await page.setViewportSize({ width, height: 800 });
      await resultsTrigger.click();
      await expect(resultsPopover).toBeVisible();
      const box = await boxOf(resultsPopover);
      expect(box.left, `mobile ${width} left`).toBeGreaterThanOrEqual(0);
      expect(box.right, `mobile ${width} right`).toBeLessThanOrEqual(width);
      expect(box.top, `mobile ${width} top`).toBeGreaterThanOrEqual(0);
      expect(box.bottom, `mobile ${width} bottom`).toBeLessThanOrEqual(800);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
      if (width === 320) {
        await capture(page, 'after-mobile-320');
      }
      await resultsTrigger.click();
    }

    await page.setViewportSize({ width: 1280, height: 800 });
    for (const zoom of ['2', '4']) {
      await page.evaluate((z) => { document.body.style.zoom = z; }, zoom);
      await resultsTrigger.click();
      await expect(resultsPopover).toBeVisible();
      const zoomBox = await boxOf(resultsPopover);
      expect(zoomBox.left, `zoom ${zoom} left`).toBeGreaterThanOrEqual(0);
      expect(zoomBox.right, `zoom ${zoom} right`).toBeLessThanOrEqual(1280);
      expect(zoomBox.top, `zoom ${zoom} top`).toBeGreaterThanOrEqual(0);
      expect(zoomBox.bottom, `zoom ${zoom} bottom`).toBeLessThanOrEqual(800);
      expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
      if (zoom === '2') {
        await capture(page, 'after-zoom-200');
      }
      await resultsTrigger.click();
    }
    await page.evaluate(() => { document.body.style.zoom = ''; });
    await resultsPopover.evaluate((el) => {
      const p = el.querySelector('p');
      if (p && p.dataset.original !== undefined) {
        p.textContent = p.dataset.original;
      }
    });

    await expect(page.locator('html')).toHaveAttribute('data-help-test-submissions', '0');
    expect(unexpectedRequests).toEqual([]);
  } finally {
    page.off('request', trackConfigMutation);
    await page.evaluate(() => {
      document.body.style.zoom = '';
      document.querySelector('.sp-app')?.removeAttribute('data-theme');
    }).catch(() => {});
    tracker.dispose();
  }
});
