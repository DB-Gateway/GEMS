<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Forgot password · Gateway PMS</title>
    <link rel="icon" type="image/png" href="{{ asset('images/G-logo-no-bg.png') }}">
    <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
</head>
<body class="login-page">
    <main class="login-card compact-auth">
        <div class="login-logo"><img class="logo-emblem-image" src="{{ asset('images/Gateway_logo_circle.png') }}" alt="Gateway emblem"></div>
        <h1>RESET ACCESS</h1>
        <p class="login-subtitle">Password recovery is managed by system administrators.</p>
        @if(session('status'))<div class="auth-status">{{ session('status') }}</div>@endif
        @if($errors->any())<div class="auth-error">{{ $errors->first() }}</div>@endif
        <p class="auth-help" style="margin: 1.25rem 0;">Please contact your system administrator or IT department with your <strong>Username</strong> to reset your password.</p>
        <a class="back-login" href="{{ route('login') }}">← Back to sign in</a>
    </main>
    <div class="login-version" title="Gateway PMS v{{ config('app.version', '1.0') }}">v{{ config('app.version', '1.0') }}</div>
</body>
</html>
