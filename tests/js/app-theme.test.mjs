// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org
import assert from "node:assert/strict";
import {createRequire} from "node:module";
import test from "node:test";
import {bindControls} from "../../public/js/views/search-controls.mjs";
import {setupSearch} from "../../public/js/views/account-search.mjs";

globalThis.sysPass = {};
globalThis.jQuery = undefined;

const require = createRequire(import.meta.url);
require("../../app/modules/web/themes/material-blue/js/app-theme.js");
require("../../public/js/view-binders.min.js");

function createFakeDom() {
    class FakeElement {
        constructor(tagName, attrs = {}) {
            this.tagName = tagName.toLowerCase();
            this.attrs = {};
            this.dataset = {};
            this.classes = new Set();
            this.children = [];
            this.parentNode = null;
            this.listeners = {};
            this.style = {};
            this.value = "";
            this.textContent = "";
            this.hidden = false;
            this.validationMessage = "";

            for (const [k, v] of Object.entries(attrs)) {
                this.setAttribute(k, v);
            }
        }

        setCustomValidity(message) {
            this.validationMessage = String(message || "");
        }

        setAttribute(key, value) {
            const strVal = String(value);
            this.attrs[key] = strVal;
            if (key === "id") {
                this.id = strVal;
            } else if (key === "class") {
                this.classes = new Set(strVal.split(/\s+/).filter(Boolean));
            } else if (key === "value") {
                this.value = strVal;
            } else if (key.startsWith("data-")) {
                const camel = key.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                this.dataset[camel] = strVal;
            }
        }

        getAttribute(key) {
            if (key === "class") {
                return Array.from(this.classes).join(" ");
            }
            if (key === "value") {
                return this.value;
            }
            return Object.prototype.hasOwnProperty.call(this.attrs, key) ? this.attrs[key] : undefined;
        }

        removeAttribute(key) {
            delete this.attrs[key];
            if (key.startsWith("data-")) {
                const camel = key.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase());
                delete this.dataset[camel];
            }
        }

        appendChild(child) {
            if (child.parentNode) {
                child.parentNode.removeChild(child);
            }
            child.parentNode = this;
            this.children.push(child);
            return child;
        }

        prependChild(child) {
            if (child.parentNode) {
                child.parentNode.removeChild(child);
            }
            child.parentNode = this;
            this.children.unshift(child);
            return child;
        }

        insertAfter(newChild, refChild) {
            if (newChild.parentNode) {
                newChild.parentNode.removeChild(newChild);
            }
            const idx = this.children.indexOf(refChild);
            newChild.parentNode = this;
            if (idx === -1) {
                this.children.push(newChild);
            } else {
                this.children.splice(idx + 1, 0, newChild);
            }
            return newChild;
        }

        removeChild(child) {
            const idx = this.children.indexOf(child);
            if (idx !== -1) {
                this.children.splice(idx, 1);
                child.parentNode = null;
            }
        }

        matches(selector) {
            if (selector.includes(",")) {
                return selector.split(",").some((sub) => this.matches(sub));
            }
            const parts = selector.trim().split(/\s+/);
            const simple = parts[parts.length - 1];
            const m = simple.match(/^([a-z0-9*]+)?((?:[#.][a-zA-Z0-9_-]+|\[[^\]]+\])*)$/);
            if (!m) {
                return false;
            }
            const tag = m[1];
            const rest = m[2] || "";
            if (tag && tag !== "*" && this.tagName !== tag.toLowerCase()) {
                return false;
            }
            const tokens = rest.match(/[#.][a-zA-Z0-9_-]+|\[[^\]]+\]/g) || [];
            for (const tok of tokens) {
                if (tok.startsWith("#")) {
                    if (this.attrs.id !== tok.slice(1)) return false;
                } else if (tok.startsWith(".")) {
                    if (!this.classes.has(tok.slice(1))) return false;
                } else if (tok.startsWith("[")) {
                    const eqIdx = tok.indexOf("=");
                    if (eqIdx === -1) {
                        const attrName = tok.slice(1, -1);
                        if (this.getAttribute(attrName) === undefined) return false;
                    } else {
                        const attrName = tok.slice(1, eqIdx);
                        const attrVal = tok.slice(eqIdx + 1, -1).replace(/^['"]|['"]$/g, "");
                        if (this.getAttribute(attrName) !== attrVal) return false;
                    }
                }
            }
            return true;
        }

        queryAll(selector) {
            const results = [];
            for (const sub of selector.split(",")) {
                const trimmed = sub.trim();
                const parts = trimmed.split(/\s+/);
                const walk = (node) => {
                    for (const child of node.children) {
                        if (parts.length === 1) {
                            if (child.matches(trimmed)) {
                                results.push(child);
                            }
                        } else if (child.matches(parts[parts.length - 1])) {
                            let cur = child.parentNode;
                            let idx = parts.length - 2;
                            while (cur && idx >= 0) {
                                if (cur.matches(parts[idx])) {
                                    idx -= 1;
                                }
                                cur = cur.parentNode;
                            }
                            if (idx < 0) {
                                results.push(child);
                            }
                        }
                        walk(child);
                    }
                };
                walk(this);
            }
            return results;
        }
    }

    function parseHtml(html) {
        const nodes = [];
        const stack = [];
        const regex = /<\/?([a-zA-Z0-9]+)([^>]*)>|([^<]+)/g;
        let match;
        while ((match = regex.exec(html)) !== null) {
            if (match[3] !== undefined) {
                const txt = match[3].trim();
                if (txt && stack.length > 0) {
                    stack[stack.length - 1].textContent += txt;
                }
                continue;
            }
            const full = match[0];
            const tag = match[1].toLowerCase();
            const rawAttrs = match[2] || "";
            if (full.startsWith("</")) {
                if (stack.length > 0 && stack[stack.length - 1].tagName === tag) {
                    const closed = stack.pop();
                    if (stack.length === 0) {
                        nodes.push(closed);
                    }
                }
            } else {
                const el = new FakeElement(tag);
                const attrRe = /([a-zA-Z0-9_-]+)\s*=\s*(?:"([^"]*)"|'([^']*)')/g;
                let am;
                while ((am = attrRe.exec(rawAttrs)) !== null) {
                    el.setAttribute(am[1], am[2] !== undefined ? am[2] : am[3]);
                }
                const selfClosing = rawAttrs.trim().endsWith("/") || tag === "input";
                if (stack.length > 0) {
                    stack[stack.length - 1].appendChild(el);
                }
                if (selfClosing) {
                    if (stack.length === 0) {
                        nodes.push(el);
                    }
                } else {
                    stack.push(el);
                }
            }
        }
        while (stack.length > 0) {
            const top = stack.pop();
            if (stack.length === 0) {
                nodes.push(top);
            }
        }
        return nodes;
    }

    class JQ {
        constructor(els) {
            this.elements = Array.isArray(els) ? els.filter(Boolean) : (els ? [els] : []);
            this.length = this.elements.length;
            this.elements.forEach((el, idx) => {
                this[idx] = el;
            });
        }

        each(cb) {
            this.elements.forEach((el, idx) => cb.call(el, idx, el));
            return this;
        }

        find(selector) {
            const found = [];
            this.elements.forEach((el) => {
                found.push(...el.queryAll(selector));
            });
            return new JQ(found);
        }

        parent() {
            return new JQ(this.elements.map((el) => el.parentNode).filter(Boolean));
        }

        closest(selector) {
            const found = [];
            this.elements.forEach((el) => {
                let cur = el.parentNode;
                while (cur) {
                    if (cur.matches && cur.matches(selector)) {
                        found.push(cur);
                        break;
                    }
                    cur = cur.parentNode;
                }
            });
            return new JQ(found);
        }

        next(selector) {
            const found = [];
            this.elements.forEach((el) => {
                if (!el.parentNode) return;
                const siblings = el.parentNode.children;
                const idx = siblings.indexOf(el);
                if (idx !== -1 && idx + 1 < siblings.length) {
                    const nxt = siblings[idx + 1];
                    if (!selector || nxt.matches(selector)) {
                        found.push(nxt);
                    }
                }
            });
            return new JQ(found);
        }

        after(content) {
            const nodes = typeof content === "string" ? parseHtml(content) : content.elements;
            this.elements.forEach((el) => {
                if (!el.parentNode) return;
                let ref = el;
                nodes.forEach((n) => {
                    el.parentNode.insertAfter(n, ref);
                    ref = n;
                });
            });
            return this;
        }

        prepend(content) {
            const nodes = typeof content === "string" ? parseHtml(content) : content.elements;
            this.elements.forEach((el) => {
                for (let i = nodes.length - 1; i >= 0; i -= 1) {
                    el.prependChild(nodes[i]);
                }
            });
            return this;
        }

        attr(key, value) {
            if (value === undefined) {
                return this.elements[0] ? this.elements[0].getAttribute(key) : undefined;
            }
            this.elements.forEach((el) => el.setAttribute(key, value));
            return this;
        }

        removeAttr(key) {
            const names = key.split(/\s+/);
            this.elements.forEach((el) => names.forEach((name) => el.removeAttribute(name)));
            return this;
        }

        data(key, value) {
            const attrKey = "data-" + key.replace(/[A-Z]/g, (m) => "-" + m.toLowerCase());
            if (value === undefined) {
                const raw = this.attr(attrKey);
                if (raw === "1") return 1;
                if (raw === "0") return 0;
                return raw;
            }
            return this.attr(attrKey, value);
        }

        val(value) {
            if (value === undefined) {
                return this.elements[0] ? this.elements[0].value : undefined;
            }
            this.elements.forEach((el) => {
                el.value = String(value);
            });
            return this;
        }

        html(value) {
            if (value === undefined) {
                return this.elements[0] ? this.elements[0].textContent : "";
            }
            this.elements.forEach((el) => {
                el.textContent = String(value);
            });
            return this;
        }

        text(value) {
            return this.html(value);
        }

        empty() {
            this.elements.forEach((el) => {
                el.children.forEach((c) => {
                    c.parentNode = null;
                });
                el.children = [];
                el.textContent = "";
            });
            return this;
        }

        clone() {
            return new JQ(this.elements.map(el => new FakeElement(el.tagName, el.attrs)));
        }

        append(content) {
            const nodes = typeof content === "string"
                ? parseHtml(content)
                : (content instanceof JQ ? content.elements : [content]);
            this.elements.forEach((el) => {
                nodes.forEach((n) => el.appendChild(n));
            });
            return this;
        }

        addClass(cls) {
            this.elements.forEach((el) => {
                cls.split(/\s+/).filter(Boolean).forEach((c) => el.classes.add(c));
            });
            return this;
        }

        removeClass(cls) {
            this.elements.forEach((el) => {
                cls.split(/\s+/).filter(Boolean).forEach((c) => el.classes.delete(c));
            });
            return this;
        }

        toggleClass(cls, state) {
            if (state === undefined) {
                this.elements.forEach((el) => {
                    if (el.classes.has(cls)) {
                        el.classes.delete(cls);
                    } else {
                        el.classes.add(cls);
                    }
                });
                return this;
            }
            return state ? this.addClass(cls) : this.removeClass(cls);
        }

        hasClass(cls) {
            return this.elements.some((el) => el.classes.has(cls));
        }

        css(styles) {
            this.elements.forEach((el) => Object.assign(el.style, styles));
            return this;
        }

        show() {
            this.elements.forEach((el) => {
                el.hidden = false;
                el.style.display = "";
            });
            return this;
        }

        hide() {
            this.elements.forEach((el) => {
                el.hidden = true;
                el.style.display = "none";
            });
            return this;
        }

        is(selector) {
            if (selector === ":hidden") {
                return this.elements.some((el) => el.hidden || el.style.display === "none");
            }
            return this.elements.some((el) => el.matches(selector));
        }

        slideDown() {
            return this.show();
        }

        slideUp() {
            return this.hide();
        }

        height() {
            return 50;
        }

        offset() {
            return {top: 0};
        }

        scrollTop(val) {
            const target = this.elements[0];
            if (val !== undefined) {
                if (target) target._scrollTop = val;
                return this;
            }
            return (target && target._scrollTop) || 0;
        }

        on(events, selectorOrFn, maybeFn) {
            const handler = typeof selectorOrFn === "function" ? selectorOrFn : maybeFn;
            const delegateSelector = typeof selectorOrFn === "string" ? selectorOrFn : null;
            events.split(/\s+/).filter(Boolean).forEach((ev) => {
                const evName = ev.split(".")[0];
                this.elements.forEach((el) => {
                    el.listeners[evName] = el.listeners[evName] || [];
                    el.listeners[evName].push({handler, delegateSelector});
                });
            });
            return this;
        }

        off(events, selectorOrFn, maybeFn) {
            for (const name of events.split(" ")) {
                for (const el of this.elements) {
                    el.listeners[name] = el.listeners[name].filter(({handler}) => handler !== (maybeFn || selectorOrFn));
                }
            }
        }

        click(cb) {
            return cb ? this.on("click", cb) : this.trigger("click");
        }

        blur() {
            return this.trigger("blur");
        }

        submit() {
            return this.trigger("submit");
        }

        trigger(evName, event = {}) {
            this.elements.forEach((el) => {
                const list = el.listeners[evName] || [];
                list.forEach(({handler, delegateSelector}) => {
                    if (!delegateSelector) {
                        handler.call(el, {preventDefault: () => {}, ...event});
                    }
                });
            });
            return this;
        }

        triggerDelegated(evName, targetEl) {
            this.elements.forEach((el) => {
                const list = el.listeners[evName] || [];
                list.forEach(({handler, delegateSelector}) => {
                    if (delegateSelector && targetEl.matches(delegateSelector)) {
                        handler.call(targetEl, {preventDefault: () => {}});
                    }
                });
            });
        }
    }

    const root = new FakeElement("body");
    const windowEl = new FakeElement("window");
    const $fn = function (sel) {
        if (sel instanceof FakeElement) {
            return new JQ(sel);
        }
        if (sel instanceof JQ) {
            return sel;
        }
        if (typeof sel === "object" && sel !== null) {
            return new JQ(windowEl);
        }
        if (typeof sel === "string") {
            if (sel.trim().startsWith("<")) {
                return new JQ(parseHtml(sel));
            }
            return new JQ(root.queryAll(sel));
        }
        return new JQ([]);
    };
    $fn.Event = function (name) {
        return {type: name};
    };

    return {FakeElement, JQ, root, windowEl, $fn};
}

function setupThemeEnv(options = {}) {
    const dom = createFakeDom();
    globalThis.$ = dom.$fn;
    globalThis.window = dom.windowEl;
    globalThis.MaterialTextfield = function () {
        this.CssClasses_ = {IS_DIRTY: "is-dirty", IS_INVALID: "is-invalid"};
    };
    globalThis.componentHandler = {upgradeDom: function () {}};
    globalThis.sysPassApp = {
        config: {
            LANG: Object.assign({
                27: "Password Actions",
                28: "Generate Random Password",
                29: "Password Complexity",
                30: "Clear",
                32: "Show Password",
                34: "Copy Password",
                49: "Mark as Favorite",
                50: "Delete Favorite",
                52: "Show Favorites",
                53: "Display All",
                76: "Hide Password"
            }, options.lang || {}),
            PKI: {
                AVAILABLE: options.pkiAvailable !== undefined ? options.pkiAvailable : false
            }
        },
        encryptFormValue: options.encryptFormValue || function ($input) {
            const cipher = "ENC:" + $input.val();
            $input.val(cipher);
            $input.attr("data-length", cipher.length);
        },
        actions: options.actions || {
            account: {
                saveFavorite: function ($el, cb) {
                    cb();
                },
                sort: function () {}
            }
        },
        util: {
            uniqueId: () => options.uniqueId || "u1",
            password: {
                output: () => {},
                random: (cb) => cb("Generated#Pass123", {score: 4})
            }
        }
    };

    const log = {info: () => {}, debug: () => {}, warn: () => {}, error: () => {}};
    const theme = globalThis.sysPass.Theme(log);
    return {dom, theme};
}

test("passwordDetect creates accessible button toggle for .passwordfield__input and toggles visibility", function () {
    const {dom, theme} = setupThemeEnv();
    const form = new dom.FakeElement("form", {id: "frmAccount"});
    const fieldWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const input = new dom.FakeElement("input", {
        id: "pass",
        type: "password",
        class: "mdl-textfield__input passwordfield__input",
        value: "s3cret!"
    });
    fieldWrap.appendChild(input);
    form.appendChild(fieldWrap);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));

    const toggleButtons = form.queryAll("button.sp-password-toggle.showpass");
    assert.equal(toggleButtons.length, 1);
    assert.equal(form.queryAll("i.showpass").length, 0);

    const btn = toggleButtons[0];
    assert.equal(btn.getAttribute("type"), "button");
    assert.equal(btn.getAttribute("aria-label"), "Show Password");
    assert.equal(btn.getAttribute("aria-pressed"), "false");
    assert.equal(btn.getAttribute("id"), "password-level-pass-u1");
    assert.equal(btn.getAttribute("data-clipboard-target"), "pass-u1");
    assert.equal(btn.classes.has("clip-pass-field"), false);

    const menuBtn = form.queryAll("#menu-password-pass-u1")[0];
    assert.equal(menuBtn.getAttribute("aria-haspopup"), "menu");
    const menuList = form.queryAll("ul.mdl-menu")[0];
    assert.equal(menuList.getAttribute("role"), "menu");
    const menuItems = form.queryAll("li.mdl-menu__item");
    assert.equal(menuItems.length, 3);
    for (const item of menuItems) {
        assert.equal(item.getAttribute("role"), "menuitem");
        assert.equal(item.children[0].getAttribute("aria-hidden"), "true");
    }

    btn.dataset.levelMsg = "High level";
    dom.$fn(btn).trigger("focus");
    assert.equal(btn.getAttribute("title"), "High level (Show Password)");

    dom.$fn(btn).trigger("click");
    assert.equal(input.getAttribute("type"), "text");
    assert.equal(btn.getAttribute("aria-pressed"), "true");
    assert.equal(btn.getAttribute("aria-label"), "Hide Password");
    assert.equal(btn.children[0].textContent, "visibility_off");

    dom.$fn(btn).trigger("click");
    assert.equal(input.getAttribute("type"), "password");
    assert.equal(btn.getAttribute("aria-pressed"), "false");
    assert.equal(btn.getAttribute("aria-label"), "Show Password");
    assert.equal(btn.children[0].textContent, "visibility");
});

test("password toggle safely reveals plaintext and restores/re-encrypts PKI ciphertext on hide and submit", function () {
    const encryptedValues = [];
    const {dom, theme} = setupThemeEnv({
        pkiAvailable: true,
        encryptFormValue: function ($input) {
            const cipher = "PKI[" + $input.val() + "]";
            encryptedValues.push($input.val());
            $input.val(cipher);
            $input.attr("data-length", cipher.length);
        }
    });
    const form = new dom.FakeElement("form", {id: "frmAccount"});
    const fieldWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const input = new dom.FakeElement("input", {
        id: "pass",
        type: "password",
        class: "mdl-textfield__input passwordfield__input",
        value: "myPlainPass"
    });
    fieldWrap.appendChild(input);
    form.appendChild(fieldWrap);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));
    const btn = form.queryAll("button.sp-password-toggle.showpass")[0];

    // Simulate PKI blur encryption already having replaced value
    input.dataset.pass = "myPlainPass";
    input.value = "PKI[myPlainPass]";
    input.setAttribute("data-length", String("PKI[myPlainPass]".length));

    // Reveal shows plaintext, not ciphertext
    dom.$fn(btn).trigger("click");
    assert.equal(input.getAttribute("type"), "text");
    assert.equal(input.value, "myPlainPass");

    // Hide when unmodified restores exact ciphertext without re-encrypting
    dom.$fn(btn).trigger("click");
    assert.equal(input.getAttribute("type"), "password");
    assert.equal(input.value, "PKI[myPlainPass]");
    assert.equal(encryptedValues.length, 0);

    // Reveal, edit plaintext, and submit form while still revealed -> masks and re-encrypts
    dom.$fn(btn).trigger("click");
    assert.equal(input.getAttribute("type"), "text");
    input.value = "updatedPass";
    dom.$fn(form).trigger("submit");
    assert.equal(input.getAttribute("type"), "password");
    assert.equal(input.value, "PKI[updatedPass]");
    assert.deepEqual(encryptedValues, ["updatedPass"]);

    // Generating random password while revealed updates visible value too
    dom.$fn(btn).trigger("click");
    theme.password(dom.$fn(input));
    assert.equal(input.value, "Generated#Pass123");
});

test("passwordDetect creates accessible button toggles for .passwordfield__input-show and clipboard", function () {
    const {dom, theme} = setupThemeEnv();
    const form = new dom.FakeElement("form", {id: "frmCustom"});
    const fieldWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const input = new dom.FakeElement("input", {
        id: "cf1",
        type: "password",
        class: "mdl-textfield__input passwordfield__input-show",
        "data-clipboard": "1",
        value: "customSecret"
    });
    fieldWrap.appendChild(input);
    form.appendChild(fieldWrap);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));

    const toggleButtons = form.queryAll("button.sp-password-toggle.showpass");
    const clipButtons = form.queryAll("button.sp-password-toggle.clip-pass-icon");
    assert.equal(toggleButtons.length, 1);
    assert.equal(clipButtons.length, 1);
    assert.equal(form.queryAll("i.showpass").length, 0);

    dom.$fn(toggleButtons[0]).trigger("click");
    assert.equal(input.getAttribute("type"), "text");
    assert.equal(toggleButtons[0].getAttribute("aria-pressed"), "true");
});

