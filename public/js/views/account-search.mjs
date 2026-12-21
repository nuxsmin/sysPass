// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import {bindControls} from "./search-controls.mjs";

function downgrade(container) {
    const widgets = Array.from(container.querySelectorAll("[data-upgraded]"));
    // The shipped MDL downgrade releases the component registry but leaves
    // tooltip listeners on window, which would retain every old result set.
    for (const widget of widgets) {
        const hide = widget.MaterialTooltip?.boundMouseLeaveAndScrollHandler;
        if (hide) {
            window.removeEventListener("scroll", hide, true);
            window.removeEventListener("touchstart", hide);
        }
    }
    componentHandler.downgradeElements(widgets);
}

export function searchActions($form, request, render) {
    function search(resetOffset = true) {
        $form.find("input[name='sk']").val(sysPassApp.sk.get());
        if (resetOffset) {
            $form.find("input[name='start']").val(0);
        }

        const opts = sysPassApp.requests.getRequestOpts();
        opts.method = "get";
        opts.url = sysPassApp.util.getUrl("/index.php", {r: $form.data("action-route")});
        opts.data = $form.serialize();
        request(opts, json => {
            if (json.status !== 0 || typeof json.data?.html !== "string") {
                sysPassApp.msg.out(json);
                return;
            }
            render(json.data.html);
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
            const isOn = $obj.data("status") === "on";
            const actionRoute = isOn ? $obj.data("action-route-off") : $obj.data("action-route-on");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = "/index.php";
            opts.data = {
                r: sysPassApp.util.buildRoute([actionRoute, $obj.data("item-id")]),
                sk: sysPassApp.sk.get(),
                isAjax: 1
            };

            request(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    $obj.data("status", isOn ? "off" : "on");

                    if (typeof callback === "function") {
                        callback();
                    }
                }
            });
        },
    };
}

export function setupSearch(root, parse) {
    const $root = $(root);
    const $form = $root.find("#frmSearch");
    const $results = $root.find("#res-content");
    const listeners = [];
    const pending = new Set();
    let live = true;

    function on($target, ...args) {
        $target.on(...args);
        listeners.push(() => $target.off(...args));
    }

    function request(opts, apply) {
        const xhr = sysPassApp.requests.getActionCall(opts, response => {
            if (live) apply(response);
        });
        pending.add(xhr);
        xhr.always(() => pending.delete(xhr));
    }

    function render(html) {
        const next = parse(html);
        if (next?.id !== "res-content") {
            sysPassApp.msg.error(sysPassApp.config.LANG[1]);
            return;
        }
        // Keep the delegated container. The existing response already wraps the rows.
        downgrade($results[0]);
        $results.empty();
        $results[0].append(...next.childNodes);
        const summary = $results.find(".sp-pager__summary, .sp-search-empty__summary").first().text().trim();
        if (summary) $root.find("#search-results-status").text(summary);
    }

    const actions = searchActions($form, request, render);
    sysPassApp.triggers.views.common($root);
    bindControls($form, $results, actions, on);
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
        for (const off of listeners) off();
        for (const xhr of pending) xhr.abort?.();
        $form.find("select").each(function () {
            this.selectize?.destroy();
        });
        downgrade(root);
    };
}
