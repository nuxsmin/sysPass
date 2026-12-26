/*
 * sysPass
 *
 * @author nuxsmin
 * @link https://syspass.org
 * @copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
 *
 * This file is part of sysPass.
 *
 * sysPass is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * sysPass is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 *  along with sysPass.  If not, see <http://www.gnu.org/licenses/>.
 */

sysPass.Actions = function (log) {
    "use strict";

    // Variable para almacenar la llamada a setTimeout()

    // Atributos de la ordenación de búsquedas
    const order = {key: 0, dir: 0};

    // Objeto con las URLs de las acciones
    const ajaxUrl = {
        entrypoint: "/index.php"
    };

    Object.freeze(ajaxUrl);

    // Función para cargar el contenido de la acción del menú seleccionada
    const getContent = function (data, view, {canApply, refreshPanel, afterRender} = {}) {
        log.info("getContent");

        if (sysPassApp.triggers?.allowTotpDeparture?.() === false) {
            return $.Deferred().promise();
        }

        const opts = sysPassApp.requests.getRequestOpts();
        // Keep Security Manager reads token-free on initial load, tab refresh and Back.
        opts.omitActionToken = (Array.isArray(data.r) ? data.r[0] : data.r) === "securityManager/index";
        data = {...data, isAjax: 1};
        if (opts.omitActionToken) {
            delete data.sk;
        } else {
            data.sk = sysPassApp.sk.get();
        }

        opts.method = "get";
        opts.type = "html";
        opts.addHistory = refreshPanel === undefined;
        opts.preserveFocus = refreshPanel !== undefined;
        let appearanceVersionAtRequest = confirmedAppearanceVersion;
        opts.beforeSend = () => { appearanceVersionAtRequest = confirmedAppearanceVersion; };
        opts.beforeApply = () => canApply?.() !== false && sysPassApp.triggers?.allowTotpDeparture?.() !== false;
        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, data);

        return sysPassApp.requests.getActionCall(opts, function (response) {
            if (refreshPanel) {
                refreshPanel(response);
                return;
            }
            const $content = $("#content");

            $content.empty().html(response);

            const views = sysPassApp.triggers.views;
            views.common($content);
            reconcileAppearanceForms($content.find(appearanceForms), appearanceVersionAtRequest);

            if (view !== undefined && typeof views[view] === "function") {
                views[view]();
            }

            if (afterRender?.()) {
                opts.preserveFocus = true;
            }

            const $mdlContent = $(".mdl-layout__content");

            if ($mdlContent.scrollTop() > 0) {
                $mdlContent.animate({scrollTop: 0}, 1000);
            }
        }, refreshPanel ? () => sysPassApp.msg.error(sysPassApp.config.LANG[1]) : undefined);
    };

    let lastPopupTrigger = null;

    const findGridControl = function (table, control) {
        const rowId = control.closest("tr[data-item-id]")?.dataset.itemId;
        const route = control.dataset.actionRoute;
        return rowId && route
            ? table?.querySelector(`tr[data-item-id="${CSS.escape(rowId)}"] [data-action-route="${CSS.escape(route)}"]`)
            : control.id && table?.querySelector("#" + CSS.escape(control.id));
    };

    function replaceGridRows($target, html) {
        const scroller = $target[0].querySelector(".sp-table-scroll");
        const $markup = $("<div>").append($.parseHTML(html));
        const incomingScroller = $markup.children(".sp-table-scroll")[0];
        if (scroller && incomingScroller) {
            // Hidden tabs report zero offsets. Keep the scrolling box mounted.
            $(scroller).html(incomingScroller.innerHTML);
            $(scroller).siblings().remove();
            $(scroller).after($markup.children().not(incomingScroller));
            return scroller;
        }
        $target.empty().append($markup.contents());
    }

    function captureGridScroll(target) {
        const previous = target.querySelector(".sp-table-scroll");
        const left = previous?.scrollLeft ?? 0;
        const top = previous?.scrollTop ?? 0;
        return () => {
            const scroll = target.querySelector(".sp-table-scroll");
            scroll?.scrollTo(left, top);
            return scroll;
        };
    }

    function syncGridStart(form, read, start) {
        if (start !== undefined) {
            form.elements.start.value = start;
            const criteria = new URLSearchParams(read.data);
            criteria.set("start", start);
            read.data = criteria.toString();
        }
    }

    const findItemPresetControl = function (table, control) {
        return findGridControl(table, control) || document.getElementById("menu-tblItemPreset-menu-lower-right");
    };

    const getFocusablePopupElements = function ($boxPopup) {
        if (!$boxPopup || $boxPopup.length === 0 || !$boxPopup[0] || typeof $boxPopup[0].querySelectorAll !== "function") {
            return [];
        }

        const nodes = Array.from(
            $boxPopup[0].querySelectorAll(
                "a[href], button:not([disabled]), input:not([disabled]):not([type='hidden']), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex='-1'])"
            )
        );

        return nodes.filter(function (el) {
            return !el.hasAttribute("disabled")
                && el.getAttribute("aria-hidden") !== "true"
                && (!$boxPopup[0].classList?.contains("sp-item-preset-dialog") || el.tabIndex >= 0)
                && (el.offsetWidth > 0 || el.offsetHeight > 0 || el.getClientRects().length > 0);
        });
    };

    const isPopupDirty = function ($boxPopup) {
        if (!$boxPopup || $boxPopup.length === 0 || typeof $boxPopup.find !== "function") {
            return false;
        }

        const $form = $boxPopup.find("form.form-action");

        if (!$form || $form.length === 0 || typeof $form.attr !== "function") {
            return false;
        }

        if ($form.attr("id") === "frmTokens" && $form.attr("aria-busy") === "true") {
            return true;
        }

        const route = $form.attr("data-action-route") || $form.attr("data-route");

        if (!route) {
            return false;
        }

        const domForm = $form[0];
        if (domForm && typeof domForm.querySelectorAll === "function") {
            const fields = domForm.querySelectorAll("input, textarea, select");
            for (let i = 0; i < fields.length; i++) {
                const field = fields[i];
                if (field.disabled || field.readOnly || field.type === "hidden") {
                    continue;
                }
                if (field.type === "checkbox" || field.type === "radio") {
                    if (field.checked !== field.defaultChecked) {
                        return true;
                    }
                } else if (field.tagName === "SELECT") {
                    for (let j = 0; j < field.options.length; j++) {
                        if (field.options[j].selected !== field.options[j].defaultSelected) {
                            return true;
                        }
                    }
                } else if (field.value !== field.defaultValue || (field.dataset && field.dataset.pass)) {
                    return true;
                }
            }
        }

        const initialHash = $form.attr("data-hash");

        if (!initialHash
            || typeof $form.serialize !== "function"
            || typeof sysPassApp === "undefined"
            || !sysPassApp.util
            || !sysPassApp.util.hash
            || typeof sysPassApp.util.hash.md5 !== "function"
        ) {
            return false;
        }

        return initialHash !== sysPassApp.util.hash.md5($form.serialize());
    };

    /**
     * Mostrar el contenido en una caja flotante
     *
     * @param response
     * @param {Object} callback
     * @param {function} callback.open
     * @param {function} callback.close
     * @param {Element} callback.trigger
     * @param {string} callback.focus
     * @param {boolean} callback.enableEscapeKey
     */
    const showFloatingBox = function (response, callback) {
        response = response || "";

        if (callback && callback.trigger && typeof callback.trigger.focus === "function") {
            lastPopupTrigger = callback.trigger;
        } else if (typeof document !== "undefined" && document.activeElement && document.activeElement !== document.body) {
            lastPopupTrigger = document.activeElement;
        } else {
            lastPopupTrigger = null;
        }

        $.magnificPopup.open({
            items: {
                src: response,
                type: "inline"
            },
            closeOnBgClick: false,
            focus: callback?.focus ?? "",
            enableEscapeKey: callback?.enableEscapeKey ?? true,
            autoFocusLast: false,
            callbacks: {
                open: function () {
                    const $boxPopup = $("#box-popup");
                    const requestedFocus = callback?.focus ? $boxPopup[0]?.querySelector(callback.focus) : null;

                    if ($boxPopup && $boxPopup.length > 0 && typeof $boxPopup.attr === "function") {
                        if (!$boxPopup.attr("role")) {
                            $boxPopup.attr("role", "dialog");
                        }
                        $boxPopup.attr("aria-modal", "true");

                        if (typeof $boxPopup.find === "function") {
                            const $heading = $boxPopup.find("h2").first();
                            if ($heading && $heading.length > 0 && typeof $heading.attr === "function") {
                                if (!$heading.attr("id")) {
                                    $heading.attr("id", "box-popup-title");
                                }
                                if (!$boxPopup.attr("aria-labelledby")) {
                                    $boxPopup.attr("aria-labelledby", $heading.attr("id"));
                                }
                            }
                        }

                        if ($boxPopup[0]?.classList?.contains("sp-auth-token-dialog")) {
                            $boxPopup[0].addEventListener("keydown", function (event) {
                                if (event.key !== "Escape") {
                                    return;
                                }

                                const select = Array.from(this.querySelectorAll("select"))
                                    .find(field => field.selectize?.isOpen);
                                event.preventDefault();
                                event.stopPropagation();
                                if (select) {
                                    const control = select.selectize;
                                    const openOnFocus = control.settings.openOnFocus;
                                    control.close();
                                    control.settings.openOnFocus = false;
                                    control.$control_input[0].focus();
                                    control.settings.openOnFocus = openOnFocus;
                                } else if (!this.querySelector('#frmTokens[aria-busy="true"]')) {
                                    closeFloatingBox();
                                }
                            }, true);
                        }

                        if (typeof $boxPopup.on === "function") {
                            $boxPopup.off("keydown.spModalTrap").on("keydown.spModalTrap", function (e) {
                                if (e.key === "Escape") {
                                    e.preventDefault();
                                    e.stopPropagation();
                                    if (callback?.canDismiss?.(this) !== false) {
                                        closeFloatingBox();
                                    }
                                    return;
                                }

                                if (e.key !== "Tab") {
                                    return;
                                }

                                const focusables = getFocusablePopupElements($boxPopup);

                                if (focusables.length === 0) {
                                    e.preventDefault();
                                    return;
                                }

                                const first = focusables[0];
                                const last = focusables[focusables.length - 1];
                                const active = typeof document !== "undefined" ? document.activeElement : null;

                                if (e.shiftKey) {
                                    // A programmatically focused heading is outside the tab order.
                                    const atInitialHeading = active === requestedFocus && requestedFocus?.tabIndex < 0;
                                    if (active === first || atInitialHeading || !$boxPopup[0].contains(active)) {
                                        e.preventDefault();
                                        last.focus();
                                    }
                                } else if (active === last || !$boxPopup[0].contains(active)) {
                                    e.preventDefault();
                                    first.focus();
                                }
                            });
                        }
                    }

                    sysPassApp.triggers.views.common($boxPopup);

                    if (callback !== undefined && typeof callback.open === "function") {
                        callback.open($boxPopup);
                    }

                    if ($boxPopup && $boxPopup.length > 0) {
                        const initialFocus = requestedFocus || getFocusablePopupElements($boxPopup)[0];
                        if (typeof initialFocus?.focus === "function") {
                            initialFocus.focus();
                        }
                    }

                    const mfpInstance = $.magnificPopup.instance;
                    const handleBgClick = function (e) {
                        const $popup = $("#box-popup");
                        if ($popup && $popup.length > 0 && e && e.target) {
                            if (e.target === $popup[0] || (typeof $.contains === "function" && $.contains($popup[0], e.target))) {
                                return;
                            }
                        }
                        if (!isPopupDirty($popup) && callback?.canDismiss?.($popup[0]) !== false) {
                            closeFloatingBox();
                        }
                    };
                    if (mfpInstance && mfpInstance.bgOverlay && typeof mfpInstance.bgOverlay.off === "function") {
                        mfpInstance.bgOverlay.off("click.mfp click.spModalBg").on("click.spModalBg", handleBgClick);
                    }
                    if (mfpInstance && mfpInstance.wrap && typeof mfpInstance.wrap.off === "function") {
                        mfpInstance.wrap.off("click.spModalBg").on("click.spModalBg", handleBgClick);
                    }
                },
                close: function () {
                    const $boxPopup = $("#box-popup");
                    if ($boxPopup && $boxPopup.length > 0 && typeof $boxPopup.off === "function") {
                        $boxPopup.off("keydown.spModalTrap");
                    }

                    if (callback !== undefined && typeof callback.close === "function") {
                        callback.close();
                    }

                    const triggerToFocus = lastPopupTrigger;
                    lastPopupTrigger = null;

                    if (triggerToFocus && typeof triggerToFocus.focus === "function") {
                        setTimeout(function () {
                            if (typeof document === "undefined" || !document.contains || document.contains(triggerToFocus)) {
                                triggerToFocus.focus();
                            }
                        }, 0);
                    }
                }
            },
            showCloseBtn: false
        });
    };

    /**
     * Mostrar una vista previa de archivo adjunto
     *
     * @param $obj
     * @param response
     */
    const showImageBox = function ($obj, response) {
        const triggerEl = ($obj && $obj.length > 0 && $obj[0]) ? $obj[0] : null;
        const lang = (sysPassApp.config && sysPassApp.config.LANG) || {};
        const closeLabel = lang[77] || "Close preview";
        const errorLabel = lang[1] || "There was an error";

        let $parsed;
        if (typeof response === "string") {
            $parsed = $("<div>").html(response);
        } else if (response && typeof response === "object") {
            $parsed = $("<div>").append(response);
        } else {
            return showFloatingBox(response, {trigger: triggerEl});
        }

        let $boxPopup = $parsed.find("#box-popup").first();
        const $img = ($boxPopup.length > 0 ? $boxPopup : $parsed).find("img").first();
        const $pre = ($boxPopup.length > 0 ? $boxPopup : $parsed).find("pre").first();

        if ($boxPopup.length === 0) {
            if ($img.length === 0 && $pre.length === 0) {
                return showFloatingBox(response, {trigger: triggerEl});
            }

            const $legacyTitle = $parsed.find(".title").first();
            const titleText = ($legacyTitle.length > 0 ? $legacyTitle.text() : ($img.attr("alt") || "")).trim();
            const isImage = $img.length > 0;

            $boxPopup = $("<div>")
                .attr("id", "box-popup")
                .addClass("sp-dialog sp-attachment-preview")
                .addClass(isImage ? "image sp-attachment-preview--image" : "sp-attachment-preview--text")
                .attr("role", "dialog")
                .attr("aria-modal", "true")
                .attr("aria-labelledby", "box-popup-title");

            const $header = $("<div>").addClass("sp-attachment-preview__header");
            const $title = $("<div>")
                .addClass("title")
                .attr("id", "box-popup-title")
                .attr("role", "heading")
                .attr("aria-level", "2")
                .text(titleText);

            const $closeBtn = $("<button>")
                .attr("type", "button")
                .addClass("btn-popup-close sp-attachment-preview__close")
                .attr("title", closeLabel)
                .attr("aria-label", closeLabel)
                .append($("<i>").addClass("material-icons").attr("aria-hidden", "true").text("close"));

            $header.append($title, $closeBtn);

            const $body = $("<div>").addClass("sp-attachment-preview__body");
            if (isImage) {
                $img.detach().addClass("sp-attachment-preview__img");
                $body.append($img);
            } else {
                $pre.detach().addClass("sp-attachment-preview__pre");
                $body.append($pre);
            }

            $boxPopup.append($header, $body);
        } else {
            $boxPopup.detach();
            $boxPopup
                .addClass("sp-dialog sp-attachment-preview")
                .attr("role", "dialog")
                .attr("aria-modal", "true");

            if (!$boxPopup.attr("aria-labelledby")) {
                $boxPopup.attr("aria-labelledby", "box-popup-title");
            }

            const $title = $boxPopup.find(".title").first();
            if ($title.length > 0 && !$title.attr("id")) {
                $title.attr("id", "box-popup-title");
            }

            if ($img.length > 0 && !$img.hasClass("sp-attachment-preview__img")) {
                $img.addClass("sp-attachment-preview__img");
            }

            if ($pre.length > 0 && !$pre.hasClass("sp-attachment-preview__pre")) {
                $pre.addClass("sp-attachment-preview__pre");
            }
        }

        if ($img.length > 0 && typeof $img.one === "function") {
            $img.one("error", function () {
                const $body = $boxPopup.find(".sp-attachment-preview__body").first();
                $img.hide();
                if ($body.length > 0 && $body.find(".sp-attachment-preview__error").length === 0) {
                    const $err = $("<p>")
                        .addClass("sp-attachment-preview__error")
                        .attr("role", "alert")
                        .text(errorLabel);
                    $body.append($err);
                }
            });
        }

        const updateScrollableBody = function () {
            const $popup = $("#box-popup");
            const $body = ($popup && $popup.length > 0 && typeof $popup.find === "function")
                ? $popup.find(".sp-attachment-preview__body").first()
                : null;
            const bodyEl = ($body && $body.length > 0) ? $body[0] : null;

            if (!bodyEl) {
                return;
            }

            const isScrollable = (bodyEl.scrollHeight > bodyEl.clientHeight + 1)
                || (bodyEl.scrollWidth > bodyEl.clientWidth + 1);

            if (isScrollable) {
                $body.attr("tabindex", "0")
                    .attr("role", "region")
                    .attr("aria-labelledby", "box-popup-title");
            } else if (typeof $body.removeAttr === "function") {
                $body.removeAttr("tabindex")
                    .removeAttr("role")
                    .removeAttr("aria-labelledby");
            }
        };

        return showFloatingBox($boxPopup, {
            trigger: triggerEl,
            open: function () {
                updateScrollableBody();

                if ($img.length > 0 && typeof $img.one === "function") {
                    $img.one("load", updateScrollableBody);
                }

                if (typeof window !== "undefined") {
                    const $window = $(window);
                    if ($window && typeof $window.off === "function" && typeof $window.on === "function") {
                        $window.off("resize.spPreviewScroll").on("resize.spPreviewScroll", updateScrollableBody);
                    }
                }
            },
            close: function () {
                if (typeof window !== "undefined") {
                    const $window = $(window);
                    if ($window && typeof $window.off === "function") {
                        $window.off("resize.spPreviewScroll");
                    }
                }
            }
        });
    };

    /**
     * Cerrar los diálogos
     */
    const closeFloatingBox = function () {
        $.magnificPopup.close();
    };

    /**
     * Objeto con acciones para las cuentas
     */
    const account = {
        view: function ($obj) {
            log.info("account:show");

            getContent({r: [$obj.data("action-route"), $obj.data("item-id")]}, "account");
        },
        viewHistory: function ($obj) {
            log.info("account:showHistory");

            getContent({r: [$obj.data("action-route"), $obj.val()]}, "account");
        },
        edit: function ($obj) {
            log.info("account:edit");

            getContent({r: [$obj.data("action-route"), $obj.data("item-id")]}, "account");
        },
        delete: function ($obj) {
            log.info("account:delete");

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[3] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        sysPassApp.msg.error(sysPassApp.config.LANG[44]);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        const opts = sysPassApp.requests.getRequestOpts();
                        opts.url = ajaxUrl.entrypoint;
                        opts.data = {
                            r: sysPassApp.util.buildRoute([$obj.data("action-route"), $obj.data("item-id")]),
                            sk: sysPassApp.sk.get()
                        };

                        sysPassApp.requests.getActionCall(opts, function (json) {
                            sysPassApp.msg.out(json);

                            if (json && Number(json.status) === 10) {
                                return;
                            }

                            account.search($obj);
                        });
                    }
                }
            });
        },
        // Ver la clave de una cuenta
        viewPass: function ($obj) {
            log.info("account:viewPass");

            const parentId = $obj.data("parent-id") || 0;
            const id = parentId === 0 ? $obj.data("item-id") : parentId;
            const menuId = $obj.closest(".mdl-menu").attr("for");
            const trigger = (menuId && document.getElementById(menuId)) || $obj[0];

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), id, parentId],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json.status !== 0) {
                    sysPassApp.msg.out(json);
                } else {
                    const $container = $(json.data.html);
                    let dismissTimer;
                    const scheduleDismiss = () => {
                        clearTimeout(dismissTimer);
                        dismissTimer = setTimeout(closeFloatingBox, 30000);
                    };

                    showFloatingBox($container, {
                        trigger,
                        close: () => clearTimeout(dismissTimer)
                    });

                    scheduleDismiss();
                    $container.on("mouseleave", scheduleDismiss)
                        .on("mouseenter", () => clearTimeout(dismissTimer));
                }
            });
        },
        // Ver la clave de una cuenta
        viewPassHistory: function ($obj) {
            log.info("account:viewPassHistory");

            account.viewPass($obj);
        },
        copyPass: function ($obj) {
            log.info("account:copyPass");

            const parentId = $obj.data("parent-id") || 0;
            const id = parentId === 0 ? $obj.data("item-id") : parentId;

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.async = false;
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), id],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            return sysPassApp.requests.getActionCall(opts);
        },
        copy: function ($obj) {
            log.info("account:copy");

            getContent({r: [$obj.data("action-route"), $obj.data("item-id")]}, "account");
        },
        saveFavorite: function ($obj, callback) {
            log.info("account:saveFavorite");

            const isOn = $obj.data("status") === "on";
            const actionRoute = isOn ? $obj.data("action-route-off") : $obj.data("action-route-on");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint;
            opts.data = {
                r: sysPassApp.util.buildRoute([actionRoute, $obj.data("item-id")]),
                sk: sysPassApp.sk.get(),
                isAjax: 1
            };

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    $obj.data("status", isOn ? "off" : "on");

                    if (typeof callback === "function") {
                        callback();
                    }
                }
            });
        },
        request: function ($obj) {
            log.info("account:request");

            if ($obj.data("submitting")) {
                return;
            }

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
                r: sysPassApp.util.buildRoute([$obj.data("action-route"), $obj.data("item-id")])
            });
            opts.data = $obj.serialize() + "&sk=" + sysPassApp.sk.get();

            const $send = $("button[form='" + $obj.attr("id") + "']");
            const releaseSubmission = function () {
                $obj.removeData("submitting");
                $send.prop("disabled", false);
            };

            $obj.data("submitting", true);
            $send.prop("disabled", true);

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0 && json.data?.nextAction !== undefined) {
                    getContent({r: json.data.nextAction}, "account").always(releaseSubmission);
                } else {
                    releaseSubmission();
                }
            }).fail(releaseSubmission);
        },
        // Mostrar los botones de acción en los resultados de búsqueda
        menu: function ($obj) {
            $obj.hide();

            const actions = $obj.parent().children(".actions-optional");
            actions.show(250);
        },
        sort: function ($obj) {
            log.info("account:sort");

            const $frmSearch = $("#frmSearch");

            const sortKey = $obj.data("key");
            if (sortKey !== undefined) {
                $frmSearch.find("input[name=\"skey\"]").val(sortKey);
                $frmSearch.find("input[name=\"sorder\"]").val($obj.data("dir"));
            }

            $frmSearch.find("input[name=\"start\"]").val($obj.data("start"));

            account.search();
        },
        editPass: function ($obj) {
            log.info("account:editpass");

            const parentId = $obj.data("parent-id");
            const itemId = parentId === undefined ? $obj.data("item-id") : parentId;

            getContent({r: [$obj.data("action-route"), itemId]}, "account");
        },
        saveEditRestore: function ($obj) {
            log.info("account:restore");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint;
            opts.data = {
                r: sysPassApp.util.buildRoute([$obj.data("action-route"), $obj.data("history-id"), $obj.data("item-id")]),
                sk: sysPassApp.sk.get()
            };

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status !== 0 || json.data === null || typeof json.data !== "object") {
                    return;
                }

                if (json.data.itemId !== undefined
                    && json.data.nextAction !== undefined
                ) {
                    getContent({r: [json.data.nextAction, json.data.itemId]}, "account");
                }
            });
        },
        listFiles: function ($obj, preserveFocus = false) {
            log.info("account:getfiles");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.type = "html";
            opts.preserveFocus = preserveFocus;
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), $obj.data("item-id")],
                    del: $obj.data("delete"),
                    sk: sysPassApp.sk.get()
                });

            const fallbackError = (sysPassApp.config && sysPassApp.config.LANG && sysPassApp.config.LANG[1] !== undefined)
                ? sysPassApp.config.LANG[1]
                : "An error occurred";

            const renderError = function (message) {
                const errorNode = document.createElement("p");
                errorNode.className = "error round";
                errorNode.textContent = message;

                $obj.empty().append(errorNode);
            };

            const parseJsonEnvelope = function (value) {
                if (value !== null && typeof value === "object") {
                    return Array.isArray(value) ? null : value;
                }

                if (typeof value !== "string") {
                    return null;
                }

                const trimmed = value.trim();

                if (!trimmed.startsWith("{")) {
                    return null;
                }

                try {
                    const parsed = JSON.parse(trimmed);
                    return (parsed !== null && typeof parsed === "object" && !Array.isArray(parsed))
                        ? parsed
                        : null;
                } catch (e) {
                    return null;
                }
            };

            const normalizeStatus = function (status) {
                const statusCodes = {OK: 0, ERROR: 1, WARNING: 2};

                return (typeof status === "string" && statusCodes[status] !== undefined)
                    ? statusCodes[status]
                    : status;
            };

            sysPassApp.requests.getActionCall(opts, function (response) {
                const envelope = parseJsonEnvelope(response);

                if (envelope !== null) {
                    const normalized = Object.assign({}, envelope, {
                        status: normalizeStatus(envelope.status)
                    });

                    if (normalized.status === 0
                        && normalized.data !== null
                        && typeof normalized.data === "object"
                        && typeof normalized.data.html === "string"
                        && /<[a-zA-Z][^>]*>/.test(normalized.data.html)
                    ) {
                        $obj.html(normalized.data.html);
                        return;
                    }

                    const message = (typeof normalized.description === "string" && normalized.description.trim().length > 0)
                        ? normalized.description
                        : fallbackError;

                    if (normalized.status === 0) {
                        sysPassApp.msg.error(message);
                    } else {
                        sysPassApp.msg.out(normalized);
                    }

                    renderError(message);
                    return;
                }

                if (typeof response !== "string") {
                    sysPassApp.msg.error(fallbackError);
                    renderError(fallbackError);
                    return;
                }

                const trimmed = response.trim();

                if (trimmed.length === 0
                    || trimmed === "null"
                    || trimmed.startsWith("{")
                    || trimmed.startsWith("[")
                ) {
                    sysPassApp.msg.error(fallbackError);
                    renderError(fallbackError);
                    return;
                }

                if (/<[a-zA-Z][^>]*>/.test(trimmed)) {
                    $obj.html(response);
                    return;
                }

                sysPassApp.msg.error(trimmed);
                renderError(trimmed);
            }, function () {
                sysPassApp.msg.error(fallbackError);
                renderError(fallbackError);
            });
        },
        search: function ($obj) {
            log.info("account:search");

            const $frmSearch = $("#frmSearch");
            $frmSearch.find("input[name='sk']").val(sysPassApp.sk.get());

            order.key = $frmSearch.find("input[name='skey']").val();
            order.dir = $frmSearch.find("input[name='sorder']").val();

            if ($obj !== undefined) {
                $frmSearch.find("input[name='start']").val(0);
            }

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {r: $frmSearch.data("action-route")});
            opts.data = $frmSearch.serialize();

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json.status !== 0 || json.data === null || typeof json.data !== "object") {
                    sysPassApp.msg.out(json);
                    return;
                }

                const $resContent = $("#res-content");
                $resContent.empty().html(json.data.html);

                const $liveStatus = $("#search-results-status");
                if ($liveStatus && $liveStatus.length > 0 && typeof $resContent.find === "function") {
                    const $summary = $resContent.find(".sp-pager__summary, .sp-search-empty__summary");
                    if ($summary && typeof $summary.first === "function") {
                        const summaryText = String($summary.first().text() || "").trim();
                        if (summaryText !== "") {
                            $liveStatus.text(summaryText);
                        }
                    }
                }
            });
        },
        save: function ($obj) {
            log.info("account:save");

            if (typeof $obj.attr === "function" && $obj.attr("data-submitting") === "1") {
                return;
            }

            const formId = typeof $obj.attr === "function" ? $obj.attr("id") : null;
            const $submitBtn = formId ? $("button[form='" + formId + "']") : null;

            const setSubmittingState = function (submitting) {
                if (typeof $obj.attr === "function") {
                    if (submitting) {
                        $obj.attr("data-submitting", "1");
                    } else if (typeof $obj.removeAttr === "function") {
                        $obj.removeAttr("data-submitting");
                    } else {
                        $obj.attr("data-submitting", "0");
                    }
                }

                if ($submitBtn && typeof $submitBtn.attr === "function") {
                    if (typeof $submitBtn.prop === "function") {
                        $submitBtn.prop("disabled", submitting);
                    }
                    if (submitting) {
                        $submitBtn.attr("disabled", "disabled");
                        $submitBtn.attr("aria-busy", "true");
                        if (typeof $submitBtn.addClass === "function") {
                            $submitBtn.addClass("is-loading");
                        }
                    } else {
                        if (typeof $submitBtn.removeAttr === "function") {
                            $submitBtn.removeAttr("disabled");
                            $submitBtn.removeAttr("aria-busy");
                        }
                        if (typeof $submitBtn.removeClass === "function") {
                            $submitBtn.removeClass("is-loading");
                        }
                    }
                }
            };

            const recoverFromSaveFailure = function (restoreFocus = true) {
                setSubmittingState(false);

                const button = $submitBtn?.[0];
                if (restoreFocus && formId === "frmEditPass" && button?.isConnected
                    && button.ownerDocument.activeElement === button.ownerDocument.body
                ) {
                    button.focus();
                }
            };

            setSubmittingState(true);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
                r: sysPassApp.util.buildRoute([$obj.data("action-route"), $obj.data("item-id")])
            });
            opts.data = $obj.serialize();

            // Sets which "select" elements should be updated
            $("select.select-box-tags[data-hash][data-updated=true]").each(function (index, value) {
                opts.data += "&" + value.getAttribute("id") + "_update=1";
            });

            const req = sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status !== 0 || json.data === null || typeof json.data !== "object") {
                    recoverFromSaveFailure(json.status !== 10);
                    return;
                }

                if (json.data.itemId !== undefined
                    && json.data.nextAction !== undefined
                ) {
                    getContent({r: [json.data.nextAction, json.data.itemId]}, "account");
                } else {
                    recoverFromSaveFailure();
                }
            });

            if (req && typeof req.fail === "function") {
                req.fail(() => recoverFromSaveFailure());
            } else if (req && typeof req.catch === "function") {
                req.catch(() => recoverFromSaveFailure());
            }
        }
    };

    /**
     * Actualizar los elemento de un select
     *
     * @param $obj
     */
    const items = {
        get: function ($obj, onSelected) {
            log.info("items:get");

            const $dst = $obj[0].selectize;
            $dst.clearOptions();
            $dst.load(function (callback) {
                const opts = sysPassApp.requests.getRequestOpts();
                opts.method = "get";
                opts.preserveFocus = true;
                opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                    {
                        r: [$obj.data("action-route"), $obj.data("item-id")],
                        sk: sysPassApp.sk.get()
                    });

                sysPassApp.requests.getActionCall(opts, function (json) {
                    callback(json.data);

                    $dst.setValue($obj.data("selected-id"), true);
                    onSelected?.();

                    sysPassApp.triggers.updateFormHash();
                });
            });
        },
        update: function ($obj) {
            log.info("items:update");

            const $dst = $("#" + $obj.data("item-dst"))[0].selectize;

            const selected = $dst.getValue();

            $dst.clearOptions();
            $dst.load(function (callback) {
                const opts = sysPassApp.requests.getRequestOpts();
                opts.method = "get";
                opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                    {
                        r: $obj.data("item-route"),
                        sk: sysPassApp.sk.get()
                    });

                sysPassApp.requests.getActionCall(opts, function (json) {
                    callback(json);
                    $dst.setValue(selected, true);
                });
            });
        }
    };

    let appearanceSavePending = false;
    let appearanceSaveVersion = 0;
    let confirmedAppearanceVersion = 0;
    const confirmedAppearance = new Map();
    const appearanceFormBaselines = new WeakMap();
    const appearanceForms = "form[data-appearance-save]";

    const otherAppearanceFields = function (field, serialized) {
        const fields = new URLSearchParams(serialized);
        fields.delete(field);
        fields.delete("sk");
        return fields.toString();
    };

    const rememberAppearanceForm = function ($form, serialized) {
        appearanceFormBaselines.set($form[0], serialized);
        $form.attr("data-hash", sysPassApp.util.hash.md5(serialized));
    };

    const reconcileAppearanceForms = function ($forms, sinceVersion) {
        $forms?.each(function () {
            const $form = $(this);
            const form = $form[0];
            const field = $form.attr("data-appearance-save");
            const confirmed = confirmedAppearance.get(field);
            const baseline = appearanceFormBaselines.get(form);
            const mode = form?.elements?.namedItem?.(field);
            if (!confirmed || confirmed.version <= sinceVersion || baseline === undefined || !mode) {
                return;
            }

            if (mode.value === new URLSearchParams(baseline).get(field)) {
                if (mode.selectize) {
                    mode.selectize.setValue(confirmed.mode, true);
                } else {
                    mode.value = confirmed.mode;
                }
            }

            const saved = baseline.split("&").map(part =>
                part.startsWith(field + "=") ? field + "=" + encodeURIComponent(confirmed.mode) : part
            ).join("&");
            rememberAppearanceForm($form, saved);
        });
    };

    const showAppearanceSaveState = function ($form) {
        if (appearanceSavePending) {
            $form.attr("aria-busy", "true");
        } else {
            $form.removeAttr("aria-busy");
        }

        const form = $form[0];
        if (!form?.id) {
            return;
        }
        const status = document.querySelector(`[data-appearance-save-status="${form.id}"]`);
        if (status) {
            const message = appearanceSavePending ? status.dataset.pendingMessage : "";
            if (status.textContent !== message) {
                status.textContent = message;
            }
        }
        for (const control of form.elements) {
            if (control.type === "submit") {
                if (appearanceSavePending) {
                    control.setAttribute("aria-disabled", "true");
                } else {
                    control.removeAttribute("aria-disabled");
                }
            }
        }
    };

    const initAppearanceSaveForms = function ($container) {
        $container.find(appearanceForms).each(function () {
            const $form = $(this);
            const form = $form[0];
            if (!appearanceFormBaselines.has(form)) {
                rememberAppearanceForm($form, $form.serialize());
            }
            showAppearanceSaveState($form);
        });
    };

    const setAppearanceSavePending = function ($form, pending) {
        appearanceSavePending = pending;
        showAppearanceSaveState($form);
        $(appearanceForms).each(function () { showAppearanceSaveState($(this)); });
    };

    const refreshGeneralPanel = function (form, panel, response) {
        const content = panel?.querySelector(".tab-data");
        const fragment = document.createElement("template");
        fragment.innerHTML = response;
        const replacement = fragment.content.getElementById(form.id)?.closest(".tab-data");
        if (!content || !replacement) {
            sysPassApp.msg.error(sysPassApp.config.LANG[1]);
            return;
        }

        const focused = document.activeElement;
        const restoreFocus = content.contains(focused);
        const scroller = panel.closest(".mdl-layout__content");
        const scrollTop = scroller?.scrollTop;
        const scrollLeft = scroller?.scrollLeft;
        const $content = $(content);
        $content.find("select").each(function () { this.selectize?.destroy(); });
        $content.empty();
        content.append(...replacement.childNodes);
        sysPassApp.triggers.views.common($content);
        scroller?.scrollTo(scrollLeft, scrollTop);
        if (restoreFocus) {
            const replacementControl = focused.id ? document.getElementById(focused.id) : null;
            (content.contains(replacementControl) ? replacementControl : panel).focus({preventScroll: true});
        }
    };

    const saveAppearance = function ($form) {
        if (appearanceSavePending) {
            return;
        }

        const form = $form[0];
        const field = $form.attr("data-appearance-save");
        const submitted = $form.serialize();
        const baseline = appearanceFormBaselines.get(form);
        const mode = new URLSearchParams(submitted).get(field);
        const modeChanged = mode !== null && (baseline === undefined || new URLSearchParams(baseline).get(field) !== mode);
        const appearanceOnly = baseline !== undefined
            && otherAppearanceFields(field, baseline) === otherAppearanceFields(field, submitted);
        const userPreferences = $form.data("action-route") === "userSettingsGeneral/save";
        const panel = form?.closest?.("[role='tabpanel']");
        const version = ++appearanceSaveVersion;
        const canRefresh = () => !appearanceOnly
            && version === appearanceSaveVersion
            && form?.isConnected !== false
            && !panel?.hidden
            && $form.serialize() === submitted;

        const data = field && !modeChanged
            ? submitted.split("&").filter(part => !part.startsWith(field + "=")).join("&")
            : submitted;

        setAppearanceSavePending($form, true);
        tabs.save($form, function (json) {
            if (json.data?.themeMode) {
                sysPassApp.theme.setAppearanceMode?.(json.data.themeMode);
            }
            if (form?.isConnected) {
                rememberAppearanceForm($form, submitted);
            }
            if (modeChanged) {
                const previousVersion = confirmedAppearanceVersion++;
                confirmedAppearance.set(field, {mode: mode, version: confirmedAppearanceVersion});
                reconcileAppearanceForms($(appearanceForms), previousVersion);
            }
        }, {
            canRefresh: canRefresh,
            refreshPanel: userPreferences ? undefined : response => refreshGeneralPanel(form, panel, response),
            data: appearanceOnly && modeChanged && userPreferences ? data + "&appearanceOnly=1" : data
        }).always(function () {
            setAppearanceSavePending($form, false);
        });
    };

    /**
     * Objeto con las acciones de usuario
     */
    const user = {
        showSettings: function ($obj) {
            log.info("user:showSettings");

            const route = {r: $obj.data("action-route")};
            if ($obj.attr("data-tab")) {
                route.tab = $obj.attr("data-tab");
            }
            getContent(route, "userSettings");
        },
        saveSettings: function ($obj) {
            log.info("user:saveSettings");
            saveAppearance($obj);
        },
        password: function ($obj) {
            log.info("user:password");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.type = "html";
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), $obj.data("item-id")],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            sysPassApp.requests.getActionCall(opts, function (response) {
                if (response.length === 0) {
                    main.logout(false, true);
                } else {
                    showFloatingBox(response);
                }
            });
        },
        requestPasswordReset: function ($form) {
            const form = $form[0];
            const submit = form.querySelector("button[type='submit']");
            if (form.hidden || submit.hasAttribute("aria-disabled")) {
                return;
            }

            const fields = [form.elements.login, form.elements.email];
            const feedback = document.getElementById("reset-feedback");
            let firstInvalid;

            for (const field of fields) {
                const error = document.getElementById(field.getAttribute("aria-describedby"));
                const invalid = !field.validity.valid || field.value.trim() === "";
                if (invalid) {
                    field.setAttribute("aria-invalid", "true");
                    firstInvalid ??= field;
                } else {
                    field.removeAttribute("aria-invalid");
                }
                error.hidden = !invalid;
                field.oninput = invalid ? function () {
                    if (field.validity.valid && field.value.trim() !== "") {
                        field.removeAttribute("aria-invalid");
                        error.hidden = true;
                        field.oninput = null;
                    }
                } : null;
            }

            if (firstInvalid) {
                feedback.textContent = "";
                firstInvalid.focus();
                return;
            }

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $form.data("action-route");
            opts.data = $form.serialize();
            opts.useLoading = false;

            submit.setAttribute("aria-disabled", "true");
            for (const field of fields) {
                field.readOnly = true;
            }
            feedback.textContent = form.dataset.pending;

            const finish = function (completed) {
                const activeElement = document.activeElement;
                const keepFocus = form.contains(activeElement) || activeElement === document.body;
                submit.removeAttribute("aria-disabled");
                for (const field of fields) {
                    field.readOnly = false;
                }
                if (completed) {
                    const heading = document.getElementById("reset-title");
                    const message = document.getElementById("reset-confirmation");
                    const initialActions = document.getElementById("box-actions");
                    const moveFocus = keepFocus || initialActions.contains(activeElement) || activeElement === feedback;
                    form.hidden = true;
                    initialActions.hidden = true;
                    message.hidden = false;
                    document.getElementById("reset-confirmation-actions").hidden = false;
                    heading.textContent = heading.dataset.confirmation;
                    heading.setAttribute("aria-describedby", "reset-confirmation");

                    if (moveFocus) {
                        feedback.textContent = "";
                        heading.setAttribute("tabindex", "-1");
                        heading.focus();
                    } else {
                        feedback.classList.add("sp-sr-only");
                        feedback.textContent = heading.textContent + " " + message.textContent;
                    }
                    return;
                }
                feedback.textContent = form.dataset.failure;
                if (keepFocus) {
                    feedback.focus();
                }
            };

            sysPassApp.requests.getActionCall(
                opts,
                function (response) {
                    // Display one outcome for all application results, including identity-dependent errors.
                    finish([0, 1, 2].includes(response?.status));
                },
                function () {
                    finish(false);
                }
            );
        },
        passreset: function ($obj) {
            log.info("user:passreset");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "/?r=" + $obj.data("action-route");
            opts.data = $obj.serialize();

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    setTimeout(function () {
                        sysPassApp.util.redirect("index.php");
                    }, 2000);
                }
            });
        },
        savePassword: function ($obj) {
            log.info("user:savepassword");

            if (typeof $obj.attr === "function" && $obj.attr("data-submitting") === "1") {
                return;
            }

            const formId = typeof $obj.attr === "function" ? $obj.attr("id") : null;
            const $submitBtn = formId ? $("button[form='" + formId + "']") : null;

            const setSubmittingState = function (submitting) {
                if (typeof $obj.attr === "function") {
                    if (submitting) {
                        $obj.attr("data-submitting", "1");
                    } else if (typeof $obj.removeAttr === "function") {
                        $obj.removeAttr("data-submitting");
                    } else {
                        $obj.attr("data-submitting", "0");
                    }
                }

                if ($submitBtn && typeof $submitBtn.attr === "function") {
                    if (typeof $submitBtn.prop === "function") {
                        $submitBtn.prop("disabled", submitting);
                    }
                    if (submitting) {
                        $submitBtn.attr("disabled", "disabled");
                        $submitBtn.attr("aria-busy", "true");
                        if (typeof $submitBtn.addClass === "function") {
                            $submitBtn.addClass("is-loading");
                        }
                    } else {
                        if (typeof $submitBtn.removeAttr === "function") {
                            $submitBtn.removeAttr("disabled");
                            $submitBtn.removeAttr("aria-busy");
                        }
                        if (typeof $submitBtn.removeClass === "function") {
                            $submitBtn.removeClass("is-loading");
                        }
                    }
                }
            };

            setSubmittingState(true);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("action-route");
            opts.method = "post";
            opts.data = $obj.serialize();
            opts.data += "&sk=" + sysPassApp.sk.get();

            const req = sysPassApp.requests.getActionCall(opts, function (json) {
                setSubmittingState(false);

                if (json && typeof json === "object") {
                    sysPassApp.msg.out(json);
                }

                if (json && (json.status === 0 || json.status === "OK")) {
                    closeFloatingBox();
                }
            });

            if (req && typeof req.fail === "function") {
                req.fail(function () {
                    setSubmittingState(false);
                });
            }
        }
    };

    const showFlowRunning = function ($running) {
        if ($running && ($running.length === undefined || $running.length > 0)) {
            if (typeof $running.removeAttr === "function") {
                $running.removeAttr("hidden");
            } else if (typeof $running.attr === "function") {
                $running.attr("hidden", false);
            }
            if (typeof $running.show === "function") {
                $running.show();
            }
        }
    };

    const hideFlowRunning = function ($running) {
        if ($running && ($running.length === undefined || $running.length > 0)) {
            if (typeof $running.attr === "function") {
                $running.attr("hidden", "hidden");
            }
            if (typeof $running.hide === "function") {
                $running.hide();
            }
        }
    };

    const setFlowSubmitting = function ($form, $btn, $running, submitting) {
        if ($form && typeof $form.attr === "function") {
            if (submitting) {
                $form.attr("data-submitting", "1");
            } else if (typeof $form.removeAttr === "function") {
                $form.removeAttr("data-submitting");
            } else {
                $form.attr("data-submitting", "0");
            }
        }

        if ($btn && typeof $btn.attr === "function") {
            if (typeof $btn.prop === "function") {
                $btn.prop("disabled", submitting);
            }
            if (submitting) {
                $btn.attr("disabled", "disabled");
                $btn.attr("aria-busy", "true");
                if (typeof $btn.addClass === "function") {
                    $btn.addClass("is-loading");
                }
            } else {
                if (typeof $btn.removeAttr === "function") {
                    $btn.removeAttr("disabled");
                    $btn.removeAttr("aria-busy");
                } else {
                    $btn.attr("disabled", false);
                    $btn.attr("aria-busy", "false");
                }
                if (typeof $btn.removeClass === "function") {
                    $btn.removeClass("is-loading");
                }
            }
        }

        if (submitting) {
            showFlowRunning($running);
        } else {
            hideFlowRunning($running);
        }
    };

    const setFlowFeedback = function ($feedback, type, title, details) {
        if (!$feedback || ($feedback.length !== undefined && $feedback.length === 0)) {
            return;
        }

        if (!type) {
            if (typeof $feedback.attr === "function") {
                $feedback.attr("hidden", "hidden");
            }
            if (typeof $feedback.hide === "function") {
                $feedback.hide();
            }
            return;
        }

        const isSuccess = type === "success";
        if (typeof $feedback.removeClass === "function") {
            $feedback.removeClass("sp-alert--error sp-alert--success sp-alert--info sp-alert--warning");
        }
        if (typeof $feedback.addClass === "function") {
            $feedback.addClass(isSuccess ? "sp-alert--success" : "sp-alert--error");
        }

        if (typeof $feedback.find === "function") {
            const $icon = $feedback.find(".sp-alert__icon");
            if ($icon && $icon !== $feedback && ($icon.length === undefined || $icon.length > 0) && typeof $icon.text === "function") {
                $icon.text(isSuccess ? "check_circle_outline" : "error_outline");
            }

            const $title = $feedback.find(".sp-alert__title");
            if ($title && $title !== $feedback && ($title.length === undefined || $title.length > 0) && typeof $title.text === "function") {
                $title.text(title || "");
            } else if (typeof $feedback.text === "function") {
                $feedback.text(title || "");
            }

            const $text = $feedback.find(".sp-alert__text");
            if ($text && $text !== $feedback && ($text.length === undefined || $text.length > 0)) {
                let detailText = "";
                if (Array.isArray(details)) {
                    detailText = details.filter(Boolean).join(" ");
                } else if (typeof details === "string") {
                    detailText = details;
                }
                if (detailText) {
                    if (typeof $text.text === "function") {
                        $text.text(detailText);
                    }
                    if (typeof $text.removeAttr === "function") {
                        $text.removeAttr("hidden");
                    }
                } else {
                    if (typeof $text.text === "function") {
                        $text.text("");
                    }
                    if (typeof $text.attr === "function") {
                        $text.attr("hidden", "hidden");
                    }
                }
            }
        }

        if (typeof $feedback.removeAttr === "function") {
            $feedback.removeAttr("hidden");
        } else if (typeof $feedback.attr === "function") {
            $feedback.attr("hidden", false);
        }
        if (typeof $feedback.show === "function") {
            $feedback.show();
        }
    };

    /**
     * Objeto con las acciones principales
     *
     * @type {{logout: main.logout, login: main.login, install: main.install, twofa: main.twofa}}
     */
    const main = {
        logout: function (forced = false, sessionEnded = forced) {
            if (forced === true) {
                sysPassApp.triggers?.clearTotpOnSessionEnd?.();
            } else if (sysPassApp.triggers?.allowTotpDeparture?.() === false) {
                return;
            }
            sysPassApp.util.redirect("index.php?r=login/logout" + (sessionEnded === true ? "&forced=1" : ""));
        },
        login: function ($obj) {
            log.info("main:login");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {r: $obj.data("route")});
            opts.data = $obj.serialize();

            sysPassApp.requests.getActionCall(opts, function (json) {
                const $extra = $(".extra-hidden");

                switch (json.status === 1 && json.data ? json.data.loginStatus : json.status) {
                    case 0:
                        sysPassApp.util.redirect(json.data.url);
                        break;
                    case 2:
                        sysPassApp.msg.out(json);

                        const hadOldPass = $("#soldpass").is(":visible");

                        $obj.find("input[type='text'],input[type='password']").val("");

                        if ($extra.length > 0) {
                            $extra.hide();
                        }

                        $("#mpass").prop("disabled", false).val("");
                        $("#smpass").show();
                        if (hadOldPass) {
                            $("#soldpass").show();
                        }
                        break;
                    case 5:
                        sysPassApp.msg.out(json);

                        $obj.find("input[type='text'],input[type='password']").val("");

                        if ($extra.length > 0) {
                            $extra.hide();
                        }

                        $("#oldpass").prop("disabled", false).val("");
                        $("#soldpass").show();
                        $("#mpass").prop("disabled", false).val("");
                        $("#smpass").show();
                        break;
                    default:
                        sysPassApp.msg.out(json);

                        $obj.find("input[type='text'],input[type='password']").val("");
                }
            });
        },
        install: function ($obj) {
            log.info("main:install");

            if (typeof $obj.attr === "function" && $obj.attr("data-submitting") === "1") {
                return;
            }

            const $submitBtn = $("#btnInstall");
            const $feedback = $("#install-feedback");
            const $running = $("#install-running-status");

            setFlowFeedback($feedback, null);
            setFlowSubmitting($obj, $submitBtn, $running, true);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("route");
            opts.data = $obj.serialize();

            let errorHandled = false;
            const handleError = function () {
                if (errorHandled) {
                    return;
                }
                errorHandled = true;
                setFlowSubmitting($obj, $submitBtn, $running, false);
                const fallbackMsg = (sysPassApp.config && sysPassApp.config.LANG && sysPassApp.config.LANG[1]) || "There was an error";
                setFlowFeedback($feedback, "error", fallbackMsg, null);
                sysPassApp.msg.error(fallbackMsg);
            };

            const req = sysPassApp.requests.getActionCall(opts, function (json) {
                if (json && typeof json === "object") {
                    sysPassApp.msg.out(json);
                }

                if (json && (json.status === 0 || json.status === "OK")) {
                    hideFlowRunning($running);
                    if ($submitBtn && typeof $submitBtn.removeAttr === "function") {
                        $submitBtn.removeAttr("aria-busy").removeClass("is-loading");
                    }
                    const okTitle = Array.isArray(json.description)
                        ? json.description.filter(Boolean).join(" ")
                        : (json.description || "");
                    setFlowFeedback($feedback, "success", okTitle, json.data || json.messages);

                    setTimeout(function () {
                        sysPassApp.util.redirect("index.php?r=login/index");
                    }, 1000);
                } else {
                    setFlowSubmitting($obj, $submitBtn, $running, false);
                    const errTitle = json && json.description
                        ? (Array.isArray(json.description) ? json.description.filter(Boolean).join(" ") : json.description)
                        : ((sysPassApp.config && sysPassApp.config.LANG && sysPassApp.config.LANG[1]) || "There was an error");
                    setFlowFeedback($feedback, "error", errTitle, json ? (json.data || json.messages) : null);
                }
            }, handleError);

            if (req && typeof req.fail === "function") {
                req.fail(handleError);
            }
        },
        upgrade: function ($obj) {
            log.info("main:upgrade");

            if (typeof $obj.attr === "function" && $obj.attr("data-submitting") === "1") {
                return;
            }

            if (typeof document !== "undefined" && typeof document.getElementById === "function" && document.getElementById("orrsDiag")) {
                return;
            }

            const $submitBtn = $("#btnChange");
            const $feedback = $("#upgrade-feedback");
            const $running = $("#upgrade-running-status");

            const focusErrorControl = function () {
                const $chk = $("#chkConfirm");
                const $key = typeof $obj.find === "function" ? $obj.find(":input[name=key]") : $("#key");
                let target = null;

                if ($chk && ($chk.length === undefined || $chk.length > 0) && $chk[0] && !$chk[0].checked) {
                    const $confirmBox = typeof $chk.closest === "function" ? $chk.closest(".sp-upgrade-confirm") : null;
                    if ($confirmBox && typeof $confirmBox.addClass === "function") {
                        $confirmBox.addClass("is-invalid");
                    }
                    target = $chk[0];
                } else if ($key && ($key.length === undefined || $key.length > 0)) {
                    if (typeof $key.parent === "function") {
                        const $wrap = $key.parent();
                        if ($wrap && typeof $wrap.addClass === "function") {
                            $wrap.addClass("is-invalid");
                        }
                    }
                    if (typeof $key.attr === "function") {
                        $key.attr("aria-invalid", "true");
                    }
                    target = $key[0] || $key;
                }

                if (target && typeof target.focus === "function") {
                    target.focus();
                    setTimeout(function () {
                        if (typeof document === "undefined" || !document.contains || document.contains(target)) {
                            target.focus();
                        }
                    }, 420);
                }
            };

            const clearKeyInput = function () {
                if (typeof $obj.find !== "function") {
                    return;
                }
                const $key = $obj.find(":input[name=key]");
                if ($key && typeof $key.val === "function") {
                    $key.val("");
                }
                if ($key && typeof $key.parent === "function") {
                    const $wrap = $key.parent();
                    if ($wrap && typeof $wrap.removeClass === "function") {
                        $wrap.removeClass("is-dirty");
                    }
                }
                if ($submitBtn && typeof $submitBtn.attr === "function") {
                    $submitBtn.attr("aria-disabled", "true");
                }
            };

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[59] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        sysPassApp.msg.error(sysPassApp.config.LANG[44]);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        if (typeof $obj.attr === "function" && $obj.attr("data-submitting") === "1") {
                            return;
                        }

                        setFlowFeedback($feedback, null);
                        setFlowSubmitting($obj, $submitBtn, $running, true);

                        const $taskInput = typeof $obj.find === "function" ? $obj.find("input[name='taskId']") : null;
                        const taskId = $taskInput && $taskInput !== $obj && typeof $taskInput.val === "function"
                            ? $taskInput.val()
                            : undefined;
                        const opts = sysPassApp.requests.getRequestOpts();

                        if (taskId) {
                            opts.useFullLoading = true;
                            task.run(taskId);
                        }

                        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {r: $obj.data('action-route')});
                        opts.method = "post";
                        opts.data = $obj.serialize();

                        let errorHandled = false;
                        const handleError = function () {
                            if (errorHandled) {
                                return;
                            }
                            errorHandled = true;
                            task.end();
                            setFlowSubmitting($obj, $submitBtn, $running, false);
                            clearKeyInput();
                            const fallbackMsg = (sysPassApp.config && sysPassApp.config.LANG && sysPassApp.config.LANG[1]) || "There was an error";
                            setFlowFeedback($feedback, "error", fallbackMsg, null);
                            focusErrorControl();
                        };

                        const req = sysPassApp.requests.getActionCall(opts, function (json) {
                            if (!json || (json.status !== 0 && json.status !== "OK")) {
                                task.end();
                                setFlowSubmitting($obj, $submitBtn, $running, false);
                                clearKeyInput();
                                const errTitle = json && json.description
                                    ? (Array.isArray(json.description) ? json.description.filter(Boolean).join(" ") : json.description)
                                    : ((sysPassApp.config && sysPassApp.config.LANG && sysPassApp.config.LANG[1]) || "There was an error");
                                setFlowFeedback($feedback, "error", errTitle, json ? (json.data || json.messages) : null);
                                focusErrorControl();
                            } else {
                                task.end();
                                hideFlowRunning($running);
                                if ($submitBtn && typeof $submitBtn.removeAttr === "function") {
                                    $submitBtn.removeAttr("aria-busy").removeClass("is-loading");
                                }
                                const okTitle = Array.isArray(json.description)
                                    ? json.description.filter(Boolean).join(" ")
                                    : (json.description || "");
                                setFlowFeedback($feedback, "success", okTitle, json.data || json.messages);

                                setTimeout(function () {
                                    sysPassApp.util.redirect("index.php");
                                }, 5000);
                            }
                        }, handleError);

                        if (req && typeof req.fail === "function") {
                            req.fail(handleError);
                        }
                    }
                }
            });
        },
        getUpdates: function () {
            log.info("main:getUpdates");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
                r: "status/checkRelease",
                isAjax: 1
            });
            opts.timeout = 10000;
            opts.useLoading = false;

            const $updates = $("#updates");

            const renderStatus = function (message) {
                const icon = document.createElement("div");
                icon.id = "updates-info";
                icon.className = "icon material-icons sp-color-text--warning";
                icon.textContent = "warning";

                const tooltip = document.createElement("span");
                tooltip.setAttribute("for", "updates-info");
                tooltip.className = "mdl-tooltip mdl-tooltip--top mdl-tooltip--large";
                tooltip.textContent = message;

                $updates.empty().append(icon, tooltip);
            };

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json.status === 0 || json.status === "OK") {
                    if (json.data && json.data.version) {
                        const link = document.createElement("a");
                        link.id = "link-updates";
                        link.setAttribute("href", json.data.url);
                        link.setAttribute("target", "_blank");
                        link.setAttribute("rel", "noopener noreferrer");
                        link.textContent = json.data.title;

                        const icon = document.createElement("div");
                        icon.id = "help-hasupdates";
                        icon.className = "icon material-icons sp-color-text--accent";
                        icon.textContent = "cloud_download";
                        link.appendChild(icon);

                        const tooltip = document.createElement("span");
                        tooltip.setAttribute("for", "link-updates");
                        tooltip.className = "mdl-tooltip mdl-tooltip--top mdl-tooltip--large";
                        tooltip.textContent = json.data.description;

                        $updates.empty().append(link, tooltip);
                    } else {
                        renderStatus(sysPassApp.config.LANG[68]);
                    }
                } else {
                    renderStatus(sysPassApp.config.LANG[69]);
                }

                sysPassApp.theme.update();
            }, function () {
                renderStatus(sysPassApp.config.LANG[69]);
                sysPassApp.theme.update();
            });
        },
        getNotices: function () {
            log.info("main:getNotices");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: "status/checkNotices",
                    isAjax: 1
                });
            opts.timeout = 10000;
            opts.useLoading = false;
            opts.data = {isAjax: 1};

            const $notices = $("#notices");

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json.status === 0) {
                    if (json.data.length > 0) {
                        $notices.html(
                            `<a href="https://github.com/nuxsmin/sysPass/labels/Notices" target="_blank">
                            <div id="notices-info" 
                            class="material-icons mdl-badge mdl-badge--overlap sp-color-text--warning" 
                            data-badge="${json.data.length}">feedback</div>
                            </a>
                            <span for="notices-info" class="mdl-tooltip mdl-tooltip--top mdl-tooltip--large">
                            <div class="notices-title">${sysPassApp.config.LANG[70]}</div>${json.data.map(x => x.title).join('<br>')}
                            </span>`);
                    }
                }

                sysPassApp.theme.update();
            });
        }
    };

    /**
     * Objeto con las acciones de configuración
     *
     * @type {{save: config.save, backup: config.backup, export: config.export, import: config.import}}
     */
    const configManager = {
        save: function ($obj) {
            log.info("config:save");
            if ($obj.data("action-route") === "configEncryption/saveTemp") {
                tabs.save($obj, function (json) {
                    if (!json.data || typeof json.data.temporaryPassword !== "string") return;
                    const content = $("<div>");
                    content.append($("<p>").text($obj.data("key-hint")));
                    content.append($("<p id='temporary-key-once'>").text(json.data.temporaryPassword));
                    mdlDialog().show({
                        title: $obj.data("key-title"),
                        text: content.html(),
                        positive: {title: sysPassApp.config.LANG[43]}
                    });
                });
            } else if ($obj.data("action-route") === "configGeneral/save") {
                saveAppearance($obj);
            } else {
                tabs.save($obj);
            }
        },
        backup: function ($obj) {
            log.info("config:backup");

            tabs.state.update($obj);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("action-route");
            opts.useFullLoading = true;
            opts.data = $obj.serialize() + "&sk=" + sysPassApp.sk.get();

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    getContent({
                        r: tabs.state.tab.route,
                        tabIndex: tabs.state.tab.index
                    });
                }
            });
        },
        export: function ($obj) {
            log.info("config:export");

            tabs.save($obj, undefined, {
                refreshView: "config",
                onResponse: function (json) {
                    if ((json.status === 1 || json.status === "ERROR")
                        && json.data?.code === "EXPORT_PASSWORD_MISMATCH") {
                        $obj.find("[name='exportPwd']").triggerHandler("password:clearDraft");
                    }
                }
            });
        },
        import: function ($obj) {
            log.info("config:import");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("action-route");
            opts.data = $obj.serialize() + "&sk=" + sysPassApp.sk.get();

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json && typeof json === "object") {
                    sysPassApp.msg.out(json);
                }
            });
        },
        mailCheck: function ($obj) {
            log.info("config:mailCheck");

            const $form = $($obj.data("src"));
            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + '?r=' + $obj.data("action-route");
            opts.data = $form.serialize() + "&sk=" + sysPassApp.sk.get();

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json && typeof json === "object") {
                    sysPassApp.msg.out(json);
                }
            });
        }
    };

    const downloadStatusTimers = new WeakMap();

    /**
     * Objeto con las acciones de los archivos
     */
    const file = {
        view: function ($obj) {
            log.info("file:view");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), $obj.data("item-id")],
                    sk: sysPassApp.sk.get()
                });

            sysPassApp.requests.getActionCall(opts, function (response) {
                if (!response || typeof response !== "object") {
                    return;
                }

                if (response.status !== 0) {
                    return sysPassApp.msg.out(response);
                }

                if (!response.data || typeof response.data.html !== "string") {
                    return sysPassApp.msg.error(sysPassApp.config.LANG[1]);
                }

                showImageBox($obj, response.data.html);
            });
        },
        download: async function ($obj) {
            log.info("file:download");

            if ($obj.attr("aria-busy") === "true") {
                return;
            }

            const url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), $obj.data("item-id")]
                });

            $obj.attr("aria-busy", "true").attr("aria-disabled", "true");
            const $status = $obj.next("[data-file-download-status]");
            const status = $status[0];
            clearTimeout(downloadStatusTimers.get(status));
            downloadStatusTimers.delete(status);
            $status.text(sysPassApp.config.LANG[79]);
            let started;

            try {
                started = await sysPassApp.requests.downloadAttachment(url);
            } finally {
                $obj.removeAttr("aria-busy").removeAttr("aria-disabled");
                $status.text(started ? sysPassApp.config.LANG[80] : "");
                if (started && status) {
                    downloadStatusTimers.set(status, setTimeout(() => {
                        $status.text("");
                        downloadStatusTimers.delete(status);
                    }, 5000));
                }
            }
        },
        delete: function ($obj) {
            log.info("file:delete");

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[15] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {title: sysPassApp.config.LANG[44]},
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        const opts = sysPassApp.requests.getRequestOpts();
                        opts.method = "get";
                        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                            {
                                r: [$obj.data("action-route"), $obj.data("item-id")],
                                sk: sysPassApp.sk.get(),
                            });

                        sysPassApp.requests.getActionCall(opts, function (json) {
                            sysPassApp.msg.out(json);

                            if (json.status === 0) {
                                account.listFiles($("#list-account-files"));
                            }
                        });
                    }
                }
            });
        }
    };

    /**
     * Objeto para las acciones de los enlaces
     */
    const link = {
        save: function ($obj) {
            log.info("link:save");

            const request = function (notify) {
                const accountId = $obj.data("account-id");

                const opts = sysPassApp.requests.getRequestOpts();
                opts.method = "get";

                if (accountId) {
                    opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                        {
                            r: [$obj.data("action-route"), accountId, notify],
                            sk: sysPassApp.sk.get(),
                            isAjax: 1
                        });
                } else {
                    opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                        {
                            r: $obj.data("action-route"),
                            sk: sysPassApp.sk.get(),
                            isAjax: 1
                        });

                    opts.data = $obj.serialize();
                }

                sysPassApp.requests.getActionCall(opts, function (json) {
                    sysPassApp.msg.out(json);

                    if (json.status === 0) {
                        getContent({r: [$obj.data("action-next"), accountId]});
                    }
                });
            };

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[48] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        request(0);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        e.preventDefault();

                        request(1);
                    }
                }
            });
        },
        delete: function ($obj) {
            log.info("link:delete");

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[12] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        sysPassApp.msg.error(sysPassApp.config.LANG[44]);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        e.preventDefault();

                        const opts = sysPassApp.requests.getRequestOpts();
                        opts.method = "get";
                        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                            {
                                r: [$obj.data("action-route"), $obj.data("item-id")],
                                sk: sysPassApp.sk.get(),
                                isAjax: 1
                            });

                        sysPassApp.requests.getActionCall(opts, function (json) {
                            sysPassApp.msg.out(json);

                            if (json.status === 0) {
                                getContent({r: [$obj.data("action-next"), $obj.data("account-id")]});
                            }
                        });
                    }
                }
            });
        },
        refresh: function ($obj) {
            log.info("link:refresh");

            tabs.state.update($obj);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), $obj.data("item-id")],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    const actionNext = $obj.data("action-next");

                    if (actionNext) {
                        getContent({r: [actionNext, $obj.data("account-id")]});
                    } else {
                        getContent({
                            r: tabs.state.tab.route,
                            tabIndex: tabs.state.tab.index
                        });
                    }
                }
            });
        }
    };

    const activeTabPanel = "[data-tab-set] > [data-tab-route].is-active";

    /**
     * sysPassApp tabs actions
     * @type {{state: {tab: {index: number, refresh: boolean, route: string}, itemId: number, update: update}, save: save, refresh: refresh}}
     */
    const tabs = {
        state: {
            tab: {
                index: 0,
                refresh: true,
                route: ""
            },
            itemId: 0,
            update: function ($obj) {
                const $currentTab = $("#content").find(activeTabPanel);

                if ($currentTab.length > 0) {
                    tabs.state.tab.refresh = !$obj.data("item-dst");
                    tabs.state.tab.index = $currentTab.data("tab-index");
                    tabs.state.tab.route = $currentTab.data("tab-route");
                    tabs.state.itemId = $obj.data("item-id");
                }
            }
        },
        save: function ($obj, onSuccess, {
            canRefresh, refreshPanel, refreshView, data, onError, timeout, acceptResponse, onResponse
        } = {}) {
            log.info("tabs:save");

            tabs.state.update($obj);
            const tab = {...tabs.state.tab};

            const route = $obj.data("action-route");
            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + route;
            opts.method = $obj.data("action-method") || "post";
            if (onError) {
                opts.useStructuredErrors = true;
                opts.preserveFocus = true;
                opts.timeout = timeout;
            }
            opts.data = data ?? $obj.serialize();
            if (route !== "track/clear") {
                opts.data += "&sk=" + sysPassApp.sk.get();
            }

            // Sets which "select" elements should be updated
            $("select.select-box-tags[data-hash][data-updated=true]").each(function (index, value) {
                opts.data += "&" + value.getAttribute("id") + "_update=1";
            });

            return sysPassApp.requests.getActionCall(opts, function (json) {
                if (acceptResponse && !acceptResponse(json)) {
                    onError();
                    return;
                }

                onResponse?.(json);

                if ($obj.data("action-route") === "configEncryption/saveTemp" && json.data && json.data.temporaryPassword) {
                    sysPassApp.msg.out({status: json.status, description: json.description});
                } else {
                    sysPassApp.msg.out(json);
                }

                const committedUserEdit = typeof route === "string" && route.startsWith("user/saveEdit/")
                    && (json.status === 2 || json.status === "WARNING")
                    && json.data?.committed === true;
                if (json.status === 0 || json.status === "OK" || committedUserEdit) {
                    if (typeof onSuccess === "function") {
                        onSuccess(json);
                    }

                    if (typeof json.data?.url === "string" && json.data.url) {
                        log.info("redirect");

                        sysPassApp.util.redirect(json.data.url);
                    } else if (canRefresh?.() === false) {
                        return;
                    } else if ($obj.data("reload") !== undefined) {
                        log.info('reload');

                        setTimeout(function () {
                            if (canRefresh?.() !== false) {
                                sysPassApp.util.redirect("index.php");
                            }
                        }, 2000);
                    } else if (tab.refresh === true) {
                        log.info("refresh");

                        getContent({
                            r: tab.route,
                            tabIndex: tab.index
                        }, refreshView, {canApply: canRefresh, refreshPanel});
                    }
                }
            }, onError);
        },
        refresh: function ($obj) {
            this.state.update($obj);

            getContent({
                r: this.state.tab.route,
                tabIndex: this.state.tab.index
            });
        }
    };

    const initNewUserNameValidation = function (popup) {
        const name = popup.querySelector("[data-name-error]");
        if (!name) {
            return;
        }

        const error = name.form.querySelector("#" + name.dataset.nameError);
        const userTab = popup.querySelector('a[href="#user-panel"]');

        name.addEventListener("invalid", function () {
            if (!name.validity.valueMissing) {
                return;
            }

            if (!userTab.classList.contains("is-active")) {
                userTab.click();
            }
            error.hidden = false;
            name.setAttribute("aria-invalid", "true");
            name.setAttribute("aria-describedby", error.id);
        });

        name.addEventListener("input", function () {
            if (!error.hidden && name.validity.valid) {
                error.hidden = true;
                name.removeAttribute("aria-invalid");
                name.removeAttribute("aria-describedby");
            }
        });
    };

    function gridDeleteOptions($obj, items) {
        const opts = sysPassApp.requests.getRequestOpts();
        opts.method = "get";
        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
            r: [$obj.data("action-route"), items.length ? null : $obj.data("item-id")],
            sk: sysPassApp.sk.get(),
            isAjax: 1
        });
        opts.data = {items};
        return opts;
    }

    const pendingFieldDeletes = new WeakSet();

    function confirmFieldDelete($obj) {
        const items = grid.getSelection($obj);
        const $search = $("#frmSearchCustomField");
        const form = $search[0];
        if (items === false || !form?.isConnected || pendingFieldDeletes.has(form)) {
            return;
        }

        const opener = items.length ? $("#menu-tblCustomFields-menu-lower-right")[0] : $obj[0];
        const label = $obj.attr("aria-label") || $obj.attr("title");
        opener.focus({preventScroll: true});
        mdlDialog().show({
            confirmation: true,
            title: label,
            text: sysPassApp.config.LANG[12],
            negative: {title: sysPassApp.config.LANG[44]},
            positive: {
                title: label,
                onClick: function () {
                    if (!form.isConnected || pendingFieldDeletes.has(form)) {
                        return;
                    }
                    pendingFieldDeletes.add(form);
                    const $table = $($search.data("target"));
                    const status = $("#custom-field-delete-status")[0];
                    $table.attr("aria-busy", "true");
                    status.textContent = label + "…";
                    const opts = gridDeleteOptions($obj, items);
                    opts.timeout = 30000;
                    const release = () => {
                        pendingFieldDeletes.delete(form);
                        $table.removeAttr("aria-busy");
                        status.textContent = "";
                    };
                    let refresh;
                    sysPassApp.requests.getActionCall(opts, function (json) {
                        sysPassApp.msg.out(json);
                        if (json?.status === 0 && form.isConnected) {
                            refresh = grid.refreshSearch(form);
                        }
                    }).always(() => refresh ? refresh.always(release) : release());
                }
            }
        });
    }

    /**
     * Objeto con acciones sobre elementos de la aplicación
     */
    const metadataSearchForms = new Map([
        ["frmCategories", "frmSearchCategory"],
        ["frmClients", "frmSearchClient"],
        ["frmTags", "frmSearchTag"]
    ]);

    const appMgmt = {
        show: function ($obj) {
            log.info("appMgmt:show");

            tabs.state.update($obj);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            const actionRoute = $obj.data("action-route");
            const isProfileDialog = actionRoute?.startsWith("userProfile/");
            const isGroupEditor = actionRoute === "userGroup/create" || actionRoute === "userGroup/edit";
            const isAuthorizationEditor = actionRoute === "authToken/create" || actionRoute === "authToken/edit";
            const isNotificationView = actionRoute === "notification/view";
            const isMetadataEditor = /^(category|client|tag)\/(create|edit)$/.test(actionRoute);
            if (isProfileDialog || isMetadataEditor) {
                opts.preserveFocus = true;
            }

            const items = grid.getSelection($obj);

            if (items === false) {
                return;
            }

            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [actionRoute, (items.length === 0 ? $obj.data("item-id") : null)],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });
            opts.data = {items: items};

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json.status !== 0) {
                    sysPassApp.msg.out(json);
                } else {
                    const $itemDst = $obj.data("item-dst");

                    showFloatingBox(json.data.html, {
                        trigger: isProfileDialog || isGroupEditor || isAuthorizationEditor || isMetadataEditor
                            || actionRoute === "publicLink/create" || actionRoute?.startsWith("customField/")
                            ? $obj[0] : undefined,
                        focus: isNotificationView ? "#box-popup-title" :
                            (isMetadataEditor ? ".sp-dialog-footer .btn-popup-close" :
                                (isProfileDialog ? ".btn-popup-close" : undefined)),
                        enableEscapeKey: !isMetadataEditor && !actionRoute?.startsWith("authToken/"),
                        canDismiss: isMetadataEditor
                            ? popup => !popup?.querySelector('form[aria-busy="true"]') : undefined,
                        open: function ($popup) {
                            if (actionRoute === "user/create") {
                                initNewUserNameValidation($popup[0]);
                            }
                            if ($popup.hasClass("sp-item-preset-dialog")) {
                                if ($popup.hasClass("sp-password-preset")) {
                                    // The dropdown clears and hides on input blur, so its header cannot retain Tab focus.
                                    $popup.find(".selectize-dropdown-header-close").attr("tabindex", "-1");
                                }
                                const priority = $popup[0].querySelector("#priority");
                                const generalTab = $popup[0].querySelector("#item-preset-general-tab");
                                priority.addEventListener("invalid", () => {
                                    // Reveal the field before native validation focuses it.
                                    if (generalTab.getAttribute("aria-selected") === "false") {
                                        generalTab.click();
                                    }
                                });
                                if ($popup.hasClass("sp-timeout-preset")) {
                                    const form = $popup[0].querySelector("#frmItemPreset");
                                    const valuesTab = form.querySelector("#item-preset-values-tab");
                                    form.addEventListener("invalid", event => {
                                        if (event.target === form.querySelector(":invalid")
                                            && event.target.closest("#presets-panel")
                                            && valuesTab.getAttribute("aria-selected") === "false") {
                                            valuesTab.click();
                                        }
                                    }, true);
                                }
                                const menuButtonId = $obj.closest("[role='menu']").attr("for");
                                if (menuButtonId) {
                                    lastPopupTrigger = document.getElementById(menuButtonId);
                                } else {
                                    const opener = $obj[0];
                                    lastPopupTrigger = opener.isConnected ? opener : findItemPresetControl(
                                        document.getElementById("data-table-tblItemPreset"), opener
                                    );
                                }
                                opts.preserveFocus = true;
                            }
                            if ($itemDst) {
                                tabs.state.tab.refresh = false;
                            }
                        },
                        close: function () {
                            if ($itemDst) {
                                sysPassApp.actions.items.update($obj);
                            }
                        }
                    });
                }
            });
        },
        delete: function ($obj) {
            log.info("appMgmt:delete");

            tabs.state.update($obj);

            const actionRoute = $obj.data("action-route");
            if (actionRoute === "customField/delete") {
                confirmFieldDelete($obj);
                return;
            }
            const historySearchForm = actionRoute === "accountHistoryManager/delete"
                ? $obj.closest("[data-tab-set]").find("#frmSearchAccountHistory")[0]
                : undefined;

            grid.delete($obj, function (items) {
                const opts = gridDeleteOptions($obj, items);
                sysPassApp.requests.getActionCall(opts, function (json) {
                    sysPassApp.msg.out(json);

                    if (json && Number(json.status) === 10) {
                        return;
                    }

                    if (historySearchForm) {
                        grid.refreshSearch(historySearchForm);
                        return;
                    }

                    getContent({
                        r: tabs.state.tab.route,
                        tabIndex: tabs.state.tab.index
                    });
                });
            });
        },
        showGeneratedTokenDialog: function (token) {
            const container = document.createElement("div");
            container.setAttribute("id", "box-popup");
            container.setAttribute("class", "box-password-view");

            const notice = document.createElement("p");
            notice.setAttribute("class", "dialog-token-notice");
            notice.textContent = sysPassApp.config.LANG[74] || "Copy and store this token now. It will not be shown again.";
            container.appendChild(notice);

            const row = document.createElement("div");
            row.setAttribute("class", "dialog-token-row");

            const tokenBox = document.createElement("div");
            tokenBox.setAttribute("class", "dialog-text dialog-token-text");
            tokenBox.textContent = token;
            row.appendChild(tokenBox);

            const copyButton = document.createElement("button");
            copyButton.setAttribute("type", "button");
            copyButton.setAttribute("class", "dialog-clip-button mdl-button mdl-js-button mdl-js-ripple-effect");
            copyButton.setAttribute("data-clipboard-target", ".dialog-token-text");
            copyButton.setAttribute("title", sysPassApp.config.LANG[75] || "Copy Token");
            copyButton.textContent = sysPassApp.config.LANG[75] || "Copy Token";

            const clipIcon = document.createElement("i");
            clipIcon.setAttribute("class", "material-icons");
            clipIcon.textContent = "content_copy";
            copyButton.appendChild(clipIcon);

            row.appendChild(copyButton);
            container.appendChild(row);

            mdlDialog().show({
                title: sysPassApp.config.LANG[73] || "API Token",
                text: container,
                cancelable: false,
                positive: {
                    title: sysPassApp.config.LANG[43] || "Accept"
                }
            });
        },
        save: function ($obj) {
            log.info("appMgmt:save");

            const showResult = function (json) {
                closeFloatingBox();

                if (json
                    && json.data
                    && typeof json.data.token === "string"
                    && json.data.token.length > 0
                    && typeof mdlDialog === "function"
                ) {
                    appMgmt.showGeneratedTokenDialog(json.data.token);
                }
            };

            const formId = $obj.attr("id");
            const isProfileSave = formId === "frmProfile";
            const metadataSearchId = $obj.data("action-route") ? metadataSearchForms.get(formId) : undefined;
            if (formId === "frmGroups" || isProfileSave || metadataSearchId) {
                if ($obj.attr("aria-busy") === "true") {
                    return;
                }

                const form = $obj[0];
                const dialog = $obj.closest("#box-popup")[0];
                const save = dialog.querySelector(`button[type="submit"][form="${formId}"]`);
                const editor = metadataSearchId ? "metadata" : (isProfileSave ? "profile" : "group");
                const status = dialog.querySelector(`[data-${editor}-save-status]`);
                const error = editor === "group" ? null : dialog.querySelector(`[data-${editor}-save-error]`);
                const $content = $("#content");
                const panel = $content.find(activeTabPanel)[0];
                const searchId = metadataSearchId ?? (isProfileSave ? "frmSearchProfile" : "frmSearchGroup");
                const search = panel?.querySelector(`#${searchId}`);
                const dismissButtons = metadataSearchId ? dialog.querySelectorAll("button.btn-popup-close") : [];
                const restoreFocus = document.activeElement === save || document.activeElement === document.body;
                $obj.attr("aria-busy", "true");
                save.disabled = true;
                dismissButtons.forEach(button => { button.disabled = true; });
                status.textContent = status.dataset.pendingMessage;
                const options = {canRefresh: () => false};

                if (error) {
                    error.hidden = true;
                    error.textContent = "";
                    const errorMessage = response => typeof response?.description === "string" && response.description.trim()
                        ? response.description : sysPassApp.config.LANG[1];
                    const showError = message => {
                        if (error.isConnected) {
                            error.textContent = message;
                            error.hidden = false;
                            error.focus();
                        }
                    };
                    options.timeout = 30000;
                    options.acceptResponse = response => [0, 1, "OK", "ERROR"].includes(response?.status)
                        && (response.description === undefined || typeof response.description === "string")
                        && (response.messages === undefined || (Array.isArray(response.messages)
                            && response.messages.every(message => typeof message === "string")))
                        && (![1, "ERROR"].includes(response.status) || Boolean(response.description?.trim())
                            || response.messages?.some(message => message.trim()));
                    options.onResponse = response => {
                        if (response?.status === 1 || response?.status === "ERROR") {
                            showError(errorMessage(response));
                        }
                    };
                    options.onError = response => {
                        const message = errorMessage(response);
                        sysPassApp.msg.error(message, {escapeHtml: true});
                        showError(message);
                    };
                }

                tabs.save($obj, () => {
                    if (form.isConnected) {
                        closeFloatingBox();
                        const popup = $("#box-popup")[0];
                        if ((!popup || popup === dialog) && $content.find(activeTabPanel)[0] === panel) {
                            grid.refreshSearch(search);
                        }
                    }
                }, options).always(() => {
                    $obj.removeAttr("aria-busy");
                    save.disabled = false;
                    dismissButtons.forEach(button => { button.disabled = false; });
                    status.textContent = "";
                    if (form.isConnected && restoreFocus && document.activeElement === document.body) {
                        save.focus();
                    }
                });
                return;
            }

            if ($obj.attr("id") === "frmCustomFields") {
                if ($obj.attr("aria-busy") === "true") {
                    return;
                }

                const form = $obj[0];
                const save = form.querySelector('button[type="submit"]');
                const restoreFocus = document.activeElement === save;
                const $panel = $("#content").find(activeTabPanel);
                const $search = $panel.find("#frmSearchCustomField");
                const unconfirmedMessage = $obj.attr("data-unconfirmed-message");
                $obj.attr("aria-busy", "true");
                save.disabled = true;

                tabs.save($obj, () => {
                    if (form.isConnected) {
                        closeFloatingBox();
                    }
                    if ($search.length && $panel[0].isConnected) {
                        grid.search($search);
                    }
                }, {
                    canRefresh: () => false,
                    timeout: 30000,
                    acceptResponse: response => [0, 1, "OK", "ERROR"].includes(response?.status)
                        && (response.description === undefined || typeof response.description === "string")
                        && (response.messages === undefined || (Array.isArray(response.messages)
                            && response.messages.every(message => typeof message === "string")))
                        && (![1, "ERROR"].includes(response.status) || Boolean(response.description?.trim())
                            || response.messages?.some(message => message.trim())),
                    onError: response => {
                        const message = response?.status === 1 && typeof response.description === "string"
                            && response.description || unconfirmedMessage;
                        sysPassApp.msg.error(message, {escapeHtml: true});
                    }
                }).always(() => {
                    $obj.removeAttr("aria-busy");
                    save.disabled = false;
                    if (form.isConnected && restoreFocus && document.activeElement === document.body) {
                        save.focus();
                    }
                });
                return;
            }

            const presetDialog = $obj.attr("id") === "frmItemPreset"
                ? $obj.closest(".sp-item-preset-dialog")[0]
                : null;
            if (presetDialog) {
                if ($obj.attr("aria-busy") === "true") {
                    return;
                }

                const form = $obj[0];
                const save = presetDialog.querySelector('button[form="frmItemPreset"]');
                const isPasswordPreset = presetDialog.classList.contains("sp-password-preset");
                // MDL blurs the button on mouseup before the form's submit handler.
                const restoreSaveFocus = document.activeElement === save
                    || ((isPasswordPreset || presetDialog.classList.contains("sp-private-preset")
                        || presetDialog.classList.contains("sp-timeout-preset"))
                        && document.activeElement === document.body);
                const $search = $("#frmSearchItemPreset");
                const refreshPresetGrid = () => {
                    if ($search[0]?.isConnected) {
                        const criteria = itemPresetGridReads.get($search[0])?.data
                            ?? new URLSearchParams(Array.from(
                                $search[0].querySelectorAll("input[name]"),
                                input => [input.name, input.defaultValue]
                            )).toString();
                        grid.search($search, criteria);
                    }
                };
                const options = {canRefresh: () => false};
                if (isPasswordPreset) {
                    options.timeout = 30000;
                    options.acceptResponse = response => [0, 1, "OK", "ERROR"].includes(response?.status)
                        && (response.description === undefined || typeof response.description === "string")
                        && (response.messages === undefined || (Array.isArray(response.messages)
                            && response.messages.every(message => typeof message === "string")))
                        && (![1, "ERROR"].includes(response.status) || Boolean(response.description?.trim())
                            || response.messages?.some(message => message.trim()));
                    options.onError = response => {
                        const message = (response?.status === 1 || response?.status === "ERROR")
                            && typeof response.description === "string" && response.description.trim();
                        sysPassApp.msg.error(message || $obj.attr("data-unconfirmed-message"), {escapeHtml: true});
                        if (!message) {
                            refreshPresetGrid();
                        }
                    };
                }

                $obj.attr("aria-busy", "true");
                save.disabled = true;

                tabs.save($obj, () => {
                    if (form.isConnected) {
                        closeFloatingBox();
                    }
                    refreshPresetGrid();
                }, options).always(() => {
                    $obj.removeAttr("aria-busy");
                    save.disabled = false;
                    if (form.isConnected && restoreSaveFocus && document.activeElement === document.body) {
                        save.focus();
                    }
                });
                return;
            }

            if ($obj.attr("id") !== "frmTokens") {
                tabs.save($obj, showResult);
                return;
            }

            if ($obj.attr("aria-busy") === "true") {
                return;
            }

            const $password = $obj.find('input[name="pass"]');
            let data;
            try {
                sysPassApp.encryptFormValue($password);
                data = $obj.serialize();
            } catch {
                sysPassApp.msg.error(sysPassApp.config.LANG[1]);
                return;
            } finally {
                $password.val("").removeAttr("data-length data-pass");
                const textfield = $password[0]?.closest(".mdl-textfield")?.MaterialTextfield;
                textfield?.checkDirty();
                textfield?.checkValidity();
            }

            const $dialog = $obj.closest?.(".sp-auth-token-dialog");
            const $buttons = $dialog?.find('.btn-popup-close, button[type="submit"][form="frmTokens"]');
            const save = $dialog?.[0]?.querySelector('button[type="submit"][form="frmTokens"]');
            const status = $dialog?.[0]?.querySelector("[data-authorization-save-status]");
            const error = $dialog?.[0]?.querySelector("[data-authorization-save-error]");
            const errorMessage = response => typeof response?.description === "string" && response.description.trim()
                ? response.description : $obj.attr("data-unconfirmed-message");
            const showSaveError = message => {
                if (error?.isConnected) {
                    error.textContent = message;
                    error.hidden = false;
                    error.focus();
                }
            };
            const restoreFocus = save && (document.activeElement === save || document.activeElement === document.body);
            const $content = $("#content");
            const panel = $content.find(activeTabPanel)[0];
            const search = panel?.querySelector("#frmSearchToken");
            $buttons?.prop("disabled", true);
            if (status) {
                status.textContent = status.dataset.pendingMessage;
            }
            if (error) {
                error.hidden = true;
                error.textContent = "";
            }
            $obj.attr("aria-busy", "true");
            tabs.save($obj, json => {
                if ($obj[0]?.isConnected !== false) {
                    showResult(json);
                    if ($content.find(activeTabPanel)[0] === panel) {
                        grid.refreshSearch(search);
                    }
                }
            }, {
                data,
                timeout: 30000,
                canRefresh: () => false,
                onResponse: response => {
                    if (response?.status === 1 || response?.status === "ERROR") {
                        showSaveError(errorMessage(response));
                    }
                },
                onError: response => {
                    const message = errorMessage(response);
                    sysPassApp.msg.error(message || sysPassApp.config.LANG[1], {escapeHtml: true});
                    showSaveError(message);
                }
            }).always(() => {
                $obj.removeAttr("aria-busy");
                $buttons?.prop("disabled", false);
                if (status) {
                    status.textContent = "";
                }
                if (save?.isConnected && restoreFocus && document.activeElement === document.body) {
                    save.focus();
                }
            });
        },
        search: function ($obj) {
            log.info("appMgmt:search");

            grid.search($obj);
        },
        refreshUserSearch: function (form) {
            grid.search($(form), userGridReads.get(form)?.data);
        },
        nav: function ($obj) {
            log.info("appMgmt:nav");

            grid.nav($obj);
        }
    };

    function confirmAuditClear($obj, message) {
        const label = $obj.attr("aria-label");
        // MDL blurs on mouseup. Give the native dialog an opener to restore on close.
        $obj[0].focus({preventScroll: true});
        mdlDialog().show({
            confirmation: true,
            title: label,
            text: message,
            negative: {title: sysPassApp.config.LANG[44]},
            positive: {title: label, onClick: () => tabs.save($obj)}
        });
    }

    /**
     * Objeto con acciones sobre el registro de eventos
     *
     * @type {{nav: eventlog.nav, clear: eventlog.clear}}
     */
    const eventlog = {
        clear: function ($obj) {
            confirmAuditClear($obj, sysPassApp.config.LANG[20]);
        },
        refresh: function ($obj) {
            $('#' + $obj.data("action-form")).submit();
        }
    };

    /**
     * Objeto para las acciones de los plugins
     */
    const plugin = {
        toggle: function ($obj) {
            log.info("plugin:enable");

            tabs.state.update($obj);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), $obj.data("item-id")],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    // Recargar para cargar/descargar el plugin
                    setTimeout(function () {
                        sysPassApp.util.redirect("index.php");
                    }, 2000);
                }
            });
        },
        reset: function ($obj) {
            log.info("plugin:reset");

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[58] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        sysPassApp.msg.error(sysPassApp.config.LANG[44]);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        e.preventDefault();

                        const opts = sysPassApp.requests.getRequestOpts();
                        opts.method = "get";
                        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                            {
                                r: [$obj.data("action-route"), $obj.data("item-id")],
                                sk: sysPassApp.sk.get(),
                                isAjax: 1
                            });

                        sysPassApp.requests.getActionCall(opts, function (json) {
                            sysPassApp.msg.out(json);

                            if (json.status === 0) {
                                getContent({r: $obj.data("action-next")});
                            }
                        });
                    }
                }
            });
        },
        search: function ($obj) {
            log.info("plugin:search");

            grid.search($obj);
        },
        show: function ($obj) {
            log.info("plugin:show");

            appMgmt.show($obj);
        },
        save: function ($obj) {
            log.info("plugin:save");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("route");
            opts.data = $obj.serialize() + "&sk=" + sysPassApp.sk.get();

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    getContent({r: $obj.data("action-next")});

                    $.magnificPopup.close();
                }
            });
        },
        nav: function ($obj) {
            log.info("plugin:nav");

            grid.nav($obj);
        }
    };

    let latestNotificationPoll;
    const pendingNotificationChecks = new Set();
    const pendingNotificationRemovals = new Set();

    const reportNotificationError = function (json) {
        const description = typeof json?.description === "string" && json.description.trim();
        sysPassApp.msg.error(description || sysPassApp.config.LANG[1], {escapeHtml: true});
    };

    function confirmNotificationRemoval($obj) {
        const items = grid.getSelection($obj);
        if (items === false) {
            return;
        }
        const ids = items.length ? items : [$obj.data("item-id")];
        const pending = () => ids.some(id => pendingNotificationRemovals.has(id));
        if (pending()) {
            return;
        }

        const form = $("#frmSearchNotification")?.[0];
        const label = $obj.attr("aria-label") || $obj.attr("title");
        const opener = items.length ? $("#menu-tblNotifications-menu-lower-right")?.[0] : $obj[0];
        opener?.focus?.({preventScroll: true});
        mdlDialog().show({
            confirmation: true,
            title: label,
            text: $obj.data("confirm"),
            negative: {title: sysPassApp.config.LANG[44]},
            positive: {
                title: label,
                onClick: function () {
                    if (!pending() && (!form || form.isConnected)) {
                        removeNotifications($obj, form, items, ids);
                    }
                }
            }
        });
    }

    function removeNotifications($obj, form, items, ids) {
        const opts = sysPassApp.requests.getRequestOpts();
        opts.method = "post";
        opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
            r: [$obj.data("action-route"), items.length ? null : ids[0]]
        });
        opts.data = {items, sk: sysPassApp.sk.get(), isAjax: 1};
        ids.forEach(id => pendingNotificationRemovals.add(id));
        $obj.attr("aria-busy", "true").attr("aria-disabled", "true");
        const release = function () {
            ids.forEach(id => pendingNotificationRemovals.delete(id));
            $obj.removeAttr("aria-busy").removeAttr("aria-disabled");
        };
        let refresh;
        sysPassApp.requests.getActionCall(opts, function (json) {
            if (Number(json?.status) === 10) {
                sysPassApp.msg.out(json);
                return;
            }
            const result = json?.data;
            const partial = json?.status === 2;
            if ((json?.status === 0 || partial)
                && typeof json.description === "string" && json.description.trim()
                && Array.isArray(result?.ids) && result.ids.length > 0
                && new Set(result.ids).size === result.ids.length
                && result.ids.every(id => ids.includes(id))
                && result.succeeded === result.ids.length
                && result.failed === ids.length - result.succeeded
                && partial === (result.failed > 0)) {
                if (partial) {
                    const message = json.description.replaceAll("%1$d", result.succeeded).replaceAll("%2$d", ids.length);
                    sysPassApp.msg.warn(message, {escapeHtml: true});
                } else {
                    sysPassApp.msg.ok(json.description, {escapeHtml: true});
                }
                refresh = grid.refreshSearch(form);
            } else {
                reportNotificationError(json?.status === 1 ? json : null);
            }
            notification.getActive();
        }).always(function () {
            if (refresh) {
                refresh.always(release);
            } else {
                release();
            }
        });
    }

    /**
     * Objeto para las acciones de las notificaciones
     */
    const notification = {
        check: function ($obj) {
            log.info("notification:check");

            const itemId = $obj.data("item-id");
            if (pendingNotificationChecks.has(itemId)) {
                return;
            }

            const form = $("#frmSearchNotification")?.[0];
            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: [$obj.data("action-route"), itemId],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            pendingNotificationChecks.add(itemId);
            $obj.attr("aria-busy", "true").attr("aria-disabled", "true");
            let refresh;
            const release = function () {
                pendingNotificationChecks.delete(itemId);
                $obj.removeAttr("aria-busy").removeAttr("aria-disabled");
            };
            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json && Number(json.status) === 10) {
                    sysPassApp.msg.out(json);
                    return;
                }

                if (json?.status === 0) {
                    sysPassApp.msg.ok(json.description, {escapeHtml: true});
                    refresh = grid.refreshSearch(form);
                } else {
                    reportNotificationError(json);
                }

                notification.getActive();
            }).always(function () {
                if (refresh) {
                    refresh.always(release);
                } else {
                    release();
                }
            });
        },
        search: function ($obj) {
            log.info("notification:search");

            grid.search($obj);
        },
        show: function ($obj) {
            log.info("notification:show");

            appMgmt.show($obj);
        },
        save: function ($obj) {
            log.info("notification:save");

            if ($obj.attr("data-submitting") === "1") {
                return;
            }

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("route");
            opts.data = $obj.serialize() + "&sk=" + sysPassApp.sk.get();

            const $save = $('button[form="frmNotices"]:enabled');
            $obj.attr("data-submitting", "1");
            $save.attr("disabled", "disabled");

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0) {
                    $.magnificPopup.close();

                    getContent({r: $obj.data("action-next")}).then(function () {
                        notification.getActive();
                    });
                }
            }).always(function () {
                $obj.removeAttr("data-submitting");
                $save.removeAttr("disabled");
            });
        },
        dismiss: confirmNotificationRemoval,
        delete: confirmNotificationRemoval,
        getActive: function () {
            log.info("notification:getActive");

            const poll = {};
            latestNotificationPoll = poll;
            const opts = sysPassApp.requests.getRequestOpts();
            opts.beforeApply = () => latestNotificationPoll === poll;
            opts.guardErrors = true;
            opts.method = "get";
            opts.useLoading = false;
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint,
                {
                    r: "items/notifications",
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

            sysPassApp.requests.getActionCall(opts, function (json) {
                if (json.status !== 0 || json.data === null || typeof json.data !== "object") {
                    sysPassApp.msg.out(json);
                    return;
                }

                const $badge = $(".notifications-badge");
                const $tooltip = $(".notifications-tooltip");

                $badge.each(function () {
                    const $this = $(this);
                    $this.attr("data-badge", json.data.count);

                    if (json.data.count === 0) {
                        $this.removeClass($this.data("color-class"));
                        $tooltip.empty().html(json.data.message);
                    } else {
                        $this.addClass($this.data("color-class"));
                        $tooltip.empty().html(json.data.message_has);
                    }
                });

                if (json.data.count > 0) {
                    sysPassApp.util.sendNotification(
                        json.data.message_has,
                        json.data.notifications.join('\n'),
                        json.data.hash
                    );
                }
            });
        },
        nav: function ($obj) {
            log.info("eventlog:nav");

            grid.nav($obj);
        }
    };

    /**
     * sysPassApp grids actions
     *
     * @type {{search: search, nav: nav, delete: delete, getSelection: getSelection}}
     */
    const userGridReads = new WeakMap();
    const customFieldGridReads = new WeakMap();
    const itemPresetGridReads = new WeakMap();
    const refreshableGridReads = new WeakMap();
    const grid = {
        search: function ($obj, submittedData = $obj.serialize(), preserveGridContext = false) {
            log.info("grid:search");

            const $target = $($obj.data("target"));
            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {r: $obj.data("action-route")});
            opts.data = submittedData;

            if ($obj[0]?.id === "frmSearchUser") {
                const form = $obj[0];
                const read = {data: submittedData};
                userGridReads.set(form, read);
                const finish = function (json) {
                    if (userGridReads.get(form) !== read) {
                        return;
                    }
                    if (!form.isConnected) {
                        return;
                    }
                    if (json?.status !== 0) {
                        sysPassApp.msg.error(json?.description || sysPassApp.config.LANG[1]);
                        return;
                    }
                    const focused = document.activeElement;
                    const itemId = $target[0].contains(focused)
                        ? focused.closest("tr[data-item-id]")?.dataset.itemId
                        : null;
                    const securityFocus = focused.closest("[data-totp-trigger], [data-totp-controls]");
                    $target.html(json.data.html);
                    componentHandler.upgradeDom();
                    if (itemId && (securityFocus || focused.hasAttribute("data-totp-status"))) {
                        const row = $target[0].querySelector(`tr[data-item-id="${CSS.escape(itemId)}"]`);
                        const control = securityFocus && row?.querySelector("[data-totp-trigger]");
                        (control || row?.querySelector("[data-totp-status]") || form.querySelector('input[type="text"]'))?.focus();
                    }
                };
                opts.useLoading = false;
                opts.updateTheme = false;
                sysPassApp.requests.getActionCall(opts, finish, finish);
                return;
            }

            if ($obj[0]?.id === "frmSearchCustomField") {
                const form = $obj[0];
                const panel = form.closest("[role='tabpanel']");
                const table = $target[0];
                const read = {data: submittedData};
                customFieldGridReads.set(form, read);
                const canApply = () => panel?.isConnected && customFieldGridReads.get(form) === read;
                const showError = () => {
                    if (canApply() && !panel.hidden) {
                        sysPassApp.msg.error(sysPassApp.config.LANG[1]);
                    }
                };
                if (preserveGridContext) {
                    opts.timeout = 30000;
                }
                opts.beforeApply = canApply;
                opts.updateTheme = false;
                return sysPassApp.requests.getActionCall(opts, function (json) {
                    if (json?.status !== 0 || typeof json.data?.html !== "string") {
                        showError();
                        return;
                    }
                    const focused = document.activeElement;
                    const restoreFocus = !panel.hidden && table.contains(focused);
                    const restorePopupTrigger = table.contains(lastPopupTrigger);
                    const restoreScroll = preserveGridContext && !panel.hidden ? captureGridScroll(table) : null;
                    if (preserveGridContext && panel.hidden) {
                        replaceGridRows($target, json.data.html);
                    } else {
                        $target.html(json.data.html);
                    }
                    syncGridStart(form, read, table.querySelector("[data-field-start]")?.dataset.fieldStart);
                    const findReplacement = control => {
                        const {itemId, actionRoute, actionForm} = control.dataset;
                        const replacement = actionForm === form.id
                            ? table.querySelector("#" + CSS.escape(control.id))
                            : Array.from(table.querySelectorAll("button[data-item-id][data-action-route]"))
                                .find(button => button.dataset.itemId === itemId && button.dataset.actionRoute === actionRoute);
                        return replacement || form.querySelector('input[name="search"]');
                    };
                    if (restorePopupTrigger) {
                        lastPopupTrigger = findReplacement(lastPopupTrigger);
                    }
                    sysPassApp.theme.ajax.complete(true);
                    restoreScroll?.();
                    if (restoreFocus) {
                        findReplacement(focused)?.focus({preventScroll: true});
                    }
                }, showError);
            }

            if ($obj[0]?.id === "frmSearchItemPreset") {
                const form = $obj[0];
                const table = $target[0];
                const read = {data: submittedData};
                itemPresetGridReads.set(form, read);
                const isCurrent = () => form.isConnected && table.isConnected && itemPresetGridReads.get(form) === read;
                opts.beforeApply = isCurrent;
                opts.updateTheme = false;
                sysPassApp.requests.getActionCall(opts, function (json) {
                    if (json?.status !== 0 || typeof json.data?.html !== "string") {
                        sysPassApp.msg.error(json?.description || sysPassApp.config.LANG[1]);
                        return;
                    }
                    const focused = document.activeElement;
                    const restoreFocus = table.contains(focused);
                    const restoreOpener = table.contains(lastPopupTrigger);
                    const keptScroller = replaceGridRows($target, json.data.html);
                    if (restoreOpener) {
                        lastPopupTrigger = findItemPresetControl(table, lastPopupTrigger);
                    }
                    sysPassApp.theme.ajax.complete(true);
                    if (restoreFocus && focused !== keptScroller) {
                        findItemPresetControl(table, focused)?.focus({preventScroll: true});
                    }
                }, () => {
                    if (isCurrent()) {
                        sysPassApp.msg.error(sysPassApp.config.LANG[1]);
                    }
                });
                return;
            }

            const form = $obj[0];
            const isHistorySearch = form?.id === "frmSearchAccountHistory";
            const isNotificationSearch = form?.id === "frmSearchNotification";
            const isProfileSearch = form?.id === "frmSearchProfile";
            const isMetadataSearch = Array.from(metadataSearchForms.values()).includes(form?.id);
            if (isHistorySearch || isNotificationSearch || isMetadataSearch
                || ["frmSearchAccount", "frmSearchGroup", "frmSearchProfile", "frmSearchToken"].includes(form?.id)) {
                const criteria = new URLSearchParams(submittedData);
                criteria.delete("sk");
                const read = {data: criteria.toString()};
                refreshableGridReads.set(form, read);
                criteria.set("sk", sysPassApp.sk.get());
                opts.data = criteria.toString();
                opts.beforeApply = () => form.isConnected && refreshableGridReads.get(form) === read;
                opts.preserveFocus = preserveGridContext;
            }
            if (isProfileSearch || isNotificationSearch || isMetadataSearch) {
                opts.guardErrors = true;
            }
            if (isNotificationSearch) {
                opts.updateTheme = false;
            }

            return sysPassApp.requests.getActionCall(opts, function (json) {
                if (isNotificationSearch && (json?.status !== 0 || typeof json.data?.html !== "string")) {
                    reportNotificationError(json);
                    return;
                }
                if (json.status === 0) {
                    const target = $target[0];
                    const restoreScroll = preserveGridContext ? captureGridScroll(target) : null;
                    const focused = preserveGridContext ? document.activeElement : null;
                    const restoreFocus = preserveGridContext && target.contains(focused);

                    $target.html(json.data.html);
                    if (isNotificationSearch) {
                        sysPassApp.theme.ajax.complete(true);
                    }
                    if (isHistorySearch || isNotificationSearch) {
                        const start = isNotificationSearch
                            ? json.data.start
                            : target.querySelector("[data-history-start]")?.dataset.historyStart;
                        syncGridStart(form, refreshableGridReads.get(form), start);
                    }
                    if (restoreScroll) {
                        const scroll = restoreScroll();
                        if (restoreFocus) {
                            const view = isNotificationSearch && focused.dataset.itemId
                                ? target.querySelector(`tr[data-item-id="${CSS.escape(focused.dataset.itemId)}"] [data-onclick="notification/show"]`)
                                : null;
                            (findGridControl(target, focused) || view || scroll)?.focus({preventScroll: true});
                        }
                    }
                } else {
                    $target.html(sysPassApp.msg.html.error(json.description));
                }
            });
        },
        refreshSearch: function (form) {
            if (form?.isConnected) {
                const submittedData = customFieldGridReads.get(form)?.data
                    ?? refreshableGridReads.get(form)?.data
                    ?? new URLSearchParams(Array.from(
                        form.querySelectorAll("input[name]"),
                        input => [input.name, input.defaultValue]
                    )).toString();
                return grid.search($(form), submittedData, true);
            }
        },
        nav: function ($obj, callback) {
            log.info("grid:nav");

            const $form = $("#" + $obj.data("action-form"));

            $form.find("[name='start']").val($obj.data("start"));
            $form.find("[name='count']").val($obj.data("count"));
            $form.find("[name='sk']").val(sysPassApp.sk.get());

            if (typeof callback === "function") {
                callback($form);
            } else {
                grid.search($form);
            }
        },
        delete: function ($obj, onAccept) {
            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[12] + "</p></div>";

            const items = grid.getSelection($obj);

            if (items === false) {
                return;
            }

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        sysPassApp.msg.error(sysPassApp.config.LANG[44]);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        e.preventDefault();

                        if (typeof onAccept === "function") {
                            onAccept(items);
                        }
                    }
                }
            });
        },
        getSelection: function ($obj) {
            const selection = $obj.data("selection");
            const items = [];

            if (selection) {
                $(selection).find(".is-selected").each(function () {
                    items.push($(this).data("item-id"));
                });

                if (items.length === 0) {
                    return false;
                }
            }

            return items;
        }
    };

    const ldap = {
        check: function ($obj) {
            log.info("ldap:check");

            const $form = $($obj.data("src"));
            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = ajaxUrl.entrypoint + '?r=' + $obj.data("action-route");
            opts.data = $form.serialize() + "&sk=" + sysPassApp.sk.get();

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json.status === 0
                    && json.data['template'] !== undefined
                    && json.data['items'] !== undefined
                ) {
                    showFloatingBox(json.data.template, {
                        open: function () {
                            const $list = $("#ldap-results").find(".list-wrap").empty();

                            json.data.items.forEach(function (value) {
                                $list.append(sysPassApp.theme.html.getList(value.items, value.icon));
                            });
                        }
                    });
                }
            });
        },
        import: function ($obj) {
            log.info("ldap:import");

            const atext = "<div id=\"alert\"><p id=\"alert-text\">" + sysPassApp.config.LANG[57] + "</p></div>";

            mdlDialog().show({
                text: atext,
                negative: {
                    title: sysPassApp.config.LANG[44],
                    onClick: function (e) {
                        e.preventDefault();

                        sysPassApp.msg.error(sysPassApp.config.LANG[44]);
                    }
                },
                positive: {
                    title: sysPassApp.config.LANG[43],
                    onClick: function (e) {
                        const $form = $($obj.data("src"));
                        const opts = sysPassApp.requests.getRequestOpts();
                        opts.url = ajaxUrl.entrypoint + "?r=" + $obj.data("action-route");
                        opts.data = $form.serialize() + "&sk=" + sysPassApp.sk.get();

                        sysPassApp.requests.getActionCall(opts, function (json) {
                            sysPassApp.msg.out(json);
                        });
                    }
                }
            });
        }
    };

    const accountManager = {
        restore: function ($obj) {
            log.info("accountManager:restore");

            const restore = function () {
                tabs.state.update($obj);

                const $searchForms = $obj.closest("[data-tab-set]").find("#frmSearchAccountHistory, #frmSearchAccount");
                const itemId = $obj.data("item-id");
                const opts = sysPassApp.requests.getRequestOpts();
                opts.method = "get";
                opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
                    r: [$obj.data("action-route"), itemId],
                    sk: sysPassApp.sk.get(),
                    isAjax: 1
                });

                sysPassApp.requests.getActionCall(opts, function (json) {
                    sysPassApp.msg.out(json);

                    if (json.status === 0) {
                        const actionNext = $obj.data("action-next");

                        if (actionNext) {
                            getContent({r: [actionNext, itemId]});
                        } else if ($searchForms.length > 0) {
                            $searchForms.each(function () {
                                grid.refreshSearch(this);
                            });
                        } else {
                            getContent({
                                r: tabs.state.tab.route,
                                tabIndex: tabs.state.tab.index
                            });
                        }
                    }
                });
            };

            const message = sysPassApp.config.LANG[81];
            if (typeof HTMLDialogElement === "undefined" || !HTMLDialogElement.prototype.showModal) {
                if (window.confirm(message)) {
                    restore();
                }
                return;
            }

            const label = sysPassApp.config.LANG[82];
            mdlDialog().show({
                confirmation: true,
                title: label,
                text: message,
                negative: {title: sysPassApp.config.LANG[44]},
                positive: {title: label, onClick: restore}
            });
        },
    };

    const task = {
        runner: null,
        run: function (taskId) {
            log.info("task:run");
            log.info("taskId: " + taskId);

            const $taskStatus = $("#taskStatus");
            $taskStatus.css("display", "block");
            $taskStatus.empty().html(sysPassApp.config.LANG[62]);

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "get";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {r: ["task/trackStatus", taskId]});

            this.runner = sysPassApp.requests.getActionEvent(opts,
                function (result) {
                    const text = `${result.task} - ${result.message} - ${result.time} - ${result.progress}%<br>${sysPassApp.config.LANG[62]}`;

                    log.info(text);

                    $taskStatus.empty().html(text);
                });

            return this.runner;
        },
        end: function () {
            log.info("task:end");

            if (this.runner !== null) {
                log.info('Task ended');

                this.runner.close();

                $("#taskStatus").css("display", "none");
            }
        }
    };

    const track = {
        unlock: function ($obj) {
            log.info("track:unlock");

            const opts = sysPassApp.requests.getRequestOpts();
            opts.method = "post";
            opts.url = sysPassApp.util.getUrl(ajaxUrl.entrypoint, {
                r: [$obj.data("action-route"), $obj.data("item-id")]
            });
            opts.data = {isAjax: 1};

            sysPassApp.requests.getActionCall(opts, function (json) {
                sysPassApp.msg.out(json);

                if (json && Number(json.status) === 10) {
                    return;
                }

                tabs.refresh($obj);
            });
        },
        clear: function ($obj) {
            confirmAuditClear($obj, sysPassApp.config.LANG[71]);
        },
        refresh: function ($obj) {
            $('#' + $obj.data("action-form")).submit();
        }
    };

    return {
        getContent: getContent,
        initAppearanceSaveForms: initAppearanceSaveForms,
        showFloatingBox: showFloatingBox,
        closeFloatingBox: closeFloatingBox,
        appMgmt: appMgmt,
        account: account,
        accountManager: accountManager,
        file: file,
        config: configManager,
        main: main,
        user: user,
        link: link,
        eventlog: eventlog,
        ajaxUrl: ajaxUrl,
        plugin: plugin,
        notification: notification,
        items: items,
        ldap: ldap,
        track: track
    };
};