test("public-link password reveal toggles without encrypting or changing its value", function () {
    const encrypted = [];
    const {dom, theme} = setupThemeEnv({encryptFormValue: input => encrypted.push(input.val())});
    const container = new dom.FakeElement("div", {id: "actions"});
    const wrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const input = new dom.FakeElement("input", {
        id: "password", type: "password", value: "synthetic-secret",
        class: "mdl-textfield__input passwordfield__input-show passwordfield__no-pki"
    });
    wrap.appendChild(input);
    container.appendChild(wrap);
    dom.root.appendChild(container);
    theme.passwordDetect(dom.$fn(container));
    const button = container.queryAll("button.sp-password-toggle.showpass")[0];
    assert.ok(button);
    assert.equal(input.getAttribute("type"), "password");
    assert.equal(button.getAttribute("aria-pressed"), "false");
    dom.$fn(button).trigger("click");
    assert.equal(input.getAttribute("type"), "text");
    assert.equal(button.getAttribute("aria-pressed"), "true");
    dom.$fn(button).trigger("click");
    assert.equal(input.getAttribute("type"), "password");
    assert.equal(button.getAttribute("aria-pressed"), "false");
    assert.equal(input.value, "synthetic-secret");
    assert.deepEqual(encrypted, []);
});

test("search controls uses sp-color-text--warning on row favorite indicators and indigo active state on toolbar filter", function () {
    const {dom, theme} = setupThemeEnv();
    const frmSearch = new dom.FakeElement("form", {id: "frmSearch"});
    const searchFavBtn = new dom.FakeElement("button", {class: "icon-searchfav"});
    const searchFavIcon = new dom.FakeElement("i", {class: "material-icons"});
    const searchFavInput = new dom.FakeElement("input", {name: "searchfav", value: "0"});
    const clearBtn = new dom.FakeElement("button", {class: "btn-clear"});
    const showFilter = new dom.FakeElement("i", {class: "show-filter"});
    const tagsSelect = new dom.FakeElement("select", {id: "tags"});
    tagsSelect.selectedIndex = -1;
    tagsSelect.selectize = {addItem: () => {}};
    const tagsBar = new dom.FakeElement("div", {class: "search-filters-tags"});
    searchFavBtn.appendChild(searchFavIcon);
    frmSearch.appendChild(searchFavBtn);
    frmSearch.appendChild(searchFavInput);
    frmSearch.appendChild(clearBtn);
    frmSearch.appendChild(showFilter);
    frmSearch.appendChild(tagsSelect);
    frmSearch.appendChild(tagsBar);

    const resContent = new dom.FakeElement("div", {id: "res-content"});
    const favRowIcon = new dom.FakeElement("i", {class: "material-icons icon-favorite", "data-status": "on"});
    resContent.appendChild(favRowIcon);
    dom.root.appendChild(frmSearch);
    dom.root.appendChild(resContent);

    bindControls(dom.$fn(frmSearch), dom.$fn(resContent), sysPassApp.actions.account, ($el, ...args) => $el.on(...args));

    dom.$fn(searchFavBtn).trigger("click");
    assert.equal(searchFavBtn.classes.has("is-active"), true);
    assert.equal(searchFavIcon.classes.has("sp-color-text--warning"), false);
    assert.equal(searchFavIcon.classes.has("mdl-color-text--amber-A200"), false);

    dom.$fn(frmSearch).trigger("reset");
    assert.equal(searchFavBtn.classes.has("is-active"), false);
    assert.equal(searchFavIcon.classes.has("sp-color-text--warning"), false);

    dom.$fn(resContent).triggerDelegated("click", favRowIcon);
    assert.equal(favRowIcon.classes.has("sp-color-text--warning"), true);
    assert.equal(favRowIcon.classes.has("mdl-color-text--amber-A100"), false);
});

