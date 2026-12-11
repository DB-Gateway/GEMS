@extends('layouts.app')
@section('sidebar-version', date('YmdHis', filemtime(resource_path('views/dealers/edit.blade.php'))) . ' edit.blade.php')

@section('title', 'Edit Dealer')

@section('content')
<div class="page-heading narrow-heading">
    <p class="eyebrow">DEALER DIRECTORY</p>
    <h1>Edit Dealer</h1>
    <p>Update the details for {{ $dealer->name }}.</p>
</div>

<form class="panel form-panel" method="POST" action="{{ route('dealers.update', $dealer) }}"
      @if(auth()->user()->isAdmin()) data-admin-confirm="edit-dealer" data-admin-confirm-title="Save Dealer Changes" data-admin-confirm-description="Confirm the changes to {{ $dealer->name }}." data-admin-confirm-label="Save Changes" data-admin-confirm-loading="Saving Changes..." data-draft-version="{{ hash('sha256', json_encode($dealer->only(['source_no', 'name', 'brand', 'city', 'area', 'address', 'point_person_1', 'contact_1', 'point_person_2', 'contact_2']))) }}" @endif>
    @csrf
    @method('PUT')
    @include('dealers.partials.form')
    <div class="form-actions">
        <a class="button button-light" href="{{ route('dealers.index') }}">Cancel</a>
        <button class="button button-primary" type="submit">Save Changes</button>
    </div>
</form>
@endsection
