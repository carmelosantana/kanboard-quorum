(() => {
    // Answers post in the background and the poll redraws from the page the server returns. Without fetch, or when
    // the request fails, the button submits the form normally.
    const redraw = (html, focusKey) => {
        const template = document.createElement('template');
        template.innerHTML = html;
        const fresh = template.content.querySelector('#quorum-poll');
        const current = document.getElementById('quorum-poll');
        if (!fresh || !current) return false;
        current.replaceWith(fresh);
        const target = focusKey && fresh.querySelector('[data-quorum-key="' + focusKey + '"]');
        (target || fresh.querySelector('.quorum-alert'))?.focus({preventScroll: true});
        return true;
    };

    const keys = root => root.querySelectorAll('.quorum-answer').forEach(form => {
        const option = form.querySelector('[name=option]')?.value;
        form.querySelectorAll('button[name=answer]').forEach(button => {
            button.dataset.quorumKey = option + '-' + button.value;
        });
    });

    document.addEventListener('submit', async event => {
        const form = event.target;
        if (!form.matches?.('.quorum form[method=post]')) return;
        if (form.dataset.busy) {
            event.preventDefault();
            return;
        }
        form.dataset.busy = '1';
        const submitter = event.submitter;
        if (!form.matches('.quorum-answer') || !window.fetch || form.dataset.native) {
            // One submit per form. The pressed button stays enabled until the browser has read its value.
            setTimeout(() => form.querySelectorAll('button').forEach(button => { button.disabled = true; }));
            return;
        }
        event.preventDefault();
        const body = new FormData(form);
        if (submitter?.name) body.set(submitter.name, submitter.value);
        const key = submitter?.dataset.quorumKey;
        form.querySelectorAll('button').forEach(button => { button.disabled = true; });
        submitter?.setAttribute('aria-busy', 'true');
        try {
            const response = await fetch(form.getAttribute('action'), {
                method: 'POST', body, credentials: 'same-origin',
                headers: {'X-Requested-With': 'XMLHttpRequest'},
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
            if (!redraw(await response.text(), key)) throw new Error('No poll in the response');
            enhance(document);
        } catch (error) {
            delete form.dataset.busy;
            form.dataset.native = '1';
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
            form.requestSubmit(submitter || undefined);
        }
    });

    // Coming back through the history cache shows usable forms again.
    addEventListener('pageshow', event => {
        if (!event.persisted) return;
        document.querySelectorAll('.quorum form[data-busy]').forEach(form => {
            delete form.dataset.busy;
            form.querySelectorAll('button').forEach(button => { button.disabled = false; });
        });
    });

    // "Add another time" copies the last row with the next index, up to the poll's limit.
    document.addEventListener('click', event => {
        const add = event.target.closest?.('.quorum [data-quorum-add]');
        if (!add) return;
        const set = add.closest('fieldset');
        const rows = set.querySelectorAll('.quorum-row');
        const max = Number(set.dataset.quorumMax || 12);
        if (rows.length >= max) return;
        const row = rows[rows.length - 1].cloneNode(true);
        row.querySelectorAll('.quorum-error').forEach(node => node.remove());
        row.querySelectorAll('input').forEach(input => {
            input.value = '';
            input.removeAttribute('aria-invalid');
            input.removeAttribute('aria-describedby');
            input.name = input.name.replace(/\[\d+\]/, '[' + rows.length + ']');
        });
        add.before(row);
        row.querySelector('input')?.focus();
        add.hidden = rows.length + 1 >= max;
    });

    const enhance = root => {
        keys(root);
        root.querySelectorAll('.quorum [data-quorum-add]').forEach(add => {
            const set = add.closest('fieldset');
            add.hidden = set.querySelectorAll('.quorum-row').length >= Number(set.dataset.quorumMax || 12);
        });
    };
    const ready = () => {
        enhance(document);
        // A re-rendered form with errors puts the cursor on the first field to fix.
        document.querySelector('.quorum [aria-invalid=true]')?.focus();
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', ready);
    else ready();
})();