test("setFixedMenu toggles .is-fixed class rather than hardcoded inline colors", function () {
    const {dom, theme} = setupThemeEnv();
    const actionBar = new dom.FakeElement("div", {id: "actions-bar"});
    const actionLogo = new dom.FakeElement("div", {id: "actions-bar-logo"});
    actionBar.appendChild(actionLogo);
    dom.root.appendChild(actionBar);

    assert.equal(typeof theme.setFixedMenu, "function");
    theme.setFixedMenu();

    dom.windowEl._scrollTop = 100;
    dom.$fn(dom.windowEl).trigger("scroll");
    assert.equal(actionBar.classes.has("is-fixed"), true);
    assert.equal(actionBar.style.backgroundColor, undefined);
    assert.equal(actionBar.style.borderBottom, undefined);

    dom.windowEl._scrollTop = 0;
    dom.$fn(dom.windowEl).trigger("scroll");
    assert.equal(actionBar.classes.has("is-fixed"), false);
});

test("passwordDetect synchronizes label[for], sets options menu aria-label, and validates repeat password mismatch", function () {
    const {dom, theme} = setupThemeEnv({uniqueId: "u2"});
    const form = new dom.FakeElement("form", {id: "frmUpdUsrPass"});

    const passDescLabel = new dom.FakeElement("label", {for: "password"});
    const passWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const passInput = new dom.FakeElement("input", {
        id: "password",
        name: "password",
        type: "password",
        class: "mdl-textfield__input passwordfield__input",
        value: ""
    });
    const passFloatLabel = new dom.FakeElement("label", {for: "password", class: "mdl-textfield__label"});
    passWrap.appendChild(passInput);
    passWrap.appendChild(passFloatLabel);

    const repeatDescLabel = new dom.FakeElement("label", {for: "password_repeat"});
    const repeatWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const repeatInput = new dom.FakeElement("input", {
        id: "password_repeat",
        name: "password_repeat",
        type: "password",
        "data-mismatch-msg": "Passwords do not match",
        class: "mdl-textfield__input",
        value: ""
    });
    const repeatFloatLabel = new dom.FakeElement("label", {for: "password_repeat", class: "mdl-textfield__label"});
    const matchError = new dom.FakeElement("div", {class: "sp-field-error sp-password-match-error", hidden: "hidden"});
    repeatWrap.appendChild(repeatInput);
    repeatWrap.appendChild(repeatFloatLabel);

    form.appendChild(passDescLabel);
    form.appendChild(passWrap);
    form.appendChild(repeatDescLabel);
    form.appendChild(repeatWrap);
    form.appendChild(matchError);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));

    assert.equal(passInput.getAttribute("id"), "password-u2");
    assert.equal(passDescLabel.getAttribute("for"), "password-u2");
    assert.equal(passFloatLabel.getAttribute("for"), "password-u2");

    assert.equal(repeatInput.getAttribute("id"), "password-u2_repeat");
    assert.equal(repeatDescLabel.getAttribute("for"), "password-u2_repeat");
    assert.equal(repeatFloatLabel.getAttribute("for"), "password-u2_repeat");

    const menuBtn = form.queryAll("#menu-password-password-u2")[0];
    assert.ok(menuBtn);
    assert.equal(menuBtn.getAttribute("aria-label"), "Password Actions");

    passInput.value = "Secret123!";
    dom.$fn(passInput).trigger("keyup");
    repeatInput.value = "Mismatch!";
    dom.$fn(repeatInput).trigger("keyup");

    assert.equal(matchError.textContent, "Passwords do not match");
    assert.equal(matchError.getAttribute("hidden"), undefined);
    assert.equal(repeatWrap.classes.has("is-invalid"), true);

    repeatInput.value = "Secret123!";
    dom.$fn(repeatInput).trigger("keyup");
    assert.equal(matchError.textContent, "");
    assert.equal(matchError.getAttribute("hidden"), "hidden");
    assert.equal(repeatWrap.classes.has("is-invalid"), false);
});

