// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import {createHash} from "node:crypto";
import {createRequire} from "node:module";
import {readFileSync} from "node:fs";
import {Script} from "node:vm";
import test from "node:test";
import {searchActions} from "../../public/js/views/account-search.mjs";
import {setupAccountView} from "../../public/js/views/account-view.mjs";

globalThis.sysPass = {};

const require = createRequire(import.meta.url);
require("../../public/js/app-actions.js");
require("../../public/js/app-requests.js");
require("../../public/js/app-util.js");

const log = {
    debug: function () {},
    info: function () {},
    error: function () {}
};

function makeElement(dataMap) {
    return {
        attrs: {},
        classesAdded: [],
        classesRemoved: [],
        emptied: false,
        htmlValues: [],
        text: function (value) {
            this.textContent = value;
            return this;
        },
        children: [],
        dataMap: dataMap || {},
        eachCb: null,
        find: function () {
            return this;
        },
        val: function (value) {
            if (value !== undefined) {
                this.value = value;
                return this;
            }
            return this.value;
        },
        data: function (key) {
            return this.dataMap[key];
        },
        serialize: function () {
            return "";
        },
        empty: function () {
            this.emptied = true;
            return this;
        },
        html: function (value) {
            if (value !== undefined) {
                this.htmlValues.push(value);
                return this;
            }
            return this.htmlValues[0];
        },
        append: function (...children) {
            this.children.push(...children);
            return this;
        },
        attr: function (key, value) {
            if (value !== undefined) {
                this.attrs[key] = value;
                return this;
            }
            return this.attrs[key];
        },
        removeAttr: function (key) {
            delete this.attrs[key];
            return this;
        },
        addClass: function (name) {
            this.classesAdded.push(name);
            return this;
        },
        removeClass: function (name) {
            this.classesRemoved.push(name);
            return this;
        },
        each: function (callback) {
            if (this.eachCb !== null) {
                this.eachCb(callback);
            }
            return this;
        }
    };
}

function makeCollection(items) {
    return {
        each: function (callback) {
            items.forEach(function (item, index) {
                callback.call(item, index, item);
            });
            return this;
        }
    };
}

