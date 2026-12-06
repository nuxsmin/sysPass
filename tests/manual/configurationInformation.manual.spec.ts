// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { mkdir, readFile, rename, rmdir, stat, writeFile } from 'node:fs/promises';
import path from 'node:path';
import { isDeepStrictEqual } from 'node:util';
import type { Locator, Page } from '@playwright/test';

import { getVerifiedBaseUrl } from '../ui/src/env';
import { ActionTracker } from '../ui/src/readiness';
import { test, expect, type SessionPage } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

const logEntry = '[2026-12-04 10:15:00] Synthetic Information validation log';

function logPath(): string {
  getVerifiedBaseUrl();
  return path.join(process.env.SP_UI_RUN_ROOT!, 'config', 'syspass.log');
}

async function openInformation(page: Page): Promise<Locator> {
  await page.getByRole('tab', { name: 'Information', exact: true }).click();
  const panel = page.getByRole('tabpanel', { name: 'Information', exact: true });
  await expect(panel.getByRole('heading', { name: 'Application Information' })).toBeVisible();
  return panel;
}

async function enterConfiguration({ page, context, session }: SessionPage): Promise<Locator> {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
  } finally {
    tracker.dispose();
  }
  return openInformation(page);
}

test('authenticated Information navigation, log download, and accessibility tree', async ({
  sessionPage,
}) => {
  const { page, context } = sessionPage;
  const panel = await enterConfiguration(sessionPage);
  await page.getByRole('tab', { name: 'Information', exact: true }).press('ArrowLeft');
  await expect(page.getByRole('tabpanel', { name: 'Import Accounts', exact: true })).toBeVisible();
  await expect(panel).toBeHidden();
  await page.getByRole('tab', { name: 'Import Accounts', exact: true }).press('ArrowRight');
  await expect(panel).toBeVisible();
  await expect(page.getByRole('tab', { name: 'Information', exact: true })).toBeFocused();

  const cdp = await context.newCDPSession(page);
  const { root } = await cdp.send('DOM.getDocument');
  async function accessibilityNode(selector: string) {
    const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector });
    if (!nodeId) throw new Error('Missing accessibility check target');
    const { nodes: [node] } = await cdp.send('Accessibility.getPartialAXTree', {
      nodeId, fetchRelatives: false,
    });
    return node;
  }
  const heading = await accessibilityNode('#config-info-title');
  expect(heading.role?.value).toBe('heading');
  expect(heading.name?.value).toBe('Application Information');
  const selectedTab = await accessibilityNode('[role="tab"][aria-selected="true"]');
  expect(selectedTab.role?.value).toBe('tab');
  expect(selectedTab.name?.value).toMatch(/^information$/i);
  expect(selectedTab.properties?.find(({ name }) => name === 'selected')?.value.value).toBe(true);
  for (const [selector, name] of [
    ['#info-db-statistics summary', 'Database runtime statistics'],
    ['#info-extensions summary', 'PHP extensions'],
    ['.sp-config-info .sp-cfg-help__trigger', 'Help – Language'],
  ]) {
    const control = panel.locator(selector).first();
    const state = async () => {
      const node = await accessibilityNode(selector);
      expect(node.ignored).toBe(false);
      expect(node.name?.value).toBe(name);
      expect(node.properties?.find(({ name }) => name === 'focusable')?.value.value).toBe(true);
      return node.properties?.find(({ name }) => name === 'expanded')?.value.value;
    };
    expect(await state()).toBe(false);
    await control.focus();
    await control.press('Enter');
    expect(await state()).toBe(true);
    await expect(control).toBeFocused();
    await control.press('Space');
    expect(await state()).toBe(false);
  }
  await cdp.detach();

  await writeFile(logPath(), logEntry + '\n', { flag: 'a' });
  const link = panel.getByRole('link', { name: 'Download log', exact: true });
  const incoming = page.waitForEvent('download');
  await link.focus();
  await link.press('Enter');
  const download = await incoming;
  expect(download.suggestedFilename()).toBe('syspass.log');
  expect(await download.failure()).toBeNull();
  expect((await readFile((await download.path())!, 'utf8')).includes(logEntry)).toBe(true);
  await expect(panel).toBeVisible();

  await page.getByRole('tab', { name: 'General', exact: true }).click();
  await expect(page.getByRole('tabpanel', { name: 'General', exact: true })).toBeVisible();
  await openInformation(page);
  await panel.getByRole('button', { name: 'Back', exact: true }).press('Enter');
  await expect(panel).toBeHidden();
  await expect(page.locator('#frmSearch')).toBeVisible();
});

