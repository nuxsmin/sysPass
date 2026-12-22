// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import { createRequire } from "node:module";
import test from "node:test";

globalThis.sysPass = {};

const require = createRequire(import.meta.url);
require("../../public/js/app-main.js");

const getActionResponseData = globalThis.sysPass.Main.getActionResponseData;

test("accepts a numeric success status", function () {
    const data = {lang: [], pki_key: "key"};

    assert.equal(getActionResponseData({status: 0, data: data}), data);
});

test("accepts a string success status", function () {
    const data = {lang: [], pki_key: "key"};

    assert.equal(getActionResponseData({status: "OK", data: data}), data);
});

test("accepts an empty-string required value", function () {
    const data = {accpass: ""};

    assert.equal(getActionResponseData({status: 0, data: data}, "accpass"), data);
});

test("rejects error envelopes with null data without throwing", function () {
    assert.doesNotThrow(function () {
        getActionResponseData({status: "ERROR", data: null});
        getActionResponseData({status: 1, data: null});
    });

    assert.equal(getActionResponseData({status: "ERROR", data: null}), undefined);
    assert.equal(getActionResponseData({status: 1, data: null}), undefined);
});

test("rejects non-success statuses", function () {
    const data = {lang: [], pki_key: "key"};

    assert.equal(getActionResponseData({status: "WARNING", data: data}), undefined);
    assert.equal(getActionResponseData({status: 2, data: data}), undefined);
    assert.equal(getActionResponseData({status: 10, data: data}), undefined);
    assert.equal(getActionResponseData({data: data}), undefined);
});

test("rejects invalid envelopes", function () {
    assert.equal(getActionResponseData(null), undefined);
    assert.equal(getActionResponseData(undefined), undefined);
    assert.equal(getActionResponseData([]), undefined);
    assert.equal(getActionResponseData({status: 0}), undefined);
    assert.equal(getActionResponseData({status: 0, data: null}), undefined);
    assert.equal(getActionResponseData({status: 0, data: []}), undefined);
});

test("rejects missing, null and non-string required values", function () {
    assert.equal(getActionResponseData({status: 0, data: {}}, "accpass"), undefined);
    assert.equal(getActionResponseData({status: 0, data: {accpass: null}}, "accpass"), undefined);
    assert.equal(getActionResponseData({status: 0, data: {accpass: 123}}, "accpass"), undefined);
    assert.equal(getActionResponseData({status: 0, data: {accpass: false}}, "accpass"), undefined);
    assert.equal(getActionResponseData({status: 0, data: {accpass: []}}, "accpass"), undefined);
});

async function initializePasswordHandlers({copyFails = false, copyPass, supported = true} = {}) {
    const handlers = {};
    const copied = [];
    const successMessages = [];
    const errorMessages = [];
    const encrypted = [];
    const redirects = [];
    const config = {DEBUG: false, LANG: {45: 'Password Copied into Clipboard', 46: 'Unable to copy to clipboard'}, PKI: {AVAILABLE: true, MAX_SIZE: 100, CRYPTO: {encrypt: value => { encrypted.push(value); return `encrypted:${value}`; }}}, BROWSER: {COOKIES_ENABLED: true}, PLUGINS: [], AUTH: {LOGGEDIN: false}, STATUS: {}};
    Object.assign(config.LANG, {65: 'Unsupported', 83: 'Request failed', 84: 'Check clipboard permissions'});
    const configHandler = new Proxy({getConfig: () => config}, {get: (target, name) => target[name] ?? (() => {})});
    globalThis.window = {location: {pathname: '/index.php', protocol: 'http:', host: 'localhost', href: 'http://localhost/index.php'}};
    globalThis.document = {getElementById: id => id === 'sp-environment'
        ? {textContent: JSON.stringify({lang: config.LANG, locale: 'en_US', loggedin: false, csrf: null, cookies_enabled: true, pki_key: 'test', plugins: []})}
        : {dataset: {pass: 'literal&amp;value'}}};
    globalThis.toastr = {
        success: message => successMessages.push(message),
        error: message => errorMessages.push(message),
        warning() {},
    };
    globalThis.clipboard = {
        isSupported: () => supported,
        copy: value => {
            copied.push(value);
            return copyFails ? Promise.reject(new Error('Clipboard write rejected')) : Promise.resolve();
        },
    };
    const body = {on(event, selector, handler) { handlers[`${event}:${selector}`] = handler; return this; }};
    globalThis.$ = function (target) {
        if (target === 'body') return body;
        if (target === '#container') return {data: () => ''};
        if (target === 'footer') return {length: 0};
        if (target === '#btnBack') return {click(fn) { handlers['click:#btnBack'] = fn; }};
        if (target === '#password') return {val: () => 'literal&amp;value'};
        if (typeof target === 'object' && target !== null) return target;
        return target;
    };
    Object.assign(globalThis.sysPass, {
        Config: () => configHandler,
        Actions: () => ({account: {copyPass}}),
        Triggers: () => ({views: {}, bodyHooks() {}}),
        Util: () => ({decodeEntities: value => value.replace('&amp;', '&'), redirect: url => redirects.push(url)}),
        Requests: () => ({}), // Boot must not dispatch any request.
    });
    const app = globalThis.sysPass.Main();
    await new Promise(resolve => setImmediate(resolve));
    return {app, handlers, copied, encrypted, redirects, successMessages, errorMessages};
}

