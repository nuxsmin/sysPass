// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import {createRequire} from "node:module";
import test from "node:test";
import {searchActions} from "../../public/js/views/account-search.mjs";

globalThis.sysPass = {};

test("only opted-in HTTP error callbacks receive normalized JSON, never raw HTML", function () {
    const ctx = setupRequests();
    const replies = [];
    const defaults = ctx.requests.getRequestOpts();
    ctx.requests.getActionCall(defaults, () => {}, response => replies.push(response));
    const optedIn = ctx.requests.getRequestOpts();
    optedIn.useStructuredErrors = true;
    ctx.requests.getActionCall(optedIn, () => {}, response => replies.push(response));
    const error = ctx.record.ajaxCalls[1].config.error;
    const rejection = { status: "ERROR", description: "Invalid file", data: "Check the selected format" };
    ctx.record.ajaxCalls[0].config.error({ status: 400, responseJSON: rejection }, "error", "Bad Request");
    error({ status: 400, responseJSON: rejection }, "error", "Bad Request");
    error({ status: 0, responseText: "<html>unavailable</html>" }, "error", "Connection lost");
    assert.deepEqual(replies, [undefined, {...rejection, status: 1}, undefined]);
});

test("HTML page denial renders the server denial view without leaking the error response", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.type = "html";
    ctx.requests.getActionCall(opts, function () {});
    const denial = '<section role="alert">Access denied</section>';
    ctx.record.ajaxCalls[0].config.error({
        status: 403,
        responseText: denial,
        getResponseHeader: function (name) { return name === "X-SysPass-Access-Denied" ? "1" : null; }
    }, "error", "Forbidden");
    assert.deepEqual(ctx.record.contentHtml, [denial]);
    assert.deepEqual(ctx.record.errorToasts, []);
});

test("the default AJAX toast displays only the decoded error description as text", function () {
    const ctx = setupRequests();
    const description = "Die maximale Anzahl an Anfragen wurde überschritten";
    ctx.requests.getActionCall(ctx.requests.getRequestOpts(), () => {});

    ctx.record.ajaxCalls[0].config.error({
        status: 400,
        responseJSON: {status: "ERROR", description, data: "Internal detail"},
        responseText: '{"status":"ERROR","description":"Die maximale Anzahl an Anfragen wurde \\u00fcberschritten","data":"Internal detail"}'
    }, "error", "Bad Request");

    assert.deepEqual(ctx.record.errorToasts, [description]);
    assert.deepEqual(ctx.record.errorToastOptions, [{escapeHtml: true}]);
    assert.deepEqual(ctx.record.contentHtml, []);
});

test("unexpected responses use the localized fallback without echoing the response body", function () {
    const ctx = setupRequests();
    const fallback = "Ein Fehler ist aufgetreten";
    ctx.sysPassApp.config.LANG[1] = fallback;
    ctx.requests.getActionCall(ctx.requests.getRequestOpts(), () => {});
    const error = ctx.record.ajaxCalls[0].config.error;
    for (const response of [
        {status: 502, responseText: "<h1>Gateway unavailable</h1>"},
        {status: 400, responseJSON: {description: " "}, responseText: "{}"},
        {status: 400, responseJSON: {description: ["Invalid shape"]}, responseText: "{}"}
    ]) {
        error(response, "error", "Request failed");
    }

    assert.deepEqual(ctx.record.errorToasts, Array(3).fill(fallback));
    assert.deepEqual(ctx.record.errorToastOptions, Array(3).fill({escapeHtml: true}));
});

test("HTML requests present a declared JSON error as escaped text in both error surfaces", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.type = "html";
    ctx.requests.getActionCall(opts, () => {});
    const description = "Ungültiger Wert: <b>Beispiel</b> & Text";
    const response = {
        status: 400,
        responseText: JSON.stringify({status: "ERROR", description}),
        getResponseHeader: name => name === "Content-Type" ? "application/json; charset=utf-8" : null
    };
    const error = ctx.record.ajaxCalls[0].config.error;
    error(response, "error", "Bad Request");
    error({...response, responseText: "{invalid JSON"}, "error", "Bad Request");

    assert.deepEqual(ctx.record.errorToasts, [description, "An error occurred"]);
    assert.deepEqual(ctx.record.errorToastOptions, [{escapeHtml: true}, {escapeHtml: true}]);
    assert.deepEqual(ctx.record.contentHtml, [
        '<p class="error round">Oops...<br>An error occurred<br>Ungültiger Wert: &lt;b&gt;Beispiel&lt;/b&gt; &amp; Text</p>',
        '<p class="error round">Oops...<br>An error occurred<br></p>'
    ]);
});

