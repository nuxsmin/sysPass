// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import {createRequire} from "node:module";
import test from "node:test";

globalThis.sysPass = {};

const require = createRequire(import.meta.url);
require("../../public/js/app-triggers.js");
require("../../public/js/app-requests.js");

test("pending Appearance forms suppress unchanged-submit feedback", t => {
    const handlers = {};
    const form = {
        attr(name) {
            return {"aria-busy": "true", "data-appearance-save": "themeMode", "data-hash": "unchanged"}[name];
        },
        serialize: () => "themeMode=dark"
    };
    const messages = [];
    const {$, sysPassApp} = globalThis;
    t.after(() => Object.assign(globalThis, {$, sysPassApp}));
    globalThis.$ = value => value === form ? form : {
        on(event, selector, handler) {
            handlers[event + " " + selector] = handler;
            return this;
        }
    };
    globalThis.sysPassApp = {
        util: {hash: {md5: () => "unchanged"}},
        msg: {ok: message => messages.push(message)},
        config: {LANG: {55: "No changes"}}
    };

    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    handlers["submit .form-action"].call(form, {preventDefault() {}});

    assert.deepEqual(messages, []);
});

test("copies the displayed recovery codes exactly and reports clipboard failure", async t => {
    const savedWindow = globalThis.window;
    const savedDollar = globalThis.$;
    t.after(() => {
        globalThis.window = savedWindow;
        globalThis.$ = savedDollar;
    });
    const handlers = {};
    globalThis.$ = () => ({
        on(event, selector, handler) {
            handlers[selector] = handler;
            return this;
        }
    });
    const codes = [{textContent: "RC-A1-b2"}, {textContent: "RC-C3-d4"}];
    const list = {firstElementChild: {}, querySelectorAll: () => codes};
    const status = {textContent: ""};
    const reveal = {
        hidden: false,
        querySelector: selector => selector === "[data-totp-code-list]" ? list : status
    };
    const button = {
        closest: () => reveal,
        dataset: {copied: "Copied", copyFailed: "Select and copy the codes manually"}
    };
    const writes = [];
    globalThis.window = {navigator: {clipboard: {async writeText(value) { writes.push(value); }}}};
    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    const copy = () => handlers["[data-totp-copy-codes]"].call(button);
    await copy();
    assert.deepEqual(writes, ["RC-A1-b2\nRC-C3-d4"]);
    assert.equal(status.textContent, "Copied");

    globalThis.window.navigator.clipboard = undefined;
    await copy();
    assert.equal(status.textContent, "Select and copy the codes manually");
    assert.equal(codes.length, 2);

    let finishCopy;
    globalThis.window.navigator.clipboard = {
        writeText: () => new Promise(resolve => { finishCopy = resolve; })
    };
    const pending = copy();
    list.firstElementChild = null;
    reveal.hidden = true;
    finishCopy();
    await pending;
    assert.equal(status.textContent, "");
    await copy();
    assert.equal(status.textContent, "");
});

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
            return this.closestMap[sel] || Object.assign(makeNode("div"), {length: 0});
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

test("account validation opens only the first invalid field's hidden tab before native focus", t => {
    const savedDollar = globalThis.$;
    t.after(() => globalThis.$ = savedDollar);
    const opened = [];
    const panel = {id: "customfield-panel", hidden: true};
    const field = {closest: selector => selector === "[role='tabpanel']" ? panel : null};
    const later = {closest: () => ({id: "permission-panel", hidden: true})};
    const form = {
        querySelector: selector => selector === ":invalid" ? field : null,
        parentElement: {
            querySelector: selector => ({click: () => opened.push(selector)})
        }
    };
    let report;
    form.addEventListener = (event, handler, capture) => {
        if (event === "invalid" && capture === true) {
            report = handler;
        }
    };
    globalThis.$ = selector => selector === "[data-tab-set] > #frmAccount" ? [form] : {length: 0};
    globalThis.sysPass.Triggers({info() {}}).views.account();
    assert.equal(typeof report, "function");
    report({target: field});
    report({target: later});
    panel.hidden = false;
    report({target: field});
    assert.deepEqual(opened, ["[role='tab'][aria-controls='customfield-panel']"]);
});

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

