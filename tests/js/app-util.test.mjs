// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from "node:assert/strict";
import { File } from "node:buffer";
import { createRequire } from "node:module";
import test from "node:test";

globalThis.sysPass = {};

const require = createRequire(import.meta.url);
require("../../public/js/app-util.js");

const util = globalThis.sysPass.Util({
    debug: function () {},
    info: function () {},
    error: function () {}
});

test("getUrl omits null, undefined and empty array segments", function () {
    assert.equal(util.getUrl("index.php", {r: ["account/view", null]}), "index.php?r=account/view");
    assert.equal(util.getUrl("index.php", {r: ["account/view", undefined]}), "index.php?r=account/view");
    assert.equal(util.getUrl("index.php", {r: ["account/view", ""]}), "index.php?r=account/view");
});

test("getUrl omits an absent trailing item id", function () {
    assert.equal(
        util.getUrl("index.php", {r: ["account/saveDelete", undefined]}),
        "index.php?r=account/saveDelete"
    );
});

test("getUrl joins multiple array segments", function () {
    assert.equal(
        util.getUrl("index.php", {r: ["account/viewHistory", 12, 34]}),
        "index.php?r=account/viewHistory/12/34"
    );
});

test("getUrl preserves a numeric zero segment", function () {
    assert.equal(util.getUrl("index.php", {r: ["account/view", 0]}), "index.php?r=account/view/0");
    assert.equal(util.getUrl("index.php", {r: ["account/view", "0"]}), "index.php?r=account/view/0");
});

test("getUrl trims trailing slashes from a scalar route", function () {
    assert.equal(util.getUrl("index.php", {r: "account/view/"}), "index.php?r=account/view");
    assert.equal(util.getUrl("index.php", {r: "account/view///"}), "index.php?r=account/view");
});

test("getUrl produces no trailing slash for a scalar route without an id", function () {
    assert.equal(
        util.getUrl("index.php", {r: util.buildRoute(["account/view", undefined])}),
        "index.php?r=account/view"
    );
});

test("getUrl returns the base URL when parts are null or undefined", function () {
    assert.equal(util.getUrl("index.php", null), "index.php");
    assert.equal(util.getUrl("index.php", undefined), "index.php");
});

test("buildRoute joins valid segments", function () {
    assert.equal(util.buildRoute(["account/view", 12]), "account/view/12");
    assert.equal(util.buildRoute(["account/view"]), "account/view");
});

test("buildRoute preserves a numeric zero segment", function () {
    assert.equal(util.buildRoute(["account/view", 0]), "account/view/0");
    assert.equal(util.buildRoute(["account/view", "0"]), "account/view/0");
});

test("buildRoute omits absent trailing segments", function () {
    assert.equal(util.buildRoute(["account/saveDelete", undefined]), "account/saveDelete");
    assert.equal(util.buildRoute(["account/saveDelete", null]), "account/saveDelete");
    assert.equal(util.buildRoute(["account/saveDelete", ""]), "account/saveDelete");
    assert.equal(util.buildRoute(["account/view", null, undefined]), "account/view");
});

test("buildRoute rejects an empty middle segment", function () {
    assert.throws(function () {
        util.buildRoute(["account/view", null, 12]);
    }, /malformed route/i);

    assert.throws(function () {
        util.buildRoute(["account/view", "", 12]);
    }, /malformed route/i);
});

test("buildRoute rejects a malformed route", function () {
    assert.throws(function () {
        util.buildRoute([]);
    }, /malformed route/i);

    assert.throws(function () {
        util.buildRoute([undefined]);
    }, /malformed route/i);

    assert.throws(function () {
        util.buildRoute(["account/view", "bad segment", 12]);
    }, /malformed route/i);

    assert.throws(function () {
        util.buildRoute(["account/view", "bad?id", 12]);
    }, /malformed route/i);
});

