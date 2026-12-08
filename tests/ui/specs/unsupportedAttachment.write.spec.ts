// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { readFileSync } from 'node:fs';

import { FIXTURE } from '../src/fixture';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

test('unsupported account attachment shows only the Spanish validation message', async ({ sessionPage: { page, context, session } }) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const accountId = FIXTURE.ids.accounts.parent;
  const filename = 'unsupported-attachment.png';
  const message = 'Tipo de archivo no soportado';

  try {
    await openSeededShell(page, tracker, session);
    await page.locator('#users-menu-lower-right').click();
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.userSettingsManager);
    const language = page.locator('#sel-userlang');
    await language.evaluate(element => {
      const field = element as HTMLSelectElement & { selectize: { setValue(value: string): void } };
      field.selectize.setValue('es_ES');
    });
    await expect(language).toHaveValue('es_ES');
    const [saved] = await Promise.all([
      page.waitForResponse(response => response.request().method() === 'POST'
        && parseActionRoute(response.url()) === 'userSettingsGeneral/save'),
      page.waitForEvent('framenavigated', frame => frame === page.mainFrame()),
      page.locator('button[form="frmPreferences"]').click(),
    ]);
    expect(await saved.json()).toMatchObject({ status: 'OK' });

    await page.goto(`/index.php?r=account/edit/${accountId}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('html')).toHaveAttribute('lang', 'es');
    await page.locator('a[href="#file-panel"]').click();
    const drop = page.locator('#drop-account-files');
    await expect(drop).toHaveAttribute('data-action-route', 'accountFile/upload');
    await expect(page.locator('#list-account-files #files-wrap')).toBeVisible();
    const [response] = await Promise.all([
      page.waitForResponse(response => response.request().method() === 'POST'
        && new URL(response.url()).searchParams.get('r') === `accountFile/upload/${accountId}`),
      drop.evaluate((target, { filename, bytes }) => {
        // An unknown browser MIME leaves classification to the server.
        const dataTransfer = new DataTransfer();
        dataTransfer.items.add(new File([new Uint8Array(bytes)], filename));
        target.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer }));
      }, {
        filename,
        bytes: [...readFileSync(new URL('../../res/imgs/add.png', import.meta.url))],
      }),
    ]);

    const toast = page.locator('.toast-error .toast-message');
    await expect(toast).toBeVisible();
    await expect(toast).toHaveText(message);
    expect(response.status()).toBe(200);
    expect(await response.json()).toMatchObject({ status: 'ERROR', description: message });
    await expect(page.locator('#list-account-files')).not.toContainText(filename);
  } finally {
    tracker.dispose();
  }
});
