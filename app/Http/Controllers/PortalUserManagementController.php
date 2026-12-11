<?php

namespace App\Http\Controllers;

use App\Services\ModuleAccountRepository;
use App\Services\PortalAccess;
use App\Services\PortalAdministration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

class PortalUserManagementController extends Controller
{
    private const USER_COLUMNS = ['id', 'name', 'username', 'email', 'user_type', 'scope_label', 'is_active', 'must_change_password', 'updated_at'];

    private const USERS_PER_PAGE = 10;

    public function __construct(
        private PortalAdministration $administration,
        private ModuleAccountRepository $accounts,
        private PortalAccess $access
    ) {}

    public function index(Request $request)
    {
        return view('admin.users', array_replace($this->viewData($request), ['summary' => $this->userSummary()]));
    }

    public function confirmPassword()
    {
        // The password middleware checks this request; actions authenticate again when submitted.
        return response()->json(['confirmed' => true]);
    }

    public function read(Request $request)
    {
        $data = $request->validate([
            'tab' => ['nullable', Rule::in(['users'])],
            'search' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'filter' => ['nullable', Rule::in(['all', 'active', 'inactive', 'password_changes'])],
        ]);
        $page = (int) ($data['page'] ?? 1);
        $search = trim($data['search'] ?? '');
        $filter = $data['filter'] ?? 'all';
        $query = $this->administration->users()->select(self::USER_COLUMNS)->orderBy('name')->orderBy('id');
        if (in_array($filter, ['active', 'inactive'], true)) {
            $query->where('is_active', $filter === 'active');
        } elseif ($filter === 'password_changes') {
            $query->where('must_change_password', true);
        }
        if ($search !== '') {
            $query->where(function ($query) use ($search) {
                foreach (['name', 'username', 'email', 'scope_label'] as $column) {
                    $query->orWhere($column, 'like', '%'.$search.'%');
                }
            });
        }
        $total = (clone $query)->count();
        $lastPage = max(1, (int) ceil($total / self::USERS_PER_PAGE));
        $page = min($page, $lastPage);
        $users = $query->offset(($page - 1) * self::USERS_PER_PAGE)->limit(self::USERS_PER_PAGE)->get();
        $summary = $this->userSummary();
        $this->administration->audit($request, 'users.read', null, ['page' => $page, 'filter' => $filter]);

        return view('admin.users', array_replace($this->viewData($request), compact('users', 'total', 'page', 'lastPage', 'search', 'filter', 'summary')));
    }

    public function store(Request $request)
    {
        $data = $this->validateUser($request);
        $data['must_change_password'] = true;
        $this->administration->connection()->transaction(function () use ($request, $data) {
            $id = $this->administration->users()->insertGetId($data + ['created_at' => now(), 'updated_at' => now()]);
            $this->administration->audit($request, 'user.create', $id);
        });

        return redirect()->route('admin.users.index')->with('status', 'Portal user created. They must change their temporary password on first sign in.');
    }

    public function show(Request $request, string $user)
    {
        $record = $this->user($user);
        $mappings = $this->administration->connection()->table('portal_module_accounts')->where('user_id', $user)->get()->keyBy('source');
        $availableCards = config('portal.central_web_cards');
        $candidates = [];
        foreach ($availableCards as $card) {
            $candidates[$card] = $this->candidates($card);
        }
        $this->administration->audit($request, 'user.read', $user);

        return view('admin.user', $this->viewData($request) + [
            'managedUser' => $record, 'version' => $this->version($record), 'mappings' => $mappings,
            'candidates' => $candidates, 'availableCards' => $availableCards,
        ]);
    }

