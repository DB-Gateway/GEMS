<?php

$modules = require __DIR__.'/../bootstrap/module-paths.php';
$sources = [
    'getms' => [
        'name' => 'Gateway Property',
        'connection' => env('DB_CONNECTION', 'mysql'),
        'identifiers' => ['username', 'email'],
        'role_columns' => ['user_type'],
        'login_mode' => 'central',
    ],
];
$identity = [
    'pms' => ['username', ['username'], ['user_type', 'role']],
    'gac' => ['email', ['email'], ['user_type']],
    'nvpdi' => ['nvpdi', ['username', 'email', 'name'], ['user_type', 'system_role']],
    'it-asset' => ['email', ['email'], ['user_type', 'role']],
    'dealer-concern' => ['email', ['email'], ['user_type', 'system_role']],
    'glps' => ['username', ['username', 'email'], ['role']],
];
foreach ($identity as $slug => [$mode, $identifiers, $roles]) {
    $module = $modules[$slug];
    $database = require __DIR__.'/../modules/'.$module['folder'].'/config/database.php';
    $sources[$slug] = [
        'name' => trim($module['title']),
        'connection' => 'portal_'.str_replace('-', '_', $slug),
        'database' => $database['connections'][$database['default']],
        'login_mode' => $mode,
        'identifiers' => $identifiers,
        'role_columns' => $roles,
    ];
}

$cards = [];
foreach ($modules as $slug => $module) {
    $cards[$slug] = array_merge($module, [
        'url' => env($module['env_prefix'].'_APP_URL'),
        'module' => $slug,
    ]);
}
foreach (['gac-mobile' => ['GAC Mobile', 'Mobile audit & compliance', 'users', 'GAC_MOBILE_APP_URL', 'gac', 'intent://app/getms-sso/%s#Intent;scheme=gac;package=com.gateway.gac_flutter;end'], 'pdi-mobile' => ['PDI Mobile', 'Mobile vehicle inspections', 'car', 'NVPDI_MOBILE_APP_URL', 'nvpdi', 'intent://app/getms-sso/%s#Intent;scheme=nvpdi;package=ph.com.gatewaymotors.gateway_nvpdi_mobile;end']] as $slug => [$title, $description, $icon, $urlKey, $mobileSource, $deepLink]) {
    $cards[$slug] = compact('title', 'description', 'icon') + [
        'tone' => 'rose', 'url' => env($urlKey), 'module' => null,
        'mobile_source' => $mobileSource, 'deep_link' => $deepLink,
        'download' => storage_path('app/mobile/'.$slug.'.apk'),
    ];
}

return [
    'sources' => $sources,
    'cards' => $cards,
    'central_source' => 'getms',
    'user_roles' => [
        'ADMIN', 'ITMANAGER', 'ITDIVISIONHEAD', 'GM', 'GRM', 'BOM',
        'PM MANAGER', 'DIAL-A', 'CE SERVICE', 'JOB CONTROLLER', 'SALES MANAGER',
        'WORKSHOP SUP', 'ASM', 'PARTS SUPERVISOR', '5S USERS', 'DEPT SUPPORT',
        'DEALER', 'LTO SUPERVISOR', 'LTO STAFF', 'LTO ADMIN',
        'TECHNICIAN USERS', 'PICKUP PERSONNEL', 'SECURITY OIC', 'SECURITY GUARD', 'USER',
    ],
    'central_web_cards' => ['pms', 'nvpdi', 'gac', 'it-asset', 'dealer-concern', 'glps'],
    'central_fallback_roles' => [
        'pms' => 'ADMIN',
        'nvpdi' => 'ADMIN',
        'gac' => 'ADMIN',
        'it-asset' => 'ADMIN',
        'dealer-concern' => 'ADMIN',
        'glps' => 'ADMIN',
    ],
    'central_roles_with_fallbacks' => ['ADMIN', 'ITMANAGER', 'ITDIVISIONHEAD', 'GM', 'GRM', 'BOM'],
    'selection_lifetime' => 300,
];
