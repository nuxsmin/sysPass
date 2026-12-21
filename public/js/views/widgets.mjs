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