test("passwordDetect supports R-suffix repeat field (masterpasswordR) for mismatch, generator, and reset", function () {
    const {dom, theme} = setupThemeEnv({uniqueId: "u3"});
    const form = new dom.FakeElement("form", {id: "frmInstall"});

    const passWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const passLabel = new dom.FakeElement("label", {for: "masterpassword", class: "mdl-textfield__label"});
    const passInput = new dom.FakeElement("input", {
        id: "masterpassword",
        name: "masterpassword",
        type: "password",
        class: "mdl-textfield__input passwordfield__input",
        value: ""
    });
    passWrap.appendChild(passLabel);
    passWrap.appendChild(passInput);

    const repeatWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const repeatLabel = new dom.FakeElement("label", {for: "masterpasswordR", class: "mdl-textfield__label"});
    const repeatInput = new dom.FakeElement("input", {
        id: "masterpasswordR",
        name: "masterpasswordr",
        type: "password",
        "data-mismatch-msg": "Passwords do not match",
        class: "mdl-textfield__input",
        value: ""
    });
    const matchError = new dom.FakeElement("div", {class: "sp-field-error sp-password-match-error", hidden: "hidden"});
    repeatWrap.appendChild(repeatLabel);
    repeatWrap.appendChild(repeatInput);

    form.appendChild(passWrap);
    form.appendChild(repeatWrap);
    form.appendChild(matchError);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));

    assert.equal(passInput.getAttribute("id"), "masterpassword-u3");
    assert.equal(passLabel.getAttribute("for"), "masterpassword-u3");
    assert.equal(repeatInput.getAttribute("id"), "masterpassword-u3R");
    assert.equal(repeatLabel.getAttribute("for"), "masterpassword-u3R");

    passInput.value = "MasterPass#2026";
    dom.$fn(passInput).trigger("input");
    repeatInput.value = "WrongRepeat";
    dom.$fn(repeatInput).trigger("input");

    assert.equal(matchError.textContent, "Passwords do not match");
    assert.equal(matchError.getAttribute("hidden"), undefined);
    assert.equal(repeatWrap.classes.has("is-invalid"), true);
    assert.equal(repeatInput.getAttribute("aria-invalid"), "true");
    assert.equal(repeatInput.validationMessage, "Passwords do not match");

    // Clearing primary while repeat still has a value keeps mismatch error active
    passInput.value = "";
    dom.$fn(passInput).trigger("input");
    assert.equal(matchError.textContent, "Passwords do not match");
    assert.equal(repeatInput.validationMessage, "Passwords do not match");

    const passGenItem = form.queryAll("li.passGen")[0];
    dom.$fn(passGenItem).trigger("click");
    assert.equal(passInput.value, "Generated#Pass123");
    assert.equal(repeatInput.value, "ENC:Generated#Pass123");
    assert.equal(matchError.getAttribute("hidden"), "hidden");
    assert.equal(repeatWrap.classes.has("is-invalid"), false);
    assert.equal(repeatInput.getAttribute("aria-invalid"), undefined);
    assert.equal(repeatInput.validationMessage, "");

    repeatInput.value = "DifferentAfterGen";
    dom.$fn(repeatInput).trigger("input");
    assert.equal(repeatInput.validationMessage, "Passwords do not match");

    repeatInput.dataset.encryptedPass = "ENC:DifferentAfterGen";
    const showButton = form.queryAll("button.showpass")[0];
    dom.$fn(showButton).trigger("click");
    assert.equal(passInput.getAttribute("type"), "text");
    const resetItem = form.queryAll("li.reset")[0];
    dom.$fn(resetItem).trigger("click");
    assert.equal(passInput.value, "");
    assert.equal(repeatInput.value, "");
    assert.equal(passInput.getAttribute("type"), "text");
    assert.equal(matchError.getAttribute("hidden"), "hidden");
    assert.equal(repeatInput.getAttribute("aria-invalid"), undefined);
    assert.equal(repeatInput.validationMessage, "");

    passInput.value = "MatchingDraft";
    dom.$fn(passInput).trigger("input");
    repeatInput.value = "MatchingDraft";
    dom.$fn(repeatInput).trigger("input");
    repeatInput.dataset.encryptedPass = "ENC:MatchingDraft";
    dom.$fn(passInput).trigger("password:clearDraft");
    assert.equal(passInput.value, "");
    assert.equal(repeatInput.value, "");
    assert.equal(passInput.getAttribute("type"), "password");
    assert.equal(passInput.dataset.pass, undefined);
    assert.equal(repeatInput.dataset.pass, undefined);
    assert.equal(repeatInput.dataset.encryptedPass, undefined);
    assert.equal(matchError.getAttribute("hidden"), "hidden");
    assert.equal(repeatInput.getAttribute("aria-invalid"), undefined);
    assert.equal(repeatInput.validationMessage, "");
});

