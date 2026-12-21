// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {setupSearch} from "./account-search.mjs";

const registry = new Map([["account-search", setupSearch]]);
const mounted = new WeakMap();

function singleRoot(container) {
    if (container.children.length !== 1) return null;
    for (const node of container.childNodes) {
        if (node.nodeType === 3 && node.textContent.trim()) return null;
    }
    return container.firstElementChild;
}

// Only the account/index HTML and account/search data.html callbacks call this sink.
function parse(html) {
    const template = document.createElement("template");
    template.innerHTML = html;
    return singleRoot(template.content);
}

function valid(root, expected) {
    return registry.has(expected) && root?.dataset.spView === expected
        && !root.querySelector("[data-sp-view]")
        && root.querySelector('#frmSearch[data-onsubmit="account/search"][data-action-route="account/search"]')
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

function replace(content, html, expected = "account-search") {
    const next = parse(html);
    if (!valid(next, expected)) {
        sysPassApp.msg.error(sysPassApp.config.LANG[1]);
        return false;
    }
    unmount(content);
    $(content).empty();
    content.appendChild(next);
    return mount(content, expected);
}

sysPass.viewBinders = Object.freeze({mount, unmount, replace});
