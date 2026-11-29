// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { mkdirSync } from 'node:fs';
import path from 'node:path';
import { deflateSync } from 'node:zlib';
import type { Locator, Page } from '@playwright/test';

import { FIXTURE, RESTRICTED_CREDENTIALS } from '../ui/src/fixture';
import { loginThroughUi } from '../ui/src/login';
import { ActionTracker, parseActionRoute } from '../ui/src/readiness';
import { expect, test } from '../ui/src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../ui/src/tier-b';

function crc32(buf: Buffer): number {
  let crc = 0xffffffff;
  for (let i = 0; i < buf.length; i += 1) {
    crc ^= buf[i];
    for (let bit = 0; bit < 8; bit += 1) {
      crc = (crc >>> 1) ^ (crc & 1 ? 0xedb88320 : 0);
    }
  }
  return (crc ^ 0xffffffff) >>> 0;
}

function pngChunk(type: string, data: Buffer): Buffer {
  const typeBuf = Buffer.from(type, 'ascii');
  const lenBuf = Buffer.alloc(4);
  lenBuf.writeUInt32BE(data.length, 0);
  const crcInput = Buffer.concat([typeBuf, data]);
  const crcBuf = Buffer.alloc(4);
  crcBuf.writeUInt32BE(crc32(crcInput), 0);
  return Buffer.concat([lenBuf, typeBuf, data, crcBuf]);
}

function makeSyntheticPng(width: number, height: number, rgb: [number, number, number]): Buffer {
  const sig = Buffer.from([137, 80, 78, 71, 13, 10, 26, 10]);
  const ihdr = Buffer.alloc(13);
  ihdr.writeUInt32BE(width, 0);
  ihdr.writeUInt32BE(height, 4);
  ihdr[8] = 8; // bit depth
  ihdr[9] = 2; // RGB color type
  ihdr[10] = 0;
  ihdr[11] = 0;
  ihdr[12] = 0;

  const rowStride = 1 + width * 3;
  const raw = Buffer.alloc(rowStride * height);
  for (let y = 0; y < height; y += 1) {
    const rowOffset = y * rowStride;
    raw[rowOffset] = 0; // filter none
    const stripe = (y >> 4) % 2 === 0;
    const r = stripe ? rgb[0] : Math.max(0, rgb[0] - 40);
    const g = stripe ? rgb[1] : Math.max(0, rgb[1] - 40);
    const b = stripe ? rgb[2] : Math.min(255, rgb[2] + 35);
    for (let x = 0; x < width; x += 1) {
      const px = rowOffset + 1 + x * 3;
      raw[px] = r;
      raw[px + 1] = g;
      raw[px + 2] = b;
    }
  }

  const compressed = deflateSync(raw, { level: 9 });
  return Buffer.concat([
    sig,
    pngChunk('IHDR', ihdr),
    pngChunk('IDAT', compressed),
    pngChunk('IEND', Buffer.alloc(0)),
  ]);
}

function makeEmptyZip(): Buffer {
  return Buffer.from([
    0x50, 0x4b, 0x05, 0x06,
    0x00, 0x00, 0x00, 0x00,
    0x00, 0x00, 0x00, 0x00,
    0x00, 0x00, 0x00, 0x00,
    0x00, 0x00, 0x00, 0x00,
    0x00, 0x00,
  ]);
}

