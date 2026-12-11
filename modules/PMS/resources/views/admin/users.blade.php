@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/admin/users.blade.php'))) . ' users.blade.php')

@section('title', 'User Management')

@push('styles')
<link rel="stylesheet" href="{{ asset('css/accounts.css') }}?v={{ filemtime(public_path('css/accounts.css')) }}">
@endpush

@section('content')
<div class="page-heading heading-with-action">
    <div><p class="eyebrow">ADMINISTRATION</p><h1>User Management</h1><p>Manage system accounts, roles, and assigned branches.</p></div>
    <div class="user-heading-actions">
        <a class="button button-light" href="{{ route('admin.users.export', request()->only(['search', 'role'])) }}" title="Download all users matching the current filters">Export Excel</a>
        <a class="button button-primary" href="{{ route('admin.users.create') }}">Create User</a>
    </div>
</div>
<section class="panel">
    <form class="filter-bar" method="GET" action="{{ route('admin.users') }}">
        <div class="filter-search"><input name="search" value="{{ request('search') }}" placeholder="Search name or username" aria-label="Search name or username"></div>
        <select name="role" aria-label="Filter by role / designation">
            <option value="">All roles / designations</option>
            @foreach($roles as $value => $label)
                <option value="{{ $value }}" @selected(request('role') === $value || ($value === 'dial_a' && in_array(request('role'), ['pm_support', 'dial_lead'])))>{{ $label }}</option>
            @endforeach
        </select>
        <button class="button button-primary" type="submit">Filter</button>
        <a class="button button-light" href="{{ route('admin.users') }}">Reset</a>
    </form>
    <div class="table-scroll">
        <table class="data-table users-table">
            <thead><tr><th scope="col">Name</th><th scope="col">Username</th><th scope="col">Role / Designation</th><th scope="col">Dealer / Branch</th><th scope="col">Actions</th></tr></thead>
            <tbody>
                @forelse($users as $user)
                    <tr>
                        <td><strong>{{ $user->name }}</strong></td>
                        <td>{{ $user->username }}</td>
                        <td>{{ $user->role_label }}</td>
                        <td>{{ $user->dealer?->name ?? ($user->area ?: 'All areas') }}</td>
                        <td>
                            <div class="user-row-actions">
                                <a class="button button-light" href="{{ route('admin.users.edit', $user) }}" aria-label="Edit {{ $user->name }}">Edit</a>
                                @unless($user->is(auth()->user()))
                                    <form method="POST" action="{{ route('admin.users.destroy', $user) }}" data-admin-confirm="delete-user" data-admin-confirm-name="{{ $user->name }}" data-admin-confirm-username="{{ $user->username }}" data-admin-confirm-title="Delete user?" data-admin-confirm-label="Delete User" data-admin-confirm-loading="Deleting User..." data-admin-confirm-danger>
                                        @csrf
                                        @method('DELETE')
                                        <input type="hidden" name="_account_context" value="delete:{{ $user->getKey() }}">
                                        <noscript><label>Your administrator password <input name="admin_password" type="password" autocomplete="current-password" required></label></noscript>
                                        <button class="button button-danger" type="submit" aria-label="Delete {{ $user->name }}">Delete</button>
                                    </form>
                                @endunless
                            </div>
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="empty-state">No users match your search.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="pagination-wrap">{{ $users->links() }}</div>
</section>

@endsection

@push('scripts')
<script src="{{ asset('js/accounts.js') }}?v={{ filemtime(public_path('js/accounts.js')) }}" defer></script>
@endpush
