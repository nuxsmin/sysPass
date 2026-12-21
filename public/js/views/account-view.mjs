// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {disposeForm} from "./widgets.mjs";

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
    const $passwords = $root.find('input[name="password"], input[name="password_repeat"]');
    const syncPasswordFields = () => {
        const linked = $parent.val() > 0;
        $passwords.prop({disabled: linked, required: !linked});
    };
    if ($parent.length) {
        $parent.on("change", syncPasswordFields);
        sysPassApp.actions.items.get($parent, syncPasswordFields, request);
    }
    const $drop = $root.find("#drop-account-files");
    const upload = $drop.length ? sysPassApp.util.fileUpload($drop) : null;
    if (upload) {
        upload.url = sysPassApp.util.getUrl(sysPassApp.actions.ajaxUrl.entrypoint, {
            r: [$drop.data("action-route"), $drop.data("item-id")]
        });
        upload.allowedMime = sysPassApp.config.FILES.ACCOUNT_ALLOWED_MIME;
        upload.requestDoneAction = () => {
            if (live) sysPassApp.actions.account.listFiles($files, false, request);
        };
    }

    return () => {
        live = false;
        $parent.off("change", syncPasswordFields);
        if (upload) upload.requestDoneAction = null;
        for (const xhr of pending) xhr.abort();
        sysPassApp.actions.account.clearReveal();
        disposeForm(root);
    };
}
