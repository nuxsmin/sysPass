// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import assert from "node:assert/strict";
import {readFileSync} from "node:fs";
import test from "node:test";
import {runInNewContext} from "node:vm";

function element(tagName, attributes = []) {
    const classes = new Set();
    return {
        tagName,
        children: [],
        classList: {
            add: value => classes.add(value),
            remove: value => classes.delete(value),
            contains: value => classes.has(value),
        },
        hasAttribute: attribute => attributes.includes(attribute),
        appendChild(child) {
            this.children.push(child);
            child.parentElement = this;
        },
        insertBefore(child, reference) {
            this.children.splice(this.children.indexOf(reference), 0, child);
            child.parentElement = this;
        },
        querySelector(selector) {
            return this.children.find(child => selector === ".mdl-checkbox"
                ? child.className?.split(" ").includes("mdl-checkbox")
                : child.tagName === selector);
        },
        addEventListener(name, callback) {
            this[name] = callback;
        },
    };
}

function upgradeTable(allowed, addFooter = false) {
    const source = readFileSync(new URL("../../app/modules/web/themes/material-blue/js/material.js", import.meta.url), "utf8");
    const start = source.indexOf("var MaterialDataTable =");
    const end = source.indexOf("// The component registers itself.", start);
    assert.ok(start >= 0 && end > start);

    const header = element("tr");
    header.appendChild(element("th"));
    const rows = allowed.map(value => {
        const row = element("tr", value ? [] : ["data-selection-disabled"]);
        row.appendChild(element("td"));
        return row;
    });
    const footer = element("tr");
    footer.appendChild(element("td"));
    const table = element("table");
    table.classList.add("mdl-data-table--selectable");
    table.querySelector = () => header.children[0];
    table.querySelectorAll = selector => selector === "tbody tr" ? rows : addFooter ? [footer] : [];

    runInNewContext(source.slice(start, end) + "\nnew MaterialDataTable(table);", {
        table,
        window: {},
        document: {createElement: tag => element(tag)},
        componentHandler: {
            upgradeElement(label) {
                const input = label.children[0];
                label.MaterialCheckbox = {
                    check() { input.checked = true; },
                    uncheck() { input.checked = false; },
                };
            },
        },
    });

    return {headerInput: header.children[0].children[0].children[0], rows, footer};
}

test("Select all toggles only eligible rows and skips the footer", function () {
    const {headerInput, rows, footer} = upgradeTable([true, false, true], true);
    for (const checked of [true, false]) {
        headerInput.checked = checked;
        headerInput.change();
        assert.deepEqual(rows.map(row => row.classList.contains("is-selected")), [checked, false, checked]);
    }
    assert.equal(rows[1].children[0].querySelector(".mdl-checkbox"), undefined);
    assert.equal(footer.children[0].querySelector(".mdl-checkbox"), undefined);
});

test("Select all is disabled when no row is eligible", function () {
    const {headerInput, rows} = upgradeTable([false]);
    assert.equal(headerInput.disabled, true);
    assert.equal(rows[0].children[0].querySelector(".mdl-checkbox"), undefined);
});