test('missing backing data and failed downloads preserve the authenticated screen', async ({
  sessionPage,
}) => {
  test.skip(process.env.SP_UI_INFORMATION_BACKUP === '1', 'Requires an absent fixture backup');
  const { page, context } = sessionPage;
  const panel = await enterConfiguration(sessionPage);
  const log = panel.getByRole('link', { name: 'Download log', exact: true });
  const backup = panel.getByRole('link', { name: 'Download JSON', exact: true });
  const logUrl = new URL((await log.getAttribute('href'))!, page.url());
  const backupUrl = new URL((await backup.getAttribute('href'))!, page.url());

  const checkFailurePage = async (link: Locator, url: URL, scenario: string) => {
    const response = context.waitForEvent('response', { predicate: result => result.url() === url.href });
    const errorPage = context.waitForEvent('page', { timeout: 5000 });
    await link.press('Enter');
    const [failure, popup] = await Promise.all([response, errorPage]);
    expect(failure.status()).toBe(500);
    expect(failure.headers()['content-disposition']).toBeUndefined();
    await popup.waitForLoadState('domcontentloaded');
    const feedback = await popup.locator('body').innerText();
    const browserError = await popup.evaluate(() => document.URL.startsWith('chrome-error:'));
    const outcome = browserError ? 'browser error page' : feedback.trim() ? 'response text' : 'empty response page';
    console.log(scenario, outcome);
    expect(browserError || feedback.trim() === '', 'failure stays in the download window').toBe(true);
    await popup.close();
    await expect(panel).toBeVisible();
  };
  await checkFailurePage(backup, backupUrl, 'Missing backup feedback');

  const file = logPath();
  const preserved = file + '.information-validation';
  await rename(file, preserved);
  try {
    const missingLog = await context.request.get(logUrl.href);
    const recreated = await stat(file).catch(() => undefined);
    console.log('Missing log HTTP status, attachment and recreated:', missingLog.status(),
      Boolean(missingLog.headers()['content-disposition']), recreated?.isFile() === true);
    expect(missingLog.status()).toBe(200);
    expect(missingLog.headers()['content-disposition']).toContain('syspass.log');
    expect(recreated?.isFile()).toBe(true);
    await rename(file, file + '.information-recreated');
    await mkdir(file);
    try {
      await checkFailurePage(log, logUrl, 'Invalid log path feedback');
    } finally {
      await rmdir(file);
    }
  } finally {
    await rename(preserved, file);
  }

  const failed = context.waitForEvent('requestfailed', { predicate: request => request.url() === logUrl.href });
  await context.route(logUrl.href, route => route.abort('failed'), { times: 1 });
  await log.press('Enter');
  expect((await failed).failure()).toBeTruthy();
  await expect(panel).toBeVisible();
  await page.getByRole('tab', { name: 'General', exact: true }).click();
  await expect(page.getByRole('tabpanel', { name: 'General', exact: true })).toBeVisible();
});

test('seeded JSON backup downloads exactly and preserves authenticated navigation', async ({ sessionPage }) => {
  test.skip(process.env.SP_UI_INFORMATION_BACKUP !== '1', 'Requires the synthetic backup fixture');
  const { page, context } = sessionPage;
  const panel = await enterConfiguration(sessionPage);
  const link = panel.getByRole('link', { name: 'Download JSON', exact: true });
  const url = new URL((await link.getAttribute('href'))!, page.url());
  const incoming = page.waitForEvent('download');
  await link.press('Enter');
  const download = await incoming;
  expect(download.suggestedFilename()).toBe('config.json');
  expect(await download.failure()).toBeNull();
  const expected = JSON.parse(await readFile(new URL('../ui/fixtures/information-backup.json', import.meta.url), 'utf8'));
  const contents = await readFile((await download.path())!, 'utf8');
  let matchesFixture = false;
  try {
    matchesFixture = isDeepStrictEqual(JSON.parse(contents), expected);
  } catch {
    // Keep unexpected response contents out of test and reporter output.
  }
  expect(matchesFixture, 'Downloaded JSON matches the synthetic backup fixture').toBe(true);

  const information = page.getByRole('tab', { name: 'Information', exact: true });
  await expect(panel).toBeVisible();
  await information.press('ArrowLeft');
  const imports = page.getByRole('tab', { name: 'Import Accounts', exact: true });
  await expect(page.getByRole('tabpanel', { name: 'Import Accounts', exact: true })).toBeVisible();
  await expect(panel).toBeHidden();
  await imports.press('ArrowRight');
  await expect(panel).toBeVisible();
  await panel.getByRole('button', { name: 'Back', exact: true }).press('Enter');
  await expect(panel).toBeHidden();
  await expect(page.locator('#frmSearch')).toBeVisible();

  const attachment = await context.request.get(url.href);
  expect(attachment.status()).toBe(200);
  expect(attachment.headers()['content-type']).toMatch(/^application\/json\b/);
  expect(attachment.headers()['content-disposition']).toBe('attachment; filename="config.json"');
});

