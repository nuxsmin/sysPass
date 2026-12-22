// Copyright 2012-2026, Rubén Domínguez nuxsmin@$syspass.org

import { accepts, attach, detach } from 'adapter';

const content = document.querySelector('#content');
function valid(container, response) {
    const root = container.firstElementChild;
    return container.childElementCount === 1 &&
        root.matches('section') && root.querySelector('#frmAccount') && accepts(root, response);
}

if (content.firstElementChild) {
    if (valid(content)) attach(content.firstElementChild);
    else document.dispatchEvent(new Event('rejected'));
}

function replace(root, response) {
    if (content.firstElementChild) detach(content.firstElementChild);
    content.replaceChildren();
    if (root) {
        content.append(root);
        attach(root, response);
    }
}

$('#leave').on('click', () => replace());
$('#navigate').on('click', async () => {
    const reply = await fetch('/index.php?r=account/viewFragment/7', { redirect: 'error' });
    const response = await reply.json();
    if (reply.ok && response.status === 'OK' && typeof response.data?.renderedMarkup === 'string') {
        // Only this fixture route's typed markup is allowed at this sink.
        const template = document.createElement('template');
        template.innerHTML = response.data.renderedMarkup;
        if (valid(template.content, response)) {
            replace(template.content.firstElementChild, response);
            return;
        }
    }
    document.dispatchEvent(new Event('rejected'));
});
