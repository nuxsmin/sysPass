// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {disposeForm} from "./widgets.mjs";
import {setupSearch} from "./account-search.mjs";
import {setupAccountView} from "./account-view.mjs";
import {setupAccountForm} from "./account-form.mjs";

const accountForm = action => '#frmAccount[data-onsubmit="account/save"][data-action-route="' + action + '"]';
const registry = new Map([
    ["account-search", [setupSearch, '#frmSearch[data-onsubmit="account/search"][data-action-route="account/search"]']],
    ["account-view", [setupAccountView, accountForm("")]],
    ["account-create", [setupAccountForm, accountForm("account/saveCreate") + '[data-item-id=""]']],
    ["account-edit", [setupAccountForm, accountForm("account/saveEdit")]],
    ["account-copy", [setupAccountView, accountForm("account/saveCopy")]],
    ["account-delete", [setupAccountView, accountForm("account/saveDelete")]],
    ["account-edit-pass", [setupAccountView, '#frmEditPass[data-onsubmit="account/save"][data-action-route="account/saveEditPass"]']],
    ["account-history", [setupAccountView, accountForm("account/saveRestore")]],
    ["account-request", [setupAccountView, '#frmRequestModify[data-onsubmit="account/request"][data-action-route="account/saveRequest"]']],
    ["user-settings", [setupSettings, '#frmPreferences[data-onsubmit="user/saveSettings"][data-action-route="userSettingsGeneral/save"]']]
]);

function setupSettings(root) {
    sysPassApp.triggers.views.common($(root));
    componentHandler.upgradeElements(root);
    return () => {
        sysPassApp.triggers.clearTotpOnSessionEnd(root);
        disposeForm(root);
    };
}

const mounted = new WeakMap();

function singleRoot(container) {
    if (container.children.length !== 1) return null;
    for (const node of container.childNodes) {
        if (node.nodeType === 3 && node.textContent.trim()) return null;
    }
    return container.firstElementChild;
}

// One detached sink for validated Fragments and the named account/search results.
function parse(html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    return singleRoot(template.content);
}

function valid(root, expected) {
    if (!registry.has(expected) || root?.dataset.spView !== expected || root.querySelector("[data-sp-view]")) {
        return false;
    }
    if (expected === "account-create" || expected === "account-edit") {
        if (!root.querySelector("[data-account-feedback]") || !root.querySelector("[data-open-saved]")
            || !root.querySelector('button[type="submit"][form="frmAccount"]')) return false;
    }
    const [, selector] = registry.get(expected);
    return root.querySelectorAll(selector).length === 1
        && (expected !== "account-search" || root.querySelector("#res-content"));
}

function mount(content, expected = "account-search") {
    const root = singleRoot(content);
    if (!valid(root, expected)) return false;
    if (!mounted.has(root)) {
        mounted.set(root, registry.get(expected)[0](root, parse));
        root.dataset.spMounted = expected;
    }
    return true;
}

function unmount(content) {
    const root = content?.firstElementChild;
    const dispose = mounted.get(root);
    if (!dispose) return;
    mounted.delete(root);
    delete root.dataset.spMounted;
    sysPassApp.cancelPasswordCopies?.();
    dispose();
}

function fragment(response, {view, id}) {
    if (response?.status !== "OK" || typeof response.data?.renderedMarkup !== "string"
        || Object.keys(response.data).length !== 1) return null;
    const root = parse(response.data.renderedMarkup);
    if (!valid(root, view) || root.hasAttribute("data-sp-mounted")) return null;
    if (["account-create", "account-search", "user-settings"].includes(view)) return root;
    const form = root.querySelector(registry.get(view)[1]);
    const actual = view === "account-copy" ? form.dataset.copySourceId
        : view === "account-history" ? root.dataset.revisionId : form.dataset.itemId;
    return /^[1-9]\d*$/.test(actual) && actual === String(id) ? root : null;
}

function install(content, next, expected) {
    if (!valid(next, expected)) {
        sysPassApp.msg.error(sysPassApp.config.LANG[1]);
        return false;
    }
    unmount(content);
    $(content).empty();
    content.appendChild(next);
    return mount(content, expected);
}

sysPass.viewBinders = Object.freeze({mount, unmount, fragment, install, has: key => registry.has(key)});