test("passwordDetect keeps untouched required password neutral, shows error on blur/invalid, and clears on passGen", function () {
    const {dom, theme} = setupThemeEnv({uniqueId: "u4"});
    const form = new dom.FakeElement("form", {id: "frmEditPass"});

    const passWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const passLabel = new dom.FakeElement("label", {for: "password", class: "mdl-textfield__label"});
    const passInput = new dom.FakeElement("input", {
        id: "password",
        name: "password",
        type: "password",
        required: "required",
        "aria-describedby": "password-error",
        class: "mdl-textfield__input passwordfield__input",
        value: ""
    });
    const passError = new dom.FakeElement("div", {
        id: "password-error",
        class: "sp-field-error sp-password-required-error",
        "data-required-msg": "Required",
        hidden: "hidden"
    });
    passWrap.appendChild(passLabel);
    passWrap.appendChild(passInput);

    const repeatWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const repeatLabel = new dom.FakeElement("label", {for: "password_repeat", class: "mdl-textfield__label"});
    const repeatInput = new dom.FakeElement("input", {
        id: "password_repeat",
        name: "password_repeat",
        type: "password",
        required: "required",
        "aria-describedby": "password-repeat-error",
        "data-mismatch-msg": "Passwords do not match",
        "data-required-msg": "Required",
        class: "mdl-textfield__input",
        value: ""
    });
    const repeatError = new dom.FakeElement("div", {
        id: "password-repeat-error",
        class: "sp-field-error sp-password-match-error",
        hidden: "hidden"
    });
    repeatWrap.appendChild(repeatLabel);
    repeatWrap.appendChild(repeatInput);

    form.appendChild(passWrap);
    form.appendChild(passError);
    form.appendChild(repeatWrap);
    form.appendChild(repeatError);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));

    assert.equal(passWrap.classes.has("is-invalid"), false);
    assert.equal(passError.getAttribute("hidden"), "hidden");
    assert.equal(passInput.getAttribute("aria-invalid"), undefined);

    dom.$fn(passInput).trigger("blur");
    assert.equal(passWrap.classes.has("is-invalid"), true);
    assert.equal(passWrap.classes.has("is-touched"), true);
    assert.equal(passInput.getAttribute("aria-invalid"), "true");
    assert.equal(passError.textContent, "Required");
    assert.equal(passError.getAttribute("hidden"), undefined);

    passInput.value = "SyntheticPass#1";
    dom.$fn(passInput).trigger("input");
    assert.equal(passWrap.classes.has("is-invalid"), false);
    assert.equal(passInput.getAttribute("aria-invalid"), undefined);
    assert.equal(passError.textContent, "");
    assert.equal(passError.getAttribute("hidden"), "hidden");

    passInput.value = "";
    dom.$fn(passInput).trigger("invalid");
    assert.equal(passWrap.classes.has("is-invalid"), true);
    assert.equal(passInput.getAttribute("aria-invalid"), "true");
    assert.equal(passError.textContent, "Required");

    const passGenItem = form.queryAll("li.passGen")[0];
    dom.$fn(passGenItem).trigger("click");
    assert.equal(passInput.value, "Generated#Pass123");
    assert.equal(passWrap.classes.has("is-invalid"), false);
    assert.equal(passInput.getAttribute("aria-invalid"), undefined);
    assert.equal(passError.getAttribute("hidden"), "hidden");
});

test("setupDatePicker binds accessible .sp-datepicker-trigger button to dateIconClick", function () {
    const {dom, theme} = setupThemeEnv();
    globalThis.sysPassApp.config.BROWSER = {LOCALE: "en_US", TIMEZONE: "UTC"};
    globalThis.moment = {tz: () => ({format: () => "1700000000"})};

    let pickerInitCount = 0;
    let iconClicks = 0;
    dom.JQ.prototype.bootstrapMaterialDatePicker = function () {
        pickerInitCount += 1;
        return this;
    };

    const form = new dom.FakeElement("form", {id: "frmEditPass"});
    const fieldWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const dateInput = new dom.FakeElement("input", {
        id: "password_date_expire",
        name: "password_date_expire",
        type: "date",
        class: "mdl-textfield__input password-datefield__input",
        "data-dst-unix": "password_date_expire_unix",
        value: ""
    });
    const unixInput = new dom.FakeElement("input", {
        type: "hidden",
        name: "password_date_expire_unix",
        value: ""
    });
    const triggerBtn = new dom.FakeElement("button", {
        type: "button",
        class: "sp-datepicker-trigger sp-password-toggle btn-action",
        "aria-label": "Select date"
    });
    fieldWrap.appendChild(dateInput);
    fieldWrap.appendChild(unixInput);
    form.appendChild(fieldWrap);
    form.appendChild(triggerBtn);
    dom.root.appendChild(form);

    dom.$fn(dateInput).on("dateIconClick", function () {
        iconClicks += 1;
    });

    theme.viewsTriggers.common(dom.$fn(form));
    assert.equal(pickerInitCount, 1);

    dom.$fn(triggerBtn).trigger("click");
    assert.equal(iconClicks, 1);
});

test("passwordDetect resolves required error element when aria-describedby lists multiple IDs", function () {
    const {dom, theme} = setupThemeEnv({uniqueId: "u5"});
    const form = new dom.FakeElement("form", {id: "frmMultiDescribedBy"});

    const passWrap = new dom.FakeElement("div", {class: "mdl-textfield"});
    const passInput = new dom.FakeElement("input", {
        id: "password",
        name: "password",
        type: "password",
        required: "required",
        "aria-describedby": "password-help password-hint password-error",
        class: "mdl-textfield__input passwordfield__input",
        value: ""
    });
    const passError = new dom.FakeElement("div", {
        id: "password-error",
        class: "sp-field-error sp-password-required-error",
        "data-required-msg": "Required",
        hidden: "hidden"
    });
    passWrap.appendChild(passInput);
    form.appendChild(passWrap);
    form.appendChild(passError);
    dom.root.appendChild(form);

    theme.passwordDetect(dom.$fn(form));
    dom.$fn(passInput).trigger("blur");

    assert.equal(passWrap.classes.has("is-invalid"), true);
    assert.equal(passError.textContent, "Required");
    assert.equal(passError.getAttribute("hidden"), undefined);
});