function setup(options) {
    const opts = options || {};
    const record = {
        calls: [],
        getUrlCalls: [],
        out: [],
        notifications: [],
        magnificClosed: 0,
        dialogs: []
    };

    globalThis.document = {
        title: "sysPass :: Password Manager",
        createTextNode: (textContent) => ({textContent}),
        createElement: function (tagName) {
            const attrs = {};
            return {
                tagName: tagName,
                get innerHTML() { return this.textContent.replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;"); },
                attrs: attrs,
                children: [],
                setAttribute: function (name, value) {
                    attrs[name] = value;
                },
                appendChild: function (child) {
                    this.children.push(child);
                }
            };
        }
    };

    const frmSearch = makeElement({"action-route": "account/search"});
    const resContent = makeElement();
    const contentEl = makeElement();
    let activeTab;
    if (opts.activeTab) {
        activeTab = makeElement(opts.activeTab);
        activeTab.length = 1;
        contentEl.find = function (selector) {
            if (selector === "[data-tab-set] > [data-tab-route].is-active") {
                return activeTab;
            }
            return this;
        };
    }
    const listAccountFiles = makeElement({"action-route": "accountFile/list", "item-id": 10, "delete": 1});
    listAccountFiles[0] = Object.assign(new EventTarget(), {isConnected: true, querySelectorAll: () => []});
    const badge = makeElement({"color-class": "danger"});
    const tooltip = makeElement();
    const elements = Object.assign({
        "#frmSearch": frmSearch,
        "#res-content": resContent,
        "#content": contentEl,
        "#list-account-files": listAccountFiles,
        "form[data-appearance-save]": makeCollection([]),
        "select.select-box-tags[data-hash][data-updated=true]": makeCollection([]),
        'button[form="frmNotices"]:enabled': makeElement(),
        ".notifications-badge": makeCollection([badge]),
        ".notifications-tooltip": tooltip,
        ".mdl-layout__content": {scrollTop: () => 0},
        "#updates": makeElement()
    }, opts.elements || {});

    globalThis.$ = function (selector) {
        if (selector !== null && typeof selector === "object") {
            return selector;
        }
        return elements[selector];
    };
    globalThis.$.magnificPopup = {
        close: function () {
            record.magnificClosed += 1;
        }
    };
    globalThis.mdlDialog = function () {
        return {
            show: function (options) {
                record.dialogs.push(options);
            }
        };
    };

    record.errors = [];

    globalThis.sysPassApp = {
        sk: {
            get: function () {
                return "sk";
            }
        },
        util: {
            hash: {md5: (value) => createHash("md5").update(value).digest("hex")},
            buildRoute: function (parts) {
                return parts.filter(function (part) {
                    return part !== undefined && part !== null && part !== "";
                }).join("/");
            },
            getUrl: function (base, data) {
                record.getUrlCalls.push({base: base, data: data});
                if (data === undefined || data === null || data.r === undefined) {
                    return base;
                }
                const route = Array.isArray(data.r)
                    ? data.r.filter(function (part) {
                        return part !== null && part !== undefined && part !== "";
                    }).join("/")
                    : data.r;
                const params = ["r=" + route];
                if (data.tabIndex !== undefined) {
                    params.push("tabIndex=" + data.tabIndex);
                }
                return base + "?" + params.join("&");
            },
            sendNotification: function () {
                record.notifications.push(Array.from(arguments));
            }
        },
        requests: {
            getRequestOpts: function () {
                return {};
            },
            getActionCall: function (opts, callback, callbackError) {
                let resolveFn, rejectFn;
                const promise = new Promise(function (resolve, reject) {
                    resolveFn = resolve;
                    rejectFn = reject;
                });
                promise.fail = (callback) => promise.catch(callback);
                promise.always = (callback) => promise.then(callback, callback);
                record.calls.push({
                    opts: opts,
                    callback: callback,
                    callbackError: callbackError,
                    xhr: promise,
                    resolve: resolveFn,
                    reject: rejectFn
                });
                return promise;
            }
        },
        theme: {
            update: function () {}
        },
        msg: {
            error: function (message) {
                record.errors.push(message);
            },
            out: function (json) {
                record.out.push(json);
            }
        },
        triggers: {
            views: {
                common: function () {}
            }
        },
        config: {
            LANG: {
                1: "There was an error",
                12: "Delete selected items?",
                15: "Delete file?",
                43: "Accept",
                44: "Cancel",
                68: "No updates available",
                69: "Unable to check for updates",
                73: "API Token",
                74: "Copy and store this token now. It will not be shown again.",
                75: "Copy Token"
            }
        }
    };

    return {
        actions: globalThis.sysPass.Actions(log),
        search: searchActions(elements["#frmSearch"], sysPassApp.requests.getActionCall, {
            loading() {}, cancel() {}, fail: sysPassApp.msg.out,
            render: html => resContent.empty().html(html)
        }),
        activeTab,
        badge: badge,
        content: contentEl,
        listAccountFiles: listAccountFiles,
        record: record,
        resContent: resContent,
        tooltip: tooltip,
        updates: elements["#updates"]
    };
}

function makeForm(dataMap) {
    const element = makeElement(dataMap);
    return element;
}

for (const [area, key, label] of [["eventlog", 20, "Clear event log"], ["track", 71, "Clear all tracks"]]) {
    test(area + " Clear cancels silently and only posts after confirmation", function () {
        const {actions, record} = setup({activeTab: {"tab-route": "securityManager/index", "tab-index": 0}});
        const button = makeElement({"action-route": area + "/clear"});
        button.attr("aria-label", label);
        button[0] = {
            focus() {
                globalThis.document.activeElement = this;
            }
        };
        const show = globalThis.mdlDialog().show;
        globalThis.mdlDialog = () => ({
            show(options) {
                assert.equal(globalThis.document.activeElement, button[0]);
                show(options);
            }
        });
        sysPassApp.config.LANG[key] = "Scope for " + area;
        actions[area].clear(button);
        const dialog = record.dialogs[0];
        dialog.negative.onClick?.({preventDefault() {}});
        assert.deepEqual(record.errors, []);
        assert.equal(record.calls.length, 0);
        assert.equal(dialog.confirmation, true);
        assert.equal(dialog.title, label);
        assert.equal(dialog.text, sysPassApp.config.LANG[key]);
        assert.equal(dialog.positive.title, label);
        actions[area].clear(button);
        record.dialogs[1].positive.onClick({preventDefault() {}});
        assert.equal(record.calls.length, 1);
        assert.equal(record.calls[0].opts.method, "post");
        assert.ok(record.calls[0].opts.url.endsWith("?r=" + area + "/clear"));
    });
}

for (const [destination, route, selected] of [
    ["tags", "items/tags", ["2", "1"]],
    ["client_id", "items/clients", "2"],
    ["category_id", "items/categories", "1"]
]) {
    test(`inline ${route} refresh loads options and silently restores the selection`, () => {
        const options = [{id: 1, name: "One"}, {id: 2, name: "Two"}, {id: 3, name: "New"}];
        for (const response of [options, {status: 0, data: options}]) {
            const events = [];
            const selectize = {
                getValue: () => selected,
                clearOptions() { events.push("clear"); },
                load(loadOptions) { loadOptions(items => events.push(items)); },
                setValue(value, silent) { events.push([value, silent]); }
            };
            const {actions, record} = setup({elements: {["#" + destination]: [{selectize}]}});
            actions.items.update(makeElement({"item-dst": destination, "item-route": route}));
            const [call] = record.calls;
            assert.equal(call.opts.method, "get");
            assert.equal(record.getUrlCalls[0].data.r, route);
            call.callback(response);
            assert.deepEqual(events, ["clear", options, [selected, true]]);
        }
    });
}

test("inline tag refresh leaves the selection intact when no options are returned", () => {
    const events = [];
    const selectize = {
        clearOptions() { events.push("clear"); },
        load(loadOptions) { loadOptions(items => events.push(items)); }
    };
    const {actions, record} = setup({elements: {"#tags": [{selectize}]}});
    actions.items.update(makeElement({"item-dst": "tags", "item-route": "items/tags"}));
    record.calls[0].callback({status: 1, description: "Unavailable"});
    assert.deepEqual(events, [undefined]);
});

test("account reveal rejects obsolete replies, clears the dialog and restores keyboard focus", t => {
    const {actions, record} = setup();
    let focused = 0, aborted = 0, closed = 0;
    const trigger = {isConnected: true, focus() { ++focused; }};
    const control = makeElement({"action-route": "account/viewPass", "item-id": 42});
    control[0] = trigger;
    control.closest = () => makeElement();
    const timers = new Map();
    t.mock.method(globalThis, "setTimeout", (fn, delay) => { timers.set(delay, fn); return delay; });
    t.mock.method(globalThis, "clearTimeout", key => timers.delete(key));
    actions.account.viewPass(control);
    const first = record.calls[0];
    first.xhr.abort = () => ++aborted;
    actions.account.viewPass(control);
    assert.equal(aborted, 1);
    assert.equal(first.opts.isCurrent(), false);
    const second = record.calls[1];
    second.xhr.abort = () => {};
    second.callback({status: 0, data: {}});
    assert.equal(record.errors.length, 1);
    let dialog;
    const box = makeElement();
    box[0] = {querySelectorAll: () => [], matches: selector => selector.includes(".sp-account-password-reveal")};
    globalThis.componentHandler = {downgradeElements() {}, upgradeElements() {}};
    $.parseHTML = () => [box[0]];
    const jquery = globalThis.$;
    globalThis.$ = Object.assign(value => value === box[0] ? box : jquery(value), jquery);
    $.magnificPopup.open = options => { dialog = options; };
    $.magnificPopup.close = () => { ++closed; dialog.callbacks.close(); };
    actions.account.viewPass(control);
    const last = record.calls.at(-1);
    last.xhr.abort = () => {};
    last.callback({status: 0, data: {html: '<div id="box-popup" class="sp-account-password-reveal"></div>'}});
    assert.equal(timers.has(30000), true);
    $.magnificPopup.close();
    assert.equal(box.emptied, true);
    assert.equal(timers.has(30000), false);
    timers.get(0)();
    assert.equal(focused, 1);
    actions.account.clearReveal();
    assert.equal(closed, 1);

    // Departure closes an open reveal without restoring focus on the old screen.
    box.emptied = false;
    actions.account.viewPass(control);
    record.calls.at(-1).callback({status: 0, data: {html: '<div id="box-popup" class="sp-account-password-reveal"></div>'}});
    actions.account.clearReveal();
    assert.equal(closed, 2);
    assert.equal(box.emptied, true);
    assert.equal(timers.size, 0);
});

test("account detail mounts once, retries a failed list and cancels work on replacement", async () => {
    const {actions, record, listAccountFiles: files} = setup();
    sysPassApp.actions = actions;
    await import("../../public/js/views/index.mjs");
    const {mount, install, unmount} = sysPass.viewBinders;
    let upgrades = 0, destroyed = 0;
    globalThis.componentHandler = {upgradeElements() { ++upgrades; }, downgradeElements() {}};
    files.length = 1;
    files[0].focus = () => { document.activeElement = files[0]; };
    const retry = new EventTarget();
    retry.hidden = true;
    let menuFocus = 0;
    const menu = new EventTarget();
    menu.focus = () => ++menuFocus;
    menu.closest = selector => selector.includes(".clip-pass-button") ? menu : null;
    const detail = () => ({
        isConnected: true,
        dataset: {spView: "account-view"},
        querySelector: () => null,
        querySelectorAll(selector) {
            if (selector.startsWith("#frmAccount")) return [{}];
            if (selector === "select") return [{selectize: {destroy() { ++destroyed; }}}];
            return [];
        },
        find: selector => selector === "#actions-menu-account" ? [menu]
            : selector === ".item-actions .mdl-menu" ? [menu]
            : selector === "#list-account-files" ? files
            : selector === "#retry-account-files" ? [retry] : {off() {}, bootstrapMaterialDatePicker() {}}
    });
    const root = detail();
    const content = {
        children: [root], childNodes: [root], firstElementChild: root,
        empty() {}, appendChild(next) { this.firstElementChild = next; }
    };
    assert.ok(mount(content, "account-view"));
    assert.ok(mount(content, "account-view"));
    assert.equal(record.calls.length, 1);
    menu.dispatchEvent(new Event("click"));
    assert.equal(menuFocus, 1);
    const first = record.calls[0];
    first.callbackError();
    first.resolve();
    await first.xhr;
    assert.equal(retry.hidden, false);
    document.activeElement = retry;
    retry.dispatchEvent(new Event("click"));
    retry.dispatchEvent(new Event("click"));
    assert.equal(record.calls.length, 2);
    const second = record.calls[1];
    second.callback('<div id="files-wrap"></div>');
    second.resolve();
    await second.xhr;
    assert.equal(retry.hidden, true);
    assert.equal(document.activeElement, files[0]);
    assert.ok(install(content, detail(), "account-view"));
    assert.equal(upgrades, 2);
    assert.equal(record.calls.length, 3);
    const last = record.calls[2];
    let aborts = 0;
    last.xhr.abort = () => ++aborts;
    unmount(content);
    unmount(content);
    assert.equal(last.opts.isCurrent(), false);
    retry.dispatchEvent(new Event("click"));
    assert.equal(record.calls.length, 3);
    assert.equal(aborts, 1);
    assert.equal(destroyed, 2);
    menu.dispatchEvent(new Event("click"));
    assert.equal(menuFocus, 1);
});

test("parent selection synchronizes both password fields after loading, unlinking and relinking", async t => {
    const {actions, record} = setup();
    const {componentHandler} = globalThis;
    t.after(() => { globalThis.componentHandler = componentHandler; });
    globalThis.componentHandler = {upgradeElements() {}, downgradeElements() {}};
    sysPassApp.actions = actions;
    let resets = 0;
    sysPassApp.triggers.updateFormHash = () => ++resets;
    const parent = makeElement({"action-route": "items/accountsUser", "selected-id": 42});
    parent.length = 1;
    parent.on = (event, handler) => { parent[event] = handler; };
    parent.off = event => { delete parent[event]; };
    parent[0] = {form: {dataset: {hash: "initial"}, serialize: () => "name=edited"}, selectize: {
        clearOptions() {},
        load(loadOptions) { loadOptions(items => { this.options = items; }); },
        setValue(id) { parent.val(String(this.options.find(item => item.id === id).id)); }
    }};
    const passwords = [{}, {}];
    const root = {
        isConnected: true,
        querySelectorAll: () => [],
        find(selector) {
            if (selector === "#parent_account_id") return parent;
            if (selector === 'input[name="password"], input[name="password_repeat"]') {
                return {prop: props => passwords.forEach(field => Object.assign(field, props))};
            }
            return {bootstrapMaterialDatePicker() {}};
        }
    };
    const unmount = setupAccountView(root);
    const [call] = record.calls;
    call.callback({status: 0, data: [{id: 42, name: "Parent"}]});
    await call.resolve();
    assert.equal(resets, 0, "loading parent options cannot mark an intervening edit as saved");
    const linked = {disabled: true, required: false};
    const standalone = {disabled: false, required: true};
    // Disabled controls are excluded from native validation, so check both properties directly.
    assert.deepEqual(passwords, [linked, linked]);
    parent.val("");
    parent.change();
    assert.deepEqual(passwords, [standalone, standalone]);
    parent.val("42");
    parent.change();
    assert.deepEqual(passwords, [linked, linked]);
    unmount();
    assert.equal(parent.change, undefined);
});

test("processed recovery requests replace the form with one accessible confirmation", function () {
    for (const [status, delayedFocus] of [[0, "submit"], [1, "initialReturn"], [2, "footer"]]) {
        const {actions, record} = setup();
        const statusClasses = new Set();
        const announcements = [];
        const feedback = {
            classList: statusClasses,
            set textContent(value) { announcements.push(value); },
            focus: () => assert.fail("Status should not receive focus")
        };
        const heading = {
            dataset: {confirmation: "Request submitted"},
            setAttribute(name, value) { this[name] = value; },
            focus() { document.activeElement = this; }
        };
        const message = {hidden: true, textContent: "Generic confirmation"};
        const confirmationActions = {hidden: true};
        const initialReturn = {};
        const footer = {};
        const initialActions = {hidden: false, contains: (element) => element === initialReturn};
        const elements = {
            "reset-feedback": feedback,
            "reset-title": heading,
            "reset-confirmation": message,
            "reset-confirmation-actions": confirmationActions,
            "box-actions": initialActions,
            error: {}
        };
        const field = {
            validity: {valid: true},
            value: "synthetic",
            getAttribute: () => "error",
            removeAttribute() {}
        };
        const submit = {
            hasAttribute: () => false,
            setAttribute() {},
            removeAttribute() {}
        };
        const form = {
            hidden: false,
            elements: {login: field, email: field},
            dataset: {pending: "Pending"},
            querySelector: () => submit,
            contains: (element) => element === submit
        };
        document.activeElement = submit;
        document.getElementById = (id) => elements[id];
        const $form = makeForm({"action-route": "userPassReset/saveRequest"});
        $form[0] = form;

        actions.user.requestPasswordReset($form);
        assert.deepEqual(announcements, ["Pending"]);
        document.activeElement = {submit, initialReturn, footer}[delayedFocus];
        record.calls[0].callback({status, message: "Internal result"});

        assert.equal(heading.textContent, "Request submitted");
        if (delayedFocus === "footer") {
            assert.equal(document.activeElement, footer);
            assert.equal(statusClasses.has("sp-sr-only"), true);
            assert.deepEqual(announcements, ["Pending", "Request submitted Generic confirmation"]);
        } else {
            assert.equal(document.activeElement, heading);
            assert.equal(heading.tabindex, "-1");
            assert.equal(heading["aria-describedby"], "reset-confirmation");
            assert.deepEqual(announcements, ["Pending", ""]);
        }
        assert.equal(form.hidden, true);
        assert.equal(initialActions.hidden, true);
        assert.equal(message.hidden, false);
        assert.equal(confirmationActions.hidden, false);
    }
});

test("Details password copy uses the selected account or its linked parent", function () {
    const context = setup();
    for (const [parentId, expectedId] of [[undefined, 5], ["", 5], [0, 5], [7, 7]]) {
        const control = makeElement({"action-route": "account/copyPass", "parent-id": parentId, "item-id": 5});
        context.actions.account.copyPass(control);
        assert.equal(context.record.calls.at(-1).opts.url, "/index.php?r=account/copyPass/" + expectedId);
        assert.notEqual(context.record.calls.at(-1).opts.async, false);
    }
});

test("history password copy uses the shared copy action without a recursive handler", function () {
    const context = setup();
    const control = makeElement({"action-route": "account/copyPassHistory", "parent-id": 0, "item-id": 5});

    assert.equal(context.actions.account.copyPassHistory, undefined);
    context.actions.account.copyPass(control);
    assert.equal(context.record.calls.length, 1);
    assert.equal(context.record.calls[0].opts.url, "/index.php?r=account/copyPassHistory/5");
    assert.equal(context.record.calls[0].opts.method, "get");
    assert.notEqual(context.record.calls[0].opts.async, false);
});

test("in-shell navigation dispatches only the corresponding Fragment and keeps the Page route", () => {
    const {actions, record} = setup();
    for (const [page, view, id] of [
        ["account/index", "account-search"],
        ["account/create", "account-create"],
        ["account/view", "account-view", 42],
        ["account/copy", "account-copy", 42],
        ["account/delete", "account-delete", 42],
        ["account/edit", "account-edit", 42],
        ["account/editPass", "account-edit-pass", 42],
        ["account/viewHistory", "account-history", 81],
        ["account/requestAccess", "account-request", 42],
        ["userSettingsManager/index", "user-settings"]
    ]) {
        const input = Object.freeze({r: id ? [page, id] : page});
        actions.getContent(input);
        const {opts} = record.calls.at(-1);
        const route = page + "Fragment" + (id ? "/" + id : "");
        assert.equal(opts.url, "/index.php?r=" + route);
        assert.equal(opts.type, "json");
        assert.deepEqual(opts.fragment, {route, view, id});
        assert.equal(record.getUrlCalls.at(-1).data.isAjax, undefined);
    }
});

test("shell titles use only the installed screen's localized label and original brand", t => {
    const {actions, record, content} = setup();
    const brand = document.title;
    const root = {dataset: {screenTitle: "Detalles de cuenta"}, textContent: "Example record", contains: () => true};
    globalThis.sysPass.viewBinders = {install: (_, next) => next === root, unmount() {}};
    t.after(() => delete globalThis.sysPass.viewBinders);
    content[0] = {firstElementChild: root};
    actions.getContent({r: ["account/view", 42]});
    const showAccount = record.calls.at(-1).callback;
    assert.equal(document.title, brand);
    showAccount(root);
    assert.equal(document.title, "Detalles de cuenta – " + brand);

    actions.getContent({r: "userSettingsManager/index"}, null, {refreshPanel() {}});
    record.calls.at(-1).callback({});
    assert.equal(document.title, "Detalles de cuenta – " + brand);

    actions.getContent({r: "configManager/index"});
    content[0].firstElementChild = {dataset: {screenTitle: "Configuración"}};
    record.calls.at(-1).callback("<div></div>");
    assert.equal(document.title, "Configuración – " + brand);
    showAccount(null);
    assert.equal(document.title, "Configuración – " + brand);

    content[0].firstElementChild = {dataset: {}, textContent: "Example record"};
    record.calls.at(-1).callback("<div></div>");
    assert.equal(document.title, brand);
});

test("Fragment navigation hands off focus only after installation and respects targeted focus", t => {
    const {actions, record} = setup();
    const events = [];
    const root = {contains: element => element === root};
    globalThis.sysPass.viewBinders = {install(_, next) {
        events.push("install");
        return next === root;
    }};
    t.after(() => delete globalThis.sysPass.viewBinders);
    sysPassApp.util.focus = container => {
        assert.equal(container, root);
        document.activeElement = root;
        events.push("focus");
    };
    const navigate = (options, response = root) => {
        document.activeElement = null;
        actions.getContent({r: ["account/view", 42]}, "account", options);
        record.calls.at(-1).callback(response);
        return events.splice(0);
    };
    assert.deepEqual(navigate(), ["install", "focus"]);
    assert.deepEqual(navigate({afterRender: () => true}), ["install"]);
    assert.deepEqual(navigate({afterRender: () => false}), ["install", "focus"]);
    assert.deepEqual(navigate({afterRender: () => { document.activeElement = root; }}), ["install"]);
    assert.deepEqual(navigate({refreshPanel: () => events.push("refresh")}), ["refresh"]);
    assert.deepEqual(navigate({}, null), ["install"]);
    sysPassApp.util.focus = () => {};
    root.focus = () => events.push("root");
    assert.deepEqual(navigate(), ["install", "root"]);
    assert.equal(root.tabIndex, -1);
});

test("successful modification requests return to the search binder", t => {
    const button = makeElement();
    button.prop = () => {};
    const form = makeElement({"action-route": "account/saveRequest", "item-id": 1});
    form.attr("id", "frmRequestModify");
    form.removeData = () => {};
    const context = setup({elements: {"button[form='frmRequestModify']": button}});
    const mounted = [];
    globalThis.sysPass.viewBinders = {unmount() {}, install: (_, root) => mounted.push(root)};
    t.after(() => delete globalThis.sysPass.viewBinders);
    context.actions.account.request(form);
    context.record.calls[0].callback({status: 0, data: {nextAction: "account/index"}});
    assert.equal(context.record.calls[1].opts.url, "/index.php?r=account/indexFragment");
    const root = {contains: () => true};
    context.record.calls[1].callback(root);
    assert.deepEqual(mounted, [root]);
    assert.equal(context.content.emptied, false);
});

test("account pager sends the requested offset and preserves the active sort", function () {
    const fields = new URLSearchParams({skey: "2", sorder: "1", start: "3", rpp: "3"});
    const form = makeForm({"action-route": "account/search"});
    form.find = function (selector) {
        const [, name] = /\[name=['"](\w+)['"]\]/.exec(selector);
        return {
            val(...values) {
                if (values.length === 0) {
                    return fields.get(name);
                }
                fields.set(name, values[0] ?? "");
            }
        };
    };
    form.serialize = () => fields.toString();
    const context = setup({elements: {"#frmSearch": form}});

    for (const start of [6, 0]) {
        context.search.sort(makeElement({start, count: 3}));
        const request = context.record.calls.at(-1).opts;
        assert.equal(request.url, "/index.php?r=account/search");
        const params = new URLSearchParams(request.data);
        assert.equal(params.get("start"), String(start));
        assert.equal(params.get("skey"), "2");
        assert.equal(params.get("sorder"), "1");
    }
});

test("only the latest account search or sort can render results or report errors", function () {
    const {search, record, resContent} = setup();
    search.search();
    search.sort(makeElement({key: 1, dir: 1, start: 0}));
    search.search();

    assert.deepEqual(record.calls.map(call => call.opts.isCurrent()), [false, false, true]);
    record.calls[0].callback({status: 1, description: "stale error"});
    record.calls[2].callback({status: 0, data: {html: "filtered"}});
    record.calls[1].callback({status: 0, data: {html: "stale sort"}});

    assert.deepEqual(resContent.htmlValues, ["filtered"]);
    assert.deepEqual(record.out, []);
});

test("a superseding search invalidates the previous read before abort and ignores its late success", () => {
    const {search, record, resContent} = setup();
    const aborted = [];
    search.search();
    const first = record.calls[0];
    first.xhr.abort = () => aborted.push(first.opts.isCurrent());
    search.search();
    record.calls[1].callback({status: 0, data: {html: "latest"}});
    first.callback({status: 0, data: {html: "old"}});
    assert.deepEqual(aborted, [false]);
    assert.deepEqual(resContent.htmlValues, ["latest"]);
});

test("pending favorite writes block only the same item until success or failure settles", async function () {
    const {search, record} = setup();
    const button = id => makeElement({"item-id": id, "action-route-on": "accountFavorite/mark"});
    let updated = 0;
    const mark = id => search.saveFavorite(button(id), () => updated++);

    mark(7);
    mark(7); // A new button for the same item after a search redraw.
    mark(8);
    assert.deepEqual(record.calls.map(call => call.opts.data.r), ["accountFavorite/mark/7", "accountFavorite/mark/8"]);

    record.calls[0].callback({status: 1});
    mark(7);
    assert.equal(record.calls.length, 2);
    await record.calls[0].resolve();
    mark(7);
    assert.equal(record.calls.length, 3);

    await record.calls[2].reject(); // Transport failure without an Action response.
    mark(7);
    mark(8);
    assert.equal(record.calls.length, 4);
    assert.equal(updated, 0);

    record.calls[1].callback({status: 0});
    await record.calls[1].resolve();
    mark(8);
    assert.equal(record.calls.length, 5);
    assert.equal(updated, 1);
});

test("account.search reports an error envelope with null data once", function () {
    const context = setup();

    context.search.search();
    assert.equal(context.record.calls.length, 1);

    assert.doesNotThrow(function () {
        context.record.calls[0].callback({status: 1, description: "forced", data: null});
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.out[0].description, "forced");
    assert.equal(context.resContent.emptied, false);
    assert.deepEqual(context.resContent.htmlValues, []);
});

test("account.search renders successful results", function () {
    const context = setup();

    context.search.search();
    context.record.calls[0].callback({status: 0, data: {html: "<div/>"}});

    assert.equal(context.record.out.length, 0);
    assert.equal(context.resContent.emptied, true);
    assert.deepEqual(context.resContent.htmlValues, ["<div/>"]);
});

test("account.search reports a status 10 envelope without clearing results", function () {
    const context = setup();

    context.search.search();
    context.record.calls[0].callback({status: 10, description: "session", data: null});

    assert.equal(context.record.out.length, 1);
    assert.equal(context.resContent.emptied, false);
    assert.deepEqual(context.resContent.htmlValues, []);
});

test("account.save reports an error envelope with null data once", function () {
    const context = setup();
    const $obj = makeForm({"action-route": "account/save", "item-id": 5});

    context.actions.account.save($obj);
    assert.equal(context.record.calls.length, 1);

    assert.doesNotThrow(function () {
        context.record.calls[0].callback({status: 1, description: "forced", data: null});
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.calls.length, 1);
});

test("account.save navigates after a successful save", function () {
    const context = setup();
    const $obj = makeForm({"action-route": "account/save", "item-id": 5});

    context.actions.account.save($obj);
    context.record.calls[0].callback({status: 0, data: {itemId: 5, nextAction: "account/view"}});

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.calls.length, 2);
    assert.equal(context.record.calls[1].opts.url, "/index.php?r=account/viewFragment/5");
});

test("account.saveEditRestore reports an error envelope with null data once", function () {
    const context = setup();
    const $obj = makeForm({
        "action-route": "account/saveEditRestore",
        "history-id": 3,
        "item-id": 5
    });

    context.actions.account.saveEditRestore($obj);
    assert.equal(context.record.calls.length, 1);

    assert.doesNotThrow(function () {
        context.record.calls[0].callback({status: 1, description: "forced", data: null});
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.calls.length, 1);
});

test("account.saveEditRestore navigates after a successful restore", function () {
    const context = setup();
    const $obj = makeForm({
        "action-route": "account/saveEditRestore",
        "history-id": 3,
        "item-id": 5
    });

    context.actions.account.saveEditRestore($obj);
    context.record.calls[0].callback({status: 0, data: {itemId: 5, nextAction: "account/view"}});

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.calls.length, 2);
    assert.equal(context.record.calls[1].opts.url, "/index.php?r=account/viewFragment/5");
});

test("notification.check blocks duplicate writes across row replacements and allows retry after rejection", async function () {
    const {actions, record} = setup();
    const row = () => makeElement({"action-route": "notification/check", "item-id": 5});
    const control = row();
    actions.notification.check(control);
    actions.notification.check(control);
    actions.notification.check(row());
    assert.equal(record.calls.length, 1);
    assert.equal(record.calls[0].opts.url, "/index.php?r=notification/check/5");
    assert.equal(control.attr("aria-busy"), "true");
    assert.equal(control.attr("aria-disabled"), "true");
    record.calls[0].callback({status: 1, description: "Access denied"});
    record.calls[0].resolve();
    await Promise.resolve();
    assert.deepEqual(record.errors, ["Access denied"]);
    assert.deepEqual(record.calls.slice(1).map(call => call.opts.url), ["/index.php?r=items/notifications"]);
    assert.deepEqual(control.attrs, {});
    actions.notification.check(control);
    record.calls[2].reject();
    await Promise.resolve();
    assert.deepEqual(control.attrs, {});
    actions.notification.check(control);
    assert.equal(record.calls.length, 4);
});

function setupNotificationGrid() {
    const form = makeForm({"action-route": "notification/search", target: "#data-table-tblNotifications"});
    form[0] = form;
    form.id = "frmSearchNotification";
    form.isConnected = true;
    form.querySelectorAll = () => [{name: "search", defaultValue: ""}, {name: "start", defaultValue: "0"}];
    form.serialize = () => "search=Audit&start=20&count=10&sk=old";
    const table = makeElement();
    const scroll = {scrollLeft: 35, scrollTop: 70, scrollTo(x, y) { this.restored = [x, y]; }};
    const view = {focus(options) { document.activeElement = this; this.options = options; }};
    const control = makeElement({"action-route": "notification/check", "item-id": 5, "action-next": "notification/index"});
    control[0] = {dataset: {actionRoute: "notification/check", itemId: "5"}, closest: () => control[0]};
    table[0] = {
        isConnected: true,
        contains: element => element === control[0],
        querySelector(selector) {
            if (selector === ".sp-table-scroll") return scroll;
            if (selector.includes('data-item-id="5"') && selector.includes("notification/show")) return view;
            return null;
        }
    };
    const context = setup({elements: {"#frmSearchNotification": form, "#data-table-tblNotifications": table}});
    globalThis.CSS = {escape: value => value};
    document.activeElement = control[0];
    sysPassApp.theme.ajax = {complete: preserve => assert.equal(preserve, true)};
    sysPassApp.msg.ok = description => context.record.out.push(description);
    return {...context, form, control, table, scroll, view};
}

test("notification.check refreshes only the submitted page, restoring scroll and focus to View", async function () {
    const {actions, record, form, control, table, scroll, view} = setupNotificationGrid();
    actions.notification.search(form);
    form.serialize = () => "search=draft";
    actions.notification.check(control);
    record.calls[1].callback({status: 0, description: "Notification read"});
    record.calls[1].resolve();
    await Promise.resolve();
    actions.notification.check(control);
    assert.equal(record.calls.length, 4);
    const refresh = record.calls[2];
    assert.deepEqual(record.out, ["Notification read"]);
    assert.equal(refresh.opts.url, "/index.php?r=notification/search");
    assert.equal(refresh.opts.data, "search=Audit&start=20&count=10&sk=sk");
    assert.equal(record.calls[3].opts.url, "/index.php?r=items/notifications");
    assert.equal(record.calls[0].opts.beforeApply(), false);
    assert.equal(refresh.opts.beforeApply(), true);
    refresh.callback({status: 0, data: {html: "Read"}});
    refresh.resolve();
    await Promise.resolve();
    assert.deepEqual(control.attrs, {});
    assert.deepEqual(table.htmlValues, ["Read"]);
    assert.deepEqual(scroll.restored, [35, 70]);
    assert.equal(document.activeElement, view);
    assert.deepEqual(view.options, {preventScroll: true});
});

test("notification.check ignores a departed grid and lets newer searches supersede its refresh", function () {
    const {actions, record, form, control, table} = setupNotificationGrid();
    const requests = [];
    globalThis.$.ajax = config => {
        requests.push(config);
        return {always() {}};
    };
    sysPassApp.log = log;
    sysPassApp.config.APP_ROOT = "";
    sysPassApp.requests = sysPass.Requests(sysPassApp);
    sysPassApp.theme.loading = {hide() {}};
    actions.notification.check(control);
    requests[0].success({status: 0, description: "Notification read"});
    assert.equal(requests[1].data, "search=&start=0&sk=sk");
    actions.notification.search(form);
    const stale = {status: 0, data: {html: "Stale rows"}};
    requests[1].success(stale);
    requests[1].error({status: 500});
    requests[1].complete({responseJSON: stale});
    assert.deepEqual(record.errors, []);
    assert.deepEqual(table.htmlValues, []);
    requests[3].success({status: 1, description: "Search failed"});
    assert.deepEqual(record.errors, ["Search failed"]);
    assert.deepEqual(table.htmlValues, []);
    actions.notification.search(form);
    form.isConnected = false;
    requests[4].success(stale);
    assert.deepEqual(table.htmlValues, []);

    const departed = setupNotificationGrid();
    departed.actions.notification.check(departed.control);
    departed.form.isConnected = false;
    departed.record.calls[0].callback({status: 0, description: "Notification read"});
    assert.deepEqual(departed.record.calls.slice(1).map(call => call.opts.url), ["/index.php?r=items/notifications"]);
});

function setupNotificationPolls() {
    const badges = ["header", "drawer"].map(name => makeElement({"color-class": name + "-warning"}));
    const context = setup({elements: {".notifications-badge": makeCollection(badges)}});
    const requests = [];
    globalThis.$.ajax = config => requests.push(config);
    sysPassApp.log = log;
    sysPassApp.requests = sysPass.Requests(sysPassApp);
    const poll = () => {
        context.actions.notification.getActive();
        return requests.at(-1);
    };
    return {...context, badges, poll};
}

const pendingNotice = {
    count: 1, message_has: "pending", notifications: ["notice"], hash: "abc"
};
const emptyNotices = {count: 0, message: "empty"};

test("notification.getActive applies only the latest poll in either arrival order", function () {
    for (const newestFirst of [true, false]) {
        for (const pending of [false, true]) {
            const {poll, badges, tooltip, record} = setupNotificationPolls();
            const older = poll();
            const newer = poll();
            const stale = () => older.success({status: "OK", data: pending ? emptyNotices : pendingNotice});
            const current = () => newer.success({status: "OK", data: pending ? pendingNotice : emptyNotices});
            for (const deliver of newestFirst ? [current, stale] : [stale, current]) {
                deliver();
            }
            for (const badge of badges) {
                assert.equal(badge.attrs["data-badge"], pending ? 1 : 0);
                assert.deepEqual(badge.classesAdded, pending ? [badge.data("color-class")] : []);
                assert.deepEqual(badge.classesRemoved, pending ? [] : [badge.data("color-class")]);
            }
            assert.equal(tooltip.textContent, pending ? "pending" : "empty");
            assert.deepEqual(tooltip.htmlValues, []);
            assert.deepEqual(record.notifications, pending ? [["pending", "notice", "abc"]] : []);
            assert.deepEqual(record.out, []);
        }
    }
});

test("notification.getActive ignores stale errors and allows retry after a current failure", function () {
    for (const transport of [false, true]) {
        const {poll, badges, tooltip, record} = setupNotificationPolls();
        const fail = request => transport
            ? request.error({status: 503, responseJSON: {description: "offline"}}, "error")
            : request.success({status: "ERROR", description: "failed", data: null});
        const staleFailure = poll();
        poll().success({status: "OK", data: emptyNotices});
        fail(staleFailure);
        assert.deepEqual(record.out, []);
        assert.deepEqual(record.errors, []);

        const staleSuccess = poll();
        fail(poll());
        staleSuccess.success({status: "OK", data: pendingNotice});
        assert.deepEqual(record.out, transport ? [] : [{status: 1, description: "failed", data: null}]);
        assert.deepEqual(record.errors, transport ? ["offline"] : []);
        assert.deepEqual(record.notifications, []);
        assert.equal(tooltip.textContent, "empty");
        assert.deepEqual(tooltip.htmlValues, []);
        for (const badge of badges) {
            assert.equal(badge.attrs["data-badge"], 0);
            assert.deepEqual(badge.classesAdded, []);
        }

        poll().success({status: "OK", data: pendingNotice});
        assert.deepEqual(record.notifications, [["pending", "notice", "abc"]]);
        assert.equal(tooltip.textContent, "pending");
        for (const badge of badges) {
            assert.equal(badge.attrs["data-badge"], 1);
            assert.deepEqual(badge.classesAdded, [badge.data("color-class")]);
        }
    }
});

test("notification.getActive still honors session expiry from a superseded poll", function () {
    for (const transport of [false, true]) {
        const {poll, record} = setupNotificationPolls();
        const logouts = [];
        sysPassApp.actions = {main: {logout: expired => logouts.push(expired)}};
        const older = poll();
        const newer = poll();
        if (transport) {
            older.error({status: 401, responseJSON: {status: 10}}, "error");
        } else {
            older.success({status: 10});
        }
        newer.success({status: "OK", data: pendingNotice});
        assert.deepEqual(logouts, [true]);
        assert.deepEqual(record.notifications, []);
        assert.deepEqual(record.errors, []);
        assert.deepEqual(record.out, []);
    }
});

test("notification.getActive reports an error envelope with null data once", function () {
    const context = setup();

    context.actions.notification.getActive();
    assert.equal(context.record.calls.length, 1);

    assert.doesNotThrow(function () {
        context.record.calls[0].callback({status: 1, description: "forced", data: null});
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.badge.attrs["data-badge"], undefined);
    assert.equal(context.record.notifications.length, 0);
});

test("notification.getActive updates the badge without notifying for zero notifications", function () {
    const context = setup();

    context.actions.notification.getActive();
    context.record.calls[0].callback({status: 0, data: {count: 0, message: "empty"}});

    assert.equal(context.record.out.length, 0);
    assert.equal(context.badge.attrs["data-badge"], 0);
    assert.deepEqual(context.badge.classesRemoved, ["danger"]);
    assert.deepEqual(context.tooltip.htmlValues, []);
    assert.equal(context.tooltip.textContent, "empty");
    assert.equal(context.record.notifications.length, 0);
});

test("notification.getActive notifies for active notifications", function () {
    const context = setup();

    context.actions.notification.getActive();
    context.record.calls[0].callback({
        status: 0,
        data: {
            count: 2,
            message: "empty",
            message_has: "active",
            notifications: ["one", "two"],
            hash: "abc"
        }
    });

    assert.equal(context.record.out.length, 0);
    assert.equal(context.badge.attrs["data-badge"], 2);
    assert.deepEqual(context.badge.classesAdded, ["danger"]);
    assert.equal(context.tooltip.textContent, "active");
    assert.deepEqual(context.tooltip.htmlValues, []);
    assert.deepEqual(context.record.notifications, [["active", "one\ntwo", "abc"]]);
});

test("main.getNotices renders titles as text, separating notices with line breaks", function () {
    const notices = makeElement();
    const context = setup({elements: {"#notices": notices}});
    sysPassApp.config.LANG[70] = "<em>Notices</em>";
    context.actions.main.getNotices();
    context.record.calls[0].callback({status: 0, data: [{title: "<em>one</em>"}, {title: "two"}]});
    assert.deepEqual(notices.htmlValues, []);
    const [link, tooltip] = notices.children;
    assert.equal(link.children[0].attrs["data-badge"], "2");
    assert.equal(tooltip.attrs.for, "notices-info");
    assert.equal(tooltip.children[0].textContent, "<em>Notices</em>");
    assert.equal(tooltip.children[1].textContent, "<em>one</em>");
    assert.equal(tooltip.children[2].tagName, "br");
    assert.equal(tooltip.children[3].textContent, "two");
});

test("main.getUpdates renders remote release values as text and attributes", function () {
    const context = setup();

    context.actions.main.getUpdates();
    context.record.calls[0].callback({
        status: "OK",
        data: {
            version: "v5.2.10.23010101",
            url: "https://github.com/nuxsmin/sysPass/releases/tag/v5.2.10.23010101",
            title: "<img src=x onerror=alert(1)>",
            description: "<script>alert(1)</script>"
        }
    });

    const [link, tooltip] = context.updates.children;
    assert.equal(link.tagName, "a");
    assert.equal(link.attrs.href, "https://github.com/nuxsmin/sysPass/releases/tag/v5.2.10.23010101");
    assert.equal(link.attrs.rel, "noopener noreferrer");
    assert.equal(link.textContent, "<img src=x onerror=alert(1)>");
    assert.equal(link.children[0].textContent, "cloud_download");
    assert.equal(link.children[0].className, "icon material-icons sp-color-text--accent");
    assert.equal(tooltip.textContent, "<script>alert(1)</script>");
    assert.deepEqual(context.updates.htmlValues, []);
});

test("main.getUpdates displays a warning without update content on failure", function () {
    const context = setup();

    context.actions.main.getUpdates();
    context.record.calls[0].callback({status: 2, data: null});

    assert.equal(context.updates.children.length, 2);
    assert.equal(context.updates.children[0].textContent, "warning");
    assert.equal(context.updates.children[0].className, "icon material-icons sp-color-text--warning");
    assert.equal(context.updates.children[1].textContent, "Unable to check for updates");
    assert.deepEqual(context.updates.htmlValues, []);
});

test("appMgmt.save displays generated token once in a DOM-escaped modal on create or refresh", function () {
    const context = setup();
    const $form = makeForm({"action-route": "authToken/saveCreate"});

    context.actions.appMgmt.save($form);
    assert.equal(context.record.calls.length, 1);

    const syntheticToken = "<script>synthetic-token-123</script>";
    context.record.calls[0].callback({
        status: 0,
        description: "Authorization added",
        data: {itemId: 42, token: syntheticToken}
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.magnificClosed, 1);
    assert.equal(context.record.dialogs.length, 1);

    const dialog = context.record.dialogs[0];
    assert.equal(dialog.title, "API Token");
    assert.equal(dialog.cancelable, false);
    assert.equal(dialog.positive.title, "Accept");
    assert.equal(typeof dialog.text, "object");

    const row = dialog.text.children[1];
    const tokenNode = row.children[0];
    const copyButton = row.children[1];
    assert.equal(tokenNode.attrs.class, "dialog-text dialog-token-text");
    assert.equal(tokenNode.textContent, syntheticToken);
    assert.equal(copyButton.attrs["data-clipboard-target"], ".dialog-token-text");
});

test("authorization save submits encrypted proof once and clears it while keeping a rejected draft", async function () {
    const {actions, record} = setup();
    const form = makeForm({"action-route": "authToken/saveEdit/42"});
    const password = makeElement();
    form.attr("id", "frmTokens");
    password.val("synthetic-proof");
    form.find = () => password;
    form.serialize = () => "expire_date=2000-01-01&refreshtoken=on&pass=" + password.val();
    globalThis.sysPassApp.encryptFormValue = field => field.val("encrypted-synthetic-proof");

    actions.appMgmt.save(form);
    actions.appMgmt.save(form);

    assert.equal(record.calls.length, 1);
    const call = record.calls[0];
    assert.equal(call.opts.data, "expire_date=2000-01-01&refreshtoken=on&pass=encrypted-synthetic-proof&sk=sk");
    assert.equal(call.opts.useStructuredErrors, true);
    assert.equal(call.opts.timeout, 30000);
    assert.equal(password.val(), "");
    assert.equal(form.attr("aria-busy"), "true");

    call.callbackError({description: "Invalid expiration date"});
    call.resolve();
    await Promise.resolve();

    assert.deepEqual(record.errors, ["Invalid expiration date"]);
    assert.equal(record.magnificClosed, 0);
    assert.equal(form.attr("aria-busy"), undefined);
});

test("custom field Save dispatches once, keeps a rejected draft, and reports an unconfirmed save", async function () {
    const {actions, record} = setup();
    const form = makeForm({"action-route": "customField/saveEdit/42"});
    const save = {disabled: false, focus() {}};
    form[0] = {isConnected: true, querySelector: () => save};
    form.attr("id", "frmCustomFields");
    form.attr("data-unconfirmed-message", "Reopen the field and check its saved settings before trying again.");
    form.serialize = () => "name=Draft&type=1&module=401";

    actions.appMgmt.save(form);
    actions.appMgmt.save(form);
    assert.equal(record.calls.length, 1);
    assert.equal(save.disabled, true);
    assert.equal(form.attr("aria-busy"), "true");
    assert.equal(record.calls[0].opts.data, "name=Draft&type=1&module=401&sk=sk");
    record.calls[0].callback({status: 1, description: "Field name not set"});
    record.calls[0].resolve();
    await Promise.resolve();
    assert.equal(record.magnificClosed, 0);
    assert.equal(save.disabled, false);
    assert.equal(form.attr("aria-busy"), undefined);

    actions.appMgmt.save(form);
    record.calls[1].callbackError();
    record.calls[1].resolve();
    await Promise.resolve();
    assert.deepEqual(record.errors, ["Reopen the field and check its saved settings before trying again."]);
    assert.equal(save.disabled, false);

    const invalidEnvelopes = [
        undefined, null, {}, {status: 1, messages: null}, {status: 0, messages: "unexpected"},
        {status: 0, messages: [{toString: "unexpected"}]}, {status: 1},
        {status: 1, description: {toString: "unexpected"}, messages: ["Validation failed"]}
    ];
    for (const invalidEnvelope of invalidEnvelopes) {
        actions.appMgmt.save(form);
        const call = record.calls.at(-1);
        const errorCount = record.errors.length;
        call.callback(invalidEnvelope);
        call.resolve();
        await Promise.resolve();
        assert.equal(record.errors.length, errorCount + 1);
        assert.equal(record.errors.at(-1), "Reopen the field and check its saved settings before trying again.");
        assert.equal(save.disabled, false);
    }

    actions.appMgmt.save(form);
    form[0].isConnected = false;
    const errorsBeforeDismissedFailure = record.errors.length;
    record.calls.at(-1).callbackError();
    record.calls.at(-1).resolve();
    await Promise.resolve();
    assert.equal(record.errors.length, errorsBeforeDismissedFailure + 1);
    assert.equal(record.errors.at(-1), "Reopen the field and check its saved settings before trying again.");

    actions.appMgmt.save(form);
    record.calls.at(-1).callback({status: 0});
    record.calls.at(-1).resolve();
    await Promise.resolve();
    assert.equal(record.magnificClosed, 0);
});

test("custom field Save refreshes its originating grid after dismissal and discards stale reads", function () {
    const search = makeForm({target: "#data-table-tblCustomFields", "action-route": "customField/search"});
    const grid = makeElement();
    const panel = {isConnected: true, hidden: false};
    search[0] = {id: "frmSearchCustomField", closest: () => panel};
    search.length = 1;
    search.serialize = () => "search=Audit&start=10&count=10";
    const previousPager = {id: "btn-pager-next", dataset: {actionForm: "frmSearchCustomField"}};
    let restoredPagerFocus = false;
    grid[0] = {
        contains: node => node === previousPager,
        querySelector: selector => {
            assert.equal(selector, "#btn-pager-next");
            return {focus() { restoredPagerFocus = true; }};
        }
    };
    const context = setup({
        activeTab: {"tab-route": "itemManager/index", "tab-index": 1},
        elements: {"#data-table-tblCustomFields": grid}
    });
    const {actions, record} = context;
    const refreshedFocusOptions = [];
    globalThis.sysPassApp.theme.ajax = {
        complete(preserveFocus) { refreshedFocusOptions.push(preserveFocus); }
    };
    globalThis.CSS = {escape: value => value};
    context.activeTab[0] = panel;
    context.activeTab.find = () => search;
    const form = makeForm({"action-route": "customField/saveEdit/42"});
    form[0] = {isConnected: true, querySelector: () => ({disabled: false})};
    form.attr("id", "frmCustomFields");

    actions.appMgmt.save(form);
    form[0].isConnected = false;
    record.calls[0].callback({status: 0});
    assert.equal(record.magnificClosed, 0);
    assert.equal(record.calls[1].opts.url, "/index.php?r=customField/search");
    assert.equal(record.calls[1].opts.data, "search=Audit&start=10&count=10");
    const refresh = record.calls[1];
    assert.equal(refresh.opts.beforeApply(), true);
    panel.hidden = true;
    assert.equal(refresh.opts.beforeApply(), true);
    refresh.callback({status: 0, data: {html: "Confirmed rows in the hidden panel"}});
    assert.deepEqual(grid.htmlValues, ["Confirmed rows in the hidden panel"]);
    panel.hidden = false;
    panel.isConnected = false;
    assert.equal(refresh.opts.beforeApply(), false);
    panel.isConnected = true;

    actions.appMgmt.search(search);
    assert.equal(refresh.opts.beforeApply(), false);
    assert.equal(record.calls[2].opts.beforeApply(), true);
    document.activeElement = previousPager;
    record.calls[2].callback({status: 0, data: {html: "Current rows"}});
    assert.deepEqual(grid.htmlValues, ["Confirmed rows in the hidden panel", "Current rows"]);
    assert.deepEqual(refreshedFocusOptions, [true, true]);
    assert.equal(restoredPagerFocus, true);
    assert.equal(context.content.emptied, false);

    form.removeAttr("aria-busy");
    actions.appMgmt.save(form);
    panel.isConnected = false;
    record.calls[3].callback({status: 0});
    assert.equal(record.calls.length, 4);
});

test("password preset Save allows one request, retains the draft on failure, and refreshes the preset grid", async function () {
    const search = makeForm({target: "#data-table-tblItemPreset", "action-route": "itemPreset/search"});
    search[0] = {
        id: "frmSearchItemPreset",
        isConnected: true,
        querySelectorAll: () => [{name: "search", defaultValue: "Stored filter"}]
    };
    const table = makeElement();
    table[0] = {isConnected: true};
    const {actions, record} = setup({
        activeTab: {"tab-route": "itemManager/index", "tab-index": 7},
        elements: {"#frmSearchItemPreset": search, "#data-table-tblItemPreset": table}
    });
    document.body = {};
    const save = {disabled: false, focus() { document.activeElement = this; }};
    const dialog = {querySelector: () => save, classList: {contains: name => name === "sp-password-preset"}};
    const form = makeForm({"action-route": "itemPreset/saveEdit/42"});
    form[0] = {isConnected: true};
    form.attr("id", "frmItemPreset");
    form.attr("data-unconfirmed-message", "The save could not be confirmed.");
    form.closest = selector => selector === ".sp-item-preset-dialog" ? [dialog] : [];
    form.serialize = () => "type=account.password&length=37";

    save.focus();
    actions.appMgmt.save(form);
    actions.appMgmt.save(form);
    assert.equal(record.calls.length, 1);
    assert.equal(form.attr("aria-busy"), "true");
    assert.equal(save.disabled, true);
    const attempt = record.calls[0];
    assert.equal(attempt.opts.data, "type=account.password&length=37&sk=sk");
    assert.equal(attempt.opts.useStructuredErrors, true);
    document.activeElement = document.body;
    attempt.callbackError();
    attempt.resolve();
    await Promise.resolve();
    assert.deepEqual(record.errors, ["The save could not be confirmed."]);
    assert.equal(record.magnificClosed, 0);
    assert.equal(record.calls[1].opts.url, "/index.php?r=itemPreset/search");
    assert.equal(record.calls[1].opts.data, "search=Stored+filter");
    assert.equal(document.activeElement, save);
    assert.equal(save.disabled, false);
    assert.equal(form.attr("aria-busy"), undefined);

    actions.appMgmt.save(form);
    const rejected = record.calls[2];
    const response = {status: 1, description: "Invalid length", messages: []};
    rejected.callback(response);
    rejected.resolve();
    await Promise.resolve();
    assert.deepEqual(record.out, [response]);
    assert.equal(record.magnificClosed, 0);
    assert.equal(record.calls.length, 3);

    actions.appMgmt.save(form);
    const confirmed = record.calls[3];
    confirmed.callback({status: 0});
    confirmed.resolve();
    await Promise.resolve();
    assert.equal(record.magnificClosed, 1);
    assert.equal(record.calls[4].opts.url, "/index.php?r=itemPreset/search");
    assert.equal(record.calls.length, 5);
});

test("appMgmt.save closes the form without opening a token modal on metadata-only update", function () {
    const context = setup();
    const $form = makeForm({"action-route": "authToken/saveEdit/42"});

    context.actions.appMgmt.save($form);
    context.record.calls[0].callback({
        status: "OK",
        description: "Authorization updated",
        data: null
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.magnificClosed, 1);
    assert.equal(context.record.dialogs.length, 0);
});

test("appMgmt.save closes and refreshes User Edit when its warning confirms a commit", function () {
    for (const [status, committed, shouldRefresh] of [[2, true, true], ["WARNING", true, true], [2, false, false]]) {
        const context = setup({activeTab: {"tab-route": "accessManager/index", "tab-index": 1}});
        const form = makeForm({"action-route": "user/saveEdit/42"});

        context.actions.appMgmt.save(form);
        const response = {status, description: "Password change email could not be sent", data: {committed}};
        context.record.calls[0].callback(response);

        assert.deepEqual(context.record.out, [response]);
        assert.equal(context.record.magnificClosed, shouldRefresh ? 1 : 0);
        assert.equal(context.record.calls.length, shouldRefresh ? 2 : 1);
        if (shouldRefresh) {
            assert.match(context.record.calls[1].opts.url, /accessManager/);
        }
    }
});

test("appMgmt.save does not close the form or open a token modal on error status", function () {
    const context = setup();
    const $form = makeForm({"action-route": "authToken/saveCreate"});

    context.actions.appMgmt.save($form);
    context.record.calls[0].callback({
        status: 1,
        description: "Validation error",
        data: null
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.magnificClosed, 0);
    assert.equal(context.record.dialogs.length, 0);
});

test("file.download sends PDFs and other files to the authenticated download request", async function () {
    const {actions} = setup();
    const downloads = [];
    globalThis.sysPassApp.sk.get = function () {};
    globalThis.sysPassApp.util.getUrl = globalThis.sysPass.Util(log).getUrl;
    globalThis.sysPassApp.requests.downloadAttachment = async function (url) {
        downloads.push(url);
        return false;
    };

    for (const id of [3, 4]) {
        const control = makeElement({
            "action-route": "accountFile/download",
            "item-id": id
        });
        control.next = () => ({text() {}});
        await actions.file.download(control);
    }

    assert.deepEqual(downloads, [
        "/index.php?r=accountFile/download/3",
        "/index.php?r=accountFile/download/4"
    ]);
});

test("file.download updates the adjacent status and clears the busy control on completion", async function (t) {
    const {actions} = setup();
    const control = makeElement({"action-route": "accountFile/download", "item-id": 3});
    const events = [];
    const timeouts = t.mock.method(globalThis, "setTimeout", (callback) => ({callback}));
    const cancelled = t.mock.method(globalThis, "clearTimeout", () => {});
    let finish;
    globalThis.sysPassApp.config.LANG[79] = "Downloading file";
    globalThis.sysPassApp.config.LANG[80] = "Download started";
    const status = {0: {isConnected: true}, text: (message) => events.push(message)};
    control.next = (selector) => {
        assert.equal(selector, "[data-file-download-status]");
        return status;
    };
    globalThis.sysPassApp.requests.downloadAttachment = () => new Promise(resolve => {
        events.push("request");
        finish = resolve;
    });

    for (const success of [true, true, false]) {
        events.length = 0;
        const pending = actions.file.download(control);
        assert.equal(control.attr("aria-busy"), "true");
        assert.equal(control.attr("aria-disabled"), "true");
        await actions.file.download(control);
        assert.deepEqual(events, ["Downloading file", "request"]);

        finish(success);
        await pending;
        assert.equal(control.attr("aria-busy"), undefined);
        assert.equal(control.attr("aria-disabled"), undefined);
        assert.deepEqual(events, success
            ? ["Downloading file", "request", "Download started"]
            : ["Downloading file", "request", ""]);
    }

    assert.equal(timeouts.mock.callCount(), 2);
    for (const call of timeouts.mock.calls) {
        assert.equal(call.arguments[1], 5000);
        assert.ok(cancelled.mock.calls.some(({arguments: [timer]}) => timer === call.result));
    }

    const pending = actions.file.download(control);
    finish(true);
    await pending;
    timeouts.mock.calls[2].result.callback();
    assert.deepEqual(events.slice(-2), ["Download started", ""]);

    const active = actions.file.download(control);
    finish(true);
    await active;
    actions.file.clearDownloadTimers({querySelectorAll: () => [status[0]]});
    assert.equal(cancelled.mock.calls.at(-1).arguments[0], timeouts.mock.calls[3].result);

    const late = actions.file.download(control);
    status[0].isConnected = false;
    finish(true);
    await late;
    assert.equal(timeouts.mock.callCount(), 4);
});

function deleteControl(list) {
    const control = makeElement({"action-route": "accountFile/delete", "item-id": 77});
    control.closest = selector => {
        assert.equal(selector, "#list-account-files");
        return list;
    };
    return control;
}

test("file.delete refreshes only the originating mounted list and supersedes its pending read", async t => {
    const {setupAccountView} = await import("../../public/js/views/account-view.mjs");
    const {actions, record, listAccountFiles: files} = setup();
    sysPassApp.actions = actions;
    const {componentHandler} = globalThis;
    t.after(() => { globalThis.componentHandler = componentHandler; });
    globalThis.componentHandler = {upgradeElements() {}, downgradeElements() {}};
    files.length = 1;
    const root = {
        isConnected: true,
        querySelectorAll: () => [],
        find: selector => selector === "#list-account-files" ? files : {off() {}, bootstrapMaterialDatePicker() {}}
    };
    const dispose = setupAccountView(root);
    const aborted = [];
    record.calls[0].xhr.abort = () => { aborted.push(0); record.calls[0].resolve(); };
    actions.file.delete(deleteControl(files));
    record.dialogs[0].positive.onClick();
    record.calls[1].callback({status: 0});
    assert.equal(record.calls.length, 3);
    assert.deepEqual(aborted, [0]);
    await record.calls[0].xhr;
    assert.equal(record.calls[0].opts.isCurrent(), false);
    const refresh = record.calls[2];
    assert.equal(refresh.opts.url, "/index.php?r=accountFile/list/10");
    assert.equal(refresh.opts.method, "get");
    assert.equal(refresh.opts.type, "html");
    refresh.xhr.abort = () => aborted.push(2);
    actions.file.delete(deleteControl(files));
    record.dialogs[1].positive.onClick();
    dispose();
    assert.equal(refresh.opts.isCurrent(), false);
    assert.deepEqual(aborted, [0, 2]);
    files[0].isConnected = false;
    assert.equal(record.calls[3].opts.isCurrent(), false);
    files.dataMap["item-id"] = 11;
    record.calls[3].callback({status: 0});
    assert.equal(record.calls.length, 4);
});

test("file.delete waits for confirmation and reports success", function () {
    const context = setup();
    const control = deleteControl(context.listAccountFiles);

    context.actions.file.delete(control);
    assert.equal(context.record.dialogs.length, 1);
    assert.equal(context.record.calls.length, 0);

    context.record.dialogs[0].positive.onClick();
    assert.equal(context.record.calls.length, 1);
    assert.equal(context.record.calls[0].opts.method, "get");
    assert.equal(context.record.calls[0].opts.url, "/index.php?r=accountFile/delete/77");

    context.record.calls[0].callback({status: 0, description: "File deleted", data: null});
    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.out[0].description, "File deleted");
    assert.equal(context.record.calls.length, 1);
});

test("file.delete passes ERROR and WARNING to msg.out without reloading #list-account-files", function () {
    for (const status of [1, 2]) {
        const context = setup();
        const control = deleteControl(context.listAccountFiles);

        context.actions.file.delete(control);
        context.record.dialogs[0].positive.onClick();
        assert.equal(context.record.calls.length, 1);

        context.record.calls[0].callback({status: status, description: "Delete outcome", data: null});
        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, status);
        assert.equal(context.record.calls.length, 1);
    }
});

test("file.delete cancel reports cancellation without dispatching a request", function () {
    const context = setup();
    const control = deleteControl(context.listAccountFiles);

    context.actions.file.delete(control);
    context.record.dialogs[0].negative.onClick({preventDefault: function () {}});

    assert.equal(context.record.calls.length, 0);
    assert.deepEqual(context.record.errors, ["Cancel"]);
});

test("appMgmt.delete dispatches single delete on confirm and refreshes the active tab on OK, ERROR and WARNING", function () {
    for (const outcome of [
        {status: 0, description: "Value deleted"},
        {status: 1, description: "Delete error"},
        {status: 2, description: "Delete warning"}
    ]) {
        const context = setup({
            activeTab: {"tab-index": 7, "tab-route": "itemManager/index"}
        });
        const control = makeElement({"action-route": "itemPreset/delete", "item-id": 42});

        context.actions.appMgmt.delete(control);
        assert.equal(context.record.dialogs.length, 1);
        assert.equal(context.record.calls.length, 0);

        context.record.dialogs[0].positive.onClick({preventDefault: function () {}});
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.calls[0].opts.method, "get");
        assert.equal(context.record.calls[0].opts.url, "/index.php?r=itemPreset/delete/42");
        assert.deepEqual(context.record.calls[0].opts.data, {items: []});

        context.record.calls[0].callback({
            status: outcome.status,
            description: outcome.description,
            data: null
        });
        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, outcome.status);
        assert.equal(context.record.out[0].description, outcome.description);
        assert.equal(context.record.calls.length, 2);
        assert.equal(context.record.calls[1].opts.method, "get");
        assert.equal(context.record.calls[1].opts.type, "html");
        assert.equal(context.record.calls[1].opts.url, "/index.php?r=itemManager/index&tabIndex=7");
    }
});

test("appMgmt.delete builds bulk delete route without trailing item id and sends items[]", function () {
    const selectedRows = [
        makeElement({"item-id": 11}),
        makeElement({"item-id": 22})
    ];
    const gridTable = makeElement();
    gridTable.find = function (selector) {
        if (selector === ".is-selected") {
            return makeCollection(selectedRows);
        }
        return this;
    };

    const context = setup({
        activeTab: {"tab-index": 7, "tab-route": "itemManager/index"},
        elements: {"#data-table-tblItemPreset": gridTable}
    });
    const control = makeElement({
        "action-route": "itemPreset/delete",
        "selection": "#data-table-tblItemPreset"
    });

    context.actions.appMgmt.delete(control);
    assert.equal(context.record.dialogs.length, 1);

    context.record.dialogs[0].positive.onClick({preventDefault: function () {}});
    assert.equal(context.record.calls.length, 1);
    assert.equal(context.record.calls[0].opts.method, "get");
    assert.equal(context.record.calls[0].opts.url, "/index.php?r=itemPreset/delete");
    assert.deepEqual(context.record.calls[0].opts.data, {items: [11, 22]});
});

test("appMgmt.delete aborts without dialog or request when bulk selection is empty", function () {
    const gridTable = makeElement();
    gridTable.find = function (selector) {
        if (selector === ".is-selected") {
            return makeCollection([]);
        }
        return this;
    };

    const context = setup({
        activeTab: {"tab-index": 7, "tab-route": "itemManager/index"},
        elements: {"#data-table-tblItemPreset": gridTable}
    });
    const control = makeElement({
        "action-route": "itemPreset/delete",
        "selection": "#data-table-tblItemPreset"
    });

    context.actions.appMgmt.delete(control);
    assert.equal(context.record.dialogs.length, 0);
    assert.equal(context.record.calls.length, 0);
});

test("appMgmt.delete cancel reports cancellation without dispatching a request", function () {
    const context = setup({
        activeTab: {"tab-index": 7, "tab-route": "itemManager/index"}
    });
    const control = makeElement({"action-route": "itemPreset/delete", "item-id": 42});

    context.actions.appMgmt.delete(control);
    assert.equal(context.record.dialogs.length, 1);
    context.record.dialogs[0].negative.onClick({preventDefault: function () {}});

    assert.equal(context.record.calls.length, 0);
    assert.deepEqual(context.record.errors, ["Cancel"]);
});

test("main.getNotices renders notice badge with semantic warning class", function () {
    const notices = makeElement();
    const context = setup({elements: {"#notices": notices}});

    context.actions.main.getNotices();
    context.record.calls[0].callback({
        status: 0,
        data: [{title: "Notice 1"}]
    });

    const badge = notices.children[0].children[0];
    assert.match(badge.className, /sp-color-text--warning/);
    assert.doesNotMatch(badge.className, /mdl-color-text--amber-200/);
});

test("notification.save ignores repeat submissions until the request settles and permits retry", async function () {
    for (const route of ["notification/saveCreate", "notification/saveEdit/42"]) {
        const disabled = makeElement();
        disabled.attr("disabled", "disabled");
        const {actions, record} = setup({elements: {'button[form="frmNotices"]': disabled}});
        const form = makeForm({route});
        const save = $('button[form="frmNotices"]:enabled');

        actions.notification.save(form);
        actions.notification.save(form);
        assert.equal(record.calls.length, 1);
        record.calls[0].callback({status: 1, description: "A target is needed"});
        record.calls[0].resolve();
        await Promise.resolve();
        assert.equal(disabled.attr("disabled"), "disabled");
        assert.equal(save.attr("disabled"), undefined);

        actions.notification.save(form);
        assert.equal(record.calls.length, 2);
        assert.equal(save.attr("disabled"), "disabled");
        record.calls[1].reject(new Error("Transport failed"));
        await Promise.resolve();
        assert.equal(save.attr("disabled"), undefined);

        actions.notification.save(form);
        assert.equal(record.calls.length, 3);
    }
});

test("notification.save closes popup, refreshes list, and reloads badge after list resolves on status 0", async function () {
    for (const route of ["notification/saveCreate", "notification/saveEdit/42"]) {
        const context = setup();
        const $form = makeForm({
            "route": route,
            "action-next": "notification/index"
        });
        $form.serialize = function () {
            return "notification_type=notice&notification_component=test";
        };

        context.actions.notification.save($form);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.calls[0].opts.url, "/index.php?r=" + route);
        assert.equal(
            context.record.calls[0].opts.data,
            "notification_type=notice&notification_component=test&sk=sk"
        );

        context.record.calls[0].callback({
            status: 0,
            description: "Notification saved",
            data: null
        });

        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].description, "Notification saved");
        assert.equal(context.record.magnificClosed, 1);
        assert.equal(context.record.calls.length, 2);
        assert.equal(context.record.calls[1].opts.method, "get");
        assert.equal(context.record.calls[1].opts.type, "html");
        assert.equal(context.record.calls[1].opts.url, "/index.php?r=notification/index");

        await Promise.resolve();
        assert.equal(context.record.calls.length, 2);

        context.record.calls[1].resolve();
        await Promise.resolve();
        assert.equal(context.record.calls.length, 3);
        assert.equal(context.record.calls[2].opts.method, "get");
        assert.equal(context.record.calls[2].opts.useLoading, false);
        assert.equal(context.record.calls[2].opts.url, "/index.php?r=items/notifications");
    }
});

test("notification.save keeps popup open and skips list/badge reload on ERROR and WARNING", async function () {
    for (const outcome of [
        {status: 1, description: "Validation error"},
        {status: 2, description: "Save warning"}
    ]) {
        const context = setup();
        const $form = makeForm({
            "route": "notification/saveCreate",
            "action-next": "notification/index"
        });
        $form.serialize = function () {
            return "notification_type=notice";
        };

        context.actions.notification.save($form);
        assert.equal(context.record.calls.length, 1);

        context.record.calls[0].callback({
            status: outcome.status,
            description: outcome.description,
            data: null
        });
        await Promise.resolve();

        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, outcome.status);
        assert.equal(context.record.out[0].description, outcome.description);
        assert.equal(context.record.magnificClosed, 0);
        assert.equal(context.record.calls.length, 1);
    }
});

