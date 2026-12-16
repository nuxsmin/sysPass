// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

test('Client dialogs keep Global guidance adjacent and preserve a rejected draft', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.itemManager);
    const grid = page.locator('#data-table-tblClients');
    const panel = grid.locator('xpath=ancestor::*[@role="tabpanel"][1]');
    const panelId = await panel.getAttribute('id');
    await page.locator(`[role="tab"][aria-controls="${panelId}"]`).click();
    const create = panel.getByRole('button', { name: 'New Client' });
    const edit = grid.locator('[data-action-route="client/edit"]').first();
    const dialog = page.locator('#box-popup');
    const global = dialog.getByRole('checkbox', { name: 'Global' });
    const help = dialog.locator('#client-visibility-description');

    for (const mode of ['light', 'dark'] as const) {
      await page.emulateMedia({ colorScheme: mode });
      await page.evaluate(value => (0, eval)('sysPassApp').theme.setAppearanceMode(value), mode);
      await expect(page.locator('.sp-app')).toHaveAttribute('data-theme', mode);

      for (const width of [1440, 390]) {
        await page.setViewportSize({ width, height: 900 });
        for (const launcher of [create, edit]) {
          await launcher.click();
          await expect(global).toHaveAccessibleName('Global');
          await expect(global).toHaveAccessibleDescription(/account permissions/i);
          await expect(global.locator('xpath=ancestor::td[1]').locator('#client-visibility-description')).toBeVisible();
          const bounds = await help.boundingBox();
          expect(bounds).not.toBeNull();
          expect(bounds!.x).toBeGreaterThanOrEqual(0);
          expect(bounds!.x + bounds!.width).toBeLessThanOrEqual(width);

          const wasChecked = await global.isChecked();
          await global.focus();
          await global.press('Space');
          await expect(global).toBeChecked({ checked: !wasChecked });
          await page.keyboard.press('Escape');
          await expect(dialog).toHaveCount(0);
        }
      }
    }

    const clientId = FIXTURE.ids.clients.primary;
    const editPrimary = grid.locator(`[data-action-route="client/edit"][data-item-id="${clientId}"]`);
    const name = dialog.locator('input[name="name"]');
    await editPrimary.click();
    await expect(name).toHaveValue(FIXTURE.names.client);
    await expect(global).not.toBeChecked();
    await name.fill(FIXTURE.names.secondClient);
    await global.press('Space');
    await expect(global).toBeChecked();

    const save = page.waitForResponse(response =>
      response.request().method() === 'POST'
      && new URL(response.url()).searchParams.get('r') === `client/saveEdit/${clientId}`,
    );
    await dialog.locator('button[form="frmClients"]').click();
    const response = await save;
    expect(response.status()).toBe(400);
    expect(await response.json()).toMatchObject({ status: 'ERROR', description: 'Duplicated client' });
    await expect(page.locator('#toast-container')).toContainText('Duplicated client');
    await expect(name).toHaveValue(FIXTURE.names.secondClient);
    await expect(global).toBeChecked();

    await page.keyboard.press('Escape');
    await expect(dialog).toHaveCount(0);
    await editPrimary.click();
    await expect(name).toHaveValue(FIXTURE.names.client);
    await expect(global).not.toBeChecked();
  } finally {
    tracker.dispose();
  }
});
