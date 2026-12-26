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

sysPass.Triggers = function (log) {
    "use strict";

    const regex = {
        email: "^[a-z0-9!#$%&'*+/=?^_`{|}~-]+(?:\.[a-z0-9!#$%&'*+/=?^_`{|}~-]+)*@(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$"
    };

    const makeAssignmentSelectorAccessible = function (selectize) {
        if (!selectize.$control_input || !selectize.$control_input[0]
            || !selectize.$dropdown_content || !selectize.$dropdown_content[0]
            || !selectize.$control || !selectize.$control[0]
        ) {
            return;
        }
        const input = selectize.$control_input[0];
        const list = selectize.$dropdown_content[0];
        list.id = input.id + "-options";
        list.setAttribute("role", "listbox");
        list.setAttribute("aria-labelledby", input.id + "-label");
        const label = input.labels[0];
        if (label) {
            label.id = input.id + "-label";
        } else {
            list.removeAttribute("aria-labelledby");
        }
        input.setAttribute("role", "combobox");
        input.setAttribute("aria-autocomplete", "list");
        input.setAttribute("aria-controls", list.id);
        input.setAttribute("aria-expanded", "false");
        const isRequired = Boolean(
            selectize.isRequired
            || selectize.$input?.[0]?.hasAttribute?.("required")
            || selectize.$input?.[0]?.required
        );
        if (isRequired) {
            input.setAttribute("aria-required", "true");
        } else {
            input.removeAttribute("aria-required");
        }

        const helpId = input.getAttribute("aria-describedby");
        const syncDescription = function () {
            const ids = helpId ? [helpId] : [];
            const selected = selectize.$control[0].querySelector("[data-value]");
            if (!selectize.isOpen && selected) {
                selected.id = input.id + "-selection";
                ids.push(selected.id);
            }
            if (ids.length > 0) {
                input.setAttribute("aria-describedby", ids.join(" "));
            } else {
                input.removeAttribute("aria-describedby");
            }
        };

        const syncOptions = function () {
            input.removeAttribute("aria-activedescendant");
            list.querySelectorAll("[data-selectable]").forEach((option, index) => {
                const active = option.classList.contains("active");
                option.id = list.id + "-" + index;
                option.setAttribute("role", "option");
                option.setAttribute("aria-selected", String(active));
                if (active) {
                    input.setAttribute("aria-activedescendant", option.id);
                }
            });
        };
        const observer = new MutationObserver(syncOptions);
        selectize.on("dropdown_open", function () {
            input.setAttribute("aria-expanded", "true");
            syncDescription();
            syncOptions();
            observer.observe(list, { subtree: true, childList: true, attributes: true, attributeFilter: ["class"] });
        });
        selectize.on("dropdown_close", function () {
            observer.disconnect();
            input.setAttribute("aria-expanded", "false");
            input.removeAttribute("aria-activedescendant");
            syncDescription();
        });
        selectize.on("change", syncDescription);
        selectize.on("item_add", syncDescription);
        syncDescription();
    };

    // Detectar los campos select y añadir funciones
    const selectDetect = function ($container) {
        const configKeyboardSelectors = "#frmConfig #sel-sitelang, #frmConfig #log_events, "
            + "#frmAccounts #files_allowed_mimetypes, #frmMail #sel-mailsecurity";
        const options = {
            valueField: "id",
            labelField: "name",
            searchField: ["name"],
            onInitialize: function () {
                const $wrapper = $(this.$wrapper[0]);
                const $input = $(this.$input[0]);
                const $selectBoxAddIcon = $input.siblings(".btn-add-select");
                const describedBy = $input.attr("aria-describedby");

                if (describedBy && this.$control_input && this.$control_input.length > 0) {
                    const $controlInput = $(this.$control_input[0] || this.$control_input);
                    if (!$controlInput.attr("aria-describedby")) {
                        $controlInput.attr("aria-describedby", describedBy);
                    }
                }

                if ($selectBoxAddIcon.length === 1) {
                    $wrapper.append($selectBoxAddIcon);
                }
                if ($input.hasClass("sp-selectize-bordered") || $input.hasClass("sp-selectize-accessible")
                    || $input.closest(".sp-cfg, .sp-config-import").length > 0) {
                    makeAssignmentSelectorAccessible(this);
                }
            }
        };

        $container.find(".select-box").each(function (e) {
            const $this = $(this);
            const self_options = {};

            if ($this.data("allow-empty-option") === true) {
                self_options.allowEmptyOption = true;
            }

            if ($this.data("create") === true) {
                self_options.create = true;
            }

            options.plugins = $this.hasClass("select-box-deselect") ? {"clear_selection": {title: sysPassApp.config.LANG[51]}} : {};

            if ($this.data("onchange")) {
                const onchange = $this.data("onchange").split("/");

                options.onChange = function (value) {
                    if (value > 0) {
                        if (onchange.length === 2) {
                            sysPassApp.actions[onchange[0]][onchange[1]]($this);
                        } else {
                            sysPassApp.actions[onchange[0]]($this);
                        }
                    }
                };
            }

            $this.selectize($.extend(self_options, options));
            const configKeyboard = $this.closest(configKeyboardSelectors).length > 0;
            if (configKeyboard || $this.attr("id") === "parent_account_id") {
                const selectize = $this[0].selectize;
                if (configKeyboard) {
                    // A scrollable list can become a native Tab stop in Chromium.
                    selectize.$dropdown_content.attr("tabindex", "-1");
                    selectize.$control_input.on("blur", function () {
                        if (selectize.ignoreFocus && selectize.isOpen) {
                            // Selectize skips blur while opening. Finish it after the queued focus callback.
                            setTimeout(() => {
                                if (this.isConnected && selectize.isOpen && this.ownerDocument.activeElement !== this) {
                                    selectize.onBlur();
                                }
                            }, 0);
                        }
                    });
                }
                // Selectize adds the header after onInitialize and hides it on blur, before Tab can focus it.
                selectize.$dropdown_header?.find(".selectize-dropdown-header-close").attr("tabindex", "-1");

                // Run after Selectize has handled dismissal or option selection.
                selectize.$control_input.on("keydown", function (event) {
                    if ((event.key !== "Enter" && event.key !== "Escape") || !event.isDefaultPrevented()
                        || (configKeyboard && selectize.isLocked)) {
                        return;
                    }

                    if (configKeyboard && event.key === "Enter" && selectize.isOpen) {
                        selectize.close();
                    }
                    if (selectize.isOpen) {
                        return;
                    }

                    const {openOnFocus} = selectize.settings;
                    // Closing a populated single select blurs its input. Opening can also leave a focus callback queued.
                    const restoreFocus = selectize.items.length > 0 && this.ownerDocument.activeElement === this.ownerDocument.body;
                    const pendingOpen = configKeyboard && openOnFocus && selectize.ignoreFocus;
                    if (!restoreFocus && !pendingOpen) {
                        return;
                    }

                    selectize.settings.openOnFocus = false;
                    try {
                        if (restoreFocus) {
                            this.focus({preventScroll: true});
                        }
                    } finally {
                        if (pendingOpen) {
                            setTimeout(() => { selectize.settings.openOnFocus = openOnFocus; }, 0);
                        } else {
                            selectize.settings.openOnFocus = openOnFocus;
                        }
                    }
                });
            }
        });

        $container.find("#allowed_exts").selectize({
            create: function (input) {
                return {
                    value: input.toUpperCase(),
                    text: input.toUpperCase()
                };
            },
            createFilter: new RegExp("^[a-z0-9]{1,4}$", "i"),
            plugins: ["remove_button"]
        });

        $container.find("#wikifilter").selectize({
            create: true,
            createFilter: new RegExp("^[a-z0-9:._-]+$", "i"),
            plugins: ["remove_button"]
        });

        $container.find(".select-items-tag").selectize({
            create: function (input) {
                return {
                    value: input.toLowerCase(),
                    text: input.toLowerCase()
                };
            },
            createFilter: new RegExp(regex.email),
            plugins: ["remove_button"]
        });
    };

    /**
     * Ejecutar acción para botones
     * @param $obj
     */
    const handleActionButton = function ($obj) {
        log.info("handleActionButton: " + $obj.attr("id"));

        const onclick = $obj.data("onclick").split("/");
        let actions;

        const plugin = $obj.data("plugin");

        if (plugin !== undefined && sysPassApp.plugins[plugin] !== undefined) {
            actions = sysPassApp.plugins[plugin];
        } else {
            actions = sysPassApp.actions;
        }

        if (onclick.length === 2) {
            actions[onclick[0]][onclick[1]]($obj);
        } else {
            actions[onclick[0]]($obj);
        }
    };

    /**
     * Ejecutar acción para formularios
     *
     * @param $obj
     */
    const handleFormAction = function ($obj) {
        log.info("formAction");

        if ($obj.attr("data-appearance-save") && $obj.attr("aria-busy") === "true") {
            return false;
        }

        const lastHash = $obj.attr("data-hash");
        const currentHash = sysPassApp.util.hash.md5($obj.serialize());

        if (lastHash === currentHash) {
            sysPassApp.msg.ok(sysPassApp.config.LANG[55]);
            return false;
        }

        if (typeof $obj.addClass === "function") {
            $obj.addClass("sp-form-validated");
        }

        const plugin = $obj.data("plugin");
        let actions;

        if (plugin !== undefined && sysPassApp.plugins[plugin] !== undefined) {
            actions = sysPassApp.plugins[plugin];
        } else {
            actions = sysPassApp.actions;
        }

        const onsubmit = $obj.data("onsubmit").split("/");

        $obj.find("input[name='sk']").val(sysPassApp.sk.get());

        if (onsubmit.length === 2) {
            actions[onsubmit[0]][onsubmit[1]]($obj);
        } else {
            actions[onsubmit[0]]($obj);
        }
    };

    let switchSubtitleCounter = 0;

    const initAccessibleSwitches = function ($container) {
        if (!$container || $container.length === 0 || typeof $container.find !== "function") {
            return;
        }

        $container.find(".mdl-switch__input").each(function () {
            const $input = $(this);
            const $item = $input.closest(".mdl-list__item");

            if ($item.length === 0) {
                return;
            }

            const $primary = $item.find(".mdl-list__item-primary-content");
            const label = $primary.children("span").first().text().trim();

            if (label && !$input.attr("aria-label") && !$input.attr("aria-labelledby")) {
                $input.attr("aria-label", label);
            }

            const $subTitle = $primary.find(".mdl-list__item-sub-title").first();

            if ($subTitle.length > 0 && $subTitle.text().trim() !== "") {
                let subId = $subTitle.attr("id");

                if (!subId) {
                    const inputId = $input.attr("id");
                    switchSubtitleCounter += 1;
                    subId = inputId ? (inputId + "-desc") : ("sp-switch-desc-" + switchSubtitleCounter);
                    $subTitle.attr("id", subId);
                }

                if (!$input.attr("aria-describedby")) {
                    $input.attr("aria-describedby", subId);
                }
            }
        });
    };

    const activeRecoveryHeading = () => document.querySelector(
        "#content [role='tabpanel']:not([hidden]) [data-totp-codes-heading]"
    );

    const syncRecoveryAction = function () {
        const action = document.querySelector("[data-totp-recovery-action]");
        if (action) {
            action.textContent = activeRecoveryHeading()?.textContent ?? action.dataset.totpRecoveryAction;
        }
    };

    const selectTab = function (tab) {
        const tabs = Array.from(tab.parentElement.children);
        const panels = tab.closest("[data-tab-set]").querySelectorAll(
            ":scope > [role='tabpanel'], :scope > #frmAccount > [role='tabpanel']"
        );
        const previous = tabs.find(control => control.getAttribute("aria-selected") === "true");
        const previousPanel = Array.from(panels).find(panel => panel.id === previous?.getAttribute("aria-controls"));
        if (previous !== tab && previousPanel && !allowTotpDeparture(previousPanel)) {
            previous?.focus();
            return;
        }
        closeHelp();
        tabs.forEach(function (control) {
            const selected = control === tab;
            const panel = Array.from(panels).find(item => item.id === control.getAttribute("aria-controls"));
            if (!selected && !panel.hidden) {
                for (const recovery of panel.querySelectorAll("[data-totp-recovery-codes]")) {
                    if (recovery.hasAttribute("data-totp-enrolled")) {
                        refreshTotpSecurity(recovery);
                    }
                }
            }
            control.classList.toggle("is-active", selected);
            control.setAttribute("aria-selected", String(selected));
            control.tabIndex = selected ? 0 : -1;
            panel.hidden = !selected;
            panel.classList.toggle("is-active", selected);
        });
        syncRecoveryAction();
        tab.focus();
    };

    const userTotpWrites = new Map();
    const confirmedTotpForms = new WeakSet();
    const discardedTotpReveals = new WeakSet();
    const totpDepartureSelector = "[data-totp-issuing], [data-totp-unsaved-codes]";
    const totpWriteLockSelector = "[data-totp-recovery-codes] [data-totp-pending], [data-totp-unsaved-codes], [data-totp-outcome-uncertain]";

    const protectTotpUnload = function (event) {
        event.preventDefault();
        event.returnValue = true;
    };

    const syncTotpUnloadGuard = function () {
        window.removeEventListener("beforeunload", protectTotpUnload);
        if (document.querySelector(totpDepartureSelector)) {
            window.addEventListener("beforeunload", protectTotpUnload);
        }
    };

    const syncTotpWriteControls = function (panel) {
        if (!panel) {
            return;
        }
        const locked = Boolean(panel.querySelector(totpWriteLockSelector));
        panel.querySelectorAll("[data-totp-recovery-codes] button[type='submit']").forEach(button => {
            if (locked) {
                button.setAttribute("aria-disabled", "true");
            } else {
                button.removeAttribute("aria-disabled");
            }
        });
    };

    const resetTotpField = function (field, disabled = field.disabled) {
        field.value = "";
        field.disabled = disabled;
        const textfield = field.closest(".mdl-textfield")?.MaterialTextfield;
        textfield?.checkDisabled();
        textfield?.checkDirty();
    };

    const clearTotpSetup = function (form) {
        const setup = form.querySelector("[data-totp-setup]");
        if (!setup || setup.hidden) {
            return;
        }
        setup.querySelector("img").removeAttribute("src");
        const candidate = setup.querySelector("[data-totp-setup-candidate]");
        candidate.value = "";
        candidate.disabled = true;
        resetTotpField(form.elements.totpCode, true);
        if (form.elements.enrollPassword) {
            resetTotpField(form.elements.enrollPassword, false);
        }
        setup.hidden = true;
        form.querySelector("[data-totp-recovery-actions]").hidden = false;
    };

    const clearTotpRecovery = function (section) {
        const form = section.querySelector("[data-totp-management]");
        if (form?.hasAttribute("data-totp-pending")) {
            discardedTotpReveals.add(form);
        }
        if (form) {
            clearTotpSetup(form);
            if (form.elements.enrollPassword) {
                resetTotpField(form.elements.enrollPassword);
                if (form.elements.totpCode) {
                    resetTotpField(form.elements.totpCode);
                }
            }
        }
        const reveal = section.querySelector("[data-totp-issued-codes]");
        if (reveal && !reveal.hidden) {
            reveal.querySelector("[data-totp-code-list]").replaceChildren();
            const confirmation = reveal.querySelector("[data-totp-confirmation]");
            if (confirmation) {
                confirmation.textContent = "";
            }
            reveal.hidden = true;
            section.removeAttribute("data-totp-unsaved-codes");
            const regenerated = section.hasAttribute("data-totp-regenerated");
            if (regenerated) {
                form.hidden = false;
                section.removeAttribute("data-totp-regenerated");
            }
            section.querySelector("[data-totp-sign-in]").hidden = regenerated || section.hasAttribute("data-totp-enrolled");
        }
        syncTotpWriteControls(section.closest("[role='tabpanel']"));
        syncTotpUnloadGuard();
    };

    const allowTotpDeparture = function (container = globalThis.document) {
        const pending = container?.querySelector?.("[data-totp-issuing]");
        if (pending) {
            const message = pending.closest("[data-totp-recovery-codes]").querySelector("[data-totp-departure]");
            pending.querySelector("[data-totp-progress]").textContent = message.dataset.pending;
            return false;
        }
        const reveal = container?.querySelector?.("[data-totp-unsaved-codes]");
        if (reveal && !window.confirm(reveal.querySelector("[data-totp-departure]").dataset.unsaved)) {
            return false;
        }
        container?.querySelectorAll?.("[data-totp-recovery-codes]").forEach(clearTotpRecovery);
        return true;
    };

    const clearTotpOnSessionEnd = function () {
        document.querySelectorAll("[data-totp-recovery-codes]").forEach(clearTotpRecovery);
        window.removeEventListener("beforeunload", protectTotpUnload);
    };

    const readActiveTotpSecurity = function (panel, onActive, onFailure) {
        const opts = sysPassApp.requests.getRequestOpts();
        opts.url = sysPassApp.util.getUrl(sysPassApp.actions.ajaxUrl.entrypoint, {
            r: panel.dataset.tabRoute, tab: "security", isAjax: 1, sk: sysPassApp.sk.get()
        });
        opts.method = "get";
        opts.type = "html";
        opts.useLoading = false;
        opts.preserveFocus = true;
        opts.timeout = 15000;
        sysPassApp.requests.getActionCall(opts, function (html) {
            const response = new DOMParser().parseFromString(html, "text/html");
            const heading = response.querySelector("[data-totp-security-heading][data-totp-active-enrollment]");
            const updated = heading?.closest("[role='tabpanel']");
            if (updated && !updated.querySelector("[data-totp-enrollment]")) {
                onActive(updated);
            } else {
                onFailure?.();
            }
        }, onFailure ?? (() => {}));
    };

    const refreshTotpSecurity = function (section, focus = false) {
        const panel = section.closest("[role='tabpanel']");
        const refresh = section.querySelector("[data-totp-enrollment-complete]");
        const status = refresh.querySelector("[data-totp-enrollment-status]");
        const button = refresh.querySelector("[data-totp-security-refresh]");
        refresh.hidden = false;
        if (focus) {
            button.focus();
        }
        if (button.hasAttribute("aria-disabled")) {
            return;
        }
        button.setAttribute("aria-disabled", "true");
        status.textContent = status.dataset.pending;

        const fail = function () {
            button.removeAttribute("aria-disabled");
            status.textContent = status.dataset.failure;
        };
        readActiveTotpSecurity(panel, function (updated) {
            if (!section.isConnected) {
                return;
            }
            const restoreFocus = !panel.hidden && section.contains(document.activeElement);
            panel.replaceChildren(...updated.childNodes);
            sysPassApp.triggers.views.common($(panel));
            if (restoreFocus) {
                panel.querySelector("[data-totp-security-heading]").focus();
            }
        }, fail);
    };

    const resetTotpManagement = function (form) {
        form.removeAttribute("data-totp-pending");
        form.removeAttribute("data-totp-issuing");
        form.querySelectorAll("button[type='submit'], [data-totp-setup-cancel]")
            .forEach(button => button.removeAttribute("aria-disabled"));
        form.querySelector("[data-totp-progress]").textContent = "";
    };

    const submitTotpRecovery = function (form, origin) {
        const action = origin.value;
        const regenerating = action === "regenerate";
        const section = form.closest("[data-totp-recovery-codes]");
        const panel = section.closest("[role='tabpanel']");
        const error = section.querySelector("[data-totp-recovery-error]");
        const signIn = section.querySelector("[data-totp-sign-in]");
        const enrolling = action === "enroll-start" || action === "enroll-confirm";
        const activating = action === "activate";
        const starting = action === "start" || action === "enroll-start";
        const confirming = action === "confirm" || action === "enroll-confirm";
        error.hidden = true;
        discardedTotpReveals.delete(form);

        const opts = sysPassApp.requests.getRequestOpts();
        opts.url = new URL(form.getAttribute("action"), document.baseURI).href;
        opts.method = "post";
        opts.useLoading = false;
        opts.timeout = 15000;
        opts.data = {...Object.fromEntries(new FormData(form)), action};
        if (regenerating) {
            opts.data.csrf = origin.dataset.regenerateCsrf;
        } else if (enrolling) {
            opts.data.inlineEnrollment = "1";
        } else if (starting || confirming) {
            opts.data.inlineReplacement = "1";
        }
        if (action === "enroll-start" || activating) {
            resetTotpField(form.elements.enrollPassword, true);
        }
        if (confirming || activating) {
            resetTotpField(form.elements.totpCode, activating);
        }
        if (!starting) {
            form.setAttribute("data-totp-issuing", "");
        }
        syncTotpWriteControls(panel);
        syncTotpUnloadGuard();

        const receive = function (result, transportFailure = false) {
            resetTotpManagement(form);
            if (!form.isConnected) {
                return;
            }

            const data = result?.data;
            const discarded = discardedTotpReveals.has(form);
            if (action === "enroll-start" || activating) {
                resetTotpField(form.elements.enrollPassword, false);
            }
            if (activating) {
                resetTotpField(form.elements.totpCode, false);
            }
            if (starting && result?.status === 0) {
                const setup = form.querySelector("[data-totp-setup]");
                const candidate = setup.querySelector("[data-totp-setup-candidate]");
                if (typeof data?.qr === "string" && /^[A-Za-z0-9+/]+={0,2}$/.test(data.qr)
                    && /^[a-f0-9]{64}$/.test(data[candidate.name])
                ) {
                    if (!discarded) {
                        setup.querySelector("img").src = "data:image/png;base64," + data.qr;
                        candidate.value = data[candidate.name];
                        candidate.disabled = false;
                        resetTotpField(form.elements.totpCode, false);
                        if (enrolling) {
                            resetTotpField(form.elements.enrollPassword, true);
                        }
                        form.querySelector("[data-totp-recovery-actions]").hidden = true;
                        setup.hidden = false;
                        setup.querySelector("h4").focus();
                    }
                    return;
                }
            }

            const codes = data?.codes;
            const issued = !starting && result?.status === 0 && Array.isArray(codes) && codes.length > 0
                && codes.every(code => typeof code === "string" && code.length > 0);
            const retrySecurity = data?.retrySecurity === true;
            const restartSetup = data?.restartReplacement === true || data?.restartSetup === true;
            const unconfirmed = !starting && (transportFailure || !Number.isInteger(result?.status)
                || (result.status === 0 && !issued)
                || (regenerating && data?.regenerationUnconfirmed === true)
                || (confirming && !issued && !retrySecurity && !restartSetup && data?.retryConfirmation !== true)
                || (activating && !issued && data?.enrollFlow !== true));
            if (confirming && (issued || unconfirmed || retrySecurity || restartSetup)) {
                clearTotpSetup(form);
            }
            if (issued || (!regenerating && (unconfirmed || retrySecurity))) {
                form.hidden = true;
                signIn.hidden = regenerating;
            }
            if (unconfirmed && !regenerating) {
                section.setAttribute("data-totp-outcome-uncertain", "");
            }
            if (!issued) {
                error.textContent = unconfirmed ? (confirming || activating ? error.dataset.setupUnconfirmed : error.dataset.unconfirmed)
                    : retrySecurity ? error.dataset.retry
                    : (result?.description || error.dataset.retry);
                error.hidden = false;
                if (!discarded) {
                    error.focus();
                }
                return;
            }

            if (activating) {
                for (const recovery of panel.querySelectorAll("[data-totp-recovery-codes]")) {
                    if (recovery !== section) {
                        clearTotpRecovery(recovery);
                        recovery.hidden = true;
                    }
                }
            }
            document.querySelectorAll("[data-totp-recovery-notice]").forEach(notice => { notice.hidden = true; });
            if (regenerating) {
                form.querySelector("button[value='start']")?.remove();
            }
            if (discarded) {
                if (regenerating) {
                    form.hidden = false;
                }
                error.textContent = regenerating ? error.dataset.regenerationDiscarded : error.dataset.discarded;
                error.hidden = false;
                return;
            }
            if (enrolling || activating) {
                section.setAttribute("data-totp-enrolled", "");
            }
            if (regenerating) {
                section.setAttribute("data-totp-regenerated", "");
            }
            const reveal = section.querySelector("[data-totp-issued-codes]");
            const list = reveal.querySelector("[data-totp-code-list]");
            const disableAcknowledgement = panel?.querySelector("[data-totp-disable] [name='confirmDisable']");
            if (disableAcknowledgement) {
                disableAcknowledgement.checked = false;
            }
            reveal.querySelector("[data-totp-copy-status]").textContent = "";
            for (const code of codes) {
                const item = document.createElement("li");
                const value = document.createElement("code");
                value.textContent = code;
                item.append(value);
                list.append(item);
            }
            signIn.hidden = true;
            section.setAttribute("data-totp-unsaved-codes", "");
            const heading = reveal.querySelector("[data-totp-issued-heading]");
            const confirmation = reveal.querySelector("[data-totp-confirmation]");
            if (confirmation) {
                section.querySelectorAll("[data-totp-setup-copy]").forEach(copy => { copy.hidden = true; });
                section.setAttribute("aria-labelledby", heading.id);
            }
            reveal.hidden = false;
            heading.focus();
            if (confirmation) {
                readActiveTotpSecurity(panel, function () {
                    if (reveal.isConnected && !reveal.hidden) {
                        confirmation.textContent = confirmation.dataset.totpConfirmation;
                    }
                });
            }
        };
        const complete = function (result, transportFailure) {
            try {
                receive(result, transportFailure);
            } finally {
                syncTotpWriteControls(panel);
                syncTotpUnloadGuard();
            }
        };
        if (regenerating) {
            requestTotpVerification(opts, origin, origin.dataset.confirm, (result, cancelled) => {
                if (cancelled) {
                    resetTotpManagement(form);
                    syncTotpWriteControls(panel);
                    syncTotpUnloadGuard();
                    return;
                }
                complete(result);
            });
        } else {
            sysPassApp.requests.getActionCall(opts, complete, () => complete(null, true));
        }
    };

    const requestTotpVerification = function (opts, origin, confirmationText, finish) {
        const regenerating = opts.data.action === "regenerate";
        const action = regenerating ? "regenerate" : "disable";
        let dialog;
        let viewObserver;
        let pending = false;
        let completed = false;
        let detached = false;
        let ticket;
        const closeDialog = function () {
            viewObserver?.disconnect();
            if (regenerating) {
                window.removeEventListener("pagehide", dismissForPageHide);
            }
            if (dialog) {
                dialog.querySelector("form").reset();
                dialog.remove();
                dialog = null;
                if (origin.isConnected) {
                    origin.focus();
                }
            }
        };
        const complete = function (result, cancelled = false) {
            completed = true;
            closeDialog();
            finish(result, cancelled);
        };
        const dismissForPageHide = function () {
            detached = true;
            if (pending) {
                closeDialog();
            } else {
                complete(null, true);
            }
        };
        const receive = function (result) {
            if (completed) {
                return;
            }
            if (detached) {
                if (regenerating && origin.isConnected) {
                    complete(result);
                    return;
                }
                const disabled = result?.status === 0 && result.data?.authenticatorDisabled;
                complete(result, !disabled);
                return;
            }
            if (!origin.isConnected || !result?.data?.[action + "CredentialsRequired"]) {
                complete(result);
                return;
            }
            if (regenerating && discardedTotpReveals.has(origin.form)) {
                complete(null, true);
                return;
            }
            ticket = result.data[action + "Ticket"];
            if (!dialog) {
                const template = document.querySelector("#totp-disable-dialog");
                if (!template || document.querySelector("[data-totp-disable-dialog]")) {
                    complete(result);
                    return;
                }
                dialog = template.content.firstElementChild.cloneNode(true);
                dialog.setAttribute("data-totp-disable-dialog", "");
                const form = dialog.querySelector("form");
                const password = form.querySelector("[data-totp-password]");
                const code = form.querySelector("[data-totp-code]");
                const cancel = form.querySelector("[data-totp-cancel]");
                const submit = form.querySelector("button[type='submit']");
                if (regenerating) {
                    dialog.querySelector("header").textContent = origin.dataset.verificationTitle;
                    submit.textContent = origin.dataset.confirmLabel;
                    submit.classList.replace("sp-btn-destructive", "sp-btn-primary");
                    form.dataset.pending = origin.dataset.verificationPending;
                }
                if (confirmationText) {
                    dialog.querySelector("[data-totp-target]").textContent = confirmationText;
                }
                const dismiss = function (event) {
                    event.preventDefault();
                    if (!pending) {
                        complete(null, true);
                    }
                };
                cancel.addEventListener("click", dismiss);
                dialog.addEventListener("cancel", dismiss);
                dialog.addEventListener("keydown", function (event) {
                    if (event.key !== "Tab") {
                        return;
                    }
                    const last = submit.disabled ? code : submit;
                    if (event.shiftKey && event.target === password) {
                        event.preventDefault();
                        last.focus();
                    } else if (!event.shiftKey && event.target === last) {
                        event.preventDefault();
                        password.focus();
                    }
                });
                form.addEventListener("submit", function (event) {
                    event.preventDefault();
                    if (pending) {
                        return;
                    }
                    if (!origin.isConnected) {
                        complete(null, true);
                        return;
                    }
                    pending = submit.disabled = cancel.disabled = true;
                    dialog.querySelector("[data-totp-instructions]").textContent = form.dataset.pending;
                    const request = Object.create(opts);
                    request.data = {...opts.data, [action + "Ticket"]: ticket, [action + "Password"]: password.value, totpCode: code.value};
                    form.reset();
                    try {
                        sysPassApp.requests.getActionCall(request, receive, receive);
                    } finally {
                        delete request.data[action + "Password"];
                        delete request.data.totpCode;
                    }
                });
                document.body.append(dialog);
                viewObserver = new MutationObserver(function () {
                    if (!origin.isConnected) {
                        detached = true;
                        if (pending) {
                            closeDialog();
                        } else {
                            complete(null, true);
                        }
                    }
                });
                viewObserver.observe(document.body, {childList: true, subtree: true});
                if (regenerating) {
                    window.addEventListener("pagehide", dismissForPageHide);
                }
                if (typeof dialog.showModal === "function") {
                    dialog.showModal();
                } else {
                    dialog.setAttribute("open", "");
                }
            }
            pending = false;
            dialog.querySelector("button[type='submit']").disabled = false;
            dialog.querySelector("[data-totp-cancel]").disabled = false;
            dialog.querySelector("[data-totp-instructions]").textContent = result.description;
            dialog.querySelector("[data-totp-password]").focus();
        };
        sysPassApp.requests.getActionCall(opts, receive, receive);
    };

    const disableOwnTotp = function (form) {
        const error = form.querySelector("[data-totp-disable-error]");
        const trigger = form.querySelector("button[type='submit']");
        error.hidden = true;
        const opts = sysPassApp.requests.getRequestOpts();
        opts.url = new URL(form.getAttribute("action"), document.baseURI).href;
        opts.method = "post";
        opts.useLoading = false;
        opts.data = Object.fromEntries(new FormData(form));
        opts.data.action = "disable";
        opts.timeout = 15000;
        const finish = function (result, cancelled) {
            trigger.removeAttribute("aria-disabled");
            resetTotpManagement(form);
            if (cancelled) {
                return;
            }
            if (result?.status === 0 && result.data?.authenticatorDisabled && result.data?.url) {
                clearTotpOnSessionEnd();
                window.location.assign(result.data.url);
            } else if (form.isConnected) {
                error.textContent = typeof result?.description === "string" ? result.description : form.dataset.failure;
                error.hidden = false;
                error.focus();
            }
        };
        requestTotpVerification(opts, trigger, "", finish);
    };

    const updateUserTotp = function (button) {
        const controls = button.closest("[data-totp-controls]");
        const row = controls.closest("tr");
        const panel = row.closest("[role='tabpanel']");
        const targetId = row.dataset.itemId;
        if (userTotpWrites.has(targetId)) {
            return;
        }

        const trigger = row.querySelector("[data-totp-trigger]");
        const form = panel.querySelector("#frmSearchUser");
        const progress = panel.querySelector("[data-totp-progress]");
        const action = button.dataset.totpAction;
        const login = controls.dataset.login;
        const noticeOptions = {escapeHtml: true};
        if (window.matchMedia("(prefers-reduced-motion: reduce)").matches) {
            Object.assign(noticeOptions, {showDuration: 0, hideDuration: 0});
        }
        const confirm = function () {
            if (userTotpWrites.has(targetId)) {
                return;
            }
            if (!row.isConnected) {
                sysPassApp.msg.error(controls.dataset.failure, noticeOptions);
                if (form.isConnected && !panel.hidden) {
                    (panel.querySelector(`tr[data-item-id="${CSS.escape(targetId)}"] [data-totp-trigger]`)
                        || form.querySelector('input[type="text"]'))?.focus();
                }
                return;
            }

            userTotpWrites.set(targetId, panel);
            trigger.setAttribute("aria-disabled", "true");
            progress.textContent = trigger.dataset.pending;

            const userTotpActions = {
                "disable-user": { successProperty: "authenticatorDisabled", confirmField: "confirmDisable", markPending: false },
                "reset-user": { successProperty: "resetPending", confirmField: "confirmReset", markPending: true },
                "require-user": { successProperty: "enrollmentRequired", confirmField: "confirmRequire", markPending: true },
                "revoke-codes": { successProperty: "codesRevoked", confirmField: "confirmReset", markPending: false }
            };
            const actionMeta = userTotpActions[action] || userTotpActions["revoke-codes"];

            const finish = function (result, cancelled = false) {
                userTotpWrites.delete(targetId);
                trigger.removeAttribute("aria-disabled");
                if (!Array.from(userTotpWrites.values()).includes(panel)) {
                    progress.textContent = "";
                }
                if (cancelled === true) {
                    return;
                }

                const disabled = action === "disable-user";
                if (result?.status !== 0 || !result.data?.[actionMeta.successProperty]) {
                    const message = typeof result?.description === "string" && result.description;
                    sysPassApp.msg.error(message || controls.dataset.failure, noticeOptions);
                    return;
                }

                sysPassApp.msg.ok(button.dataset.success, noticeOptions);
                if (form.isConnected) {
                    if (actionMeta.markPending) {
                        const currentRow = panel.querySelector(`tr[data-item-id="${CSS.escape(targetId)}"]`);
                        const currentControls = currentRow?.querySelector("[data-totp-controls]");
                        if (currentControls?.dataset.login === login) {
                            const currentTrigger = currentRow.querySelector("[data-totp-trigger]");
                            const status = currentRow.querySelector("[data-totp-status]");
                            status.className = "sp-totp-status sp-totp-status--pending";
                            status.textContent = currentControls.dataset.setupPending;
                            if (document.activeElement === currentTrigger || currentControls.contains(document.activeElement)) {
                                status.focus();
                            }
                            currentTrigger.remove();
                            currentControls.remove();
                        }
                    }
                    sysPassApp.actions.appMgmt.refreshUserSearch(form);
                } else if (disabled) {
                    const currentForm = document.getElementById("frmSearchUser");
                    if (currentForm) {
                        sysPassApp.actions.appMgmt.refreshUserSearch(currentForm);
                    }
                }
            };

            const opts = sysPassApp.requests.getRequestOpts();
            opts.url = sysPassApp.util.getUrl(sysPassApp.actions.ajaxUrl.entrypoint, {
                r: "login/recovery",
                isAjax: 1
            });
            opts.method = "post";
            opts.useLoading = false;
            opts.timeout = 15000;
            opts.data = {
                action,
                csrf: action === "disable-user" ? controls.dataset.disableCsrf : controls.dataset.csrf,
                targetId,
                verifiedLogin: login,
                [actionMeta.confirmField]: "yes"
            };
            if (action === "disable-user") {
                requestTotpVerification(opts, trigger, button.dataset.confirm, finish);
            } else {
                sysPassApp.requests.getActionCall(opts, finish, finish);
            }
        };

        if (controls.hidePopover && controls.matches(":popover-open")) {
            controls.hidePopover();
            trigger.focus();
        }
        if (typeof HTMLDialogElement === "undefined" || !HTMLDialogElement.prototype.showModal) {
            if (window.confirm(button.dataset.confirm)) {
                confirm();
            }
            return;
        }

        mdlDialog().show({
            confirmation: true,
            title: button.textContent.trim(),
            text: button.dataset.confirm,
            negative: {title: controls.dataset.cancel},
            positive: {title: button.dataset.confirmLabel, onClick: confirm}
        });
    };

    const HELP_MARGIN = 12;
    const HELP_GAP = 6;
    let activeHelp = null;
    let bodyHooksBound = false;

    const closeHelp = function (restoreFocus = false) {
        if (!activeHelp) {
            return;
        }

        const {trigger, popover, observer, intersection} = activeHelp;
        activeHelp = null;
        const focusWasInside = popover.contains(document.activeElement);
        observer?.disconnect();
        intersection?.disconnect();
        if (popover.hidePopover && popover.matches(":popover-open")) {
            popover.hidePopover();
        }
        popover.hidden = true;
        trigger.setAttribute("aria-expanded", "false");
        if (restoreFocus && focusWasInside && trigger.isConnected) {
            trigger.focus();
        }
    };

    const helpAnchorIsVisible = function ({trigger, popover}) {
        return trigger.isConnected && popover.isConnected && trigger.getClientRects().length > 0;
    };

    const positionHelp = function (event) {
        if (!activeHelp || activeHelp.popover.contains(event?.target ?? null)) {
            return;
        }
        if (!helpAnchorIsVisible(activeHelp)) {
            closeHelp();
            return;
        }

        const {trigger, popover} = activeHelp;
        const viewport = window.visualViewport;
        const leftEdge = viewport?.offsetLeft ?? 0;
        const topEdge = viewport?.offsetTop ?? 0;
        const rightEdge = leftEdge + (viewport?.width ?? document.documentElement.clientWidth);
        const bottomEdge = topEdge + (viewport?.height ?? document.documentElement.clientHeight);
        const anchor = trigger.getBoundingClientRect();
        if (anchor.right <= leftEdge || anchor.left >= rightEdge
            || anchor.bottom <= topEdge || anchor.top >= bottomEdge) {
            closeHelp();
            return;
        }

        const zoom = popover.currentCSSZoom || 1;
        popover.style.maxWidth = Math.max(0, (rightEdge - leftEdge - 2 * HELP_MARGIN) / zoom) + "px";
        popover.style.maxHeight = "";
        const size = popover.getBoundingClientRect();
        const spaceBelow = bottomEdge - HELP_MARGIN - anchor.bottom - HELP_GAP;
        const spaceAbove = anchor.top - HELP_GAP - topEdge - HELP_MARGIN;
        const below = size.height <= spaceBelow || spaceBelow >= spaceAbove;
        const space = below ? spaceBelow : spaceAbove;
        if (space <= 0) {
            closeHelp();
            return;
        }

        const height = Math.min(size.height, space);
        popover.style.maxHeight = height / zoom + "px";
        const left = Math.max(leftEdge + HELP_MARGIN, Math.min(anchor.left, rightEdge - HELP_MARGIN - size.width));
        const top = below ? anchor.bottom + HELP_GAP : anchor.top - HELP_GAP - height;
        popover.style.left = left / zoom + "px";
        popover.style.top = top / zoom + "px";
        if (popover.scrollHeight > popover.clientHeight) {
            popover.setAttribute("tabindex", "0");
        } else if (document.activeElement !== popover) {
            popover.setAttribute("tabindex", "-1");
        }
    };

    const toggleHelp = function (trigger) {
        const wasOpen = activeHelp?.trigger === trigger;
        closeHelp();
        if (wasOpen) {
            return;
        }

        const popover = trigger.closest(".sp-help")?.querySelector("[data-help-popover]");
        if (!popover || popover.id !== trigger.getAttribute("aria-controls")) {
            return;
        }

        popover.hidden = false;
        popover.showPopover?.();
        trigger.setAttribute("aria-expanded", "true");
        const help = {trigger, popover};
        activeHelp = help;

        help.observer = new MutationObserver((records) => {
            if (activeHelp === help && records.some(record => record.target !== popover || record.attributeName !== "style")) {
                positionHelp();
            }
        });
        help.observer.observe(document.body, {
            subtree: true,
            childList: true,
            characterData: true,
            attributes: true,
            attributeFilter: ["hidden", "class", "open", "style"]
        });
        help.intersection = new IntersectionObserver(([entry]) => {
            if (activeHelp === help && !entry.isIntersecting) {
                closeHelp();
            }
        });
        help.intersection.observe(trigger);
        positionHelp();
    };

    const bindHelp = function () {
        let dismissingWithEscape = false;
        let pointerStartedInHelp = false;
        const dismissOutside = function ({target}) {
            if (activeHelp && !activeHelp.trigger.contains(target) && !activeHelp.popover.contains(target)) {
                closeHelp();
            }
        };
        document.addEventListener("pointerdown", ({target}) => {
            pointerStartedInHelp = Boolean(activeHelp?.popover.contains(target));
        }, true);
        document.addEventListener("pointercancel", () => { pointerStartedInHelp = false; }, true);
        document.addEventListener("click", (event) => {
            pointerStartedInHelp = false;
            const trigger = event.target.closest?.("[data-help-trigger]");
            if (trigger) {
                toggleHelp(trigger);
            } else {
                dismissOutside(event);
            }
        }, true);
        document.addEventListener("focusin", (event) => {
            if (!pointerStartedInHelp) {
                dismissOutside(event);
            }
        }, true);
        document.addEventListener("keydown", (event) => {
            pointerStartedInHelp = false;
            if (event.key === "Escape" && (activeHelp || dismissingWithEscape)) {
                dismissingWithEscape = true;
                event.preventDefault();
                event.stopImmediatePropagation();
                closeHelp(true);
            }
        }, true);
        document.addEventListener("keyup", (event) => {
            // Magnific Popup listens for Escape on keyup.
            if (event.key === "Escape" && dismissingWithEscape) {
                dismissingWithEscape = false;
                event.stopImmediatePropagation();
                event.preventDefault();
            }
        }, true);
        document.addEventListener("scroll", positionHelp, true);
        window.addEventListener?.("blur", () => { dismissingWithEscape = false; });
        window.addEventListener?.("resize", () => positionHelp());
        window.visualViewport?.addEventListener("resize", () => positionHelp());
        window.visualViewport?.addEventListener("scroll", () => positionHelp());
    };

    const bodyHooks = function () {
        if (bodyHooksBound) {
            return;
        }
        bodyHooksBound = true;
        log.info("bodyHooks");

        const $body = $("body");
        if (typeof window !== "undefined") {
            $(window).on("pagehide", function () {
                document.querySelectorAll("[data-totp-recovery-codes]").forEach(clearTotpRecovery);
                closeHelp();
            });
        }
        if (typeof CSS !== "undefined" && CSS.supports("selector(:popover-open)")) {
            $body[0].addEventListener("scroll", ({target}) => {
                if (target.matches(".sp-table-scroll")) {
                    target.querySelector("[data-totp-controls]:popover-open")?.hidePopover();
                }
            }, true);
        }

        if (typeof document !== "undefined" && document.addEventListener) {
            bindHelp();
        }

        $body.on("click", "[data-tab-set] > [data-tab-list] > [role='tab']", function (e) {
            e.preventDefault();
            selectTab(this);
        }).on("keydown", "[data-tab-set] > [data-tab-list] > [role='tab']", function (e) {
            const tabs = Array.from(this.parentElement.children);
            const index = tabs.indexOf(this);
            const destinations = {
                ArrowLeft: (index + tabs.length - 1) % tabs.length,
                ArrowRight: (index + 1) % tabs.length,
                Home: 0,
                End: tabs.length - 1,
                " ": index,
                Enter: index
            };
            if (Object.hasOwn(destinations, e.key)) {
                e.preventDefault();
                selectTab(tabs[destinations[e.key]]);
            }
        }).on("click", "[data-totp-trigger][aria-disabled='true']", function (e) {
            e.preventDefault();
        }).on("click", "[data-totp-action]", function () {
            updateUserTotp(this);
        }).on("click", "[data-totp-copy-codes]", async function () {
            const reveal = this.closest("[data-totp-issued-codes]");
            const list = reveal.querySelector("[data-totp-code-list]");
            const firstItem = list.firstElementChild;
            if (reveal.hidden || !firstItem) {
                return;
            }
            const status = reveal.querySelector("[data-totp-copy-status]");
            status.textContent = "";
            let message;
            try {
                const codes = Array.from(list.querySelectorAll("code"), code => code.textContent);
                await window.navigator.clipboard.writeText(codes.join("\n"));
                message = this.dataset.copied;
            } catch {
                message = this.dataset.copyFailed;
            }
            if (list.firstElementChild === firstItem) {
                status.textContent = message;
            }
        }).on("click", "[data-totp-codes-done]", function () {
            const section = this.closest("[data-totp-recovery-codes]");
            const regenerated = section.hasAttribute("data-totp-regenerated");
            clearTotpRecovery(section);
            if (section.hasAttribute("data-totp-enrolled")) {
                refreshTotpSecurity(section, true);
            } else if (regenerated) {
                section.querySelector("button[value='regenerate']").focus();
            } else {
                section.querySelector("[data-totp-sign-in] a").focus();
            }
        }).on("click", "[data-totp-security-refresh]", function () {
            refreshTotpSecurity(this.closest("[data-totp-recovery-codes]"), true);
        }).on("click", "[data-totp-setup-cancel]", function () {
            const form = this.form;
            if (!form.hasAttribute("data-totp-pending")) {
                clearTotpSetup(form);
                form.closest("[data-totp-recovery-codes]").querySelector("[data-totp-recovery-error]").hidden = true;
                (form.elements.enrollPassword || form.querySelector("button[value='start']")).focus();
            }
        }).on("keydown", "[data-totp-enrollment] [name='enrollPassword']", function (e) {
            if (e.key === "Enter" && !e.originalEvent?.isComposing) {
                e.preventDefault();
                this.form.requestSubmit(this.form.querySelector("button[value='enroll-start'], button[value='activate']"));
            }
        }).on("submit", "[data-totp-management]", function (e) {
            const recovery = this.closest?.("[data-totp-recovery-codes]");
            const panel = recovery?.closest?.("[role='tabpanel']");
            if (this.hasAttribute("data-totp-pending") || panel?.querySelector(totpWriteLockSelector)) {
                e.preventDefault();
                return;
            }
            const submitter = e.originalEvent?.submitter;
            const confirmation = submitter?.dataset.confirm;
            if (confirmation && !confirmedTotpForms.has(this)) {
                if (typeof HTMLDialogElement !== "undefined" && HTMLDialogElement.prototype.showModal
                    && typeof mdlDialog === "function" && typeof this.requestSubmit === "function") {
                    e.preventDefault();
                    const id = "totp-regenerate-confirmation";
                    if (document.querySelector("#" + id + "[open]")) {
                        return;
                    }
                    submitter.focus();
                    mdlDialog().show({
                        id,
                        confirmation: true,
                        title: submitter.dataset.confirmTitle,
                        text: confirmation,
                        negative: {title: submitter.dataset.cancel},
                        positive: {title: submitter.dataset.confirmLabel, onClick: () => {
                            if (!this.isConnected || submitter.form !== this) {
                                return;
                            }
                            confirmedTotpForms.add(this);
                            try {
                                this.requestSubmit(submitter);
                            } finally {
                                confirmedTotpForms.delete(this);
                            }
                        }}
                    });
                    return;
                }
                if (!window.confirm(confirmation)) {
                    e.preventDefault();
                    return;
                }
            }
            this.querySelector("[data-totp-progress]").textContent = this.dataset.pending;
            this.setAttribute("data-totp-pending", "");
            this.querySelectorAll("button[type='submit'], [data-totp-setup-cancel]")
                .forEach(button => button.setAttribute("aria-disabled", "true"));
            if (this.hasAttribute("data-totp-disable")) {
                e.preventDefault();
                disableOwnTotp(this);
                return;
            }
            if (["regenerate", "start", "confirm", "enroll-start", "enroll-confirm", "activate"].includes(submitter?.value)
                && recovery
            ) {
                e.preventDefault();
                submitTotpRecovery(this, submitter);
                return;
            }
            $(window).one("pageshow", () => resetTotpManagement(this));
        }).on("click", "button.btn-action[data-onclick][type='button']" +
            ",li.btn-action[data-onclick]" +
            ",span.btn-action[data-onclick]" +
            ",i.btn-action[data-onclick]" +
            ",a.btn-action[data-onclick]" +
            ",.btn-action-pager[data-onclick]", function () {
            if (this.hasAttribute("data-totp-recovery-action")) {
                const heading = activeRecoveryHeading();
                if (heading) {
                    // Reloading Settings would run the departure guard and clear replacement setup.
                    const section = heading.closest("[data-totp-recovery-codes]");
                    const target = section.querySelector("[data-totp-setup]:not([hidden]) h4") ?? heading;
                    target.focus({preventScroll: true});
                    target.scrollIntoView({block: "center"});
                    return;
                }
            }
            handleActionButton($(this));
        }).on("click", ".btn-back", function () {
            if (!allowTotpDeparture()) {
                return;
            }
            const $accountPage = $(this).closest?.(".sp-account-page");
            const $editPassForm = $accountPage?.find("#frmEditPass[data-item-id]");
            const editPassAccountId = $editPassForm?.length ? $editPassForm.attr("data-item-id") : null;
            const $copyForm = $accountPage?.find("#frmAccount[data-copy-source-id]");
            const copySourceId = $copyForm?.length ? $copyForm.attr("data-copy-source-id") : null;
            const focusEditPass = editPassAccountId ? () => {
                const launcher = Array.from(document.querySelectorAll(
                    '#content .sp-account-page .item-actions [data-onclick="account/editPass"]'
                )).find(button => button.dataset.itemId === editPassAccountId);
                launcher?.focus();
                return document.activeElement === launcher;
            } : undefined;
            const focusCopy = copySourceId ? () => {
                const launcher = Array.from(document.querySelectorAll(
                    '#content [data-onclick="account/copy"]'
                )).find(action => action.dataset.itemId === copySourceId);
                const menu = launcher?.closest(".mdl-menu");
                const opener = menu && document.getElementById(menu.getAttribute("for"));
                if (!opener) {
                    launcher?.focus();
                    return Boolean(launcher && document.activeElement === launcher);
                }

                opener.focus();
                // Let the fragment's theme update upgrade the menu before opening it.
                window.requestAnimationFrame(() => {
                    if (document.activeElement !== opener || !launcher.isConnected) {
                        return;
                    }
                    if (!menu.parentElement.classList.contains("is-visible")) {
                        opener.click();
                    }
                    window.requestAnimationFrame(() => {
                        if (document.activeElement === opener && launcher.isConnected) {
                            launcher.focus();
                        }
                    });
                });
                return document.activeElement === opener;
            } : undefined;

            const requests = sysPassApp.requests;
            const history = requests.history;
            const entries = history.get();
            const current = entries[entries.length - 1];
            const previous = entries[entries.length - 2];
            if (previous) {
                log.info("back");

                const opts = Object.assign(requests.getRequestOpts(), previous, {
                    data: previous.omitActionToken ? previous.data : {...previous.data, sk: sysPassApp.sk.get()},
                    addHistory: false,
                    beforeApply: function () {
                        const latest = history.get();
                        return latest[latest.length - 1] === current
                            && latest[latest.length - 2] === previous
                            && (typeof previous.beforeApply !== "function" || previous.beforeApply());
                    },
                });
                requests.getActionCall(opts, function (response) {
                    history.del();
                    previous.callback(response);
                    if (focusCopy?.() || focusEditPass?.()) {
                        opts.preserveFocus = true;
                    }
                });
            } else {
                if (copySourceId) {
                    sysPassApp.actions.getContent(
                        {r: ["account/view", copySourceId]}, "account", {afterRender: focusCopy}
                    );
                } else if (editPassAccountId) {
                    if (sysPassApp.actions && typeof sysPassApp.actions.getContent === 'function') {
                        sysPassApp.actions.getContent(
                            {r: ["account/view", editPassAccountId]}, "account", {afterRender: focusEditPass}
                        );
                    } else {
                        window.location.assign(window.location.pathname + "?r=account/view/" + encodeURIComponent(editPassAccountId));
                    }
                } else if ($accountPage.find('#frmAccount[data-action-route="account/saveCreate"]').length > 0) {
                    // A directly loaded create page has no in-app navigation history.
                    window.location.assign(window.location.pathname);
                }
            }
        }).on("submit", ".form-action", function (e) {
            e.preventDefault();

            handleFormAction($(this));
        }).on("reset", ".form-action", function (e) {
            e.preventDefault();

            log.info("reset");

            const $this = $(this);

            $this.find("input:text, input:password, input:file, textarea").val("").parent("div").removeClass("is-dirty");
            $this.find("input:radio, input:checkbox").prop("checked", false).prop("selected", false);
            $this.find("label.mdl-switch").each(function () {
                if (this.MaterialSwitch && typeof this.MaterialSwitch.off === "function") {
                    this.MaterialSwitch.off();
                }
                $(this).removeClass("is-checked");
            });
            $this.find("input[name='start'], input[name='skey'], input[name='sorder']").val(0);

            $this.find("select").each(function () {
                $(this)[0].selectize.clear(true);
            });

            $this.submit();
        }).on("click", ".btn-popup-close", function (e) {
            $.magnificPopup.close();
        }).on("theme:update", function (event, preserveFocus) {
            log.debug("on:theme:update");

            if (preserveFocus) {
                return;
            }

            const $box = $("#box-popup");

            if ($box.length > 0) {
                sysPassApp.util.focus($box);
            } else if (!document.activeElement?.matches("#search-selected-tags .sp-selected-tag, #btn-filters")) {
                sysPassApp.util.focus($(this));
            }
        });
    };

    /**
     * Triggers que se ejecutan en determinadas vistas
     */
    const views = {
        main: function ($obj) {
            log.info("views:main");

            const recoveryMessage = document.querySelector("[data-totp-recovery-message]");
            if (recoveryMessage) {
                const status = recoveryMessage.closest("[data-totp-recovery-notice]").querySelector("[role='status']");
                // Let the empty live region render before announcing the server-rendered guidance.
                requestAnimationFrame(() => requestAnimationFrame(() => {
                    if (status.isConnected && !status.closest("[hidden]") && !status.textContent) {
                        status.textContent = recoveryMessage.innerText;
                    }
                }));
            }

            if (!clipboard.isSupported()) {
                sysPassApp.msg.info(sysPassApp.config.LANG[65]);
            }

            $(".btn-menu").click(function () {
                const $this = $(this);

                if ($this.attr("data-history-reset") === "1") {
                    if (!allowTotpDeparture()) {
                        return;
                    }
                    sysPassApp.requests.history.reset();
                }

                sysPassApp.actions.getContent({r: $this.data("route")}, $this.data("view"));
            });


            sysPassApp.actions.notification.getActive();

            if (sysPassApp.config.STATUS.CHECK_NOTIFICATIONS) {
                setInterval(function () {
                    sysPassApp.actions.notification.getActive();
                }, 120000);
            }

            if ($obj.data("upgraded") === 0) {
                sysPassApp.actions.getContent({r: "account/index"}, "search");
            } else {
                const $content = $("#content");
                const page = $content.data('page');

                views.common($content);

                if (page !== "" && typeof views[page] === "function") {
                    views[page]();
                }
            }

            if (sysPassApp.config.STATUS.CHECK_UPDATES === true) {
                sysPassApp.actions.main.getUpdates();
            }

            if (sysPassApp.config.STATUS.CHECK_NOTICES === true) {
                sysPassApp.actions.main.getNotices();
            }

            if (typeof sysPassApp.theme.viewsTriggers.main === "function") {
                sysPassApp.theme.viewsTriggers.main();
            }
        },
        search: function () {
            log.info("views:search");

            const $frmSearch = $("#frmSearch");

            if ($frmSearch.length === 0) {
                return;
            }

            // $frmSearch.find("input[name='search']")
            //     .on("keyup", function (e) {
            //         e.preventDefault();
            //
            //         if (e.key === "Enter"
            //             || e.which === 13
            //         ) {
            //             $frmSearch.submit();
            //         }
            //     });

            $frmSearch.find("select, #rpp")
                .on("change", function () {
                    $frmSearch.submit();
                });

            $frmSearch.find("button.btn-clear")
                .on("click", function (e) {
                    e.preventDefault();

                    $frmSearch.find("input[name=\"searchfav\"]").val(0);
                    $frmSearch.find("input[name=\"gsearch\"]").val(0);

                    $frmSearch[0].reset();
                });

            $("#globalSearch").click(function () {
                    const val = $(this).prop("checked") == true ? 1 : 0;

                    $frmSearch.find("input[name='gsearch']").val(val);
                    $frmSearch.submit();
                }
            );

            if (typeof sysPassApp.theme.viewsTriggers.search === "function") {
                sysPassApp.theme.viewsTriggers.search();
            }
        },
        login: function () {
            log.info("views:login");

            const $frmLogin = $("#frmLogin");
            const navigation = performance.getEntriesByType("navigation")[0];
            // A protected page can redirect here after Back or a cache revalidation.
            const redirectedHistoryNavigation = navigation && navigation.redirectCount > 0
                && (navigation.type === "back_forward" || navigation.type === "reload");

            if (sysPassApp.config.AUTH.AUTHBASIC_AUTOLOGIN
                && $frmLogin.find("input[name='loggedOut']").val() === "0"
                && !redirectedHistoryNavigation
            ) {
                log.info("views:login:autologin");

                sysPassApp.msg.info(sysPassApp.config.LANG[66]);

                sysPassApp.actions.main.login($frmLogin);
            }
        },
        userpassreset: function () {
            log.info("views:userpassreset");

            const $form = $("#frmUserPassReset");

            sysPassApp.theme.passwordDetect($form);
        },
        footer: function () {
            log.info("views:footer");
        },
        common: function ($container) {
            log.info("views:common");

            syncRecoveryAction();
            closeHelp();
            selectDetect($container);
            initAccessibleSwitches($container);

            const $sk = $container.find(":input[name='sk']");

            if (typeof sysPassApp.theme.viewsTriggers.common === "function") {
                sysPassApp.theme.viewsTriggers.common($container);
            }

            initializeTags($container);

            sysPassApp.triggers.updateFormHash($container);
            sysPassApp.actions?.initAppearanceSaveForms?.($container);
        },
        datatabs: function () {
            log.info("views:datatabs");

            $(".datagrid-action-search>form").each(function () {
                const $this = $(this);

                $this.find("button.btn-clear").on("click", function (e) {
                    e.preventDefault();

                    $this.trigger("reset");
                });
            });
        },
        config: function () {
            log.info("views:config");

            const $dropFiles = $("#drop-import-files");

            if ($dropFiles.length > 0 && !$dropFiles.data("import-bound")) {
                $dropFiles.data("import-bound", true);
                const upload = sysPassApp.util.fileUpload($dropFiles, true);
                const $workflow = $dropFiles.closest(".sp-config-import");
                const $user = $workflow.find("#import_defaultuser");
                const $group = $workflow.find("#import_defaultgroup");
                const $start = $workflow.find("#start-import");
                const $pickerLabel = $dropFiles.find("[data-import-picker-label]");
                const $selection = $workflow.find("#import-selection");
                const $results = $workflow.find("#import-results");
                const $progress = $workflow.find("#import-progress");
                let hasFiles = false;
                let busy = false;
                let batchHasError = false;

                const isConfigured = () => Boolean($user.val() && $group.val());
                const updateAction = () => {
                    $start.prop("disabled", busy || !hasFiles || !isConfigured());
                    $workflow.find("#import-assignment-required").prop("hidden", !hasFiles || isConfigured());
                };
                const addResult = (file, status, description, details = []) => {
                    const variant = {0: "success", 2: "warning"}[status] || "error";
                    const $result = $("<li>").addClass("sp-status-badge sp-status-badge--" + variant);
                    if (file) {
                        $("<strong>").text(file.name).appendTo($result);
                    }
                    $("<span>").text(description).appendTo($result);
                    details.filter(detail => typeof detail === "string")
                        .forEach(detail => $("<span>").text(detail).appendTo($result));
                    $results.append($result);
                };

                upload.clearFeedbackAction = () => $results.empty();
                upload.validationErrorAction = (file, message) => addResult(file, 1, message);
                upload.resultAction = (file, response) => {
                    const {status, description, data, messages} = response || {};
                    const confirmed = [0, 1, 2].includes(status)
                        && typeof description === "string" && description.trim() !== "";
                    const details = Array.isArray(messages) ? [...messages] : [];
                    if (typeof data === "string" && data.trim() !== "") {
                        details.push(data);
                    }
                    batchHasError ||= !confirmed || status === 1;
                    addResult(file, confirmed ? status : 1, confirmed ? description : $results.attr("data-unconfirmed"),
                        confirmed ? details : []);
                };
                upload.busyAction = function (pending) {
                    if (pending !== busy) {
                        busy = pending;
                        $progress.text(busy ? $progress.attr("data-pending") : "");
                        $dropFiles.prop("disabled", busy);
                        $start.toggleClass("is-loading", busy);
                        if (busy) {
                            batchHasError = false;
                            $start.attr("aria-busy", "true");
                        } else {
                            $start.removeAttr("aria-busy");
                        }
                        updateAction();
                        if (!busy && document.activeElement === $progress[0]) {
                            (batchHasError ? $results[0] : $dropFiles[0]).focus();
                        }
                    }
                };
                upload.selectionAction = function (files) {
                    hasFiles = files.length > 0;
                    $pickerLabel.text($pickerLabel.attr(hasFiles ? "data-replace" : "data-browse"));
                    $selection.empty();
                    for (const file of files) {
                        const size = new Intl.NumberFormat(undefined, {
                            style: "unit", unit: "byte", unitDisplay: "narrow", notation: "compact"
                        }).format(file.size);
                        $("<li>").text(file.name + " (" + size + ")").appendTo($selection);
                    }
                    updateAction();
                };
                $user.add($group).on("change", updateAction);
                $start.on("click", function () {
                    upload.start();
                    if (busy) {
                        $progress[0].focus();
                    }
                });

                upload.url = sysPassApp.util.getUrl(
                    sysPassApp.actions.ajaxUrl.entrypoint,
                    {r: $dropFiles.data("action-route")}
                );
                upload.allowedMime = sysPassApp.config.FILES.IMPORT_ALLOWED_MIME;
                upload.beforeSendAction = function () {
                    if (!isConfigured()) {
                        return false;
                    }
                    upload.setRequestData({
                        sk: sysPassApp.sk.get(),
                        csvDelimiter: $workflow.find("#csvDelimiter").val(),
                        importPwd: $workflow.find("#importPwd").val(),
                        importMasterPwd: $workflow.find("#importMasterPwd").val(),
                        import_defaultuser: $user.val(),
                        import_defaultgroup: $group.val()
                    });
                };
            }
        },
        account: function () {
            log.info("views:account");

            const form = $("[data-tab-set] > #frmAccount")[0];
            form?.addEventListener("invalid", event => {
                // Reveal only the first invalid field before the browser focuses it.
                if (event.target !== form.querySelector(":invalid")) {
                    return;
                }
                const panel = event.target.closest("[role='tabpanel']");
                if (panel?.hidden) {
                    form.parentElement.querySelector(`[role='tab'][aria-controls='${panel.id}']`)?.click();
                }
            }, true);

            const $publicLink = $("#actions.public-link");
            if ($publicLink.length > 0) {
                sysPassApp.theme.passwordDetect($publicLink);
            }

            const $listFiles = $("#list-account-files");

            if ($listFiles.length > 0) {
                sysPassApp.actions.account.listFiles($listFiles, true);
            }

            const $dropFiles = $("#drop-account-files");

            if ($dropFiles.length > 0) {
                const upload = sysPassApp.util.fileUpload($dropFiles);

                upload.url = sysPassApp.util.getUrl(
                    sysPassApp.actions.ajaxUrl.entrypoint,
                    {r: [$dropFiles.data("action-route"), $dropFiles.data("item-id")]}
                );
                upload.allowedMime = sysPassApp.config.FILES.ACCOUNT_ALLOWED_MIME;
                upload.requestDoneAction = function () {
                    sysPassApp.actions.account.listFiles($listFiles);
                };
            }

            const $selParentAccount = $("#parent_account_id");

            if ($selParentAccount.length > 0) {
                const $passwords = $selParentAccount.closest("#frmAccount")
                    .find('input[name="password"], input[name="password_repeat"]');
                const syncPasswordFields = function () {
                    const hasParent = $selParentAccount.val() > 0;
                    $passwords.prop({disabled: hasParent, required: !hasParent});
                };

                $selParentAccount.on("change", syncPasswordFields);
                sysPassApp.actions.items.get($selParentAccount, syncPasswordFields);
            }
        },
        install: function () {
            log.info("views:install");

            const $form = $("#frmInstall");

            sysPassApp.theme.passwordDetect($form);
            selectDetect($form);
        },
        upgrade: function () {
            log.info("views:upgrade");

            const $form = $("#frmUpgrade");
            const $feedback = $("#upgrade-feedback");
            const $submitBtn = $("#btnChange");
            const $key = $form.find("#key");
            const $chkConfirm = $form.find("#chkConfirm");

            const syncUpdateActionState = function () {
                if (!$submitBtn || $submitBtn.length === 0) {
                    return;
                }
                const formEl = $form[0];
                const isValid = formEl && typeof formEl.checkValidity === "function"
                    ? formEl.checkValidity()
                    : Boolean($key.val() && $chkConfirm[0] && $chkConfirm[0].checked);

                if (isValid) {
                    $submitBtn.removeAttr("aria-disabled");
                } else {
                    $submitBtn.attr("aria-disabled", "true");
                }
            };

            syncUpdateActionState();

            $key.on("input keyup change", function () {
                const $input = $(this);
                $input.removeAttr("aria-invalid");
                $input.parent().removeClass("is-invalid");
                $feedback.attr("hidden", "hidden");
                syncUpdateActionState();
            }).on("invalid", function () {
                const $input = $(this);
                $input.attr("aria-invalid", "true");
                $input.parent().addClass("is-invalid");
            });

            $chkConfirm.on("change", function () {
                const $input = $(this);
                $input.removeAttr("aria-invalid");
                $input.closest(".sp-upgrade-confirm").removeClass("is-invalid");
                $feedback.attr("hidden", "hidden");
                syncUpdateActionState();
            }).on("invalid", function () {
                const $input = $(this);
                $input.attr("aria-invalid", "true");
                $input.closest(".sp-upgrade-confirm").addClass("is-invalid");
            });
        }
    };

    const initializeTags = function ($container) {
        log.info("initializeTags");

        $container
            .find(".select-box-tags").selectize({
            persist: false,
            valueField: 'id',
            labelField: 'name',
            searchField: ['name'],
            plugins: ['remove_button'],
            onInitialize: function () {
                const $wrapper = $(this.$wrapper[0]);
                const $input = $(this.$input[0]);
                const value = this.getValue();

                if (value !== "") {
                    $input.attr("data-hash", sysPassApp.util.hash.md5(value.join()));
                }

                const currentItemId = $input.data("currentItemId");

                if (currentItemId !== undefined) {
                    this.removeOption(currentItemId, true);
                }

                const $selectBoxTagsNext = $input.siblings(".btn-add-select");

                if ($selectBoxTagsNext.length === 1) {
                    $wrapper.append($selectBoxTagsNext);
                }

                const $selectBoxIcon = $input.siblings(".select-icon");

                if ($selectBoxIcon.length === 1) {
                    $wrapper.prepend($selectBoxIcon);
                }
            },
            onChange: function () {
                const $input = $(this.$input[0]);

                // Calculates the current data hash and compares it against the orginal one.
                // It sets the data-updated attribute to the comparation result
                const updated = sysPassApp.util.hash.md5(this.getValue().join()) !== $input.data("hash");
                $input.attr("data-updated", updated);
            }
        });
    };

    /**
     * Actualizar el token de seguridad en los atributos de los botones y formularios
     *
     */
    const updateSk = function () {
        $("#content").find("[data-sk]").each(function () {
            log.info("updateSk");

            $(this).data("sk", sysPassApp.sk.get());
        });
    };

    /**
     * Actualizar el hash de los formularios de acción
     */
    const updateFormHash = function ($container) {
        log.info("updateFormHash");

        let $form;

        if ($container !== undefined) {
            $form = $container.find(".form-action[data-hash]");
        } else {
            $form = $(".form-action[data-hash]");
        }

        if ($form.length > 0) {
            $form.each(function () {
                const $this = $(this);

                $this.attr("data-hash", sysPassApp.util.hash.md5($this.serialize()));
            });
        }
    };

    return {
        views: views,
        selectDetect: selectDetect,
        updateSk: updateSk,
        updateFormHash: updateFormHash,
        allowTotpDeparture: allowTotpDeparture,
        clearTotpOnSessionEnd: clearTotpOnSessionEnd,
        bodyHooks: bodyHooks
    };
};