test("search controls syncs #rpp readout, #btn-favorite state, button.show-filter aria-expanded, and button.icon-favorite", function () {
    const contentCalls = [];
    const sortCalls = [];
    const {dom, theme} = setupThemeEnv({
        actions: {
            getContent: (opts, view) => contentCalls.push({opts, view}),
            account: {
                saveFavorite: ($el, cb) => cb(),
                sort: ($el) => sortCalls.push($el)
            }
        }
    });

    const frmSearch = new dom.FakeElement("form", {id: "frmSearch"});
    const searchFavBtn = new dom.FakeElement("button", {id: "btn-favorite", class: "icon-searchfav", "aria-pressed": "false"});
    const searchFavIcon = new dom.FakeElement("i", {class: "material-icons"});
    searchFavBtn.appendChild(searchFavIcon);
    const searchFavInput = new dom.FakeElement("input", {name: "searchfav", value: "0"});
    const clearBtn = new dom.FakeElement("button", {id: "btn-reset", class: "btn-clear"});
    const txtSlider = new dom.FakeElement("span", {id: "txt-slider"});
    const rppInput = new dom.FakeElement("input", {id: "rpp", type: "range", value: "12"});
    const showFilterBtn = new dom.FakeElement("button", {
        id: "btn-filters",
        type: "button",
        class: "show-filter sp-filter-toggle",
        "aria-expanded": "false",
        "data-icon-down": "expand_more",
        "data-icon-up": "expand_less"
    });
    const showFilterIcon = new dom.FakeElement("i", {class: "material-icons"});
    showFilterIcon.textContent = "local_offer";
    showFilterBtn.appendChild(showFilterIcon);
    const showFilterLabel = new dom.FakeElement("span");
    showFilterLabel.textContent = "Tags";
    showFilterBtn.appendChild(showFilterLabel);
    const showFilterChevron = new dom.FakeElement("i", {class: "material-icons sp-filter-toggle__chevron"});
    showFilterChevron.textContent = "expand_more";
    showFilterBtn.appendChild(showFilterChevron);

    const selectedTagsWrap = new dom.FakeElement("div", {
        id: "search-selected-tags",
        class: "sp-searchbox__selected-tags"
    });

    const createBtn = new dom.FakeElement("button", {
        id: "btn-search-create",
        type: "button",
        class: "sp-search-create",
        "data-route": "account/create",
        "data-view": "account"
    });

    const addedTags = [];
    const removedTags = [];
    const tagsSelect = new dom.FakeElement("select", {id: "tags"});
    tagsSelect.selectedIndex = -1;
    const tagOpt = new dom.FakeElement("option", {value: "42"});
    tagOpt.textContent = "prod & ops";
    tagsSelect.options = [tagOpt];
    tagsSelect.selectize = {
        items: [],
        options: {"42": {value: "42", text: "prod & ops"}},
        addItem: (id) => {
            addedTags.push(id);
            tagsSelect.selectize.items.push(String(id));
            tagOpt.selected = true;
        },
        removeItem: (id) => {
            removedTags.push(id);
            tagsSelect.selectize.items = tagsSelect.selectize.items.filter((v) => v !== String(id));
            tagOpt.selected = false;
        },
        clear: () => {
            tagsSelect.selectize.items = [];
            tagOpt.selected = false;
        }
    };
    const tagsBar = new dom.FakeElement("div", {class: "search-filters-tags"});
    tagsBar.style.display = "none";

    frmSearch.appendChild(searchFavBtn);
    frmSearch.appendChild(searchFavInput);
    frmSearch.appendChild(clearBtn);
    frmSearch.appendChild(txtSlider);
    frmSearch.appendChild(rppInput);
    frmSearch.appendChild(showFilterBtn);
    frmSearch.appendChild(selectedTagsWrap);
    frmSearch.appendChild(createBtn);
    frmSearch.appendChild(tagsSelect);
    frmSearch.appendChild(tagsBar);

    const resContent = new dom.FakeElement("div", {id: "res-content"});
    const header = new dom.FakeElement("div", {id: "data-search-header"});
    const sortLabel = new dom.FakeElement("button", {
        type: "button",
        id: "btn-order-1",
        class: "sp-sort-label",
        "data-start": "0",
        "data-key": "1",
        "data-dir": "0"
    });
    header.appendChild(sortLabel);
    const searchRows = new dom.FakeElement("div", {id: "search-rows"});
    const favRowBtn = new dom.FakeElement("button", {
        type: "button",
        id: "btn-favorite-7",
        class: "icon-favorite",
        "aria-pressed": "false",
        "data-status": "on"
    });
    const favRowIcon = new dom.FakeElement("i", {class: "material-icons"});
    favRowBtn.appendChild(favRowIcon);
    const tagBtn = new dom.FakeElement("button", {type: "button", class: "tag", "data-tag-id": "42"});
    const emptyResetBtn = new dom.FakeElement("button", {type: "button", class: "sp-empty-reset"});
    searchRows.appendChild(favRowBtn);
    searchRows.appendChild(tagBtn);
    searchRows.appendChild(emptyResetBtn);
    resContent.appendChild(header);
    resContent.appendChild(searchRows);

    dom.root.appendChild(frmSearch);
    dom.root.appendChild(resContent);

    bindControls(dom.$fn(frmSearch), dom.$fn(resContent), sysPassApp.actions.account, ($el, ...args) => $el.on(...args));

    rppInput.value = "24";
    dom.$fn(rppInput).trigger("input");
    assert.equal(txtSlider.textContent, "24");

    dom.$fn(searchFavBtn).trigger("click");
    assert.equal(searchFavBtn.classes.has("is-active"), true);
    assert.equal(searchFavBtn.getAttribute("aria-pressed"), "true");
    assert.equal(searchFavIcon.classes.has("sp-color-text--warning"), false);
    assert.equal(searchFavIcon.textContent, "star");

    dom.$fn(frmSearch).trigger("reset");
    assert.equal(searchFavBtn.classes.has("is-active"), false);
    assert.equal(searchFavBtn.getAttribute("aria-pressed"), "false");

    dom.$fn(showFilterBtn).trigger("click");
    assert.equal(showFilterBtn.getAttribute("aria-expanded"), "true");
    assert.equal(showFilterIcon.textContent, "local_offer");
    assert.equal(showFilterChevron.textContent, "expand_less");
    assert.equal(showFilterLabel.textContent, "Tags");
    dom.$fn(showFilterBtn).trigger("click");
    assert.equal(showFilterBtn.getAttribute("aria-expanded"), "false");
    assert.equal(showFilterChevron.textContent, "expand_more");

    dom.$fn(resContent).triggerDelegated("click", favRowBtn);
    assert.equal(favRowBtn.getAttribute("aria-pressed"), "true");
    assert.equal(favRowIcon.classes.has("sp-color-text--warning"), true);
    assert.equal(favRowIcon.textContent, "star");

    // Clicking a row tag selects the tag chip and activates #btn-filters without expanding #search-filters-tags
    dom.$fn(resContent).triggerDelegated("click", tagBtn);
    assert.deepEqual(addedTags, ["42"]);
    assert.equal(showFilterBtn.getAttribute("aria-expanded"), "false");
    assert.equal(showFilterBtn.classes.has("is-active"), true);
    const selectedChips = selectedTagsWrap.queryAll("button.sp-selected-tag");
    assert.equal(selectedChips.length, 1);
    assert.equal(selectedChips[0].getAttribute("data-tag-id"), "42");

    // Removing the last focused chip returns focus to the Tags toggle.
    const tagDocument = {activeElement: selectedChips[0]};
    selectedChips[0].ownerDocument = tagDocument;
    showFilterBtn.focus = () => { tagDocument.activeElement = showFilterBtn; };
    dom.$fn(selectedTagsWrap).triggerDelegated("click", selectedChips[0]);
    assert.deepEqual(removedTags, ["42"]);
    assert.equal(showFilterBtn.classes.has("is-active"), false);
    assert.equal(selectedTagsWrap.queryAll("button.sp-selected-tag").length, 0);
    assert.ok(tagDocument.activeElement === showFilterBtn, "Tags toggle receives focus");

    // Clicking empty-state Clear filters triggers #btn-reset
    let clearTriggered = 0;
    dom.$fn(clearBtn).on("click", () => {
        clearTriggered += 1;
    });
    dom.$fn(resContent).triggerDelegated("click", emptyResetBtn);
    assert.equal(clearTriggered, 1);

    dom.$fn(resContent).triggerDelegated("click", sortLabel);
    assert.equal(sortCalls.length, 1);

    dom.$fn(createBtn).trigger("click");
    assert.deepEqual(contentCalls, [{opts: {r: "account/create"}, view: "account"}]);
});

test("favorite confirmation updates the same account after search replaces its button", function () {
    const {dom} = setupThemeEnv();
    const form = new dom.FakeElement("form");
    const rows = new dom.FakeElement("div", {id: "search-rows"});
    const button = () => rows.appendChild(new dom.FakeElement("button", {
        id: "btn-favorite-7", class: "icon-favorite", "data-status": "off", "aria-pressed": "false"
    }));
    let confirm;
    bindControls(dom.$fn(form), dom.$fn(rows), {
        saveFavorite($button, callback) {
            confirm = () => {
                $button.data("status", "on");
                callback();
            };
        }
    }, ($el, ...args) => $el.on(...args));

    const original = button();
    dom.$fn(rows).triggerDelegated("click", original);
    rows.removeChild(original);
    const replacement = button();
    confirm();
    assert.equal(replacement.getAttribute("aria-pressed"), "true");
    assert.equal(dom.$fn(replacement).data("status"), "on");
});

test("search controls ignores row tag clicks when #tags lacks selectize", function () {
    const {dom, theme} = setupThemeEnv();

    const frmSearch = new dom.FakeElement("form", {id: "frmSearch"});
    const tagsSelect = new dom.FakeElement("select", {id: "tags"});
    const tagsBar = new dom.FakeElement("div", {class: "search-filters-tags"});
    tagsBar.style.display = "none";
    const showFilterBtn = new dom.FakeElement("button", {id: "btn-filters", class: "show-filter"});

    frmSearch.appendChild(tagsSelect);
    frmSearch.appendChild(tagsBar);
    frmSearch.appendChild(showFilterBtn);

    const resContent = new dom.FakeElement("div", {id: "res-content"});
    const searchRows = new dom.FakeElement("div", {id: "search-rows"});
    const tagBtn = new dom.FakeElement("button", {type: "button", class: "tag", "data-tag-id": "42"});
    searchRows.appendChild(tagBtn);
    resContent.appendChild(searchRows);

    dom.root.appendChild(frmSearch);
    dom.root.appendChild(resContent);

    bindControls(dom.$fn(frmSearch), dom.$fn(resContent), sysPassApp.actions.account, ($el, ...args) => $el.on(...args));

    assert.doesNotThrow(() => {
        dom.$fn(resContent).triggerDelegated("click", tagBtn);
    });
});

