@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/admin/users/form.blade.php'))) . ' form.blade.php')

@section('title', $user->exists ? 'Edit User' : 'Create User')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/accounts.css') }}?v={{ filemtime(public_path('css/accounts.css')) }}">
@endpush

@section('content')
@php
    $accountContext = $user->exists ? 'edit:'.$user->getKey() : 'create';
    $hasAccountInput = old('_account_context') === $accountContext;
    $accountInput = fn ($field, $default = null) => $hasAccountInput ? old($field, $default) : $default;
    $selectedRole = $accountInput('role', $user->isDialA() ? 'dial_a' : $user->role);
    $passwordContext = 'password:'.$user->getKey();
@endphp
<div class="page-heading narrow-heading">
    <p class="eyebrow">USER MANAGEMENT</p>
    <h1>{{ $user->exists ? 'Edit User' : 'Create User' }}</h1>
    <p>{{ $user->exists ? 'Update account information, role, and dealer assignment.' : 'Add an account and assign the correct role and dealer access.' }}</p>
</div>

<form class="panel form-panel" method="POST" action="{{ $user->exists ? route('admin.users.update', $user) : route('admin.users.store') }}" data-admin-confirm="{{ $user->exists ? 'edit-user' : 'create-user' }}" data-admin-confirm-title="{{ $user->exists ? 'Save account changes?' : 'Create user?' }}" data-admin-confirm-label="{{ $user->exists ? 'Save Changes' : 'Create User' }}" data-admin-confirm-loading="{{ $user->exists ? 'Saving Changes...' : 'Creating User...' }}" data-account-saved-values="{{ json_encode(['name' => $user->name, 'username' => $user->username, 'role' => $user->isDialA() ? 'dial_a' : $user->role, 'dealer_brand' => $user->dealer?->brand, 'dealer_id' => $user->dealer_id]) }}" @if($user->exists) data-draft-version="{{ hash('sha256', json_encode([...$user->only(['name', 'username', 'role', 'dealer_id']), 'dealer_brand' => $user->dealer?->brand])) }}" @endif>
    @csrf
    @if($user->exists) @method('PUT') @endif
    <input type="hidden" name="_account_context" value="{{ $accountContext }}">
    <div class="account-draft-notice" data-account-draft-notice hidden>
        <span role="status">Your unsaved account changes were restored.</span>
        <button class="button button-light" type="button" data-account-discard-draft>{{ $user->exists ? 'Use saved information' : 'Clear restored draft' }}</button>
    </div>
    <div class="form-section">
        <h2>Account Information</h2>
        <div class="form-grid two-col">
            <div class="form-field">
                <label for="name">Name <em>*</em></label>
                <input id="name" name="name" value="{{ $accountInput('name', $user->name) }}" maxlength="255" autocomplete="off" required autofocus>
            </div>
            <div class="form-field">
                <label for="username">Username <em>*</em></label>
                <input id="username" name="username" type="text" value="{{ $accountInput('username', $user->username) }}" maxlength="255" autocomplete="off" required>
            </div>
            <div class="form-field">
                <label for="role">Role / Designation <em>*</em></label>
                <select id="role" name="role" required data-user-role>
                    @foreach($roles as $value => $label)
                        <option value="{{ $value }}" @selected($selectedRole === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                @if($user->is(auth()->user()))<small>Your account must keep its Administrator role.</small>@endif
            </div>
            <div class="form-field" data-dealer-field @if($selectedRole !== 'dealer') hidden @endif>
                <label for="dealer_brand">Dealer <em data-dealer-required @if($selectedRole !== 'dealer') hidden @endif>*</em></label>
                <select id="dealer_brand" name="dealer_brand" data-user-dealer-brand @required($selectedRole === 'dealer') aria-describedby="dealer-help">
                    <option value="">Select a dealer</option>
                    @foreach($dealerBrands as $dealerBrand)
                        <option value="{{ $dealerBrand }}" @selected($accountInput('dealer_brand', $user->dealer?->brand) === $dealerBrand)>{{ $dealerBrand }}</option>
                    @endforeach
                </select>
                <small id="dealer-help">Choose a dealer to load its available branches.</small>
            </div>
            <div class="form-field" data-branch-field @if($selectedRole !== 'dealer') hidden @endif>
                <label for="dealer_id">Branch <em data-branch-required @if($selectedRole !== 'dealer') hidden @endif>*</em></label>
                <select id="dealer_id" name="dealer_id" data-user-dealer data-user-editing="{{ $user->exists ? 'true' : 'false' }}" @required($selectedRole === 'dealer') aria-describedby="branch-help">
                    <option value="">Select a branch</option>
                    @foreach($dealers as $dealer)
                        <option
                            value="{{ $dealer->id }}"
                            data-dealer-brand="{{ $dealer->brand }}"
                            data-dealer-name="{{ $dealer->name }}"
                            data-dealer-city="{{ $dealer->city }}"
                            data-dealer-area="{{ $dealer->area }}"
                            data-dealer-address="{{ $dealer->address }}"
                            data-dealer-contact="{{ collect([$dealer->point_person_1, $dealer->contact_1, $dealer->point_person_2, $dealer->contact_2])->filter()->implode(' · ') }}"
                            data-dealer-edit-url="{{ route('dealers.edit', $dealer) }}"
                            @selected((string) $accountInput('dealer_id', $user->dealer_id) === (string) $dealer->id)
                        >{{ $dealer->city ?: $dealer->name }}{{ $dealer->name ? ' — '.$dealer->name : '' }}</option>
                    @endforeach
                </select>
                <small id="branch-help">Select the branch this Dealer account can access.</small>
            </div>
            <div class="form-field" data-area-field @if($selectedRole !== 'pm_manager') hidden @endif>
                <label for="area">Assigned Area</label>
                <select id="area" name="area" data-user-area aria-describedby="area-help">
                    <option value="">All Areas (Unrestricted)</option>
                    @foreach($areas ?? [] as $areaOption)
                        <option value="{{ $areaOption }}" @selected($accountInput('area', $user->area) === $areaOption)>{{ $areaOption }}</option>
                    @endforeach
                </select>
                <small id="area-help">Optional for PM Managers. Restrict requests and dealers to a specific region (e.g. VISMIN or Luzon).</small>
            </div>
        </div>

        <section class="dealer-information" data-dealer-information hidden aria-live="polite">
            <div class="dealer-information-heading">
                <div>
                    <p class="eyebrow">ASSIGNED DEALER</p>
                    <h3 data-dealer-info-name></h3>
                </div>
                @if($user->exists)
                    <a class="button button-light" href="#" data-dealer-edit-link hidden>Edit Dealer Information</a>
                @endif
            </div>
            <dl class="dealer-information-grid">
                <div><dt>Brand</dt><dd data-dealer-info-brand>—</dd></div>
                <div><dt>Branch (City)</dt><dd data-dealer-info-city>—</dd></div>
                <div><dt>Area</dt><dd data-dealer-info-area>—</dd></div>
                <div><dt>Address</dt><dd data-dealer-info-address>—</dd></div>
                <div class="dealer-information-wide"><dt>Contacts</dt><dd data-dealer-info-contact>—</dd></div>
            </dl>
        </section>
    </div>
    @unless($user->exists)
        <div class="preset-password-note">
            <strong>Preset password: <code data-preset-password>{{ \App\Models\User::defaultPasswordForRole($selectedRole ?? 'dealer') }}</code></strong>
            <p>The user will be prompted to choose a new password when they first sign in.</p>
        </div>
    @endunless
    <noscript><div class="form-field"><label>Your Administrator Password <em>*</em><input name="admin_password" type="password" autocomplete="current-password" required></label></div></noscript>
    <div class="form-actions">
        <a class="button button-light" href="{{ route('admin.users') }}">Cancel</a>
        <button class="button button-primary" type="submit">{{ $user->exists ? 'Save Changes' : 'Create User' }}</button>
    </div>
</form>

@if($user->exists)
    <section class="panel form-panel password-access-panel">
        <div class="form-section no-border">
            <h2>Password Access</h2>
            @if($user->is(auth()->user()))
                <p class="section-help">For security, change your own password from <a href="{{ route('profile.edit') }}">My Profile</a>.</p>
            @else
                <p class="section-help">Reset to the role preset or set a password manually after confirming your administrator password.</p>
                @error('user')<div class="alert alert-error password-access-alert">{{ $message }}</div>@enderror

                <div class="password-option-grid" style="grid-template-columns: 1fr;">
                    <article class="password-option-card">
                        <div>
                            <p class="eyebrow">ROLE PRESET</p>
                            <h3>Reset to preset password</h3>
                            <p>Saved role: <strong>{{ $user->role_label }}</strong>. Preset password: <code>{{ \App\Models\User::defaultPasswordForRole($user->isDialA() ? 'dial_a' : $user->role) }}</code></p>
                            <p>The user must choose a new password at their next sign-in. Save any role changes before resetting the password.</p>
                        </div>
                        <form method="POST" action="{{ route('admin.users.password.preset', $user) }}" data-admin-confirm="preset-password-user" data-admin-confirm-title="Reset to preset password?" data-admin-confirm-description="Reset the password for {{ $user->name }} ({{ $user->username }}) to the preset for their saved role. They must choose a new password at their next sign-in." data-admin-confirm-label="Reset to Preset Password" data-admin-confirm-loading="Resetting Password..." data-no-draft>
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="_account_context" value="preset-password:{{ $user->getKey() }}">
                            <noscript><div class="form-field"><label>Your Administrator Password <em>*</em><input name="admin_password" type="password" autocomplete="current-password" required></label></div></noscript>
                            <button class="button button-primary" type="submit">Reset to Preset Password</button>
                        </form>
                    </article>
                    <article class="password-option-card">
                        <div>
                            <p class="eyebrow">PASSWORD RESET</p>
                            <h3>Set password manually</h3>
                            <p>Confirm your administrator identity before replacing this user’s password.</p>
                        </div>
                        <form method="POST" action="{{ route('admin.users.password.update', $user) }}" data-admin-confirm="password-user" data-admin-confirm-name="{{ $user->name }}" data-admin-confirm-username="{{ $user->username }}" data-admin-confirm-title="Replace user password?" data-admin-confirm-label="Update User Password" data-admin-confirm-loading="Updating Password..." data-no-draft>
                            @csrf
                            @method('PATCH')
                            <input type="hidden" name="_account_context" value="{{ $passwordContext }}">
                            <div class="form-field">
                                <label for="password">New Password <em>*</em></label>
                                <input id="password" name="password" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                            </div>
                            <div class="form-field">
                                <label for="password_confirmation">Confirm New Password <em>*</em></label>
                                <input id="password_confirmation" name="password_confirmation" type="password" minlength="8" maxlength="72" autocomplete="new-password" required>
                            </div>
                            <noscript><div class="form-field"><label>Your Administrator Password <em>*</em><input name="admin_password" type="password" autocomplete="current-password" required></label></div></noscript>
                            <label class="password-change-check">
                                <input type="checkbox" name="require_password_change" value="1" @checked(old('_account_context') === $passwordContext ? old('require_password_change', false) : true)>
                                <span>Require the user to choose a new password at next sign-in</span>
                            </label>
                            <button class="button button-primary" type="submit">Update User Password</button>
                        </form>
                    </article>
                </div>
            @endif
        </div>
    </section>
@endif
@endsection

@push('scripts')
<script src="{{ asset('js/accounts.js') }}?v={{ filemtime(public_path('js/accounts.js')) }}" defer></script>
@endpush
