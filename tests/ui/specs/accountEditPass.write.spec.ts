// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import { mkdirSync } from 'node:fs';
import path from 'node:path';
import type { Locator, Page } from '@playwright/test';

import { accountCreateContract } from '../src/contracts';
import { FIXTURE, RESTRICTED_CREDENTIALS } from '../src/fixture';
import { loginThroughUi } from '../src/login';
import { ActionTracker, parseActionRoute } from '../src/readiness';
import { expect, test } from '../src/session';
import { navigateTierBIndex, openSeededShell, TIER_B_INDEX_CASES } from '../src/tier-b';

interface SyntheticAccountFixture {
  id: number;
  uniquePrefix: string;
  name: string;
  login: string;
  url: string;
  initialPassword: string;
}

async function createSyntheticAccount(
  page: Page,
  tracker: ActionTracker,
  session: Parameters<typeof openSeededShell>[2],
): Promise<SyntheticAccountFixture> {
  await openSeededShell(page, tracker, session);
  const contract = accountCreateContract({ mode: 'in-shell', parentAccount: FIXTURE.names.parentAccount });
  tracker.setContract(contract);

  const since = Date.now();
  await page.locator('.btn-menu[data-route="account/create"]').first().click();
  await tracker.waitForReady(contract, since);

  const suffix = `${Date.now()}-${Math.random().toString(36).slice(2, 7)}`;
  const uniquePrefix = `Syn-${suffix}`;
  const name = `${uniquePrefix} Long Gateway Account Name Verification`;
  const login = `svc_long_account_operator_${suffix}`;
  const url = `https://portal.internal.example.invalid/tenants/primary/auth/callback?account=${suffix}&env=staging`;
  const initialPassword = `InitPass-${suffix}-aB1!`;

  await page.locator('#name').fill(name);
  await page.locator('#url').fill(url);
  await page.locator('#login').fill(login);

  for (const [selector, value] of [
    ['#client_id', FIXTURE.ids.clients.primary],
    ['#category_id', FIXTURE.ids.categories.primary],
  ] as const) {
    const applied = await page.locator(selector).evaluate((element, selected) => {
      const select = element as HTMLSelectElement & {
        selectize?: { setValue(v: string, silent?: boolean): void };
      };
      if (!select.selectize) {
        return false;
      }
      select.selectize.setValue(String(selected), true);
      return true;
    }, value);
    expect(applied).toBe(true);
  }

  await page.locator('#frmAccount input[name="password"]').fill(initialPassword);
  await page.locator('#frmAccount input[name="password_repeat"]').fill(initialPassword);

  const createResponsePromise = page.waitForResponse(
    (response) => response.request().method() === 'POST' && parseActionRoute(response.url()) === 'account/saveCreate',
  );
  await page.locator('.item-actions button[type="submit"][form="frmAccount"]').first().click();
  const createResponse = await createResponsePromise;
  expect(createResponse.status()).toBe(200);
  const envelope = (await createResponse.json()) as { status?: string; data?: { itemId?: number } };
  expect(envelope.status).toBe('OK');
  expect(envelope.data?.itemId).toBeGreaterThan(0);

  await tracker.waitForQuiet(since);

  return {
    id: envelope.data!.itemId!,
    uniquePrefix,
    name,
    login,
    url,
    initialPassword,
  };
}

async function openEditPassFromAccountView(page: Page, accountId: number): Promise<void> {
  await page.goto(`/index.php?r=account/view/${accountId}`, { waitUntil: 'domcontentloaded' });
  const editPassButton = page.locator('.item-actions [data-onclick="account/editPass"]').first();
  await expect(editPassButton).toBeVisible();

  const loadPromise = page.waitForResponse(
    (response) =>
      response.request().method() === 'GET' &&
      new URL(response.url()).searchParams.get('r') === `account/editPass/${accountId}`,
  );
  await editPassButton.click();
  expect((await loadPromise).status()).toBe(200);
  await expect(page.locator('#frmEditPass')).toBeVisible();
}

