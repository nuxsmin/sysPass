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

export function clearPasswords(root) {
    // Revealed passwords can be text inputs. Prefilled custom fields also retain a reset value.
    const passwords = root.querySelectorAll('input[type="password"], input.passwordfield__input, '
        + 'input.passwordfield__input-show, input[data-pass], input[data-encrypted-pass]');
    for (const field of passwords) {
        field.value = "";
        field.removeAttribute("value");
        delete field.dataset.pass;
        delete field.dataset.encryptedPass;
        delete field.dataset.length;
    }
}

export function disposeForm(root) {
    clearPasswords(root);
    $(root).find(".password-datefield__input").bootstrapMaterialDatePicker("destroy");
    for (const select of root.querySelectorAll("select")) select.selectize?.destroy();
    downgrade(root);
}
