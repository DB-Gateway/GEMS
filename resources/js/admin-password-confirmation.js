export function setupAdminPasswordConfirmation(root = document, sendConfirmation = (...args) => fetch(...args)) {
    const dialog = root.querySelector('[data-admin-confirm-dialog]');
    if (!dialog) return;

    const passwordForm = dialog.querySelector('[data-admin-confirm-password-form]');
    const passwordInput = passwordForm.querySelector('[name="admin_password"]');
    const actionLabel = dialog.querySelector('[data-admin-confirm-action]');
    const errorMessage = dialog.querySelector('[data-admin-confirm-error]');
    const confirmButton = dialog.querySelector('[data-admin-confirm-submit]');
    const showPassword = dialog.querySelector('[data-admin-confirm-show]');
    let pendingAction = null;
    let authorization = null;
    let verification = null;

    function clearPassword() {
        passwordForm.reset();
        passwordInput.type = 'password';
    }

    function dismiss() {
        verification?.abort();
        verification = null;
        const trigger = pendingAction?.submitter;
        pendingAction = null;
        authorization = null;
        clearPassword();
        if (typeof dialog.close === 'function') dialog.close();
        else dialog.removeAttribute('open');
        trigger?.focus();
    }

    root.querySelectorAll('form[data-admin-confirm]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            if (authorization?.form === form) return;
            event.preventDefault();
            if (verification) return;
            pendingAction = { form, submitter: event.submitter };
            clearPassword();
            errorMessage.hidden = true;
            errorMessage.textContent = '';
            actionLabel.textContent = form.dataset.adminConfirm;
            confirmButton.classList.toggle('management-button--danger', form.hasAttribute('data-admin-confirm-danger'));
            confirmButton.disabled = false;
            confirmButton.textContent = 'Confirm and continue';
            if (typeof dialog.showModal === 'function') dialog.showModal();
            else dialog.setAttribute('open', '');
            passwordInput.focus();
        });

        // Supply the password only to the confirmed action's outgoing payload.
        form.addEventListener('formdata', (event) => {
            if (authorization?.form !== form) return;
            event.formData.set('admin_password', authorization.password);
            authorization = null;
        });
    });

    passwordForm.addEventListener('submit', async (event) => {
        event.preventDefault();
        if (!pendingAction || verification || !passwordForm.reportValidity()) return;
        const action = pendingAction;
        const password = passwordInput.value;
        const controller = new AbortController();
        verification = controller;
        confirmButton.disabled = true;
        confirmButton.textContent = 'Confirming…';
        errorMessage.hidden = true;

        try {
            const response = await sendConfirmation(passwordForm.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Accept': 'application/json', 'Content-Type': 'application/json' },
                body: JSON.stringify({ _token: passwordForm.querySelector('[name="_token"]').value, admin_password: password }),
                signal: controller.signal,
            });
            const data = await response.json().catch(() => null);
            if (pendingAction !== action || controller.signal.aborted || !dialog.open) return;
            if (!response.ok || data?.confirmed !== true) {
                errorMessage.textContent = data?.errors?.admin_password?.[0] || data?.message || 'Your password could not be confirmed. Please try again.';
                errorMessage.hidden = false;
                passwordInput.value = '';
                passwordInput.focus();
                return;
            }

            pendingAction = null;
            clearPassword();
            if (typeof dialog.close === 'function') dialog.close();
            else dialog.removeAttribute('open');
            authorization = { form: action.form, password };
            if (action.submitter) action.form.requestSubmit(action.submitter);
            else action.form.requestSubmit();
        } catch (error) {
            if (pendingAction !== action || controller.signal.aborted) return;
            errorMessage.textContent = 'Unable to confirm your password. Check your connection and try again.';
            errorMessage.hidden = false;
            passwordInput.value = '';
            passwordInput.focus();
        } finally {
            authorization = null;
            if (verification === controller) {
                verification = null;
                confirmButton.disabled = false;
                confirmButton.textContent = 'Confirm and continue';
            }
        }
    });

    dialog.querySelector('[data-admin-confirm-cancel]').addEventListener('click', dismiss);
    dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        dismiss();
    });
    showPassword.addEventListener('change', () => {
        passwordInput.type = showPassword.checked ? 'text' : 'password';
    });
    dialog.addEventListener('close', clearPassword);
    root.defaultView?.addEventListener('pagehide', dismiss);
}