test('capture the authenticated Information view and verify responsive layout', async ({ sessionPage }) => {
  const output = process.env.SP_UI_INFORMATION_SCREENSHOTS;
  test.skip(!output || process.env.CI === 'true' || process.env.SP_UI_INFORMATION_BACKUP !== '1',
    'Requires local screenshot opt-in and synthetic backup fixture');
  getVerifiedBaseUrl();
  await mkdir(output!, { recursive: true });

  const { page } = sessionPage;
  const panel = await enterConfiguration(sessionPage);
  const info = panel.locator('.sp-config-info');
  const db = info.locator('#info-db-statistics summary');
  const extensions = info.locator('#info-extensions summary');
  const opcache = info.locator('#info-opcache summary');
  await expect(opcache).toBeVisible();
  await expect(info.getByRole('heading', { name: 'Enabled plugins' })).toHaveCount(0);
  for (const name of ['Download JSON', 'Download log']) {
    const icon = info.getByRole('link', { name, exact: true }).locator('.material-icons');
    await expect(icon).toBeVisible();
    await expect(icon).toHaveText('file_download');
  }

  const capture = async (name: string, width: number) => {
    await page.setViewportSize({ width, height: 900 });
    const height = await info.evaluate(node => Math.ceil(node.getBoundingClientRect().height) + 360);
    await page.setViewportSize({ width, height });
    await page.getByRole('tab', { name: 'Information', exact: true }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(output!, name + '.png'), animations: 'disabled' });
  };
  await capture('01-desktop-light', 1440);
  await db.click();
  await capture('02-database-expanded', 1440);
  await db.click();
  await extensions.click();
  await opcache.click();
  await capture('03-php-and-opcache-expanded', 1440);
  await extensions.click();
  await opcache.click();

  const actions = page.locator('#wrap');
  await page.setViewportSize({ width: 1440, height: 630 });
  await info.getByRole('heading', { name: 'Diagnostics' }).scrollIntoViewIfNeeded();
  await actions.screenshot({ path: path.join(output!, '04-download-actions.png') });

  // The shipped shell selects light mode. Apply the reference dark palette to
  // the real shell for the preview and remove it before the other checks.
  const tokens = JSON.parse(await readFile(new URL(
    '../../app/modules/web/themes/material-blue/tokens/tokens.json', import.meta.url,
  ), 'utf8'));
  const darkTokens = Object.entries(tokens.themes.dark)
    .map(([key, value]) => `--sp-${key.replaceAll('_', '-')}: ${value};`).join(' ');
  const preview = await page.addStyleTag({ content:
    `body.sp-app[data-theme] { ${darkTokens} }
     .sp-header-primary { --sp-accent: ${tokens.brand.core}; --sp-on-accent: ${tokens.brand.white}; }`,
  });
  await expect(page.locator('body.sp-app')).toHaveCSS('background-color', 'rgb(19, 27, 43)');
  await expect(info).toHaveCSS('color', 'rgb(245, 247, 252)');
  await capture('05-desktop-dark-palette-preview', 1440);
  await preview.evaluate(element => element.remove());
  await capture('06-narrow-mobile', 320);

  await page.setViewportSize({ width: 1440, height: 900 });
  const languageHelp = info.locator('.sp-cfg-help__trigger').first();
  await opcache.focus();
  await page.keyboard.press('Tab');
  await expect(languageHelp).toBeFocused();
  await page.keyboard.press('Enter');
  await expect(languageHelp).toHaveCSS('outline-style', 'solid');
  await expect(info.getByText('Tells whether the language is available or not.')).toBeVisible();
  await capture('07-keyboard-focus-and-help', 1440);

  for (const control of [db, extensions, opcache]) {
    await control.click();
  }
  for (const width of [1920, 1440, 1024, 768, 375, 320]) {
    await page.setViewportSize({ width, height: 580 });
    expect(await info.evaluate(node => node.scrollWidth <= node.clientWidth + 1),
      `Information content fits at ${width}px`).toBe(true);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1),
      `Page fits at ${width}px`).toBe(true);
  }
});