const require = createRequire(import.meta.url);
require("../../public/js/app-requests.js");

test("attachment download saves PDF bytes through a link in the current page", async function (t) {
    const {requests} = setupRequests();
    const pdf = new Blob(["%PDF-1.7"], {type: "application/pdf"});
    const link = {click: t.mock.fn(), remove: t.mock.fn()};
    const append = t.mock.fn();
    const originalDocument = globalThis.document;
    globalThis.document = {createElement: () => link, body: {append}};
    t.after(() => { globalThis.document = originalDocument; });
    const createUrl = t.mock.method(URL, "createObjectURL", () => "blob:local/pdf");
    const revokeUrl = t.mock.method(URL, "revokeObjectURL", () => {});
    t.mock.method(globalThis, "setTimeout", (callback) => callback());
    const fetch = t.mock.method(globalThis, "fetch", async () => new Response(pdf, {
        headers: {
            "Content-Disposition": "attachment; filename=\"report;filename*=UTF-8''decoy.pdf\"; "
                + "filename*=UTF-8''caf%C3%A9%20%26%20%22%E5%A0%B1%E5%91%8A%22%3B%20l%27%C3%A9t%C3%A9%20100%25.pdf"
        }
    }));

    assert.equal(await requests.downloadAttachment("/index.php?r=accountFile/download/3"), true);

    const [url, options] = fetch.mock.calls[0].arguments;
    assert.equal(url, "https://localhost/index.php?r=accountFile/download/3");
    assert.equal(options.headers["X-CSRF"], "csrf-token");
    assert.equal(options.headers["X-Requested-With"], "XMLHttpRequest");
    assert.equal(options.headers.Accept, "application/json");
    assert.equal(options.cache, "no-store");
    const downloadBlob = createUrl.mock.calls[0].arguments[0];
    assert.equal(downloadBlob.type, "application/octet-stream");
    assert.equal(await downloadBlob.text(), "%PDF-1.7");
    assert.equal(link.href, "blob:local/pdf");
    assert.equal(link.download, 'café & "報告"; l\'été 100%.pdf');
    assert.deepEqual(append.mock.calls[0].arguments, [link]);
    assert.equal(link.click.mock.callCount(), 1);
    assert.equal(link.remove.mock.callCount(), 1);
    assert.deepEqual(revokeUrl.mock.calls[0].arguments, ["blob:local/pdf"]);

    fetch.mock.mockImplementationOnce(async () => new Response(pdf, {
        headers: {
            "Content-Disposition": "attachment; filename*=UTF-8''%ZZ; "
                + "filename=\"report;filename*=UTF-8''decoy.pdf\""
        }
    }));
    assert.equal(await requests.downloadAttachment("/index.php?r=accountFile/download/3"), true);
    assert.equal(link.download, "report;filename*=UTF-8''decoy.pdf");
});

test("attachment download reports denied, unexpected and failed responses", async function (t) {
    const {requests, record} = setupRequests();
    const fetch = t.mock.method(globalThis, "fetch");
    const save = t.mock.method(URL, "createObjectURL");
    fetch.mock.mockImplementationOnce(async () => new Response("Permission denied"), 0);
    fetch.mock.mockImplementationOnce(async () => new Response("Internal error", {
        status: 500,
        headers: {"Content-Disposition": 'attachment; filename="report.pdf"'}
    }), 1);
    fetch.mock.mockImplementationOnce(async () => { throw new TypeError("Connection lost"); }, 2);

    for (let attempt = 0; attempt < 3; attempt++) {
        assert.equal(await requests.downloadAttachment("/index.php?r=accountFile/download/3"), false);
    }

    assert.equal(save.mock.callCount(), 0);
    assert.deepEqual(record.errorToasts, Array(3).fill("Unable to download the file"));
    assert.equal(record.logoutCalls, 0);
});