function setupFileUploadTest(staged = false) {
    const calls = [];
    const okMessages = [];
    const errorMessages = [];
    const warnMessages = [];
    let logoutCalls = 0;
    let doneCalls = 0;

    const handlers = {};
    const dropClasses = new Set();
    const dropAttrs = {};
    const statusClasses = new Set();
    const statusAttrs = { hidden: "hidden", "data-uploading-text": "Uploading files..." };
    let statusText = "";
    let inputVal = "C:\\fakepath\\note.txt";
    let inputClickCount = 0;

    const statusEl = {
        length: 1,
        attr: function (name, value) {
            if (arguments.length === 1) {
                return statusAttrs[name];
            }
            statusAttrs[name] = value;
            return this;
        },
        removeAttr: function (name) {
            delete statusAttrs[name];
            return this;
        },
        text: function (value) {
            if (arguments.length === 0) {
                return statusText;
            }
            statusText = value;
            return this;
        },
        addClass: function (name) {
            statusClasses.add(name);
            return this;
        },
        removeClass: function (name) {
            statusClasses.delete(name);
            return this;
        }
    };

    const inputEl = {
        on: function (event, cb) {
            handlers["input:" + event] = cb;
            return this;
        },
        click: function () {
            inputClickCount += 1;
        },
        val: function (value) {
            if (arguments.length === 0) {
                return inputVal;
            }
            inputVal = value;
            return this;
        }
    };
    const formEl = {
        hide: function () {
            return this;
        },
        find: function () {
            return inputEl;
        }
    };
    const dropEl = {
        parent: function () { return this; },
        data: function (key) {
            return key === "item-id" ? 42 : undefined;
        },
        on: function (event, cb) {
            event.split(/\s+/).forEach(function (ev) {
                handlers["drop:" + ev] = cb;
            });
            return this;
        },
        addClass: function (name) {
            dropClasses.add(name);
            return this;
        },
        removeClass: function (name) {
            dropClasses.delete(name);
            return this;
        },
        attr: function (name, value) {
            if (arguments.length === 1) {
                return dropAttrs[name];
            }
            dropAttrs[name] = value;
            return this;
        },
        removeAttr: function (name) {
            delete dropAttrs[name];
            return this;
        },
        find: function (selector) {
            if (selector === ".sp-file-upload-status") {
                return statusEl;
            }
            return { length: 0 };
        }
    };

    globalThis.window = { File: function () {}, FileList: function () {}, FileReader: function () {} };
    globalThis.$ = function (selector) {
        if (selector === "#fileUploadForm") {
            return formEl;
        }
        return dropEl;
    };
    globalThis.$.extend = Object.assign;

    globalThis.sysPassApp = {
        sk: {
            get: function () {
                return "test-sk";
            }
        },
        requests: {
            getRequestOpts: function () {
                return {};
            },
            getActionCall: function (opts, callback, callbackError) {
                const call = { opts: opts, callback: callback, callbackError: callbackError };
                calls.push(call);
                return { always: function (handler) { call.always = handler; } };
            }
        },
        actions: {
            main: {
                logout: function () {
                    logoutCalls += 1;
                }
            }
        },
        msg: {
            ok: function (message) {
                okMessages.push(message);
            },
            error: function (message) {
                errorMessages.push(message);
            },
            warn: function (message) {
                warnMessages.push(message);
            },
            out: function (data) {
                if (typeof data === "object" && data !== null) {
                    let description = data.description;
                    if (data.messages !== undefined && data.messages.length > 0) {
                        description = description + "<br>" + data.messages.join("<br>");
                    }
                    switch (data.status) {
                        case 0:
                            this.ok(description);
                            break;
                        case 1:
                            this.error(description);
                            break;
                        case 2:
                            this.warn(description);
                            break;
                        case 10:
                            globalThis.sysPassApp.actions.main.logout();
                            break;
                        default:
                            this.error(description);
                    }
                }
            }
        },
        config: {
            FILES: {
                MAX_SIZE: 1000
            },
            LANG: {
                1: "There was an error",
                17: "Too many files",
                18: "File too large",
                19: "Invalid mime",
                83: "Could not confirm the upload of ‘{0}’. It may already be saved."
            }
        }
    };

    const upload = util.fileUpload(dropEl, staged);
    upload.url = "/index.php?r=accountFile/upload/42";
    upload.allowedMime = ["text/plain"];
    upload.requestDoneAction = function () {
        doneCalls += 1;
    };

    const triggerUpload = function () {
        handlers["input:change"].call({
            files: [{ name: "note.txt", size: 12, type: "text/plain" }]
        });
    };

    return {
        upload,
        handlers,
        dropClasses,
        dropAttrs,
        statusAttrs,
        getStatusText: () => statusText,
        getInputVal: () => inputVal,
        getInputClickCount: () => inputClickCount,
        triggerUpload,
        calls,
        okMessages,
        errorMessages,
        warnMessages,
        getLogoutCalls: () => logoutCalls,
        getDoneCalls: () => doneCalls
    };
}

