<dialog class="admin-confirmation-dialog" data-admin-confirm-dialog aria-labelledby="admin-confirm-title" aria-describedby="admin-confirm-description">
    <form method="dialog" data-admin-confirm-dialog-form data-no-draft autocomplete="off">
        <h2 id="admin-confirm-title" data-admin-confirm-title>Confirm administrator action</h2>
        <p id="admin-confirm-description" data-admin-confirm-description></p>
        <div id="admin-confirm-error" class="alert alert-error" data-admin-confirm-error role="alert" hidden></div>
        <div class="form-field">
            <label for="admin-confirm-password">Your Administrator Password <em>*</em></label>
            <input id="admin-confirm-password" name="admin_password" type="password" autocomplete="section-admin-confirm current-password" data-no-draft required aria-describedby="admin-confirm-password-help admin-confirm-error">
            <small id="admin-confirm-password-help">Enter your own password to authorize this action.</small>
        </div>
        <div class="form-actions">
            <button class="button button-light" type="button" data-admin-confirm-cancel>Cancel</button>
            <button class="button button-primary" type="submit" data-admin-confirm-submit>Confirm</button>
        </div>
    </form>
</dialog>
