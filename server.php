<?php

$publicPath = __DIR__.'/public';
$requestUri = $_SERVER['REQUEST_URI'] ?? '/';
$rawPath = parse_url($requestUri, PHP_URL_PATH) ?: '/';
$uri = rawurldecode($rawPath);
$matchedModule = null;
$staticMimeTypes = [
    'css' => 'text/css',
    'js' => 'application/javascript',
    'mjs' => 'application/javascript',
    'map' => 'application/json',
    'json' => 'application/json',
    'webmanifest' => 'application/manifest+json',
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'gif' => 'image/gif',
    'svg' => 'image/svg+xml',
    'ico' => 'image/x-icon',
    'webp' => 'image/webp',
    'avif' => 'image/avif',
    'bmp' => 'image/bmp',
    'heic' => 'image/heic',
    'woff' => 'font/woff',
    'woff2' => 'font/woff2',
    'ttf' => 'font/ttf',
    'otf' => 'font/otf',
    'pdf' => 'application/pdf',
    'doc' => 'application/msword',
    'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'xls' => 'application/vnd.ms-excel',
    'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'txt' => 'text/plain; charset=UTF-8',
    'xml' => 'application/xml',
    'wasm' => 'application/wasm',
];
$serveStaticFile = static function (string $path) use ($staticMimeTypes): bool {
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    if (! isset($staticMimeTypes[$extension])) {
        return false;
    }

    header('Content-Type: '.$staticMimeTypes[$extension]);
    header('Content-Length: '.filesize($path));
    readfile($path);

    return true;
};
$insideDirectory = static fn ($file, $directory) => $file !== false
    && $directory !== false
    && str_starts_with($file, $directory.DIRECTORY_SEPARATOR)
    && is_file($file);

foreach (require __DIR__.'/bootstrap/module-paths.php' as $alias => $module) {
    $prefix = '/modules/'.$module['folder'].'/public';
    $shortPath = '/'.$alias;
    $isAlias = $rawPath === $shortPath || str_starts_with($rawPath, $shortPath.'/');

    // API and storage calls on the short alias are served in place: a redirect
    // would turn POST requests (login, uploads) into GET for mobile clients.
    $aliasSuffix = $isAlias ? substr($rawPath, strlen($shortPath)) : '';
    if ($isAlias && ($aliasSuffix === '/api'
        || str_starts_with($aliasSuffix, '/api/')
        || str_starts_with($aliasSuffix, '/storage/'))) {
        $matchedModule = $module;
        $matchedModule['prefix'] = $shortPath;
        break;
    }

    if ($isAlias || $rawPath === $prefix) {
        $suffix = $isAlias ? substr($rawPath, strlen($shortPath)) : '';
        $target = $prefix.($suffix === '' ? '/' : $suffix);
        $query = parse_url($requestUri, PHP_URL_QUERY);
        header('Location: '.$target.($query !== null ? '?'.$query : ''), true, 302);
        exit;
    }

    if (str_starts_with($rawPath, $prefix.'/')) {
        $matchedModule = $module;
        $matchedModule['prefix'] = $prefix;
        break;
    }
}

if ($matchedModule === null) {
    $rootPublic = realpath($publicPath);
    $rootStaticFile = $uri === '/' ? false : realpath($publicPath.$uri);
    if ($insideDirectory($rootStaticFile, $rootPublic) && $serveStaticFile($rootStaticFile)) {
        exit;
    }

    require $publicPath.'/index.php';
    exit;
}

$modulePath = $matchedModule['path'] ?? __DIR__.'/modules/'.$matchedModule['folder'];
$modulePublic = $modulePath.'/public';
$subPath = substr($uri, strlen($matchedModule['prefix']));
$staticFile = $subPath === '/' ? false : realpath($modulePublic.$subPath);
$canServe = $insideDirectory($staticFile, realpath($modulePublic));

// Laravel's public disk lives outside public; expose only its /storage URL.
if (str_starts_with($subPath, '/storage/')) {
    $storagePublic = realpath($modulePath.'/storage/app/public');
    if (! $canServe) {
        $canServe = $insideDirectory($staticFile, $storagePublic);
    }
    if (! $canServe && $storagePublic !== false) {
        $staticFile = realpath($storagePublic.'/'.substr($subPath, strlen('/storage/')));
        $canServe = $insideDirectory($staticFile, $storagePublic);
    }
}

if ($canServe) {
    if ($serveStaticFile($staticFile)) {
        exit;
    }
}

// Each request boots the selected app with its own routes, dependencies and storage.
$_SERVER['SCRIPT_NAME'] = $matchedModule['prefix'].'/index.php';
$_SERVER['SCRIPT_FILENAME'] = $modulePublic.'/index.php';
chdir($modulePublic);
require $modulePublic.'/index.php';
