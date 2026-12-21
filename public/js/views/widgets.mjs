// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

export function downgrade(container) {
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

export function disposeForm(root) {
    // The theme keeps a draft while toggling input type. Clear both forms of the value.
    for (const field of root.querySelectorAll('input[type="password"], input[data-pass], input[data-encrypted-pass]')) {
        field.value = "";
        delete field.dataset.pass;
        delete field.dataset.encryptedPass;
        delete field.dataset.length;
    }
    $(root).find(".password-datefield__input").bootstrapMaterialDatePicker("destroy");
    for (const select of root.querySelectorAll("select")) select.selectize?.destroy();
    downgrade(root);
}
