// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from "node:assert/strict";
import {createRequire} from "node:module";
import test from "node:test";
import {setupAccountView} from "../../public/js/views/account-view.mjs";

globalThis.sysPass = {};
const require = createRequire(import.meta.url);
require("../../public/js/app-util.js");
require("../../public/js/app-requests.js");

function target() {
    const handlers = new Map();
    return {
        handlers,
        length: 1,
        on(event, handler) { handlers.set(event, handler); },
        off(event, handler) {
            if (handlers.get(event) === handler) handlers.delete(event);
        }
    };
}

test("leaving Edit cancels only outstanding uploads and ignores late replies except session expiry", () => {
    const calls = [];
    const messages = [];
    const input = target();
    const drop = {
        ...target(),
        data: key => key === "item-id" ? 42 : "accountFile/upload",
        parent: () => ({find: () => null})
    };
    const root = {
        isConnected: true,
        querySelectorAll: () => [],
        find(selector) {
            if (selector === "#drop-account-files") return drop;
            if (selector === "#list-account-files") return {length: 1};
            return {off() {}, bootstrapMaterialDatePicker() {}};
        }
    };
    globalThis.window = {File: true, FileList: true, FileReader: true};
    globalThis.componentHandler = {upgradeElements() {}, downgradeElements() {}};
    globalThis.$ = selector => selector === "#fileUploadForm" ? {hide() {}, find: () => input} : root;
    $.ajax = config => {
        const xhr = {
            config,
            aborted: false,
            always(handler) { this.finish = handler; },
            abort() { this.aborted = true; this.finish(); }
        };
        calls.push(xhr);
        return xhr;
    };
    let lists = 0;
    let logouts = 0;
    const log = {info() {}, error() {}};
    globalThis.sysPassApp = {
        log,
        util: sysPass.Util(log),
        sk: {get: () => "fixture"},
        triggers: {views: {common() {}}},
        actions: {
            ajaxUrl: {entrypoint: "index.php"},
            account: {listFiles: () => lists++, clearReveal() {}},
            main: {logout: () => logouts++}
        },
        msg: {out: data => messages.push(data.description), error: text => messages.push(text)},
        config: {APP_ROOT: "/", FILES: {MAX_SIZE: 100, ACCOUNT_ALLOWED_MIME: ["text/plain"]}}
    };
    sysPassApp.requests = sysPass.Requests(sysPassApp);
    const unmount = setupAccountView(root);
    const file = {type: "text/plain", size: 12};
    input.handlers.get("change").call({files: [file, file, file, file, file]});
    assert.equal(calls.length, 5);
    assert.equal(calls[0].config.url, "/index.php?r=accountFile/upload/42");
    calls[0].config.success({status: "OK", description: "saved"});
    calls[0].finish();
    calls[1].config.error({status: 500, responseJSON: {description: "failed"}}, "error");
    calls[1].finish();
    assert.equal(lists, 2);
    assert.deepEqual(messages, ["saved", "failed"]);

    unmount();
    assert.deepEqual(calls.map(xhr => xhr.aborted), [false, false, true, true, true]);
    assert.equal(input.handlers.size, 0);
    assert.equal(drop.handlers.size, 0);
    calls[2].config.success({status: "OK", description: "late"});
    calls[3].config.error({status: 500, responseJSON: {description: "late error"}}, "error");
    assert.equal(lists, 2);
    assert.deepEqual(messages, ["saved", "failed"]);
    calls[4].config.success({status: 10});
    assert.equal(logouts, 1);
});
