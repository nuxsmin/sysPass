// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {downgrade} from "./widgets.mjs";

export function setupAccountView(root) {
    const $root = $(root);
    const pending = new Set();
    let live = true;
    function request(opts, success, failure) {
        opts.beforeApply = () => live && root.isConnected;
        opts.updateTheme = false;
        const xhr = sysPassApp.requests.getActionCall(opts, success, failure);
        pending.add(xhr);
        xhr.always(() => pending.delete(xhr));
    }

    // The shell owns delegated action clicks. This binder owns widget setup and loads.
    sysPassApp.triggers.views.common($root);
    componentHandler.upgradeElements(root);
    const $files = $root.find("#list-account-files");
    if ($files.length) sysPassApp.actions.account.listFiles($files, true, request);
    const $parent = $root.find("#parent_account_id");
    if ($parent.length) sysPassApp.actions.items.get($parent, undefined, request);

    return () => {
        live = false;
        for (const xhr of pending) xhr.abort();
        sysPassApp.actions.account.clearReveal();
        for (const select of root.querySelectorAll("select")) select.selectize?.destroy();
        downgrade(root);
    };
}
