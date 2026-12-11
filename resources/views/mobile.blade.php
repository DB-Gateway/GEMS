<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.portal-head', ['pageTitle' => $card['title']])
</head>
<body>
    <div class="portal-shell">
        <header class="topbar">
            <div class="topbar__inner">
                @include('partials.portal-brand')
                @include('partials.portal-profile')
            </div>
        </header>

        <main class="auth-main">
            <section class="auth-panel mobile-panel" aria-labelledby="mobile-heading">
                <a class="auth-secondary-link mobile-back" href="{{ route('portal') }}"><span aria-hidden="true">&larr;</span> Back to Gateway Property</a>

                <div class="auth-heading mobile-heading">
                    <div class="module-card__icon" aria-hidden="true">
                        @include('partials.module-icon', ['icon' => 'mobile'])
                    </div>
                    <div>
                        <span class="section-kicker">Android app</span>
                        <h1 id="mobile-heading">{{ $card['title'] }}</h1>
                        <p>{{ $card['description'] }}</p>
                    </div>
                </div>

                @include('partials.auth-messages')

                @if ($available && ! $unsupported)
                    <a class="auth-submit" href="{{ route('mobile.download', ['slug' => $slug]) }}">Download Android app <span aria-hidden="true">&darr;</span></a>
                @elseif (! $unsupported)
                    <div class="mobile-unavailable" role="status">The Android download is not available yet.</div>
                @endif

                @if ($connected)
                    <a class="mobile-open auth-secondary-link" href="{{ route('mobile.open', ['slug' => $slug]) }}">Open installed app <span aria-hidden="true">&rarr;</span></a>
                @elseif (! $unsupported)
                    <div class="mobile-unavailable" role="status">This app is not assigned to your account. Contact your administrator.</div>
                @else
                    <div class="mobile-unavailable" role="status">PDI Mobile supports pickup personnel and security accounts.</div>
                @endif

                @unless ($unsupported)
                <section class="mobile-instructions" aria-labelledby="install-heading">
                    <h2 id="install-heading">Use on your Android phone</h2>
                    <ol>
                        <li>Connect your phone to the same network as Gateway Property.</li>
                        <li>Download and install the Android app. If Android asks, allow installation from your browser.</li>
                        <li>Return here and select Open installed app. Gateway Property will sign you in to your connected {{ $slug === 'gac-mobile' ? 'GAC' : 'PDI' }} account.</li>
                    </ol>
                </section>
                @endunless

                @if ($apiUrl)
                    <div class="mobile-server">
                        <span>Server address</span>
                        <code>{{ $apiUrl }}</code>
                    </div>
                @endif
            </section>
        </main>
    </div>
</body>
</html>