test("notification removal confirms scope, sends one POST and refreshes the last submitted grid and badge", async function () {
    for (const action of ["dismiss", "delete"]) {
        const {actions, record, form, control, table} = setupNotificationGrid();
        const label = action === "dismiss" ? "Dismiss for me" : "Remove for everyone";
        control.dataMap["action-route"] = "notification/" + action;
        control.dataMap.confirm = label + "?";
        control.attr("aria-label", label);
        actions.notification.search(form);
        form.serialize = () => "search=draft";
        actions.notification[action](control);
        const dialog = record.dialogs[0];
        assert.equal(dialog.confirmation, true);
        assert.equal(dialog.positive.title, label);
        assert.equal(dialog.text, label + "?");
        assert.equal(record.calls.length, 1);
        dialog.positive.onClick();
        actions.notification[action](makeElement(control.dataMap));
        assert.equal(record.dialogs.length, 1);
        const write = record.calls[1];
        assert.equal(write.opts.url, "/index.php?r=notification/" + action + "/5");
        assert.equal(write.opts.method, "post");
        assert.deepEqual(write.opts.data, {items: [], sk: "sk", isAjax: 1});
        write.callback({status: 0, description: "Done", data: {succeeded: 1, failed: 0, ids: [5]}});
        write.resolve();
        await Promise.resolve();
        assert.equal(control.attr("aria-busy"), "true");
        assert.deepEqual(record.out, ["Done"]);
        assert.equal(record.calls[2].opts.data, "search=Audit&start=20&count=10&sk=sk");
        assert.equal(record.calls[3].opts.url, "/index.php?r=items/notifications");
        form.elements = {start: {}};
        document.activeElement = null;
        record.calls[2].callback({status: 0, data: {html: "remaining", start: 10}});
        record.calls[2].resolve();
        await Promise.resolve();
        assert.deepEqual(table.htmlValues, ["remaining"]);
        assert.equal(form.elements.start.value, 10);
        assert.equal(control.attr("aria-busy"), undefined);
    }
});