    public function update(Request $request, string $user)
    {
        $data = $this->validateUser($request, $user);
        $this->administration->connection()->transaction(function () use ($request, $user, $data) {
            $record = $this->user($user, true);
            $this->checkVersion($request, $record);
            if ($user === $request->attributes->get('portal.account')['id'] && (! $data['is_active'] || $data['user_type'] !== 'ADMIN')) {
                throw ValidationException::withMessages(['user_type' => 'You cannot disable or remove your own administrator role.']);
            }
            if (isset($data['password'])) {
                $data['must_change_password'] = $user !== $request->attributes->get('portal.account')['id'];
                $data['password_changed_at'] = now();
                $data['remember_token'] = null;
            }
            $this->administration->users()->where('id', $user)->update($data + ['updated_at' => now()]);
            $this->administration->audit($request, 'user.update', $user);
        });

        return redirect()->route('admin.users.index')->with('status', 'Portal user updated.');
    }

    public function password(Request $request, string $user)
    {
        $data = $request->validate(['password' => ['required', 'string', 'min:12', 'max:72', 'confirmed']]);
        if (strlen($data['password']) > 72) {
            throw ValidationException::withMessages(['password' => 'The user password must not exceed 72 bytes.']);
        }
        $this->administration->connection()->transaction(function () use ($request, $user, $data) {
            $this->checkVersion($request, $this->user($user, true));
            $this->administration->users()->where('id', $user)->update([
                'password' => Hash::make($data['password']),
                'must_change_password' => $user !== $request->attributes->get('portal.account')['id'],
                'password_changed_at' => now(), 'updated_at' => now(), 'remember_token' => null,
            ]);
            $this->administration->audit($request, 'user.password.reset', $user);
        });

        $self = $user === $request->attributes->get('portal.account')['id'];
        if ($self) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route($self ? 'login' : 'admin.users.index')->with('status', $self
            ? 'Your administrator password changed. Sign in again with your new password.'
            : 'Password updated. The user must choose a new password on their next sign in.');
    }

    public function destroy(Request $request, string $user)
    {
        abort_if($user === $request->attributes->get('portal.account')['id'], 422, 'You cannot delete your own administrator account.');
        $this->administration->connection()->transaction(function () use ($request, $user) {
            $this->checkVersion($request, $this->user($user, true));
            $this->administration->connection()->table('portal_module_accounts')->where('user_id', $user)->delete();
            $this->administration->users()->where('id', $user)->delete();
            $this->administration->audit($request, 'user.delete', $user);
        });

        return redirect()->route('admin.users.index')->with('status', 'Portal user deleted.');
    }

    public function mapping(Request $request, string $user)
    {
        $data = $request->validate([
            'source' => ['required', Rule::in(config('portal.central_web_cards'))],
            'native_user_id' => ['required', 'integer', 'min:1'],
        ]);
        $native = $this->nativeAccount($data['source'], $data['native_user_id']);
        $this->administration->connection()->transaction(function () use ($request, $user, $data, $native) {
            $record = $this->user($user, true);
            $this->checkVersion($request, $record);
            $this->administration->connection()->table('portal_module_accounts')->updateOrInsert(
                ['user_id' => $user, 'source' => $data['source']],
                ['native_user_id' => $native['id'], 'expected_native_user_type' => $native['user_type'], 'match_type' => 'administrator', 'updated_at' => now()]
            );
            $this->administration->audit($request, 'connection.update', $user, ['source' => $data['source'], 'native_user_id' => $native['id']]);
        });

        return redirect()->route('admin.users.index')->with('status', 'Module account assigned.');
    }

    public function removeMapping(Request $request, string $user, string $source)
    {
        abort_unless(in_array($source, config('portal.central_web_cards'), true), 404);
        $this->administration->connection()->transaction(function () use ($request, $user, $source) {
            $this->checkVersion($request, $this->user($user, true));
            $this->administration->connection()->table('portal_module_accounts')->where('user_id', $user)->where('source', $source)->delete();
            $this->administration->audit($request, 'connection.delete', $user, ['source' => $source]);
        });

        return redirect()->route('admin.users.index')->with('status', 'Module connection removed.');
    }

