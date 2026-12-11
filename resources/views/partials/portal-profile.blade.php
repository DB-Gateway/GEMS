<details class="profile" data-profile-dropdown>
    <summary class="profile__trigger" aria-label="Account options for {{ $account['name'] }}">
        <span class="profile__avatar" aria-hidden="true">{{ $account['initials'] }}</span>
        <span class="profile__copy">
            <span class="profile__role">{{ app(\App\Services\PortalAccess::class)->isAdministrator($account) ? 'ADMINISTRATOR' : $account['user_type'] }}</span>
            <strong>{{ $account['name'] }}</strong>
        </span>
        <svg class="profile__chevron" viewBox="0 0 20 20" fill="none" aria-hidden="true">
            <path d="m6 8 4 4 4-4" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>
        </svg>
    </summary>
    <div class="profile__dropdown">
        <div class="profile__context">
            <strong>{{ $account['name'] }}</strong>
            <span class="profile__source">{{ $account['source_name'] }} account</span>
            @if(!empty($account['scope_label']))<span class="profile__source">{{ $account['scope_label'] }}</span>@endif
        </div>
        <nav class="profile__actions" aria-label="Account options">
            @if(app(\App\Services\PortalAccess::class)->isAdministrator($account))
                <a href="{{ route('admin.users.index') }}">User Management</a>
            @endif
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M10 4H5v16h5m4-12 4 4-4 4m-5-4h11" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    Sign out
                </button>
            </form>
        </nav>
    </div>
</details>