test("notification removal submits selected IDs and reports partial success without a success toast", function () {
    for (const [action, description, message] of [
        ["dismiss", "%1$d of %2$d", "1 of 2"],
        ["delete", "%2$d 件中 %1$d 件の通知を処理しました。", "2 件中 1 件の通知を処理しました。"]
    ]) {
        const {actions, table, record} = setupNotificationGrid();
        table.find = () => makeCollection([11, 22].map(id => makeElement({"item-id": id})));
        const control = makeElement({
            "action-route": "notification/" + action, selection: "#data-table-tblNotifications"
        });
        control.attr("title", "Selected");
        sysPassApp.msg.warn = (message, options) => record.warnings = {message, options};
        actions.notification[action](control);
        assert.equal(record.dialogs[0].positive.title, "Selected");
        record.dialogs[0].positive.onClick();
        const write = record.calls[0];
        assert.equal(write.opts.method, "post");
        assert.equal(write.opts.url, "/index.php?r=notification/" + action);
        assert.deepEqual(write.opts.data.items, [11, 22]);
        write.callback({status: 2, description, data: {succeeded: 1, failed: 1, ids: [11]}});
        assert.deepEqual(record.warnings, {message, options: {escapeHtml: true}});
        assert.deepEqual(record.out, []);
        assert.deepEqual(record.calls.slice(1).map(call => call.opts.url),
            ["/index.php?r=notification/search", "/index.php?r=items/notifications"]);
    }
});

