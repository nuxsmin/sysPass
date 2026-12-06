// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import type { Page } from '@playwright/test';

import { expect, test } from '../src/session';

import { ActionTracker } from '../src/readiness';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

const indexCase = TIER_B_INDEX_CASES.notification;

test('notification/index loads its own notification grid in-shell', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });

  try {
    await openSeededShell(page, tracker, session);
    await verifyNotificationNavigation(page, tracker, indexCase.trigger);
  } finally {
    tracker.dispose();
  }
});

test('notification/index opens the notification grid from the drawer', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });

  try {
    await openSeededShell(page, tracker, session);
    await page.setViewportSize({ width: 800, height: 900 });
    await page.locator('.mdl-layout__drawer-button').click();
    await verifyNotificationNavigation(page, tracker, '.mdl-layout__drawer #notifications-drawer');
  } finally {
    tracker.dispose();
  }
});

async function verifyNotificationNavigation(page: Page, tracker: ActionTracker, trigger: string): Promise<void> {
  const shellUrl = page.url();
  const since = Date.now();

  await navigateTierBIndex(page, tracker, { ...indexCase, trigger });

  expect(tracker.actionCount(indexCase.route, since)).toBe(1);
  const action = tracker.getAction(indexCase.route, since);
  expect(action?.method).toBe('GET');
  expect(action?.status).toBe(200);
  const requestUrl = action && new URL(action.url);
  expect(requestUrl?.searchParams.getAll('r')).toEqual([indexCase.route]);
  expect(requestUrl?.searchParams.getAll('isAjax')).toEqual(['1']);
  await expect(page).toHaveURL(shellUrl);
}
