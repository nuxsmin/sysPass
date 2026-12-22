// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {clearPasswords} from "./widgets.mjs";
import {setupAccountView} from "./account-view.mjs";

export function setupAccountForm(root) {
    const parentId = root.querySelector("#parent_account_id")?.dataset.selectedId;
    let awaitingParent = Number(parentId) > 0;
    const dispose = setupAccountView(root, {
        onParentLoaded(value) {
            if (String(value) === parentId) awaitingParent = false;
        }
    });
    const form = root.querySelector("#frmAccount");
    const save = root.querySelector('button[type="submit"][form="frmAccount"]');
    const feedback = root.querySelector("[data-account-feedback]");
    const retry = root.querySelector("[data-open-saved]");
    const {actions, requests, config, msg, util} = sysPassApp;
    const creating = root.dataset.spView === "account-create";
    let live = true;
    let pending = false;
    let destination;
    let navigation;
    const current = () => live && root.isConnected;

    function busy(value) {
        pending = value;
        save.disabled = value || Boolean(destination);
        retry.disabled = value;
        save.classList.toggle("is-loading", value);
        if (value) save.setAttribute("aria-busy", "true");
        else save.removeAttribute("aria-busy");
    }

    function recover(message) {
        if (!current()) return;
        busy(false);
        feedback.textContent = message;
        feedback.focus();
    }

    function openSaved() {
        if (!current() || !destination || navigation) return;
        busy(true);
        navigation = actions.getContent({r: destination}, "account", {timeout: 30000});
        // A successful installation unmounts this root before the GET settles.
        navigation.always(() => {
            navigation = null;
            if (current()) {
                retry.hidden = false;
                recover(feedback.dataset.saved);
            }
        });
    }

    function result(response) {
        if (!current()) return;
        const {status, data, description, messages} = response || {};
        if (status === 1 || status === 2) {
            const text = [description, ...(Array.isArray(messages) ? messages : [])]
                .filter(value => typeof value === "string" && value.trim()).join("\n") || config.LANG[1];
            recover(text);
            if (status === 2) msg.warn($("<div>").text(text).html());
            else msg.error(text, {escapeHtml: true});
            return;
        }
        if (status !== 0 || !Number.isSafeInteger(data?.itemId) || data.itemId <= 0
            || data.nextAction !== (creating ? "account/edit" : "account/view")
            || (!creating && String(data.itemId) !== form.dataset.itemId)) {
            recover(feedback.dataset.unconfirmed);
            return;
        }
        destination = [data.nextAction, data.itemId];
        clearPasswords(root);
        if (description) msg.ok(description, {escapeHtml: true});
        openSaved();
    }

    function submit(event) {
        event.preventDefault();
        event.stopPropagation();
        if (!current() || pending || destination) return;
        if (awaitingParent) {
            recover(feedback.dataset.parentUnavailable);
            return;
        }
        busy(true);
        form.classList.add("sp-form-validated");
        // Theme submit handlers first hide any revealed field. Cover submission
        // without blur using the same idempotent encryption as the shell.
        if (config.PKI.AVAILABLE) {
            try {
                for (const field of form.querySelectorAll('input[type="password"]:enabled:not(.passwordfield__no-pki)')) {
                    sysPassApp.encryptFormValue($(field));
                    if (!field.value || Number(field.dataset.length) !== field.value.length) {
                        recover(config.LANG[1]);
                        return;
                    }
                }
            } catch {
                recover(config.LANG[1]);
                return;
            }
        }
        const opts = requests.getRequestOpts();
        opts.data = $(form).serialize();
        if (form.dataset.hash === util.hash.md5(opts.data)) {
            busy(false);
            feedback.textContent = config.LANG[55];
            return;
        }
        for (const select of form.querySelectorAll("select.select-box-tags[data-hash][data-updated=true]")) {
            opts.data += "&" + select.id + "_update=1";
        }
        opts.url = util.getUrl(actions.ajaxUrl.entrypoint, {
            r: util.buildRoute([form.dataset.actionRoute, form.dataset.itemId])
        });
        opts.timeout = 30000;
        opts.isCurrent = current;
        opts.updateTheme = false;
        opts.useStructuredErrors = true;
        feedback.textContent = feedback.dataset.saving;
        requests.getActionCall(opts, result, error => {
            if (error?.status === 1 || error?.status === 2) result(error);
            else recover(feedback.dataset.unconfirmed);
        });
    }

    function revealInvalid(event) {
        if (event.target !== form.querySelector(":invalid")) return;
        const panel = event.target.closest(".mdl-tabs__panel");
        if (panel && !panel.classList.contains("is-active")) {
            root.querySelector('a[href="#' + panel.id + '"]')?.click();
        }
    }

    form.addEventListener("invalid", revealInvalid, true);
    form.addEventListener("submit", submit);
    retry.addEventListener("click", openSaved);
    return () => {
        live = false;
        form.removeEventListener("invalid", revealInvalid, true);
        form.removeEventListener("submit", submit);
        retry.removeEventListener("click", openSaved);
        navigation?.abort();
        dispose();
    };
}
