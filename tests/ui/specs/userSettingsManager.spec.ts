// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { test, expect } from '../src/session';

import { ActionTracker } from '../src/readiness';
import {
  navigateTierBIndex,
  openSeededShell,
  TIER_B_INDEX_CASES,
} from '../src/tier-b';

const indexCase = TIER_B_INDEX_CASES.userSettingsManager;

test('userSettingsManager/index loads its own preferences content in-shell', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });

  try {
    await openSeededShell(page, tracker, session);
    await page.locator('#users-menu-lower-right').click();
    await navigateTierBIndex(page, tracker, indexCase);
  } finally {
    tracker.dispose();
  }
});

test('direct tab links mount preferences and fall back for an unavailable tab', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context);
  try {
    await openSeededShell(page, tracker, session);
    const since = Date.now();
    const response = await page.goto('/index.php?r=userSettingsManager/index&tab=unavailable');
    expect(response?.status()).toBe(200);
    const root = page.locator('#content[data-page="user-settings"] > [data-sp-mounted="user-settings"]');
    await expect(root.locator('[role="tabpanel"]:not([hidden]) #frmPreferences')).toBeVisible();
    await expect(root.locator('select#sel-userlang.selectized')).toHaveCount(1);
    expect(tracker.actionCount('userSettingsManager/indexFragment', since)).toBe(0);
  } finally {
    tracker.dispose();
  }
});