test("attachment download delegates session expiry to the normal sign-in flow", async function (t) {
    const {requests, record} = setupRequests();
    const fetch = t.mock.method(globalThis, "fetch", async () => Response.json({status: 10}));

    assert.equal(await requests.downloadAttachment("/index.php?r=accountFile/download/3"), false);
    assert.equal(await requests.downloadAttachment("/index.php?r=accountFile/download/3"), false);

    assert.equal(fetch.mock.callCount(), 1);
    assert.equal(record.logoutCalls, 1);
    assert.deepEqual(record.errorToasts, []);
});

function setupRequests(options) {
    const opts = options || {};
    const record = {
        ajaxCalls: [],
        logoutCalls: 0,
        errorToasts: [],
        errorToastOptions: [],
        contentHtml: [],
        loadingShow: 0,
        loadingHide: 0,
        themeComplete: 0,
        md5Calls: 0
    };

    const contentEl = {
        0: opts.content,
        html: function (value) {
            record.contentHtml.push(value);
            return this;
        }
    };

    const $ = function (selector) {
        if (selector === "#content") {
            return contentEl;
        }
        if (selector === "<div>") {
            return {
                text: value => ({
                    html: () => value.replaceAll("&", "&amp;").replaceAll("<", "&lt;").replaceAll(">", "&gt;")
                })
            };
        }
        return {};
    };
    $.ajax = function (ajaxConfig) {
        const entry = {config: ajaxConfig};
        record.ajaxCalls.push(entry);
        return {
            always: function () { return this; },
            done: function () { return this; },
            fail: function () { return this; },
            then: function () { return this; }
        };
    };
    if (opts.withDeferred !== false) {
        $.Deferred = function () {
            const p = {
                done: function () { return this; },
                fail: function () { return this; },
                then: function () { return this; }
            };
            return {
                promise: function () { return p; }
            };
        };
    }

    globalThis.$ = $;

    const sysPassApp = {
        log: {
            info: function () {},
            error: function () {},
            debug: function () {}
        },
        config: {
            APP_ROOT: "https://localhost",
            CSRF: "csrf-token",
            LANG: {1: "An error occurred", 78: "Unable to download the file"}
        },
        util: {
            hash: {
                md5: function (value) {
                    record.md5Calls += 1;
                    return "hash:" + value.length;
                }
            }
        },
        actions: {
            main: {
                logout: function () {
                    record.logoutCalls += 1;
                }
            }
        },
        msg: {
            error: function (message, options) {
                record.errorToasts.push(message);
                record.errorToastOptions.push(options);
            },
            html: {
                error: function (message) {
                    return '<p class="error round">Oops...<br>' + sysPassApp.config.LANG[1] + "<br>" + message + "</p>";
                }
            }
        },
        theme: {
            loading: {
                show: function () { record.loadingShow += 1; },
                hide: function () { record.loadingHide += 1; }
            },
            ajax: {
                complete: function () { record.themeComplete += 1; }
            }
        }
    };

    return {
        requests: globalThis.sysPass.Requests(sysPassApp),
        record: record,
        sysPassApp: sysPassApp
    };
}

test("a declined view response leaves the current content and history in place", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.type = "html";
    opts.addHistory = true;
    opts.beforeApply = () => false;
    let applied = 0;
    ctx.requests.getActionCall(opts, () => applied++);
    const request = ctx.record.ajaxCalls[0].config;
    request.success("<section>Next view</section>");
    request.error({
        status: 403,
        responseText: "<section>Access denied</section>",
        getResponseHeader: name => name === "X-SysPass-Access-Denied" ? "1" : null
    }, "error", "Forbidden");
    assert.equal(applied, 0);
    assert.equal(ctx.requests.history.length(), 0);
    assert.deepEqual(ctx.record.contentHtml, []);
});

test("stale HTML completion hides loading without refocusing the newer screen", () => {
    const {requests, record} = setupRequests();
    const navigate = () => {
        const opts = requests.getRequestOpts();
        opts.type = "html";
        opts.navigation = true;
        opts.useLoading = true;
        requests.getActionCall(opts, () => {});
        return record.ajaxCalls.at(-1).config;
    };
    const older = navigate();
    const newer = navigate();
    newer.success("<section>Current</section>");
    newer.complete({});
    older.success("<section>Old</section>");
    older.complete({});
    assert.equal(record.loadingHide, 2);
    assert.equal(record.themeComplete, 1);
});

