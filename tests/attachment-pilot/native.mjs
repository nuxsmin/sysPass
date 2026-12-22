// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { registry, mount } from './registry.mjs';
export { detach } from './registry.mjs';

export function accepts(root) {
    return registry.has(root.dataset.spView);
}

export function attach(root) {
    mount(root, root.dataset.spView);
}
