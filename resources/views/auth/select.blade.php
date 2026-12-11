<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.portal-head', ['pageTitle' => 'Choose a system'])
</head>
<body class="login-view">
    <div class="login-backdrop" aria-hidden="true">
        <span class="login-beam login-beam--one"></span>
        <span class="login-beam login-beam--two"></span>
        <span class="login-beam login-beam--three"></span>
        <span class="login-beam login-beam--four"></span>
        <span class="login-beam login-beam--five"></span>
        <span class="login-beam login-beam--six"></span>
    </div>

    <main class="login-main">
        <section class="login-card login-card--selection" aria-labelledby="selection-heading">
            <header class="login-header">
                <span class="login-logo" aria-hidden="true">
                    <img src="{{ asset('images/no-bg-gateway-logo.png') }}" alt="">
                </span>
                <h1 id="selection-heading">Choose a system</h1>
                <p class="login-kicker">GATEWAY PROPERTY</p>
                <p class="login-intro">Choose the system you want to open.</p>
            </header>

            @include('partials.auth-messages')

            <div class="account-list" aria-label="Matching system accounts">
                @foreach ($accounts as $account)
                    <form method="POST" action="{{ route('login.select') }}">
                        @csrf
                        <input type="hidden" name="account" value="{{ $account['key'] }}">
                        <button class="account-choice" type="submit">
                            <span class="account-choice__copy">
                                <span class="account-choice__source">{{ $account['source_name'] }}</span>
                                <strong>{{ $account['name'] }}</strong>
                                <span class="account-choice__identifier">{{ $account['identifier'] }}</span>
                                <span class="account-choice__role">{{ $account['user_type'] }}</span>
                            </span>
                            <span class="account-choice__action">Open system <span aria-hidden="true">&rarr;</span></span>
                        </button>
                    </form>
                @endforeach
            </div>

            <a class="auth-secondary-link" href="{{ route('login', ['switch' => 1]) }}">Sign in with different credentials</a>
            <p class="auth-footnote">Your account role determines which systems you can open.</p>
        </section>
    </main>
</body>
</html>
