// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { expect, test } from '../src/session';

import {
  ADMIN_NAVIGATION_ENTRIES,
  adminNavigationContract,
} from '../src/admin-navigation';
import { accountCreateContract } from '../src/contracts';
import { FIXTURE } from '../src/fixture';
import { ActionTracker } from '../src/readiness';
import { openSeededShell } from '../src/tier-b';

for (const entry of ADMIN_NAVIGATION_ENTRIES) {
  test(`the ${entry.route} menu control dispatches exactly one successful action and renders its content`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const contract = adminNavigationContract(entry);

    try {
      await openSeededShell(page, tracker, session);

      const trigger = page.locator(entry.trigger).first();
      await expect(trigger).toHaveAttribute('data-route', entry.route);

      tracker.setContract(contract);
      const since = Date.now();

      await trigger.click();
      await tracker.waitForReady(contract, since);

      expect(
        tracker.actionCount(entry.route, since),
        `${entry.route} must be requested exactly once by its menu control`,
      ).toBe(1);

      const action = tracker.getAction(entry.route, since);
      expect(action?.status).toBe(200);
      expect(action?.method).toBe('GET');
    } finally {
      tracker.dispose();
    }
  });
}

for (const { location, selector } of [
  { location: 'header', selector: '#btn-4' },
  { location: 'drawer', selector: '#btn-drawer-4' },
  { location: 'search toolbar', selector: '#btn-search-create' },
]) {
  test(`the ${location} New Account control requests and renders the account form`, async ({
    sessionPage: { page, context, session },
  }) => {
    const tracker = new ActionTracker(page, context, { sessionEstablished: false });
    const contract = accountCreateContract({
      mode: 'in-shell',
      parentAccount: FIXTURE.names.parentAccount,
    });

    try {
      await openSeededShell(page, tracker, session);

      if (location === 'drawer') {
        await page.setViewportSize({ width: 800, height: 900 });
        await page.locator('.mdl-layout__drawer-button').click();
      }

      const trigger = page.locator(selector);
      await expect(trigger).toHaveAttribute('data-route', 'account/create');

      tracker.setContract(contract);
      const since = Date.now();

      await trigger.click();
      await tracker.waitForReady(contract, since);

      expect(tracker.actionCount('account/create', since)).toBe(1);
      const action = tracker.getAction('account/create', since);
      expect(action?.method).toBe('GET');
      expect(action?.status).toBe(200);
    } finally {
      tracker.dispose();
    }
  });
}