async function createDisposableAccount(
  page: Page,
  tracker: ActionTracker,
  session: Parameters<typeof openSeededShell>[2],
): Promise<{ id: number; sk: string; csrf: string }> {
  await openSeededShell(page, tracker, session);

  const createResponsePromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'GET' && parseActionRoute(response.url()) === 'account/create',
  );
  await page.goto('/index.php?r=account/create', { waitUntil: 'domcontentloaded' });
  expect((await createResponsePromise).status()).toBe(200);

  const since = Date.now();
  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 8)}`;
  await page.locator('#name').fill(`PreviewSpec ${suffix}`);
  await page.locator('#login').fill(`preview-spec-${suffix}`);

  for (const [selector, value] of [
    ['#client_id', FIXTURE.ids.clients.primary],
    ['#category_id', FIXTURE.ids.categories.primary],
  ] as const) {
    const applied = await page.locator(selector).evaluate((element, selected) => {
      const select = element as HTMLSelectElement & {
        selectize?: { setValue(val: string, silent?: boolean): void };
      };
      if (!select.selectize) return false;
      select.selectize.setValue(String(selected), true);
      return true;
    }, value);
    expect(applied).toBe(true);
  }

  await page.locator('#frmAccount input[name="password"]').fill(`Preview-${suffix}!`);
  await page.locator('#frmAccount input[name="password_repeat"]').fill(`Preview-${suffix}!`);

  const responsePromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === 'account/saveCreate',
  );
  await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
  const response = await responsePromise;
  expect(response.status()).toBe(200);
  const envelope = (await response.json()) as { status?: string; data?: { itemId?: number } };
  expect(envelope.status).toBe('OK');
  expect(envelope.data?.itemId).toBeGreaterThan(0);

  await tracker.waitForQuiet(since);

  const security = await page.evaluate(() => {
    const app = (0, eval)('sysPassApp');
    return { sk: String(app.sk.get()), csrf: String(app.config.CSRF) };
  });

  return { id: envelope.data!.itemId!, sk: security.sk, csrf: security.csrf };
}

async function configureAllowedMimes(
  page: Page,
  tracker: ActionTracker,
  mimes: string[],
): Promise<void> {
  await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.configManager);
  const panelId = await page
    .locator('#frmAccounts')
    .locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]')
    .getAttribute('id');
  if (panelId) {
    await page.locator(`#tabsHeader a[href="#${panelId}"]`).click();
  }
  const mimeSelect = page.locator('#files_allowed_mimetypes');
  await expect(mimeSelect).toBeAttached();

  const updated = await mimeSelect.evaluate((el, allowed) => {
    const select = el as HTMLSelectElement & {
      selectize?: {
        addOption(opt: { value: string; text: string }): void;
        setValue(vals: string[], silent?: boolean): void;
      };
    };
    if (!select.selectize) return false;
    for (const mime of allowed) {
      select.selectize.addOption({ value: mime, text: mime });
    }
    select.selectize.setValue(allowed, false);
    return true;
  }, mimes);
  expect(updated).toBe(true);

  const savePromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' && parseActionRoute(response.url()) === 'configAccount/save',
  );
  await page.locator('button[form="frmAccounts"]').click();
  const saveResponse = await savePromise;
  expect(saveResponse.status()).toBe(200);
  const json = (await saveResponse.json()) as { status?: string };
  expect(json.status).toBe('OK');
}

async function uploadAttachment(
  page: Page,
  accountId: number,
  name: string,
  mimeType: string,
  buffer: Buffer,
): Promise<void> {
  const drop = page.locator('#drop-account-files');
  const chooserPromise = page.waitForEvent('filechooser');
  await drop.click();
  const chooser = await chooserPromise;

  const uploadPromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      new URL(response.url()).searchParams.get('r') === `accountFile/upload/${accountId}`,
  );
  const listPromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'GET' &&
      new URL(response.url()).searchParams.get('r') === `accountFile/list/${accountId}`,
  );
  await chooser.setFiles({ name, mimeType, buffer });
  const upload = await uploadPromise;
  expect(upload.status()).toBe(200);
  expect((await upload.json()).status).toBe('OK');
  expect((await listPromise).status()).toBe(200);
}

async function captureViewportScreenshot(page: Page, filePath: string): Promise<void> {
  await page.screenshot({
    path: filePath,
    animations: 'disabled',
  });
}

