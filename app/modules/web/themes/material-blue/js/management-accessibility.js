/* Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org */
(function () {
    'use strict';

    function updateTables() {
        document.querySelectorAll('.sp-management-tabs table[data-select-all-label]').forEach(function (table) {
            const header = table.querySelector('thead input[type="checkbox"]');
            const rows = Array.from(table.querySelectorAll('tbody tr[data-item-id]'));
            if (!header) return;
            header.setAttribute('aria-label', table.dataset.selectAllLabel);
            rows.forEach(function (row) {
                const checkbox = row.querySelector('input[type="checkbox"]');
                if (checkbox) {
                    const text = Array.from(row.querySelectorAll('td.cell-data'))
                        .map(function (cell) { return cell.textContent.trim(); }).filter(Boolean).join(', ');
                    checkbox.setAttribute('aria-label', table.dataset.selectRowLabel + ': ' + text);
                }
            });
            const selected = rows.filter(function (row) {
                const checkbox = row.querySelector('input[type="checkbox"]');
                return checkbox && checkbox.checked;
            }).length;
            header.checked = rows.length > 0 && selected === rows.length;
            header.indeterminate = selected > 0 && selected < rows.length;
            const label = header.closest('.mdl-checkbox');
            if (label && label.MaterialCheckbox) {
                if (header.checked) label.MaterialCheckbox.check();
                else label.MaterialCheckbox.uncheck();
                label.classList.toggle('is-indeterminate', header.indeterminate);
            }
        });
    }

    function positionMenu(container, trigger) {
        const triggerRect = trigger.getBoundingClientRect();
        const parentRect = container.parentElement.getBoundingClientRect();
        const width = container.getBoundingClientRect().width;
        const viewportWidth = document.documentElement.clientWidth;
        const rightAligned = triggerRect.right - width;
        const leftAligned = triggerRect.left;
        const left = rightAligned >= 0 ? rightAligned
            : leftAligned + width <= viewportWidth ? leftAligned
                : Math.max(0, Math.min(leftAligned, viewportWidth - width));

        container.style.left = (left - parentRect.left) + 'px';
        container.style.right = 'auto';
    }

    function updateMenus() {
        document.querySelectorAll('.sp-management-tabs .mdl-menu[role="menu"]').forEach(function (menu) {
            const container = menu.closest('.mdl-menu__container');
            const trigger = document.getElementById(menu.getAttribute('for'));
            if (!container || !trigger || container.dataset.spMenuObserved) return;
            const sync = function () {
                const visible = container.classList.contains('is-visible');
                if (visible) positionMenu(container, trigger);
                else if (menu.contains(document.activeElement)) trigger.focus();
                trigger.setAttribute('aria-expanded', String(visible));
            };
            new MutationObserver(sync).observe(container, { attributes: true, attributeFilter: ['class'] });
            container.dataset.spMenuObserved = 'true';
            sync();
        });
    }

    document.body.addEventListener('change', function (event) {
        if (event.target.matches('.sp-management-tabs table[data-select-all-label] input[type="checkbox"]')) {
            updateTables();
        }
    });
    document.body.addEventListener('keydown', function (event) {
        if (event.key !== 'Escape') return;
        const menu = event.target.closest('.sp-management-tabs .mdl-menu');
        if (!menu) return;
        const trigger = document.getElementById(menu.getAttribute('for'));
        if (trigger) trigger.focus();
    });
    window.addEventListener('resize', function () {
        document.querySelectorAll('.sp-management-tabs .mdl-menu__container.is-visible').forEach(function (container) {
            const menu = container.querySelector('.mdl-menu[role="menu"]');
            const trigger = menu && document.getElementById(menu.getAttribute('for'));
            if (trigger) positionMenu(container, trigger);
        });
    });
    $(document.body).on('theme:update', function () {
        updateTables();
        updateMenus();
    });
}());
