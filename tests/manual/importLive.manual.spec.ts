// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { watch } from 'node:fs';
import { mkdir, readdir } from 'node:fs/promises';
import path from 'node:path';
import type { Page, Request } from '@playwright/test';
import { getVerifiedBaseUrl } from '../ui/src/env';
import { FIXTURE } from '../ui/src/fixture';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { runTierBIndex, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

const importRoute = 'configImport/import';
const prefix = 'Disposable Import';
const notes = 'Synthetic verification metadata';
const password = 'DisposableFixtureValue';
function csv(name: string, rows: string[]) {
  return { name, mimeType: 'text/csv', buffer: Buffer.from(rows.join('\n') + '\n') };
}
function csvRow(name: string, delimiter = ';', client = 'Disposable Import Client') {
  return [name, client, 'Disposable Import Category', 'https://fixture.invalid', 'synthetic-import', password, notes].join(delimiter);
}
function xml(name: string, title: string) {
  const values = {Title: title, UserName: 'synthetic-import', Password: password, URL: 'https://fixture.invalid', Notes: notes};
  const fields = Object.entries(values).map(([key, value]) => `<String><Key>${key}</Key><Value>${value}</Value></String>`).join('');
  return {
    name, mimeType: 'application/xml',
    buffer: Buffer.from(`<?xml version="1.0"?><KeePassFile><Meta><Generator>KeePass</Generator></Meta><Root><Group><Name>Disposable XML Category</Name><Entry>${fields}</Entry></Group></Root></KeePassFile>`),
  };
}
async function findAccount(page: Page, name: string) {
  const response = await page.request.get(`/index.php?r=account/search&search=${encodeURIComponent(name)}`);
  if (response.status() !== 200) throw new Error('Authenticated account search failed');
  const body = await response.json();
  if (body.status !== 'OK' || typeof body.data?.html !== 'string') throw new Error('Account search did not return rendered results');
  return page.evaluate(({ html, name }) => {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    return Array.from(doc.querySelectorAll('.field-account [data-item-id], .field-account > .field-text'))
      .filter(node => node.textContent?.trim() === name)
      .map(node => node.getAttribute('data-item-id'));
  }, { html: body.data.html, name });
}

test('live CSV, XML and mixed import preserve assignment and clean upload files', async ({ sessionPage }) => {
  test.setTimeout(90_000);
  getVerifiedBaseUrl();
  const { page, context, session } = sessionPage;
  await page.setViewportSize({ width: 1440, height: 1250 });
  const capture = process.env.SP_UI_IMPORT_SCREENSHOTS;
  if (capture) await mkdir(capture, { recursive: true });
  const snap = async (name: string) => {
    if (capture) await page.screenshot({ path: path.join(capture, name + '.png'), animations: 'disabled', fullPage: true });
  };
  const runRoot = process.env.SP_UI_RUN_ROOT!;
  const uploadTemp = path.join(runRoot, 'temp');
  const applicationTemp = path.join(runRoot, 'app-temp');
  const baseline = await readdir(uploadTemp);
  const appBaseline = await readdir(applicationTemp);
  const observed = new Set<string>();
  const watcher = watch(uploadTemp, (_event, fileName) => {
    if (fileName && fileName.startsWith('php')) observed.add(fileName);
  });
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const writes: Request[] = [];
  page.on('request', request => {
    if (request.method() === 'POST' && parseActionRoute(request.url()) === importRoute) writes.push(request);
  });
  const targetUser = String(FIXTURE.ids.users.demo);
  const targetGroup = String(FIXTURE.ids.groups.restricted);
  try {
    await runTierBIndex(page, tracker, session, TIER_B_INDEX_CASES.configManager);
    await page.getByRole('tab', {name:'Import Accounts', exact: true}).click();
    const panel = page.getByRole('tabpanel', {name:'Import Accounts', exact: true});
    const start = panel.getByRole('button', {name:'Import accounts', exact: true});
    const upload = panel.locator('#inFile');
    const results = panel.locator('#import-results');
    await expect(start).toBeDisabled();
    await snap('01-live-initial');
    for (const [label, selector, initial, target] of [
      ['Default user', '#import_defaultuser', String(FIXTURE.ids.users.admin), targetUser],
      // The installer assigns the seeded administrator to group 1.
      ['Default group', '#import_defaultgroup', '1', targetGroup],
    ]) {
      const field = panel.getByRole('combobox', { name: label });
      const native = panel.locator(selector);
      await expect(native).toHaveValue(initial);
      const initialLabel = (await native.locator('option:checked').textContent())!.trim();
      await expect(field).toHaveAttribute('aria-expanded', 'false');
      await expect(field).toHaveAccessibleDescription(new RegExp(initialLabel));
      await field.press('ArrowDown');
      await expect(field).toHaveAttribute('aria-expanded', 'true');
      const activeId = await field.getAttribute('aria-activedescendant');
      expect(activeId).toBeTruthy();
      await expect(panel.locator(`[id="${activeId}"]`)).toHaveAttribute('role', 'option');
      await field.press('Escape');
      await expect(field).toHaveAttribute('aria-expanded', 'false');
      await expect(field).toHaveAccessibleDescription(new RegExp(initialLabel));
      await expect(native).toHaveValue(initial);

      await field.press('ArrowDown');
      const list = panel.getByRole('listbox', { name: label });
      const optionCount = await list.getByRole('option').count();
      const targetOption = list.locator(`[role="option"][data-value="${target}"]`);
      const targetLabel = (await targetOption.textContent())!.trim();
      // Reach the first option regardless of the initial highlighted choice.
      for (let index = 0; index < optionCount; index++) await field.press('ArrowUp');
      for (let index = 0; index < optionCount; index++) {
        if (await targetOption.getAttribute('aria-selected') === 'true') break;
        await field.press('ArrowDown');
      }
      await expect(targetOption).toHaveAttribute('aria-selected', 'true');
      await field.press('Enter');
      await expect(native).toHaveValue(target);
      await expect(field).toHaveAttribute('aria-expanded', 'false');
      await expect(field).toHaveAccessibleDescription(new RegExp(targetLabel));
    }
    async function execute(files: Parameters<typeof upload.setInputFiles>[0], count: number, labels: string[], captureName: string) {
      const before = writes.length;
      await upload.setInputFiles(files);
      await expect(panel.locator('#import-selection li')).toHaveCount(count);
      await expect(panel.getByRole('button', {name:'Replace files'})).toBeVisible();
      expect(writes.length).toBe(before);
      if (count > 1) await snap('04-live-mixed-selected');

      const responses: string[] = [];
      const record = async (response: import('@playwright/test').Response) => {
        if (response.request().method() === 'POST' && parseActionRoute(response.url()) === importRoute) {
          const body = await response.json().catch(() => null);
          responses.push(body && ['OK', 'WARNING', 'ERROR'].includes(body.status)
            ? String(body.status) : `HTTP ${response.status()} non-JSON`);
        }
      };
      page.on('response', record);
      try {
        await start.click();
        await expect(results.locator('li')).toHaveCount(count);
        for (const label of labels) await expect(results).toContainText(label);
        await expect(start).toBeDisabled();
        await expect(panel.getByRole('button', {name:'Browse files'})).toBeEnabled();
        await expect.poll(() => responses.length).toBe(count);
        expect(writes.length - before).toBe(count);
        await expect.poll(async () => (await readdir(uploadTemp)).sort()).toEqual([...baseline].sort());
        expect((await readdir(applicationTemp)).sort()).toEqual([...appBaseline].sort());
        await snap(captureName);
        console.log(captureName + ': ' + responses.sort().join(', '));
        return responses.sort();
      } finally {
        page.off('response', record);
      }
    }

    const delimiter = panel.getByLabel('CSV delimiter', {exact: true});
    await delimiter.fill('|');
    expect(await execute(
      [csv('valid.csv', [csvRow(prefix + ' CSV', '|')])], 1, ['Import finished'], '02-live-csv-success',
    )).toEqual(['OK']);
    expect(await execute(
      [xml('valid.xml', prefix + ' XML')], 1, ['Import finished'], '03-live-xml-success',
    )).toEqual(['OK']);

    await delimiter.fill(';');
    const malformedXml = {name:'malformed.xml', mimeType:'application/xml', buffer:Buffer.from('<?xml version="1.0"?><KeePassFile><broken></KeePassFile>')};
    expect(await execute([
      csv('partial.csv', [csvRow(prefix + ' Partial Good'), csvRow(prefix + ' Partial Rejected', ';', '')]),
      xml('mixed.xml', prefix + ' Mixed XML'),
      malformedXml,
    ], 3, ['Import finished', 'Please check out the event log', 'malformed.xml', 'Internal error'],
    '05-live-mixed-partial')).toEqual(['ERROR', 'OK', 'OK']);
    await expect(results.locator('.sp-status-badge--error')).toHaveCount(1);
    await expect(results).toBeFocused();
    await expect(results).not.toContainText('The import result could not be confirmed');
    expect(await execute([
      csv('invalid.csv', [csvRow(prefix + ' Rolled Back'), 'malformed;row']),
    ], 1, ['invalid.csv', 'Wrong number of fields'], '06-live-malformed-csv')).toEqual(['ERROR']);
    await expect(results.locator('.sp-status-badge--error')).toHaveCount(1);
    await expect(results).toBeFocused();
    await expect(results).not.toContainText('The import result could not be confirmed');

    await upload.setInputFiles([{name:'unsupported.pdf', mimeType:'application/pdf', buffer:Buffer.from('synthetic')}]);
    await expect(results).toContainText('MIME type not allowed');
    await expect(start).toBeDisabled();
    expect(writes.length).toBe(6);
    await snap('07-live-validation');

    const expectedNames = ['CSV', 'XML', 'Partial Good', 'Mixed XML'].map(suffix => prefix + ' ' + suffix);
    const rejectedNames = ['Partial Rejected', 'Rolled Back'].map(suffix => prefix + ' ' + suffix);
    for (const name of rejectedNames) expect(await findAccount(page, name)).toHaveLength(0);
    for (const name of expectedNames) {
      const matches = await findAccount(page, name);
      expect(matches, name).toHaveLength(1);
    }
    expect(observed.size, 'Transient PHP uploads observed in runner-owned upload directory').toBeGreaterThanOrEqual(6);
    console.log(`Verified ${expectedNames.length} persisted accounts, ${rejectedNames.length} absent accounts and ${observed.size} transient PHP upload files; both temp directories returned to baseline.`);
  } finally {
    watcher.close();
    tracker.dispose();
  }
});
