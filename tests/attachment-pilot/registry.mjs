// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { account } from './account.mjs';

export const registry = new Map([['account-view', account]]);
const mounted = new WeakMap();

export function mount(root, key) {
    if (mounted.has(root)) return;
    const binder = registry.get(key)(root);
    const button = root.querySelector('#reveal');
    button.addEventListener('click', binder.reveal);
    mounted.set(root, () => {
        button.removeEventListener('click', binder.reveal);
        binder.dispose();
    });
}

export function detach(root) {
    const dispose = mounted.get(root);
    mounted.delete(root);
    dispose?.();
}