test("search controls avoids duplicate title attributes on tooltipped favorite controls and syncs MaterialSlider on clear", function () {
    const {dom, theme} = setupThemeEnv({
        actions: {
            account: {
                saveFavorite: ($el, cb) => cb()
            }
        }
    });

    const frmSearch = new dom.FakeElement("form", {id: "frmSearch"});
    const searchFavBtn = new dom.FakeElement("button", {id: "btn-favorite", class: "icon-searchfav", "aria-pressed": "false"});
    const searchFavIcon = new dom.FakeElement("i", {class: "material-icons", "aria-hidden": "true"});
    searchFavBtn.appendChild(searchFavIcon);
    const searchFavTooltip = new dom.FakeElement("span", {for: "btn-favorite", class: "mdl-tooltip"});
    searchFavTooltip.textContent = "Show Favorites";
    const searchFavInput = new dom.FakeElement("input", {name: "searchfav", value: "0"});
    const clearBtn = new dom.FakeElement("button", {id: "btn-reset", class: "btn-clear"});
    const txtSlider = new dom.FakeElement("span", {id: "txt-slider"});
    const rppInput = new dom.FakeElement("input", {id: "rpp", type: "range", value: "12"});
    const sliderChanges = [];
    rppInput.MaterialSlider = {
        change(val) {
            sliderChanges.push(String(val));
        }
    };

    frmSearch.appendChild(searchFavBtn);
    frmSearch.appendChild(searchFavTooltip);
    frmSearch.appendChild(searchFavInput);
    frmSearch.appendChild(clearBtn);
    frmSearch.appendChild(txtSlider);
    frmSearch.appendChild(rppInput);

    const resContent = new dom.FakeElement("div", {id: "res-content"});
    const favRowBtn = new dom.FakeElement("button", {
        type: "button",
        id: "btn-favorite-7",
        class: "icon-favorite",
        "aria-pressed": "false",
        "data-status": "on"
    });
    const favRowIcon = new dom.FakeElement("i", {class: "material-icons", "aria-hidden": "true"});
    favRowBtn.appendChild(favRowIcon);
    const favRowTooltip = new dom.FakeElement("span", {for: "btn-favorite-7", class: "mdl-tooltip"});
    resContent.appendChild(favRowBtn);
    resContent.appendChild(favRowTooltip);

    dom.root.appendChild(frmSearch);
    dom.root.appendChild(resContent);

    bindControls(dom.$fn(frmSearch), dom.$fn(resContent), sysPassApp.actions.account, ($el, ...args) => $el.on(...args));

    dom.$fn(searchFavBtn).trigger("click");
    assert.equal(searchFavBtn.getAttribute("title"), undefined);
    assert.equal(searchFavIcon.getAttribute("title"), undefined);
    assert.equal(searchFavTooltip.textContent, "Display All");

    rppInput.value = "12";
    dom.$fn(frmSearch).trigger("reset");
    assert.equal(searchFavBtn.getAttribute("title"), undefined);
    assert.equal(searchFavTooltip.textContent, "Show Favorites");
    assert.deepEqual(sliderChanges, ["12"]);

    dom.$fn(resContent).triggerDelegated("click", favRowBtn);
    assert.equal(favRowBtn.getAttribute("title"), undefined);
    assert.equal(favRowTooltip.textContent, "Delete Favorite");
});

test("appearance updates the selected mode and restores system media queries", function () {
    const {theme} = setupThemeEnv();
    const elements = {
        '[data-theme-color="light"]': {},
        '[data-theme-color="dark"]': {}
    };
    const previousDocument = globalThis.document;
    globalThis.document = {
        body: {dataset: {theme: "light"}},
        querySelector: (selector) => elements[selector] ?? null
    };

    try {
        theme.setAppearanceMode("dark");
        assert.equal(document.body.dataset.theme, "dark");
        assert.equal(elements['[data-theme-color="light"]'].media, "not all");
        assert.equal(elements['[data-theme-color="dark"]'].media, "all");

        theme.setAppearanceMode("auto");
        assert.equal(document.body.dataset.theme, "auto");
        assert.equal(elements['[data-theme-color="light"]'].media, "(prefers-color-scheme: light)");
        assert.equal(elements['[data-theme-color="dark"]'].media, "(prefers-color-scheme: dark)");
    } finally {
        globalThis.document = previousDocument;
    }
});

test("LDAP results display directory values and icons as text", function () {
    const {theme} = setupThemeEnv();
    const value = "cn=<b>Operator</b> & A";
    const icon = "<em>icon</em>";
    const list = theme.html.getList([value], icon);
    const label = list.elements[0].children[0].children[0];
    assert.equal(label.children.length, 2);
    assert.equal(label.children[0].textContent, icon);
    assert.equal(label.children[1].textContent, value);
});

function searchFixture() {
    const {dom} = setupThemeEnv();
    const root = new dom.FakeElement("div");
    const add = (tag, id, attrs = {}) => root.appendChild(new dom.FakeElement(tag, {id, ...attrs}));
    const form = add("form", "frmSearch", {"data-action-route": "account/search"});
    const search = form.appendChild(new dom.FakeElement("input", {id: "search"}));
    const doc = root.ownerDocument = {activeElement: search, body: dom.root};
    const focusable = node => {
        node.focus = () => { doc.activeElement = node; };
        return node;
    };
    focusable(search);
    const start = form.appendChild(new dom.FakeElement("input", {name: "start", value: "9"}));
    const status = add("p", "search-results-status", {"data-loading": "Searching"});
    const retry = add("button", "search-retry", {hidden: ""});
    focusable(retry);
    Object.defineProperty(retry, "hidden", {get: () => retry.getAttribute("hidden") !== undefined});
    const results = add("div", "res-content");
    results.contains = node => results.queryAll("*").includes(node);
    results.querySelector = selector => results.queryAll(selector)[0];
    const control = (id, section = "search-header") => {
        const group = new dom.FakeElement("div", {id: section});
        group.querySelector = selector => group.queryAll(selector)[0];
        focusable(group.appendChild(new dom.FakeElement("button", {id})));
        return group;
    };
    results.appendChild(new dom.FakeElement("span"));
    results.append = (...nodes) => nodes.forEach(node => results.appendChild(node));
    root.querySelectorAll = results.querySelectorAll = () => [];
    dom.JQ.prototype.serialize = () => "search=example&tags[]=3&start=" + start.value;
    dom.JQ.prototype.first = function () { return new dom.JQ(this[0]); };
    componentHandler.upgradeElements = componentHandler.downgradeElements = () => {};
    sysPassApp.actions.account.clearReveal = () => {};
    sysPassApp.triggers = {views: {common() {}}};
    sysPassApp.util.getUrl = (base, {r}) => base + "?r=" + r;
    sysPassApp.sk = {get: () => ""};
    sysPassApp.config.LANG[1] = "Request failed";
    sysPassApp.msg = {out() { assert.fail("Unexpected toast"); }};
    const calls = [];
    sysPassApp.requests = {
        getRequestOpts: () => ({useLoading: true}),
        getActionCall(opts, apply, fail) {
            const callbacks = [];
            const call = {opts, apply, fail, settle: () => callbacks.forEach(fn => fn())};
            calls.push(call);
            return {always(fn) { callbacks.push(fn); }};
        }
    };
    const mount = (replacement = []) => setupSearch(root, html => {
        const summary = new dom.FakeElement("p", {class: "sp-search-empty__summary"});
        summary.textContent = html;
        return {id: "res-content", childNodes: [...replacement, summary]};
    });
    const submit = () => {
        dom.$fn(form).trigger("submit");
        return calls.at(-1);
    };
    return {mount, submit, results, status, retry, calls, start, doc, search, control, dom, form};
}

test("closing a single filter recovers Selectize blur without reopening its list", () => {
    const {mount, dom, form, doc, search} = searchFixture();
    const client = form.appendChild(new dom.FakeElement("select", {id: "client"}));
    const input = new dom.FakeElement("input");
    const settings = {openOnFocus: true};
    input.focus = () => {
        assert.equal(settings.openOnFocus, false);
        doc.activeElement = input;
    };
    client.selectize = {$control_input: $(input), settings};
    mount();
    for (const key of ["Enter", "Escape"]) {
        doc.activeElement = doc.body;
        $(input).trigger("keydown", {key});
        assert.ok(doc.activeElement === input);
        assert.equal(settings.openOnFocus, true);
    }
    search.focus();
    $(input).trigger("keydown", {key: "Enter"});
    assert.ok(doc.activeElement === search);
});

test("search retains the focused sort or pager in its own region unless focus has moved", t => {
    globalThis.CSS = {escape: id => id};
    t.after(() => delete globalThis.CSS);
    const {mount, submit, results, doc, search, control} = searchFixture();
    const sort = control("btn-order-1");
    const top = control("btn-pager-next", "search-pager-top");
    const bottom = control("btn-pager-next", "search-pager-bottom");
    const next = [sort, top, bottom];
    mount(next);
    const update = () => submit().apply({status: 0, data: {html: "Showing 2 accounts"}});
    results.appendChild(control("btn-order-1")).children[0].focus();
    update();
    assert.ok(doc.activeElement === sort.children[0]);
    bottom.children[0].focus();
    const newBottom = control("btn-pager-next", "search-pager-bottom");
    next[2] = newBottom;
    update();
    assert.ok(doc.activeElement === newBottom.children[0]);
    const last = control("btn-pager-prev", "search-pager-bottom");
    next[2] = last;
    update();
    assert.ok(doc.activeElement === last.children[0]);
    const pending = submit();
    assert.equal(pending.opts.preserveFocus, true);
    search.focus();
    pending.apply({status: 0, data: {html: "Showing 2 accounts"}});
    assert.ok(doc.activeElement === search);
});

