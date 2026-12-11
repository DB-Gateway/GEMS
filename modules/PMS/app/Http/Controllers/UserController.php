<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Dealer;
use App\Models\PropertyRequest;
use App\Models\User;
use App\Models\WebPushSubscription;
use App\Support\AdminActionConfirmation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function create(Request $request)
    {
        $this->adminOnly($request);

        return view('admin.users.form', $this->formData(new User(['role' => 'dealer'])));
    }

    public function store(Request $request)
    {
        $this->adminOnly($request);
        AdminActionConfirmation::validate($request);
        $data = $this->validatedUser($request);

        try {
            DB::transaction(function () use ($data): void {
                $this->releaseDeletedUsername($data['username']);
                $user = User::create([
                    ...$data,
                    'password' => User::defaultPasswordForRole($data['role']),
                    'must_change_password' => true,
                    'is_active' => true,
                ]);
                AuditLog::record('user_created', "Created user {$user->name} ({$user->username}).", $user);
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['username' => 'This username is already assigned to an account.']);
        }

        return $this->savedResponse($request, route('admin.users'), 'User created successfully. They must change the preset password when they first sign in.');
    }

    public function edit(Request $request, User $user)
    {
        $this->adminOnly($request);

        return view('admin.users.form', $this->formData($user));
    }

    public function update(Request $request, User $user)
    {
        $this->adminOnly($request);
        AdminActionConfirmation::validate($request);
        $data = $this->validatedUser($request, $user);

        if ($user->is($request->user()) && $data['role'] !== 'admin') {
            throw ValidationException::withMessages(['role' => 'You cannot remove your own administrator role.']);
        }

        try {
            DB::transaction(function () use ($user, $data): void {
                $user = User::query()->lockForUpdate()->findOrFail($user->id);
                $this->releaseDeletedUsername($data['username']);
                if ($user->username !== $data['username']) {
                    DB::table('password_reset_tokens')->where('username', $user->username)->delete();
                }
                $user->fill($data)->save();
                if (! $user->isDialA()) {
                    $this->releaseOpenAssignments($user);
                }
                AuditLog::record('user_updated', "Updated user {$user->name} ({$user->username}).", $user);
            });
        } catch (UniqueConstraintViolationException $exception) {
            throw ValidationException::withMessages(['username' => 'This username is already assigned to an account.']);
        }

        if ($user->is($request->user())) {
            $request->user()->refresh();
        }

        return $this->savedResponse($request, route('admin.users'), 'User updated successfully.');
    }

    public function destroy(Request $request, User $user)
    {
        $this->adminOnly($request);
        AdminActionConfirmation::validate($request);

        if ($user->is($request->user())) {
            throw ValidationException::withMessages(['user' => 'You cannot delete your own administrator account.']);
        }

        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $username = $user->username;
            AuditLog::record('user_deleted', "Deleted user {$user->name} ({$username}).", $user, ['username' => $username]);
            $user->forceFill(['is_active' => false, 'remember_token' => Str::random(60)])->save();
            $this->releaseOpenAssignments($user);
            $user->delete();
            WebPushSubscription::where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('username', $username)->delete();
            if (config('session.driver') === 'database') {
                DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                    ->where('user_id', $user->id)->delete();
            }
            $this->releaseDeletedUsername($username);
        });

        return $this->savedResponse($request, route('admin.users'), 'User deleted successfully. Their request history has been preserved.');
    }

    public function sendPasswordReset(Request $request, User $user)
    {
        $this->adminOnly($request);
        $this->ensureDifferentUser($request, $user);

        throw ValidationException::withMessages([
            'password_email' => 'Email recovery is decommissioned. Please use the Set Password Manually option below.',
        ]);
    }

    public function updatePassword(Request $request, User $user)
    {
        $this->adminOnly($request);
        $this->ensureDifferentUser($request, $user);

        $data = $request->validate([
            'admin_password' => ['required', 'string', 'current_password'],
            'password' => [
                'required', 'string', 'confirmed', 'min:8', 'max:72',
                function (string $attribute, mixed $value, \Closure $fail) use ($user): void {
                    if (is_string($value) && Hash::check($value, $user->password)) {
                        $fail('The new password must be different from the user\'s current password.');
                    }
                },
            ],
            'require_password_change' => ['sometimes', 'boolean'],
        ], [
            'admin_password.current_password' => 'Your administrator password is incorrect.',
        ]);

        $mustChangePassword = $request->boolean('require_password_change');

        DB::transaction(function () use ($user, $data, $mustChangePassword): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $this->saveUserPassword($user, $data['password'], $mustChangePassword);
        });

        $message = $mustChangePassword
            ? 'Temporary password saved. The user must choose a new password at their next sign-in.'
            : 'The user password was updated successfully.';

        return $this->savedResponse($request, route('admin.users.edit', $user), $message);
    }

    public function resetPresetPassword(Request $request, User $user)
    {
        $this->adminOnly($request);
        $this->ensureDifferentUser($request, $user);
        AdminActionConfirmation::validate($request);

        DB::transaction(function () use ($user): void {
            $user = User::query()->lockForUpdate()->findOrFail($user->id);
            $role = $user->isDialA() ? 'dial_a' : $user->role;
            $this->saveUserPassword($user, User::defaultPasswordForRole($role), true, [
                'reset_to_preset' => true,
                'role' => $role,
            ]);
        });

        return $this->savedResponse($request, route('admin.users.edit', $user), 'Password reset to the account role preset. The user must choose a new password at their next sign-in.');
    }

    private function saveUserPassword(User $user, string $password, bool $mustChangePassword, array $metadata = []): void
    {
        $user->forceFill([
            'password' => $password,
            'must_change_password' => $mustChangePassword,
            'remember_token' => Str::random(60),
        ])->save();
        DB::table('password_reset_tokens')->where('username', $user->username)->delete();
        if (config('session.driver') === 'database') {
            DB::connection(config('session.connection'))->table(config('session.table', 'sessions'))
                ->where('user_id', $user->id)->delete();
        }
        AuditLog::record(
            'password_changed_by_admin',
            "Changed the password for {$user->name} ({$user->username}).",
            $user,
            ['must_change_password' => $mustChangePassword, ...$metadata]
        );
    }

    private function adminOnly(Request $request): void
    {
        abort_unless($request->user()->isAdmin(), 403);
    }

    private function ensureDifferentUser(Request $request, User $user): void
    {
        if ($user->is($request->user())) {
            throw ValidationException::withMessages([
                'user' => 'Use My Profile to change your own administrator password.',
            ]);
        }
    }

    private function releaseOpenAssignments(User $user): void
    {
        PropertyRequest::where('assigned_support_id', $user->id)
            ->whereNull('completed_at')->where('status', '!=', 'completed')
            ->update(['assigned_support_id' => null]);
    }

    private function releaseDeletedUsername(string $username): void
    {
        foreach (User::onlyTrashed()->where('username', $username)->lockForUpdate()->get() as $deletedUser) {
            // Keep the historical account and its relationships, but free its sign-in name.
            DB::table('password_reset_tokens')->where('username', $username)->delete();
            AuditLog::record('deleted_username_released', "Released username {$username} from deleted account {$deletedUser->name}.", $deletedUser, ['username' => $username]);
            $deletedUser->forceFill(['username' => '__deleted_'.$deletedUser->id.'_'.Str::uuid()])->save();
        }
    }

    private function savedResponse(Request $request, string $redirect, string $message)
    {
        $request->session()->flash('status', $message);

        return $request->expectsJson()
            ? response()->json(['success' => true, 'redirect' => $redirect])
            : redirect($redirect);
    }

    private function formData(User $user): array
    {
        $dealers = Dealer::query()->orderBy('brand')->orderBy('city')->orderBy('name')->get();

        return [
            'user' => $user,
            'roles' => User::ROLES,
            'dealers' => $dealers,
            'dealerBrands' => $dealers->pluck('brand')->filter()->unique()->sort()->values(),
            'areas' => Dealer::whereNotNull('area')->where('area', '!=', '')->distinct()->orderBy('area')->pluck('area'),
        ];
    }

    private function validatedUser(Request $request, ?User $user = null): array
    {
        foreach (['name', 'username'] as $field) {
            $value = $request->input($field);
            if (is_string($value)) {
                $request->merge([$field => trim($value)]);
            }
        }

        $dealerIdExistsRule = Rule::exists('dealers', 'id');
        if ($request->input('role') === 'dealer') {
            $dealerIdExistsRule->where(fn ($query) => $query->where('brand', $request->input('dealer_brand')));
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['bail', 'required', 'string', 'max:255', Rule::unique('users')->withoutTrashed()->ignore($user)],
            'role' => ['required', Rule::in(array_keys(User::ROLES))],
            'dealer_brand' => ['nullable', 'required_if:role,dealer', 'string', 'max:255', Rule::exists('dealers', 'brand')],
            'dealer_id' => ['nullable', 'required_if:role,dealer', 'integer', $dealerIdExistsRule],
            'area' => ['nullable', 'string', 'max:255'],
        ], [
            'dealer_brand.required_if' => 'Select a dealer for a Dealer account.',
            'dealer_brand.exists' => 'Select a dealer available in the dealer directory.',
            'dealer_id.required_if' => 'Select a branch for a Dealer account.',
            'dealer_id.exists' => 'Select a branch that belongs to the selected dealer.',
            'username.unique' => 'This username is already assigned to an account.',
        ]);

        unset($data['dealer_brand']);

        return [
            ...$data,
            'dealer_id' => $data['role'] === 'dealer' ? ($data['dealer_id'] ?? null) : null,
            'area' => $data['role'] === 'pm_manager' ? ($data['area'] ?? null) : null,
            'designation' => User::ROLES[$data['role']],
        ];
    }
}
