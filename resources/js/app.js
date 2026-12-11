import './bootstrap';
import { generateTemporaryPassword } from './password-generator';
import { setupAdminPasswordConfirmation } from './admin-password-confirmation';
import { setupUserDirectory } from './user-directory';

setupAdminPasswordConfirmation();
setupUserDirectory();

const profileDropdowns = document.querySelectorAll('[data-profile-dropdown]');

document.addEventListener('click', (event) => {
    profileDropdowns.forEach((dropdown) => {
        if (!dropdown.contains(event.target)) dropdown.open = false;
    });
});

document.addEventListener('keydown', (event) => {
    if (event.key !== 'Escape') return;

    profileDropdowns.forEach((dropdown) => {
        if (!dropdown.open) return;
        dropdown.open = false;
        dropdown.querySelector('summary').focus();
    });
});

document.querySelectorAll('[data-password-generator]').forEach((button) => {
    button.addEventListener('click', () => {
        const form = button.closest('form');
        const password = generateTemporaryPassword();
        form.querySelector('input[name="password"]').value = password;
        form.querySelector('input[name="password_confirmation"]').value = password;
        form.querySelector('[data-generated-password-note]').hidden = false;
    });
});

document.querySelectorAll('[data-show-passwords]').forEach((checkbox) => {
    checkbox.addEventListener('change', () => {
        checkbox.closest('form').querySelectorAll('input[name="password"], input[name="password_confirmation"], input[name="current_password"]').forEach((input) => {
            input.type = checkbox.checked ? 'text' : 'password';
        });
    });
});

const requiredPasswordDialog = document.querySelector('[data-password-change-dialog]');
if (requiredPasswordDialog) {
    requiredPasswordDialog.addEventListener('cancel', (event) => event.preventDefault());
    if (typeof requiredPasswordDialog.showModal === 'function') {
        requiredPasswordDialog.removeAttribute('open');
        requiredPasswordDialog.showModal();
    }
}