    public function version(object $record): string
    {
        $values = (array) $record;

        return hash_hmac('sha256', json_encode($values, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }

    private function checkVersion(Request $request, object $record): void
    {
        if (! is_string($request->input('version')) || ! hash_equals($this->version($record), $request->input('version'))) {
            throw ValidationException::withMessages(['version' => 'This record changed or needs to be read first. Read it again before confirming this action.']);
        }
    }

    private function viewData(Request $request): array
    {
        $connection = $this->administration->connection();
        $databaseName = (string) $connection->getDatabaseName();
        if ($connection->getDriverName() === 'sqlite') {
            $databaseName = basename(str_replace('\\', '/', $databaseName));
        }

        return [
            'account' => $request->attributes->get('portal.account'),
            'roles' => config('portal.user_roles'), 'users' => null,
            'databaseName' => $databaseName, 'summary' => null,
            'filter' => 'all', 'perPage' => self::USERS_PER_PAGE,
        ];
    }

    private function userSummary(): array
    {
        $counts = $this->administration->users()->selectRaw(
            'COUNT(*) AS total, SUM(CASE WHEN is_active = 1 THEN 1 ELSE 0 END) AS active, '
            .'SUM(CASE WHEN is_active = 0 THEN 1 ELSE 0 END) AS inactive, '
            .'SUM(CASE WHEN must_change_password = 1 THEN 1 ELSE 0 END) AS password_changes'
        )->first();

        return array_map('intval', (array) $counts);
    }

    private function user(string $id, bool $lock = false): object
    {
        $query = $this->administration->users()->select([...self::USER_COLUMNS, 'password'])->where('id', $id);
        $record = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($record, 404);
        $record->credential_version = hash_hmac('sha256', (string) $record->password, (string) config('app.key'));
        unset($record->password);

        return $record;
    }

    private function validateUser(Request $request, ?string $id = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'username' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => ['required', 'email', 'max:255'],
            'user_type' => ['required', Rule::in(config('portal.user_roles'))],
            'is_active' => ['required', 'boolean'],
            'password' => [$id ? 'nullable' : 'required', 'string', 'min:12', 'max:72', 'confirmed'],
        ]);
        foreach (['username', 'email'] as $field) {
            $data[$field] = trim($data[$field]);
            $query = $this->administration->users()->whereRaw('LOWER('.$field.') = ?', [mb_strtolower($data[$field])]);
            if ($id !== null) {
                $query->where('id', '!=', $id);
            }
            if ($query->exists()) {
                throw ValidationException::withMessages([$field => 'This '.$field.' is already used by another portal user.']);
            }
        }
        $data['name'] = trim($data['name']);
        if ($data['name'] === '') {
            throw ValidationException::withMessages(['name' => 'Enter a name.']);
        }
        $data['is_active'] = (bool) $data['is_active'];
        if (! empty($data['password'])) {
            if (strlen($data['password']) > 72) {
                throw ValidationException::withMessages(['password' => 'The user password must not exceed 72 bytes.']);
            }
            $data['password'] = Hash::make($data['password']);
        } else {
            unset($data['password']);
        }

        return $data;
    }

    private function nativeAccount(string $card, string|int $id): array
    {
        try {
            $native = $this->accounts->find($this->access->sourceForCard($card) ?? '', $id);
        } catch (Throwable) {
            abort(503, 'This module’s account system is unavailable.');
        }
        if (! $native || ! $this->access->nativeSupportsCard($native, $card)) {
            throw ValidationException::withMessages(['native_user_id' => 'Choose an active account with permission to use this module.']);
        }

        return $native;
    }

    private function candidates(string $card): array
    {
        try {
            return array_values(array_filter(
                $this->accounts->activeAccounts($this->access->sourceForCard($card) ?? ''),
                fn ($native) => $this->access->nativeSupportsCard($native, $card)
            ));
        } catch (Throwable) {
            return [];
        }
    }
}
