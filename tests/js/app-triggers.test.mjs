// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import {createRequire} from "node:module";
import test from "node:test";

globalThis.sysPass = {};

const require = createRequire(import.meta.url);
require("../../public/js/app-triggers.js");

function makeNode(tag, attrs = {}) {
    return {
        tagName: tag.toLowerCase(),
        attrs: Object.assign({}, attrs),
        classes: new Set(),
        listeners: {},
        value: attrs.value || "",
        checked: Boolean(attrs.checked),
        parentNode: null,
        closestMap: {},
        siblingsList: [],
        selectizeConfig: null,
        length: 1,
        attr(k, v) {
            if (v === undefined) {
                return this.attrs[k];
            }
            this.attrs[k] = String(v);
            return this;
        },
        removeAttr(k) {
            delete this.attrs[k];
            return this;
        },
        addClass(c) {
            c.split(/\s+/).filter(Boolean).forEach((x) => this.classes.add(x));
            return this;
        },
        removeClass(c) {
            c.split(/\s+/).filter(Boolean).forEach((x) => this.classes.delete(x));
            return this;
        },
        hasClass(c) {
            return this.classes.has(c);
        },
        parent() {
            return this.parentNode || makeNode("div");
        },
        closest(sel) {
            return this.closestMap[sel] || makeNode("div");
        },
        siblings() {
            return {length: 0};
        },
        append() {
            return this;
        },
        data() {
            return undefined;
        },
        each(cb) {
            cb.call(this, 0, this);
            return this;
        },
        selectize(opts) {
            this.selectizeConfig = opts;
            return this;
        },
        on(events, cb) {
            events.split(/\s+/).filter(Boolean).forEach((ev) => {
                this.listeners[ev] = this.listeners[ev] || [];
                this.listeners[ev].push(cb);
            });
            return this;
        },
        trigger(ev) {
            (this.listeners[ev] || []).forEach((cb) => cb.call(this, {preventDefault: () => {}}));
            return this;
        }
    };
}

test('account view initializes public-link password controls', function () {
    const publicLink = {length: 1};
    const empty = {length: 0};
    const initialized = [];
    globalThis.$ = (selector) => selector === '#actions.public-link' ? publicLink : empty;
    globalThis.sysPassApp = {theme: {passwordDetect: node => initialized.push(node)}};
    const triggers = globalThis.sysPass.Triggers({info() {}, debug() {}});
    triggers.views.account();
    assert.deepEqual(initialized, [publicLink]);
});

test("views.upgrade syncs #btnChange aria-disabled and toggles invalid styling on input, change, and invalid events", function () {
    const keyWrap = makeNode("div", {class: "mdl-textfield"});
    const keyInput = makeNode("input", {id: "key"});
    keyInput.parentNode = keyWrap;
    keyInput[0] = keyInput;

    const confirmBox = makeNode("div", {class: "sp-upgrade-confirm"});
    const chkConfirm = makeNode("input", {id: "chkConfirm"});
    chkConfirm.closestMap[".sp-upgrade-confirm"] = confirmBox;
    chkConfirm[0] = chkConfirm;

    const btnChange = makeNode("button", {id: "btnChange"});
    const feedback = makeNode("div", {id: "upgrade-feedback", hidden: "hidden"});

    const frmUpgrade = makeNode("form", {id: "frmUpgrade"});
    frmUpgrade.checkValidity = () => keyInput.value.trim() !== "" && chkConfirm.checked;
    frmUpgrade[0] = frmUpgrade;
    frmUpgrade.find = (sel) => {
        if (sel === "#key") return keyInput;
        if (sel === "#chkConfirm") return chkConfirm;
        if (sel === "#btnChange") return btnChange;
        return makeNode("div");
    };

    const elements = {
        "#frmUpgrade": frmUpgrade,
        "#upgrade-feedback": feedback,
        "#btnChange": btnChange,
        "#key": keyInput,
        "#chkConfirm": chkConfirm
    };

    globalThis.$ = (sel) => (typeof sel === "object" && sel !== null ? sel : elements[sel] || makeNode("div"));
    globalThis.$.extend = Object.assign;

    const triggers = globalThis.sysPass.Triggers({info: () => {}, debug: () => {}});
    triggers.views.upgrade();

    assert.equal(btnChange.attr("aria-disabled"), "true");

    // Invalid events highlight both controls
    keyInput.trigger("invalid");
    assert.equal(keyInput.attr("aria-invalid"), "true");
    assert.equal(keyWrap.hasClass("is-invalid"), true);

    chkConfirm.trigger("invalid");
    assert.equal(chkConfirm.attr("aria-invalid"), "true");
    assert.equal(confirmBox.hasClass("is-invalid"), true);

    // Entering key only leaves btnChange aria-disabled="true" until chkConfirm is checked
    keyInput.value = "upgrade-key";
    keyInput.trigger("input");
    assert.equal(keyInput.attr("aria-invalid"), undefined);
    assert.equal(keyWrap.hasClass("is-invalid"), false);
    assert.equal(btnChange.attr("aria-disabled"), "true");

    chkConfirm.checked = true;
    chkConfirm.trigger("change");
    assert.equal(chkConfirm.attr("aria-invalid"), undefined);
    assert.equal(confirmBox.hasClass("is-invalid"), false);
    assert.equal(btnChange.attr("aria-disabled"), undefined);

    // Clearing key or unchecking re-applies aria-disabled="true"
    chkConfirm.checked = false;
    chkConfirm.trigger("change");
    assert.equal(btnChange.attr("aria-disabled"), "true");
});