async function captureResponsiveShots(page: Page, dir: string, prefix: string): Promise<void> {
  mkdirSync(dir, { recursive: true });
  const masks: Locator[] = [
    page.locator('#frmEditPass input[name="password"], #frmEditPass input[name="password_repeat"]'),
  ];

  for (const [label, width, height] of [
    ['1440', 1440, 900],
    ['768', 768, 900],
    ['375', 375, 900],
    ['zoom200-720', 720, 450],
  ] as const) {
    await page.setViewportSize({ width, height });
    await page.waitForTimeout(100);
    await page.screenshot({
      path: path.join(dir, `${prefix}-${label}.png`),
      fullPage: true,
      animations: 'disabled',
      mask: masks,
    });
  }
}

test('edit account password captures, responsive layout, accessibility, and regression verification', async ({
  sessionPage: { page, context, session },
  isolatedPage,
}) => {
  test.setTimeout(120_000);
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  const mode = process.env.SP_EDITPASS_CAPTURE_MODE ?? 'after';
  const captureDir = process.env.SP_EDITPASS_CAPTURE_DIR;

  try {
    const account = await createSyntheticAccount(page, tracker, session);
    await openEditPassFromAccountView(page, account.id);

    if (mode === 'before') {
      if (captureDir) {
        await captureResponsiveShots(page, captureDir, 'before');
      }
      return;
    }

    // 1. Heading, initial validation state & width structure
    const container = page.locator('.sp-account-page.sp-account-editpass-page');
    await expect(container).toBeVisible();

    const title = container.locator('#title');
    await expect(title).toHaveClass(/titleNormal/);
    await expect(title).not.toHaveClass(/titleOrange/);
    await expect(title.locator('h1')).toHaveText(/Edit Account Password/);

    await page.setViewportSize({ width: 1440, height: 900 });
    const layoutMetrics = await page.evaluate(() => {
      const box = document.querySelector('.sp-account-editpass-page') as HTMLElement | null;
      const titleEl = document.querySelector('.sp-account-editpass-page #title') as HTMLElement | null;
      const titleStyle = titleEl ? getComputedStyle(titleEl) : null;
      const passInput = document.querySelector('#frmEditPass input[name="password"]') as HTMLElement | null;
      const repeatInput = document.querySelector('#frmEditPass input[name="password_repeat"]') as HTMLElement | null;
      const passWrap = passInput?.closest('.mdl-textfield') ?? null;
      const repeatWrap = repeatInput?.closest('.mdl-textfield') ?? null;
      const passError = document.getElementById('password-error');
      const repeatError = document.getElementById('password-repeat-error');
      return {
        containerWidth: box ? box.getBoundingClientRect().width : 0,
        titleBg: titleStyle?.backgroundColor ?? '',
        titleTextTransform: titleStyle?.textTransform ?? '',
        titleLetterSpacing: titleStyle?.letterSpacing ?? '',
        activeElementId: document.activeElement?.id ?? '',
        activeElementTag: document.activeElement?.tagName ?? '',
        passWrapInvalid: passWrap?.classList.contains('is-invalid') ?? false,
        passWrapTouched: passWrap?.classList.contains('is-touched') ?? false,
        passAriaInvalid: passInput?.getAttribute('aria-invalid') ?? null,
        passBorderColor: passInput ? getComputedStyle(passInput).borderTopColor : '',
        passErrorHidden: passError ? passError.hasAttribute('hidden') : false,
        passErrorText: passError?.textContent?.trim() ?? '',
        repeatWrapInvalid: repeatWrap?.classList.contains('is-invalid') ?? false,
        repeatWrapTouched: repeatWrap?.classList.contains('is-touched') ?? false,
        repeatAriaInvalid: repeatInput?.getAttribute('aria-invalid') ?? null,
        repeatBorderColor: repeatInput ? getComputedStyle(repeatInput).borderTopColor : '',
        repeatErrorHidden: repeatError ? repeatError.hasAttribute('hidden') : false,
        repeatErrorText: repeatError?.textContent?.trim() ?? '',
        passInputHeight: passInput ? passInput.getBoundingClientRect().height : 0,
        repeatInputHeight: repeatInput ? repeatInput.getBoundingClientRect().height : 0,
      };
    });

    expect(layoutMetrics.containerWidth).toBeGreaterThanOrEqual(560);
    expect(layoutMetrics.containerWidth).toBeLessThanOrEqual(680);
    expect(layoutMetrics.titleBg).toBe('rgb(255, 255, 255)');
    expect(layoutMetrics.titleTextTransform).toBe('none');
    expect(layoutMetrics.passWrapInvalid).toBe(false);
    expect(layoutMetrics.passWrapTouched).toBe(false);
    expect(layoutMetrics.passAriaInvalid).toBeNull();
    expect(layoutMetrics.passBorderColor).toBe(
      layoutMetrics.activeElementId.startsWith('password-') ? 'rgb(57, 73, 171)' : 'rgb(124, 139, 158)',
    );
    expect(layoutMetrics.passBorderColor).not.toBe('rgb(198, 40, 40)');
    expect(layoutMetrics.passErrorHidden).toBe(true);
    expect(layoutMetrics.passErrorText).toBe('');
    expect(layoutMetrics.repeatWrapInvalid).toBe(false);
    expect(layoutMetrics.repeatWrapTouched).toBe(false);
    expect(layoutMetrics.repeatAriaInvalid).toBeNull();
    expect(layoutMetrics.repeatBorderColor).toBe('rgb(124, 139, 158)');
    expect(layoutMetrics.repeatErrorHidden).toBe(true);
    expect(layoutMetrics.repeatErrorText).toBe('');
    expect(Math.abs(layoutMetrics.passInputHeight - layoutMetrics.repeatInputHeight)).toBeLessThanOrEqual(1);

    // 2. Read-only account context summary (no readonly <input> fields)
    await expect(page.locator('#frmEditPass input[name="name"], #frmEditPass input[name="client"], #frmEditPass input[name="url"], #frmEditPass input[name="login"]')).toHaveCount(0);
    const contextSection = container.locator('.sp-account-context');
    await expect(contextSection).toBeVisible();
    await expect(contextSection).toContainText(account.name);
    await expect(contextSection).toContainText(FIXTURE.names.client);
    await expect(contextSection).toContainText(account.login);
    const contextLink = contextSection.locator('a');
    await expect(contextLink).toHaveAttribute('href', account.url);
    await expect(contextLink).toHaveText(account.url);

    // 3. Responsive & 200% zoom layout + footer clearance + long label wrapping + zero overflow
    await page.waitForFunction(() => {
      const jq = (window as unknown as { jQuery?: (sel: string) => { is: (s: string) => boolean } }).jQuery;
      return !jq || !jq('.mdl-layout__content').is(':animated');
    });

    for (const [label, width, height] of [
      ['1440px desktop', 1440, 900],
      ['768px tablet', 768, 900],
      ['375px mobile', 375, 900],
      ['200% zoom (720px CSS)', 720, 450],
    ] as const) {
      await page.setViewportSize({ width, height });
      await page.waitForTimeout(50);

      const metrics = await page.evaluate(() => {
        const doc = document.documentElement;
        const save = document.getElementById('btnSave')?.getBoundingClientRect();
        const back = document.getElementById('btnBack')?.getBoundingClientRect();
        const pass = document.querySelector('#frmEditPass input[name="password"]')?.getBoundingClientRect();
        const toggle = document.querySelector('#frmEditPass .sp-password-toggle')?.getBoundingClientRect();
        const options = document.querySelector('#frmEditPass button[id^="menu-password-"]')?.getBoundingClientRect();
        const context = document.querySelector('.sp-account-context')?.getBoundingClientRect();
        const footer = document.querySelector('#wrap > footer');
        const footerRect = footer && getComputedStyle(footer).display !== 'none' ? footer.getBoundingClientRect() : null;
        return {
          noHorizontalOverflow: doc.scrollWidth <= doc.clientWidth,
          scrollWidth: doc.scrollWidth,
          clientWidth: doc.clientWidth,
          saveRect: save ? { top: save.top, bottom: save.bottom, left: save.left, right: save.right } : null,
          backRect: back ? { top: back.top, bottom: back.bottom, left: back.left, right: back.right } : null,
          passRight: pass?.right ?? 0,
          optionsLeft: options?.left ?? 0,
          optionsRight: options?.right ?? 0,
          toggleLeft: toggle?.left ?? 0,
          contextNoOverflow: context ? context.width <= doc.clientWidth : false,
          footerTop: footerRect?.top ?? null,
        };
      });

      expect(metrics.noHorizontalOverflow, `${label}: scrollWidth=${metrics.scrollWidth} clientWidth=${metrics.clientWidth}`).toBe(true);
      expect(metrics.contextNoOverflow, label).toBe(true);
      expect(metrics.passRight, `${label}: password field overlaps options`).toBeLessThanOrEqual(metrics.optionsLeft + 1);
      expect(metrics.optionsRight, `${label}: options overlaps toggle`).toBeLessThanOrEqual(metrics.toggleLeft + 1);
      expect(metrics.saveRect).not.toBeNull();
      expect(metrics.backRect).not.toBeNull();

      // Scroll to bottom and confirm footer never covers Back or Save buttons
      await page.locator('#btnSave').scrollIntoViewIfNeeded();
      await page.evaluate(() => {
        for (const selector of ['.mdl-layout__content', '.mdl-layout']) {
          const el = document.querySelector(selector) as HTMLElement | null;
          if (el && el.scrollHeight > el.clientHeight) {
            el.scrollTop = el.scrollHeight;
          }
        }
        window.scrollTo(0, document.documentElement.scrollHeight);
      });
      await page.waitForTimeout(50);

      const footerCheck = await page.evaluate(() => {
        const footer = document.querySelector('#wrap > footer');
        const footerVisible = Boolean(footer && getComputedStyle(footer).display !== 'none' && getComputedStyle(footer).position === 'fixed');
        const footerTop = footerVisible && footer ? footer.getBoundingClientRect().top : Infinity;
        const saveBottom = document.getElementById('btnSave')?.getBoundingClientRect().bottom ?? 0;
        const backBottom = document.getElementById('btnBack')?.getBoundingClientRect().bottom ?? 0;
        return { footerVisible, footerTop, saveBottom, backBottom };
      });
      if (footerCheck.footerVisible) {
        expect(footerCheck.saveBottom, `${label}: footer obscures Save`).toBeLessThanOrEqual(footerCheck.footerTop + 1);
        expect(footerCheck.backBottom, `${label}: footer obscures Back`).toBeLessThanOrEqual(footerCheck.footerTop + 1);
      }

      await page.evaluate(() => {
        for (const selector of ['.mdl-layout__content', '.mdl-layout']) {
          const el = document.querySelector(selector) as HTMLElement | null;
          if (el) {
            el.scrollTop = 0;
          }
        }
        window.scrollTo(0, 0);
      });
    }

    // Verify long localized labels wrap cleanly at 375px without overflow
    await page.setViewportSize({ width: 375, height: 900 });
    const passLabel = page.locator('label[for^="password-"]').first();
    const origPassLabel = await passLabel.textContent();
    await passLabel.evaluate((el) => {
      el.textContent = 'Long localized password label for mobile wrapping verification';
    });
    expect(await page.evaluate(() => document.documentElement.scrollWidth <= document.documentElement.clientWidth)).toBe(true);
    await passLabel.evaluate((el, orig) => {
      el.textContent = orig;
    }, origPassLabel);

    if (captureDir) {
      await captureResponsiveShots(page, captureDir, 'after');
    }

    await page.setViewportSize({ width: 1440, height: 900 });

    // 4. Accessible controls, keyboard navigation, visibility toggle, generator, validation
    const passwordInput = page.locator('#frmEditPass input[name="password"]');
    const repeatInput = page.locator('#frmEditPass input[name="password_repeat"]');
    const optionsBtn = page.locator('#frmEditPass button[id^="menu-password-"]');
    const toggleBtn = page.locator('#frmEditPass button.sp-password-toggle.showpass');
    const backBtn = page.locator('#btnBack');
    const saveBtn = page.locator('#btnSave');
    const passError = page.locator('#password-error');
    const repeatError = page.locator('#password-repeat-error');

    await expect(passwordInput).toHaveAttribute('type', 'password');
    await expect(repeatInput).toHaveAttribute('type', 'password');
    await expect(optionsBtn).toHaveAccessibleName(/\S/);
    await expect(toggleBtn).toHaveAccessibleName(/\S/);
    await expect(toggleBtn).toHaveAttribute('aria-pressed', 'false');
    await expect(backBtn).toHaveClass(/mdl-button--fab/);
    await expect(backBtn).toHaveAccessibleName('Back');
    await expect(saveBtn).toHaveClass(/mdl-button--fab/);
    await expect(saveBtn).toHaveAccessibleName('Save');
    const iconButtonStyles = await page.evaluate(() => {
      const toggle = document.querySelector('#frmEditPass .sp-password-toggle');
      const opts = document.querySelector('#frmEditPass button[id^="menu-password-"]');
      const save = document.getElementById('btnSave');
      return {
        toggleBg: toggle ? getComputedStyle(toggle).backgroundColor : null,
        toggleBorder: toggle ? getComputedStyle(toggle).borderTopColor : null,
        optsBg: opts ? getComputedStyle(opts).backgroundColor : null,
        optsBorder: opts ? getComputedStyle(opts).borderTopColor : null,
        saveWidth: save ? getComputedStyle(save).width : null,
      };
    });
    expect(iconButtonStyles.toggleBg).toBe('rgba(0, 0, 0, 0)');
    expect(iconButtonStyles.toggleBorder).toBe('rgba(0, 0, 0, 0)');
    expect(iconButtonStyles.optsBg).toBe('rgba(0, 0, 0, 0)');
    expect(iconButtonStyles.optsBorder).toBe('rgba(0, 0, 0, 0)');
    expect(iconButtonStyles.saveWidth).toBe('40px');

    // Empty password submission triggers accessible required validation and blocks POST
    let emptySubmitAttempted = false;
    const onRequest = (req: { method(): string; url(): string }) => {
      if (req.method() === 'POST' && parseActionRoute(req.url()) === `account/saveEditPass/${account.id}`) {
        emptySubmitAttempted = true;
      }
    };
    page.on('request', onRequest);
    await saveBtn.click();
    await page.waitForTimeout(150);
    page.off('request', onRequest);
    expect(emptySubmitAttempted).toBe(false);
    await expect(passError).toBeVisible();
    await expect(passError).toHaveText('Required');
    await expect(passwordInput).toHaveAttribute('aria-invalid', 'true');
    expect(await passwordInput.getAttribute('aria-describedby')).toBe('password-error');
    const emptySubmitBorder = await passwordInput.evaluate((el) => getComputedStyle(el).borderTopColor);
    expect(emptySubmitBorder).toBe('rgb(198, 40, 40)');

    // Verify full keyboard navigation & visible focus across form controls and action buttons
    await passwordInput.focus();
    await expect(passwordInput).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(optionsBtn).toBeFocused();
    expect(await page.evaluate(() => document.activeElement?.matches(':focus-visible'))).toBe(true);
    await page.keyboard.press('Tab');
    await expect(toggleBtn).toBeFocused();
    expect(await page.evaluate(() => document.activeElement?.matches(':focus-visible'))).toBe(true);
    await page.keyboard.press('Tab');
    await expect(repeatInput).toBeFocused();
    expect(await page.evaluate(() => document.activeElement?.matches(':focus-visible'))).toBe(true);
    // Advance past optional expiry date field/button to Back and Save buttons
    let reachedBack = false;
    for (let i = 0; i < 4; i++) {
      await page.keyboard.press('Tab');
      if (await backBtn.evaluate((el) => el === document.activeElement)) {
        reachedBack = true;
        break;
      }
    }
    expect(reachedBack).toBe(true);
    expect(await page.evaluate(() => document.activeElement?.matches(':focus-visible'))).toBe(true);
    await page.keyboard.press('Tab');
    await expect(saveBtn).toBeFocused();
    expect(await page.evaluate(() => document.activeElement?.matches(':focus-visible'))).toBe(true);

    // Valid password entry clears primary required error & uses focus/neutral (non-error) border
    await passwordInput.fill('SyntheticFirst#2026!');
    await expect(passError).toBeHidden();
    await expect(passwordInput).not.toHaveAttribute('aria-invalid', 'true');
    const focusedValidPassBorder = await passwordInput.evaluate((el) => getComputedStyle(el).borderTopColor);
    expect(focusedValidPassBorder).toBe('rgb(57, 73, 171)');
    await repeatInput.focus();
    const blurredValidPassBorder = await passwordInput.evaluate((el) => getComputedStyle(el).borderTopColor);
    expect(blurredValidPassBorder).toBe('rgb(124, 139, 158)');

    // Validation: mismatch error association
    await repeatInput.fill('SyntheticMismatch#2026!');
    await expect(repeatError).toBeVisible();
    await expect(repeatError).toHaveText('Passwords do not match');
    await expect(repeatInput).toHaveAttribute('aria-invalid', 'true');
    expect(await repeatInput.getAttribute('aria-describedby')).toBe('password-repeat-error');
    const mismatchBorder = await repeatInput.evaluate((el) => getComputedStyle(el).borderTopColor);
    expect(mismatchBorder).toBe('rgb(198, 40, 40)');

    // Password generation clears mismatch & fills both masked fields
    await optionsBtn.click();
    await page.locator('#frmEditPass .mdl-menu__item.passGen').click();
    await expect(repeatError).toBeHidden();
    await expect(passwordInput).toHaveAttribute('type', 'password');
    await expect(repeatInput).toHaveAttribute('type', 'password');
    const generatedEncryptedOrSet = await passwordInput.evaluate((el) => (el as HTMLInputElement).value.length > 0);
    expect(generatedEncryptedOrSet).toBe(true);

    // Visibility toggle reveals & re-masks password
    await toggleBtn.click();
    await expect(passwordInput).toHaveAttribute('type', 'text');
    await expect(toggleBtn).toHaveAttribute('aria-pressed', 'true');
    await toggleBtn.click();
    await expect(passwordInput).toHaveAttribute('type', 'password');
    await expect(toggleBtn).toHaveAttribute('aria-pressed', 'false');

    // Reset clears both fields; blurring empty triggers accessible required error
    await optionsBtn.click();
    await page.locator('#frmEditPass .mdl-menu__item.reset').click();
    await expect(passwordInput).toHaveValue('');
    await expect(repeatInput).toHaveValue('');
    await passwordInput.focus();
    await repeatInput.focus();
    await expect(passError).toBeVisible();
    await expect(passError).toHaveText('Required');
    await expect(passwordInput).toHaveAttribute('aria-invalid', 'true');
    expect(await passwordInput.getAttribute('aria-describedby')).toBe('password-error');
    const blurErrorBorder = await passwordInput.evaluate((el) => getComputedStyle(el).borderTopColor);
    expect(blurErrorBorder).toBe('rgb(198, 40, 40)');

    // 5a. Failed password change shows error notification, stays on editPass, and resets Save button state
    const updatedPassword = `UpdatedPass-${Date.now()}-zY9!`;
    const faultPage = await context.newPage();
    try {
      await faultPage.goto(`/index.php?r=account/editPass/${account.id}`, { waitUntil: 'domcontentloaded' });
      await expect(faultPage.locator('#frmEditPass')).toBeVisible();
      const faultPassInput = faultPage.locator('#frmEditPass input[name="password"]');
      const faultRepeatInput = faultPage.locator('#frmEditPass input[name="password_repeat"]');
      const faultSaveBtn = faultPage.locator('#btnSave');
      await faultPassInput.fill(updatedPassword);
      await faultRepeatInput.fill(updatedPassword);
      await faultRepeatInput.press('Tab');

      await faultPage.route(`**/index.php?r=account/saveEditPass/${account.id}*`, async (route) => {
        await route.fulfill({
          status: 200,
          contentType: 'application/json',
          body: JSON.stringify({
            status: 'ERROR',
            description: 'Synthetic password change failure',
            data: null,
          }),
        });
      }, { times: 1 });

      const failedSavePromise = faultPage.waitForResponse(
        (response) =>
          response.request().method() === 'POST' &&
          new URL(response.url()).searchParams.get('r') === `account/saveEditPass/${account.id}`,
      );
      await faultSaveBtn.click();
      expect((await failedSavePromise).status()).toBe(200);
      await expect(faultPage.locator('#frmEditPass')).toBeVisible();
      await expect(
        faultPage.locator('#toast-container .toast-error .toast-message').filter({
          hasText: 'Synthetic password change failure',
        }),
      ).toBeVisible();
      await expect(faultSaveBtn).toBeEnabled();
      await expect(faultSaveBtn).not.toHaveAttribute('aria-busy', 'true');
      await expect(faultSaveBtn).not.toHaveClass(/is-loading/);
    } finally {
      await faultPage.close();
    }

    // 5b. Submit real password update and verify navigation + decryption + history
    await passwordInput.fill(updatedPassword);
    await repeatInput.fill(updatedPassword);
    await repeatInput.press('Tab');

    const saveResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'POST' &&
        new URL(response.url()).searchParams.get('r') === `account/saveEditPass/${account.id}`,
    );
    const viewAfterSavePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `account/view/${account.id}`,
    );

    const successToast = page.locator('#toast-container .toast-success .toast-message').filter({
      hasText: /^Password updated$/,
    });
    await expect(successToast).toHaveCount(0);
    await saveBtn.click();
    const saveResponse = await saveResponsePromise;
    const submittedFields = new URLSearchParams(saveResponse.request().postData() ?? '');
    for (const field of ['password', 'password_repeat']) {
      const values = submittedFields.getAll(field);
      expect(values.length, `Save POST must contain exactly one ${field} field`).toBe(1);
      const value = values[0] ?? '';
      const decoded = Buffer.from(value, 'base64');
      // CryptPKI accepts a 1024-bit RSA block. Keep field values out of assertion output.
      const isCiphertext = decoded.length === 128 && decoded.toString('base64') === value;
      expect(isCiphertext, `Save POST ${field} must be a base64-encoded RSA block`).toBe(true);
      expect(value === updatedPassword, `Save POST ${field} must not contain the plaintext`).toBe(false);
    }
    expect(saveResponse.status()).toBe(200);
    const saveJson = (await saveResponse.json()) as { status?: string; data?: { itemId?: number; nextAction?: string } };
    expect(saveJson.status).toBe('OK');
    expect(saveJson.data?.itemId).toBe(account.id);
    expect(saveJson.data?.nextAction).toBe('account/view');

    await expect(successToast).toBeVisible();
    expect((await viewAfterSavePromise).status()).toBe(200);
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(account.id));

    // Verify new password decrypts cleanly and Account History contains an entry
    const sk = await page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);
    const viewPassRes = await page.request.get(
      `/index.php?r=account/viewPass/${account.id}/0&sk=${encodeURIComponent(sk)}&isAjax=1`,
    ).catch(() => {
      throw new Error('Password read-back request failed');
    });
    expect(viewPassRes.status()).toBe(200);
    const viewPassJson = (await viewPassRes.json().catch(() => {
      throw new Error('Password read-back returned an invalid JSON response');
    })) as { status?: string; data?: { html?: string } };
    expect(viewPassJson.status).toBe('OK');
    expect(viewPassJson.data?.html?.includes(updatedPassword), 'Changed credential is returned by the independent read').toBe(true);

    await openSeededShell(page, tracker, session);
    await navigateTierBIndex(page, tracker, TIER_B_INDEX_CASES.itemManager);
    const historyGrid = page.locator('#data-table-tblAccountsHistory');
    const historyPanel = historyGrid.locator('xpath=ancestor::*[starts-with(@id,"tabs-")][1]');
    await page.locator(`[data-tab-list] a[href="#${await historyPanel.getAttribute('id')}"]`).click();
    const searchHistoryForm = page.locator('#frmSearchAccountHistory');
    await searchHistoryForm.locator('input[name="search"]').fill(account.name);
    const historySearchRes = page.waitForResponse(
      (response) => response.request().method() === 'GET' && parseActionRoute(response.url()) === 'accountHistoryManager/search',
    );
    await searchHistoryForm.locator('input[name="search"]').press('Enter');
    expect((await historySearchRes).status()).toBe(200);
    const historyRow = historyGrid.locator('tbody tr').filter({ hasText: account.uniquePrefix });
    await expect(historyRow).toHaveCount(1);
    await expect(historyRow.locator('i[title="Modified"]')).toHaveCount(1);

    // 6. Direct-loaded initial state is neutral & Back navigation fallback returns cleanly to account/view/{id}
    await page.goto(`/index.php?r=account/editPass/${account.id}`, { waitUntil: 'domcontentloaded' });
    await expect(page.locator('#frmEditPass')).toBeVisible();
    const directLoadState = await page.evaluate(() => {
      const passInput = document.querySelector('#frmEditPass input[name="password"]') as HTMLElement | null;
      const passWrap = passInput?.closest('.mdl-textfield') ?? null;
      const passError = document.getElementById('password-error');
      return {
        activeId: document.activeElement?.id ?? '',
        invalidClass: passWrap?.classList.contains('is-invalid') ?? false,
        touchedClass: passWrap?.classList.contains('is-touched') ?? false,
        ariaInvalid: passInput?.getAttribute('aria-invalid') ?? null,
        borderColor: passInput ? getComputedStyle(passInput).borderTopColor : '',
        errorHidden: passError ? passError.hasAttribute('hidden') : false,
      };
    });
    expect(directLoadState.invalidClass).toBe(false);
    expect(directLoadState.touchedClass).toBe(false);
    expect(directLoadState.ariaInvalid).toBeNull();
    expect(directLoadState.borderColor).toBe(
      directLoadState.activeId.startsWith('password-') ? 'rgb(57, 73, 171)' : 'rgb(124, 139, 158)',
    );
    expect(directLoadState.borderColor).not.toBe('rgb(198, 40, 40)');
    expect(directLoadState.errorHidden).toBe(true);

    const backNavPromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === `account/view/${account.id}`,
    );
    await page.locator('#btnBack').click();
    expect((await backNavPromise).status()).toBe(200);
    await expect(page.locator('#frmAccount')).toHaveAttribute('data-item-id', String(account.id));

    // 7. Unauthorized access stays blocked for restricted user
    const restrictedTracker = new ActionTracker(isolatedPage.page, isolatedPage.context, { sessionEstablished: false });
    try {
      await loginThroughUi(isolatedPage.page, RESTRICTED_CREDENTIALS);
      const deniedGet = await isolatedPage.page.request.get(`/index.php?r=account/editPass/${account.id}`);
      const deniedBody = await deniedGet.text();
      expect(deniedBody).not.toContain('id="frmEditPass"');

      const restrictedSk = await isolatedPage.page.evaluate(() => (0, eval)('sysPassApp').sk.get() as string);
      const restrictedCsrf = await isolatedPage.page.evaluate(() => (0, eval)('sysPassApp').config.CSRF as string);
      const deniedPost = await isolatedPage.page.request.post(`/index.php?r=account/saveEditPass/${account.id}`, {
        headers: { 'X-CSRF': restrictedCsrf },
        form: {
          password: 'UnauthorizedAttempt#2026!',
          password_repeat: 'UnauthorizedAttempt#2026!',
          sk: restrictedSk,
          isAjax: '1',
        },
      });
      const deniedPostJson = (await deniedPost.json()) as { status?: string };
      expect(deniedPostJson.status).not.toBe('OK');
    } finally {
      restrictedTracker.dispose();
    }
  } finally {
    tracker.dispose();
  }
});

