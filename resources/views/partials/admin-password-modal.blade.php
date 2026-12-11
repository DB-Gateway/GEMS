<dialog class="admin-confirm-dialog" data-admin-confirm-dialog aria-labelledby="admin-confirm-heading" aria-describedby="admin-confirm-description">
    <span class="section-kicker">Administrator confirmation</span>
    <h2 id="admin-confirm-heading">Confirm your password</h2>
    <p class="admin-confirm-action" data-admin-confirm-action></p>
    <p id="admin-confirm-description">Enter your current administrator password to proceed with this action.</p>
    <form method="POST" action="{{ route('admin.password.confirm') }}" class="management-form" data-admin-confirm-password-form>
        @csrf
        <div class="auth-message auth-message--error" role="alert" data-admin-confirm-error hidden></div>
        <label for="admin-confirm-password">Administrator password</label>
        <input id="admin-confirm-password" name="admin_password" type="password" required maxlength="1024" autocomplete="current-password" autofocus>
        <label class="management-checkbox-label"><input type="checkbox" data-admin-confirm-show> Show password</label>
        <div class="management-actions admin-confirm-actions">
            <button type="button" class="management-button management-button--secondary" data-admin-confirm-cancel>Cancel</button>
            <button type="submit" class="management-button" data-admin-confirm-submit>Confirm and continue</button>
        </div>
    </form>
</dialog>
