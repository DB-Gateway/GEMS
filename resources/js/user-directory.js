export function setupUserDirectory(root = document) {
    const results = root.querySelector('[data-user-results]');
    if (results && root.defaultView?.location.hash === '#user-results') {
        results.scrollIntoView({ behavior: 'instant', block: 'start' });
        results.focus({ preventScroll: true });
    }

    root.querySelectorAll('[data-user-row]').forEach((row) => {
        row.addEventListener('click', (event) => {
            if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
            if (event.target.closest('a, button, input, select, textarea, label, form')) return;
            if (root.defaultView?.getSelection()?.toString()) return;
            const form = row.querySelector('[data-user-read]');
            const submitter = form?.querySelector('button[type="submit"]');
            if (form && submitter) form.requestSubmit(submitter);
        });
    });
}
