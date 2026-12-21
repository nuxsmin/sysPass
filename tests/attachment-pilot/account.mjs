// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

export function account(root) {
    const dialog = root.querySelector('dialog');
    const output = dialog.querySelector('output');
    const list = root.querySelector('#list-account-files');
    const request = new AbortController();
    const clear = () => { output.textContent = ''; };
    const close = () => {
        clear();
        dialog.close();
    };
    const button = dialog.querySelector('button');
    dialog.addEventListener('close', clear);
    dialog.addEventListener('cancel', clear);
    button.addEventListener('click', close);
    componentHandler.upgradeElements(root);
    document.dispatchEvent(new Event('connected'));

    fetch('/index.php?r=' + list.dataset.actionRoute + '/' + list.dataset.itemId, { signal: request.signal })
        .then(reply => reply.json())
        .then(file => {
            if (!request.signal.aborted) list.textContent = file.name;
        })
        .catch(error => {
            if (error.name !== 'AbortError') throw error;
        });

    return {
        reveal() {
            document.dispatchEvent(new Event('revealed'));
            output.textContent = crypto.randomUUID();
            dialog.showModal();
        },
        dispose() {
            request.abort();
            close();
            button.removeEventListener('click', close);
            dialog.removeEventListener('close', clear);
            dialog.removeEventListener('cancel', clear);
            componentHandler.downgradeElements(root.querySelectorAll('[data-upgraded]'));
            document.dispatchEvent(new Event('disconnected'));
        }
    };
}
