@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/admin/roles.blade.php'))) . ' roles.blade.php')

@section('title', 'Role Management')

@section('content')
<div class="page-heading"><p class="eyebrow">ACCESS CONTROL</p><h1>Role Management</h1><p>View the responsibilities enforced for each role in the system.</p></div>
<div class="role-grid">
    <article class="panel role-card"><div class="role-card-head"><span class="role-icon admin-role">A</span><div><h2>Administrator</h2><p>{{ $counts['admin'] ?? 0 }} account</p></div></div><ul><li>Monitor all requests and request history</li><li>Create, edit, and delete user accounts</li><li>View roles, branches, and audit logs</li><li>Cannot assign work or change request status</li></ul></article>
    @foreach(['pm_manager' => 'PM Manager', 'pm_admin' => 'PM Admin'] as $role => $label)
        <article class="panel role-card"><div class="role-card-head"><span class="role-icon manager-role">{{ $role === 'pm_admin' ? 'A' : 'M' }}</span><div><h2>{{ $label }}</h2><p>{{ $counts[$role] ?? 0 }} account</p></div></div><ul><li>Review requests and update priority with password confirmation</li><li>Assign requests to Dial-A or In house and manage in-house work</li><li>Manage dealer records and publish completed request reports</li></ul></article>
    @endforeach
    <article class="panel role-card"><div class="role-card-head"><span class="role-icon support-role">D</span><div><h2>Dial-A</h2><p>{{ ($counts['dial_a'] ?? 0) + ($counts['pm_support'] ?? 0) + ($counts['dial_lead'] ?? 0) }} account</p></div></div><ul><li>All Dial-A users share requests confirmed for Dial-A by the PM team</li><li>Conducts inspections and records accompanying branch representatives</li><li>Exclusively authorized to upload Work Order image attachments</li><li>Exclusively authorized to upload Service Report image attachments</li><li>Officially confirms and finishes requests after confirmation prompt</li></ul></article>
    <article class="panel role-card"><div class="role-card-head"><span class="role-icon dealer-role">D</span><div><h2>Dealer</h2><p>{{ $counts['dealer'] ?? 0 }} accounts</p></div></div><ul><li>Submit requests for their assigned branch</li><li>Attach request photos and documents</li><li>View only their dealership's requests</li></ul></article>
</div>
@endsection
