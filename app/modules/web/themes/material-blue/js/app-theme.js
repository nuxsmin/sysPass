/*
 * sysPass
 *
 * @author nuxsmin
 * @link http://syspass.org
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

sysPass.Theme = function (log) {
    "use strict";

    const updateEvent = $.Event("theme:update");

    /**
     * Funciones a realizar en peticiones AJAX
     *
     * @type {{complete: ajax.complete}}
     */
    const ajax = {
        complete: function (preserveFocus) {
            log.info("ajax:complete");

            update(preserveFocus);
        }
    };

    /**
     * Mostrar/Ocultar el spinner de carga
     *
     * @type {{show: loading.show, hide: loading.hide}}
     */
    const loading = {
        elems: {
            $wrap: $("#wrap-loading"),
            $loading: $("#loading")
        },
        show: function (full) {
            if (full !== undefined && full === true) {
                loading.elems.$wrap.addClass("overlay-full");
            }

            loading.elems.$wrap.show();
            loading.elems.$loading.addClass("is-active");
        },
        hide: function () {
            loading.elems.$wrap.removeClass("overlay-full").hide();
            loading.elems.$loading.removeClass("is-active");
        },
        upgradeFull: function () {
            loading.elems.$wrap.addClass("overlay-full");
        }
    };

    // Función para generar claves aleatorias.
    const randomPassword = function ($target) {
        sysPassApp.util.password.random(function (password, level) {
            $target.attr("data-pass", password);

            // if ($target) {
            const $dstParent = $target.parent();
            let $targetR = $("#" + $target.attr("id") + "_repeat");

            if ($targetR.length === 0) {
                $targetR = $("#" + $target.attr("id") + "R");
            }

            sysPassApp.util.password.output(level, $target);

            // Actualizar los componentes de MDL
            const mdl = new MaterialTextfield();

            // Poner la clave en los input y actualizar MDL
            delete $target[0].dataset.encryptedPass;
            $target.removeAttr("data-length").removeAttr("aria-invalid").val(password);
            $dstParent
                .addClass(mdl.CssClasses_.IS_DIRTY)
                .removeClass(mdl.CssClasses_.IS_INVALID);

            // Poner la clave en el input de repetición y encriptarla
            if ($targetR.length > 0) {
                if ($targetR[0]) {
                    $targetR[0].dataset.pass = password;
                    if (typeof $targetR[0].setCustomValidity === "function") {
                        $targetR[0].setCustomValidity("");
                    }
                }
                $targetR.val(password)
                    .removeAttr("aria-invalid")
                    .parent()
                    .addClass(mdl.CssClasses_.IS_DIRTY)
                    .removeClass(mdl.CssClasses_.IS_INVALID);
                sysPassApp.encryptFormValue($targetR);
            }
        });
    };

    // Diálogo de configuración de complejidad de clave
    const complexityDialog = function () {

        const content =
            `<div id="box-complexity">
                <div>
                    <label class="mdl-checkbox mdl-js-checkbox mdl-js-ripple-effect" for="checkbox-chars">
                        <input type="checkbox" id="checkbox-chars" class="mdl-checkbox__input" name="checkbox-chars" checked/>
                        <span class="mdl-checkbox__label">${sysPassApp.config.LANG[63]}</span>
                    </label>
                    <label class="mdl-checkbox mdl-js-checkbox mdl-js-ripple-effect" for="checkbox-numbers">
                        <input type="checkbox" id="checkbox-numbers" class="mdl-checkbox__input" name="checkbox-numbers" checked/>
                        <span class="mdl-checkbox__label">${sysPassApp.config.LANG[35]}</span>
                    </label>
                    <label class="mdl-checkbox mdl-js-checkbox mdl-js-ripple-effect" for="checkbox-uppercase">
                        <input type="checkbox" id="checkbox-uppercase" class="mdl-checkbox__input" name="checkbox-uppercase"/>
                        <span class="mdl-checkbox__label">${sysPassApp.config.LANG[36]}</span>
                    </label>
                    <label class="mdl-checkbox mdl-js-checkbox mdl-js-ripple-effect" for="checkbox-symbols">
                        <input type="checkbox" id="checkbox-symbols" class="mdl-checkbox__input" name="checkbox-symbols"/>
                        <span class="mdl-checkbox__label">${sysPassApp.config.LANG[37]}</span>
                    </label>
                    <div class="mdl-textfield mdl-js-textfield mdl-textfield--floating-label">
                        <input class="mdl-textfield__input" type="number" pattern="[0-9]{1,3}" id="passlength" 
                        name="passlength" value="${sysPassApp.util.password.config.complexity.numlength}"
                        min="1" max="117"/>
                        <label class="mdl-textfield__label" for="passlength">${sysPassApp.config.LANG[38]}</label>
                    </div>
                </div>
            </div>
            <datalist id="defaultLength"><option value="8"><option value="12"><option value="16"><option value="32"><option value="64"></datalist>`;

        mdlDialog().show({
            title: sysPassApp.config.LANG[29],
            text: content,
            negative: {
                title: sysPassApp.config.LANG[44]
            },
            positive: {
                title: sysPassApp.config.LANG[43],
                onClick: function (e) {
                    e.preventDefault();

                    sysPassApp.util.password.config.complexity.chars = $("#checkbox-chars").is(":checked");
                    sysPassApp.util.password.config.complexity.numbers = $("#checkbox-numbers").is(":checked");
                    sysPassApp.util.password.config.complexity.uppercase = $("#checkbox-uppercase").is(":checked");
                    sysPassApp.util.password.config.complexity.symbols = $("#checkbox-symbols").is(":checked");
                    sysPassApp.util.password.config.complexity.numlength = parseInt($("#passlength").val());
                }
            },
            cancelable: true,
            contentStyle: {"max-width": "300px"},
            onLoaded: function () {
                $("#checkbox-chars").prop("checked", sysPassApp.util.password.config.complexity.chars);
                $("#checkbox-numbers").prop("checked", sysPassApp.util.password.config.complexity.numbers);
                $("#checkbox-uppercase").prop("checked", sysPassApp.util.password.config.complexity.uppercase);
                $("#checkbox-symbols").prop("checked", sysPassApp.util.password.config.complexity.symbols);
            }
        });
    };

    /**
     * Detectar los campos de clave y añadir funciones
     */
    const getPasswordLabels = function () {
        const lang = (typeof sysPassApp !== "undefined" && sysPassApp.config && sysPassApp.config.LANG) || {};
        return {
            show: lang[32] || "Show Password",
            hide: lang[76] || "Hide Password",
            copy: lang[34] || "Copy Password"
        };
    };

    const bindPasswordToggle = function ($input, $toggleBtn) {
        const labels = getPasswordLabels();
        const inputEl = $input[0];

        const hidePassword = function () {
            if ($input.attr("type") === "password") {
                return;
            }

            const plainVal = $input.val();
            const prevPass = inputEl.dataset.pass;
            const encryptedPass = inputEl.dataset.encryptedPass;

            inputEl.dataset.pass = plainVal;
            $input.attr("type", "password");

            if (encryptedPass !== undefined && plainVal === prevPass) {
                $input.val(encryptedPass);
                $input.attr("data-length", encryptedPass.length);
            } else {
                delete inputEl.dataset.encryptedPass;
                $input.removeAttr("data-length");

                if (plainVal !== ""
                    && typeof sysPassApp !== "undefined"
                    && sysPassApp.config
                    && sysPassApp.config.PKI
                    && sysPassApp.config.PKI.AVAILABLE
                    && !$input.hasClass("passwordfield__no-pki")
                    && typeof sysPassApp.encryptFormValue === "function"
                ) {
                    try {
                        sysPassApp.encryptFormValue($input);
                    } catch (err) {
                        log.error(err);
                    }
                }
            }

            $toggleBtn
                .attr("aria-pressed", "false")
                .attr("aria-label", labels.show)
                .attr("title", $toggleBtn.attr("data-level-msg") || labels.show);
            $toggleBtn.find("i.material-icons").text("visibility");
        };

        $toggleBtn.on("click", function () {
            if ($input.attr("type") === "password") {
                const val = $input.val();
                const encryptedLen = parseInt($input.attr("data-length"), 10);
                const isEncrypted = !Number.isNaN(encryptedLen) && encryptedLen === val.length;

                if (isEncrypted && inputEl.dataset.pass !== undefined) {
                    inputEl.dataset.encryptedPass = val;
                    $input.val(inputEl.dataset.pass);
                } else if (inputEl.dataset.pass === undefined) {
                    inputEl.dataset.pass = val;
                }

                $input.attr("type", "text");
                $toggleBtn
                    .attr("aria-pressed", "true")
                    .attr("aria-label", labels.hide)
                    .attr("title", labels.hide);
                $toggleBtn.find("i.material-icons").text("visibility_off");
            } else {
                hidePassword();
            }
        });

        const $form = $input.closest("form");
        if ($form.length > 0) {
            $form.on("submit.spPasswordToggle", function () {
                hidePassword();
            });
        }

        return hidePassword;
    };

    const passwordDetect = function ($container) {
        const labels = getPasswordLabels();

        // Crear los iconos de acciones sobre claves
        $container.find(".passwordfield__input").each(function () {
            const $this = $(this);

            if ($this.attr("data-pass-upgraded") === "true") {
                return;
            }

            const uniqueId = sysPassApp.util.uniqueId();
            const $thisParent = $this.parent();
            const $form = $this.closest("form");
            const originalId = $this.attr("id");
            const targetId = originalId + "-" + uniqueId;
            let originalRepeatId = originalId + "_repeat";
            let targetRepeatId = targetId + "_repeat";
            let $passwordRepeat = $form.find("#" + originalRepeatId);

            if ($passwordRepeat.length === 0) {
                originalRepeatId = originalId + "R";
                targetRepeatId = targetId + "R";
                $passwordRepeat = $form.find("#" + originalRepeatId);
            }

            $passwordRepeat.attr("id", targetRepeatId);
            $form.find("label[for='" + originalRepeatId + "']").attr("for", targetRepeatId);

            $this.attr("id", targetId);
            $form.find("label[for='" + originalId + "']").attr("for", targetId);
            $this.attr("data-pass", $this.val());

            const optionsLabel = sysPassApp.config.LANG[27] || "Password options";
            let btnMenu =
                `<button id="menu-password-${targetId}" class="mdl-button mdl-js-button mdl-button--icon" type="button" aria-haspopup="menu" aria-label="${optionsLabel}" title="${optionsLabel}"><i class="material-icons" aria-hidden="true">more_vert</i></button>
                <ul class="mdl-menu mdl-menu--bottom-right mdl-js-menu" for="menu-password-${targetId}" role="menu">
                <li class="mdl-menu__item passGen" role="menuitem"><i class="material-icons" aria-hidden="true">settings</i>${sysPassApp.config.LANG[28]}</li>
                <li class="mdl-menu__item passComplexity" role="menuitem"><i class="material-icons" aria-hidden="true">vpn_key</i>${sysPassApp.config.LANG[29]}</li>
                <li class="mdl-menu__item reset" role="menuitem"><i class="material-icons" aria-hidden="true">refresh</i>${sysPassApp.config.LANG[30]}</li></ul>`;

            $thisParent.after(`<div class="password-actions" />`);

            $thisParent.next(".password-actions")
                .prepend(`<button type="button" id="password-level-${targetId}" class="sp-password-toggle showpass password-level" data-clipboard-target="${targetId}" data-level-msg="" aria-label="${labels.show}" aria-pressed="false" title="${labels.show}"><i class="material-icons" aria-hidden="true">visibility</i></button>`)
                .prepend(btnMenu);

            const getPlainPassword = function ($field) {
                if (!$field || $field.length === 0) {
                    return "";
                }
                const el = $field[0];
                const rawVal = $field.val() || "";
                if (el && el.dataset && el.dataset.pass !== undefined && el.dataset.pass !== "") {
                    return el.dataset.pass;
                }
                const encryptedLen = parseInt($field.attr("data-length"), 10);
                const isEncrypted = !Number.isNaN(encryptedLen) && encryptedLen === rawVal.length;
                if (isEncrypted && el && el.dataset && el.dataset.pass !== undefined) {
                    return el.dataset.pass;
                }
                return rawVal;
            };

            const describedBy = $this.attr("aria-describedby");
            const describedIds = describedBy ? describedBy.trim().split(/\s+/).filter(Boolean) : [];
            let $requiredError = $();
            if (describedIds.length > 0) {
                $form.find(".sp-password-required-error").each(function () {
                    if (describedIds.includes($(this).attr("id"))) {
                        $requiredError = $(this);
                        return false;
                    }
                });
            } else {
                $requiredError = $this.closest(".sp-flow-field").find(".sp-password-required-error");
            }

            const syncPrimaryRequiredState = function (showRequired) {
                const rawVal = $this.val() || "";
                const isRequired = $this.attr("required") !== undefined || Boolean($this[0] && $this[0].required);
                const isMissing = rawVal === "";

                if (!isRequired) {
                    return;
                }

                if (showRequired && isMissing) {
                    const requiredMsg = $requiredError.attr("data-required-msg")
                        || $this.attr("data-required-msg")
                        || "Required";
                    $this.parent().addClass("is-invalid is-touched");
                    $this.attr("aria-invalid", "true");
                    if ($requiredError.length > 0) {
                        $requiredError.text(requiredMsg).removeAttr("hidden");
                    }
                } else if (!isMissing || !showRequired) {
                    if (!isMissing) {
                        $this.parent().removeClass("is-invalid");
                        $this.removeAttr("aria-invalid");
                    }
                    if ($requiredError.length > 0) {
                        $requiredError.text("").attr("hidden", "hidden");
                    }
                }
            };

            const syncPasswordRepeatState = function (forceCheck) {
                if ($passwordRepeat.length === 0) {
                    return;
                }
                const $repeatWrap = $passwordRepeat.parent();
                const $errorNode = $form.find(".sp-password-match-error");
                const primaryPlain = getPlainPassword($this);
                const repeatPlain = getPlainPassword($passwordRepeat);
                const mismatchMsg = $passwordRepeat.attr("data-mismatch-msg") || "Passwords do not match";
                const requiredMsg = $passwordRepeat.attr("data-required-msg")
                    || $errorNode.attr("data-required-msg")
                    || mismatchMsg;
                const repeatEl = $passwordRepeat[0];
                const setValidity = function (message) {
                    if (repeatEl && typeof repeatEl.setCustomValidity === "function") {
                        repeatEl.setCustomValidity(message);
                    }
                };

                if (repeatPlain === "" && !forceCheck) {
                    $repeatWrap.removeClass("is-invalid");
                    $passwordRepeat.removeAttr("aria-invalid");
                    $errorNode.text("").attr("hidden", "hidden");
                    setValidity("");
                    return;
                }

                if (repeatPlain !== "" && repeatPlain !== primaryPlain) {
                    $repeatWrap.addClass("is-invalid");
                    $passwordRepeat.attr("aria-invalid", "true");
                    $errorNode.text(mismatchMsg).removeAttr("hidden");
                    setValidity(mismatchMsg);
                } else if (forceCheck && repeatPlain === "") {
                    const msg = primaryPlain !== "" ? mismatchMsg : requiredMsg;
                    $repeatWrap.addClass("is-invalid is-touched");
                    $passwordRepeat.attr("aria-invalid", "true");
                    $errorNode.text(msg).removeAttr("hidden");
                    setValidity(primaryPlain !== "" ? mismatchMsg : "");
                } else {
                    $repeatWrap.removeClass("is-invalid");
                    $passwordRepeat.removeAttr("aria-invalid");
                    $errorNode.text("").attr("hidden", "hidden");
                    setValidity("");
                }
            };

            $this.on("keyup input", function () {
                if (sysPassApp.util.password && typeof sysPassApp.util.password.checkLevel === "function") {
                    sysPassApp.util.password.checkLevel($this);
                }

                const rawVal = $this.val() || "";
                const encryptedLen = parseInt($this.attr("data-length"), 10);
                if (Number.isNaN(encryptedLen) || encryptedLen !== rawVal.length) {
                    this.dataset.pass = rawVal;
                    delete this.dataset.encryptedPass;
                }
                syncPrimaryRequiredState(false);
                syncPasswordRepeatState(false);
            });

            $this.on("blur", function () {
                const rawVal = $this.val() || "";
                const encryptedLen = parseInt($this.attr("data-length"), 10);
                if (this.dataset.pass === undefined && (Number.isNaN(encryptedLen) || encryptedLen !== rawVal.length)) {
                    this.dataset.pass = rawVal;
                }
                syncPrimaryRequiredState(true);
            });

            $this.on("invalid", function () {
                syncPrimaryRequiredState(true);
            });

            if ($passwordRepeat.length > 0) {
                $passwordRepeat.on("keyup input", function () {
                    const rawVal = $passwordRepeat.val() || "";
                    const encryptedLen = parseInt($passwordRepeat.attr("data-length"), 10);
                    if (Number.isNaN(encryptedLen) || encryptedLen !== rawVal.length) {
                        this.dataset.pass = rawVal;
                        delete this.dataset.encryptedPass;
                    }
                    syncPasswordRepeatState(false);
                });
                $passwordRepeat.on("blur", function () {
                    const rawVal = $passwordRepeat.val() || "";
                    const encryptedLen = parseInt($passwordRepeat.attr("data-length"), 10);
                    if (this.dataset.pass === undefined && (Number.isNaN(encryptedLen) || encryptedLen !== rawVal.length)) {
                        this.dataset.pass = rawVal;
                    }
                    syncPasswordRepeatState(false);
                });
                $passwordRepeat.on("invalid", function () {
                    syncPasswordRepeatState(true);
                });
            }

            const $passwordActions = $this.parent().next();
            const $toggleBtn = $passwordActions.find(".showpass");

            const hidePassword = bindPasswordToggle($this, $toggleBtn);

            // Crear evento para generar clave aleatoria
            $passwordActions
                .find(".passGen")
                .on("click", function () {
                    randomPassword($this);
                    $form.find(".sp-password-match-error").text("").attr("hidden", "hidden");
                    if ($requiredError.length > 0) {
                        $requiredError.text("").attr("hidden", "hidden");
                    }

                    $this.blur();
                });

            $passwordActions
                .find(".passComplexity")
                .on("click", function () {
                    complexityDialog();
                });

            // Mostrar nivel de fortaleza en tooltip sin sobrescribir aria-label
            $toggleBtn.on("mouseover focus", function () {
                const isPressed = $(this).attr("aria-pressed") === "true";
                const stateLabel = isPressed ? labels.hide : labels.show;

                if (this.dataset.levelMsg) {
                    $(this).attr("title", this.dataset.levelMsg + " (" + stateLabel + ")");
                } else {
                    $(this).attr("title", stateLabel);
                }
            });

            // Reset de los campos de clave
            const resetPassword = function () {
                $this.val("").removeAttr("data-length").removeAttr("aria-invalid");
                $this[0].dataset.pass = "";
                delete $this[0].dataset.encryptedPass;
                $this.parent().removeClass("is-dirty is-invalid is-touched");

                if ($requiredError.length > 0) {
                    $requiredError.text("").attr("hidden", "hidden");
                }

                if ($passwordRepeat.length > 0) {
                    $passwordRepeat.val("").removeAttr("data-length").removeAttr("aria-invalid");
                    if ($passwordRepeat[0]) {
                        $passwordRepeat[0].dataset.pass = "";
                        if (typeof $passwordRepeat[0].setCustomValidity === "function") {
                            $passwordRepeat[0].setCustomValidity("");
                        }
                    }
                    $passwordRepeat.parent().removeClass("is-dirty is-invalid is-touched");
                }
                $form.find(".sp-password-match-error").text("").attr("hidden", "hidden");

                // Actualizar objetos de MDL
                componentHandler.upgradeDom();
            };

            $passwordActions.find(".reset").on("click", resetPassword);
            $this.on("password:clearDraft", function () {
                resetPassword();
                hidePassword();
                $this.removeAttr("data-pass");
                $passwordRepeat.removeAttr("data-pass data-encrypted-pass");
            });

            $this.attr("data-pass-upgraded", "true");

            // Actualizar objetos de MDL
            componentHandler.upgradeDom();
        });

        // Crear los iconos de acciones sobre claves (sólo mostrar clave)
        $container.find(".passwordfield__input-show").each(function () {
            const $this = $(this);

            if ($this.attr("data-pass-upgraded") === "true") {
                return;
            }

            $this.attr("data-pass", $this.val());

            const $toggleBtn = $(`<button type="button" class="sp-password-toggle showpass" aria-label="${labels.show}" aria-pressed="false" title="${labels.show}"><i class="material-icons" aria-hidden="true">visibility</i></button>`);

            if ($this.data("clipboard") === 1) {
                const $clip = $(`<button type="button" class="sp-password-toggle clip-pass-icon" aria-label="${labels.copy}" title="${labels.copy}" data-clipboard-target="#${$this.attr("id")}"><i class="material-icons" aria-hidden="true">content_paste</i></button>`);
                $this.parent().after($clip).after($toggleBtn);
            } else {
                $this.parent().after($toggleBtn);
            }

            $this.on("keyup input", function () {
                const rawVal = $this.val() || "";
                const encryptedLen = parseInt($this.attr("data-length"), 10);
                if (Number.isNaN(encryptedLen) || encryptedLen !== rawVal.length) {
                    this.dataset.pass = rawVal;
                    delete this.dataset.encryptedPass;
                }
            });

            bindPasswordToggle($this, $toggleBtn);
            $this.attr("data-pass-upgraded", "true");
        });
    };

    /**
     * Inicializar el selector de fecha
     * @param $container
     */
    const setupDatePicker = function ($container) {
        log.info("setupDatePicker");

        const datePickerOpts = {
            format: "YYYY-MM-DD",
            lang: sysPassApp.config.BROWSER.LOCALE.substr(0, 2),
            time: false,
            cancelText: sysPassApp.config.LANG[44],
            okText: sysPassApp.config.LANG[43],
            clearText: sysPassApp.config.LANG[30],
            nowText: sysPassApp.config.LANG[56],
            minDate: new Date(),
            triggerEvent: "dateIconClick"
        };

        const getUnixtime = function (val) {
            return moment.tz(val, sysPassApp.config.BROWSER.TIMEZONE).format("X");
        };

        $container.find(".password-datefield__input").each(function () {
            const $this = $(this);
            const $parent = $this.parent();

            $this.bootstrapMaterialDatePicker(datePickerOpts);

            // Search for an input to set the unix timestamp from a localized date
            const $dstUnix = $parent.find("input[name=" + $this.data('dst-unix') + "]");

            if ($this.val() > 0) {
                $dstUnix.val(getUnixtime($this.val()));
            }

            // Evento de click para el icono de calendario
            $parent.next("i, .sp-datepicker-trigger").on("click", function () {
                $this.trigger("dateIconClick");
            });

            // Actualizar el campo oculto cuando cambie la fecha
            $this.on("change", function () {
                $dstUnix.val(getUnixtime($this.val()));
            });
        });
    };

    /**
     * Triggers que se ejecutan en determinadas vistas
     */
    const viewsTriggers = {
        main: function () {
            const layout = document.querySelector(".mdl-layout");
            const $drawer = $(".mdl-layout__drawer");

            $drawer.find("a").click(function () {
                layout.MaterialLayout.toggleDrawer();
            });
        },
        search: function () {
            const $frmSearch = $("#frmSearch");
            const $resContent = $("#res-content");
            const $favBtn = $frmSearch.find(".icon-searchfav");
            const $rpp = $frmSearch.find("#rpp");
            const $txtSlider = $frmSearch.find("#txt-slider");
            const $tagsSelect = $frmSearch.find("#tags")[0];
            const $tagsBar = $frmSearch.find(".search-filters-tags");
            const $showFilter = $frmSearch.find(".show-filter");
            const $selectedTagsWrap = $frmSearch.find("#search-selected-tags");
            const lang = (typeof sysPassApp !== "undefined" && sysPassApp.config && sysPassApp.config.LANG) || {};

            const syncSliderReadout = function () {
                if ($rpp.length > 0 && $txtSlider.length > 0) {
                    $txtSlider.text($rpp.val());
                }
            };

            const getSelectedTags = function () {
                const items = [];
                if (!$tagsSelect) {
                    return items;
                }

                const findOptionText = function (key) {
                    if ($tagsSelect.options) {
                        for (let i = 0; i < $tagsSelect.options.length; i += 1) {
                            const opt = $tagsSelect.options[i];
                            if (opt && String(opt.value) === key && opt.textContent) {
                                return opt.textContent.trim();
                            }
                        }
                    }
                    return "";
                };

                if ($tagsSelect.selectize && Array.isArray($tagsSelect.selectize.items)) {
                    $tagsSelect.selectize.items.forEach(function (val) {
                        const key = String(val);
                        if (key === "") {
                            return;
                        }
                        const optData = $tagsSelect.selectize.options && $tagsSelect.selectize.options[key];
                        let label = "";
                        if (optData) {
                            if (optData.name) {
                                label = String(optData.name);
                            } else if (optData.text) {
                                label = String(optData.text);
                            }
                        }
                        if (!label) {
                            label = findOptionText(key);
                        }
                        items.push({id: key, label: label || key});
                    });
                    return items;
                }

                if ($tagsSelect.options) {
                    Array.prototype.forEach.call($tagsSelect.options, function (opt) {
                        if (opt.selected && opt.value !== "") {
                            items.push({id: String(opt.value), label: (opt.textContent || "").trim() || String(opt.value)});
                        }
                    });
                }

                return items;
            };

            const syncSelectedTags = function (forceClear) {
                const tags = forceClear === true ? [] : getSelectedTags();
                $showFilter.toggleClass("is-active", tags.length > 0);

                if ($selectedTagsWrap.length === 0) {
                    return;
                }

                $selectedTagsWrap.empty();
                const removePattern = $selectedTagsWrap.attr("data-remove-label") || "Remove tag %s";

                tags.forEach(function (tag) {
                    const ariaLabel = removePattern.replace("%s", tag.label);
                    const $chip = $("<button type=\"button\" class=\"sp-selected-tag\"></button>")
                        .attr("data-tag-id", tag.id)
                        .attr("aria-label", ariaLabel);
                    const $label = $("<span class=\"sp-selected-tag__label\"></span>").text(tag.label);
                    const $close = $("<i class=\"material-icons sp-selected-tag__remove\" aria-hidden=\"true\"></i>").text("close");
                    $chip.append($label).append($close);
                    $selectedTagsWrap.append($chip);
                });
            };

            $rpp.on("input change", syncSliderReadout);

            $frmSearch.find(".sp-search-create").on("click", function () {
                const $btn = $(this);
                sysPassApp.actions.getContent({r: $btn.data("route")}, $btn.data("view"));
            });

            $frmSearch.find("button.btn-clear").on("click", function () {
                const $icon = $favBtn.find("i");
                const favLabel = lang[52] || "Show Favorites";
                $icon.removeClass("sp-color-text--warning");
                if ($icon.hasClass("material-icons")) {
                    $icon.text("star_border");
                }
                $favBtn
                    .removeClass("is-active")
                    .attr("aria-pressed", "false");
                $frmSearch.find('.mdl-tooltip[for="btn-favorite"]').text(favLabel);
                $frmSearch.find("input[name='searchfav']").val(0);
                $frmSearch.find("input[name='gsearch']").val(0);
                $frmSearch.find("label.mdl-switch").each(function () {
                    if (this.MaterialSwitch && typeof this.MaterialSwitch.off === "function") {
                        this.MaterialSwitch.off();
                    }
                    $(this).removeClass("is-checked");
                });
                if ($rpp[0] && $rpp[0].MaterialSlider && typeof $rpp[0].MaterialSlider.change === "function") {
                    $rpp[0].MaterialSlider.change($rpp.val());
                }
                syncSliderReadout();
                syncSelectedTags(true);
            });

            $frmSearch.on("reset", function () {
                syncSelectedTags(true);
            });

            if ($tagsSelect) {
                $($tagsSelect).on("change", function () {
                    syncSelectedTags();
                });
            }

            $selectedTagsWrap.on("click", ".sp-selected-tag", function () {
                const tagId = String($(this).data("tag-id"));
                const focusedIndex = this.ownerDocument?.activeElement === this
                    ? Array.prototype.indexOf.call($selectedTagsWrap.find(".sp-selected-tag"), this)
                    : -1;
                if ($tagsSelect && $tagsSelect.selectize) {
                    $tagsSelect.selectize.removeItem(tagId, false);
                } else if ($tagsSelect && $tagsSelect.options) {
                    Array.prototype.forEach.call($tagsSelect.options, function (opt) {
                        if (String(opt.value) === tagId) {
                            opt.selected = false;
                        }
                    });
                    $($tagsSelect).trigger("change");
                }
                syncSelectedTags();

                if (focusedIndex >= 0) {
                    const chips = $selectedTagsWrap.find(".sp-selected-tag");
                    const nextFocus = chips[Math.min(focusedIndex, chips.length - 1)] || $showFilter[0];
                    nextFocus?.focus();
                }
            });

            $favBtn.on("click", function () {
                const $btn = $(this);
                const $icon = $btn.find("i");
                const $searchfav = $frmSearch.find("input[name='searchfav']");

                if ($searchfav.val() == 0) {
                    const favLabel = lang[53] || "Display All";
                    $icon.removeClass("sp-color-text--warning").text("star");
                    $btn
                        .addClass("is-active")
                        .attr("aria-pressed", "true");
                    $frmSearch.find('.mdl-tooltip[for="btn-favorite"]').text(favLabel);

                    $searchfav.val(1);
                } else {
                    const favLabel = lang[52] || "Show Favorites";
                    $icon.removeClass("sp-color-text--warning").text("star_border");
                    $btn
                        .removeClass("is-active")
                        .attr("aria-pressed", "false");
                    $frmSearch.find('.mdl-tooltip[for="btn-favorite"]').text(favLabel);

                    $searchfav.val(0);
                }

                $frmSearch.submit();
            });

            const checkFavorite = function ($obj) {
                const $icon = $obj.find("i.material-icons");
                const $targetIcon = $icon.length > 0 ? $icon : $obj;
                const isOn = $obj.data("status") === "on";
                const label = isOn ? (lang[50] || "Delete Favorite") : (lang[49] || "Mark as Favorite");

                if (isOn) {
                    $targetIcon.addClass("sp-color-text--warning").text("star");
                    $obj
                        .attr("aria-pressed", "true")
                        .attr("aria-label", label);
                } else {
                    $targetIcon.removeClass("sp-color-text--warning").text("star_border");
                    $obj
                        .attr("aria-pressed", "false")
                        .attr("aria-label", label);
                }

                const favId = $obj.attr("id");
                if (favId) {
                    $resContent.find(`.mdl-tooltip[for="${favId}"]`).text(label);
                }
            };

            $resContent.on("click", "#data-search-header .sp-sort-label", function () {
                const $this = $(this);
                $this.closest("li").find("a, .sp-sort-label").addClass("filterOn");

                sysPassApp.actions.account.sort($this);
            }).on("click", "#search-rows .icon-favorite", function () {
                const $this = $(this);

                sysPassApp.actions.account.saveFavorite($this, function () {
                    checkFavorite($this);
                });
            }).on("click", "#search-rows .tag", function () {
                if ($tagsSelect && $tagsSelect.selectize) {
                    $tagsSelect.selectize.addItem($(this).data("tag-id"), false);
                    syncSelectedTags();
                }
            }).on("click", ".sp-empty-reset", function () {
                $frmSearch.find("#btn-reset").trigger("click");
            });

            const setShowFilterState = function (expanded) {
                const $chevron = $showFilter.find(".sp-filter-toggle__chevron");
                const $iconTarget = $chevron.length > 0 ? $chevron : $showFilter.find("i.material-icons");
                const glyph = expanded ? $showFilter.data("icon-up") : $showFilter.data("icon-down");

                if ($iconTarget.length > 0) {
                    $iconTarget.text(glyph);
                } else {
                    $showFilter.html(glyph);
                }

                $showFilter.attr("aria-expanded", expanded ? "true" : "false");
            };

            $showFilter.on("click", function () {
                if ($tagsBar.is(":hidden")) {
                    $tagsBar.show();
                    setShowFilterState(true);
                } else {
                    $tagsBar.hide();
                    setShowFilterState(false);
                }
            });

            syncSelectedTags();

            if ($showFilter.data("show") === 1) {
                $showFilter.trigger("click");
            }
        },
        common: function ($container) {
            passwordDetect($container);
            setupDatePicker($container);
        }
    };

    /**
     * Función para crear el menu estático al hacer scroll
     */
    var setFixedMenu = function () {
        // Stick the #nav to the top of the window
        var $actionBar = $("#actions-bar");

        if ($actionBar.length > 0) {
            var $actionBarLogo = $actionBar.find("#actions-bar-logo");
            var isFixed = false;

            var scroll = {
                on: function () {
                    $actionBar.addClass("is-fixed");
                    $actionBarLogo.show();
                    isFixed = true;
                },
                off: function () {
                    $actionBar.removeClass("is-fixed");
                    $actionBarLogo.hide();
                    isFixed = false;
                }
            };


            $(window).on("scroll", function () {
                var scrollTop = $(this).scrollTop();
                var shouldBeFixed = scrollTop > $actionBar.height();

                if (shouldBeFixed && !isFixed) {
                    scroll.on();
                } else if (!shouldBeFixed && isFixed) {
                    scroll.off();
                }
            }).on("resize", function () {
                // Detectar si al cargar la barra de iconos no está en la posición 0
                if ($actionBar.offset().top > 0) {
                    scroll.on();
                }
            });

            // Detectar si al cargar la barra de iconos no está en la posición 0
            if ($actionBar.offset().top > 0) {
                scroll.on();
            }
        }
    };

    /**
     * Elementos HTML del tema
     */
    const html = {
        getList: function (items, icon) {
            const $ul = $("<ul class=\"ldap-list-item mdl-list\"></ul>");
            const $li = $("<li class=\"mdl-list__item\"></li>");
            const $span = $("<span class=\"mdl-list__item-primary-content\"></span>");

            const i = "<i class=\"material-icons mdl-list__item-icon\">" + (icon === undefined || icon === "" ? "description" : icon) + "</i>";

            items.forEach(function (value) {
                const $spanClone = $span.clone();
                $spanClone.append(i);
                $spanClone.append(value);

                const $item = $li.clone().append($spanClone);
                $ul.append($item);
            });

            return $ul;
        },
        tabs: {
            add: function (header, index, title, isActive) {
                const $header = $(header);
                let active;

                if (isActive === 1) {
                    $header.parent().find("#tabs-" + index).addClass("is-active");
                    active = "is-active";
                }

                const tab = "<a href=\"#tabs-" + index + "\" class=\"mdl-tabs__tab " + active + "\">" + title + "</a>";

                $header.append(tab);
            }
        }
    };

    /**
     * Triggers an update of the theme components
     */
    const update = function (preserveFocus = false) {
        log.info("theme:update");

        // Actualizar componentes de MDL cargados con AJAX
        componentHandler.upgradeDom();

        $("body").trigger(updateEvent, [preserveFocus]);
    };

    const setAppearanceMode = function (mode) {
        document.body.dataset.theme = mode;
        for (const scheme of ["light", "dark"]) {
            document.querySelector(`[data-theme-color="${scheme}"]`).media = mode === "auto"
                ? `(prefers-color-scheme: ${scheme})`
                : (mode === scheme ? "all" : "not all");
        }
    };

    return {
        setAppearanceMode: setAppearanceMode,
        passwordDetect: passwordDetect,
        password: randomPassword,
        update: update,
        viewsTriggers: viewsTriggers,
        loading: loading,
        ajax: ajax,
        html: html,
        setFixedMenu: setFixedMenu
    };
};