test("failure replaces a focused result with retry and retry returns focus to search", () => {
    const {mount, submit, results, doc, search, control, retry} = searchFixture();
    mount();
    results.appendChild(control("btn-order-1")).children[0].focus();
    submit().fail();
    assert.ok(doc.activeElement === retry);
    $(retry).trigger("click");
    assert.ok(doc.activeElement === search);
    submit().fail();
    assert.ok(doc.activeElement === search);
});

test("search feedback stays local through supersession, cancellation and remount", () => {
    const {mount, submit, results, status, retry} = searchFixture();
    const dispose = mount();
    const old = submit();
    assert.equal(old.opts.useLoading, false);
    assert.equal(results.getAttribute("aria-busy"), "true");
    assert.equal(status.textContent, "Searching");
    const cancelled = submit();
    old.fail();
    old.settle();
    assert.equal(status.textContent, "Searching");
    cancelled.settle(); // Aborted by the transport, with neither application callback.
    cancelled.apply({status: 0, data: {html: "late cancellation"}});
    cancelled.fail();
    assert.equal(results.getAttribute("aria-busy"), undefined);
    assert.equal(status.textContent, "");
    assert.equal(retry.hidden, true);
    const pending = submit();
    dispose();
    assert.equal(results.getAttribute("aria-busy"), undefined);
    assert.equal(status.textContent, "");
    mount();
    const current = submit();
    pending.apply({status: 0, data: {html: "late"}});
    pending.fail();
    pending.settle();
    assert.equal(status.textContent, "Searching");
    assert.equal(results.getAttribute("aria-busy"), "true");
    current.apply({status: 0, data: {html: "Showing 0 accounts"}});
    current.settle();
    assert.equal(results.getAttribute("aria-busy"), undefined);
    assert.equal(results.children[0].textContent, "Showing 0 accounts");
    assert.equal(status.textContent, "Showing 0 accounts");
    assert.equal(retry.hidden, true);
});

test("search feedback replaces previous rows with an inline failure and retries the same page", () => {
    const {mount, submit, results, status, retry, calls, start} = searchFixture();
    mount();
    const http = submit();
    http.fail();
    http.settle();
    assert.equal(results.children.length, 0);
    assert.equal(results.getAttribute("aria-busy"), undefined);
    assert.equal(status.textContent, "Request failed");
    assert.equal(status.classes.has("sp-sr-only"), false);
    assert.equal(retry.hidden, false);
    start.value = "6";
    $(retry).trigger("click");
    assert.equal(retry.hidden, true);
    assert.equal(calls[1].opts.data, "search=example&tags[]=3&start=6");
    calls[1].apply({status: 1, description: "<b>Denied</b>", data: {html: "ignored"}});
    calls[1].settle();
    assert.equal(status.textContent, "<b>Denied</b>");
    assert.equal(results.getAttribute("aria-busy"), undefined);
    assert.equal(results.children.length, 0);
    assert.equal(retry.hidden, false);
    $(retry).trigger("click");
    assert.equal(calls[2].opts.data, calls[1].opts.data);
    calls[2].apply({status: 0, data: {html: "Showing 0 accounts"}});
    calls[2].settle();
    assert.equal(status.textContent, "Showing 0 accounts");
    assert.equal(status.classes.has("sp-sr-only"), true);
    assert.equal(retry.hidden, true);
});

test("prebuilt search binder validates roots and disposes before replacement", function () {
    const {dom} = setupThemeEnv();
    const {mount, unmount, install} = sysPass.viewBinders;
    let upgraded = 0, cleared = 0;
    let mounts = 0, destroyed = 0, downgraded = 0, aborted = 0, errors = 0;
    const calls = [];
    const removed = [];
    window.removeEventListener = (name, callback, capture) => removed.push([name, callback, capture]);
    const hide = () => {};
    const root = new dom.FakeElement("div");
    const tooltip = root.appendChild(new dom.FakeElement("span", {"data-upgraded": ",MaterialTooltip"}));
    tooltip.MaterialTooltip = {boundMouseLeaveAndScrollHandler: hide};
    const form = root.appendChild(new dom.FakeElement("form", {
        id: "frmSearch", "data-onsubmit": "account/search", "data-action-route": "account/search"
    }));
    const select = form.appendChild(new dom.FakeElement("select"));
    const global = form.appendChild(new dom.FakeElement("input", {name: "gsearch", value: "1"}));
    const label = form.appendChild(new dom.FakeElement("label", {class: "mdl-switch is-checked"}));
    label.MaterialSwitch = {off() { this.disabledByReset = true; }};
    const results = root.appendChild(new dom.FakeElement("div", {id: "res-content"}));
    root.ownerDocument = {activeElement: form};
    results.contains = () => false;
    const status = root.appendChild(new dom.FakeElement("p", {id: "search-results-status"}));
    root.querySelector = selector => root.queryAll(selector)[0];
    root.querySelectorAll = selector => root.queryAll(selector);
    results.querySelectorAll = () => [];
    const content = {children: [root], firstElementChild: root, childNodes: [root]};
    dom.JQ.prototype.serialize = () => "search=example";
    dom.JQ.prototype.prop = () => {};
    dom.JQ.prototype.first = function () { return new dom.JQ(this[0]); };
    componentHandler.upgradeElements = element => {
        assert.equal(element, root);
        upgraded++;
    };
    componentHandler.downgradeElements = () => downgraded++;
    sysPassApp.actions.account.clearReveal = () => cleared++;
    sysPassApp.triggers = {views: {common() {
        mounts++;
        select.selectize = {clear() {}, destroy() { destroyed++; }};
    }}};
    sysPassApp.requests = {
        getRequestOpts: () => ({}),
        getActionCall(opts, apply) {
            calls.push({opts, apply});
            return {always() {}, abort() { aborted++; }};
        }
    };
    sysPassApp.util.getUrl = (base, {r}) => base + "?r=" + r;
    sysPassApp.sk = {get: () => ""};
    sysPassApp.msg = {error() { errors++; }};
    const summary = new dom.FakeElement("span", {class: "sp-pager__summary"});
    summary.textContent = "Showing 1–2 of 2 accounts";
    const next = new dom.FakeElement("div", {id: "res-content"});
    next.childNodes = [summary];
    results.append = node => results.appendChild(node);
    globalThis.document = {createElement: () => ({content: {
        children: [next], childNodes: [next], firstElementChild: next
    }})};

    assert.equal(mount(content), false);
    root.dataset.spView = "toString";
    assert.equal(mount(content), false);
    root.dataset.spView = "account-search";
    assert.equal(mount(content, "account-view"), false);
    assert.equal(mount({...content, children: [root, root]}), false);
    assert.equal(mounts, 0);
    for (let cycle = 1; cycle <= 2; cycle++) {
        assert.equal(mount(content), true);
        assert.equal(mount(content), true);
        assert.equal(mounts, cycle);
        assert.equal(upgraded, cycle);
        assert.equal(install(content, next, "account-search"), false);
        assert.equal(cleared, cycle - 1);
        assert.equal(errors, cycle);
        assert.equal(destroyed, cycle - 1);
        dom.$fn(form).trigger("reset");
        assert.equal(global.value, "0");
        assert.equal(label.MaterialSwitch.disabledByReset, true);
        assert.equal(label.classes.has("is-checked"), false);
        assert.equal(calls.length, cycle);
        const {opts, apply} = calls.at(-1);
        assert.equal(opts.url, "/index.php?r=account/search");
        assert.equal(opts.isCurrent(), true);
        apply({status: 0, data: {html: "results"}});
        assert.equal(status.textContent, summary.textContent);
        unmount(content);
        unmount(content);
        assert.equal(opts.isCurrent(), false);
        apply({status: 0, data: {html: "late results"}});
        dom.$fn(form).trigger("submit");
        assert.equal(calls.length, cycle);
        assert.equal(aborted, cycle);
        assert.equal(cleared, cycle);
        assert.equal(destroyed, cycle);
        assert.equal(downgraded, cycle * 2);
        assert.equal(removed.length, cycle * 2);
        assert.deepEqual(removed.at(-2), ["scroll", hide, true]);
        assert.deepEqual(removed.at(-1), ["touchstart", hide, undefined]);
    }
});
