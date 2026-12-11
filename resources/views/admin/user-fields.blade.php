<div class="management-field-grid">
    <label>Full name<input name="name" required maxlength="255" value="{{ old('name', $managedUser->name ?? '') }}" autocomplete="off"></label>
    <label>Username<input name="username" required maxlength="255" pattern="[A-Za-z0-9._-]+" value="{{ old('username', $managedUser->username ?? '') }}" autocomplete="off"></label>
    <label>Email<input type="email" name="email" required maxlength="255" value="{{ old('email', $managedUser->email ?? '') }}" autocomplete="off"></label>
    <label>Portal role<select name="user_type" required>
        @foreach($roles as $role)<option value="{{ $role }}" @selected(old('user_type', $managedUser->user_type ?? 'USER') === $role)>{{ match ($role) { 'ADMIN' => 'ADMINISTRATOR', 'ASM' => 'ASM (AFTERSALES MANAGER)', default => $role } }}</option>@endforeach
    </select></label>
    <label>Status<select name="is_active" required><option value="1" @selected((string) old('is_active', $managedUser->is_active ?? 1) === '1')>Active</option><option value="0" @selected((string) old('is_active', $managedUser->is_active ?? 1) === '0')>Inactive</option></select></label>
</div>
@if(!$managedUser)
    @include('admin.password-fields', ['passwordLabel' => 'Temporary user password'])
    <p class="management-muted">The new user must change this password in the first-login modal before accessing modules.</p>
@endif
