<?php

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\ViewErrorBag;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app['url']->forceRootUrl('http://127.0.0.1:8004');
$account = ['name' => 'Preview User', 'initials' => 'PU', 'source' => 'getms', 'source_name' => 'Gateway Property', 'user_type' => 'ADMIN'];
$modules = config('portal.cards');
foreach ($modules as $slug => &$module) {
    $module['url'] = route('modules.'.$slug);
}
unset($module);
$shared = ['account' => $account, 'errors' => new ViewErrorBag];
$users = collect(range(1, 10))->map(fn ($id) => (object) [
    'id' => $id, 'name' => 'Sample Person '.$id, 'username' => 'sample.person'.$id,
    'email' => 'person'.$id.'@example.test', 'scope_label' => null,
    'user_type' => $id === 1 ? 'ADMIN' : 'GM', 'is_active' => true, 'must_change_password' => false,
]);
$pages = [
    'hub' => view('welcome', $shared + compact('modules'))->render(),
    'users' => view('admin.users', $shared + [
        'roles' => config('portal.user_roles'), 'users' => $users,
        'databaseName' => 'Preview directory', 'summary' => ['total' => 28, 'active' => 25, 'inactive' => 3, 'password_changes' => 2],
        'filter' => 'all', 'search' => '', 'perPage' => 10, 'total' => 28, 'page' => 1, 'lastPage' => 3,
    ])->render(),
    'login' => view('auth.login', $shared)->render(),
];
$oldCss = glob(__DIR__.'/before-assets/app-*.css')[0];
$oldHref = 'file:///'.str_replace('\\', '/', $oldCss);
foreach ($pages as $name => $html) {
    file_put_contents(__DIR__.'/'.$name.'.html', $html);
    $before = preg_replace('/href="[^"]*\/build\/assets\/app-[^"]+\.css"/', 'href="'.$oldHref.'"', $html);
    file_put_contents(__DIR__.'/'.$name.'-before.html', $before);
}
echo "Rendered portal, directory, and login fixtures with actual Blade views.\n";
