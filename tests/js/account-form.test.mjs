// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import test from "node:test";

globalThis.sysPass = {};
await import("../../public/js/views/index.mjs");
const {mount, install, unmount} = sysPass.viewBinders;

function fixture() {
    const writes = [], reads = [], notices = [];
    globalThis.$ = node => node;
    globalThis.componentHandler = {upgradeElements() {}, downgradeElements() {}};
    globalThis.sysPassApp = {
        config: {LANG: {1: "Failure"}, PKI: {AVAILABLE: true}},
        msg: {error: text => notices.push(text), warn: text => notices.push(text), ok() {}},
        util: {buildRoute: parts => parts.filter(Boolean).join("/"), getUrl: (_, {r}) => r,
            hash: {md5: value => value}},
        triggers: {views: {common() {}}},
        encryptFormValue(field) {
            field.value = "encoded";
            field.dataset.length = String(field.value.length);
        },
        requests: {
            getRequestOpts: () => ({}),
            getActionCall(opts, ok, fail) {
                const call = {opts, ok, fail};
                writes.push(call);
                return {always(fn) { call.complete = fn; }};
            }
        },
        actions: {
            account: {clearReveal() {}}, ajaxUrl: {},
            getContent({r}) {
                const read = {route: r};
                reads.push(read);
                return {always(fn) { read.complete = fn; }, abort() { read.aborted = true; }};
            }
        }
    };
    const content = {
        children: [], childNodes: [], empty() {},
        appendChild(root) { this.children = this.childNodes = [root]; this.firstElementChild = root; }
    };
    function screen(view, linked = false) {
        const create = view === "account-create";
        const field = {value: "draft", dataset: {}, removeAttribute() {}};
        const feedback = {dataset: {saving: "Saving", saved: "Saved", unconfirmed: "Check first"},
            focus() { this.focused = true; }};
        const retry = new EventTarget();
        const button = {
            classList: {toggle() {}},
            setAttribute(key, value) { this[key] = value; }, removeAttribute(key) { delete this[key]; }
        };
        const form = Object.assign(new EventTarget(), {
            dataset: {actionRoute: create ? "account/saveCreate" : "account/saveEdit", itemId: create ? "" : "42"},
            classList: {add() {}},
            serialize: () => "name=draft" + (create ? "&password=" + field.value : ""),
            querySelectorAll: selector => selector.startsWith("select") ? [{id: "tags"}] : create ? [field] : []
        });
        const root = {
            isConnected: true, dataset: {spView: view},
            querySelector: selector => {
                if (selector === "#frmAccount") return form;
                if (selector === "#parent_account_id" && linked) return {dataset: {selectedId: "23"}};
                if (selector === "[data-account-feedback]") return feedback;
                if (selector === "[data-open-saved]") return retry;
                if (selector.startsWith("button")) return button;
                return null;
            },
            querySelectorAll: selector => selector.startsWith("#frmAccount") ? [form]
                : selector.startsWith("input") ? [field] : [],
            find: () => ({off() {}, bootstrapMaterialDatePicker() {}})
        };
        if (content.firstElementChild) assert.ok(install(content, root, view));
        else content.appendChild(root);
        assert.ok(mount(content, view));
        assert.ok(mount(content, view));
        return {submit: () => form.dispatchEvent(new Event("submit", {cancelable: true})),
            button, feedback, retry, field};
    }
    return {screen, writes, reads, notices, content};
}

test("create owns one submit, serializes after encryption and keeps the draft on rejection", () => {
    const {screen, writes, notices} = fixture();
    const {submit, button, feedback} = screen("account-create");
    assert.equal(submit(), false);
    submit();
    assert.equal(writes.length, 1);
    assert.equal(button.disabled, true);
    assert.equal(writes[0].opts.url, "account/saveCreate");
    assert.equal(writes[0].opts.data, "name=draft&password=encoded&tags_update=1");
    writes[0].ok({status: 1, description: "Correct name", messages: ["<field>"]});
    assert.equal(button.disabled, false);
    assert.ok(feedback.focused);
    assert.match(feedback.textContent, /Correct name.*<field>/s);
    assert.equal(notices.length, 1);
    submit();
    assert.equal(writes.length, 2);
    assert.equal(writes[1].opts.data, writes[0].opts.data);
});

test("an ambiguous edit never retries by itself, and a confirmed save retries only the read", () => {
    const {screen, writes, reads, content} = fixture();
    const {submit, retry, button, feedback} = screen("account-edit");
    submit();
    assert.equal(writes.length, 1);
    assert.equal(writes[0].opts.url, "account/saveEdit/42");
    writes[0].fail();
    assert.equal(button.disabled, false);
    assert.equal(feedback.textContent, "Check first");
    assert.equal(writes.length, 1);
    submit();
    writes[1].ok({status: 0, data: {itemId: 42, nextAction: "account/view"}});
    submit();
    assert.equal(button.disabled, true);
    assert.deepEqual(reads[0].route, ["account/view", 42]);
    reads[0].complete();
    assert.equal(retry.hidden, false);
    assert.equal(retry.disabled, false);
    assert.equal(feedback.textContent, "Saved");
    retry.dispatchEvent(new Event("click"));
    retry.dispatchEvent(new Event("click"));
    submit();
    assert.equal(reads.length, 2);
    assert.equal(writes.length, 2);
    unmount(content);
    reads[1].complete();
    retry.dispatchEvent(new Event("click"));
    assert.equal(reads.length, 2);
});

test("replacement clears the old credential draft and ignores its pending write", () => {
    const {screen, writes, reads} = fixture();
    const old = screen("account-create");
    old.submit();
    assert.equal(writes.length, 1);
    const next = screen("account-edit");
    assert.equal(old.field.value, "");
    assert.equal(writes[0].opts.isCurrent(), false);
    old.submit();
    next.submit();
    assert.equal(writes.length, 2);
    writes[0].ok({status: 0, data: {itemId: 42, nextAction: "account/edit"}});
    assert.equal(reads.length, 0);
    assert.equal(next.button.disabled, true);
    writes[1].ok({status: 0, data: null});
    assert.equal(next.feedback.textContent, "Check first");
    assert.equal(next.button.disabled, false);
});

test("transport errors cannot confirm a write even with success-shaped data", () => {
    const {screen, writes, reads} = fixture();
    const {submit, feedback} = screen("account-create");
    submit();
    writes[0].fail({status: 0, data: {itemId: 42, nextAction: "account/edit"}});
    assert.equal(reads.length, 0);
    assert.equal(feedback.textContent, "Check first");
});

test("encryption failure prevents dispatch and leaves a correctable draft", () => {
    const {screen, writes} = fixture();
    const {submit, button, field} = screen("account-create");
    sysPassApp.encryptFormValue = () => { throw Error(); };
    submit();
    assert.equal(writes.length, 0);
    assert.equal(field.value, "draft");
    assert.equal(button.disabled, false);
});

test("editing before the linked parent resolves cannot post a silent unlink", () => {
    const {screen, writes} = fixture();
    const {submit, button} = screen("account-edit", true);
    submit();
    assert.equal(writes.length, 0);
    assert.equal(button.disabled, false);
});