test("immediate uploads keep unconfirmed feedback specific to each file while siblings finish", function () {
    const ctx = setupFileUploadTest();
    const name = "Café <b> & $&.txt";
    ctx.handlers["input:change"].call({ files: [name, "other.txt"].map(name => ({
        name, size: 12, type: "text/plain"
    })) });
    const [first, second] = ctx.calls;
    assert.equal(first.opts.errorFallback, "Could not confirm the upload of ‘Café <b> & $&.txt’. It may already be saved.");
    assert.equal(second.opts.errorFallback, "Could not confirm the upload of ‘other.txt’. It may already be saved.");
    first.always();
    assert.equal(ctx.dropAttrs["aria-busy"], "true");
    assert.equal(ctx.getDoneCalls(), 0);
    second.callback({status: 0, description: "File saved"});
    second.always();
    assert.equal(ctx.getDoneCalls(), 1);
    assert.equal(ctx.dropAttrs["aria-busy"], undefined);
    assert.equal(ctx.calls.length, 2);
});

test("staged fileUpload sends only on explicit execution and consumes the selection", function () {
    const ctx = setupFileUploadTest(true);
    let selected;
    ctx.upload.selectionAction = files => { selected = files; };
    ctx.upload.beforeSendAction = () => ctx.upload.setRequestData({ csvDelimiter: "|" });

    ctx.triggerUpload();
    assert.equal(ctx.calls.length, 0);
    assert.deepEqual(selected.map(file => file.name), ["note.txt"]);

    ctx.upload.start();
    ctx.upload.start();
    assert.equal(ctx.calls.length, 1);
    assert.equal(ctx.calls[0].opts.data.get("csvDelimiter"), "|");
    ctx.calls[0].always();
    ctx.upload.start();
    assert.equal(ctx.calls.length, 1);
    assert.deepEqual(selected, []);
});

test("staged fileUpload preserves valid files in a mixed selection and honors configuration gating", function () {
    const ctx = setupFileUploadTest(true);
    const rejected = [];
    let configured = false;
    ctx.upload.validationErrorAction = (file, message) => rejected.push([file.name, message]);
    ctx.upload.beforeSendAction = () => configured;

    ctx.handlers["input:change"].call({ files: [
        new File(["sample"], "accounts.csv", { type: "text/plain" }),
        { name: "large.csv", size: 1000001, type: "text/plain" },
        { name: "<image>.png", size: 12, type: "image/png" },
        new File(["<sample/>"], "detected-on-server.xml")
    ] });
    ctx.handlers["input:change"].call({ files: [] });
    ctx.upload.start();
    assert.equal(ctx.calls.length, 0);
    assert.deepEqual(rejected.map(([name]) => name), ["large.csv", "<image>.png"]);

    configured = true;
    ctx.upload.start();
    assert.equal(ctx.calls.length, 2);
    assert.equal(ctx.calls[0].opts.data.get("inFile").name, "accounts.csv");
    assert.equal(ctx.calls[1].opts.data.get("inFile").name, "detected-on-server.xml");
    ctx.calls.forEach(call => call.always());
});

test("fileUpload sendFile handles OK by reloading and displaying ok message", function () {
    const ctx = setupFileUploadTest();
    ctx.triggerUpload();
    assert.equal(ctx.calls.length, 1);

    ctx.calls[0].callback({ status: 0, description: "File saved", messages: [] });
    assert.equal(ctx.getDoneCalls(), 1);
    assert.deepEqual(ctx.okMessages, ["File saved"]);
    assert.deepEqual(ctx.errorMessages, []);
    assert.deepEqual(ctx.warnMessages, []);
});

test("staged fileUpload forwards a structured rejection and keeps a missing response indeterminate", function () {
    const ctx = setupFileUploadTest(true);
    const results = [];
    ctx.upload.resultAction = (file, response) => results.push([file.name, response]);
    const rejection = { status: 1, description: "Invalid file", data: "Check the selected format" };

    ctx.triggerUpload();
    ctx.upload.start();
    assert.equal(ctx.calls[0].opts.useStructuredErrors, true);
    assert.equal(ctx.calls[0].opts.errorFallback, undefined);
    ctx.calls[0].callbackError(rejection);
    ctx.calls[0].always();
    ctx.triggerUpload();
    ctx.upload.start();
    ctx.calls[1].callbackError();
    ctx.calls[1].always();

    assert.deepEqual(results, [["note.txt", rejection], ["note.txt", undefined]]);
});

test("fileUpload sendFile handles ERROR without running requestDoneAction", function () {
    const ctx = setupFileUploadTest();
    ctx.triggerUpload();
    assert.equal(ctx.calls.length, 1);

    ctx.calls[0].callback({ status: 1, description: "Upload error", messages: ["Detail A"] });
    assert.equal(ctx.getDoneCalls(), 0);
    assert.deepEqual(ctx.okMessages, []);
    assert.deepEqual(ctx.errorMessages, ["Upload error<br>Detail A"]);
    assert.deepEqual(ctx.warnMessages, []);
});

