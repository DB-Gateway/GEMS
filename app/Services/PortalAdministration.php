<?php

namespace App\Services;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PortalAdministration
{
    public function connection(): ConnectionInterface
    {
        return DB::connection(config('portal.sources.'.config('portal.central_source').'.connection'));
    }

    public function users(): Builder
    {
        return $this->connection()->table('users');
    }

    public function audit(Request $request, string $action, string|int|null $subject = null, array $details = []): void
    {
        $this->connection()->table('portal_admin_audits')->insert([
            'administrator_id' => $request->attributes->get('portal.account')['id'],
            'action' => $action,
            'subject_id' => $subject,
            'details' => json_encode($details, JSON_THROW_ON_ERROR),
            'created_at' => now(),
        ]);
    }
}
