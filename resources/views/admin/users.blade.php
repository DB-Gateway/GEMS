<!DOCTYPE html>
<html lang="en">
<head>@include('partials.portal-head', ['pageTitle' => 'User Management'])</head>
<body class="management-body">
    <div class="portal-shell">
        <header class="topbar"><div class="topbar__inner">@include('partials.portal-brand') @include('partials.portal-profile')</div></header>
        <main class="management-main management-workspace">
            <div class="management-heading management-hero">
                <div class="management-hero-copy">
                    <span class="section-kicker">Administration / People &amp; access</span>
                    <h1>User Management</h1>
                    <p>A clear view of your people, portal accounts, and system access.</p>
                </div>
                <a class="management-button management-button--secondary" href="#create-user">
                    <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    Create user
                </a>
            </div>
            @include('partials.auth-messages')

            @if($summary !== null)
                <div class="management-summary-grid" aria-label="Portal user overview">
                    @foreach([
                        'all' => ['count' => 'total', 'label' => 'Total users', 'note' => 'All portal accounts', 'tone' => ''],
                        'active' => ['count' => 'active', 'label' => 'Active accounts', 'note' => 'Enabled to sign in', 'tone' => 'management-stat--success'],
                        'inactive' => ['count' => 'inactive', 'label' => 'Inactive accounts', 'note' => 'Sign-in disabled', 'tone' => ''],
                        'password_changes' => ['count' => 'password_changes', 'label' => 'Password changes', 'note' => 'Required at next sign-in', 'tone' => 'management-stat--warning'],
                    ] as $key => $card)
                        <form method="POST" action="{{ route('admin.users.read') }}#user-results" class="management-summary-form" data-admin-confirm="Read {{ strtolower($card['label']) }}">
                            @csrf
                            <input type="hidden" name="tab" value="users"><input type="hidden" name="page" value="1"><input type="hidden" name="filter" value="{{ $key }}">
                            <button type="submit" class="management-stat {{ $card['tone'] }} {{ $users !== null && $filter === $key ? 'is-selected' : '' }}" aria-pressed="{{ $users !== null && $filter === $key ? 'true' : 'false' }}" aria-controls="user-results">
                                <span class="management-stat-label">{{ $card['label'] }}</span>
                                <strong class="management-stat-value">{{ number_format($summary[$card['count']]) }}</strong>
                                <span class="management-stat-note">{{ $card['note'] }}</span>
                                <span class="management-stat-action">View users <span aria-hidden="true">&rarr;</span></span>
                            </button>
                        </form>
                    @endforeach
                </div>
            @endif

            <div class="management-directory-layout">
                <div class="management-directory-main">
                    <section class="management-panel management-directory-panel" aria-labelledby="directory-heading">
                        <div class="management-panel-heading">
                            <div class="management-section-heading">
                                <span class="management-section-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2m20 0v-2a4 4 0 0 0-3-3.87M15 3.13a4 4 0 0 1 0 7.75M13 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                </span>
                                <div><h2 id="directory-heading">User directory</h2><p class="management-muted">Find a person and manage their access.</p></div>
                            </div>
                            <div class="management-database" title="Connected portal database">
                                <svg viewBox="0 0 24 24" fill="none" aria-hidden="true"><ellipse cx="12" cy="5" rx="8" ry="3" stroke="currentColor" stroke-width="1.7"/><path d="M4 5v14c0 1.66 3.58 3 8 3s8-1.34 8-3V5M4 12c0 1.66 3.58 3 8 3s8-1.34 8-3" stroke="currentColor" stroke-width="1.7"/></svg>
                                <div><span>Database</span><strong>{{ $databaseName }}</strong></div>
                            </div>
                        </div>
                        <form class="management-read-form management-form management-directory-toolbar" method="POST" action="{{ route('admin.users.read') }}#user-results" data-admin-confirm="Read portal users">
                            @csrf
                            <input type="hidden" name="tab" value="users">
                            <input type="hidden" name="page" value="1">
                            <input type="hidden" name="filter" value="{{ $filter }}">
                            <label>Search users<input type="search" name="search" maxlength="100" value="{{ $search ?? '' }}" placeholder="Name, username, email, or scope"></label>
                            <button class="management-button" type="submit">{{ $users === null ? 'Load users' : 'Search users' }}</button>
                        </form>

                        <div id="user-results" class="management-user-results" tabindex="-1" data-user-results>
                        @if($users === null)
                            <div class="management-empty-state">
                                <span class="management-empty-icon" aria-hidden="true">
                                    <svg viewBox="0 0 24 24" fill="none"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.7"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
                                </span>
                                <h3>Your user directory is ready</h3>
                                <p>Select Load users and confirm your administrator password to fetch account names and details from the database.</p>
                                <span class="management-empty-caption">Each read and change is protected by password confirmation.</span>
                            </div>
                        @else
                            <div class="management-directory-results">
                                <div><h3 class="management-result-title">{{ match($filter) { 'active' => 'Active accounts', 'inactive' => 'Inactive accounts', 'password_changes' => 'Password changes required', default => 'All users' } }}</h3><span class="management-muted">{{ number_format($total) }} {{ $total === 1 ? 'user' : 'users' }}{{ ($search ?? '') !== '' ? ' matching your search' : ' in this view' }}</span></div>
                                @if(($search ?? '') !== '')<span class="management-search-term">{{ $search }}</span>@endif
                            </div>
                            @include('admin.user-pagination', ['paginationTop' => true])
                            <div class="management-table-wrap"><table class="management-table management-directory-table">
                                <thead><tr><th scope="col">Person</th><th scope="col">Portal role</th><th scope="col">Status</th><th scope="col"><span class="management-sr-only">Manage user</span></th></tr></thead>
                                <tbody>
                                    @forelse($users as $user)
                                        <tr class="management-clickable-row" data-user-row>
                                            <td>
                                                <div class="management-user-identity">
                                                    <span class="management-user-avatar" aria-hidden="true">{{ mb_strtoupper(mb_substr($user->name, 0, 1)) }}</span>
                                                    <div class="management-user-details">
                                                        <button type="submit" form="manage-user-{{ $user->id }}" class="management-user-name" aria-label="Manage {{ $user->name }}">{{ $user->name }}</button>
                                                        <span class="management-table-secondary">{{ $user->username }}</span>
                                                        <span class="management-table-secondary">{{ $user->email }}</span>
                                                        @if($user->scope_label)<span class="management-user-scope">{{ $user->scope_label }}</span>@endif
                                                    </div>
                                                </div>
                                            </td>
                                            <td><span class="management-role-badge">{{ $user->user_type === 'ADMIN' ? 'ADMINISTRATOR' : $user->user_type }}</span></td>
                                            <td>
                                                <span class="management-status {{ $user->is_active ? 'management-status--active' : 'management-status--inactive' }}">{{ $user->is_active ? 'Active' : 'Inactive' }}</span>
                                                @if($user->must_change_password)<span class="management-table-secondary">Password change required</span>@endif
                                            </td>
                                            <td>
                                                <form id="manage-user-{{ $user->id }}" method="POST" action="{{ route('admin.users.show', ['user' => $user->id]) }}" class="management-form management-inline-form" data-admin-confirm="Read and manage {{ $user->name }}" data-user-read>
                                                    @csrf
                                                    <button class="management-button management-button--secondary management-button--compact" type="submit" aria-label="Manage {{ $user->name }}">Manage <span aria-hidden="true">&rarr;</span></button>
                                                </form>
                                            </td>
                                        </tr>
                                    @empty
                                        <tr><td colspan="4"><div class="management-empty-state management-empty-state--compact"><h3>No users found</h3><p>Try a different name, username, email, or scope.</p></div></td></tr>
                                    @endforelse
                                </tbody>
                            </table></div>
                            @include('admin.user-pagination', ['paginationTop' => false])
                        @endif
                        </div>
                    </section>
                </div>

                <aside class="management-panel management-create-panel" id="create-user" aria-labelledby="create-user-heading">
                    <div class="management-section-heading">
                        <span class="management-section-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><path d="M15 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M19 8v6m-3-3h6M12 7a4 4 0 1 1-8 0 4 4 0 0 1 8 0Z" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                        <div><h2 id="create-user-heading">Create portal user</h2><p class="management-muted">Add someone to Gateway Property.</p></div>
                    </div>
                    <form method="POST" action="{{ route('admin.users.store') }}" class="management-form" data-admin-confirm="Create this portal user">
                        @csrf
                        @include('admin.user-fields', ['managedUser' => null])
                        <div class="management-create-note">After creating the user, open their profile to assign existing module accounts.</div>
                        <button type="submit" class="management-button">Confirm create user</button>
                    </form>
                </aside>
            </div>
        </main>
    </div>
    @include('partials.admin-password-modal')
</body>
</html>
