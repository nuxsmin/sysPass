// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { Application, Controller } from '@hotwired/stimulus';
import { account } from './account.mjs';

class AccountView extends Controller {
    connect() {
        this.binder = account(this.element);
    }

    reveal() {
        this.binder.reveal();
    }

    disconnect() {
        this.binder.dispose();
    }
}

export function accepts(root) {
    return root.dataset.controller === 'account-view';
}

// The observer owns both lifecycle callbacks.
let app;
export function attach() {
    if (!app) {
        app = Application.start();
        app.register('account-view', AccountView);
    }
}
export function detach() {}