test("fileUpload sendFile handles WARNING as warning without running requestDoneAction", function () {
    const ctx = setupFileUploadTest();
    ctx.triggerUpload();
    assert.equal(ctx.calls.length, 1);

    ctx.calls[0].callback({ status: 2, description: "Upload warning", messages: [] });
    assert.equal(ctx.getDoneCalls(), 0);
    assert.deepEqual(ctx.okMessages, []);
    assert.deepEqual(ctx.errorMessages, []);
    assert.deepEqual(ctx.warnMessages, ["Upload warning"]);
});

test("fileUpload sendFile handles status 10 by calling actions.main.logout", function () {
    const ctx = setupFileUploadTest();
    ctx.triggerUpload();
    assert.equal(ctx.calls.length, 1);

    ctx.calls[0].callback({ status: 10, description: "Session expired" });
    assert.equal(ctx.getDoneCalls(), 0);
    assert.equal(ctx.getLogoutCalls(), 1);
    assert.deepEqual(ctx.okMessages, []);
    assert.deepEqual(ctx.errorMessages, []);
    assert.deepEqual(ctx.warnMessages, []);
});

test("fileUpload activates file picker on Enter and Space keyboard events", function () {
    const ctx = setupFileUploadTest();
    assert.equal(typeof ctx.handlers["drop:keydown"], "function");

    let enterPrevented = false;
    ctx.handlers["drop:keydown"]({
        key: "Enter",
        preventDefault: function () { enterPrevented = true; }
    });
    assert.equal(enterPrevented, true);
    assert.equal(ctx.getInputClickCount(), 1);

    let spacePrevented = false;
    ctx.handlers["drop:keydown"]({
        key: " ",
        preventDefault: function () { spacePrevented = true; }
    });
    assert.equal(spacePrevented, true);
    assert.equal(ctx.getInputClickCount(), 2);

    let tabPrevented = false;
    ctx.handlers["drop:keydown"]({
        key: "Tab",
        preventDefault: function () { tabPrevented = true; }
    });
    assert.equal(tabPrevented, false);
    assert.equal(ctx.getInputClickCount(), 2);
});

test("fileUpload tracks dragenter, dragleave, and drop states cleanly", function () {
    const ctx = setupFileUploadTest();
    const makeEvent = function (files) {
        return {
            stopPropagation: function () {},
            preventDefault: function () {},
            originalEvent: files ? { dataTransfer: { files: files } } : undefined
        };
    };

    ctx.handlers["drop:dragenter"](makeEvent());
    ctx.handlers["drop:dragenter"](makeEvent());
    assert.equal(ctx.dropClasses.has("is-dragover"), true);

    ctx.handlers["drop:dragleave"](makeEvent());
    assert.equal(ctx.dropClasses.has("is-dragover"), true);

    ctx.handlers["drop:dragleave"](makeEvent());
    assert.equal(ctx.dropClasses.has("is-dragover"), false);

    ctx.handlers["drop:dragover"](makeEvent());
    assert.equal(ctx.dropClasses.has("is-dragover"), true);

    ctx.handlers["drop:drop"](makeEvent([{ name: "drop.txt", size: 10, type: "text/plain" }]));
    assert.equal(ctx.dropClasses.has("is-dragover"), false);
    assert.equal(ctx.calls.length, 1);
});

test("fileUpload resets input value and clears uploading busy state on completion or failure", function () {
    const ctx = setupFileUploadTest();
    ctx.triggerUpload();

    assert.equal(ctx.getInputVal(), "");
    assert.equal(ctx.dropClasses.has("is-uploading"), true);
    assert.equal(ctx.dropAttrs["aria-busy"], "true");
    assert.equal(ctx.getStatusText(), "Uploading files...");
    assert.equal(ctx.statusAttrs.hidden, undefined);

    assert.equal(ctx.calls[0].callbackError, undefined);
    assert.equal(typeof ctx.calls[0].always, "function");
    ctx.calls[0].always();

    assert.equal(ctx.dropClasses.has("is-uploading"), false);
    assert.equal(ctx.dropAttrs["aria-busy"], undefined);
    assert.equal(ctx.getStatusText(), "");
    assert.equal(ctx.statusAttrs.hidden, "hidden");
    assert.deepEqual(ctx.errorMessages, []);
});