function copyControl() {
    const attributes = new Map();
    return {
        isConnected: true,
        icon: {textContent: 'content_paste'},
        querySelector() { return this.icon; },
        setAttribute: (name, value) => attributes.set(name, value),
        getAttribute: name => attributes.get(name),
        removeAttribute: name => attributes.delete(name),
    };
}

test('account password copy stays pending through the request and browser write', async () => {
    let respond, finish;
    let requests = 0;
    const {handlers, copied, successMessages, errorMessages} = await initializePasswordHandlers({
        copyPass: () => {
            ++requests;
            return new Promise(resolve => { respond = resolve; });
        },
    });
    window.navigator = {clipboard: {writeText(value) {
        copied.push(value);
        return new Promise(resolve => { finish = resolve; });
    }}};
    const control = copyControl();
    const click = handlers['click:.clip-pass-button'].bind(control);
    assert.equal(requests, 0);
    const pending = click();
    await click();
    assert.equal(requests, 1);
    assert.equal(control.getAttribute('aria-busy'), 'true');
    assert.equal(control.icon.textContent, 'hourglass_empty');
    assert.deepEqual(copied, []);
    respond({status: 'OK', data: {accpass: 'synthetic&amp;\nvalue'}});
    await new Promise(resolve => setImmediate(resolve));
    await click();
    assert.equal(requests, 1);
    assert.deepEqual(copied, ['synthetic&amp;\nvalue']);
    assert.deepEqual(successMessages, []);
    finish();
    await pending;
    assert.equal(control.getAttribute('aria-busy'), undefined);
    assert.equal(control.icon.textContent, 'content_paste');
    assert.deepEqual(successMessages, ['Password Copied into Clipboard']);
    assert.deepEqual(errorMessages, []);
});

test('account password copy rejects failures before any clipboard access and permits retry', async () => {
    const data = {accpass: 'synthetic'};
    for (const response of [
        {status: 'ERROR', data, description: 'untrusted'},
        {status: 2, data}, {status: 10, data}, null, {status: 'OK', data: {accpass: 123}},
        {status: 0, data: {}}, undefined,
    ]) {
        let requests = 0;
        const {handlers, successMessages, errorMessages} = await initializePasswordHandlers({
            copyPass: async () => {
                if (++requests > 1) return {status: 0, data};
                if (response === undefined) throw new Error('network');
                return response;
            },
        });
        let accesses = 0;
        window.navigator = {get clipboard() { ++accesses; return {writeText: async () => {}}; }};
        const control = copyControl();
        const click = handlers['click:.clip-pass-button'].bind(control);
        await click();
        assert.equal(accesses, 0);
        assert.deepEqual(successMessages, []);
        assert.deepEqual(errorMessages, ['Request failed']);
        assert.equal(control.getAttribute('aria-busy'), undefined);
        await click();
        assert.equal(requests, 2);
        assert.equal(successMessages.length, 1);
    }
});

test('account password copy handles unavailable clipboard and lost activation after a delayed response', async () => {
    for (const api of [undefined, {}, {writeText() { throw new Error('blocked'); }},
        {writeText: async () => { throw new DOMException('activation expired', 'NotAllowedError'); }}]) {
        const {handlers, successMessages, errorMessages} = await initializePasswordHandlers({
            supported: api !== undefined,
            copyPass: async () => {
                await new Promise(resolve => setImmediate(resolve));
                return {status: 'OK', data: {accpass: 'synthetic'}};
            },
        });
        window.navigator = {clipboard: api};
        const control = copyControl();
        await handlers['click:.clip-pass-button'].call(control);
        assert.equal(control.getAttribute('aria-busy'), undefined);
        assert.deepEqual(successMessages, []);
        assert.deepEqual(errorMessages, [api?.writeText ? 'Check clipboard permissions' : 'Unsupported']);
    }
});

test('account password copy discards a late success after the control leaves the page', async () => {
    const {handlers, successMessages, errorMessages} = await initializePasswordHandlers({
        copyPass: async () => ({status: 'OK', data: {accpass: 'synthetic'}}),
    });
    let writes = 0;
    window.navigator = {clipboard: {writeText: async () => ++writes}};
    const control = copyControl();
    const pending = handlers['click:.clip-pass-button'].call(control);
    control.isConnected = false;
    await pending;
    assert.equal(writes, 0);
    assert.deepEqual(successMessages, []);
    assert.deepEqual(errorMessages, []);
    assert.equal(control.getAttribute('aria-busy'), undefined);
});

