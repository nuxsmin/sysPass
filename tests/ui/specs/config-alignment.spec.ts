// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import path from 'node:path';

import type { Page } from '@playwright/test';
import { test, expect } from '../src/session';
import { FIXTURE } from '../src/fixture';
import { accountEditContract, accountViewContract } from '../src/contracts';
import { ActionTracker } from '../src/readiness';
import { openSeededShell, navigateTierBIndex, TIER_B_INDEX_CASES } from '../src/tier-b';

interface ContrastReport {
  selector: string;
  fg: string;
  bg: string;
  ratio: number;
  minRatio: number;
}

async function measureContrast(
  page: Page,
  checks: Array<{ selector: string; minRatio: number }>,
): Promise<ContrastReport[]> {
  return page.evaluate((items) => {
    const parseColor = (raw: string): [number, number, number, number] => {
      const m = raw.match(/rgba?\((\d+),\s*(\d+),\s*(\d+)(?:,\s*([\d.]+))?\)/i);
      if (!m) return [0, 0, 0, 0];
      return [Number(m[1]), Number(m[2]), Number(m[3]), m[4] === undefined ? 1 : Number(m[4])];
    };
    const composite = (fg: [number, number, number, number], bg: [number, number, number, number]): [number, number, number, number] => {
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

    const failures: ContrastReport[] = [];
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

async function captureViewport(page: Page, name: string): Promise<void> {
  const captureDir = process.env.SP_UI_REFINEMENT_CAPTURE_DIR;
  if (!captureDir) return;
  await page.screenshot({
    path: path.join(captureDir, `${process.env.SP_UI_REFINEMENT_CAPTURE_PREFIX ?? ''}${name}.png`),
    fullPage: false,
    animations: 'disabled',
    mask: [page.locator('input[type="password"]')],
  });
}

test('configuration design-system alignment matches account details across themes and viewports', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(180_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });

  try {
    await openSeededShell(page, tracker, session);
    await page.setViewportSize({ width: 1440, height: 900 });

    // 1. Capture and sample authoritative Account details editing reference
    const accountOptions = {
      mode: 'in-shell' as const,
      accountId: FIXTURE.ids.accounts.child,
      accountName: FIXTURE.names.childAccount,
      parentAccount: FIXTURE.names.parentAccount,
      childFile: FIXTURE.names.childFile,
    };
    const viewContract = accountViewContract(accountOptions);
    tracker.setContract(viewContract);
    let since = Date.now();
    await page
      .locator('#search-rows .account-label', { hasText: FIXTURE.names.childAccount })
      .locator('[data-onclick="account/view"]')
      .first()
      .click();
    await tracker.waitForReady(viewContract, since);

    const editContract = accountEditContract(accountOptions);
    tracker.setContract(editContract);
    since = Date.now();
    await page.locator('.item-actions [data-onclick="account/edit"]').first().click();
    await tracker.waitForReady(editContract, since);

    const refStyles = await page.evaluate(() => {
      const textInput = document.querySelector('#account-panel #name') as HTMLElement;
      const selectInput = document.querySelector('#account-panel #client_id + .selectize-control .selectize-input') as HTMLElement;
      const ts = getComputedStyle(textInput);
      const ss = getComputedStyle(selectInput);
      return {
        text: {
          borderTop: ts.borderTopWidth,
          borderRight: ts.borderRightWidth,
          borderLeft: ts.borderLeftWidth,
          borderBottom: ts.borderBottomWidth,
          radius: ts.borderRadius,
        },
        select: {
          borderTop: ss.borderTopWidth,
          borderRight: ss.borderRightWidth,
          borderLeft: ss.borderLeftWidth,
          borderBottom: ss.borderBottomWidth,
          radius: ss.borderRadius,
        },
      };
    });
    expect(refStyles.text).toEqual({
      borderTop: '0px',
      borderRight: '0px',
      borderLeft: '0px',
      borderBottom: '1px',
      radius: '0px',
    });
    expect(refStyles.select).toEqual({
      borderTop: '0px',
      borderRight: '0px',
      borderLeft: '0px',
      borderBottom: '1px',
      radius: '0px',
    });
    await captureViewport(page, 'ref-account-edit');

    // 2. Navigate to Configuration Management
    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
    const config = page.locator('.sp-config-tabs');
    const tabLinks = config.locator('.mdl-tabs__tab-bar a');

    // Verify zero bordered selector class across config
    await expect(config.locator('.sp-selectize-bordered')).toHaveCount(0);

    // 3. General tab: underlined controls, inline password actions, no decorative borders, combined Back
    await expect(config.locator('#frmConfig')).toBeVisible();
    const generalMetrics = await page.evaluate(() => {
      const input = document.querySelector('#frmConfig #session_timeout') as HTMLElement;
      const selectInput = document.querySelector('#frmConfig #sel-sitelang + .selectize-control .selectize-input') as HTMLElement;
      const dependents = document.querySelector('#frmConfig .sp-cfg-dependents') as HTMLElement;
      const sw = document.querySelector('#frmConfig .sp-cfg-switch') as HTMLElement;
      const grp = document.querySelector('#frmConfig .sp-cfg-group') as HTMLElement;
      const pwInput = document.querySelector('#frmConfig input[name="proxy_pass"]') as HTMLElement;
      const pwActions = document.querySelector('#frmConfig .sp-cfg-password .password-actions') as HTMLElement;
      const is = getComputedStyle(input);
      const ss = getComputedStyle(selectInput);
      const ds = getComputedStyle(dependents);
      const sws = getComputedStyle(sw);
      const gs = getComputedStyle(grp);
      const pwInRect = pwInput.getBoundingClientRect();
      const pwActRect = pwActions.getBoundingClientRect();
      return {
        input: {
          borderTop: is.borderTopWidth,
          borderRight: is.borderRightWidth,
          borderLeft: is.borderLeftWidth,
          borderBottom: is.borderBottomWidth,
          radius: is.borderRadius,
        },
        select: {
          borderTop: ss.borderTopWidth,
          borderRight: ss.borderRightWidth,
          borderLeft: ss.borderLeftWidth,
          borderBottom: ss.borderBottomWidth,
          radius: ss.borderRadius,
        },
        dependentsBorderStart: ds.borderInlineStartWidth,
        switchBorders: `${sws.borderTopWidth}/${sws.borderBottomWidth}`,
        groupTopBorder: gs.borderTopWidth,
        pwInlineDeltaY: Math.abs(pwActRect.top + pwActRect.height / 2 - (pwInRect.top + pwInRect.height / 2)),
        pwRightOfInput: pwActRect.left >= pwInRect.right - 2,
      };
    });
    expect(generalMetrics.input).toEqual(refStyles.text);
    expect(generalMetrics.select).toEqual(refStyles.select);
    expect(generalMetrics.dependentsBorderStart).toBe('0px');
    expect(generalMetrics.switchBorders).toBe('0px/0px');
    expect(generalMetrics.groupTopBorder).toBe('0px');
    expect(generalMetrics.pwInlineDeltaY).toBeLessThanOrEqual(8);
    expect(generalMetrics.pwRightOfInput).toBe(true);

    const generalHeadingRef = await page.evaluate(() => {
      const title = document.querySelector('#general-site-title') as HTMLElement;
      const icon = title.querySelector('.sp-cfg-icon') as HTMLElement;
      const ts = getComputedStyle(title);
      const is = getComputedStyle(icon);
      return {
        fontSize: ts.fontSize,
        fontWeight: ts.fontWeight,
        lineHeight: ts.lineHeight,
        color: ts.color,
        backgroundColor: ts.backgroundColor,
        borderBottomWidth: ts.borderBottomWidth,
        textTransform: ts.textTransform,
        left: Math.round(title.getBoundingClientRect().left),
        iconFontSize: is.fontSize,
        iconColor: is.color,
      };
    });

    // Coherent action region in General (Save + Back, no redundant save icon)
    const generalActions = config.locator('#frmConfig .sp-cfg-actions');
    await expect(generalActions.locator('button[form="frmConfig"]')).toBeVisible();
    await expect(generalActions.locator('button[form="frmConfig"] .material-icons')).toHaveCount(0);
    await expect(generalActions.locator('#btnBack-general')).toBeVisible();

    await captureViewport(page, 'cfg-general-light');

    // Scroll to bottom of General for focus + actions screenshot
    await config.locator('#frmConfig button[form="frmConfig"]').scrollIntoViewIfNeeded();
    await config.locator('#session_timeout').scrollIntoViewIfNeeded();
    await config.locator('#session_timeout').focus();
    await expect.poll(() => config.locator('#session_timeout').evaluate((element) => {
      const underline = getComputedStyle(element.parentElement!, '::after');
      return [getComputedStyle(element).outlineStyle, underline.height, underline.transform];
    })).toEqual(['none', '2px', 'matrix(1, 0, 0, 1, 0, 0)']);
    await captureViewport(page, 'cfg-general-focus');

    await config.locator('#frmConfig .sp-cfg-actions').scrollIntoViewIfNeeded();
    await captureViewport(page, 'cfg-general-actions');

    // Light theme WCAG contrast checks on General
    const generalLightContrast = await measureContrast(page, [
      { selector: '#general-site-title', minRatio: 4.5 },
      { selector: 'label[for="session_timeout"]', minRatio: 4.5 },
      { selector: '#session_timeout', minRatio: 4.5 },
      { selector: '#https_enabled-desc', minRatio: 4.5 },
      { selector: 'button[form="frmConfig"]', minRatio: 4.5 },
      { selector: '#btnBack-general', minRatio: 4.5 },
    ]);
    expect(generalLightContrast).toEqual([]);

    // 4. Accounts + Wiki tab
    await tabLinks.nth(1).click();
    await expect(config.locator('#frmAccounts')).toBeVisible();
    await expect(config.locator('#frmWiki')).toBeVisible();
    await expect(config.locator('#frmAccounts button[form="frmAccounts"] .material-icons')).toHaveCount(0);
    await expect(config.locator('#frmWiki button[form="frmWiki"] .material-icons')).toHaveCount(0);
    await captureViewport(page, 'cfg-accounts-wiki');

    // 5. LDAP tab (dependency container flush with group)
    await tabLinks.nth(2).click();
    await expect(config.locator('#frmLdap')).toBeVisible();
    const ldapFlush = await page.evaluate(() => {
      const deps = document.querySelector('#frmLdap .sp-cfg-dependents') as HTMLElement;
      const section = document.querySelector('#ldap-config') as HTMLElement;
      return Math.abs(deps.getBoundingClientRect().left - section.getBoundingClientRect().left);
    });
    expect(ldapFlush).toBeLessThanOrEqual(1);
    await captureViewport(page, 'cfg-ldap-light');

    // 6. Mail tab (combined Save, Send test email, Back)
    await tabLinks.nth(3).click();
    await expect(config.locator('#frmMail')).toBeVisible();
    const mailActions = config.locator('#frmMail .sp-cfg-actions');
    await expect(mailActions.locator('button[form="frmMail"]')).toBeVisible();
    await expect(mailActions.locator('[data-onclick="config/mailCheck"]')).toBeVisible();
    await expect(mailActions.locator('#btnBack-mail')).toBeVisible();
    await mailActions.scrollIntoViewIfNeeded();
    await captureViewport(page, 'cfg-mail-light');

    // 7. Encryption tab (single CLI command outside notice, no info notice banner, disabled Group Selectize)
    await tabLinks.nth(4).click();
    await expect(config.locator('#config-encryption')).toBeVisible();
    await expect(config.locator('#encryption-master .sp-cfg-notice')).toHaveCount(0);
    await expect(config.locator('#encryption-temporary .sp-cfg-notice--info')).toHaveCount(0);
    expect(await config.locator('#encryption-master').innerText()).toContain('sp:crypt:update-master-password');
    await expect(config.locator('#config-encryption .sp-status-badge')).toHaveCount(0);
    await expect(config.locator('#config-encryption .sp-cfg-status').first()).toBeVisible();

    const disabledGroup = await page.evaluate(() => {
      const sel = document.querySelector('#temporary_masterpass_group') as HTMLSelectElement;
      const custom = document.querySelector('#temporary_masterpass_group + .selectize-control .selectize-input') as HTMLElement;
      const cs = getComputedStyle(custom);
      return {
        nativeDisplay: getComputedStyle(sel).display,
        hasDisabledClass: custom.classList.contains('disabled'),
        borderBottomStyle: cs.borderBottomStyle,
        bg: cs.backgroundColor,
        cursor: cs.cursor,
      };
    });
    expect(disabledGroup.nativeDisplay).toBe('none');
    expect(disabledGroup.hasDisabledClass).toBe(true);
    expect(disabledGroup.borderBottomStyle).toBe('dashed');
    expect(disabledGroup.bg).not.toBe('rgb(255, 255, 255)');
    expect(disabledGroup.bg).not.toBe('rgba(0, 0, 0, 0)');
    expect(disabledGroup.cursor).toBe('not-allowed');
    await config.locator('#encryption-master').scrollIntoViewIfNeeded();
    await captureViewport(page, 'cfg-encryption-light');

    // 8. Backup tab (zero Available/Not created badges, aligned export password inputs)
    await tabLinks.nth(5).click();
    await expect(config.locator('#config-backup')).toBeVisible();
    await expect(config.locator('#config-backup .sp-status-badge')).toHaveCount(0);
    const exportPwAlignment = await page.evaluate(() => {
      const pw1 = document.querySelector('#config-backup input[name="exportPwd"]')?.closest('.sp-cfg-textfield')?.getBoundingClientRect();
      const pw2 = document.querySelector('#config-backup input[name="exportPwdR"]')?.closest('.sp-cfg-textfield')?.getBoundingClientRect();
      return {
        leftDelta: pw1 && pw2 ? Math.abs(pw1.left - pw2.left) : 999,
        widthDelta: pw1 && pw2 ? Math.abs(pw1.width - pw2.width) : 999,
      };
    });
    expect(exportPwAlignment.leftDelta).toBeLessThanOrEqual(1);
    expect(exportPwAlignment.widthDelta).toBeLessThanOrEqual(1);
    await config.locator('#backup-application').scrollIntoViewIfNeeded();
    await captureViewport(page, 'cfg-backup-light');

    // 9. Import tab (shared section heading, file_upload icon, adjacent Help disclosure, preserved section separators)
    await tabLinks.nth(6).click();
    await page.evaluate(() => window.scrollTo(0, 0));
    await expect(config.locator('.sp-config-import')).toBeVisible();
    await expect(config.locator('.sp-config-import .sp-selectize-bordered')).toHaveCount(0);
    await expect(config.locator('.sp-import-heading')).toHaveCount(0);
    await expect(config.locator('#help_import_button')).toHaveCount(0);
    await expect(config.locator('.help-box')).toHaveCount(0);

    const importMetrics = await page.evaluate(() => {
      const activeTab = document.querySelector('.sp-config-tabs .mdl-tabs__tab.is-active') as HTMLElement | null;
      const activeUnderline = activeTab ? getComputedStyle(activeTab, '::after') : null;
      const section = document.querySelector('#config-import-workflow') as HTMLElement;
      const header = section.querySelector('.sp-cfg-section__header') as HTMLElement;
      const title = document.querySelector('#config-import-title') as HTMLElement;
      const icon = title.querySelector('.sp-cfg-icon') as HTMLElement;
      const help = header.querySelector('.sp-help') as HTMLElement;
      const summary = help.querySelector('.sp-help__trigger') as HTMLButtonElement;
      const summaryIcon = summary.querySelector('.material-icons') as HTMLElement;
      const subSections = Array.from(section.querySelectorAll('.sp-import-section')) as HTMLElement[];

      const ss = getComputedStyle(section);
      const hs = getComputedStyle(header);
      const ts = getComputedStyle(title);
      const is = getComputedStyle(icon);
      const tr = title.getBoundingClientRect();
      const sr = summary.getBoundingClientRect();

      return {
        activeUnderlineHeight: activeUnderline?.height ?? '0px',
        tagName: title.tagName,
        heading: {
          fontSize: ts.fontSize,
          fontWeight: ts.fontWeight,
          lineHeight: ts.lineHeight,
          color: ts.color,
          backgroundColor: ts.backgroundColor,
          borderBottomWidth: ts.borderBottomWidth,
          textTransform: ts.textTransform,
          left: Math.round(tr.left),
          iconFontSize: is.fontSize,
          iconColor: is.color,
        },
        iconText: icon.textContent?.trim(),
        iconAriaHidden: icon.getAttribute('aria-hidden'),
        headerBorderBottom: hs.borderBottomWidth,
        sectionBorderBottom: ss.borderBottomWidth,
        helpOpenInitially: summary.getAttribute('aria-expanded') === 'true',
        summaryLabel: summary.getAttribute('aria-label'),
        summaryIconText: summaryIcon.textContent?.trim(),
        summaryIconAriaHidden: summaryIcon.getAttribute('aria-hidden'),
        helpAdjacentDeltaX: sr.left - tr.right,
        helpCenterDeltaY: Math.abs((sr.top + sr.height / 2) - (tr.top + tr.height / 2)),
        subSectionBorders: subSections.map((el) => ({
          width: getComputedStyle(el).borderBottomWidth,
          style: getComputedStyle(el).borderBottomStyle,
        })),
      };
    });

    expect(importMetrics.activeUnderlineHeight).not.toBe('0px');
    expect(importMetrics.tagName).toBe('H2');
    expect(importMetrics.heading).toEqual(generalHeadingRef);
    expect(importMetrics.iconText).toBe('file_upload');
    expect(importMetrics.iconAriaHidden).toBe('true');
    expect(importMetrics.headerBorderBottom).toBe('0px');
    expect(importMetrics.sectionBorderBottom).toBe('0px');
    expect(importMetrics.helpOpenInitially).toBe(false);
    expect(importMetrics.summaryLabel).toBe('Help – Import accounts');
    expect(importMetrics.summaryIconText).toBe('help_outline');
    expect(importMetrics.summaryIconAriaHidden).toBe('true');
    expect(importMetrics.helpAdjacentDeltaX).toBeGreaterThanOrEqual(4);
    expect(importMetrics.helpAdjacentDeltaX).toBeLessThanOrEqual(24);
    expect(importMetrics.helpCenterDeltaY).toBeLessThanOrEqual(4);
    expect(importMetrics.subSectionBorders).toEqual([
      { width: '1px', style: 'solid' },
      { width: '1px', style: 'solid' },
      { width: '1px', style: 'solid' },
    ]);

    const importLightContrast = await measureContrast(page, [
      { selector: '#config-import-title', minRatio: 4.5 },
      { selector: '#config-import-title .sp-cfg-icon', minRatio: 3.0 },
      { selector: '#config-import-workflow .sp-cfg-section__header .sp-help__trigger', minRatio: 3.0 },
    ]);
    expect(importLightContrast).toEqual([]);

    await page.evaluate(() => window.scrollTo(0, 0));
    await captureViewport(page, 'cfg-import-light');

    // Keyboard toggle for contextual Help popover
    const importHelpSummary = config.locator('#config-import-workflow .sp-cfg-section__header .sp-help__trigger');
    const importHelpBody = config.locator('#config-import-workflow-help-popover');
    await importHelpSummary.focus();
    await page.keyboard.press('Enter');
    await expect(importHelpBody).toBeVisible();
    await expect(importHelpBody).toContainText('"account_name";"client";"category";"url";"user";"password";"notes"');
    await captureViewport(page, 'cfg-import-help-open');
    await page.keyboard.press('Space');
    await expect(importHelpBody).toBeHidden();

    // 10. Information tab reference
    await tabLinks.nth(7).click();
    await expect(config.locator('.sp-config-info')).toBeVisible();
    await captureViewport(page, 'cfg-info-light');

    // 11. Dark theme check & contrast validation on General, Encryption & Import
    await page.evaluate(() => {
      document.querySelector('.sp-app')?.setAttribute('data-theme', 'dark');
    });
    await tabLinks.nth(0).click();
    await page.evaluate(() => window.scrollTo(0, 0));
    const generalDarkContrast = await measureContrast(page, [
      { selector: '#general-site-title', minRatio: 4.5 },
      { selector: 'label[for="session_timeout"]', minRatio: 4.5 },
      { selector: '#session_timeout', minRatio: 4.5 },
      { selector: '#https_enabled-desc', minRatio: 4.5 },
      { selector: 'button[form="frmConfig"]', minRatio: 4.5 },
      { selector: '#btnBack-general', minRatio: 4.5 },
    ]);
    expect(generalDarkContrast).toEqual([]);
    await captureViewport(page, 'cfg-general-dark');

    await tabLinks.nth(4).click();
    const encDarkContrast = await measureContrast(page, [
      { selector: '#encryption-master-title', minRatio: 4.5 },
      { selector: '#crypt-update-command code', minRatio: 4.5 },
      { selector: '#temporary_masterpass_email-note', minRatio: 4.5 },
      { selector: '#config-encryption .sp-cfg-status', minRatio: 4.5 },
      { selector: '#temporary_masterpass_group + .selectize-control .selectize-input.disabled', minRatio: 4.5 },
    ]);
    expect(encDarkContrast).toEqual([]);
    await captureViewport(page, 'cfg-encryption-dark');

    await tabLinks.nth(6).click();
    await page.evaluate(() => window.scrollTo(0, 0));
    await importHelpSummary.click();
    await expect(importHelpBody).toBeVisible();
    const importDarkContrast = await measureContrast(page, [
      { selector: '#config-import-title', minRatio: 4.5 },
      { selector: '#config-import-title .sp-cfg-icon', minRatio: 3.0 },
      { selector: '#config-import-workflow .sp-cfg-section__header .sp-help__trigger', minRatio: 3.0 },
      { selector: '#config-import-workflow-help-popover', minRatio: 4.5 },
      { selector: '#import-assignment-title', minRatio: 4.5 },
    ]);
    expect(importDarkContrast).toEqual([]);
    await captureViewport(page, 'cfg-import-dark');
    await importHelpSummary.click();
    await expect(importHelpBody).toBeHidden();

    await page.evaluate(() => {
      document.querySelector('.sp-app')?.removeAttribute('data-theme');
    });

    // 12. Responsive viewport & zoom sweep (1920, 1440, 1024, 768, 375, 320 + 200%/400% zoom)
    await tabLinks.nth(0).click();
    for (const width of [1920, 1440, 1024, 768, 375, 320]) {
      await page.setViewportSize({ width, height: 900 });
      expect(
        await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth),
        `overflow at ${width}px`,
      ).toBe(true);
      if (width === 375) {
        await captureViewport(page, 'cfg-mobile-375');
      }
    }

    await tabLinks.nth(6).click();
    for (const width of [375, 320]) {
      await page.setViewportSize({ width, height: 900 });
      const importMobile = await page.evaluate(() => {
        const title = document.querySelector('#config-import-title') as HTMLElement;
        const summary = document.querySelector('#config-import-workflow .sp-help__trigger') as HTMLElement;
        return {
          noOverflow: document.documentElement.scrollWidth <= document.documentElement.clientWidth,
          titleFits: title.getBoundingClientRect().right <= document.documentElement.clientWidth,
          summaryFits: summary.getBoundingClientRect().right <= document.documentElement.clientWidth,
        };
      });
      expect(importMobile, `import narrow layout at ${width}px`).toEqual({
        noOverflow: true,
        titleFits: true,
        summaryFits: true,
      });
    }

    await page.setViewportSize({ width: 1280, height: 800 });
    for (const zoom of ['2', '4']) {
      await page.evaluate((z) => {
        document.body.style.zoom = z;
      }, zoom);
      expect(
        await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth),
        `overflow at zoom ${zoom}x`,
      ).toBe(true);
    }
    await page.evaluate(() => {
      document.body.style.zoom = '';
    });
  } finally {
    tracker.dispose();
  }
});
