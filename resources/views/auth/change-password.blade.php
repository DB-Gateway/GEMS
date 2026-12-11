<!DOCTYPE html>
<html lang="en">
<head>@include('partials.portal-head', ['pageTitle' => 'Change your temporary password'])</head>
<body class="password-change-view">
    <div class="password-change-workspace" aria-hidden="true">
        @include('partials.gateway-wordmark')
        <p>Your workspace is ready.</p>
    </div>
    <dialog open class="password-change-dialog" data-password-change-dialog aria-labelledby="password-change-heading" aria-describedby="password-change-description">
        <span class="section-kicker">First sign in</span>
        <h1 id="password-change-heading">Choose your new password</h1>
        <p id="password-change-description">Welcome, {{ $account['name'] }}. Change your temporary password before using your workspace.</p>
        @include('partials.auth-messages')
        <form method="POST" action="{{ route('password.update') }}" class="management-form">
            @csrf
            <label>Temporary password<input name="current_password" type="password" required maxlength="1024" autocomplete="current-password" autofocus></label>
            <label>New password<input name="password" type="password" required minlength="12" maxlength="72" autocomplete="new-password" placeholder="At least 12 characters"></label>
            <label>Confirm new password<input name="password_confirmation" type="password" required minlength="12" maxlength="72" autocomplete="new-password"></label>
            <label class="management-checkbox-label"><input type="checkbox" data-show-passwords> Show passwords</label>
            <button type="submit" class="management-button">Save new password and continue</button>
        </form>
        <form method="POST" action="{{ route('logout') }}" class="password-change-signout">
            @csrf
            <button type="submit">Sign out</button>
        </form>
    </dialog>
</body>
</html>
