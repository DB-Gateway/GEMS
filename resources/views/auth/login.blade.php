<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.portal-head', ['pageTitle' => 'Sign in'])
</head>
<body class="login-view login-view--locked">
    <div class="login-backdrop" aria-hidden="true">
        <span class="login-beam login-beam--one"></span>
        <span class="login-beam login-beam--two"></span>
        <span class="login-beam login-beam--three"></span>
        <span class="login-beam login-beam--four"></span>
        <span class="login-beam login-beam--five"></span>
        <span class="login-beam login-beam--six"></span>
    </div>

    <main class="login-main">
        <section class="login-card" aria-labelledby="login-heading">
            <header class="login-header">
                <span class="login-logo" aria-hidden="true">
                    <img src="{{ asset('images/no-bg-gateway-logo.png') }}" alt="">
                </span>
                <p class="login-kicker" id="login-heading">GATEWAY PROPERTY</p>
                <p class="login-intro">Sign in to your account</p>
            </header>

            @include('partials.auth-messages')

            <form class="login-form" method="POST" action="{{ route('login.store') }}">
                @csrf
                <div class="login-field">
                    <label class="sr-only" for="identifier">Username or email</label>
                    <div class="login-input-shell{{ $errors->has('identifier') ? ' is-invalid' : '' }}">
                        <svg class="login-field-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 21a8 8 0 0 0-16 0"></path><circle cx="12" cy="7" r="4"></circle></svg>
                        <input id="identifier" name="identifier" type="text" value="{{ old('identifier') }}" placeholder="Enter username" autocomplete="username" maxlength="255" required autofocus
                            @if ($errors->has('identifier')) aria-invalid="true" aria-describedby="auth-errors" @endif>
                    </div>
                </div>
                <div class="login-field">
                    <label class="sr-only" for="password">Password</label>
                    <div class="login-input-shell{{ $errors->has('password') ? ' is-invalid' : '' }}">
                        <svg class="login-field-icon" viewBox="0 0 24 24" aria-hidden="true"><rect x="5" y="10" width="14" height="10" rx="2"></rect><path d="M8 10V7a4 4 0 0 1 8 0v3"></path></svg>
                        <input id="password" name="password" type="password" placeholder="••••••••" autocomplete="current-password" required
                            @if ($errors->has('password')) aria-invalid="true" aria-describedby="auth-errors" @endif>
                        <button class="login-password-toggle" type="button" aria-label="Show password" aria-controls="password" aria-pressed="false">
                            <svg class="login-eye-open" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6-3.5 6-10 6S2 12 2 12Z"></path><circle cx="12" cy="12" r="3"></circle></svg>
                            <svg class="login-eye-closed" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 3 18 18"></path><path d="M10.6 10.6a2 2 0 0 0 2.8 2.8"></path><path d="M9.4 5.4A10.7 10.7 0 0 1 12 5c6.5 0 10 7 10 7a17.8 17.8 0 0 1-2 2.8"></path><path d="M6.6 6.6C3.6 8.3 2 12 2 12s3.5 7 10 7a9.8 9.8 0 0 0 4.4-1"></path></svg>
                        </button>
                    </div>
                </div>

                <div class="login-form-options">
                    <label class="login-remember" for="remember">
                        <input id="remember" name="remember" type="checkbox" value="1">
                        <span>Remember me</span>
                    </label>
                    <span class="login-password-help">Forgot your password?</span>
                </div>

                <button class="login-submit" type="submit">Log in</button>
            </form>

            <p class="login-copyright">&copy; {{ date('Y') }} Gateway Motors. All Rights Reserved.</p>
        </section>
    </main>

    <script>
        (() => {
            const password = document.getElementById('password');
            const toggle = document.querySelector('.login-password-toggle');
            if (!password || !toggle) return;

            toggle.addEventListener('click', () => {
                const reveal = password.type === 'password';
                password.type = reveal ? 'text' : 'password';
                toggle.classList.toggle('is-visible', reveal);
                toggle.setAttribute('aria-pressed', String(reveal));
                toggle.setAttribute('aria-label', reveal ? 'Hide password' : 'Show password');
                password.focus({ preventScroll: true });
            });
        })();
    </script>
</body>
</html>
