<?php
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ViewErrorBag;
require __DIR__.'/../../modules/GW-GDC/vendor/autoload.php';
$app = require __DIR__.'/../../modules/GW-GDC/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['url']->forceRootUrl('http://127.0.0.1:8004/modules/GW-GDC/public');
$user = (new App\Models\User)->forceFill(['id' => 999, 'name' => 'Preview User', 'system_role' => 'department_head_system_admin', 'department' => 'IT', 'account_status' => 'active']);
$user->setRelation('departmentDetails', null);
auth()->setUser($user);
view()->share('errors', new ViewErrorBag);
$tickets = collect(range(1, 5))->map(function ($number) {
    return (new App\Models\DealerConcern)->forceFill([
        'id' => $number,
        'ticket_number' => 'GDC-2026-00'.$number,
        'subject' => 'Computer and network support request',
        'status' => 'in_progress', 'priority' => 'regular',
        'updated_at' => now(),
    ])->setRelation('assignments', collect())
        ->setRelation('branch', (new App\Models\Branch)->forceFill(['name' => 'Sample Branch']))
        ->setRelation('category', (new App\Models\ConcernCategory)->forceFill(['name' => 'IT Support']));
});
$html = view('dashboard', [
    'pageTitle' => 'Department Head / System Administrator',
    'pageDescription' => 'Full access to all areas, tickets, users, roles, and system settings.',
    'metrics' => ['open' => 12, 'in_progress' => 8, 'resolved_today' => 4, 'closed' => 25, 'accomplished' => 6, 'overdue' => 2],
    'recentTickets' => $tickets, 'errors' => new ViewErrorBag,
])->render();
file_put_contents(__DIR__.'/gdc.html', $html);
echo "GDC dashboard rendered with fixture records.\n";