test("selectDetect forwards aria-describedby from original select to selectize control input", function () {
    const select = makeNode("select", {id: "sel-sitelang", "aria-describedby": "sitelang-hint"});
    const emptySet = {each: () => emptySet, selectize: () => emptySet};
    const container = {
        find(sel) {
            if (sel === ".select-box") return select;
            return emptySet;
        }
    };

    globalThis.$ = (sel) => (typeof sel === "object" && sel !== null ? sel : makeNode("div"));
    globalThis.$.extend = Object.assign;
    globalThis.sysPassApp = {config: {LANG: {51: "Clear"}}};

    const triggers = globalThis.sysPass.Triggers({info: () => {}, debug: () => {}});
    triggers.selectDetect(container);

    const wrapper = makeNode("div");
    const controlInput = makeNode("input", {id: "sel-sitelang-selectized"});
    select.selectizeConfig.onInitialize.call({
        $wrapper: [wrapper],
        $input: [select],
        $control_input: controlInput
    });

    assert.equal(controlInput.attr("aria-describedby"), "sitelang-hint");
});

test("scrolling a results table dismisses its open TOTP actions", function (t) {
    t.after(() => delete globalThis.CSS);
    globalThis.CSS = {supports: selector => selector === "selector(:popover-open)"};
    const body = new EventTarget();
    const wrapper = {0: body, on: () => wrapper};
    let closed = 0;
    const menu = {hidePopover: () => closed++};
    const table = {
        matches: selector => selector === ".sp-table-scroll",
        querySelector: selector => selector === "[data-totp-controls]:popover-open" ? menu : null
    };
    const scroll = target => {
        const event = new Event("scroll");
        Object.defineProperty(event, "target", {value: target});
        body.dispatchEvent(event);
    };

    globalThis.$ = () => wrapper;
    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    scroll({matches: () => false});
    assert.equal(closed, 0);
    scroll(table);
    assert.equal(closed, 1);
});

test("recovery code regeneration waits for confirmation and submits the original action once", function (t) {
    const handlers = {};
    const body = {
        on(event, selector, handler) {
            handlers[selector] = handler;
            return this;
        },
        one() {}
    };
    const submitter = {
        dataset: {confirm: "Existing codes become invalid", confirmTitle: "Regenerate?", confirmLabel: "Regenerate", cancel: "Cancel"},
        focus() {},
        setAttribute() {}
    };
    let pending = false;
    let posts = 0;
    const progress = {textContent: ""};
    const form = {
        isConnected: true,
        dataset: {pending: "Updating"},
        hasAttribute: name => name === "data-totp-pending" && pending,
        setAttribute: () => { pending = true; },
        querySelector: () => progress,
        querySelectorAll: () => [submitter],
        requestSubmit(button) {
            assert.equal(button, submitter);
            submit();
        }
    };
    function submit() {
        let prevented = false;
        handlers["[data-totp-management]"].call(form, {
            originalEvent: {submitter},
            preventDefault: () => { prevented = true; }
        });
        if (!prevented) posts++;
    }
    submitter.form = form;

    let dialog;
    let open = false;
    t.mock.method(globalThis, "$", () => body);
    for (const [name, value] of Object.entries({
        document: {querySelector: () => open},
        window: {confirm: () => assert.fail("Unexpected native confirmation")},
        HTMLDialogElement: class { showModal() {} },
        mdlDialog: () => ({show: options => { dialog = options; open = true; }})
    })) {
        const previous = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, {value, configurable: true, writable: true});
        t.after(() => previous ? Object.defineProperty(globalThis, name, previous) : delete globalThis[name]);
    }
    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    submit();
    assert.equal(dialog.title, "Regenerate?");
    assert.equal(dialog.negative.title, "Cancel");
    assert.equal(posts, 0);
    open = false;
    submit();
    open = false;
    dialog.positive.onClick();
    assert.equal(progress.textContent, "Updating");
    submit();
    dialog.positive.onClick();
    assert.equal(posts, 1);
});

