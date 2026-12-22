// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {disposeForm} from "./widgets.mjs";

export function setupAccountView(root, {onParentLoaded} = {}) {
    const $root = $(root);
    const pending = new Set();
    let live = true;
    function request(opts, success, failure) {
        const current = opts.isCurrent;
        opts.isCurrent = () => live && root.isConnected && current?.() !== false;
        opts.updateTheme = false;
        const xhr = sysPassApp.requests.getActionCall(opts, success, failure);
        pending.add(xhr);
        xhr.always(() => pending.delete(xhr));
        return xhr;
    }

    // The shell owns delegated action clicks. This binder owns widget setup and loads.
    sysPassApp.triggers.views.common($root);
    componentHandler.upgradeElements(root);
    // MDL hides the menu after activation. Keep focus on its visible launcher
    // while authorization is pending, including when a request fails.
    const menu = $root.find(".item-actions .mdl-menu")[0];
    function focusLauncher(event) {
        if (event.target.closest('.clip-pass-button, [data-onclick="account/viewPass"], [data-onclick="account/viewPassHistory"]')) {
            $root.find("#actions-menu-account")[0]?.focus();
        }
    }
    menu?.addEventListener("click", focusLauncher);

    const $files = $root.find("#list-account-files");
    const retry = $root.find("#retry-account-files")[0];
    let listing;
    function loadFiles() {
        // A completed upload can supersede an earlier list, including initial load.
        const previous = listing;
        const read = {};
        listing = read;
        previous?.xhr?.abort?.();
        sysPassApp.actions.account.listFiles($files, true, (opts, success, failure) => {
            opts.isCurrent = () => listing === read;
            read.xhr = request(opts, success, failure);
        }, success => {
            listing = null;
            if (retry) {
                if (success && document.activeElement === retry) $files[0].focus();
                retry.hidden = success;
            }
        });
    }
    function retryList() {
        if (!listing && !retry.hidden) loadFiles();
    }
    retry?.addEventListener("click", retryList);
    $files[0]?.addEventListener("sp:file-deleted", loadFiles);
    if ($files.length) loadFiles();
    const $parent = $root.find("#parent_account_id");
    const $passwords = $root.find('input[name="password"], input[name="password_repeat"]');
    const syncPasswordFields = () => {
        const linked = $parent.val() > 0;
        $passwords.prop({disabled: linked, required: !linked});
    };
    if ($parent.length) {
        $parent.on("change", syncPasswordFields);
        sysPassApp.actions.items.get($parent, () => {
            syncPasswordFields();
            onParentLoaded?.($parent.val());
        }, request);
    }
    const $drop = $root.find("#drop-account-files");
    const upload = $drop.length ? sysPassApp.util.fileUpload($drop) : null;
    if (upload) {
        upload.url = sysPassApp.util.getUrl(sysPassApp.actions.ajaxUrl.entrypoint, {
            r: [$drop.data("action-route"), $drop.data("item-id")]
        });
        upload.allowedMime = sysPassApp.config.FILES.ACCOUNT_ALLOWED_MIME;
        upload.requestDoneAction = () => {
            if (live) loadFiles();
        };
    }

    return () => {
        live = false;
        menu?.removeEventListener("click", focusLauncher);
        retry?.removeEventListener("click", retryList);
        $parent.off("change", syncPasswordFields);
        $files[0]?.removeEventListener("sp:file-deleted", loadFiles);
        if ($files[0]) sysPassApp.actions.file.clearDownloadTimers($files[0]);
        upload?.dispose();
        for (const xhr of pending) xhr.abort?.();
        sysPassApp.actions.account.clearReveal();
        disposeForm(root);
    };
}
