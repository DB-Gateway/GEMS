<div class="management-field-grid">
    <label>{{ $passwordLabel }}<input type="password" name="password" required minlength="12" maxlength="72" autocomplete="new-password" placeholder="At least 12 characters"></label>
    <label>Confirm password<input type="password" name="password_confirmation" required minlength="12" maxlength="72" autocomplete="new-password"></label>
</div>
<div class="management-actions">
    <button type="button" class="management-button management-button--secondary" data-password-generator>Generate password</button>
    <label class="management-checkbox-label"><input type="checkbox" data-show-passwords> Show password</label>
</div>
<p class="management-muted" data-generated-password-note role="status" hidden>A secure temporary password has been filled in both fields. Select Show password to copy it for the user before saving.</p>