async function measurePreviewGeometry(page: Page, expectedFilename: string) {
  return page.evaluate((filename) => {
    const popup = document.getElementById('box-popup');
    const title = popup?.querySelector('.sp-attachment-preview__header .title') as HTMLElement | null;
    const closeBtn = popup?.querySelector('.sp-attachment-preview__close') as HTMLButtonElement | null;
    const body = popup?.querySelector('.sp-attachment-preview__body') as HTMLElement | null;
    const img = popup?.querySelector('.sp-attachment-preview__img') as HTMLImageElement | null;
    const bg = document.querySelector('.mfp-bg') as HTMLElement | null;

    if (!popup || !title || !closeBtn || !body) {
      return null;
    }

    const popupRect = popup.getBoundingClientRect();
    const titleRect = title.getBoundingClientRect();
    const closeRect = closeBtn.getBoundingClientRect();
    const bodyRect = body.getBoundingClientRect();
    const imgRect = img ? img.getBoundingClientRect() : null;
    const bgRect = bg ? bg.getBoundingClientRect() : null;
    const titleStyle = getComputedStyle(title);

    return {
      viewportWidth: window.innerWidth,
      viewportHeight: window.innerHeight,
      docOverflow: document.documentElement.scrollWidth > document.documentElement.clientWidth,
      popupOverflow: popup.scrollWidth > popup.clientWidth + 1,
      role: popup.getAttribute('role'),
      ariaModal: popup.getAttribute('aria-modal'),
      ariaLabelledby: popup.getAttribute('aria-labelledby'),
      titleText: title.textContent?.trim() ?? '',
      titleMatches: (title.textContent?.trim() ?? '') === filename,
      titleBg: titleStyle.backgroundColor,
      titleOverflow: title.scrollWidth > title.clientWidth + 1,
      closeLabel: closeBtn.getAttribute('aria-label'),
      closeInPopup: popup.contains(closeBtn),
      closeWidth: closeRect.width,
      closeHeight: closeRect.height,
      closeInsidePopupBounds:
        closeRect.left >= popupRect.left - 1 &&
        closeRect.right <= popupRect.right + 1 &&
        closeRect.top >= popupRect.top - 1 &&
        closeRect.bottom <= popupRect.bottom + 1,
      popupWidth: popupRect.width,
      popupHeight: popupRect.height,
      popupLeft: popupRect.left,
      popupRight: popupRect.right,
      popupCenterOffsetX: Math.abs((popupRect.left + popupRect.width / 2) - window.innerWidth / 2),
      headerAboveBody: titleRect.bottom <= bodyRect.top + 2,
      overlayVisible: Boolean(bgRect && bgRect.width >= window.innerWidth - 2 && bgRect.height >= window.innerHeight - 2),
      imgNaturalWidth: img?.naturalWidth ?? null,
      imgNaturalHeight: img?.naturalHeight ?? null,
      imgWidth: imgRect?.width ?? null,
      imgHeight: imgRect?.height ?? null,
      imgCenterOffsetX: imgRect ? Math.abs((imgRect.left + imgRect.width / 2) - (popupRect.left + popupRect.width / 2)) : null,
      bodyScrollableY: body.scrollHeight > body.clientHeight + 1,
      bodyTabindex: body.getAttribute('tabindex'),
    };
  }, expectedFilename);
}