test("HTML completion can preserve focus during a panel refresh", function () {
    const {requests, record, sysPassApp} = setupRequests();
    const focusOptions = [];
    sysPassApp.theme.ajax.complete = preserveFocus => focusOptions.push(preserveFocus);
    for (const preserveFocus of [false, true]) {
        const opts = requests.getRequestOpts();
        opts.type = "html";
        opts.preserveFocus = preserveFocus;
        requests.getActionCall(opts, () => {});
        record.ajaxCalls.at(-1).config.complete({});
    }

    assert.deepEqual(focusOptions, [false, true]);
});

test("getActionCall intercepts JSON status 10, logs out once, skips history and callbackOk", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.url = "/index.php?r=account/search";
    opts.type = "json";
    opts.addHistory = true;
    opts.beforeApply = () => false;

    let callbackCalled = 0;
    ctx.requests.getActionCall(opts, function () {
        callbackCalled += 1;
    });

    assert.equal(ctx.record.ajaxCalls.length, 1);
    ctx.record.ajaxCalls[0].config.success({status: 10, description: "Session timed out", data: []});

    assert.equal(ctx.record.logoutCalls, 1);
    assert.equal(callbackCalled, 0);
    assert.equal(ctx.requests.history.length(), 0);
});

test("getActionCall intercepts JSON status 10 string when opts.type is html", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.url = "/index.php?r=configManager/index";
    opts.type = "html";
    opts.addHistory = true;

    let callbackCalled = 0;
    ctx.requests.getActionCall(opts, function () {
        callbackCalled += 1;
    });

    ctx.record.ajaxCalls[0].config.success('{"status":10,"description":"Session timed out","data":[]}');

    assert.equal(ctx.record.logoutCalls, 1);
    assert.equal(callbackCalled, 0);
    assert.equal(ctx.requests.history.length(), 0);
});

test("getActionCall intercepts inline logout script in html response", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.url = "/index.php?r=account/index";
    opts.type = "html";
    opts.addHistory = true;

    let callbackCalled = 0;
    ctx.requests.getActionCall(opts, function () {
        callbackCalled += 1;
    });

    ctx.record.ajaxCalls[0].config.success("  <script>sysPassApp.actions.main.logout();</script>\n");

    assert.equal(ctx.record.logoutCalls, 1);
    assert.equal(callbackCalled, 0);
    assert.equal(ctx.requests.history.length(), 0);
});

test("getActionCall does not trigger logout when active html content mentions logout text", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.url = "/index.php?r=account/view/1";
    opts.type = "html";

    let received = null;
    ctx.requests.getActionCall(opts, function (response) {
        received = response;
    });

    const html = "<div>Note: sysPassApp.actions.main.logout();</div>";
    ctx.record.ajaxCalls[0].config.success(html);

    assert.equal(ctx.record.logoutCalls, 0);
    assert.equal(received, html);
});

test("getActionCall intercepts redirected login page markup in html response", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.url = "/index.php?r=account/view/1";
    opts.type = "html";
    opts.addHistory = true;

    let callbackCalled = 0;
    ctx.requests.getActionCall(opts, function () {
        callbackCalled += 1;
    });

    ctx.record.ajaxCalls[0].config.success('<html><body><form id="frmLogin" method="post"></form></body></html>');

    assert.equal(ctx.record.logoutCalls, 1);
    assert.equal(callbackCalled, 0);
    assert.equal(ctx.requests.history.length(), 0);
});

test("getActionCall suppresses duplicate logouts, follow-up XHRs, error toasts, and theme completion during logout", function () {
    const ctx = setupRequests();

    const opts1 = ctx.requests.getRequestOpts();
    opts1.url = "/index.php?r=account/search";
    opts1.type = "json";

    const opts2 = ctx.requests.getRequestOpts();
    opts2.url = "/index.php?r=items/notifications";
    opts2.type = "html";

    let cb1 = 0;
    let cb2 = 0;
    let err2 = 0;

    ctx.requests.getActionCall(opts1, function () { cb1 += 1; });
    ctx.requests.getActionCall(opts2, function () { cb2 += 1; }, function () { err2 += 1; });

    ctx.record.ajaxCalls[0].config.success({status: 10, description: "expired"});
    // Second in-flight request completes or errors while redirect is pending
    ctx.record.ajaxCalls[1].config.success("<div>stale</div>");
    ctx.record.ajaxCalls[1].config.error({responseText: "aborted"}, "error", "Internal Server Error");
    ctx.record.ajaxCalls[1].config.complete({responseJSON: {data: {html: "<div/>"}}});

    // Attempting to fire another request after logout started is ignored
    const opts3 = ctx.requests.getRequestOpts();
    opts3.url = "/index.php?r=items/notifications";
    ctx.requests.getActionCall(opts3, function () {});

    assert.equal(ctx.record.ajaxCalls.length, 2);
    assert.equal(ctx.record.logoutCalls, 1);
    assert.equal(cb1, 0);
    assert.equal(cb2, 0);
    assert.equal(err2, 0);
    assert.equal(ctx.record.errorToasts.length, 0);
    assert.equal(ctx.record.contentHtml.length, 0);
    assert.equal(ctx.record.themeComplete, 0);
    assert.equal(ctx.record.loadingHide, 1);
});

