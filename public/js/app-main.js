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

const getActionResponseData = function (json, requiredKey) {
    if (typeof json !== "object"
        || json === null
        || Array.isArray(json)
        || (json.status !== 0 && json.status !== "OK")
        || typeof json.data !== "object"
        || json.data === null
        || Array.isArray(json.data)
    ) {
        return undefined;
    }

    if (requiredKey !== undefined
        && typeof json.data[requiredKey] !== "string"
    ) {
        return undefined;
    }

    return json.data;
};

sysPass.Main = function () {
    "use strict";

    /**
     * Comprobar si hay actualizaciones de plugins
     */
    const checkPluginUpdates = function () {
        log.info("checkPluginUpdates");

        for (const plugin in oPublic.plugins) {
            if (typeof oPublic.plugins[plugin].checkVersion === "function") {
                oPublic.plugins[plugin].checkVersion().then(function (json) {
                    if (json.status === 0 && json.data.plugin !== undefined) {
                        msg.info(String.format(oPublic.config.LANG[67], json.data.plugin, json.data.remoteVersion));
                    }
                });
            }
        }
    };

    /**
     * Inicializar los plugins
     */
    const initPlugins = function () {
        log.info("initPlugins");

        const plugins = {};

        for (let i = 0; i < oPublic.config.PLUGINS.length; i++) {
            const plugin = oPublic.config.PLUGINS[i];

            if (typeof sysPass.Plugins[plugin] === "function") {
                plugins[plugin] = sysPass.Plugins[plugin](oPublic);
            }
        }

        return plugins;
    };

    /**
     * Evaluar una acción javascript y ejecutar la función
     *
     * @param evalFn
     * @param $obj
     */
    const evalAction = function (evalFn, $obj) {
        log.info("Eval: " + evalFn);

        if (typeof evalFn === "function") {
            evalFn($obj);
        } else {
            throw Error("Function not found: " + evalFn);
        }
    };

    /**
     * Delegar los eventos 'blur' y 'keypress' para que los campos de claves
     * sean encriptados antes de ser enviados por el formulario
     */
    const bindPassEncrypt = function () {
        log.info("bindPassEncrypt");

        $("body").on("blur", ":input[type=password]", function (e) {
            const $this = $(this);

            if ($this.hasClass("passwordfield__no-pki")) {
                return;
            }

            try {
                encryptFormValue($this);
            } catch (e) {
                log.error(e);

                msg.error(e);
            }
        }).on("keypress", ":input[type=password]", function (e) {
            if (e.keyCode === 13) {
                e.preventDefault();

                const $this = $(this);

                if (!$this.hasClass("passwordfield__no-pki")) {
                    try {
                        encryptFormValue($this);
                    } catch (e) {
                        log.error(e);

                        msg.error(e);
                    }
                }

                const formEl = $this.closest("form")[0];

                if (formEl) {
                    if (typeof formEl.requestSubmit === "function") {
                        formEl.requestSubmit();
                    } else if (typeof formEl.reportValidity !== "function" || formEl.reportValidity()) {
                        $this.closest("form").submit();
                    }
                }
            }
        });
    };

    /**
     * Inicializar portapapeles
     */
    const pendingCopies = new Map();
    function cancelPasswordCopies() {
        for (const [control, operation] of pendingCopies) {
            pendingCopies.delete(control);
            operation.request?.abort?.();
            operation.reset();
        }
    }

    const initializeClipboard = function () {
        log.info("initializeClipboard");

        $("body").on("click", ".clip-pass-button", async function () {
            if (!this.isConnected || this.getAttribute("aria-busy") === "true") {
                return;
            }

            const icon = this.querySelector(".material-icons");
            const original = icon?.textContent;
            let failure = oPublic.config.LANG[83];
            this.setAttribute("aria-busy", "true");
            this.setAttribute("aria-disabled", "true");
            if (icon) {
                icon.textContent = "hourglass_empty";
            }
            const operation = {
                reset: () => {
                    if (icon) icon.textContent = original;
                    this.removeAttribute("aria-disabled");
                    this.removeAttribute("aria-busy");
                }
            };
            pendingCopies.set(this, operation);
            const current = () => this.isConnected && pendingCopies.get(this) === operation;
            try {
                operation.request = oPublic.actions.account.copyPass($(this));
                const json = await operation.request;
                operation.request = null;
                if (!current()) {
                    return;
                }
                const data = getActionResponseData(json, "accpass");

                if (data === undefined) {
                    msg.error(failure);
                    return;
                }

                // The browser may require transient activation even after a successful GET.
                failure = oPublic.config.LANG[84];
                const api = window.navigator.clipboard;
                if (typeof api?.writeText !== "function") {
                    msg.error(oPublic.config.LANG[65]);
                    return;
                }
                await api.writeText(data.accpass);
                if (current()) msg.ok(oPublic.config.LANG[45]);
            } catch {
                if (current()) msg.error(failure);
            } finally {
                if (pendingCopies.get(this) === operation) {
                    pendingCopies.delete(this);
                    operation.reset();
                }
            }
        });

        if (!clipboard.isSupported()) {
            log.warn(oPublic.config.LANG[65]);
            return;
        }

        $("body").on("click", ".dialog-clip-button", function () {
            const $target = $(this.dataset.clipboardTarget);
            const text = $target.text();

            clipboard
                .copy(this.closest(".sp-account-password-reveal") ? text : text.replace(/[\r\n]+/g, ""))
                .then(
                    function () {
                        if (!$target[0]?.isConnected) return;
                        $(".dialog-text").removeClass("dialog-clip-copy");
                        $target.addClass("dialog-clip-copy");
                    },
                    function (err) {
                        if ($target[0]?.isConnected) msg.error(oPublic.config.LANG[46]);
                    }
                );
        }).on("click", ".clip-pass-icon", function () {
            const $target = $(this.dataset.clipboardTarget);
            const historyNote = this.dataset.clipboardHistoryNote;

            clipboard
                .copy($target.val())
                .then(
                    function () {
                        const confirmation = oPublic.config.LANG[45];
                        if (historyNote) {
                            msg.ok(`${confirmation}. ${historyNote}`, {escapeHtml: true});
                        } else {
                            msg.ok(confirmation);
                        }
                    },
                    function (err) {
                        msg.error(oPublic.config.LANG[46]);
                    }
                );
        }).on("click", ".clip-pass-field", function () {
            const target = document.getElementById(this.dataset.clipboardTarget);

            clipboard
                .copy(target.dataset.pass)
                .then(
                    function () {
                        msg.ok(oPublic.config.LANG[45]);
                    },
                    function (err) {
                        msg.error(oPublic.config.LANG[46]);
                    }
                );
        });
    };

    /**
     * Encriptar el valor de un campo del formulario
     *
     * @param $input El id del campo
     */
    const encryptFormValue = function ($input) {
        log.info("encryptFormValue");

        const curValue = $input.val();

        if (curValue !== ""
            && parseInt($input.attr("data-length")) !== curValue.length
        ) {
            if (curValue.length > oPublic.config.PKI.MAX_SIZE) {
                $input.val("");

                throw "Data length too big for encrypting";
            }

            const passEncrypted = oPublic.config.PKI.CRYPTO.encrypt(curValue);

            $input.val(passEncrypted);
            $input.attr("data-length", passEncrypted.length);
        }
    };

    // Objeto para leer/escribir el token de seguridad
    const sk = {
        current: "",
        get: function () {
            log.info("sk:get");
            return $("#container").attr("data-sk");
        },
        set: function (sk) {
            log.info("sk:set");
            log.debug(sk);

            $("#container").attr("data-sk", sk);

            this.current = sk;
        }
    };

    // Logging
    const log = {
        log: function (msg) {
            if (oPublic.config.DEBUG === true) {
                console.log(msg);
            }
        },
        info: function (msg) {
            if (oPublic.config.DEBUG === true) {
                console.info(msg);
            }
        },
        error: function (msg) {
            console.error(msg);
        },
        warn: function (msg) {
            console.warn(msg);
        },
        debug: function (msg) {
            if (oPublic.config.DEBUG === true) {
                console.debug(msg);
            }
        }
    };

    Object.freeze(log);

    // Opciones para Toastr
    toastr.options = {
        "closeButton": true,
        "debug": false,
        "newestOnTop": false,
        "progressBar": false,
        "positionClass": "toast-top-center",
        "preventDuplicates": false,
        "onclick": null,
        "showDuration": "300",
        "hideDuration": "1000",
        "timeOut": "5000",
        "extendedTimeOut": "1000",
        "showEasing": "swing",
        "hideEasing": "linear",
        "showMethod": "fadeIn",
        "hideMethod": "fadeOut"
    };

    /**
     * Retrollamadas de los elementos
     */
    const setupCallbacks = function () {
        log.info("setupCallbacks");

        const $container = $("#container");
        const page = $container.data("page");

        if (page.length > 0
            && typeof oPublic.triggers.views[page] === "function"
        ) {
            oPublic.triggers.views[page]($container);
        }

        if ($("footer").length > 0) {
            oPublic.triggers.views.footer();
        }

        $("#btnBack").click(function () {
            if ($(this).closest(".sp-account-page").find("#frmEditPass[data-item-id]").length > 0) {
                return;
            }

            oPublic.util.redirect("index.php");
        });

        oPublic.triggers.bodyHooks();
    };

    // Mostrar mensaje de aviso
    const msg = {
        ok: function (msg, options) {
            toastr.success(msg, undefined, options);
        },
        error: function (msg, options) {
            toastr.error(msg, undefined, options);
        },
        warn: function (msg, options) {
            toastr.warning(msg, undefined, options);
        },
        info: function (msg) {
            toastr.info(msg);
        },
        sticky: function (msg) {
            toastr.warning(msg, oPublic.config.LANG[60], {timeOut: 0});
        },
        out: function (data) {
            if (typeof data === "object") {
                const status = data.status;
                let description = data.description;

                if (data.messages !== undefined
                    && data.messages.length > 0
                ) {
                    description = description + "<br>" + data.messages.join("<br>");
                }

                switch (status) {
                    case 0:
                        this.ok(description);
                        break;
                    case 1:
                        this.error(description);
                        break;
                    case 2:
                        this.warn(description);
                        break;
                    case 10:
                        oPublic.actions.main.logout(false, true);
                        break;
                    case 100:
                        this.ok(description);
                        this.sticky(description);
                        break;
                    case 101:
                        this.error(description);
                        this.sticky(description);
                        break;
                    case 102:
                        this.warn(description);
                        this.sticky(description);
                        break;
                    default:
                        this.error(description);
                }
            }
        },
        html: {
            error: function (msg) {
                return "<p class=\"error round\">Oops...<br>" + oPublic.config.LANG[1] + "<br>" + msg + "</p>";
            }
        }
    };

    Object.freeze(msg);

    if (!String.format) {
        String.format = function (format) {
            const args = Array.prototype.slice.call(arguments, 1);

            return format.replace(/{(\d+)}/g, function (match, number) {
                return typeof args[number] !== "undefined" ? args[number] : match;
            });
        };
    }

    const configure = function () {
        let data;
        try {
            data = JSON.parse(document.getElementById("sp-environment").textContent);
        } catch {
            // JSON parser diagnostics may include session data.
            throw new Error("Missing or unreadable sysPass environment");
        }

        if (!data || typeof data.loggedin !== "boolean" || typeof data.pki_key !== "string"
            || !data.lang || !data.locale || !Array.isArray(data.plugins)
            || (data.loggedin ? typeof data.csrf !== "string" || !data.csrf : data.csrf !== null)
        ) {
            throw new Error("Invalid sysPass environment");
        }

        const configHandler = sysPass.Config();
        // Keep requests on this origin, including deployments in a subdirectory.
        const location = window.location;
        configHandler.setAppRoot(location.protocol + "//" + location.host
            + location.pathname.slice(0, location.pathname.lastIndexOf("/")));
        configHandler.setLang(data.lang);
        configHandler.setSessionTimeout(data.session_timeout);
        configHandler.setPkiKey(data.pki_key);
        configHandler.setPkiSize(data.pki_max_size);
        configHandler.setCheckUpdates(data.check_updates);
        configHandler.setCheckNotices(data.check_notices);
        configHandler.setCheckNotifications(data.check_notifications);
        configHandler.setTimezone(data.timezone);
        configHandler.setLocale(data.locale);
        configHandler.setDebugEnabled(data.debug);
        configHandler.setFileMaxSize(data.max_file_size);
        configHandler.setFileAccountAllowedMime(data.files_allowed_mime);
        configHandler.setFileImportAllowedMime(data.import_allowed_mime);
        // A first navigation cannot echo the session cookie set by its response.
        configHandler.setCookiesEnabled(data.cookies_enabled || navigator.cookieEnabled);
        configHandler.setPlugins(data.plugins);
        configHandler.setLoggedIn(data.loggedin);
        configHandler.setAuthBasicAutologinEnabled(data.authbasic_autologin);
        configHandler.setCSRF(data.csrf);

        configHandler.initialize();

        oPublic.config = configHandler.getConfig();
    };

    // Objeto con métodos y propiedades públicas
    const oPublic = {
        config: sysPass.Config().getConfig(),
        actions: sysPass.Actions(log),
        triggers: sysPass.Triggers(log),
        util: sysPass.Util(log),
        theme: {},
        plugins: {},
        sk: sk,
        msg: msg,
        log: log,
        cancelPasswordCopies,
        encryptFormValue: encryptFormValue,
    };

    /**
     * Inicialización
     */
    const init = function () {
        log.info("init");

        if (typeof sysPass.Theme === "function") {
            oPublic.theme = sysPass.Theme(log);
        }

        // Late init
        oPublic.requests = sysPass.Requests(oPublic);

        configure();

        // View binders use the global sysPassApp assigned by the caller of Main().
        queueMicrotask(function () {
            if (oPublic.config.PKI.AVAILABLE) {
                bindPassEncrypt();
            }

            if (oPublic.config.BROWSER.COOKIES_ENABLED === false) {
                msg.sticky(oPublic.config.LANG[64]);
            }

            initializeClipboard();
            setupCallbacks();

            if (oPublic.config.PLUGINS.length > 0) {
                oPublic.plugins = initPlugins();

                if (oPublic.config.AUTH.LOGGEDIN === true
                    && oPublic.config.STATUS.CHECK_UPDATES === true
                ) {
                    checkPluginUpdates();
                }
            }

            Object.freeze(oPublic);
        });

        return oPublic;
    };




    return init();
};

sysPass.Main.getActionResponseData = getActionResponseData;