test("selectDetect restores Linked Account keyboard focus and leaves other account selectors alone", t => {
    const {$, sysPassApp} = globalThis;
    t.after(() => Object.assign(globalThis, {$, sysPassApp}));
    globalThis.$ = Object.assign(node => node, {extend: Object.assign});
    globalThis.sysPassApp = {config: {LANG: {51: "Clear"}}};
    const triggers = globalThis.sysPass.Triggers({info() {}});
    const empty = {each: () => empty, selectize: () => empty};

    for (const id of ["parent_account_id", "other_selector"]) {
        const select = makeNode("select", {id}).addClass("select-box-deselect");
        const close = makeNode("a", {href: "#"});
        const input = makeNode("input");
        const settings = {openOnFocus: true};
        const doc = {body: {}};
        input[0] = {
            ownerDocument: doc,
            focus() {
                doc.activeElement = this;
                select[0].selectize.isOpen = settings.openOnFocus;
            }
        };
        select[0] = {};
        select.selectize = options => {
            assert.equal(options.plugins.clear_selection.title, "Clear");
            select[0].selectize = {
                settings, items: ["1"], $control_input: input,
                $dropdown_header: {find: selector => selector === ".selectize-dropdown-header-close" ? close : empty}
            };
        };
        triggers.selectDetect({find: selector => selector === ".select-box" ? select : empty});
        const linked = id === "parent_account_id";
        assert.equal(close.attr("tabindex"), linked ? "-1" : undefined);

        const afterKey = (key, handled = true, active = doc.body) => {
            doc.activeElement = active;
            for (const listener of input.listeners.keydown || []) {
                listener.call(input[0], {key, isDefaultPrevented: () => handled});
            }
            return doc.activeElement;
        };
        for (const key of ["Enter", "Escape"]) {
            select[0].selectize.isOpen = false;
            assert.equal(afterKey(key), linked ? input[0] : doc.body);
            assert.equal(select[0].selectize.isOpen, false);
            assert.equal(settings.openOnFocus, true);
            assert.equal(afterKey(key, false), doc.body);
            assert.equal(afterKey(key, true, close), close);
        }
        assert.equal(afterKey("Tab"), doc.body);
        select[0].selectize.items = [];
        assert.equal(afterKey("Escape"), doc.body);
    }
});