test("getActionCall suppresses error toast on aborted requests and triggers logout on error payload status 10", function () {
    const ctx = setupRequests();

    const optsAbort = ctx.requests.getRequestOpts();
    optsAbort.url = "/index.php?r=items/notifications";
    ctx.requests.getActionCall(optsAbort, function () {});
    ctx.record.ajaxCalls[0].config.error({responseText: ""}, "abort", "abort");

    assert.equal(ctx.record.errorToasts.length, 0);
    assert.equal(ctx.record.logoutCalls, 0);

    const optsTimeoutErr = ctx.requests.getRequestOpts();
    optsTimeoutErr.url = "/index.php?r=account/search";
    ctx.requests.getActionCall(optsTimeoutErr, function () {});
    ctx.record.ajaxCalls[1].config.error({responseJSON: {status: 10}}, "parsererror", "");

    assert.equal(ctx.record.logoutCalls, 1);
    assert.equal(ctx.record.errorToasts.length, 0);
});

test("getActionCall preserves status normalization, history, and callback execution for active sessions", function () {
    const ctx = setupRequests();
    const opts = ctx.requests.getRequestOpts();
    opts.url = "/index.php?r=account/view/1";
    opts.type = "html";
    opts.addHistory = true;

    let received = null;
    ctx.requests.getActionCall(opts, function (response) {
        received = response;
    });

    ctx.record.ajaxCalls[0].config.success("<div>account details</div>");
    ctx.record.ajaxCalls[0].config.complete({});

    assert.equal(received, "<div>account details</div>");
    assert.equal(ctx.requests.history.length(), 1);
    assert.equal(ctx.record.logoutCalls, 0);
    assert.equal(ctx.record.themeComplete, 1);

    const jsonOpts = ctx.requests.getRequestOpts();
    jsonOpts.url = "/index.php?r=items/notifications";
    jsonOpts.type = "json";
    let jsonReceived = null;
    ctx.requests.getActionCall(jsonOpts, function (response) {
        jsonReceived = response;
    });
    ctx.record.ajaxCalls[1].config.success({status: "OK", data: {count: 0}});

    assert.equal(jsonReceived.status, 0);
    assert.equal(ctx.record.logoutCalls, 0);
});

test("search session expiry clears protected content without rendering login markup or retry", t => {
    const previous = globalThis.sysPassApp;
    t.after(() => { globalThis.sysPassApp = previous; });
    for (const expire of [
        ajax => ajax.success({status: 10}),
        ajax => ajax.error({status: 200, responseText: '<form id="frmLogin"></form>'}, "parsererror")
    ]) {
        const events = [];
        const content = {replaceChildren() { events.push("clear"); }};
        const {requests, record, sysPassApp} = setupRequests({content});
        globalThis.sysPassApp = sysPassApp;
        sysPassApp.requests = requests;
        sysPassApp.sk = {get: () => ""};
        sysPassApp.util.getUrl = () => "/index.php?r=account/search";
        const form = {find: () => ({val() {}}), data: () => "account/search", serialize: () => ""};
        searchActions(form, requests.getActionCall, {
            loading() {}, cancel() {},
            render: () => events.push("render"), fail: () => events.push("retry")
        }).search();
        expire(record.ajaxCalls[0].config);
        assert.deepEqual(events, ["clear"]);
        assert.equal(record.logoutCalls, 1);
    }
});

