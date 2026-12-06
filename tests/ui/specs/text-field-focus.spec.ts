// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { type Locator } from '@playwright/test';
import { accountViewContract } from '../src/contracts';
import { FIXTURE } from '../src/fixture';
import { ActionTracker } from '../src/readiness';
import { test, expect } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

async function checkFocus(field: Locator) {
  await field.focus();
  await expect(field).toBeFocused();
  await expect.poll(() => field.evaluate((input) => {
    const fieldStyle = getComputedStyle(input);
    const wrapper = input.parentElement!;
    const label = input.nextElementSibling;
    const usesLabel = label !== null && label.matches('.mdl-textfield__label');
    const underline = getComputedStyle(usesLabel ? label : wrapper, '::after');
    return {
      outline: fieldStyle.outlineStyle,
      shadow: fieldStyle.boxShadow,
      wrapperShadow: getComputedStyle(wrapper).boxShadow,
      color: underline.backgroundColor,
      thickness: underline.height,
      visible: underline.visibility === 'visible' && parseFloat(underline.width) > 10
        && (usesLabel || underline.transform === 'matrix(1, 0, 0, 1, 0, 0)'),
    };
  })).toEqual({
    outline: 'none',
    shadow: 'none',
    wrapperShadow: 'none',
    color: 'rgb(57, 73, 171)',
    thickness: '2px',
    visible: true,
  });
}

test('live text fields show the brand underline without an enclosing focus ring', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(60_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: session.authenticated });
  try {
    await openSeededShell(page, tracker, session);
    await page.setViewportSize({ width: 1440, height: 900 });
    await checkFocus(page.locator('#searchbox #search'));

    const contract = accountViewContract({
      mode: 'in-shell',
      accountId: FIXTURE.ids.accounts.child,
      accountName: FIXTURE.names.childAccount,
      parentAccount: FIXTURE.names.parentAccount,
      childFile: FIXTURE.names.childFile,
    });
    tracker.setContract(contract);
    const since = Date.now();
    await page.locator('#search-rows .account-label', { hasText: FIXTURE.names.childAccount })
      .locator('[data-onclick="account/view"]').first().click();
    await tracker.waitForReady(contract, since);
    await checkFocus(page.locator('#account-panel #name'));

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.accessManager);
    const usersSearch = page.locator('form[data-target="#data-table-tblUsers"] input[name="search"]');
    await checkFocus(usersSearch);

    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
    await checkFocus(page.locator('#frmConfig #session_timeout'));
  } finally {
    tracker.dispose();
  }
});
