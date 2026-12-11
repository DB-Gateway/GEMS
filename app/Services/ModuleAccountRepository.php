<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class ModuleAccountRepository
{
    private array $columns = [];

    public function sources(): array
    {
        return config('portal.sources', []);
    }

    public function authenticate(string $identifier, string $password, ?string $onlySource = null): array
    {
        $accounts = [];
        $unavailable = [];
        $matchedAccounts = 0;
        foreach ($this->sources() as $slug => $settings) {
            if ($onlySource !== null && $onlySource !== $slug) {
                continue;
            }
            try {
                $connection = $this->connection($slug);
                $columns = $this->columns($slug);
                $fields = array_values(array_intersect($settings['identifiers'], $columns));
                if ($fields === [] || ! in_array('password', $columns, true)) {
                    throw new \RuntimeException('Required account columns are missing.');
                }
                $query = $connection->table('users');
                $this->activeOnly($query, $columns, $slug);
                $query->where(function ($query) use ($identifier, $fields, $settings) {
                    $clean = Str::lower(trim($identifier));
                    foreach ($fields as $field) {
                        $query->orWhereRaw('LOWER('.$query->getGrammar()->wrap($field).') = ?', [$clean]);
                    }
                    if (($settings['login_mode'] ?? '') === 'nvpdi') {
                        $dot = preg_replace('/\s+/', '.', $clean);
                        if (in_array('username', $fields, true)) {
                            $query->orWhereRaw('LOWER(username) = ?', [$dot]);
                            $aliases = [
                                'admin' => 'nvpds.administrator', 'grm' => 'nvpdi.grm',
                                'gm' => 'nvpdi.general.manager', 'bom' => 'nvpdi.bom',
                                'pickup' => 'nvpdi.pickup.personnel', 'security.oic' => 'lp.security.oic',
                                'guard.lp2' => 'guard1', 'guard.lp3' => 'guard2',
                            ];
                            if (isset($aliases[$dot])) {
                                $query->orWhereRaw('LOWER(username) = ?', [$aliases[$dot]]);
                            }
                        }
                        if (in_array('email', $fields, true) && ! str_contains($clean, '@')) {
                            $query->orWhereRaw("LOWER(SUBSTR(email, 1, INSTR(email, '@') - 1)) = ?", [$clean]);
                        }
                    }
                });
                $matches = $query->get();
                $matchedAccounts += $matches->count();
                foreach ($matches as $user) {
                    // Verification only: never rehash, sync, or update a module credential.
                    if (password_verify($password, (string) $user->password)) {
                        $accounts[] = $this->account($slug, (array) $user);
                    }
                }
            } catch (Throwable $exception) {
                $unavailable[] = $slug;
                Log::warning('Portal account source unavailable.', ['source' => $slug, 'error_type' => get_class($exception)]);
            }
        }

        $requiresSelection = $matchedAccounts > 1;

        return compact('accounts', 'unavailable', 'requiresSelection');
    }

    public function find(string $source, string|int $id): ?array
    {
        if (! isset($this->sources()[$source])) {
            return null;
        }
        $query = $this->connection($source)->table('users')->where('id', $id);
        $this->activeOnly($query, $this->columns($source), $source);
        $user = $query->first();

        return $user ? $this->account($source, (array) $user) : null;
    }

    public function findByCanonicalRole(string $source, string $role): array
    {
        if (! isset($this->sources()[$source])) {
            return [];
        }

        $query = $this->connection($source)->table('users')->orderBy('id');
        $this->activeOnly($query, $this->columns($source), $source);
        $canonicalRole = app(PortalAccess::class)->canonicalRole($role);

        return $query->get()
            ->map(fn ($user) => $this->account($source, (array) $user))
            ->filter(fn (array $account) => $account['user_type'] === $canonicalRole)
            ->values()
            ->all();
    }

    public function verifyPassword(array $account, string $password): bool
    {
        $query = $this->connection($account['source'])->table('users')->where('id', $account['id']);
        $this->activeOnly($query, $this->columns($account['source']), $account['source']);
        $hash = $query->value('password');

        return is_string($hash) && password_verify($password, $hash)
            && hash_equals($account['credential_fingerprint'], hash_hmac('sha256', $hash, (string) config('app.key')));
    }

    public function activeAccounts(string $source): array
    {
        $query = $this->connection($source)->table('users')->orderBy('name')->orderBy('id');
        $this->activeOnly($query, $this->columns($source), $source);

        return $query->get()->map(function ($user) use ($source) {
            $account = $this->account($source, (array) $user);
            unset($account['credential_fingerprint'], $account['password_digest']);

            return $account;
        })->all();
    }

    public function connection(string $source): ConnectionInterface
    {
        $settings = $this->sources()[$source];
        $name = $settings['connection'];
        if (! config()->has('database.connections.'.$name)) {
            if (! isset($settings['database'])) {
                throw new \RuntimeException('The account database connection is not configured.');
            }
            config()->set('database.connections.'.$name, $settings['database']);
        }

        return DB::connection($name);
    }

    private function columns(string $source): array
    {
        return $this->columns[$source] ??= $this->connection($source)->getSchemaBuilder()->getColumnListing('users');
    }

    private function activeOnly($query, array $columns, string $source): void
    {
        if (in_array('is_active', $columns, true)) {
            $query->where('is_active', true);
        }
        if (in_array('account_status', $columns, true)) {
            $query->where('account_status', 'active');
        }
        if ($source === 'glps' && in_array('status', $columns, true)) {
            $query->where('status', 'active');
        }
        if (in_array('deleted_at', $columns, true)) {
            $query->whereNull('deleted_at');
        }
    }

    private function account(string $source, array $user): array
    {
        $settings = $this->sources()[$source];
        $role = '';
        foreach ($settings['role_columns'] as $field) {
            if (! empty($user[$field])) {
                $role = (string) $user[$field];
                break;
            }
        }
        if ($role === '' && $source === 'it-asset') {
            $role = ! empty($user['is_admin']) ? 'ADMIN'
                : (in_array($user['assigned_region'] ?? null, ['NCR', 'Visayas', 'Mindanao'], true) ? 'TECHNICIAN USERS' : 'USER');
        }
        $identifier = (string) ($user['username'] ?? $user['email'] ?? $user['name'] ?? '');
        $name = trim((string) ($user['name'] ?? '')) ?: $identifier;
        $initials = collect(preg_split('/\s+/', $name) ?: [])->filter()->take(2)
            ->map(fn ($part) => mb_strtoupper(mb_substr($part, 0, 1)))->implode('');

        return [
            'source' => $source, 'source_name' => $settings['name'], 'id' => (string) $user['id'],
            'name' => $name, 'user_type' => app(PortalAccess::class)->canonicalRole($role ?: 'USER'),
            'scope_label' => $this->scopeLabel($source, $user),
            'stored_user_type' => $role ?: 'USER', 'identifier' => $identifier,
            'initials' => $initials ?: 'U',
            'must_change_password' => $source === config('portal.central_source') && ! empty($user['must_change_password']),
            'credential_fingerprint' => hash_hmac('sha256', (string) $user['password'], (string) config('app.key')),
            'password_digest' => hash('sha256', (string) $user['password']),
        ];
    }

    private function scopeLabel(string $source, array $user): ?string
    {
        if ($source === config('portal.central_source')) {
            return $user['scope_label'] ?? null;
        }
        if ($source === 'glps') {
            return implode(' · ', array_filter([$user['region'] ?? null, $user['brand'] ?? null, $user['branch'] ?? null])) ?: null;
        }
        $connection = $this->connection($source);
        $schema = $connection->getSchemaBuilder();
        if ($source === 'pms' && ! empty($user['dealer_id']) && $schema->hasTable('dealers')) {
            $dealer = $connection->table('dealers')->where('id', $user['dealer_id'])->first(['name', 'area']);

            return $dealer ? implode(' · ', array_filter([$dealer->area, $dealer->name])) : null;
        }
        if ($source === 'dealer-concern' && ! empty($user['branch_id']) && $schema->hasTable('branches')) {
            $branch = $connection->table('branches')->where('id', $user['branch_id'])->value('name');
            $area = ! empty($user['area_id']) && $schema->hasTable('areas')
                ? $connection->table('areas')->where('id', $user['area_id'])->value('name') : null;

            return implode(' · ', array_filter([$area, $branch])) ?: null;
        }

        return $user['assigned_region'] ?? $user['department'] ?? null;
    }
}