test("notification removal keeps rows on rejection or malformed success and releases the pending guard", async function () {
    for (const response of [
        null, {status: 1, description: "Denied"},
        {status: 0, description: "Done", data: {succeeded: 1, failed: 0, ids: [99]}}
    ]) {
        const {actions, record, control} = setupNotificationGrid();
        control.dataMap["action-route"] = "notification/dismiss";
        actions.notification.dismiss(control);
        record.dialogs[0].positive.onClick();
        if (response) {
            record.calls[0].callback(response);
            record.calls[0].resolve();
            assert.deepEqual(record.errors, [response.status === 1 ? "Denied" : "There was an error"]);
        } else {
            record.calls[0].reject();
        }
        await Promise.resolve();
        assert.deepEqual(record.out, []);
        assert.ok(!record.calls.some(call => call.opts.url.includes("notification/search")));
        actions.notification.dismiss(control);
        assert.equal(record.dialogs.length, 2);
    }
});

test("notification removal skips empty selections and cancellation is silent", function () {
    const {actions, record, table, control} = setupNotificationGrid();
    table.find = () => makeCollection([]);
    actions.notification.dismiss(makeElement({selection: "#data-table-tblNotifications"}));
    assert.equal(record.dialogs.length, 0);
    actions.notification.delete(control);
    assert.equal(record.dialogs[0].negative.title, "Cancel");
    assert.equal(record.dialogs[0].negative.onClick, undefined);
    assert.deepEqual(record.calls, []);
    assert.deepEqual(record.errors, []);
});

test("user.savePassword dispatches POST, displays status via msg.out, and closes popup on status 0", function () {
    const context = setup();
    const $form = makeForm({"action-route": "user/saveEditPass/42"});
    $form.serialize = function () {
        return "password=encrypted&password_repeat=encrypted";
    };

    context.actions.user.savePassword($form);
    assert.equal(context.record.calls.length, 1);
    assert.equal(context.record.calls[0].opts.method, "post");
    assert.equal(context.record.calls[0].opts.url, "/index.php?r=user/saveEditPass/42");
    assert.equal(
        context.record.calls[0].opts.data,
        "password=encrypted&password_repeat=encrypted&sk=sk"
    );

    context.record.calls[0].callback({
        status: 0,
        description: "Password updated",
        data: null
    });

    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.out[0].description, "Password updated");
    assert.equal(context.record.magnificClosed, 1);
});

test("user.savePassword keeps popup open and displays status via msg.out on ERROR and WARNING", function () {
    for (const outcome of [
        {status: 1, description: "Password error"},
        {status: 2, description: "Password warning"}
    ]) {
        const context = setup();
        const $form = makeForm({"action-route": "user/saveEditPass/42"});
        $form.serialize = function () {
            return "password=encrypted&password_repeat=encrypted";
        };

        context.actions.user.savePassword($form);
        assert.equal(context.record.calls.length, 1);

        context.record.calls[0].callback({
            status: outcome.status,
            description: outcome.description,
            data: null
        });

        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, outcome.status);
        assert.equal(context.record.out[0].description, outcome.description);
        assert.equal(context.record.magnificClosed, 0);
    }
});

test("user.savePassword handles null, undefined, and non-object responses without throwing", function () {
    for (const malformed of [null, undefined, "", 42]) {
        const context = setup();
        const $form = makeForm({"action-route": "user/saveEditPass/42"});
        $form.serialize = function () {
            return "password=encrypted&password_repeat=encrypted";
        };

        context.actions.user.savePassword($form);
        assert.equal(context.record.calls.length, 1);

        assert.doesNotThrow(function () {
            context.record.calls[0].callback(malformed);
        });

        assert.equal(context.record.out.length, 0);
        assert.equal(context.record.magnificClosed, 0);
    }
});

test("account.listFiles injects valid HTML list and empty-state fragments", function () {
    for (const html of [
        "<div id=\"files-wrap\"><ul class=\"mdl-list\"><li>file.txt</li></ul></div>",
        "<div id=\"files-wrap\"><ul class=\"mdl-list\"></ul></div>\n<div class=\"noRes round\">There are no linked files for the account</div>"
    ]) {
        const context = setup();

        context.actions.account.listFiles(context.listAccountFiles);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.calls[0].opts.method, "get");
        assert.equal(context.record.calls[0].opts.type, "html");
        assert.equal(context.record.calls[0].opts.url, "/index.php?r=accountFile/list/10");
        assert.equal(typeof context.record.calls[0].callbackError, "function");

        context.record.calls[0].callback(html);
        assert.deepEqual(context.listAccountFiles.htmlValues, [html]);
        assert.equal(context.record.out.length, 0);
        assert.equal(context.record.errors.length, 0);
        assert.equal(context.listAccountFiles.children.length, 0);
    }
});

test("account.listFiles injects data.html from a JSON OK envelope without injecting raw JSON", function () {
    for (const payload of [
        JSON.stringify({status: "OK", description: "", data: {html: "<div id=\"files-wrap\">ok</div>"}}),
        {status: 0, description: "", data: {html: "<div id=\"files-wrap\">ok</div>"}}
    ]) {
        const context = setup();

        context.actions.account.listFiles(context.listAccountFiles);
        context.record.calls[0].callback(payload);

        assert.deepEqual(context.listAccountFiles.htmlValues, ["<div id=\"files-wrap\">ok</div>"]);
        assert.equal(context.record.out.length, 0);
        assert.equal(context.record.errors.length, 0);
    }
});

test("account.listFiles handles JSON ActionResponse error, warning, and status 10 without injecting raw JSON", function () {
    const cases = [
        {
            raw: JSON.stringify({
                status: "ERROR",
                description: "You don't have permission to access this account <script>",
                messages: [],
                data: null
            }),
            expectedStatus: 1,
            expectedDescription: "You don't have permission to access this account <script>"
        },
        {
            raw: JSON.stringify({
                status: "WARNING",
                description: "File list warning",
                messages: [],
                data: null
            }),
            expectedStatus: 2,
            expectedDescription: "File list warning"
        },
        {
            raw: {status: 10, description: "Session finished", data: null},
            expectedStatus: 10,
            expectedDescription: "Session finished"
        }
    ];

    for (const item of cases) {
        const context = setup();

        context.actions.account.listFiles(context.listAccountFiles);
        context.record.calls[0].callback(item.raw);

        assert.deepEqual(context.listAccountFiles.htmlValues, []);
        assert.equal(context.listAccountFiles.emptied, true);
        assert.equal(context.listAccountFiles.children.length, 1);
        assert.equal(context.listAccountFiles.children[0].tagName, "p");
        assert.equal(context.listAccountFiles.children[0].className, "error round");
        assert.equal(context.listAccountFiles.children[0].textContent, item.expectedDescription);
        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, item.expectedStatus);
        assert.equal(context.record.out[0].description, item.expectedDescription.replace("<script>", "&lt;script&gt;"));
        assert.equal(context.record.errors.length, 0);
    }
});

test("account.listFiles rejects OK JSON without HTML, non-object JSON, plain-text errors, and empty/malformed payloads", function () {
    const cases = [
        {
            payload: JSON.stringify({status: "OK", description: "Files management disabled", data: null}),
            expectedText: "Files management disabled"
        },
        {
            payload: "[]",
            expectedText: "There was an error"
        },
        {
            payload: "null",
            expectedText: "There was an error"
        },
        {
            payload: "{\"status\":\"ERROR\"",
            expectedText: "There was an error"
        },
        {
            payload: "You don't have permission to access this account",
            expectedText: "You don't have permission to access this account"
        },
        {
            payload: "Denied <b>test</b>",
            expectedText: "Denied <b>test</b>"
        },
        {
            payload: "Files management disabled",
            expectedText: "Files management disabled"
        },
        {
            payload: "",
            expectedText: "There was an error"
        },
        {
            payload: null,
            expectedText: "There was an error"
        },
        {
            payload: undefined,
            expectedText: "There was an error"
        }
    ];

    for (const item of cases) {
        const context = setup();

        context.actions.account.listFiles(context.listAccountFiles);
        assert.doesNotThrow(function () {
            context.record.calls[0].callback(item.payload);
        });

        assert.deepEqual(context.listAccountFiles.htmlValues, []);
        assert.equal(context.listAccountFiles.emptied, true);
        assert.equal(context.listAccountFiles.children.length, 1);
        assert.equal(context.listAccountFiles.children[0].className, "error round");
        assert.equal(context.listAccountFiles.children[0].textContent, item.expectedText);
        assert.equal(context.record.out.length, 0);
        assert.deepEqual(context.record.errors, [item.expectedText]);
    }
});

test("account.listFiles handles transport and HTTP error callbacks without overwriting #content", function () {
    const context = setup();

    context.actions.account.listFiles(context.listAccountFiles);
    assert.equal(typeof context.record.calls[0].callbackError, "function");

    context.record.calls[0].callbackError();

    assert.deepEqual(context.content.htmlValues, []);
    assert.equal(context.content.emptied, false);
    assert.deepEqual(context.listAccountFiles.htmlValues, []);
    assert.equal(context.listAccountFiles.emptied, true);
    assert.equal(context.listAccountFiles.children.length, 1);
    assert.equal(context.listAccountFiles.children[0].className, "error round");
    assert.equal(context.listAccountFiles.children[0].textContent, "There was an error");
    assert.deepEqual(context.record.errors, ["There was an error"]);
});

test("config.import serializes form with sk and routes OK, ERROR, and WARNING envelopes to msg.out only", function () {
    for (const outcome of [
        {status: 0, description: "Import complete"},
        {status: 1, description: "Import failed"},
        {status: 2, description: "Import warning"}
    ]) {
        const context = setup();
        const $form = makeForm({"action-route": "configImport/import"});
        $form.serialize = function () {
            return "import_type=xml";
        };

        context.actions.config.import($form);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.calls[0].opts.method, undefined);
        assert.equal(context.record.calls[0].opts.url, "/index.php?r=configImport/import");
        assert.equal(context.record.calls[0].opts.data, "import_type=xml&sk=sk");

        context.record.calls[0].callback({
            status: outcome.status,
            description: outcome.description,
            data: null
        });

        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, outcome.status);
        assert.equal(context.record.out[0].description, outcome.description);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.magnificClosed, 0);
        assert.deepEqual(context.content.htmlValues, []);
        assert.deepEqual(context.resContent.htmlValues, []);
    }
});

test("config.import handles null, undefined, and non-object responses without calling msg.out or throwing", function () {
    for (const malformed of [null, undefined, "", 42]) {
        const context = setup();
        const $form = makeForm({"action-route": "configImport/import"});
        $form.serialize = function () {
            return "import_type=xml";
        };

        context.actions.config.import($form);
        assert.equal(context.record.calls.length, 1);

        assert.doesNotThrow(function () {
            context.record.calls[0].callback(malformed);
        });

        assert.equal(context.record.out.length, 0);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.magnificClosed, 0);
    }
});

test("manual master password hash refresh action is unavailable", function () {
    assert.equal(setup().actions.config.refreshMpass, undefined);
    assert.equal(setup().actions.config.masterpass, undefined);
    const bundle = readFileSync(new URL("../../public/js/app-actions.min.js", import.meta.url), "utf8");
    assert.doesNotThrow(function () { new Script(bundle); });
    assert.doesNotMatch(bundle, /refreshMpass\s*:/);
    assert.doesNotMatch(bundle, /config:masterpass/);
});

