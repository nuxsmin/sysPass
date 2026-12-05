// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { expect, test } from '../src/session';
import { ActionTracker } from '../src/readiness';
import { openSeededShell } from '../src/tier-b';

test('the admin menu does not expose plugin management', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await openSeededShell(page, tracker, session);
    await expect(page.locator('#btn-1101')).toHaveCount(0);
  } finally {
    tracker.dispose();
  }
});