test('attachment preview stabilizes layout, Close button placement, filename presentation, focus management, and error states', async ({
  sessionPage: { page, context, session },
}) => {
  test.setTimeout(120_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  let created: { id: number; sk: string; csrf: string } | null = null;
  const captureDir = process.env.SP_PREVIEW_CAPTURE_DIR;
  const capturePrefix = process.env.SP_PREVIEW_CAPTURE_PREFIX || 'after';

  try {
    if (captureDir) {
      mkdirSync(captureDir, { recursive: true });
    }

    await openSeededShell(page, tracker, session);
    await configureAllowedMimes(page, tracker, ['text/plain', 'image/png', 'application/zip']);

    created = await createDisposableAccount(page, tracker, session);

    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto(`/index.php?r=account/edit/${created.id}`, { waitUntil: 'domcontentloaded' });
    await page.locator('a[href="#file-panel"]').click();
    await expect(page.locator('#drop-account-files')).toBeVisible();

    const smallName = 'small-icon.png';
    const landscapeName = 'wide-landscape-diagram.png';
    const portraitName = 'tall-portrait-capture.png';
    const longName =
      'very-long-synthetic-attachment-filename-for-wcag-wrap-no-clipping-check-responsive-2026-case.png';
    const textName = 'notes-preview.txt';
    const zipName = 'unsupported-archive.zip';

    await uploadAttachment(page, created.id, smallName, 'image/png', makeSyntheticPng(48, 48, [30, 120, 210]));
    await uploadAttachment(page, created.id, landscapeName, 'image/png', makeSyntheticPng(1800, 1000, [45, 135, 95]));
    await uploadAttachment(page, created.id, portraitName, 'image/png', makeSyntheticPng(600, 1800, [145, 80, 160]));
    await uploadAttachment(page, created.id, longName, 'image/png', makeSyntheticPng(320, 200, [80, 95, 110]));
    await uploadAttachment(page, created.id, textName, 'text/plain', Buffer.from('Line 1: synthetic preview\nLine 2: escaped <script>check</script>\n'));
    await uploadAttachment(page, created.id, zipName, 'application/zip', makeEmptyZip());

    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));

    const rows = page.locator('#files-list > li.sp-file-row');
    await expect(rows).toHaveCount(6);

    const openPreviewAndWait = async (row: Locator) => {
      const viewBtn = row.locator('button.sp-file-row__action[data-onclick="file/view"]');
      const viewPromise = page.waitForResponse(
        (response) =>
          response.request().method() === 'GET' &&
          (new URL(response.url()).searchParams.get('r') ?? '').startsWith('accountFile/view/'),
      );
      await viewBtn.focus();
      await page.keyboard.press('Enter');
      expect((await viewPromise).status()).toBe(200);
      await expect(page.locator('#box-popup')).toBeVisible();
      await page.waitForFunction(() => {
        const img = document.querySelector('#box-popup .sp-attachment-preview__img') as HTMLImageElement | null;
        return !img || (img.complete && img.naturalWidth > 0);
      });
      return viewBtn;
    };

    // 1. Small PNG (48x48): centered, NOT upscaled, neutral title, Close button inside header, focus restoration
    const smallRow = rows.filter({ hasText: smallName });
    const smallTrigger = await openPreviewAndWait(smallRow);
    await expect(page.locator('#box-popup .sp-attachment-preview__img')).toBeVisible();
    const smallGeo = await measurePreviewGeometry(page, smallName);
    expect(smallGeo).not.toBeNull();
    expect(smallGeo!.role).toBe('dialog');
    expect(smallGeo!.ariaModal).toBe('true');
    expect(smallGeo!.ariaLabelledby).toBe('box-popup-title');
    expect(smallGeo!.titleMatches).toBe(true);
    expect(smallGeo!.titleBg).toBe('rgba(0, 0, 0, 0)');
    expect(smallGeo!.closeLabel).toBe('Close preview');
    expect(smallGeo!.closeInPopup).toBe(true);
    expect(smallGeo!.closeInsidePopupBounds).toBe(true);
    expect(smallGeo!.closeWidth).toBeGreaterThanOrEqual(36);
    expect(smallGeo!.closeHeight).toBeGreaterThanOrEqual(36);
    expect(smallGeo!.imgNaturalWidth).toBe(48);
    expect(smallGeo!.imgNaturalHeight).toBe(48);
    expect(smallGeo!.imgWidth).toBe(48);
    expect(smallGeo!.imgHeight).toBe(48);
    expect(smallGeo!.imgCenterOffsetX!).toBeLessThanOrEqual(2);
    expect(smallGeo!.popupCenterOffsetX).toBeLessThanOrEqual(4);
    expect(smallGeo!.docOverflow).toBe(false);
    expect(smallGeo!.popupOverflow).toBe(false);
    expect(smallGeo!.overlayVisible).toBe(true);

    // Focus containment & Close button focus
    const closeBtn = page.locator('#box-popup .sp-attachment-preview__close');
    await expect(closeBtn).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(closeBtn).toBeFocused();

    if (captureDir) {
      await captureViewportScreenshot(page, path.join(captureDir, `${capturePrefix}-small-png-1440.png`));
    }

    // Dismiss via Close button click -> focus restored to invoking view button
    await closeBtn.click();
    await expect(page.locator('#box-popup')).toHaveCount(0);
    await expect(smallTrigger).toBeFocused();

    // 2. Large landscape PNG (1800x1000) across 1440, 768, 375
    const landscapeRow = rows.filter({ hasText: landscapeName });
    for (const vp of [
      { width: 1440, height: 900, minClose: 36 },
      { width: 768, height: 900, minClose: 36 },
      { width: 375, height: 812, minClose: 40 },
    ]) {
      await page.setViewportSize({ width: vp.width, height: vp.height });
      const trigger = await openPreviewAndWait(landscapeRow);
      await expect(page.locator('#box-popup .sp-attachment-preview__img')).toBeVisible();
      const geo = await measurePreviewGeometry(page, landscapeName);
      expect(geo, `landscape geo at ${vp.width}`).not.toBeNull();
      expect(geo!.docOverflow, `doc overflow at ${vp.width}`).toBe(false);
      expect(geo!.popupOverflow, `popup overflow at ${vp.width}`).toBe(false);
      expect(geo!.popupWidth).toBeLessThanOrEqual(vp.width * 0.9 + 2);
      expect(geo!.popupHeight).toBeLessThanOrEqual(vp.height * 0.85 + 2);
      expect(geo!.closeWidth).toBeGreaterThanOrEqual(vp.minClose);
      expect(geo!.closeHeight).toBeGreaterThanOrEqual(vp.minClose);
      expect(geo!.closeInsidePopupBounds).toBe(true);
      const renderedRatio = geo!.imgWidth! / geo!.imgHeight!;
      expect(Math.abs(renderedRatio - 1.8)).toBeLessThan(0.05);

      if (captureDir) {
        await captureViewportScreenshot(
          page,
          path.join(captureDir, `${capturePrefix}-landscape-${vp.width}.png`),
        );
      }

      await page.keyboard.press('Escape');
      await expect(page.locator('#box-popup')).toHaveCount(0);
      await expect(trigger).toBeFocused();
    }

    // 3. Tall portrait PNG (600x1800) at 1440x900
    await page.setViewportSize({ width: 1440, height: 900 });
    const portraitRow = rows.filter({ hasText: portraitName });
    const portraitTrigger = await openPreviewAndWait(portraitRow);
    const portraitGeo = await measurePreviewGeometry(page, portraitName);
    expect(portraitGeo).not.toBeNull();
    expect(portraitGeo!.popupHeight).toBeLessThanOrEqual(900 * 0.85 + 2);
    expect(portraitGeo!.imgHeight!).toBeLessThan(900 * 0.85);
    const portraitRatio = portraitGeo!.imgWidth! / portraitGeo!.imgHeight!;
    expect(Math.abs(portraitRatio - 1 / 3)).toBeLessThan(0.05);
    expect(portraitGeo!.imgCenterOffsetX!).toBeLessThanOrEqual(2);
    if (captureDir) {
      await captureViewportScreenshot(page, path.join(captureDir, `${capturePrefix}-portrait-1440.png`));
    }
    await page.keyboard.press('Escape');
    await expect(portraitTrigger).toBeFocused();

    // 4. Long filename at 375x812 & 1440x900
    const longRow = rows.filter({ hasText: longName });
    for (const vp of [
      { width: 375, height: 812 },
      { width: 1440, height: 900 },
    ]) {
      await page.setViewportSize(vp);
      const trigger = await openPreviewAndWait(longRow);
      const longGeo = await measurePreviewGeometry(page, longName);
      expect(longGeo).not.toBeNull();
      expect(longGeo!.titleMatches).toBe(true);
      expect(longGeo!.titleOverflow).toBe(false);
      expect(longGeo!.docOverflow).toBe(false);
      expect(longGeo!.popupOverflow).toBe(false);
      expect(longGeo!.closeInsidePopupBounds).toBe(true);
      if (captureDir && vp.width === 375) {
        await captureViewportScreenshot(page, path.join(captureDir, `${capturePrefix}-long-name-375.png`));
      }
      await page.keyboard.press('Escape');
      await expect(trigger).toBeFocused();
    }

    // 5. Simulated 200% zoom via 720x450 logical viewport + zoomed root check
    await page.setViewportSize({ width: 720, height: 450 });
    const zoomTrigger = await openPreviewAndWait(landscapeRow);
    const zoomGeo = await measurePreviewGeometry(page, landscapeName);
    expect(zoomGeo).not.toBeNull();
    expect(zoomGeo!.docOverflow).toBe(false);
    expect(zoomGeo!.popupWidth).toBeLessThanOrEqual(720 * 0.9 + 2);
    expect(zoomGeo!.popupHeight).toBeLessThanOrEqual(450 * 0.85 + 2);
    await page.keyboard.press('Escape');
    await expect(zoomTrigger).toBeFocused();

    // 6. Text preview + backdrop dismissal + repeated open/close cycles
    await page.setViewportSize({ width: 1440, height: 900 });
    const textRow = rows.filter({ hasText: textName });
    for (let cycle = 0; cycle < 2; cycle += 1) {
      const textTrigger = await openPreviewAndWait(textRow);
      await expect(page.locator('#box-popup #box-popup-title')).toHaveText(textName);
      await expect(page.locator('#box-popup pre.sp-attachment-preview__pre')).toContainText(
        'escaped <script>check</script>',
      );
      if (cycle === 0) {
        // Backdrop click outside #box-popup closes cleanly
        await page.mouse.click(10, 10);
      } else {
        await page.keyboard.press('Escape');
      }
      await expect(page.locator('#box-popup')).toHaveCount(0);
      await expect(textTrigger).toBeFocused();
    }

    // 7. Unsupported preview type (.zip) -> warning toast, no popup
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    const zipRow = rows.filter({ hasText: zipName });
    const zipViewBtn = zipRow.locator('button.sp-file-row__action[data-onclick="file/view"]');
    const zipViewPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        (new URL(response.url()).searchParams.get('r') ?? '').startsWith('accountFile/view/'),
    );
    await zipViewBtn.click();
    const zipResponse = await zipViewPromise;
    expect(zipResponse.status()).toBe(200);
    expect(((await zipResponse.json()) as { status?: string }).status).toBe('WARNING');
    await expect(page.locator('.toast-warning')).toBeVisible();
    await expect(page.locator('#box-popup')).toHaveCount(0);

    // 8. Unavailable attachment -> error toast, no popup
    await page.locator('#toast-container').evaluateAll((nodes) => nodes.forEach((node) => node.remove()));
    await page.evaluate(() => {
      const app = (0, eval)('sysPassApp');
      const $ = (0, eval)('jQuery');
      const fake = $('<button type="button" data-action-route="accountFile/view" data-item-id="999999"></button>');
      app.actions.file.view(fake);
    });
    await expect(page.locator('.toast-error')).toBeVisible();
    await expect(page.locator('#box-popup')).toHaveCount(0);

    // 9. Attachment download remains functional
    const dlPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        (new URL(response.url()).searchParams.get('r') ?? '').startsWith('accountFile/download/'),
    );
    await smallRow.locator('button[data-onclick="file/download"]').click();
    expect((await dlPromise).status()).toBe(200);
  } finally {
    if (created) {
      await page.request.post(`/index.php?r=account/saveDelete/${created.id}`, {
        headers: { 'X-CSRF': created.csrf },
        form: { sk: created.sk, isAjax: '1' },
      });
    }
    tracker.dispose();
  }
});

test('unauthorized user cannot view seeded attachment preview', async ({ isolatedPage: { page } }) => {
  await loginThroughUi(page, RESTRICTED_CREDENTIALS);
  const sk = await page.evaluate(() => String((0, eval)('sysPassApp').sk.get()));
  const response = await page.request.get(
    `/index.php?r=accountFile/view/${FIXTURE.ids.files.childDocument}&sk=${encodeURIComponent(sk)}&isAjax=1`,
  );
  expect(response.status()).toBe(200);
  const body = (await response.json()) as { status?: string; description?: string; data?: unknown };
  expect(body.status).toBe('ERROR');
  expect(body.data).toBeNull();
});
