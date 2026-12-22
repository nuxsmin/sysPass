// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {bindControls} from "./search-controls.mjs";
import {downgrade} from "./widgets.mjs";

export function searchActions($form, request, {loading, render, fail, cancel}) {
    let latestSearch = 0;
    let activeRead;
    const pendingFavorites = new Set();

    function search(resetOffset = true) {
        $form.find("input[name='sk']").val(sysPassApp.sk.get());
        if (resetOffset) {
            $form.find("input[name='start']").val(0);
        }

        const opts = sysPassApp.requests.getRequestOpts();
        opts.method = "get";
        opts.useLoading = false;
        opts.preserveFocus = true;
        opts.useStructuredErrors = true;
        opts.url = sysPassApp.util.getUrl("/index.php", {r: $form.data("action-route")});
        opts.data = $form.serialize();
        const current = ++latestSearch;
        opts.isCurrent = () => current === latestSearch;
        activeRead?.abort?.();
        loading();
        let answered = false;
        activeRead = request(opts, json => {
            if (!opts.isCurrent()) return;
            answered = true;
            if (json?.status !== 0 || typeof json.data?.html !== "string") {
                fail(json);
                return;
            }
            render(json.data.html);
        }, response => {
            if (!opts.isCurrent()) return;
            answered = true;
            fail(response);
        });
        activeRead.always(() => {
            if (!opts.isCurrent()) return;
            activeRead = undefined;
            // The shared request layer skips both callbacks on cancellation.
            if (!answered) {
                ++latestSearch;
                cancel();
            }
        });
    }

    return {
        search,
        sort($button) {
            const key = $button.data("key");
            if (key !== undefined) {
                $form.find("input[name='skey']").val(key);
                $form.find("input[name='sorder']").val($button.data("dir"));
            }
            $form.find("input[name='start']").val($button.data("start"));
            search(false);
        },
        saveFavorite: function ($obj, callback) {
            const itemId = $obj.data("item-id");
            if (pendingFavorites.has(itemId)) return;

            const isOn = $obj.data("status") === "on";
            const actionRoute = isOn ? $obj.data("action-route-off") : $obj.data("action-route-on");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = "/index.php";
            opts.data = {
                r: sysPassApp.util.buildRoute([actionRoute, itemId]),
                sk: sysPassApp.sk.get(),
                isAjax: 1
            };

            pendingFavorites.add(itemId);
            request(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    $obj.data("status", isOn ? "off" : "on");

                    if (typeof callback === "function") {
                        callback();
                    }
                }
            }).always(() => pendingFavorites.delete(itemId));
        },
    };
}

export function setupSearch(root, parse) {
    const $root = $(root);
    const $form = $root.find("#frmSearch");
    const $results = $root.find("#res-content");
    const $status = $root.find("#search-results-status");
    const $retry = $root.find("#search-retry");
    const searchInput = $form.find("#search")[0];
    const listeners = [];
    const pending = new Set();
    let live = true;

    function on($target, ...args) {
        $target.on(...args);
        listeners.push(() => $target.off(...args));
    }

    function request(opts, apply, fail) {
        const isCurrent = opts.isCurrent;
        opts.isCurrent = () => live && (!isCurrent || isCurrent());
        const xhr = sysPassApp.requests.getActionCall(opts, response => {
            if (live) apply(response);
        }, fail);
        pending.add(xhr);
        xhr.always(() => pending.delete(xhr));
        return xhr;
    }

    function loading() {
        if (root.ownerDocument.activeElement === $retry[0]) searchInput.focus();
        $retry.attr("hidden", "");
        $results.attr("aria-busy", "true");
        $status.removeClass("sp-sr-only").text($status.data("loading"));
    }

    function clearStatus() {
        $retry.attr("hidden", "");
        $results.removeAttr("aria-busy");
        $status.addClass("sp-sr-only").text("");
    }

    function clearResults() {
        const active = root.ownerDocument.activeElement;
        const focused = $results[0].contains(active) ? active : null;
        // Keep the delegated container. The existing response already wraps the rows.
        downgrade($results[0]);
        $results.empty();
        return focused;
    }

    function fail(response) {
        const focused = clearResults();
        $results.removeAttr("aria-busy");
        const description = response?.description;
        $status.text(typeof description === "string" && description.trim() ? description : sysPassApp.config.LANG[1]);
        $retry.removeAttr("hidden");
        if (focused) $retry[0].focus();
    }

    function render(html) {
        const next = parse(html);
        if (next?.id !== "res-content") return fail();
        clearStatus();
        const focused = clearResults();
        $results[0].append(...next.childNodes);
        const summary = $results.find(".sp-pager__summary, .sp-search-empty__summary").first().text().trim();
        $status.text(summary);
        if (focused) {
            // Both pagers use the same button IDs. Stay in the original pager at page boundaries.
            const pager = $(focused).closest("#search-pager-top, #search-pager-bottom")[0];
            const region = pager ? $results.find("#" + pager.id)[0] : $results[0];
            const replacement = focused.id && region?.querySelector("#" + CSS.escape(focused.id));
            (replacement || (pager && region?.querySelector("button")) || searchInput).focus();
        }
    }

    const actions = searchActions($form, request, {loading, render, fail, cancel: clearStatus});
    sysPassApp.triggers.views.common($root);
    componentHandler.upgradeElements(root);
    $form.find("#client, #category").each(function () {
        const filter = this.selectize;
        if (!filter) return;
        // Selectize blurs single selections to dismiss mobile keyboards, even on keydown.
        on(filter.$control_input, "keydown", function (event) {
            if (!["Enter", "Escape"].includes(event.key) || root.ownerDocument.activeElement !== root.ownerDocument.body) return;
            const {openOnFocus} = filter.settings;
            filter.settings.openOnFocus = false;
            try {
                this.focus({preventScroll: true});
            } finally {
                filter.settings.openOnFocus = openOnFocus;
            }
        });
    });
    bindControls($form, $results, actions, on);
    on($retry, "click", () => actions.search(false));
    on($form, "submit", event => {
        event.preventDefault();
        actions.search();
    });
    on($form, "reset", event => {
        event.preventDefault();
        $form.find("input:text").val("").parent("div").removeClass("is-dirty");
        $form.find("input:checkbox").prop("checked", false);
        $form.find("input[name='skey'], input[name='sorder']").val(0);
        $form.find("select").each(function () {
            this.selectize?.clear(true);
        });
        actions.search();
    });
    on($form.find("select, #rpp"), "change", () => actions.search());
    on($form.find("#globalSearch"), "click", function () {
        $form.find("input[name='gsearch']").val(this.checked ? 1 : 0);
        actions.search();
    });
    on($results, "click", '[data-onclick="account/sort"]', function () {
        actions.sort($(this));
    });

    return () => {
        live = false;
        clearStatus();
        sysPassApp.actions.account.clearReveal();
        for (const off of listeners) off();
        for (const xhr of pending) xhr.abort?.();
        $form.find("select").each(function () {
            this.selectize?.destroy();
        });
        downgrade(root);
    };
}