test("config.mailCheck serializes data-src form with sk and routes OK, ERROR, and WARNING envelopes to msg.out only", function () {
    for (const outcome of [
        {status: 0, description: "Mail configuration OK"},
        {status: 1, description: "Mail connection error"},
        {status: 2, description: "Mail check warning"}
    ]) {
        const $form = makeForm();
        $form.serialize = function () {
            return "mail_server=smtp.example.com";
        };
        const context = setup({
            elements: {"#frmMail": $form}
        });
        const control = makeElement({
            "action-route": "configMail/check",
            "src": "#frmMail"
        });

        context.actions.config.mailCheck(control);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.calls[0].opts.method, undefined);
        assert.equal(context.record.calls[0].opts.url, "/index.php?r=configMail/check");
        assert.equal(context.record.calls[0].opts.data, "mail_server=smtp.example.com&sk=sk");

        context.record.calls[0].callback({
            status: outcome.status,
            description: outcome.description,
            data: null
        });

        assert.equal(context.record.out.length, 1);
        assert.equal(context.record.out[0].status, outcome.status);
        assert.equal(context.record.out[0].description, outcome.description);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.magnificClosed, 0);
        assert.deepEqual(context.content.htmlValues, []);
        assert.deepEqual(context.resContent.htmlValues, []);
    }
});

test("config.mailCheck handles null, undefined, and non-object responses without calling msg.out or throwing", function () {
    for (const malformed of [null, undefined, "", 42]) {
        const $form = makeForm();
        $form.serialize = function () {
            return "mail_server=smtp.example.com";
        };
        const context = setup({
            elements: {"#frmMail": $form}
        });
        const control = makeElement({
            "action-route": "configMail/check",
            "src": "#frmMail"
        });

        context.actions.config.mailCheck(control);
        assert.equal(context.record.calls.length, 1);

        assert.doesNotThrow(function () {
            context.record.calls[0].callback(malformed);
        });

        assert.equal(context.record.out.length, 0);
        assert.equal(context.record.calls.length, 1);
        assert.equal(context.record.magnificClosed, 0);
    }
});

test("user.savePassword prevents duplicate submission while in flight, toggles button loading state, and closes dialog on OK", function () {
    const submitBtn = makeElement();
    submitBtn.removeAttr = function (key) {
        delete this.attrs[key];
        return this;
    };
    submitBtn.prop = function (key, value) {
        this[key] = value;
        return this;
    };
    const context = setup({
        elements: {
            "button[form='frmUpdUsrPass']": submitBtn
        }
    });
    const $form = makeElement({"action-route": "user/saveEditPass/1"});
    $form.attr("id", "frmUpdUsrPass");
    $form.removeAttr = function (key) {
        delete this.attrs[key];
        return this;
    };
    $form.serialize = function () {
        return "password=enc1&password_repeat=enc1&isAjax=1";
    };

    context.actions.user.savePassword($form);
    assert.equal(context.record.calls.length, 1);
    assert.equal($form.attr("data-submitting"), "1");
    assert.equal(submitBtn.attr("disabled"), "disabled");
    assert.equal(submitBtn.attr("aria-busy"), "true");
    assert.equal(submitBtn.classesAdded.includes("is-loading"), true);

    // Second invocation while in-flight is ignored
    context.actions.user.savePassword($form);
    assert.equal(context.record.calls.length, 1);

    // Error response re-enables form and button without closing dialog
    context.record.calls[0].callback({status: 1, description: "Passwords do not match"});
    assert.equal($form.attr("data-submitting"), undefined);
    assert.equal(submitBtn.attr("disabled"), undefined);
    assert.equal(submitBtn.attr("aria-busy"), undefined);
    assert.equal(context.record.magnificClosed, 0);

    // Re-submit and resolve with OK
    context.actions.user.savePassword($form);
    assert.equal(context.record.calls.length, 2);
    context.record.calls[1].callback({status: 0, description: "Password updated"});
    assert.equal($form.attr("data-submitting"), undefined);
    assert.equal(context.record.magnificClosed, 1);
});

function makeRichElement(dataMap) {
    const el = makeElement(dataMap);
    el.length = 1;
    el.textValues = [];
    el.focused = 0;
    el.shown = null;
    el.removeAttr = function (key) {
        delete this.attrs[key];
        return this;
    };
    el.prop = function (key, value) {
        this[key] = value;
        return this;
    };
    el.text = function (value) {
        if (value !== undefined) {
            this.textValues.push(value);
            this.textContent = String(value);
            return this;
        }
        return this.textContent || "";
    };
    el.show = function () {
        this.shown = true;
        return this;
    };
    el.hide = function () {
        this.shown = false;
        return this;
    };
    el.focus = function () {
        this.focused += 1;
    };
    return el;
}

test("main.install locks duplicate submits, toggles running status, handles error/fail, and shows success", async function () {
    const submitBtn = makeRichElement();
    const feedbackTitle = makeRichElement();
    const feedbackText = makeRichElement();
    const feedbackIcon = makeRichElement();
    const feedback = makeRichElement();
    feedback.find = function (sel) {
        if (sel === ".sp-alert__title") return feedbackTitle;
        if (sel === ".sp-alert__text") return feedbackText;
        if (sel === ".sp-alert__icon") return feedbackIcon;
        return makeRichElement();
    };
    const running = makeRichElement();
    running.attr("hidden", "hidden");

    const context = setup({
        elements: {
            "#btnInstall": submitBtn,
            "#install-feedback": feedback,
            "#install-running-status": running
        }
    });

    const $form = makeRichElement({"route": "install/install"});
    $form.serialize = function () {
        return "adminlogin=admin";
    };

    context.actions.main.install($form);
    assert.equal(context.record.calls.length, 1);
    assert.equal($form.attr("data-submitting"), "1");
    assert.equal(submitBtn.attr("disabled"), "disabled");
    assert.equal(submitBtn.attr("aria-busy"), "true");
    assert.equal(running.attr("hidden"), undefined);

    // Duplicate call while submitting is ignored
    context.actions.main.install($form);
    assert.equal(context.record.calls.length, 1);

    // Validation error restores form and renders feedback text
    context.record.calls[0].callback({status: 1, description: "DB connection failed", data: "Check host"});
    assert.equal($form.attr("data-submitting"), undefined);
    assert.equal(submitBtn.attr("disabled"), undefined);
    assert.equal(running.attr("hidden"), "hidden");
    assert.equal(feedback.attr("hidden"), undefined);
    assert.equal(feedbackTitle.textContent, "DB connection failed");
    assert.equal(feedbackText.textContent, "Check host");

    // Transport error callback also recovers safely without leaking internals
    context.actions.main.install($form);
    assert.equal(context.record.calls.length, 2);
    context.record.calls[1].callbackError();
    assert.equal($form.attr("data-submitting"), undefined);
    assert.equal(submitBtn.attr("disabled"), undefined);
    assert.equal(running.attr("hidden"), "hidden");
    assert.equal(feedbackTitle.textContent, "There was an error");

    // Successful install clears loading/aria-busy while keeping disabled + data-submitting during redirect
    context.actions.main.install($form);
    const origInstallTimeout = globalThis.setTimeout;
    globalThis.setTimeout = () => 1;
    try {
        context.record.calls[2].callback({status: "OK", description: "Installation finished", data: null});
    } finally {
        globalThis.setTimeout = origInstallTimeout;
    }
    assert.equal(submitBtn.attr("aria-busy"), undefined);
    assert.equal(submitBtn.attr("disabled"), "disabled");
    assert.equal($form.attr("data-submitting"), "1");
});

test("main.upgrade prevents duplicate execution, toggles running state, clears security code on error, and shows success", function () {
    const submitBtn = makeRichElement();
    const feedbackTitle = makeRichElement();
    const feedbackText = makeRichElement();
    const feedbackIcon = makeRichElement();
    const feedback = makeRichElement();
    feedback.find = function (sel) {
        if (sel === ".sp-alert__title") return feedbackTitle;
        if (sel === ".sp-alert__text") return feedbackText;
        if (sel === ".sp-alert__icon") return feedbackIcon;
        return makeRichElement();
    };
    const running = makeRichElement();
    running.attr("hidden", "hidden");
    const keyWrap = makeRichElement();
    const keyInput = makeRichElement();
    keyInput.val("bad-code");
    keyInput.parent = function () {
        return keyWrap;
    };
    const chkConfirm = makeRichElement();
    chkConfirm[0] = {checked: true, focus: function () {}};

    const context = setup({
        elements: {
            "#btnChange": submitBtn,
            "#upgrade-feedback": feedback,
            "#upgrade-running-status": running,
            "#chkConfirm": chkConfirm
        }
    });

    const $form = makeRichElement({"action-route": "upgrade/upgrade"});
    $form.find = function (sel) {
        if (sel === ":input[name=key]") return keyInput;
        return {length: 0, val: function () {}};
    };
    $form.serialize = function () {
        return "key=bad-code&chkConfirm=on";
    };

    context.actions.main.upgrade($form);
    assert.equal(context.record.dialogs.length, 1);
    assert.equal(context.record.calls.length, 0);
    assert.equal(running.attr("hidden"), "hidden");

    context.record.dialogs[0].positive.onClick({preventDefault: function () {}});
    assert.equal(context.record.calls.length, 1);
    assert.equal($form.attr("data-submitting"), "1");
    assert.equal(submitBtn.attr("disabled"), "disabled");
    assert.equal(running.attr("hidden"), undefined);

    // Duplicate form trigger while in flight does not open another dialog or dispatch
    context.actions.main.upgrade($form);
    assert.equal(context.record.dialogs.length, 1);
    assert.equal(context.record.calls.length, 1);

    // Wrong key clears key value, restores button with aria-disabled, hides running, displays error
    context.record.calls[0].callback({status: 1, description: "Wrong security code", data: null});
    assert.equal(keyInput.val(), "");
    assert.equal($form.attr("data-submitting"), undefined);
    assert.equal(submitBtn.attr("disabled"), undefined);
    assert.equal(submitBtn.attr("aria-disabled"), "true");
    assert.equal(running.attr("hidden"), "hidden");
    assert.equal(feedback.attr("hidden"), undefined);
    assert.equal(feedbackTitle.textContent, "Wrong security code");
    assert.equal(context.record.out.length, 0);
    assert.equal(keyInput.attr("aria-invalid"), "true");
    assert.equal(keyWrap.classesAdded.includes("is-invalid"), true);

    // Re-run and succeed
    keyInput.val("valid-code");
    context.actions.main.upgrade($form);
    assert.equal(context.record.dialogs.length, 2);
    context.record.dialogs[1].positive.onClick({preventDefault: function () {}});
    assert.equal(context.record.calls.length, 2);

    const origSetTimeout = globalThis.setTimeout;
    const timeouts = [];
    globalThis.setTimeout = function (fn, ms) {
        timeouts.push(ms);
        return 1;
    };
    try {
        context.record.calls[1].callback({
            status: 0,
            description: "Application successfully updated",
            data: ["You will be redirected to log in within 5 seconds"]
        });
    } finally {
        globalThis.setTimeout = origSetTimeout;
    }

    assert.equal(running.attr("hidden"), "hidden");
    assert.equal(submitBtn.attr("aria-busy"), undefined);
    assert.equal(submitBtn.attr("disabled"), "disabled");
    assert.equal($form.attr("data-submitting"), "1");
    assert.equal(feedback.classesAdded.includes("sp-alert--success"), true);
    assert.equal(feedbackTitle.textContent, "Application successfully updated");
    assert.equal(feedbackText.textContent, "You will be redirected to log in within 5 seconds");
    assert.equal(timeouts.includes(5000), true);
});

test("account.delete, appMgmt.delete, notification.check, notification.delete, and track.unlock do not issue follow-up requests on status 10", function () {
    // account.delete
    {
        const ctx = setup();
        const control = makeElement({"action-route": "account/delete", "item-id": 5});
        ctx.actions.account.delete(control);
        ctx.record.dialogs[0].positive.onClick({preventDefault: function () {}});
        assert.equal(ctx.record.calls.length, 1);
        ctx.record.calls[0].callback({status: 10, description: "session"});
        assert.equal(ctx.record.out.length, 1);
        assert.equal(ctx.record.calls.length, 1);
    }

    // appMgmt.delete
    {
        const ctx = setup({activeTab: {"tab-route": "config/index", "tab-index": 0}});
        const control = makeElement({"action-route": "user/delete", "item-id": 5});
        ctx.actions.appMgmt.delete(control);
        ctx.record.dialogs[0].positive.onClick({preventDefault: function () {}});
        assert.equal(ctx.record.calls.length, 1);
        ctx.record.calls[0].callback({status: 10, description: "session"});
        assert.equal(ctx.record.out.length, 1);
        assert.equal(ctx.record.calls.length, 1);
    }

    // notification.check
    {
        const ctx = setup();
        const control = makeElement({"action-route": "notification/check", "item-id": 5, "action-next": "notification/index"});
        ctx.actions.notification.check(control);
        ctx.record.calls[0].callback({status: 10, description: "session"});
        assert.equal(ctx.record.out.length, 1);
        assert.equal(ctx.record.calls.length, 1);
    }

    // notification.delete
    {
        const ctx = setup();
        const control = makeElement({"action-route": "notification/delete", "item-id": 5, "action-next": "notification/index"});
        ctx.actions.notification.delete(control);
        ctx.record.dialogs[0].positive.onClick({preventDefault: function () {}});
        assert.equal(ctx.record.calls.length, 1);
        ctx.record.calls[0].callback({status: 10, description: "session"});
        assert.equal(ctx.record.out.length, 1);
        assert.equal(ctx.record.calls.length, 1);
    }

    // track.unlock
    {
        const ctx = setup({activeTab: {"tab-route": "track/index", "tab-index": 0}});
        const control = makeElement({"action-route": "track/unlock", "item-id": 5});
        ctx.actions.track.unlock(control);
        ctx.record.calls[0].callback({status: 10, description: "session"});
        assert.equal(ctx.record.out.length, 1);
        assert.equal(ctx.record.calls.length, 1);
    }
});

test("account.save prevents duplicate concurrent submissions and restores submit button state on failure", function () {
    const submitBtn = makeElement();
    const ownerDocument = {body: {}};
    ownerDocument.activeElement = ownerDocument.body;
    const button = {
        isConnected: true,
        ownerDocument,
        focus() { ownerDocument.activeElement = this; }
    };
    submitBtn[0] = button;
    submitBtn.propValue = false;
    submitBtn.prop = function (name, value) {
        if (value === undefined) {
            return this[name + "Value"];
        }
        this[name + "Value"] = value;
        return this;
    };
    submitBtn.removeAttr = function (key) {
        delete this.attrs[key];
        return this;
    };

    const context = setup({
        elements: {
            "button[form='frmEditPass']": submitBtn
        }
    });

    const $form = makeForm({"action-route": "account/saveEditPass", "item-id": 42});
    $form.attr("id", "frmEditPass");
    $form.removeAttr = function (key) {
        delete this.attrs[key];
        return this;
    };

    context.actions.account.save($form);
    assert.equal(context.record.calls.length, 1);
    assert.equal($form.attr("data-submitting"), "1");
    assert.equal(submitBtn.attr("disabled"), "disabled");
    assert.equal(submitBtn.attr("aria-busy"), "true");
    assert.equal(submitBtn.classesAdded.includes("is-loading"), true);

    // Concurrent duplicate submission is ignored while first request is in flight
    context.actions.account.save($form);
    assert.equal(context.record.calls.length, 1);

    // Non-zero response restores button and form submitting state
    context.record.calls[0].callback({status: 1, description: "Invalid password", data: null});
    assert.equal($form.attr("data-submitting"), undefined);
    assert.equal(submitBtn.attr("disabled"), undefined);
    assert.equal(submitBtn.attr("aria-busy"), undefined);
    assert.equal(submitBtn.classesRemoved.includes("is-loading"), true);
    assert.equal(ownerDocument.activeElement, button);

    // A later rejection must leave focus where the user moved it.
    const otherControl = {};
    context.actions.account.save($form);
    ownerDocument.activeElement = otherControl;
    context.record.calls[1].callback({status: 1, description: "Invalid password", data: null});
    assert.equal(ownerDocument.activeElement, otherControl);

    // A response for a form that has since been replaced must not move focus.
    context.actions.account.save($form);
    ownerDocument.activeElement = ownerDocument.body;
    button.isConnected = false;
    context.record.calls[2].callback({status: 1, description: "Invalid password", data: null});
    assert.equal(ownerDocument.activeElement, ownerDocument.body);
});