test("self-service TOTP disable keeps failures in Security and follows the confirmed sign-in redirect", function (t) {
    const savedFormData = globalThis.FormData;
    const savedWindow = globalThis.window;
    const savedDocument = globalThis.document;
    t.after(() => {
        globalThis.FormData = savedFormData;
        globalThis.window = savedWindow;
        globalThis.document = savedDocument;
    });
    const handlers = {};
    const body = {
        on(event, selector, handler) {
            handlers[selector] = handler;
            return this;
        }
    };
    const attributes = new Map([
        ["action", "index.php?r=login/recovery"],
        ["data-totp-disable", ""]
    ]);
    let focused = false;
    const error = {hidden: true, focus: () => { focused = true; }};
    const progress = {textContent: ""};
    const form = {
        isConnected: true,
        dataset: {pending: "Disabling", failure: "Try again"},
        getAttribute: name => attributes.get(name),
        hasAttribute: name => attributes.has(name),
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        querySelector: selector => selector === "[data-totp-disable-error]" ? error : progress,
        querySelectorAll: () => []
    };
    globalThis.$ = () => body;
    globalThis.FormData = class {
        *[Symbol.iterator]() {
            yield ["csrf", "synthetic-token"];
            yield ["confirmDisable", "yes"];
        }
    };
    const redirects = [];
    globalThis.window = {location: {assign: url => redirects.push(url)}};
    globalThis.document = {baseURI: "https://example.test/"};
    let finish;
    globalThis.sysPassApp = {
        requests: {
            getRequestOpts: () => ({}),
            getActionCall: (opts, callback) => {
                assert.equal(opts.url, "https://example.test/index.php?r=login/recovery");
                assert.equal(opts.method, "post");
                assert.deepEqual(opts.data, {action: "disable", csrf: "synthetic-token", confirmDisable: "yes"});
                finish = callback;
            }
        }
    };
    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    const submit = () => {
        let prevented = false;
        handlers["[data-totp-management]"].call(form, {preventDefault: () => { prevented = true; }});
        assert.equal(prevented, true);
    };
    submit();
    assert.equal(progress.textContent, "Disabling");
    finish({status: 1, description: "Proof expired"});
    assert.equal(error.textContent, "Proof expired");
    assert.equal(error.hidden, false);
    assert.equal(focused, true);
    assert.equal(form.hasAttribute("data-totp-pending"), false);
    assert.deepEqual(redirects, []);
    submit();
    finish({status: 0, data: {authenticatorDisabled: true, url: "index.php?r=login/index"}});
    assert.deepEqual(redirects, ["index.php?r=login/index"]);
});

test("bodyHooks .btn-back on direct-loaded editPass navigates back to account/view/{id} when history is empty", function () {
    const bodyListeners = {};
    const bodyEl = {
        on(events, selector, fn) {
            events.split(/\s+/).filter(Boolean).forEach((ev) => {
                const name = ev.split(".")[0];
                bodyListeners[name] = bodyListeners[name] || [];
                bodyListeners[name].push({selector, fn});
            });
            return this;
        }
    };

    const formEl = makeNode("form", {id: "frmEditPass", "data-item-id": "42"});
    formEl.length = 1;

    const accountPage = makeNode("div", {class: "data-container sp-account-page sp-account-editpass-page"});
    accountPage.length = 1;
    accountPage.find = (sel) => {
        if (sel === '#frmAccount[data-action-route="account/saveCreate"]') return {length: 0};
        if (sel === "#frmEditPass[data-item-id]") return formEl;
        return {length: 0};
    };

    const backBtn = makeNode("button", {id: "btnBack", class: "btn-back"});
    backBtn.closestMap[".sp-account-page"] = accountPage;

    const contentCalls = [];
    globalThis.$ = (sel) => {
        if (sel === "body") return bodyEl;
        if (typeof sel === "object" && sel !== null) return sel;
        return makeNode("div");
    };
    globalThis.sysPassApp = {
        requests: {
            history: {
                length: () => 0
            }
        },
        actions: {
            getContent(data, view) {
                contentCalls.push({data, view});
            }
        }
    };

    const triggers = globalThis.sysPass.Triggers({info: () => {}, debug: () => {}});
    triggers.bodyHooks();

    const backHandler = (bodyListeners.click || []).find((entry) => entry.selector === ".btn-back");
    assert.ok(backHandler);
    backHandler.fn.call(backBtn, {preventDefault: () => {}});

    assert.deepEqual(contentCalls, [{data: {r: ["account/view", "42"]}, view: "account"}]);
});

