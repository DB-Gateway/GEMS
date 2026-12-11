<!DOCTYPE html>
<html lang="en">
<head>
    @include('partials.portal-head', ['pageTitle' => 'Gateway Property'])
</head>
<body>
    <div class="portal-shell portal-shell--hub">
        <header class="topbar">
            <div class="topbar__inner">
                @include('partials.portal-brand')

                @include('partials.portal-profile')
            </div>
        </header>

        <main class="portal-main">
            <section class="portal-content" aria-label="Systems workspace">
                @include('partials.auth-messages')

                <div class="module-grid" aria-label="Available systems">
                    @forelse ($modules as $slug => $module)
                        @php
                            $hasUrl = !empty($module['url']);
                            $cardTag = $hasUrl ? 'a' : 'article';
                        @endphp
                        <{{ $cardTag }}
                            @if ($hasUrl) href="{{ $module['url'] }}" @endif
                            class="module-card{{ $hasUrl ? ' module-card--active' : ' module-card--pending' }}"
                            data-module="{{ $slug }}"
                        >
                            <div class="module-card__icon" aria-hidden="true">
                                @include('partials.module-icon', ['icon' => $module['icon']])
                            </div>

                            <div class="module-card__copy">
                                <p>{{ $module['description'] }}</p>
                                <h2>{{ $module['title'] }}</h2>
                            </div>

                            @unless ($hasUrl)
                                <div class="module-card__availability">
                                    <span>Destination unavailable</span>
                                    <p>{{ $module['availability_message'] ?? "This system's destination is not configured yet." }}</p>
                                </div>
                            @endunless
                        </{{ $cardTag }}>
                    @empty
                        <div class="portal-empty">
                            <h2>No systems assigned</h2>
                            <p>No modules have been assigned to your account. Contact your system administrator.</p>
                            <a class="auth-secondary-link" href="{{ route('login', ['switch' => 1]) }}">Use another account</a>
                        </div>
                    @endforelse
                </div>

                <div class="portal-note">
                    <span class="portal-note__dot" aria-hidden="true"></span>
                    Your connected workspace <span aria-hidden="true">&bull;</span> Internal access only
                </div>
            </section>
        </main>
    </div>
</body>
</html>
