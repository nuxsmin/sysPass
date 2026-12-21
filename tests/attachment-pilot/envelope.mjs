// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { registry, mount } from './registry.mjs';
export { detach } from './registry.mjs';

// Direct entry has no envelope and needs a separate mapping.
function key(response) {
    if (response) return response.binder;
    return new URLSearchParams(location.search).get('r') === 'account/view/7' ? 'account-view' : null;
}

export function accepts(root, response) {
    return registry.has(key(response));
}

export function attach(root, response) {
    mount(root, key(response));
}
