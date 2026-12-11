<?php

namespace App\Http\Controllers;

use App\Models\LtoReferenceOption;
use App\Models\User;
use App\Services\UserPasswordReset;
use App\Support\VehicleBranches;
use App\Support\VehicleBrands;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UserController extends Controller
{
    public function index(Request $request)
    {
        Gate::authorize('manage-user-accounts');

        $query = User::query();

        if ($request->filled('role')) {
            $query->where('role', $request->role);
        }

        if ($request->filled('region')) {
            $query->where('region', $request->region);
        }

        if ($request->filled('brand')) {
            $query->where('brand', $request->brand);
        }

        if ($request->filled('search')) {
            $search = '%'.$request->search.'%';
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', $search)
                    ->orWhere('email', 'like', $search)
                    ->orWhere('username', 'like', $search)
                    ->orWhere('staff_code', 'like', $search)
                    ->orWhere('branch', 'like', $search)
                    ->orWhere('region', 'like', $search);
            });
        }

        $users = $query->orderBy('role')->orderBy('name')->paginate(15)->withQueryString();

        $roles = User::getRoles();
        $brands = array_values(array_unique([
            ...LtoReferenceOption::optionsFor('brand'),
            ...VehicleBranches::dealerBrands(),
        ]));
        sort($brands, SORT_STRING);
        $branches = LtoReferenceOption::optionsFor('branch');
        $regions = User::getRegions();
        $cncRegions = [User::CNC_LUZON => 'Luzon', User::CNC_VISMIN => 'VisMin'];
        $dealerBranches = VehicleBranches::dealerEntries();
        $nextStaffCodes = array_fill_keys($regions, 'S1');
        foreach (DB::table('staff_code_sequences')->get() as $sequence) {
            $nextStaffCodes[$sequence->region] = 'S'.($sequence->last_number + 1);
        }

        return view('users.index', compact('users', 'roles', 'brands', 'branches', 'regions', 'cncRegions', 'dealerBranches', 'nextStaffCodes'));
    }

    public function store(Request $request)
    {
        Gate::authorize('manage-user-accounts');

        $allowedRoles = User::getRoles();
        $role = (string) $request->input('role');
        $regionRules = ['nullable', 'string', Rule::in(User::getRegions())];
        if (in_array($role, [User::ROLE_LTO_SUPERVISOR, User::ROLE_LTO_STAFF], true)) {
            $regionRules = [
                'required',
                Rule::in(User::getRegions()),
            ];
            if ($role === User::ROLE_LTO_SUPERVISOR) {
                $regionRules[] = Rule::unique('users', 'region')->where(fn ($query) => $query->where('role', $role));
            }
        } elseif (in_array($role, [User::ROLE_DEALERS, User::ROLE_GM], true)) {
            $regionRules = [
                'required',
                Rule::in(User::getDealerRegions()),
            ];
        } elseif ($role === User::ROLE_CNC) {
            $regionRules = ['required', 'string', Rule::in(array_keys(User::CNC_AREAS))];
        }
        $brandRules = ['nullable', 'string', 'max:80'];
        $roleRules = ['required', 'string', 'in:'.implode(',', $allowedRoles)];
        if ($role === User::ROLE_CENTRAL_ADMIN) {
            $roleRules[] = Rule::unique('users', 'role')->where(fn ($query) => $query->where('role', User::ROLE_CENTRAL_ADMIN));
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'nullable|string|max:255|unique:users',
            'email' => 'required|string|email|max:255|unique:users',
            'role' => $roleRules,
            'brand' => $brandRules,
            'branch' => $role === User::ROLE_GM
                ? ['required', 'string', Rule::unique('users', 'branch')->where(fn ($query) => $query->where('role', $role))]
                : 'nullable|string',
            'region' => $regionRules,
            'password' => ['required', 'string', Password::defaults()],
        ]);

        $validated = $this->normalizeAssignment($validated);
        $validated['password'] = Hash::make($validated['password']);
        $validated['must_change_password'] = true;
        $createdUser = \Illuminate\Support\Facades\DB::transaction(
            fn () => User::create($validated),
            \App\Services\RfpSeries::TRANSACTION_ATTEMPTS,
        );

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.created',
            description: "Created user account {$createdUser->name} ({$createdUser->role}).",
            subject: $createdUser,
            subjectLabel: $createdUser->name,
            beforeState: null,
            afterState: $createdUser->only(['id', 'name', 'username', 'email', 'role', 'region', 'branch', 'brand', 'staff_code', 'status']),
            undoHandler: 'undo_user_created',
            undoPayload: ['user_id' => $createdUser->id],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', 'User account created. The user must change their temporary password when they sign in.');
    }

    public function update(Request $request, User $targetUser, UserPasswordReset $passwordReset)
    {
        Gate::authorize('manage-user-accounts');

        $allowedRoles = User::getRoles();
        $role = (string) $request->input('role');
        $regionRules = ['nullable', 'string', Rule::in(User::getRegions())];
        if (in_array($role, [User::ROLE_LTO_SUPERVISOR, User::ROLE_LTO_STAFF], true)) {
            $regionRules = [
                'required',
                Rule::in(User::getRegions()),
            ];
            if ($role === User::ROLE_LTO_SUPERVISOR) {
                $regionRules[] = Rule::unique('users', 'region')->where(fn ($query) => $query->where('role', $role))->ignore($targetUser->id);
            }
        } elseif (in_array($role, [User::ROLE_DEALERS, User::ROLE_GM], true)) {
            $regionRules = [
                'required',
                Rule::in(User::getDealerRegions()),
            ];
        } elseif ($role === User::ROLE_CNC) {
            $regionRules = ['required', 'string', Rule::in(array_keys(User::CNC_AREAS))];
        }
        $brandRules = ['nullable', 'string', 'max:80'];
        $roleRules = ['required', 'string', 'in:'.implode(',', $allowedRoles)];
        if ($role === User::ROLE_CENTRAL_ADMIN) {
            $roleRules[] = Rule::unique('users', 'role')->where(fn ($query) => $query->where('role', User::ROLE_CENTRAL_ADMIN))->ignore($targetUser->id);
        }

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'username' => 'nullable|string|max:255|unique:users,username,'.$targetUser->id,
            'email' => 'required|string|email|max:255|unique:users,email,'.$targetUser->id,
            'role' => $roleRules,
            'brand' => $brandRules,
            'branch' => $role === User::ROLE_GM
                ? ['required', 'string', Rule::unique('users', 'branch')->where(fn ($query) => $query->where('role', $role))->ignore($targetUser->id)]
                : 'nullable|string',
            'region' => $regionRules,
            'password' => ['nullable', 'string', Password::defaults()],
        ]);

        $validated = $this->normalizeAssignment($validated);
        $password = $validated['password'] ?? null;
        unset($validated['password']);
        $beforeUser = $targetUser->only(['name', 'username', 'email', 'role', 'region', 'branch', 'brand', 'staff_code', 'status', 'must_change_password']);
        $previousPasswordHash = $targetUser->getRawOriginal('password');
        \Illuminate\Support\Facades\DB::transaction(function () use ($targetUser, $validated, $password, $passwordReset) {
            $targetUser->update($validated);
            if ($password !== null && $password !== '') {
                $passwordReset->reset($targetUser, $password);
            }
        }, \App\Services\RfpSeries::TRANSACTION_ATTEMPTS);

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.updated',
            description: "Updated user account {$targetUser->name} ({$targetUser->role}).",
            subject: $targetUser,
            subjectLabel: $targetUser->name,
            beforeState: $beforeUser,
            afterState: $targetUser->fresh()->only(['name', 'username', 'email', 'role', 'region', 'branch', 'brand', 'staff_code', 'status', 'must_change_password']),
            undoHandler: 'undo_user_updated',
            undoPayload: [
                'user_id' => $targetUser->id,
                'attributes' => $beforeUser,
                'restore_password_hash' => ($password !== null && $password !== '') ? $previousPasswordHash : null,
            ],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "User {$targetUser->name} updated successfully.");
    }

    private function normalizeAssignment(array $validated): array
    {
        if ($validated['role'] === User::ROLE_CNC) {
            return [...$validated, 'brand' => null, 'branch' => null];
        }

        if ($validated['role'] === User::ROLE_CENTRAL_ADMIN) {
            return [...$validated, 'brand' => null, 'branch' => null, 'region' => null];
        }

        if (! in_array($validated['role'], [User::ROLE_DEALERS, User::ROLE_GM], true)) {
            return $validated;
        }

        $branch = VehicleBranches::find($validated['branch'] ?? null);
        if (! $branch) {
            throw ValidationException::withMessages(['branch' => 'Choose a dealership from the branch list.']);
        }
        if ($validated['region'] !== $branch['region']) {
            throw ValidationException::withMessages(['region' => $branch['label'].' belongs to the '.$branch['region'].' area.']);
        }

        $validated['branch'] = VehicleBranches::same($validated['branch'] ?? '', $branch['branch']) ? $validated['branch'] : $branch['branch'];
        $validated['brand'] = $branch['brand'];

        return $validated;
    }

    public function resetPassword(Request $request, User $targetUser, UserPasswordReset $passwordReset)
    {
        Gate::authorize('manage-user-accounts');

        if ($request->boolean('reset_to_default')) {
            $password = $targetUser->defaultTemporaryPassword();
        } else {
            $validated = $request->validateWithBag('resetPassword', [
                'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            ]);
            $password = $validated['password'];
        }

        $prevPasswordHash = $targetUser->getRawOriginal('password');
        $prevMustChange = (bool) $targetUser->must_change_password;
        $passwordReset->reset($targetUser, $password);

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.password_reset',
            description: "Reset password for user {$targetUser->name}.",
            subject: $targetUser,
            subjectLabel: $targetUser->name,
            beforeState: ['must_change_password' => $prevMustChange],
            afterState: ['must_change_password' => true],
            undoHandler: 'undo_user_updated',
            undoPayload: [
                'user_id' => $targetUser->id,
                'attributes' => ['must_change_password' => $prevMustChange],
                'restore_password_hash' => $prevPasswordHash,
            ],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', "Password reset for {$targetUser->name}. They must change their temporary password when they sign in.");
    }

    public function destroy(Request $request, User $targetUser)
    {
        Gate::authorize('manage-user-accounts');
        $request->validate(['password' => ['required', 'string', 'current_password']]);

        $user = Auth::user();

        if ($targetUser->id === $user->id) {
            return back()->with('error', 'You cannot delete your own account.');
        }

        $deletedSnapshot = $targetUser->getAttributes();
        $deletedLabel = $targetUser->name;
        $targetUser->delete();

        \App\Services\UserActivityLogger::record(
            module: 'Users',
            action: 'user.deleted',
            description: "Deleted user account {$deletedLabel} ({$deletedSnapshot['role']}).",
            subject: null,
            subjectLabel: $deletedLabel,
            beforeState: $targetUser->only(['id', 'name', 'username', 'email', 'role', 'region', 'branch', 'brand', 'staff_code', 'status']),
            afterState: null,
            undoHandler: 'undo_user_deleted',
            undoPayload: ['row' => $deletedSnapshot],
            actor: $request->user(),
            request: $request,
        );

        return back()->with('success', 'User removed.');
    }
}
