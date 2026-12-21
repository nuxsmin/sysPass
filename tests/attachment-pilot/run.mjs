// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from 'node:assert/strict';
import { readFile } from 'node:fs/promises';
import { gzipSync } from 'node:zlib';
import { build } from 'esbuild';
import { minify } from 'terser';
import { chromium } from 'playwright-core';

const origin = 'https://pilot.invalid';
const direct = '/index.php?r=account/view/7';
const fragment = '/index.php?r=account/viewFragment/7';
const list = '/index.php?r=accountFile/list/7';
const unknown = '/index.php?r=unknown/7';
const hostile = '<img src=x onerror="window.injected=true"> & <em>name</em>';
const escaped = hostile.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;');
const assets = new Map([
    ['/jquery.js', await readFile('public/vendor/js/jquery-3.3.1.min.js')],
    ['/material.js', await readFile('app/modules/web/themes/material-blue/js/material.min.js')]
]);

function fixture(kind) {
    const marker = {
        stimulus: 'data-controller="account-view"',
        native: 'data-sp-view="account-view"',
        envelope: ''
    }[kind];
    const action = kind === 'stimulus' ? 'data-action="click->account-view#reveal"' : '';
    const html = `<section ${marker}>
        <h1 id="title">Account Details</h1>
        <form id="frmAccount" data-onsubmit="account/save" data-item-id="7" data-action-route="">
            <strong>${escaped}</strong>
            <div id="list-account-files" data-action-route="accountFile/list" data-item-id="7"></div>
            <button type="button" class="mdl-js-button" id="reveal" ${action}>Reveal</button>
        </form>
        <dialog><output></output><button type="button">Close</button></dialog>
    </section>`;
    return {
        page: content => `<!doctype html><meta charset="utf-8">
            <script defer src="/jquery.js"></script><script defer src="/material.js"></script>
            <script defer src="/pilot.js"></script>
            <button id="navigate">Account</button><button id="leave">Away</button>
            <main id="content">${content ? html : ''}</main>`,
        response: { status: 'OK', data: { renderedMarkup: html },
            ...(kind === 'envelope' ? { binder: 'account-view' } : {}) }
    };
}

async function exercise(browser, kind, bundle, mode) {
    const page = await browser.newPage();
    page.setDefaultTimeout(4000);
    const errors = [];
    const requests = [];
    const { page: documentBody, response } = fixture(kind);
    let next = response;
    page.on('pageerror', error => errors.push(error.message));
    page.on('console', message => {
        if (message.type() === 'error') errors.push(message.text());
    });
    await page.addInitScript(() => {
        window.events = [];
        window.upgrades = 0;
        document.addEventListener('mdl-componentupgraded', event => {
            if (event.target.id === 'reveal') window.upgrades++;
        });
        for (const name of ['connected', 'disconnected', 'revealed', 'rejected', 'securitypolicyviolation']) {
            document.addEventListener(name, () => events.push(name));
        }
    });
    await page.route('**/*', route => {
        const url = new URL(route.request().url());
        const path = url.pathname + url.search;
        requests.push(path);
        if (url.origin === origin) {
            if ([direct, unknown, '/'].includes(path)) {
                const body = documentBody(path !== '/');
                return route.fulfill({ contentType: 'text/html', body: path === unknown ?
                    body.replaceAll('account-view', 'constructor') : body,
                    headers: { 'Content-Security-Policy': "default-src 'none'; script-src 'self'; connect-src 'self'" } });
            }
            if (assets.has(path) || path === '/pilot.js') {
                return route.fulfill({ contentType: 'application/javascript', body: assets.get(path) ?? bundle });
            }
            if (path === fragment) return route.fulfill({ json: next });
            if (path === list) return route.fulfill({ json: { name: hostile } });
        }
        errors.push('Unexpected request');
        return route.abort();
    });

    await page.goto(origin + (mode === 'direct' ? direct : '/'));
    if (mode === 'shell') await page.click('#navigate');
    for (let i = 0; i < 4; i++) {
        await page.waitForFunction(text =>
            document.querySelector('#list-account-files')?.textContent === text, hostile);
        assert.equal(await page.textContent('#frmAccount strong'), hostile);
        assert.equal(await page.locator('#content img, #content em').count(), 0);
        assert.ok(await page.evaluate(() => !window.injected && !!document.querySelector('#reveal').MaterialButton));
        assert.equal(requests.filter(path => path === list).length, i + 1);
        assert.equal(await page.evaluate(() => window.upgrades), i + 1);

        await page.click('#reveal');
        await page.waitForSelector('dialog[open]');
        if (i % 2) await page.keyboard.press('Escape');
        else await page.click('dialog button');
        await page.waitForFunction(() => !document.querySelector('dialog').open && !document.querySelector('output').textContent);
        await page.click('#reveal');
        const old = await page.locator('section').elementHandle();
        assert.ok(await old.evaluate(root => {
            root.addEventListener('mdl-componentdowngraded', () => { root.dataset.downgraded = 'yes'; });
            return root.querySelector('dialog').open && !!root.querySelector('output').textContent;
        }));
        // Simulate a shell departure while modal input is trapped.
        await page.evaluate(id => document.getElementById(id).click(), i === 3 ? 'leave' : 'navigate');
        await page.waitForFunction(root => !root.isConnected, old);
        assert.ok(await old.evaluate(root => {
            const button = root.querySelector('#reveal');
            button.click();
            return !root.querySelector('dialog').open && !root.querySelector('output').textContent &&
                !button.dataset.upgraded.includes('MaterialButton') && root.dataset.downgraded === 'yes';
        }));
        await old.dispose();
    }
    assert.equal(requests.filter(path => path === fragment).length, mode === 'shell' ? 4 : 3);
    const expected = Array(4).fill(['connected', 'revealed', 'revealed', 'disconnected']).flat();
    for (const invalid of [{ status: 'OK', data: { html: hostile } },
        { ...response, status: 'ERROR' },
        { ...response, data: { renderedMarkup: response.data.renderedMarkup.repeat(2) } },
        { ...response, binder: 'constructor', data: {
            renderedMarkup: response.data.renderedMarkup.replaceAll('account-view', 'constructor')
        } }]) {
        next = invalid;
        await page.click('#navigate');
        expected.push('rejected');
        await page.waitForFunction(length => events.length >= length, expected.length);
        assert.equal(await page.locator('#content > *').count(), 0);
    }
    assert.deepEqual(await page.evaluate(() => events), expected);
    await page.goto(origin + unknown);
    assert.deepEqual(await page.evaluate(() => events), ['rejected']);
    assert.deepEqual(errors, []);
    await page.close();
    console.log(kind, mode, 'passed');
}

const browser = await chromium.launch({ executablePath: process.env.CHROMIUM || undefined });
try {
    console.log('Chromium', browser.version());
    for (const kind of ['envelope', 'stimulus', 'native']) {
        const { outputFiles } = await build({ entryPoints: ['tests/attachment-pilot/shell.mjs'],
            alias: { adapter: './tests/attachment-pilot/' + kind + '.mjs' },
            bundle: true, write: false, format: 'iife', target: 'es2020' });
        const { code } = await minify(outputFiles[0].text, { compress: true, mangle: true });
        console.log(kind, Buffer.byteLength(code), 'bytes minified,', gzipSync(code, { level: 9 }).length, 'gzip');
        for (const mode of ['direct', 'shell']) await exercise(browser, kind, code, mode);
    }
} finally {
    await browser.close();
}
