@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/profile/edit.blade.php'))) . ' edit.blade.php')

@section('title', 'My Profile')

@section('content')
@php
    $profileContext = 'profile:'.auth()->id();
    $profileInput = fn ($field, $default = null) => old('_account_context') === null || old('_account_context') === $profileContext ? old($field, $default) : $default;
@endphp
<div class="page-heading"><p class="eyebrow">ACCOUNT</p><h1>My Profile</h1><p>Update your display information or change your password.</p></div>
<div class="profile-page-grid">
    <aside class="panel profile-summary"><span class="large-avatar">{{ auth()->user()->initials }}</span><h2>{{ auth()->user()->name }}</h2><p>{{ auth()->user()->role_label }}</p><dl><div><dt>Username</dt><dd>{{ auth()->user()->username }}</dd></div><div><dt>Designation</dt><dd>{{ auth()->user()->designation ?: 'Not set' }}</dd></div>@if(auth()->user()->dealer)<div><dt>Dealer</dt><dd>{{ auth()->user()->dealer->name }}</dd></div>@endif</dl></aside>
    <form class="panel form-panel profile-form" method="POST" action="{{ route('profile.update') }}"
          @if(auth()->user()->isAdmin()) data-admin-confirm="edit-profile" data-admin-confirm-title="Save Administrator Profile" data-admin-confirm-description="Confirm your profile changes with your current administrator password." data-admin-confirm-label="Save Profile" data-admin-confirm-loading="Saving Profile..." data-admin-confirm-password-field="current_password" data-draft-version="{{ hash('sha256', json_encode(auth()->user()->only(['name', 'username', 'designation', 'role', 'dealer_id']))) }}" @endif>
        @csrf @method('PATCH')
        <input type="hidden" name="_account_context" value="{{ $profileContext }}">
        <div class="form-section"><h2>Profile Information</h2><div class="form-grid two-col"><div class="form-field"><label for="name">Name <em>*</em></label><input id="name" name="name" value="{{ $profileInput('name', auth()->user()->name) }}" required></div><div class="form-field"><label for="designation">Designation</label><input id="designation" name="designation" value="{{ $profileInput('designation', auth()->user()->designation) }}"></div><div class="form-field"><label>Username</label><input value="{{ auth()->user()->username }}" readonly><small>Contact the administrator to change your sign-in username.</small></div></div></div>
        <div class="form-section no-border"><h2>Change Password</h2><p class="section-help">Leave these fields blank to keep your existing password.</p><div class="form-grid two-col">@unless(auth()->user()->isAdmin())<div class="form-field"><label for="current_password">Current Password</label><input id="current_password" name="current_password" type="password" autocomplete="current-password"></div><div></div>@endunless<div class="form-field"><label for="password">New Password</label><input id="password" name="password" type="password" autocomplete="new-password"></div><div class="form-field"><label for="password_confirmation">Confirm New Password</label><input id="password_confirmation" name="password_confirmation" type="password" autocomplete="new-password"></div></div></div>
        <div class="form-actions"><button class="button button-primary" type="submit">Save Profile</button></div>
    </form>
</div>
@endsection
