/* A fresh administrator password authorizes each action. Credentials stay out of drafts. */
document.addEventListener('DOMContentLoaded', () => {
    const dialog = document.querySelector('[data-admin-confirm-dialog]');
    if (!dialog) return;
    const confirmationForm = dialog.querySelector('[data-admin-confirm-dialog-form]');
    const password = confirmationForm.querySelector('[name="admin_password"]');
    const confirm = dialog.querySelector('[data-admin-confirm-submit]');
    const cancel = dialog.querySelector('[data-admin-confirm-cancel]');
    const title = dialog.querySelector('[data-admin-confirm-title]');
    const description = dialog.querySelector('[data-admin-confirm-description]');
    const error = dialog.querySelector('[data-admin-confirm-error]');
    let pending = null;
    let busy = false;
    let errorId = 0;

    const clearPassword = () => {
        password.value = '';
        password.type = 'password';
    };
    const clearDialogError = () => {
        error.textContent = '';
        error.hidden = true;
        password.removeAttribute('aria-invalid');
    };
    const showDialogError = (message, invalidPassword = false) => {
        error.textContent = message;
        error.hidden = false;
        if (invalidPassword) password.setAttribute('aria-invalid', 'true');
        password.focus();
    };
    const setBusy = (value) => {
        busy = value;
        confirm.disabled = value;
        cancel.disabled = value;
        password.disabled = value;
        confirmationForm.setAttribute('aria-busy', String(value));
        confirm.classList.toggle('is-submitting', value);
        confirm.replaceChildren();
        if (value) {
            const spinner = document.createElement('span');
            spinner.className = 'btn-spinner';
            spinner.setAttribute('aria-hidden', 'true');
            confirm.append(spinner);
        }
        const label = document.createElement('span');
        label.textContent = value ? pending?.form.dataset.adminConfirmLoading || 'Saving...' : pending?.form.dataset.adminConfirmLabel || 'Confirm';
        confirm.append(label);
    };
    const closeDialog = () => {
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
    };
    const cancelPending = () => {
        if (busy) return;
        const focus = pending?.focus;
        clearPassword();
        clearDialogError();
        pending = null;
        closeDialog();
        focus?.focus();
    };

    const clearFormErrors = (form) => {
        form.querySelectorAll('[data-admin-form-error], [data-admin-field-error]').forEach((element) => element.remove());
        form.querySelectorAll('[data-admin-error-description]').forEach((field) => {
            const previous = field.dataset.adminErrorDescription;
            if (previous) field.setAttribute('aria-describedby', previous);
            else field.removeAttribute('aria-describedby');
            field.removeAttribute('aria-invalid');
            delete field.dataset.adminErrorDescription;
        });
    };
    const showFormErrors = (form, errors) => {
        clearFormErrors(form);
        const summary = document.createElement('div');
        summary.className = 'alert alert-error admin-action-error';
        summary.setAttribute('data-admin-form-error', '');
        summary.setAttribute('role', 'alert');
        summary.tabIndex = -1;
        const heading = document.createElement('strong');
        heading.textContent = 'Please check the form:';
        const list = document.createElement('ul');
        let firstField = null;
        for (const [name, messages] of Object.entries(errors)) {
            const text = (Array.isArray(messages) ? messages : [messages]).join(' ');
            const item = document.createElement('li');
            item.textContent = text;
            list.append(item);
            const field = Array.from(form.elements).find((element) => element.name === name && element.type !== 'hidden');
            if (!field) continue;
            const message = document.createElement('small');
            message.id = `admin-field-error-${++errorId}`;
            message.className = 'admin-field-error';
            message.setAttribute('data-admin-field-error', '');
            message.textContent = text;
            const container = field.closest('.form-field') || field.parentElement;
            container.append(message);
            field.dataset.adminErrorDescription = field.getAttribute('aria-describedby') || '';
            field.setAttribute('aria-describedby', [field.dataset.adminErrorDescription, message.id].filter(Boolean).join(' '));
            field.setAttribute('aria-invalid', 'true');
            firstField ||= field;
        }
        summary.append(heading, list);
        form.prepend(summary);
        return firstField || summary;
    };

    const actionDescription = (form) => {
        if (form.dataset.adminConfirmDescription) return form.dataset.adminConfirmDescription;
        const name = form.elements.namedItem('name')?.value || form.dataset.adminConfirmName || 'this user';
        const username = form.elements.namedItem('username')?.value || form.dataset.adminConfirmUsername;
        const account = username ? `${name} (${username})` : name;
        switch (form.dataset.adminConfirm) {
            case 'create-user': return `Create the account for ${account}. Enter your administrator password to authorize this change.`;
            case 'edit-user': return `Save the account information for ${account}. Enter your administrator password to authorize this change.`;
            case 'delete-user': return `Delete ${account}? They will no longer be able to sign in. Their request history will be preserved.`;
            case 'password-user': return `Replace the password for ${account}. Enter your administrator password to authorize this change.`;
            default: return 'Enter your administrator password to authorize this action.';
        }
    };

    // Capture handles forms added later and keeps the shared loading handler from locking a modal trigger.
    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || !form.matches('[data-admin-confirm]')) return;
        event.preventDefault();
        if (busy || pending || !form.reportValidity()) return;
        pending = { form, submitter: event.submitter, focus: event.submitter || document.activeElement };
        clearPassword();
        clearDialogError();
        title.textContent = form.dataset.adminConfirmTitle || 'Confirm administrator action';
        description.textContent = actionDescription(form);
        confirm.classList.toggle('button-danger', form.hasAttribute('data-admin-confirm-danger'));
        confirm.classList.toggle('button-primary', !form.hasAttribute('data-admin-confirm-danger'));
        setBusy(false);
        if (typeof dialog.showModal === 'function') dialog.showModal();
        else dialog.setAttribute('open', '');
        password.focus();
    }, true);
    document.addEventListener('reset', (event) => {
        if (event.target.matches('[data-admin-confirm]')) {
            queueMicrotask(() => { if (!event.defaultPrevented) clearFormErrors(event.target); });
        }
    });

    cancel.addEventListener('click', cancelPending);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        cancelPending();
    });
    dialog.addEventListener('close', () => {
        if (dialog.open) return;
        clearPassword();
        if (!busy) pending = null;
    });

    confirmationForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!pending || busy || !confirmationForm.reportValidity()) return;
        const action = pending;
        const data = new FormData(action.form);
        if (action.submitter?.name) data.append(action.submitter.name, action.submitter.value);
        const passwordField = action.form.dataset.adminConfirmPasswordField || 'admin_password';
        data.set(passwordField, password.value);
        clearPassword();
        clearDialogError();
        clearFormErrors(action.form);
        setBusy(true);
        try {
            const response = await fetch(action.form.action, {
                method: action.form.method.toUpperCase(), body: data,
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                credentials: 'same-origin',
            });
            const isJson = response.headers.get('content-type')?.includes('application/json');
            const result = isJson ? await response.json() : null;
            let html = null;
            if (!isJson && response.ok && response.redirected && typeof response.text === 'function') {
                html = new DOMParser().parseFromString(await response.text(), 'text/html');
                const validation = html.querySelector('.alert-error');
                if (validation) throw new Error(validation.textContent.trim());
            }
            if (response.ok && (result?.success || response.redirected)) {
                const redirect = result?.redirect || response.url;
                const destination = new URL(redirect, window.location.href);
                if (destination.origin !== window.location.origin) throw new Error('Unexpected redirect. Refresh the page and try again.');
                const draftId = data.get('_pms_draft_id');
                const loginRedirect = /\/login\/?$/.test(destination.pathname);
                let confirmedDraft = Boolean(result?.success);
                if (!confirmedDraft && html && !loginRedirect) {
                    try {
                        const completed = JSON.parse(html.querySelector('#formDraftConfig')?.textContent || '{}').completed || [];
                        confirmedDraft = completed.includes(draftId);
                    } catch (_) { /* A legacy redirect can still navigate normally. */ }
                }
                if (draftId && confirmedDraft && !loginRedirect) {
                    action.form.dispatchEvent(new CustomEvent('pms:draft-completed', { bubbles: true, detail: { draftId } }));
                }
                clearPassword();
                window.location.assign(destination.href);
                return;
            }
            const errors = result?.errors || {};
            const passwordErrors = errors[passwordField];
            const formErrors = Object.fromEntries(Object.entries(errors).filter(([name]) => name !== passwordField));
            if (Object.keys(formErrors).length) {
                const field = showFormErrors(action.form, formErrors);
                if (!passwordErrors) {
                    setBusy(false);
                    pending = null;
                    closeDialog();
                    field.focus();
                    return;
                }
            }
            const message = passwordErrors
                ? (Array.isArray(passwordErrors) ? passwordErrors : [passwordErrors]).join(' ')
                : result?.message || (response.status === 419 ? 'Your session has expired. Refresh the page and sign in again.' : 'The action could not be saved. Please try again.');
            setBusy(false);
            showDialogError(message, Boolean(passwordErrors));
        } catch (failure) {
            setBusy(false);
            showDialogError(typeof failure?.message === 'string' ? failure.message : 'The action could not be saved. Please try again.');
        } finally {
            data.delete(passwordField);
            clearPassword();
        }
    });
    window.addEventListener('pagehide', clearPassword);
    window.addEventListener('pageshow', (event) => {
        clearPassword();
        if (event.persisted) {
            setBusy(false);
            cancelPending();
        }
    });
});