test('late clipboard completion cannot report success on a different screen', async () => {
    let finish;
    const {app, handlers, successMessages, errorMessages} = await initializePasswordHandlers({
        copyPass: async () => ({status: 'OK', data: {accpass: 'synthetic'}}),
    });
    window.navigator = {clipboard: {writeText: () => new Promise(resolve => { finish = resolve; })}};
    const control = copyControl();
    const pending = handlers['click:.clip-pass-button'].call(control);
    await new Promise(resolve => setImmediate(resolve));
    app.cancelPasswordCopies();
    finish();
    await pending;
    assert.deepEqual(successMessages, []);
    assert.deepEqual(errorMessages, []);
    assert.equal(control.getAttribute('aria-busy'), undefined);
});

test('late clipboard response is ignored even on remount of the same control', async () => {
    let respond, aborts = 0;
    const request = new Promise(resolve => { respond = resolve; });
    request.abort = () => ++aborts;
    const {app, handlers, errorMessages} = await initializePasswordHandlers({copyPass: () => request});
    const control = copyControl();
    const pending = handlers['click:.clip-pass-button'].call(control);
    app.cancelPasswordCopies();
    assert.equal(aborts, 1);
    assert.equal(control.getAttribute('aria-busy'), undefined);
    respond({status: 'OK', data: {accpass: 'synthetic'}});
    await pending;
    assert.deepEqual(errorMessages, []);
});

test('Enter submits a no-PKI password field without encrypting its value', async function () {
    const {handlers, encrypted} = await initializePasswordHandlers();
    let submissions = 0;
    let prevented = false;
    let value = 'synthetic-password';
    let encryptedLength;
    const field = {
        hasClass: name => name === 'passwordfield__no-pki',
        closest: () => [{requestSubmit: () => submissions++}],
        val(next) { if (next !== undefined) value = next; return value; },
        attr(_name, next) { if (next !== undefined) encryptedLength = next; return encryptedLength; },
    };
    handlers['keypress::input[type=password]'].call(field, {keyCode: 13, preventDefault() { prevented = true; }});
    assert.equal(prevented, true);
    assert.equal(submissions, 1);
    assert.equal(value, 'synthetic-password');
    assert.deepEqual(encrypted, []);
});

test('Enter encrypts a PKI password before submitting its form', async function () {
    const {handlers} = await initializePasswordHandlers();
    let submissions = 0;
    let value = 'synthetic-password';
    let encryptedLength;
    const field = {
        hasClass: () => false,
        closest: () => [{requestSubmit: () => submissions++}],
        val(next) { if (next !== undefined) value = next; return value; },
        attr(_name, next) { if (next !== undefined) encryptedLength = next; return encryptedLength; },
    };
    handlers['keypress::input[type=password]'].call(field, {keyCode: 13, preventDefault() {}});
    assert.equal(value, 'encrypted:synthetic-password');
    assert.equal(submissions, 1);
});

test('copying an input preserves literal HTML entity text', async function () {
    const {handlers, copied, successMessages} = await initializePasswordHandlers();
    handlers['click:.clip-pass-icon'].call({dataset: {clipboardTarget: '#password'}});
    await Promise.resolve();
    assert.deepEqual(copied, ['literal&amp;value']);
    assert.deepEqual(successMessages, ['Password Copied into Clipboard']);
});

test('public password copy shows the clipboard history note only on success', async function () {
    const clipboardHistoryNote = 'Your device may retain the password in clipboard history.';
    for (const copyFails of [false, true]) {
        const {handlers, copied, successMessages, errorMessages} = await initializePasswordHandlers({copyFails});
        assert.deepEqual(successMessages, []);
        handlers['click:.clip-pass-icon'].call({dataset: {clipboardTarget: '#password', clipboardHistoryNote}});
        await Promise.resolve();

        assert.deepEqual(copied, ['literal&amp;value']);
        assert.deepEqual(successMessages, copyFails ? [] : [`Password Copied into Clipboard. ${clipboardHistoryNote}`]);
        assert.deepEqual(errorMessages, copyFails ? ['Unable to copy to clipboard'] : []);
    }
});

test('copying a password field preserves literal HTML entity text', async function () {
    const {handlers, copied} = await initializePasswordHandlers();
    handlers['click:.clip-pass-field'].call({dataset: {clipboardTarget: 'password'}});
    assert.deepEqual(copied, ['literal&amp;value']);
});

test('#btnBack redirects to index.php outside account editPass view', async function () {
    const {handlers, redirects} = await initializePasswordHandlers();
    const backBtn = {
        closest: () => ({find: () => ({length: 0})}),
    };
    handlers['click:#btnBack'].call(backBtn);
    assert.deepEqual(redirects, ['index.php']);
});

test('#btnBack does not redirect to index.php when inside editPass view', async function () {
    const {handlers, redirects} = await initializePasswordHandlers();
    const backBtn = {
        closest: sel => sel === '.sp-account-page'
            ? {find: findSel => ({length: findSel === '#frmEditPass[data-item-id]' ? 1 : 0})}
            : {find: () => ({length: 0})},
    };
    handlers['click:#btnBack'].call(backBtn);
    assert.deepEqual(redirects, []);
});
