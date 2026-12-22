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

sysPass.Requests = function (sysPassApp) {
    "use strict";

    const log = sysPassApp.log;

    const RESPONSE_STATUS_CODES = {OK: 0, ERROR: 1, WARNING: 2};
    const normalizeResponseStatus = function (response) {
        if (response && typeof response.status === "string") {
            response.status = RESPONSE_STATUS_CODES[response.status] ?? response.status;
        }
        return response;
    };
    let loggingOut = false;
    let navigation = 0;

    function readFragment(response, xhr, expectedUrl, fragment) {
        if (!xhr?.responseURL || xhr.status !== 200 || !/^application\/json(?:;|$)/i.test(xhr.getResponseHeader("Content-Type"))) {
            return null;
        }
        const target = new URL(xhr.responseURL);
        if (target.origin !== location.origin || target.pathname !== expectedUrl.pathname
            || target.searchParams.getAll("r").length !== 1
            || target.searchParams.get("r") !== fragment.route) {
            return null;
        }
        return sysPass.viewBinders.fragment(response, fragment);
    }

    /**
     * Historial de consultas AJAX
     *
     * @type {Array}
     * @private
     */
    let _history = [];

    const requestOpts = {
        type: "json",
        url: "",
        method: "post",
        callback: "",
        async: true,
        data: "",
        cache: false,
        processData: true,
        contentType: "application/x-www-form-urlencoded; charset=UTF-8",
        timeout: 0,
        addHistory: false,
        beforeSend: null,
        beforeApply: null,
        isCurrent: null,
        guardErrors: false,
        hash: "",
        useLoading: true,
        useFullLoading: false,
        useStructuredErrors: false,
        preserveFocus: false,
        updateTheme: true
    };

    Object.seal(requestOpts);

    /**
     * Manejo del historial de consultas AJAX
     *
     * @type {{get: history.get, add: history.add, del: history.del, reset: history.reset, length: history.length}}
     */
    const history = {
        get: function () {
            return _history;
        },
        add: function (opts) {
            const hash = (opts.hash === "") ? sysPassApp.util.hash.md5(JSON.stringify(opts)) : opts.hash;

            if (_history.length > 0 && _history[_history.length - 1].hash === hash) {
                return _history;
            }

            log.info("history:add");

            opts.hash = hash;
            _history.push(opts);

            if (_history.length >= 15) {
                _history.splice(0, 10);
            }

            return _history;
        },
        del: function () {
            log.info("history:del");

            if (typeof _history.pop() !== "undefined") {
                return _history[_history.length - 1];
            }
        },
        reset: function () {
            log.info("history:reset");

            _history = [];
        },
        length: function () {
            return _history.length;
        }
    };

    /**
     * Prototipo de objeto para peticiones
     *
     * @returns {requestOpts}
     */
    const getRequestOpts = function () {
        return Object.create(requestOpts);
    };

    /**
     * Devolver la URL para peticiones Ajax
     *
     * @param url
     * @returns {*}
     */
    const getUrl = function (url) {
        return (url.indexOf("http") === -1 && url.indexOf("https") === -1) ? sysPassApp.config.APP_ROOT + url : url;
    };

    const getErrorDescription = function (request) {
        let response = request?.responseJSON;
        const contentType = request?.getResponseHeader?.("Content-Type")?.split(";", 1)[0].trim().toLowerCase();
        if (response === undefined && contentType === "application/json") {
            try {
                response = JSON.parse(request.responseText);
            } catch {
                return "";
            }
        }

        return typeof response?.description === "string" ? response.description.trim() : "";
    };

    const isSessionTimeoutStatus = function (value) {
        return value === 10 || value === "10";
    };

    const isSessionTimeoutResponse = function (response) {
        if (response !== null && typeof response === "object" && !Array.isArray(response)) {
            return isSessionTimeoutStatus(response.status);
        }

        if (typeof response !== "string") {
            return false;
        }

        const trimmed = response.trim();

        if (/^<script>\s*sysPassApp\.actions\.main\.logout\s*\(\s*\)\s*;?\s*<\/script>$/.test(trimmed)) {
            return true;
        }

        if (trimmed.startsWith("{")) {
            try {
                const parsed = JSON.parse(trimmed);

                if (parsed !== null && typeof parsed === "object" && isSessionTimeoutStatus(parsed.status)) {
                    return true;
                }
            } catch (e) {
                // Non-JSON payload; fall through to login HTML check
            }
        }

        return /\bid=["']frmLogin["']/.test(response);
    };

    const triggerLogout = function () {
        if (loggingOut) {
            return;
        }

        loggingOut = true;
        log.info("Session expired; redirecting to login");

        const content = $("#content")[0];
        try {
            sysPass.viewBinders?.unmount(content);
        } finally {
            content?.replaceChildren();
            sysPassApp.actions?.main?.logout?.(true);
        }
    };

    const getNoopPromise = function () {
        if (typeof $.Deferred === "function") {
            return $.Deferred().promise();
        }

        const noop = function () {
            return this;
        };

        return {done: noop, fail: noop, then: noop, always: noop};
    };

    /**
     * Llama a una acción mediante AJAX
     *
     * @param opts
     * @param callbackOk
     * @param callbackError
     */
    const getActionCall = function (opts, callbackOk, callbackError) {
        log.info("getActionCall");

        if (loggingOut) {
            return getNoopPromise();
        }

        let headers = {};
        let method = opts.method.toUpperCase();

        if ((method === "POST" || method === "GET")
            && sysPassApp.config.CSRF
        ) {
            headers = {"X-CSRF": sysPassApp.config.CSRF};
        }

        const current = opts.navigation ? ++navigation : navigation;
        const stale = () => (opts.navigation && current !== navigation) || opts.isCurrent?.() === false;
        const url = getUrl(opts.url);
        const fragment = opts.fragment;
        const expected = fragment ? new URL(url, location.href) : null;
        if (fragment && (expected.origin !== location.origin
            || method !== "GET" || expected.searchParams.getAll("r").length !== 1
            || expected.searchParams.get("r") !== fragment.route)) {
            sysPassApp.msg.error(sysPassApp.config.LANG[1]);
            return getNoopPromise();
        }
        let transport;
        return $.ajax({
            ...(fragment ? {xhr: () => (transport = new XMLHttpRequest())} : {}),
            dataType: opts.type,
            url,
            method: opts.method,
            async: opts.async,
            data: opts.data,
            cache: opts.cache,
            processData: opts.processData,
            contentType: opts.contentType,
            timeout: opts.timeout,
            headers: headers,
            beforeSend: function () {
                opts.beforeSend?.();
                if (opts.useLoading === true) {
                    sysPassApp.theme.loading.show(opts.useFullLoading);
                }
            },
            success: function (response) {
                if (loggingOut || isSessionTimeoutResponse(response)) {
                    triggerLogout();
                    return;
                }

                if (typeof callbackOk !== "function") {
                    return true;
                }

                if (stale() || (typeof opts.beforeApply === "function" && !opts.beforeApply())) {
                    return;
                }

                if (fragment) {
                    const root = readFragment(response, transport, expected, fragment);
                    if (!root) {
                        if (callbackError) {
                            callbackError();
                            return;
                        }
                        const message = response?.status === "ERROR" && typeof response.description === "string"
                            ? response.description : sysPassApp.config.LANG[1];
                        sysPassApp.msg.error(message, {escapeHtml: true});
                        return;
                    }
                    response = root;
                }

                // Añadir entrada al historial
                if (opts.addHistory === true) {
                    opts.callback = callbackOk;
                    history.add(opts);
                }

                callbackOk(normalizeResponseStatus(response));
            },
            error: function (jqXHR, textStatus) {
                if (jqXHR && ((jqXHR.status === 403 && jqXHR.getResponseHeader?.("X-SysPass-Session-Ended") === "1")
                    || isSessionTimeoutResponse(jqXHR.responseJSON) || isSessionTimeoutResponse(jqXHR.responseText))) {
                    triggerLogout();
                    return;
                }

                if (loggingOut || stale() || textStatus === "abort") {
                    return;
                }

                if ((fragment || opts.type === "html" || opts.guardErrors === true)
                    && typeof opts.beforeApply === "function" && !opts.beforeApply()) {
                    return;
                }

                if (typeof callbackError !== "function" && opts.type === "html" && jqXHR.status === 403 &&
                    jqXHR.getResponseHeader("X-SysPass-Access-Denied") === "1") {
                    sysPass.viewBinders?.unmount($("#content")[0]);
                    $("#content").html(jqXHR.responseText);
                    return;
                }

                if (typeof callbackError !== "function") {
                    const description = getErrorDescription(jqXHR);
                    const message = description || sysPassApp.config.LANG?.[1] || "An error occurred";

                    log.error(`AJAX request failed (HTTP ${jqXHR?.status ?? 0})`);

                    if (opts.type === "html") {
                        const escapedDescription = $("<div>").text(description).html();
                        sysPass.viewBinders?.unmount($("#content")[0]);
                        $("#content").html(sysPassApp.msg.html.error(escapedDescription));
                    }

                    sysPassApp.msg.error(message, {escapeHtml: true});
                } else if (opts.useStructuredErrors === true) {
                    callbackError(normalizeResponseStatus(jqXHR?.responseJSON));
                } else {
                    callbackError();
                }
            },
            complete: function (response) {
                if (opts.useLoading === true) {
                    sysPassApp.theme.loading.hide();
                }

                if (loggingOut || stale()) {
                    return;
                }

                const responseJSON = response ? response.responseJSON : undefined;
                const data = (responseJSON !== undefined && responseJSON !== null)
                    ? responseJSON.data
                    : undefined;

                if (opts.updateTheme !== false && sysPassApp.theme !== undefined
                    && (opts.type === "html"
                        || (data !== null
                            && typeof data === "object"
                            && data.html !== undefined))
                ) {
                    sysPassApp.theme.ajax.complete(opts.preserveFocus);
                }
            }
        });
    };

    const getAttachmentFilename = function (disposition) {
        const parameters = disposition.matchAll(/;\s*([^=;\s]+)\s*=\s*(?:"((?:[^"\\]|\\.)*)"|([^;]*))/g);
        let fallback = "";

        for (const [, name, quoted, token] of parameters) {
            const parameter = name.toLowerCase();
            if (parameter === "filename") {
                fallback = quoted === undefined ? token.trim() : quoted.replace(/\\(.)/g, "$1");
            } else if (parameter === "filename*" && token !== undefined) {
                const encoded = /^UTF-8'[^']*'([^\s]+)$/i.exec(token.trim());
                if (encoded) {
                    try {
                        return decodeURIComponent(encoded[1]);
                    } catch {
                        // Continue looking for the fallback if the extended filename is malformed.
                    }
                }
            }
        }

        return fallback;
    };

    const downloadAttachment = async function (url) {
        if (loggingOut) {
            return false;
        }

        const headers = {Accept: "application/json", "X-Requested-With": "XMLHttpRequest"};
        if (sysPassApp.config.CSRF) {
            headers["X-CSRF"] = sysPassApp.config.CSRF;
        }

        try {
            const response = await fetch(getUrl(url), {headers, mode: "same-origin", cache: "no-store"});
            const disposition = response.headers.get("Content-Disposition") || "";

            if (!response.ok || !/^attachment(?:;|$)/i.test(disposition)) {
                if (isSessionTimeoutResponse(await response.text())) {
                    triggerLogout();
                    return false;
                }
            } else {
                const file = await response.blob();
                if (loggingOut) {
                    return false;
                }

                const link = document.createElement("a");
                // iOS Safari can preview a PDF Blob even when the link has a download attribute.
                const objectUrl = URL.createObjectURL(file.slice(0, file.size, "application/octet-stream"));
                link.href = objectUrl;
                link.download = getAttachmentFilename(disposition);
                link.hidden = true;
                try {
                    document.body.append(link);
                    link.click();
                } finally {
                    link.remove();
                    // Give the browser time to consume the URL after dispatching the click.
                    setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);
                }
                return true;
            }
        } catch {
            // Report request, response and browser download errors through the same toast.
        }

        if (!loggingOut) {
            sysPassApp.msg.error(sysPassApp.config.LANG[78] || sysPassApp.config.LANG[1]);
        }
        return false;
    };

    /**
     * Realizar una acción mediante envío de eventos
     * @param opts
     * @param callbackProgress
     * @param callbackEnd
     */
    const getActionEvent = function (opts, callbackProgress, callbackEnd) {
        const source = new EventSource(getUrl(opts.url));

        source.addEventListener("message", function (e) {
            const result = JSON.parse(e.data);

            log.debug(result);

            if (result.end === 1) {
                log.info("getActionEvent:Ending");
                source.close();

                if (typeof callbackEnd === "function") {
                    callbackEnd(result);
                }
            } else {
                if (typeof callbackProgress === "function") {
                    callbackProgress(result);
                }
            }
        });

        source.addEventListener("error", function (e) {
            log.error("getActionEvent:Error occured");

            source.close();
        });

        return source;
    };

    return {
        getRequestOpts: getRequestOpts,
        getActionCall: getActionCall,
        downloadAttachment: downloadAttachment,
        getActionEvent: getActionEvent,
        getUrl: getUrl,
        history: history
    };
};