test('Change Password replaces the account view on a marked access denial', async ({
  sessionPage: { page, context, session },
}) => {
  const tracker = new ActionTracker(page, context, { sessionEstablished: false });
  try {
    const account = await createSyntheticAccount(page, tracker, session);
    await page.goto(`/index.php?r=account/view/${account.id}`, { waitUntil: 'domcontentloaded' });

    const content = page.locator('#content');
    const accountForm = content.locator('#frmAccount');
    const toast = page.locator('#toast-container .toast');
    await expect(accountForm).toHaveAttribute('data-item-id', String(account.id));
    await expect(toast).toHaveCount(0);

    const editPassRoute = `account/editPass/${account.id}`;
    await page.route(
      (url) => url.searchParams.get('r') === editPassRoute,
      async (route) => {
        if (route.request().method() !== 'GET') {
          await route.fallback();
          return;
        }
        await route.fulfill({
          status: 403,
          contentType: 'text/html; charset=utf-8',
          headers: { 'X-SysPass-Access-Denied': '1' },
          body: '<section class="sp-access-denied" aria-labelledby="access-denied-title">'
            + '<div role="alert"><h1 id="access-denied-title">Access denied</h1>'
            + '<p>You don’t have permission to access this page.</p></div></section>',
        });
      },
    );

    const deniedResponsePromise = page.waitForResponse(
      (response) =>
        response.request().method() === 'GET' &&
        new URL(response.url()).searchParams.get('r') === editPassRoute,
    );
    await content.locator('.item-actions [data-onclick="account/editPass"]').first().click();
    const deniedResponse = await deniedResponsePromise;
    expect(deniedResponse.status()).toBe(403);
    expect(await deniedResponse.headerValue('X-SysPass-Access-Denied')).toBe('1');

    const denial = content.locator('.sp-access-denied').getByRole('alert');
    await expect(denial.getByRole('heading', { name: 'Access denied' })).toBeVisible();
    await expect(accountForm).toHaveCount(0);
    await expect(page.locator('#frmEditPass')).toHaveCount(0);
    await expect(toast).toHaveCount(0);
  } finally {
    tracker.dispose();
  }
});