test("Configuration selectors skip popup tab stops and close on handled Enter and Escape", async t => {
    const {$, sysPassApp} = globalThis;
    t.after(() => Object.assign(globalThis, {$, sysPassApp}));
    globalThis.$ = Object.assign(node => node, {extend: Object.assign});
    globalThis.sysPassApp = {config: {LANG: {51: "Clear"}}};
    const triggers = globalThis.sysPass.Triggers({info() {}});
    const empty = {each: () => empty, selectize: () => empty};

    for (const [form, id, multiple, scoped] of [
        ["frmConfig", "sel-sitelang", false, true],
        ["frmConfig", "log_events", true, true],
        ["frmAccounts", "files_allowed_mimetypes", true, true],
        ["frmMail", "sel-mailsecurity", false, true],
        ["frmInstaller", "sel-sitelang", false, false],
        ["frmMail", "mail_events", true, false],
    ]) {
        const select = makeNode("select", {id});
        select.closest = selector => ({length: Number(selector.split(/,\s*/).includes(`#${form} #${id}`))});
        const list = makeNode("div");
        const header = makeNode("a");
        const input = makeNode("input");
        const settings = {openOnFocus: true};
        const document = {body: {}};
        const widget = {
            settings, items: ["1"], $control_input: input, $dropdown_content: list,
            $dropdown_header: id === "sel-mailsecurity" || !scoped ? {find: () => header} : undefined,
            close() { this.isOpen = false; },
            onBlur() { this.close(); }
        };
        input[0] = {
            ownerDocument: document,
            isConnected: true,
            focus(options) {
                assert.deepEqual(options, {preventScroll: true});
                document.activeElement = this;
                widget.isOpen = settings.openOnFocus;
            }
        };
        select[0] = {selectize: widget};
        triggers.selectDetect({find: selector => selector === ".select-box" ? select : empty});
        assert.equal(list.attr("tabindex"), scoped ? "-1" : undefined, id);
        assert.equal(header.attr("tabindex"), id === "sel-mailsecurity" ? "-1" : undefined, id);

        const press = (key, {open, active, handled = true, locked = false}) => {
            document.activeElement = active;
            widget.isOpen = open;
            widget.isLocked = locked;
            for (const listener of input.listeners.keydown || []) {
                listener.call(input[0], {key, isDefaultPrevented: () => handled});
            }
            assert.equal(settings.openOnFocus, true);
        };

        for (const key of ["Enter", "Escape"]) {
            const open = multiple && key === "Enter";
            press(key, {open, active: multiple ? input[0] : document.body});
            assert.equal(widget.isOpen, scoped ? false : open, id);
            assert.equal(document.activeElement, scoped || multiple ? input[0] : document.body, id);
        }
        press("Enter", {open: true, active: input[0], handled: false});
        assert.equal(widget.isOpen, true, id);
        press("Enter", {open: true, active: input[0], locked: true});
        assert.equal(widget.isOpen, true, id);
        press("Tab", {open: true, active: input[0]});
        assert.equal(widget.isOpen, true, id);
        press("Escape", {open: false, active: header});
        assert.equal(document.activeElement, header, id);

        if (scoped) {
            widget.ignoreFocus = true;
            // Selectize schedules its focus handling when a list opens.
            const pendingFocus = new Promise(resolve => setTimeout(() => {
                widget.ignoreFocus = false;
                widget.isOpen = settings.openOnFocus;
                resolve();
            }, 0));
            document.activeElement = multiple ? input[0] : document.body;
            widget.isOpen = false;
            const dismiss = {key: "Escape", isDefaultPrevented: () => true};
            for (const listener of input.listeners.keydown || []) {
                listener.call(input[0], dismiss);
                listener.call(input[0], dismiss);
            }
            await pendingFocus;
            assert.equal(widget.isOpen, false, id);
            await new Promise(resolve => setTimeout(resolve, 0));
            assert.equal(document.activeElement, input[0], id);
            assert.equal(settings.openOnFocus, true, id);
        }

        widget.ignoreFocus = true;
        widget.isOpen = true;
        document.activeElement = header;
        setTimeout(() => { widget.ignoreFocus = false; }, 0);
        for (const listener of input.listeners.blur || []) {
            listener.call(input[0]);
        }
        await new Promise(resolve => setTimeout(resolve, 0));
        assert.equal(widget.isOpen, !scoped, id);
        assert.equal(document.activeElement, header, id);
    }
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

test("makeAssignmentSelectorAccessible sets aria-required only when select is required", function (t) {
    const prevObserver = globalThis.MutationObserver;
    globalThis.MutationObserver = class {
        observe() {}
        disconnect() {}
    };
    t.after(() => {
        if (prevObserver) globalThis.MutationObserver = prevObserver;
        else delete globalThis.MutationObserver;
    });

    const runInit = (required) => {
        const select = makeNode("select", required ? {id: "sel-req", required: "required"} : {id: "sel-opt"});
        select.addClass("sp-selectize-bordered");
        select.hasAttribute = (k) => k === "required" && required;
        select.required = required;

        const emptySet = {each: () => emptySet, selectize: () => emptySet};
        const container = {
            find(sel) {
                return sel === ".select-box" ? select : emptySet;
            }
        };

        globalThis.$ = (sel) => (typeof sel === "object" && sel !== null ? sel : makeNode("div"));
        globalThis.$.extend = Object.assign;
        globalThis.sysPassApp = {config: {LANG: {51: "Clear"}}};

        const triggers = globalThis.sysPass.Triggers({info: () => {}, debug: () => {}});
        triggers.selectDetect(container);

        const inputAttrs = new Map();
        const controlInput = {
            id: select.attrs.id + "-selectized",
            labels: [{id: ""}],
            setAttribute: (k, v) => inputAttrs.set(k, String(v)),
            getAttribute: (k) => inputAttrs.get(k) ?? null,
            removeAttribute: (k) => inputAttrs.delete(k)
        };
        const listEl = {
            id: "",
            setAttribute() {},
            removeAttribute() {},
            querySelectorAll: () => []
        };
        select.selectizeConfig.onInitialize.call({
            isRequired: required,
            isOpen: false,
            $wrapper: [makeNode("div")],
            $input: [select],
            $control: [{querySelector: () => null}],
            $control_input: [controlInput],
            $dropdown_content: [listEl],
            on() {}
        });
        return inputAttrs.get("aria-required") ?? null;
    };

    assert.equal(runInit(false), null);
    assert.equal(runInit(true), "true");
});

test("selectDetect initializes accessible selector hooks inside configuration containers without sp-selectize-bordered", function (t) {
    const prevObserver = globalThis.MutationObserver;
    globalThis.MutationObserver = class {
        observe() {}
        disconnect() {}
    };
    t.after(() => {
        if (prevObserver) globalThis.MutationObserver = prevObserver;
        else delete globalThis.MutationObserver;
    });

    const select = makeNode("select", {id: "sel-cfg-theme"});
    select.addClass("select-box");
    select.hasAttribute = () => false;
    select.closest = (selector) => (selector === ".sp-cfg, .sp-config-import" ? {length: 1} : {length: 0});

    const emptySet = {each: () => emptySet, selectize: () => emptySet};
    const container = {
        find(sel) {
            return sel === ".select-box" ? select : emptySet;
        }
    };

    globalThis.$ = (sel) => (typeof sel === "object" && sel !== null ? sel : makeNode("div"));
    globalThis.$.extend = Object.assign;
    globalThis.sysPassApp = {config: {LANG: {51: "Clear"}}};

    const triggers = globalThis.sysPass.Triggers({info: () => {}, debug: () => {}});
    triggers.selectDetect(container);

    const inputAttrs = new Map();
    const controlInput = {
        id: "sel-cfg-theme-selectized",
        labels: [{id: ""}],
        setAttribute: (k, v) => inputAttrs.set(k, String(v)),
        getAttribute: (k) => inputAttrs.get(k) ?? null,
        removeAttribute: (k) => inputAttrs.delete(k)
    };
    const listEl = {
        id: "",
        setAttribute() {},
        removeAttribute() {},
        querySelectorAll: () => []
    };
    select.selectizeConfig.onInitialize.call({
        isRequired: false,
        isOpen: false,
        $wrapper: [makeNode("div")],
        $input: [select],
        $control: [{querySelector: () => null}],
        $control_input: [controlInput],
        $dropdown_content: [listEl],
        on() {}
    });

    assert.equal(inputAttrs.get("role"), "combobox");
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

test("recovery code regeneration waits for confirmation and posts asynchronously once", function (t) {
    const handlers = {};
    const body = {
        on(event, selector, handler) {
            handlers[selector] = handler;
            return this;
        },
        one() {}
    };
    const submitter = {
        value: "regenerate",
        dataset: {
            confirm: "Existing codes become invalid", confirmTitle: "Regenerate?", confirmLabel: "Regenerate",
            cancel: "Cancel", regenerateCsrf: "synthetic-regenerate-token"
        },
        focus() {},
        setAttribute() {}
    };
    let pending = false;
    let documentPosts = 0;
    const requests = [];
    const progress = {textContent: ""};
    const feedback = {hidden: true};
    const region = {querySelector: () => feedback, closest: () => null};
    const form = {
        isConnected: true,
        dataset: {pending: "Updating"},
        hasAttribute: name => name === "data-totp-pending" && pending,
        setAttribute: () => { pending = true; },
        querySelector: selector => selector === "[data-totp-progress]" ? progress : feedback,
        querySelectorAll: () => [submitter],
        getAttribute: () => "index.php?r=login/recovery",
        closest: () => region,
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
        if (!prevented) documentPosts++;
    }
    submitter.form = form;

    let dialog;
    let open = false;
    t.mock.method(globalThis, "$", () => body);
    for (const [name, value] of Object.entries({
        document: {querySelector: () => open, baseURI: "https://example.test/"},
        window: {
            confirm: () => assert.fail("Unexpected native confirmation"),
            addEventListener() {},
            removeEventListener() {}
        },
        HTMLDialogElement: class { showModal() {} },
        mdlDialog: () => ({show: options => { dialog = options; open = true; }}),
        FormData: class extends Map { constructor() { super([["csrf", "synthetic-token"]]); } },
        sysPassApp: {requests: {
            getRequestOpts: () => ({}),
            getActionCall: options => requests.push(options)
        }}
    })) {
        const previous = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, {value, configurable: true, writable: true});
        t.after(() => previous ? Object.defineProperty(globalThis, name, previous) : delete globalThis[name]);
    }
    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    submit();
    assert.equal(dialog.title, "Regenerate?");
    assert.equal(dialog.negative.title, "Cancel");
    assert.equal(documentPosts, 0);
    assert.equal(requests.length, 0);
    open = false;
    submit();
    open = false;
    dialog.positive.onClick();
    assert.equal(progress.textContent, "Updating");
    submit();
    dialog.positive.onClick();
    assert.equal(documentPosts, 0);
    assert.equal(requests.length, 1);
    assert.equal(requests[0].method, "post");
    assert.deepEqual(requests[0].data, {csrf: "synthetic-regenerate-token", action: "regenerate"});
});

test("activation and regeneration cannot submit concurrently from the same Security panel", function (t) {
    let submit;
    const body = {
        on(event, selector, handler) {
            if (event === "submit" && selector === "[data-totp-management]") submit = handler;
            return this;
        },
        one() {}
    };
    const requests = [];
    const forms = [];
    const panel = {
        querySelector: () => forms.find(form => form.hasAttribute("data-totp-pending")),
        querySelectorAll: () => []
    };
    const section = {querySelector: () => ({}), closest: () => panel};
    const field = () => ({value: "synthetic", closest: () => null});
    const makeForm = () => {
        const attrs = new Set();
        return {
            attrs,
            elements: {enrollPassword: field(), totpCode: field()},
            dataset: {pending: "Updating"},
            getAttribute: () => "index.php?r=login/recovery",
            hasAttribute: name => attrs.has(name),
            setAttribute: name => attrs.add(name),
            querySelector: () => ({}),
            querySelectorAll: () => [],
            closest: () => section,
        };
    };
    const previous = {};
    for (const [name, value] of Object.entries({
        $: () => body,
        document: {baseURI: "https://example.test/", querySelector: () => null},
        window: {addEventListener() {}, removeEventListener() {}},
        FormData: class extends Map { constructor() { super([["csrf", "synthetic-token"]]); } },
        sysPassApp: {requests: {
            getRequestOpts: () => ({}),
            getActionCall: opts => requests.push(opts.data.action)
        }}
    })) {
        previous[name] = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, {value, configurable: true, writable: true});
    }
    t.after(() => {
        for (const [name, descriptor] of Object.entries(previous)) {
            if (descriptor) Object.defineProperty(globalThis, name, descriptor);
            else delete globalThis[name];
        }
    });
    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    forms.push(makeForm(), makeForm());
    const [activation, regeneration] = forms;
    const post = (form, action) => submit.call(form, {
        originalEvent: {submitter: {value: action, dataset: {}}},
        preventDefault() {}
    });
    post(activation, "activate");
    post(regeneration, "regenerate");
    assert.deepEqual(requests, ["activate"]);
    activation.attrs.clear();
    post(regeneration, "regenerate");
    post(activation, "activate");
    assert.deepEqual(requests, ["activate", "regenerate"]);
});

test("self-service TOTP disable clears the reveal and unload guard only after confirmed success", function (t) {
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
    const trigger = {setAttribute() {}, removeAttribute() {}};
    const form = {
        isConnected: true,
        dataset: {pending: "Disabling", failure: "Try again"},
        getAttribute: name => attributes.get(name),
        hasAttribute: name => attributes.has(name),
        setAttribute: (name, value) => attributes.set(name, value),
        removeAttribute: name => attributes.delete(name),
        querySelector: selector => ({
            "[data-totp-disable-error]": error,
            "[data-totp-progress]": progress,
            "button[type='submit']": trigger
        }[selector]),
        querySelectorAll: () => [trigger]
    };
    globalThis.$ = () => body;
    globalThis.FormData = class {
        *[Symbol.iterator]() {
            yield ["csrf", "synthetic-token"];
            yield ["confirmDisable", "yes"];
        }
    };
    const redirects = [];
    const codes = ["synthetic-recovery-code"];
    const reveal = {hidden: false, querySelector: () => ({replaceChildren: () => { codes.length = 0; }})};
    const signIn = {hidden: true};
    const section = {
        querySelector: selector => ({
            "[data-totp-issued-codes]": reveal,
            "[data-totp-sign-in]": signIn
        }[selector]),
        closest: () => null,
        hasAttribute: () => false,
        removeAttribute() {}
    };
    const listeners = new Set(["beforeunload"]);
    globalThis.window = {
        addEventListener: event => listeners.add(event),
        removeEventListener: event => listeners.delete(event),
        location: {assign(url) {
            assert.deepEqual(codes, []);
            assert.equal(reveal.hidden, true);
            assert.equal(listeners.has("beforeunload"), false);
            redirects.push(url);
        }}
    };
    globalThis.document = {
        baseURI: "https://example.test/",
        querySelectorAll: () => [section],
        querySelector: () => reveal.hidden ? null : section
    };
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
    assert.equal(codes.length, 1);
    assert.equal(listeners.has("beforeunload"), true);
    submit();
    finish({status: 0, data: {authenticatorDisabled: true, url: "index.php?r=login/index"}});
    assert.deepEqual(redirects, ["index.php?r=login/index"]);
});

test("Back keeps history when a delayed response is declined and consumes it when navigation applies", function (t) {
    let back;
    const requests = [];
    const $ = () => ({
        on(event, selector, handler) {
            if (event === "click" && selector === ".btn-back") back = handler;
            return this;
        }
    });
    $.ajax = options => requests.push(options);
    const previousDollar = globalThis.$;
    globalThis.$ = $;
    t.after(() => { globalThis.$ = previousDollar; });
    const log = {info() {}};
    const app = {
        config: {APP_ROOT: "https://example.test"},
        sk: {get: () => "synthetic-current-token"},
        log,
    };
    const previousApp = globalThis.sysPassApp;
    globalThis.sysPassApp = app;
    t.after(() => { globalThis.sysPassApp = previousApp; });
    app.requests = globalThis.sysPass.Requests(app);

    let allowed = true;
    const applied = [];
    const previous = Object.assign(app.requests.getRequestOpts(), {
        url: "/index.php?r=account/index",
        method: "get",
        type: "html",
        hash: "accounts",
        addHistory: true,
        beforeApply: () => allowed,
        callback: html => applied.push(html),
    });
    const current = {hash: "preferences"};
    app.requests.history.add(previous);
    app.requests.history.add(current);
    globalThis.sysPass.Triggers(log).bodyHooks();

    back();
    assert.deepEqual(app.requests.history.get(), [previous, current]);
    allowed = false;
    requests[0].success("<main>Accounts</main>");
    assert.deepEqual(app.requests.history.get(), [previous, current]);
    assert.deepEqual(applied, []);

    allowed = true;
    back();
    back();
    requests[1].success("<main>Accounts</main>");
    requests[2].success("<main>Stale response</main>");
    assert.deepEqual(app.requests.history.get(), [previous]);
    assert.deepEqual(applied, ["<main>Accounts</main>"]);
    assert.equal(previous.addHistory, true);
    assert.equal(previous.data, "");
    assert.equal(requests[0].data.sk, "synthetic-current-token");

    app.config.CSRF = "synthetic-header";
    const manager = {...previous, data: "", url: "/index.php?r=securityManager/index", hash: "security", omitActionToken: true};
    app.requests.history.add(manager);
    app.requests.history.add(current);
    back();
    const replay = requests.at(-1);
    assert.equal(replay.headers["X-CSRF"], "synthetic-header");
    assert.equal(replay.url.includes("sk="), false);
    assert.equal(new URLSearchParams(replay.data).has("sk"), false);
    assert.equal(manager.data, "");
});

test("Back from a direct-loaded password editor restores focus to that account's Edit Password action", function (t) {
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

    const previousDocument = globalThis.document;
    const document = {activeElement: null};
    const launcher = {
        dataset: {itemId: "42"},
        focus() { document.activeElement = this; }
    };
    document.querySelectorAll = selector => selector.includes('data-onclick="account/editPass"')
        ? [{dataset: {itemId: "43"}}, launcher]
        : [];
    globalThis.document = document;
    t.after(() => { globalThis.document = previousDocument; });

    const contentCalls = [];
    globalThis.$ = (sel) => {
        if (sel === "body") return bodyEl;
        if (typeof sel === "object" && sel !== null) return sel;
        return makeNode("div");
    };
    globalThis.sysPassApp = {
        requests: {
            history: {
                get: () => []
            }
        },
        actions: {
            getContent(data, view, options) {
                contentCalls.push({data, view, options});
            }
        }
    };

    const triggers = globalThis.sysPass.Triggers({info: () => {}, debug: () => {}});
    triggers.bodyHooks();

    const backHandler = (bodyListeners.click || []).find((entry) => entry.selector === ".btn-back");
    assert.ok(backHandler);
    backHandler.fn.call(backBtn, {preventDefault: () => {}});

    assert.equal(contentCalls.length, 1);
    const [{data, view, options}] = contentCalls;
    assert.deepEqual(data, {r: ["account/view", "42"]});
    assert.equal(view, "account");
    assert.equal(options.afterRender(), true);
    assert.equal(document.activeElement, launcher);
});

test("administrator require-user TOTP action confirms, posts confirmRequire, updates row to Setup pending, and refreshes", function (t) {
    const handlers = {};
    const body = {
        on(event, selector, handler) {
            handlers[selector] = handler;
            return this;
        },
        one() {}
    };
    const triggerAttrs = new Map();
    let triggerRemoved = false;
    let controlsRemoved = false;
    const status = {
        className: "sp-totp-status sp-totp-status--none",
        textContent: "Not set up",
        focused: false,
        focus() { this.focused = true; }
    };
    const trigger = {
        dataset: {pending: "Updating authenticator"},
        setAttribute: (k, v) => triggerAttrs.set(k, v),
        removeAttribute: k => triggerAttrs.delete(k),
        remove: () => { triggerRemoved = true; }
    };
    const controls = {
        dataset: {
            url: "index.php?r=login/recovery",
            csrf: "synthetic-csrf",
            login: "alice",
            failure: "Failed",
            setupPending: "Setup pending"
        },
        contains: () => false,
        matches: () => false,
        hidePopover() {},
        remove: () => { controlsRemoved = true; }
    };
    const row = {
        isConnected: true,
        dataset: {itemId: "42"},
        querySelector(sel) {
            if (sel === "[data-totp-trigger]") return trigger;
            if (sel === "[data-totp-controls]") return controls;
            if (sel === "[data-totp-status]") return status;
            return null;
        }
    };
    const progress = {textContent: ""};
    const form = {isConnected: true};
    const panel = {
        hidden: false,
        querySelector(sel) {
            if (sel === "#frmSearchUser") return form;
            if (sel === "[data-totp-progress]") return progress;
            if (sel === 'tr[data-item-id="42"]') return row;
            return null;
        }
    };
    row.closest = sel => sel === "[role='tabpanel']" ? panel : null;
    controls.closest = sel => sel === "tr" ? row : null;
    const button = {
        textContent: "Require authenticator",
        dataset: {
            totpAction: "require-user",
            confirmTitle: "Require authenticator",
            confirm: "Require alice to set up an authenticator?",
            confirmLabel: "Require",
            cancel: "Cancel",
            success: "Authenticator setup required"
        },
        closest: sel => sel === "[data-totp-controls]" ? controls : null
    };

    let dialog;
    let posted;
    let finishRequest;
    const okMessages = [];
    const refreshedForms = [];
    for (const [name, value] of Object.entries({
        $: () => body,
        document: {
            baseURI: "https://example.test/",
            activeElement: trigger,
            querySelector: () => null
        },
        window: {
            matchMedia: () => ({matches: false})
        },
        CSS: {escape: s => String(s), supports: () => false},
        HTMLDialogElement: class { showModal() {} },
        mdlDialog: () => ({show: options => { dialog = options; }}),
        sysPassApp: {
            util: {
                getUrl: (base, params) => `${base}?r=${params.r}&isAjax=${params.isAjax}`
            },
            msg: {
                ok: msg => okMessages.push(msg),
                error: msg => assert.fail("Unexpected error: " + msg)
            },
            requests: {
                getRequestOpts: () => ({}),
                getActionCall: (opts, onOk) => {
                    posted = opts;
                    finishRequest = onOk;
                }
            },
            actions: {
                ajaxUrl: {entrypoint: "https://example.test/index.php"},
                appMgmt: {
                    refreshUserSearch: f => refreshedForms.push(f)
                }
            }
        }
    })) {
        const previous = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, {value, configurable: true, writable: true});
        t.after(() => previous ? Object.defineProperty(globalThis, name, previous) : delete globalThis[name]);
    }

    globalThis.sysPass.Triggers({info() {}}).bodyHooks();
    handlers["[data-totp-action]"].call(button, {preventDefault() {}});
    assert.equal(dialog.title, "Require authenticator");
    dialog.positive.onClick();

    assert.equal(posted.url, "https://example.test/index.php?r=login/recovery&isAjax=1");
    assert.equal(posted.method, "post");
    assert.deepEqual(posted.data, {
        action: "require-user",
        csrf: "synthetic-csrf",
        targetId: "42",
        verifiedLogin: "alice",
        confirmRequire: "yes"
    });
    assert.equal(triggerAttrs.get("aria-disabled"), "true");
    assert.equal(progress.textContent, "Updating authenticator");

    finishRequest({status: 0, data: {enrollmentRequired: true}});
    assert.equal(progress.textContent, "");
    assert.deepEqual(okMessages, ["Authenticator setup required"]);
    assert.equal(status.className, "sp-totp-status sp-totp-status--pending");
    assert.equal(status.textContent, "Setup pending");
    assert.equal(status.focused, true);
    assert.equal(triggerRemoved, true);
    assert.equal(controlsRemoved, true);
    assert.deepEqual(refreshedForms, [form]);
});

test("contextual help follows its anchor, preserves inside interaction, and dismisses outside", function (t) {
    const listeners = new Map();
    let observeMutation;
    const observer = class {
        constructor(callback) { observeMutation = callback; }
        observe() {}
        disconnect() {}
    };
    const popover = {
        id: "field-help",
        hidden: true,
        isConnected: true,
        style: {},
        contains(node) { return node === this; },
        getBoundingClientRect: () => ({width: 280, height: 100}),
        setAttribute() {}
    };
    const rect = {left: 288, top: 730, right: 320, bottom: 762};
    const trigger = {
        isConnected: true,
        contains: node => node === trigger,
        getBoundingClientRect: () => rect,
        getClientRects: () => [rect],
        closest: selector => selector === ".sp-help" ? {querySelector: () => popover} : trigger,
        getAttribute: () => popover.id,
        setAttribute(name, value) { this[name] = value; }
    };
    const body = {on() { return this; }};
    for (const [name, value] of Object.entries({
        $: () => body,
        document: {
            body,
            documentElement: {clientWidth: 320, clientHeight: 800},
            addEventListener(type, handler, capture) {
                assert.equal(capture, true);
                assert.equal(listeners.has(type), false);
                listeners.set(type, handler);
            }
        },
        window: {addEventListener() {}},
        MutationObserver: observer,
        IntersectionObserver: class { observe() {} disconnect() {} }
    })) {
        const previous = Object.getOwnPropertyDescriptor(globalThis, name);
        Object.defineProperty(globalThis, name, {value, configurable: true, writable: true});
        t.after(() => previous ? Object.defineProperty(globalThis, name, previous) : delete globalThis[name]);
    }

    const triggers = globalThis.sysPass.Triggers({info() {}});
    triggers.bodyHooks();
    triggers.bodyHooks();
    const click = listeners.get("click");
    const focusin = listeners.get("focusin");
    const keydown = listeners.get("keydown");
    const keyup = listeners.get("keyup");

    click({target: trigger});
    assert.equal(popover.hidden, false);
    assert.equal(trigger["aria-expanded"], "true");
    assert.equal(popover.style.left, "28px");
    assert.equal(popover.style.top, "624px");

    rect.top -= 120;
    rect.bottom -= 120;
    observeMutation([{type: "childList", target: body}]);
    assert.equal(popover.style.top, "648px");

    focusin({target: trigger});
    assert.equal(popover.hidden, false);
    focusin({target: popover});
    assert.equal(popover.hidden, false);
    listeners.get("pointerdown")({target: popover});
    focusin({target: {}});
    assert.equal(popover.hidden, false);
    click({target: popover});
    assert.equal(popover.hidden, false);
    focusin({target: {}});
    assert.equal(popover.hidden, true);
    click({target: trigger});

    let prevented = 0;
    let stopped = 0;
    const escape = {
        key: "Escape",
        preventDefault() { prevented++; },
        stopImmediatePropagation() { stopped++; }
    };
    keydown(escape);
    keydown(escape); // A held Escape must not close the parent dialog.
    keyup(escape); // Magnific Popup handles Escape on keyup.
    keydown(escape);
    keyup(escape);
    assert.equal(prevented, 3);
    assert.equal(stopped, 3);
    assert.equal(popover.hidden, true);
    assert.equal(trigger["aria-expanded"], "false");

    click({target: trigger});
    click({target: trigger});
    assert.equal(popover.hidden, true);

    click({target: trigger});
    click({target: {}});
    assert.equal(popover.hidden, true);
});

test("views.search reset clears gsearch hidden value and removes mdl-switch is-checked state", function (t) {
    const bodyHandlers = {};
    const searchFavInput = makeNode("input", {name: "searchfav", value: "1"});
    const gsearchInput = makeNode("input", {name: "gsearch", value: "1"});
    const globalSwitchCheckbox = makeNode("input", {id: "globalSearch", type: "checkbox"});
    globalSwitchCheckbox.checked = true;
    globalSwitchCheckbox.click = (cb) => { if (cb) globalSwitchCheckbox.on("click", cb); return globalSwitchCheckbox; };

    let materialSwitchOffCalls = 0;
    const globalSwitchLabel = makeNode("label", {for: "globalSearch", class: "mdl-switch is-checked"});
    globalSwitchLabel.classes.add("is-checked");
    globalSwitchLabel.MaterialSwitch = {
        off() {
            materialSwitchOffCalls += 1;
            globalSwitchLabel.classes.delete("is-checked");
        }
    };

    const btnClear = makeNode("button", {id: "btn-reset", class: "btn-clear", type: "reset"});
    let submittedGsearch;
    let submittedSearchFav;

    const form = makeNode("form", {id: "frmSearch", class: "form-action"});
    form.find = (sel) => {
        if (sel.includes("searchfav") && sel.includes("gsearch")) {
            return {
                val(v) {
                    searchFavInput.value = String(v);
                    gsearchInput.value = String(v);
                    return this;
                }
            };
        }
        if (sel.includes("searchfav")) {
            return searchFavInput;
        }
        if (sel.includes("gsearch")) {
            return gsearchInput;
        }
        if (sel === "button.btn-clear") {
            return btnClear;
        }
        if (sel === "label.mdl-switch") {
            return globalSwitchLabel;
        }
        if (sel === "input:radio, input:checkbox") {
            return {
                prop(k, v) {
                    if (k === "checked") {
                        globalSwitchCheckbox.checked = Boolean(v);
                    }
                    return this;
                }
            };
        }
        if (sel === "select") {
            return {each() { return this; }};
        }
        const empty = makeNode("div");
        empty.val = () => empty;
        return empty;
    };
    form.val = (v) => {
        if (v !== undefined) {
            return form;
        }
    };
    searchFavInput.val = (v) => {
        if (v === undefined) return searchFavInput.value;
        searchFavInput.value = String(v);
        return searchFavInput;
    };
    gsearchInput.val = (v) => {
        if (v === undefined) return gsearchInput.value;
        gsearchInput.value = String(v);
        return gsearchInput;
    };
    form.submit = () => {
        submittedGsearch = gsearchInput.value;
        submittedSearchFav = searchFavInput.value;
        return form;
    };
    form[0] = {
        reset() {
            bodyHandlers["reset .form-action"].call(form, {preventDefault() {}});
        }
    };

    const body = {
        on(ev, sel, cb) {
            if (typeof sel === "string") {
                ev.split(/\s+/).filter(Boolean).forEach((eventName) => {
                    bodyHandlers[`${eventName} ${sel}`] = cb;
                });
            }
            return this;
        }
    };

    const savedDollar = globalThis.$;
    const savedApp = globalThis.sysPassApp;
    const savedDoc = globalThis.document;
    const savedWin = globalThis.window;
    const savedMO = globalThis.MutationObserver;
    const savedIO = globalThis.IntersectionObserver;
    t.after(() => {
        globalThis.$ = savedDollar;
        globalThis.sysPassApp = savedApp;
        globalThis.document = savedDoc;
        globalThis.window = savedWin;
        globalThis.MutationObserver = savedMO;
        globalThis.IntersectionObserver = savedIO;
    });

    globalThis.$ = (sel) => {
        if (sel === "body") return body;
        if (sel === "#frmSearch") return form;
        if (sel === "#globalSearch") return globalSwitchCheckbox;
        if (typeof sel === "object" && sel !== null) return sel;
        return makeNode("div");
    };
    globalThis.sysPassApp = {theme: {viewsTriggers: {}}};
    globalThis.document = {body, addEventListener() {}, documentElement: {clientWidth: 1024, clientHeight: 768}};
    globalThis.window = {on() { return this; }, addEventListener() {}};
    globalThis.MutationObserver = class { observe() {} disconnect() {} };
    globalThis.IntersectionObserver = class { observe() {} disconnect() {} };

    const triggers = globalThis.sysPass.Triggers({info() {}, debug() {}});
    triggers.bodyHooks();
    triggers.views.search();

    btnClear.trigger("click");

    assert.equal(searchFavInput.value, "0");
    assert.equal(gsearchInput.value, "0");
    assert.equal(submittedSearchFav, "0");
    assert.equal(submittedGsearch, "0");
    assert.equal(globalSwitchCheckbox.checked, false);
    assert.equal(globalSwitchLabel.hasClass("is-checked"), false);
    assert.equal(materialSwitchOffCalls, 1);
});
