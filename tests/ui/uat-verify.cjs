// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
'use strict';

// Run only against a fresh synthetic verification stack, never the retained UAT database.
const assert = require('node:assert/strict');
const { readFile } = require('node:fs/promises');
const { get } = require('node:https');
const { join } = require('node:path');
const { chromium } = require('playwright');
const { authenticatorCode } = require('./src/authenticator-code.cjs');
const fixture = require('./fixtures/e2e-fixture.json');

async function verificationOrigin(runRoot) {
  // The launcher writes this marker only in a freshly provisioned --verify
  // root. Check the endpoint against that run's certificate before sign-in.
  const origin = (await readFile(join(runRoot, 'verify-origin'), 'utf8')).trim();
  assert(/^https:\/\/127\.0\.0\.1:\d{1,5}$/.test(origin));
  const ca = await readFile(join(runRoot, 'tls/cert.pem'));
  await new Promise((resolve, reject) => {
    const request = get(origin + '/index.php?r=login/index', { ca, timeout: 5000 }, response => {
      response.resume();
      if (response.statusCode === 200) resolve();
      else reject(new Error('Verification instance did not return the sign-in page'));
    });
    request.on('timeout', () => request.destroy(new Error('Verification instance timed out')));
    request.on('error', reject);
  });
  return origin;
}

async function main() {
  let browser;
  let stage = 'fresh stack identity';
  try {
    const origin = await verificationOrigin(process.argv[2]);
    stage = 'browser launch';
    browser = await chromium.launch({
      headless: true,
      executablePath: process.env.SP_UI_CHROMIUM_EXECUTABLE || undefined,
    });
    const context = await browser.newContext({
      ignoreHTTPSErrors: true,
      baseURL: origin,
      locale: 'en-US',
      userAgent: 'sysPass-ui-smoke/1.0 (+https://github.com/nuxsmin/sysPass)',
    });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    stage = 'primary sign-in';
    await page.goto('/index.php?r=login/index&loggedOut=1');
    await page.waitForFunction("typeof sysPassApp !== 'undefined' && sysPassApp.config?.PKI?.AVAILABLE === true");
    await page.locator('#user').fill(fixture.credentials.admin.login);
    await page.locator('#pass').fill(fixture.credentials.admin.password);
    await page.locator('#pass').press('Tab');
    await page.locator('#btnLogin').click();
    await page.waitForURL(/r=login(?:%2F|\/)challenge/);
    await page.locator('input[name=verificationCode]').waitFor();

    stage = 'pending access denial';
    const denied = await page.evaluate(async (id) => (
      await fetch(`/index.php?r=account/view/${id}`, { redirect: 'manual' })
    ).status, fixture.ids.accounts.parent);
    assert.equal(denied, 403);
    const previous = (await context.cookies()).find(cookie => cookie.name === 'PHPSESSID');
    assert(previous);

    stage = 'TOTP sign-in';
    const remaining = 30000 - Date.now() % 30000;
    if (remaining < 3000) await new Promise(resolve => setTimeout(resolve, remaining + 100));
    const code = authenticatorCode(fixture.totpSeed);
    await page.locator('input[name=verificationCode]').fill(code);
    await page.getByRole('button', { name: 'Sign in', exact: true }).click();
    await page.waitForURL(/r=index$/);
    const current = (await context.cookies()).find(cookie => cookie.name === 'PHPSESSID');
    assert(current && current.secure && current.value !== previous.value);
    assert(await page.evaluate(async () => {
      const response = await fetch('/index.php?r=bootstrap/getEnvironment');
      return response.ok && (await response.json()).data?.loggedin === true;
    }));

    stage = 'vault decryption';
    const accountId = fixture.ids.accounts.parent;
    const account = await page.goto(`/index.php?r=account/view/${accountId}`);
    assert(account?.ok());
    await page.locator(`#frmAccount[data-item-id="${accountId}"]`).waitFor();
    await page.locator('#actions-menu-account').click();
    await page.locator('.item-actions [data-onclick="account/viewPass"]').click();
    const password = page.locator('.dialog-pass-text');
    await password.waitFor();
    assert((await password.textContent()) === fixture.content.parentPassword);

    stage = 'logout';
    const logout = await page.goto('/index.php?r=login/logout');
    assert(logout?.ok());
    const signedOut = await page.evaluate(async () => {
      const response = await fetch('/index.php?r=bootstrap/getEnvironment');
      return response.ok && (await response.json()).data?.loggedin === false;
    });
    assert(signedOut);
    await context.close();
    console.log('Synthetic HTTPS TOTP sign-in, access denial, session rotation, vault decryption and logout passed');
  } catch (error) {
    console.error(`Synthetic verification failed at ${stage} (${error.name})`);
    process.exitCode = 1;
  } finally {
    if (browser) await browser.close();
  }
}

main();
