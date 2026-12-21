// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {setupSearch} from "./account-search.mjs";
import {setupAccountView} from "./account-view.mjs";

const registry = new Map([["account-search", setupSearch], ["account-view", setupAccountView]]);
const mounted = new WeakMap();

function singleRoot(container) {
    if (container.children.length !== 1) return null;
    for (const node of container.childNodes) {
        if (node.nodeType === 3 && node.textContent.trim()) return null;
    }
    return container.firstElementChild;
}

// One detached sink for the two named search responses and validated account Fragment.
function parse(html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    return singleRoot(template.content);
}

function valid(root, expected) {
    if (!registry.has(expected) || root?.dataset.spView !== expected || root.querySelector("[data-sp-view]")) {
        return false;
    }
    if (expected === "account-view") {
        return root.querySelector('#frmAccount[data-onsubmit="account/save"][data-action-route=""]');
    }
    return root.querySelector('#frmSearch[data-onsubmit="account/search"][data-action-route="account/search"]')
        && root.querySelector("#res-content");
}

function mount(content, expected = "account-search") {
    const root = singleRoot(content);
    if (!valid(root, expected)) return false;
    if (!mounted.has(root)) {
        mounted.set(root, registry.get(expected)(root, parse));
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
    dispose();
}

function replace(content, html) {
    return install(content, parse(html), "account-search");
}

function accountFragment(response, id) {
    if (response?.status !== "OK" || typeof response.data?.renderedMarkup !== "string") return null;
    const root = parse(response.data.renderedMarkup);
    return valid(root, "account-view") && root.querySelector("#frmAccount").dataset.itemId === String(id)
        ? root : null;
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

sysPass.viewBinders = Object.freeze({mount, unmount, replace, accountFragment, install});