test("expired attachment and reveal requests force sign-in even after the detail was replaced", t => {
    t.after(() => { delete globalThis.sysPass.viewBinders; });
    for (const [route, type] of [["accountFile/list/42", "html"], ["account/viewPass/42/0", "json"]]) {
        const events = [];
        const content = {replaceChildren() { events.push("clear"); }};
        const {requests, record, sysPassApp} = setupRequests({content});
        sysPass.viewBinders = {unmount: () => events.push("unmount")};
        sysPassApp.actions.main.logout = forced => events.push(forced ? "forced" : "logout");
        const opts = Object.assign(requests.getRequestOpts(), {
            method: "get", type, url: "/index.php?r=" + route, isCurrent: () => false
        });
        requests.getActionCall(opts, () => events.push("render"), () => events.push("retry"));
        const {config} = record.ajaxCalls[0];
        if (type === "html") config.success('{"status":10}');
        else config.error({status: 403, getResponseHeader: name => name === "X-SysPass-Session-Ended" ? "1" : null});
        assert.deepEqual(events, ["unmount", "clear", "forced"]);
    }
});

test("a revoked session clears the mounted view before forced logout even on a stale Fragment", t => {
    const events = [];
    const content = {replaceChildren() { events.push("clear"); }};
    const {requests, record, sysPassApp} = setupRequests({content});
    globalThis.location = new URL("https://localhost");
    globalThis.sysPass.viewBinders = {unmount(node) {
        assert.equal(node, content);
        events.push("unmount");
    }};
    sysPassApp.actions.main.logout = forced => events.push(forced ? "forced" : "logout");
    t.after(() => {
        delete globalThis.location;
        delete globalThis.sysPass.viewBinders;
    });

    function dispatch() {
        const route = "account/viewFragment/42";
        const opts = Object.assign(requests.getRequestOpts(), {
            method: "get", url: "/index.php?r=" + route, fragment: {route}, navigation: true
        });
        requests.getActionCall(opts, () => events.push("apply"), () => events.push("denied"));
        return record.ajaxCalls.at(-1).config;
    }

    const denied = {status: 403, responseJSON: {status: "ERROR"}};
    dispatch().error(denied, "error");
    assert.deepEqual(events, ["denied"]);
    const stale = dispatch();
    const newer = dispatch();
    stale.error({...denied, getResponseHeader: name => name === "X-SysPass-Session-Ended" ? "1" : null}, "error");
    newer.success({status: "OK"});
    assert.deepEqual(events, ["denied", "unmount", "clear", "forced"]);
    assert.deepEqual(record.errorToasts, []);
});

test("only the expected successful same-origin Fragment reaches the binder and history", t => {
    const {requests, record} = setupRequests();
    const origin = "https://localhost";
    const route = "/index.php?r=account/viewFragment/42";
    globalThis.location = new URL(origin);
    globalThis.XMLHttpRequest = class {};
    const parsed = [];
    globalThis.sysPass.viewBinders = {fragment(response, {id}) {
        parsed.push(id);
        return response.status === "OK" && response.data.renderedMarkup === "fixture" ? {id} : null;
    }};
    t.after(() => {
        delete globalThis.location;
        delete globalThis.XMLHttpRequest;
        delete globalThis.sysPass.viewBinders;
    });

    const applied = [];
    function dispatch(url = route) {
        const opts = Object.assign(requests.getRequestOpts(), {
            method: "get", url, fragment: {route: "account/viewFragment/42", view: "account-view", id: 42}, addHistory: true, navigation: true
        });
        requests.getActionCall(opts, root => applied.push(root));
        return record.ajaxCalls.at(-1)?.config;
    }

    dispatch("https://other.invalid" + route);
    dispatch("/index.php?r=account/view/42");
    assert.equal(record.ajaxCalls.length, 0);
    function reply(config, responseURL, type = "application/json", status = 200) {
        Object.assign(config.xhr(), {status, responseURL, getResponseHeader: () => type});
        config.success({status: "OK", data: {renderedMarkup: "fixture"}});
    }
    const stale = dispatch();
    reply(dispatch(), origin + route + "&r=account/view");
    reply(dispatch(), origin + route + "1");
    reply(dispatch(), "https://other.invalid" + route);
    reply(dispatch(), origin + route, "text/html");
    reply(dispatch(), origin + route, "application/json", 203);
    reply(stale, origin + route);
    assert.deepEqual(parsed, []);
    assert.deepEqual(applied, []);
    assert.equal(requests.history.length(), 0);
    reply(dispatch(), origin + route + "&_=1");
    assert.deepEqual(parsed, [42]);
    assert.deepEqual(applied, [{id: 42}]);
    assert.equal(requests.history.length(), 1);
});