function createDomStubEnvironment() {
    class StubNode {
        constructor(tagName) {
            this.tagName = tagName.toUpperCase();
            this.attrs = {};
            this.classes = new Set();
            this.style = {};
            this.children = [];
            this.parentNode = null;
            this.listeners = {};
            this.textContent = "";
            this.hidden = false;
            this.focusedCount = 0;
            this.offsetWidth = 100;
            this.offsetHeight = 36;
            this.scrollHeight = 100;
            this.clientHeight = 100;
            this.scrollWidth = 100;
            this.clientWidth = 100;
        }
        getAttribute(name) {
            return Object.prototype.hasOwnProperty.call(this.attrs, name) ? this.attrs[name] : null;
        }
        setAttribute(name, value) {
            const val = String(value);
            this.attrs[name] = val;
            if (name === "class") {
                this.classes = new Set(val.split(/\s+/).filter(Boolean));
            }
        }
        removeAttribute(name) {
            delete this.attrs[name];
        }
        hasAttribute(name) {
            return Object.prototype.hasOwnProperty.call(this.attrs, name);
        }
        appendChild(child) {
            if (child.parentNode) {
                child.parentNode.children = child.parentNode.children.filter((c) => c !== child);
            }
            child.parentNode = this;
            this.children.push(child);
            return child;
        }
        detachSelf() {
            if (this.parentNode) {
                this.parentNode.children = this.parentNode.children.filter((c) => c !== this);
                this.parentNode = null;
            }
        }
        contains(target) {
            if (!target) return false;
            if (target === this) return true;
            return this.children.some((c) => c.contains(target));
        }
        getClientRects() {
            return this.hidden ? [] : [{width: this.offsetWidth, height: this.offsetHeight}];
        }
        focus() {
            this.focusedCount += 1;
            activeEl = this;
        }
        matchesSelector(sel) {
            if (sel === "#box-popup") return this.attrs.id === "box-popup";
            if (sel === "img") return this.tagName === "IMG";
            if (sel === "pre") return this.tagName === "PRE";
            if (sel === "h2") return this.tagName === "H2";
            if (sel === ".title") return this.classes.has("title");
            if (sel === ".btn-popup-close") return this.classes.has("btn-popup-close");
            if (sel === ".sp-attachment-preview__body") return this.classes.has("sp-attachment-preview__body");
            if (sel === ".sp-attachment-preview__error") return this.classes.has("sp-attachment-preview__error");
            return false;
        }
        findAll(sel) {
            const result = [];
            const visit = (node) => {
                for (const child of node.children) {
                    if (child.matchesSelector(sel)) {
                        result.push(child);
                    }
                    visit(child);
                }
            };
            visit(this);
            return result;
        }
        querySelectorAll(sel) {
            const parts = sel.split(",").map((s) => s.trim());
            const result = [];
            const visit = (node) => {
                for (const child of node.children) {
                    const isButton = child.tagName === "BUTTON" && !child.hasAttribute("disabled");
                    const hasTabIndex = child.hasAttribute("tabindex") && child.getAttribute("tabindex") !== "-1";
                    if (parts.some((p) => (p.startsWith("button") && isButton) || (p.includes("[tabindex]") && hasTabIndex))) {
                        result.push(child);
                    }
                    visit(child);
                }
            };
            visit(this);
            return result;
        }
    }

    let activeEl = null;
    let bodyNode = new StubNode("body");

    function parseSimpleHtml(html) {
        const root = new StubNode("div");
        const stack = [root];
        const tokenRe = /<\/([a-zA-Z0-9]+)\s*>|<([a-zA-Z0-9]+)([^>]*?)\s*(\/?)>|([^<]+)/g;
        let m;
        while ((m = tokenRe.exec(html)) !== null) {
            if (m[1]) {
                if (stack.length > 1) stack.pop();
            } else if (m[2]) {
                const node = new StubNode(m[2]);
                const attrRe = /([a-zA-Z0-9_-]+)(?:="([^"]*)")?/g;
                let a;
                while ((a = attrRe.exec(m[3])) !== null) {
                    const val = (a[2] || "").replace(/&quot;/g, '"').replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&amp;/g, "&");
                    node.setAttribute(a[1], val);
                }
                stack[stack.length - 1].appendChild(node);
                if (!m[4] && node.tagName !== "IMG") {
                    stack.push(node);
                }
            } else if (m[5]) {
                const txt = m[5].replace(/&quot;/g, '"').replace(/&lt;/g, "<").replace(/&gt;/g, ">").replace(/&amp;/g, "&");
                stack[stack.length - 1].textContent += txt;
            }
        }
        return root.children;
    }

    function wrap(nodes) {
        const list = Array.isArray(nodes) ? nodes : (nodes ? [nodes] : []);
        const api = Object.assign(list, {
            find(sel) {
                const found = [];
                for (const n of list) {
                    found.push(...n.findAll(sel));
                }
                return wrap(found);
            },
            first() {
                return wrap(list[0] ? [list[0]] : []);
            },
            attr(name, val) {
                if (val === undefined) return list[0] ? list[0].getAttribute(name) : undefined;
                for (const n of list) n.setAttribute(name, val);
                return api;
            },
            removeAttr(name) {
                for (const n of list) n.removeAttribute(name);
                return api;
            },
            addClass(cls) {
                for (const n of list) {
                    for (const c of cls.split(/\s+/).filter(Boolean)) n.classes.add(c);
                    n.attrs.class = Array.from(n.classes).join(" ");
                }
                return api;
            },
            hasClass(cls) {
                return Boolean(list[0] && list[0].classes.has(cls));
            },
            html(val) {
                if (val === undefined) return "";
                for (const n of list) {
                    n.children = [];
                    for (const child of parseSimpleHtml(String(val))) {
                        n.appendChild(child);
                    }
                }
                return api;
            },
            text(val) {
                if (val === undefined) return list[0] ? list[0].textContent : "";
                for (const n of list) n.textContent = String(val);
                return api;
            },
            append(...items) {
                if (!list[0]) return api;
                for (const item of items) {
                    const children = Array.isArray(item) ? item : [item];
                    for (const c of children) list[0].appendChild(c);
                }
                return api;
            },
            detach() {
                for (const n of list) n.detachSelf();
                return api;
            },
            hide() {
                for (const n of list) {
                    n.hidden = true;
                    n.style.display = "none";
                }
                return api;
            },
            show() {
                for (const n of list) {
                    n.hidden = false;
                    delete n.style.display;
                }
                return api;
            },
            css(props) {
                if (typeof props === "object") {
                    for (const n of list) Object.assign(n.style, props);
                }
                return api;
            },
            on(ev, fn) {
                for (const n of list) {
                    n.listeners[ev] = n.listeners[ev] || [];
                    n.listeners[ev].push(fn);
                }
                return api;
            },
            one(ev, fn) {
                return api.on(ev, fn);
            },
            off(ev) {
                for (const n of list) {
                    if (!ev) n.listeners = {};
                    else delete n.listeners[ev];
                }
                return api;
            },
            trigger(ev, payload) {
                for (const n of list) {
                    for (const [k, fns] of Object.entries(n.listeners)) {
                        if (k === ev || k.startsWith(ev + ".")) {
                            fns.forEach((fn) => fn.call(n, payload));
                        }
                    }
                }
                return api;
            }
        });
        return api;
    }

    return {
        StubNode,
        wrap,
        getActive: () => activeEl,
        setActive: (n) => { activeEl = n; },
        getBody: () => bodyNode,
        resetBody: () => { bodyNode = new StubNode("body"); activeEl = bodyNode; }
    };
}

test("file.view opens stabilized preview dialog via Magnific Popup with Close preview button, zero resizeImage, focus containment, and focus restoration", async function () {
    const context = setup();
    const dom = createDomStubEnvironment();
    const mfpCalls = [];
    let currentContent = null;
    let resizeCalls = 0;

    globalThis.sysPassApp.config.LANG[77] = "Close preview";
    globalThis.sysPassApp.util.resizeImage = function () {
        resizeCalls += 1;
        return {width: 48, height: 48};
    };

    const origDocument = globalThis.document;
    globalThis.document = Object.assign({}, origDocument, {
        get body() { return dom.getBody(); },
        get activeElement() { return dom.getActive(); },
        contains(el) {
            return dom.getBody().contains(el) || (currentContent ? currentContent[0].contains(el) : false);
        }
    });

    const bgOverlay = dom.wrap([new dom.StubNode("div")]);
    const wrapEl = dom.wrap([new dom.StubNode("div")]);

    globalThis.$ = function (sel) {
        if (sel && typeof sel === "object") {
            return Array.isArray(sel) ? sel : dom.wrap([sel]);
        }
        if (sel === "#box-popup") {
            return currentContent && currentContent[0].getAttribute("id") === "box-popup"
                ? currentContent
                : dom.wrap([]);
        }
        const tagMatch = /^<([a-zA-Z0-9]+)>$/.exec(String(sel));
        if (tagMatch) {
            return dom.wrap([new dom.StubNode(tagMatch[1])]);
        }
        return dom.wrap([]);
    };
    globalThis.$.contains = function (parent, target) {
        return parent && typeof parent.contains === "function" ? parent.contains(target) : false;
    };

    const mfpInstance = {
        bgOverlay,
        wrap: wrapEl
    };
    globalThis.$.magnificPopup = {
        instance: mfpInstance,
        open(opts) {
            mfpCalls.push(opts);
            currentContent = opts.items.src;
            if (opts.callbacks && opts.callbacks.open) {
                opts.callbacks.open.call(mfpInstance);
            }
        },
        close() {
            context.record.magnificClosed += 1;
            const prevOpts = mfpCalls[mfpCalls.length - 1];
            if (prevOpts && prevOpts.callbacks && prevOpts.callbacks.close) {
                prevOpts.callbacks.close.call(mfpInstance);
            }
            currentContent = null;
        }
    };

    const invokeBtn = new dom.StubNode("button");
    invokeBtn.setAttribute("type", "button");
    dom.getBody().appendChild(invokeBtn);
    invokeBtn.focus();

    const $obj = dom.wrap([invokeBtn]);
    $obj.data = function (key) {
        if (key === "action-route") return "accountFile/view";
        if (key === "item-id") return 55;
        return undefined;
    };

    // Repeated open/close cycles
    for (let cycle = 1; cycle <= 2; cycle++) {
        context.actions.file.view($obj);
        assert.equal(context.record.calls.length, cycle);
        assert.equal(context.record.calls[cycle - 1].opts.url, "/index.php?r=accountFile/view/55");

        const html = '<div id="box-popup" class="image sp-dialog sp-attachment-preview sp-attachment-preview--image" role="dialog" aria-modal="true" aria-labelledby="box-popup-title">'
            + '<div class="sp-attachment-preview__header">'
            + '<div class="title" id="box-popup-title" role="heading" aria-level="2">small-&lt;test&gt;.png</div>'
            + '<button type="button" class="btn-popup-close sp-attachment-preview__close" title="Close preview" aria-label="Close preview"><i class="material-icons" aria-hidden="true">close</i></button>'
            + '</div>'
            + '<div class="sp-attachment-preview__body"><img class="sp-attachment-preview__img" alt="small-&lt;test&gt;.png" src="data:image/png;base64,QUJD"/></div>'
            + '</div>';

        context.record.calls[cycle - 1].callback({status: 0, data: {html}});

        assert.equal(resizeCalls, 0);
        assert.equal(mfpCalls.length, cycle);
        const openOpts = mfpCalls[cycle - 1];
        assert.equal(openOpts.showCloseBtn, false);
        assert.equal(openOpts.enableEscapeKey, true);
        assert.equal(openOpts.closeOnBgClick, false);
        assert.equal(openOpts.autoFocusLast, false);

        const $popup = $("#box-popup");
        assert.equal($popup.length, 1);
        assert.equal($popup.attr("role"), "dialog");
        assert.equal($popup.attr("aria-modal"), "true");
        assert.equal($popup.attr("aria-labelledby"), "box-popup-title");
        assert.equal($popup[0].style.width, undefined);

        const closeBtn = $popup.find(".btn-popup-close")[0];
        assert.ok(closeBtn);
        assert.equal(closeBtn.getAttribute("aria-label"), "Close preview");
        assert.equal(dom.getActive(), closeBtn);

        // Non-overflowing body does not add extra tabindex
        assert.equal($popup.find(".sp-attachment-preview__body").attr("tabindex"), null);

        // Tab and Shift+Tab trap focus inside popup
        let tabPrevented = false;
        $popup.trigger("keydown", {
            key: "Tab",
            shiftKey: false,
            preventDefault() { tabPrevented = true; }
        });
        assert.equal(tabPrevented, true);
        assert.equal(dom.getActive(), closeBtn);

        // Escape dismisses popup
        let prevented = false;
        let stopped = false;
        $popup.trigger("keydown", {
            key: "Escape",
            preventDefault() { prevented = true; },
            stopPropagation() { stopped = true; }
        });
        assert.equal(prevented, true);
        assert.equal(stopped, true);
        assert.equal(context.record.magnificClosed, cycle);

        await new Promise((resolve) => setTimeout(resolve, 10));
        assert.equal(dom.getActive(), invokeBtn);
    }
});

test("file.view ignores non-OK/warning responses and missing HTML cleanly without opening popup", function () {
    const context = setup();
    let opened = 0;
    globalThis.$.magnificPopup = {
        open() { opened += 1; },
        close() {}
    };

    const $obj = makeElement({"action-route": "accountFile/view", "item-id": 88});
    context.actions.file.view($obj);

    // Unsupported preview type (WARNING = 2)
    context.record.calls[0].callback({status: 2, description: "File not supported for preview", data: null});
    assert.equal(opened, 0);
    assert.equal(context.record.out.length, 1);
    assert.equal(context.record.out[0].status, 2);

    // Unavailable / denied attachment (ERROR = 1)
    context.actions.file.view($obj);
    context.record.calls[1].callback({status: 1, description: "You don't have permission to access this account", data: null});
    assert.equal(opened, 0);
    assert.equal(context.record.out.length, 2);

    // Malformed / missing data.html
    context.actions.file.view($obj);
    assert.doesNotThrow(() => {
        context.record.calls[2].callback(null);
        context.record.calls[2].callback({status: 0, data: null});
    });
    assert.equal(opened, 0);
    assert.equal(context.record.errors.length, 1);
});

test("file.view normalizes legacy fragments safely without HTML injection and handles broken image error", function () {
    const context = setup();
    const dom = createDomStubEnvironment();
    let currentContent = null;
    globalThis.sysPassApp.config.LANG[77] = "Close preview";

    globalThis.$ = function (sel) {
        if (sel && typeof sel === "object") {
            return Array.isArray(sel) ? sel : dom.wrap([sel]);
        }
        if (sel === "#box-popup") {
            return currentContent || dom.wrap([]);
        }
        const tagMatch = /^<([a-zA-Z0-9]+)>$/.exec(String(sel));
        if (tagMatch) {
            return dom.wrap([new dom.StubNode(tagMatch[1])]);
        }
        return dom.wrap([]);
    };
    const mfpInstance = {
        bgOverlay: dom.wrap([new dom.StubNode("div")]),
        wrap: dom.wrap([new dom.StubNode("div")])
    };
    globalThis.$.magnificPopup = {
        instance: mfpInstance,
        open(opts) {
            currentContent = opts.items.src;
            if (opts.callbacks && opts.callbacks.open) opts.callbacks.open.call(mfpInstance);
        },
        close() {}
    };

    const $obj = makeElement({"action-route": "accountFile/view", "item-id": 91});
    context.actions.file.view($obj);
    context.record.calls[0].callback({
        status: 0,
        data: {
            html: '<img src="data:image/png;base64,BAD" alt="legacy &lt;tag&gt;.png"/><div class="title">legacy &lt;tag&gt;.png</div>'
        }
    });

    const $popup = $("#box-popup");
    assert.equal($popup.length, 1);
    assert.equal($popup.attr("role"), "dialog");
    assert.equal($popup.find(".title").text(), "legacy <tag>.png");
    assert.equal($popup.find(".btn-popup-close").attr("aria-label"), "Close preview");

    // Simulate broken image decode error
    $popup.find("img").trigger("error");
    assert.equal($popup.find("img")[0].hidden, true);
    const errEl = $popup.find(".sp-attachment-preview__error")[0];
    assert.ok(errEl);
    assert.equal(errEl.textContent, "There was an error");
});

