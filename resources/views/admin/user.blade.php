<!DOCTYPE html>
<html lang="en">
<head>@include('partials.portal-head', ['pageTitle' => 'Manage portal user'])</head>
<body class="management-body">
    @php
        $nameParts = preg_split('/\s+/', trim($managedUser->name));
        $initials = mb_strtoupper(mb_substr($nameParts[0] ?? '', 0, 1).(count($nameParts) > 1 ? mb_substr(end($nameParts), 0, 1) : ''));
        $validAssignments = 0;
        foreach ($availableCards as $cardSlug) {
            $assignment = $mappings[$cardSlug] ?? null;
            if ($assignment) {
                foreach ($candidates[$cardSlug] ?? [] as $candidate) {
                    if ((string) $assignment->native_user_id === (string) $candidate['id'] && $assignment->expected_native_user_type === $candidate['user_type']) {
                        $validAssignments++;
                        break;
                    }
                }
            }
        }
        $systemCount = count($availableCards);
        $accessPercent = $systemCount ? (int) round($validAssignments / $systemCount * 100) : 0;
        $isSelf = (string) $managedUser->id === $account['id'];
    @endphp
    <div class="portal-shell">
        <header class="topbar"><div class="topbar__inner">@include('partials.portal-brand') @include('partials.portal-profile')</div></header>
        <main class="management-main management-workspace">
            <nav class="management-breadcrumb" aria-label="Breadcrumb"><a href="{{ route('admin.users.index') }}">User Management</a><span aria-hidden="true">/</span><span>Account details</span></nav>
            <div class="management-hero management-user-hero">
                <div class="management-user-heading">
                    <span class="management-detail-avatar" aria-hidden="true">{{ $initials }}</span>
                    <div class="management-hero-copy">
                        <span class="section-kicker">Portal user #{{ $managedUser->id }}</span>
                        <h1>{{ $managedUser->name }}</h1>
                        <p>{{ $managedUser->username }} <span aria-hidden="true">&middot;</span> {{ $managedUser->email }}</p>
                        <div class="management-heading-badges">
                            <span class="management-role-badge">{{ $managedUser->user_type === 'ADMIN' ? 'ADMINISTRATOR' : $managedUser->user_type }}</span>
                            <span class="management-status {{ $managedUser->is_active ? 'management-status--active' : 'management-status--inactive' }}">{{ $managedUser->is_active ? 'Active' : 'Inactive' }}</span>
                        </div>
                    </div>
                </div>
                <div class="management-access-overview">
                    <strong>{{ $validAssignments }} <span>/ {{ $systemCount }}</span></strong>
                    <span>Systems assigned</span>
                    <div class="management-access-track" aria-hidden="true"><span style="width: {{ $accessPercent }}%"></span></div>
                    <small>All web systems are available</small>
                </div>
            </div>
            @include('partials.auth-messages')
            @if(!$managedUser->is_active)
                <div class="management-notice">This account is inactive. The user cannot sign in or launch systems until you activate their account.</div>
            @endif

            <div class="management-account-grid">
                <section class="management-panel management-account-panel" aria-labelledby="account-details-heading">
                    <div class="management-section-heading">
                        <span class="management-section-number" aria-hidden="true">01</span>
                        <div><h2 id="account-details-heading">Account details</h2><p class="management-muted">Manage identity, portal role, and account status.</p></div>
                    </div>
                    @if($managedUser->scope_label)
                        <div class="management-scope"><span>Assigned scope</span><strong>{{ $managedUser->scope_label }}</strong></div>
                    @endif
                    <form method="POST" action="{{ route('admin.users.update', ['user' => $managedUser->id]) }}" class="management-form" data-admin-confirm="Update {{ $managedUser->name }}">
                        @csrf @method('PUT')
                        <input type="hidden" name="version" value="{{ $version }}">
                        @include('admin.user-fields')
                        <div class="management-form-footer"><p class="management-muted">System access is managed through the assignments below.</p><button type="submit" class="management-button">Confirm update user</button></div>
                    </form>
                </section>

                <section class="management-panel management-security-panel" aria-labelledby="password-security-heading">
                    <div class="management-section-heading">
                        <span class="management-section-number" aria-hidden="true">02</span>
                        <div><h2 id="password-security-heading">Password &amp; security</h2><p class="management-muted">Change user password with administrator confirmation.</p></div>
                    </div>
                    <div class="management-security-note">
                        <span class="management-security-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none"><rect x="5" y="10" width="14" height="11" rx="2" stroke="currentColor" stroke-width="1.7"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 5v2" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg></span>
                        <div>
                            <strong>{{ $managedUser->must_change_password ? 'Password change required' : 'Password is set' }}</strong>
                            <p>{{ $isSelf ? 'Choose a new administrator password. You will need to sign in again after saving.' : ($managedUser->must_change_password ? 'This user must change their temporary password on their next sign in.' : 'Resetting the password requires the user to choose a new password on their next sign in.') }}</p>
                        </div>
                    </div>
                    <form method="POST" action="{{ route('admin.users.password', ['user' => $managedUser->id]) }}" class="management-form" data-admin-confirm="Change the password for {{ $managedUser->name }}">
                        @csrf
                        <input type="hidden" name="version" value="{{ $version }}">
                        @include('admin.password-fields', ['passwordLabel' => $isSelf ? 'New administrator password' : 'New temporary password'])
                        <div class="management-form-footer"><p class="management-muted">Confirm this change with your administrator password.</p><button type="submit" class="management-button">Confirm password change</button></div>
                    </form>
                </section>
            </div>

            <section class="management-panel management-access-panel" aria-labelledby="module-assignments-heading">
                <div class="management-panel-heading">
                    <div class="management-section-heading">
                        <span class="management-section-number" aria-hidden="true">03</span>
                        <div><h2 id="module-assignments-heading">Module account assignments</h2><p class="management-muted">Assign any web system to this user by selecting an existing module account.</p></div>
                    </div>
                    <span class="management-count-badge">{{ $systemCount }} web systems</span>
                </div>
                <div class="management-module-grid">
                    @foreach($availableCards as $slug)
                        @php
                            $card = config('portal.cards.'.$slug);
                            $mapping = $mappings[$slug] ?? null;
                            $moduleCandidates = $candidates[$slug] ?? [];
                            $assignedAccount = null;
                            foreach ($moduleCandidates as $candidate) {
                                if ($mapping && (string) $mapping->native_user_id === (string) $candidate['id']) {
                                    $assignedAccount = $candidate;
                                    break;
                                }
                            }
                            $validMapping = $assignedAccount && $mapping->expected_native_user_type === $assignedAccount['user_type'];
                            $state = $mapping ? ($validMapping ? 'assigned' : 'review') : 'unassigned';
                            $stateLabel = match ($state) { 'assigned' => 'Assigned', 'review' => 'Needs review', default => 'Not assigned' };
                        @endphp
                        <article class="management-module-card management-module-card--{{ $state }}" aria-labelledby="module-title-{{ $slug }}">
                            <div class="management-module-card-top">
                                <span class="management-module-icon management-module-icon--{{ $card['tone'] }}" aria-hidden="true">@include('partials.module-icon', ['icon' => $card['icon']])</span>
                                <span class="management-assignment-state management-assignment-state--{{ $state }}">{{ $stateLabel }}</span>
                            </div>
                            <div class="management-module-title"><h3 id="module-title-{{ $slug }}">{{ $card['title'] }}</h3><p>{{ $card['description'] }}</p></div>
                            <div class="management-assigned-account">
                                <span>Current assignment</span>
                                <strong>{{ $assignedAccount['name'] ?? ($mapping && $mapping->native_user_id ? 'Account #'.$mapping->native_user_id : 'No account assigned') }}</strong>
                                @if($mapping && $mapping->native_user_id)<small>#{{ $mapping->native_user_id }} <span aria-hidden="true">&middot;</span> {{ $mapping->expected_native_user_type }}</small>@endif
                                @if(!empty($assignedAccount['scope_label']))<small>{{ $assignedAccount['scope_label'] }}</small>@endif
                            </div>
                            @if($mapping && !$validMapping)<p class="management-module-hint">The saved account is unavailable or its role has changed. Select an eligible account to restore this assignment.</p>@endif
                            @if(count($moduleCandidates))
                                <form method="POST" action="{{ route('admin.users.mapping', ['user' => $managedUser->id]) }}" class="management-form management-module-form" data-admin-confirm="Assign {{ $card['title'] }} to {{ $managedUser->name }}">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $version }}"><input type="hidden" name="source" value="{{ $slug }}">
                                    <label for="module-account-{{ $slug }}">Module account</label>
                                    <select id="module-account-{{ $slug }}" name="native_user_id" required>
                                        <option value="">Select an existing module account</option>
                                        @foreach($moduleCandidates as $native)
                                            <option value="{{ $native['id'] }}" @selected($mapping && (string) $mapping->native_user_id === (string) $native['id'])>{{ $native['name'] }} &middot; {{ $native['identifier'] }} &middot; {{ $native['user_type'] }} &middot; #{{ $native['id'] }}@if(!empty($native['scope_label'])) &middot; {{ $native['scope_label'] }}@endif</option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="management-button management-button--secondary">{{ $mapping ? 'Update assignment' : 'Confirm assignment' }}</button>
                                </form>
                            @else
                                <p class="management-module-hint">No eligible accounts are available. Create or activate an account in this module, then read this user again.</p>
                            @endif
                            @if($mapping)
                                <form method="POST" action="{{ route('admin.users.mapping.destroy', ['user' => $managedUser->id, 'source' => $slug]) }}" class="management-form management-module-remove" data-admin-confirm="Remove {{ $card['title'] }} from {{ $managedUser->name }}" data-admin-confirm-danger>
                                    @csrf @method('DELETE')<input type="hidden" name="version" value="{{ $version }}">
                                    <button type="submit" class="management-text-button">Remove assignment</button>
                                </form>
                            @endif
                        </article>
                    @endforeach
                </div>
                <p class="management-access-footnote">All web systems can be assigned regardless of portal role. Access requires an active portal user and a valid module account. The assigned account's permissions and scope apply inside each module. @if(app(\App\Services\PortalAccess::class)->canonicalRole($managedUser->user_type) === 'ADMIN')Administrators may retain access through default module accounts when an assignment is removed or unavailable.@elseRemoving an assignment blocks access immediately.@endif</p>
            </section>

            @if(!$isSelf)
                <section class="management-panel management-panel--danger management-danger-panel">
                    <div><h2>Delete portal user</h2><p>Delete {{ $managedUser->name }} and remove their portal connections. This action cannot be undone.</p></div>
                    <form method="POST" action="{{ route('admin.users.destroy', ['user' => $managedUser->id]) }}" class="management-form management-inline-form" data-admin-confirm="Permanently delete {{ $managedUser->name }}" data-admin-confirm-danger>
                        @csrf @method('DELETE')<input type="hidden" name="version" value="{{ $version }}">
                        <button type="submit" class="management-button management-button--danger">Confirm delete user</button>
                    </form>
                </section>
            @endif
            <a class="management-back-link" href="{{ route('admin.users.index') }}">&larr; Back to User Management</a>
        </main>
    </div>
    @include('partials.admin-password-modal')
</body>
</html>
