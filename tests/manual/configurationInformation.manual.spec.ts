// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { mkdir } from 'node:fs/promises';
import path from 'node:path';
import type { Locator, Page } from '@playwright/test';

import { getVerifiedBaseUrl } from '../ui/src/env';
import { ActionTracker } from '../ui/src/readiness';
import { test, expect, type SessionPage } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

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

test('authenticated Information navigation, language help, and accessibility tree', async ({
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
  const selector = '.sp-config-info .sp-help__trigger';
  const control = panel.locator(selector);
  const expanded = async () => {
    const node = await accessibilityNode(selector);
    expect(node.ignored).toBe(false);
    expect(node.name?.value).toBe('Help – Language');
    expect(node.properties?.find(({ name }) => name === 'focusable')?.value.value).toBe(true);
    return node.properties?.find(({ name }) => name === 'expanded')?.value.value;
  };
  expect(await expanded()).toBe(false);
  await control.focus();
  await control.press('Enter');
  expect(await expanded()).toBe(true);
  await expect(control).toBeFocused();
  await control.press('Space');
  expect(await expanded()).toBe(false);
  await cdp.detach();

  await expect(panel.locator('dt')).toHaveText(['sysPass version', 'Language']);
  await expect(panel.locator('a, details')).toHaveCount(0);
  await expect(panel).toBeVisible();

  await page.getByRole('tab', { name: 'General', exact: true }).click();
  await expect(page.getByRole('tabpanel', { name: 'General', exact: true })).toBeVisible();
  await openInformation(page);
  await panel.getByRole('button', { name: 'Back', exact: true }).press('Enter');
  await expect(panel).toBeHidden();
  await expect(page.locator('#frmSearch')).toBeVisible();
});

test('capture the authenticated Information view and verify responsive layout', async ({ sessionPage }) => {
  const output = process.env.SP_UI_INFORMATION_SCREENSHOTS;
  test.skip(!output || process.env.CI === 'true',
    'Requires local screenshot opt-in');
  getVerifiedBaseUrl();
  await mkdir(output!, { recursive: true });

  const { page } = sessionPage;
  const panel = await enterConfiguration(sessionPage);
  const info = panel.locator('.sp-config-info');
  await expect(info.locator('a, details')).toHaveCount(0);
  await expect(info.getByRole('heading', { name: 'Enabled plugins' })).toHaveCount(0);

  const capture = async (name: string, width: number) => {
    await page.setViewportSize({ width, height: 900 });
    const height = await info.evaluate(node => Math.ceil(node.getBoundingClientRect().height) + 360);
    await page.setViewportSize({ width, height });
    await page.getByRole('tab', { name: 'Information', exact: true }).scrollIntoViewIfNeeded();
    await page.screenshot({ path: path.join(output!, name + '.png'), animations: 'disabled' });
  };
  for (const mode of ['light', 'dark'] as const) {
    await page.evaluate(value => (0, eval)('sysPassApp').theme.setAppearanceMode(value), mode);
    await expect(page.locator('body.sp-app')).toHaveCSS('color-scheme', mode);
    await capture('desktop-' + mode, 1440);
    await capture('narrow-' + mode, 320);
  }

  for (const width of [1920, 1440, 1024, 768, 375, 320]) {
    await page.setViewportSize({ width, height: 580 });
    expect(await info.evaluate(node => node.scrollWidth <= node.clientWidth + 1),
      `Information content fits at ${width}px`).toBe(true);
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth + 1),
      `Page fits at ${width}px`).toBe(true);
  }
});