test("file.view re-evaluates scrollable body accessibility on window resize and unbinds listener on close", function () {
    const context = setup();
    const dom = createDomStubEnvironment();
    let currentContent = null;
    const origDocument = globalThis.document;
    const origWindow = globalThis.window;
    const hasOwnWindow = Object.prototype.hasOwnProperty.call(globalThis, "window");
    const windowNode = new dom.StubNode("window");

    globalThis.sysPassApp.config.LANG[77] = "Close preview";
    globalThis.window = windowNode;
    globalThis.document = Object.assign({}, origDocument, {
        get body() { return dom.getBody(); },
        get activeElement() { return dom.getActive(); },
        contains(el) {
            return dom.getBody().contains(el) || (currentContent ? currentContent[0].contains(el) : false);
        }
    });

    globalThis.$ = function (sel) {
        if (sel && typeof sel === "object") {
            return Array.isArray(sel) ? sel : dom.wrap([sel]);
        }
        if (sel === "#box-popup") {
            return currentContent && currentContent[0].getAttribute("id") === "box-popup"
                ? currentContent
                : dom.wrap([]);
        }
        const tagMatch = /^<([a-zA-Z0-9]+)>$/.exec(String(sel));
        if (tagMatch) {
            return dom.wrap([new dom.StubNode(tagMatch[1])]);
        }
        return dom.wrap([]);
    };

    const mfpCalls = [];
    const mfpInstance = {
        bgOverlay: dom.wrap([new dom.StubNode("div")]),
        wrap: dom.wrap([new dom.StubNode("div")])
    };
    globalThis.$.magnificPopup = {
        instance: mfpInstance,
        open(opts) {
            mfpCalls.push(opts);
            currentContent = opts.items.src;
            if (opts.callbacks && opts.callbacks.open) {
                opts.callbacks.open.call(mfpInstance);
            }
        },
        close() {
            context.record.magnificClosed += 1;
            const prevOpts = mfpCalls[mfpCalls.length - 1];
            if (prevOpts && prevOpts.callbacks && prevOpts.callbacks.close) {
                prevOpts.callbacks.close.call(mfpInstance);
            }
            currentContent = null;
        }
    };

    try {
        const $obj = makeElement({"action-route": "accountFile/view", "item-id": 77});
        context.actions.file.view($obj);

        const html = '<div id="box-popup" class="image sp-dialog sp-attachment-preview sp-attachment-preview--image" role="dialog" aria-modal="true" aria-labelledby="box-popup-title">'
            + '<div class="sp-attachment-preview__header">'
            + '<div class="title" id="box-popup-title" role="heading" aria-level="2">portrait.png</div>'
            + '<button type="button" class="btn-popup-close sp-attachment-preview__close" title="Close preview" aria-label="Close preview"><i class="material-icons" aria-hidden="true">close</i></button>'
            + '</div>'
            + '<div class="sp-attachment-preview__body"><img class="sp-attachment-preview__img" alt="portrait.png" src="data:image/png;base64,QUJD"/></div>'
            + '</div>';

        context.record.calls[0].callback({status: 0, data: {html}});

        const $body = $("#box-popup").find(".sp-attachment-preview__body").first();
        const bodyEl = $body[0];

        // Initially non-overflowing
        assert.equal($body.attr("tabindex"), null);
        assert.equal($body.attr("role"), null);
        assert.equal($body.attr("aria-labelledby"), null);

        // Listener registered under resize.spPreviewScroll
        assert.ok(Array.isArray(windowNode.listeners["resize.spPreviewScroll"]));
        assert.equal(windowNode.listeners["resize.spPreviewScroll"].length, 1);

        // Simulate viewport shrink / zoom causing vertical overflow
        bodyEl.scrollHeight = 500;
        bodyEl.clientHeight = 200;
        $(window).trigger("resize");

        assert.equal($body.attr("tabindex"), "0");
        assert.equal($body.attr("role"), "region");
        assert.equal($body.attr("aria-labelledby"), "box-popup-title");

        // Simulate viewport growth removing overflow
        bodyEl.scrollHeight = 150;
        bodyEl.clientHeight = 200;
        $(window).trigger("resize");

        assert.equal($body.attr("tabindex"), null);
        assert.equal($body.attr("role"), null);
        assert.equal($body.attr("aria-labelledby"), null);

        // Closing popup unbinds resize.spPreviewScroll handler
        $.magnificPopup.close();
        assert.equal(windowNode.listeners["resize.spPreviewScroll"], undefined);
        assert.doesNotThrow(() => {
            bodyEl.scrollHeight = 500;
            $(window).trigger("resize");
        });
        assert.equal($body.attr("tabindex"), null);
    } finally {
        globalThis.document = origDocument;
        if (hasOwnWindow) {
            globalThis.window = origWindow;
        } else {
            delete globalThis.window;
        }
    }
});

test("export initializes the configuration view after replacing the active tab set", function () {
    const {actions, content, record} = setup({
        activeTab: {"tab-route": "configManager/index", "tab-index": 5},
        elements: {".mdl-layout__content": {scrollTop: () => 0}}
    });
    const initialized = [];
    const markup = "<section id=\"config-import\"></section>";
    sysPassApp.triggers.views.common = () => initialized.push("common");
    sysPassApp.triggers.views.config = () => {
        assert.equal(content.html(), markup);
        initialized.push("config");
    };

    actions.config.export(makeElement({"action-route": "configBackup/xmlExport"}));
    assert.equal(record.calls[0].opts.url, "/index.php?r=configBackup/xmlExport");
    record.calls[0].callback({status: "OK", data: null});

    assert.equal(record.calls[1].opts.url, "/index.php?r=configManager/index&tabIndex=5");
    record.calls[1].callback(markup);
    assert.deepEqual(initialized, ["common", "config"]);
});

test("export resets its password pair only for the server password mismatch", function () {
    const {actions, record} = setup();
    const form = makeElement({"action-route": "configBackup/xmlExport"});
    let resets = 0;
    form.find = selector => {
        assert.equal(selector, "[name='exportPwd']");
        return {triggerHandler: event => {
            assert.equal(event, "password:clearDraft");
            resets++;
        }};
    };

    actions.config.export(form);
    record.calls[0].callback({status: 1, description: "Export failed", data: null});
    assert.equal(resets, 0);

    actions.config.export(form);
    record.calls[1].callback({status: 1, description: "Localized error",
        data: {code: "EXPORT_PASSWORD_MISMATCH"}});
    assert.equal(resets, 1);
    assert.equal(record.calls.length, 2);
});

test("tabs.save redirects immediately when response data includes a url", function () {
    const context = setup();
    const redirected = [];
    globalThis.sysPassApp.util.redirect = function (url) {
        redirected.push(url);
    };

    const $form = makeElement({"action-route": "configGeneral/save"});
    context.actions.config.save($form);

    assert.equal(context.record.calls.length, 1);
    context.record.calls[0].callback({
        status: "OK",
        description: "Configuration updated",
        data: {url: "index.php?r=login/index"}
    });

    assert.deepEqual(redirected, ["index.php?r=login/index"]);
});

test("user preferences submit once while pending, then apply the confirmed mode and reload", async function (t) {
    const {actions, record} = setup();
    const form = Object.assign(makeElement({"action-route": "userSettingsGeneral/save", reload: 1}), {
        serialize: () => "themeMode="
    });
    const appliedModes = [];
    const redirects = [];
    const pendingReloads = [];
    const originalTimeout = globalThis.setTimeout;
    t.after(() => { globalThis.setTimeout = originalTimeout; });
    globalThis.setTimeout = (reload) => pendingReloads.push(reload);
    sysPassApp.theme.setAppearanceMode = (mode) => appliedModes.push(mode);
    sysPassApp.util.redirect = (url) => redirects.push(url);

    actions.user.saveSettings(form);
    assert.equal(record.calls[0].opts.data, "themeMode=&sk=sk");
    actions.user.saveSettings(form);
    assert.equal(record.calls.length, 1);
    assert.equal(form.attr("aria-busy"), "true");
    record.calls[0].callback({status: "ERROR", description: "Save rejected"});
    await record.calls[0].resolve();
    assert.equal(form.attr("aria-busy"), undefined);
    assert.deepEqual(appliedModes, []);
    assert.deepEqual(pendingReloads, []);

    actions.user.saveSettings(form);
    record.calls[1].callback({status: "OK", data: {themeMode: "dark"}});
    assert.deepEqual(appliedModes, ["dark"]);
    assert.equal(pendingReloads.length, 1);
    pendingReloads[0]();
    assert.deepEqual(redirects, ["index.php"]);
});

test("general configuration submits once while pending, then applies the confirmed mode and refreshes", async function () {
    const {actions, record} = setup({activeTab: {"tab-route": "configManager/index", "tab-index": 0}});
    const form = Object.assign(makeElement({"action-route": "configGeneral/save"}), {
        serialize: () => "site_theme_mode=dark"
    });
    const appliedModes = [];
    sysPassApp.theme.setAppearanceMode = (mode) => appliedModes.push(mode);

    actions.config.save(form);
    assert.equal(record.calls[0].opts.data, "site_theme_mode=dark&sk=sk");
    actions.config.save(form);
    assert.equal(record.calls.length, 1);
    assert.equal(form.attr("aria-busy"), "true");
    record.calls[0].callback({status: "ERROR", data: {themeMode: "auto"}});
    await record.calls[0].resolve();
    assert.equal(form.attr("aria-busy"), undefined);
    assert.deepEqual(appliedModes, []);
    assert.equal(record.calls.length, 1);

    actions.config.save(form);
    record.calls[1].callback({status: "OK", data: {themeMode: "light"}});
    assert.deepEqual(appliedModes, ["light"], "the server resolves a user override before applying the site default");
    assert.equal(record.calls.length, 3, "the current tab refreshes after saving");
});

test("a pending appearance save survives form replacement and blocks both appearance forms", async function () {
    const {actions, record} = setup({activeTab: {"tab-route": "configManager/index", "tab-index": 0}});
    const original = Object.assign(makeElement({"action-route": "configGeneral/save"}), {
        0: {isConnected: true},
        serialize: () => "site_theme_mode=dark"
    });
    const reopened = Object.assign(makeElement({"action-route": "configGeneral/save"}), {
        0: {isConnected: true},
        serialize: () => "site_theme_mode=auto"
    });
    const preferences = makeElement({"action-route": "userSettingsGeneral/save"});
    const appliedModes = [];
    sysPassApp.theme.setAppearanceMode = (mode) => appliedModes.push(mode);

    actions.config.save(original);
    original[0].isConnected = false;
    actions.config.save(reopened);
    actions.user.saveSettings(preferences);
    assert.equal(record.calls.length, 1, "replacement and personal forms must wait for the pending site save");

    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});
    await record.calls[0].resolve();
    assert.equal(record.calls.length, 1, "the original save must not refresh the replacement form");
    assert.deepEqual(appliedModes, ["dark"]);

    actions.config.save(reopened);
    assert.equal(record.calls[1].opts.data, "site_theme_mode=auto&sk=sk");
    record.calls[1].callback({status: "OK", data: {themeMode: "auto"}});
    assert.deepEqual(appliedModes, ["dark", "auto"]);
});

test("a delayed preferences response leaves the reopened draft in place", async function (t) {
    const {actions, record} = setup();
    const origin = Object.assign(makeElement({"action-route": "userSettingsGeneral/save", reload: 1}), {
        0: {isConnected: true},
        serialize: () => "themeMode=dark"
    });
    const reloads = [];
    const redirects = [];
    t.mock.method(globalThis, "setTimeout", (callback) => reloads.push(callback));
    sysPassApp.util.redirect = (url) => redirects.push(url);

    actions.user.saveSettings(origin);
    origin[0].isConnected = false;
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});
    await record.calls[0].resolve();
    reloads.forEach(reload => reload());

    assert.deepEqual(redirects, []);
});

test("a delayed General save leaves a different active Configuration tab alone", function () {
    const {actions, record} = setup({activeTab: {"tab-route": "configManager/index", "tab-index": 0}});
    const panel = {hidden: false};
    const form = Object.assign(makeElement({"action-route": "configGeneral/save"}), {
        0: {isConnected: true, closest: () => panel},
        serialize: () => "site_theme_mode=dark"
    });

    actions.config.save(form);
    panel.hidden = true;
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});

    assert.equal(record.calls.length, 1, "the save must not reload the hidden General panel or other tabs");
});

test("a General refresh in flight is discarded when the user switches tabs", function () {
    const {actions, record} = setup({activeTab: {"tab-route": "configManager/index", "tab-index": 0}});
    const panel = {hidden: false};
    const form = Object.assign(makeElement({"action-route": "configGeneral/save"}), {
        0: {isConnected: true, closest: () => panel},
        serialize: () => "site_theme_mode=dark&session_timeout=600"
    });

    actions.config.save(form);
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});
    const refresh = record.calls[1].opts;
    assert.equal(refresh.addHistory, false);
    assert.equal(refresh.preserveFocus, true);
    assert.equal(refresh.beforeApply(), true);
    panel.hidden = true;
    assert.equal(refresh.beforeApply(), false);
});

test("the confirmed mode reconciles an untouched replacement without losing its other draft fields", async function () {
    const mounted = [];
    const forms = makeCollection(mounted);
    const {actions, record} = setup({elements: {"form[data-appearance-save]": forms}});
    const makePreferences = () => {
        const mode = {value: ""};
        const form = Object.assign(makeElement({"action-route": "userSettingsGeneral/save", reload: 1}), {
            0: {isConnected: true, elements: Object.assign([], {namedItem: () => mode})},
            results: 12,
            serialize: () => `resultsperpage=${form.results}&themeMode=${mode.value}`
        });
        form.attr("data-appearance-save", "themeMode");
        mounted.splice(0, mounted.length, form);
        actions.initAppearanceSaveForms({find: () => forms});
        return {form, mode};
    };

    const original = makePreferences();
    original.mode.value = "dark";
    actions.user.saveSettings(original.form);
    original.form[0].isConnected = false;
    const reopened = makePreferences();
    reopened.form.results = 18;

    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});
    await record.calls[0].resolve();
    assert.equal(reopened.mode.value, "dark");
    assert.equal(reopened.form.results, 18);

    actions.user.saveSettings(reopened.form);
    assert.equal(record.calls[1].opts.data, "resultsperpage=18&sk=sk");
});

test("a settings fragment arriving after the acknowledgement receives the confirmed mode", function (t) {
    globalThis.sysPass.viewBinders = {install() { sysPassApp.triggers.views.common(content); return true; }};
    t.after(() => delete globalThis.sysPass.viewBinders);
    const mounted = [];
    const forms = makeCollection(mounted);
    const {actions, content, record} = setup({elements: {
        "form[data-appearance-save]": forms,
        ".mdl-layout__content": {scrollTop: () => 0}
    }});
    content.find = () => forms;
    sysPassApp.triggers.views.common = actions.initAppearanceSaveForms;

    const original = Object.assign(makeElement({"action-route": "userSettingsGeneral/save", reload: 1}), {
        0: {isConnected: true}, serialize: () => "themeMode=dark"
    });
    original.attr("data-appearance-save", "themeMode");
    actions.user.saveSettings(original);
    actions.user.showSettings(makeElement({"action-route": "userSettingsManager/index"}));
    record.calls[1].opts.beforeSend();
    original[0].isConnected = false;
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});

    const mode = {value: ""};
    const reopened = Object.assign(makeElement(), {
        0: {isConnected: true, elements: {namedItem: () => mode}},
        serialize: () => `themeMode=${mode.value}`
    });
    reopened.attr("data-appearance-save", "themeMode");
    mounted.push(reopened);
    assert.equal(record.calls[1].opts.url, "/index.php?r=userSettingsManager/indexFragment");
    record.calls[1].callback({contains: () => true});

    assert.equal(mode.value, "dark");
    assert.equal(reopened.attr("data-hash"), sysPassApp.util.hash.md5("themeMode=dark"));
});

test("a General refresh replaces only its panel content and restores focus and scroll", function () {
    const {actions, content, record} = setup({activeTab: {"tab-route": "configManager/index", "tab-index": 0}});
    const focused = {id: "btnSave-general"};
    const focusCalls = [];
    const focusReplacement = {focus: options => focusCalls.push(options)};
    const panelContent = Object.assign(makeElement(), {
        find: () => makeCollection([]),
        contains: element => element === focused || element === focusReplacement
    });
    const scrollCalls = [];
    const scroller = {scrollLeft: 0, scrollTop: 180, scrollTo: (...position) => scrollCalls.push(position)};
    const panel = {hidden: false, querySelector: () => panelContent, closest: () => scroller};
    const fragment = {childNodes: [{id: "frmConfig"}]};
    document.activeElement = focused;
    document.querySelector = () => null;
    document.getElementById = () => focusReplacement;
    document.createElement = () => ({
        content: {getElementById: () => ({closest: () => fragment})}
    });
    const form = Object.assign(makeElement({"action-route": "configGeneral/save"}), {
        0: {id: "frmConfig", isConnected: true, elements: [], closest: () => panel},
        serialize: () => "site_theme_mode=dark&session_timeout=600"
    });

    actions.config.save(form);
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});
    record.calls[1].callback("fresh General markup");

    assert.equal(content.emptied, false);
    assert.equal(panelContent.emptied, true);
    assert.deepEqual(panelContent.children, fragment.childNodes);
    assert.deepEqual(focusCalls, [{preventScroll: true}]);
    assert.deepEqual(scrollCalls, [[0, 180]]);
});

test("an appearance-only Preferences change uses the patch and keeps the current page", function (t) {
    const {actions, record} = setup();
    const form = Object.assign(makeElement({"action-route": "userSettingsGeneral/save", reload: 1}), {
        0: {isConnected: true},
        serialize: () => `userlang=en_US&themeMode=${mode}`
    });
    let mode = "";
    form.attr("data-appearance-save", "themeMode");
    const forms = makeCollection([form]);
    actions.initAppearanceSaveForms({find: () => forms});
    mode = "dark";
    const reload = t.mock.method(globalThis, "setTimeout", () => {});

    actions.user.saveSettings(form);
    assert.equal(record.calls[0].opts.data, "userlang=en_US&themeMode=dark&appearanceOnly=1&sk=sk");
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});

    assert.equal(reload.mock.callCount(), 0);
});

test("the scheduled Preferences reload leaves a newer edit in place", async function (t) {
    const {actions, record} = setup();
    let lang = "en_US";
    const form = Object.assign(makeElement({"action-route": "userSettingsGeneral/save", reload: 1}), {
        0: {isConnected: true},
        serialize: () => `userlang=${lang}&themeMode=dark`
    });
    const reloads = [];
    const redirects = [];
    t.mock.method(globalThis, "setTimeout", (callback) => reloads.push(callback));
    sysPassApp.util.redirect = (url) => redirects.push(url);

    actions.user.saveSettings(form);
    record.calls[0].callback({status: "OK", data: {themeMode: "dark"}});
    await record.calls[0].resolve();
    assert.equal(reloads.length, 1);
    lang = "es_ES";
    reloads[0]();

    assert.deepEqual(redirects, []);
});

test("late inline selector refresh belongs only to its original form", () => {
    const trigger = makeElement({"item-dst": "tags", "item-route": "items/tags"});
    trigger[0] = {isConnected: true};
    const select = {isConnected: true, selectize: {load(request) { request(() => {}); }}};
    const {actions, record} = setup({elements: {"#tags": [select]}});
    actions.items.update(trigger);
    const [call] = record.calls;
    select.isConnected = trigger[0].isConnected = false;
    assert.equal(call.opts.isCurrent?.(), false);
    actions.items.update(trigger);
    assert.equal(record.calls.length, 1);
});
