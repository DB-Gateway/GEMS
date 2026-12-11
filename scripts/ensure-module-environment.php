<?php

// Composer setup for nested apps must only write the shared project environment.
$prefix = $argv[1] ?? '';
if (! in_array($prefix, ['NVPDI', 'GAC', 'IT_ASSET', 'GDC', 'GLPS'], true)) {
    fwrite(STDERR, "Specify NVPDI, GAC, IT_ASSET, GDC, or GLPS.\n");
    exit(1);
}

$root = dirname(__DIR__);
$path = $root.'/.env';
$createdEnvironment = ! is_file($path);
if ($createdEnvironment && ! copy($root.'/.env.example', $path)) {
    fwrite(STDERR, "Unable to create the root .env.\n");
    exit(1);
}

$file = fopen($path, 'c+');
if ($file === false || ! flock($file, LOCK_EX)) {
    fwrite(STDERR, "Unable to lock the root .env.\n");
    exit(1);
}

try {
    $contents = stream_get_contents($file);
    $updated = $contents;
    if (in_array($prefix, ['GDC', 'GLPS'], true)) {
        // Preserve the moved application's existing key and connection settings.
        require_once $root.'/vendor/autoload.php';
        $folder = $prefix === 'GLPS' ? 'GLPS' : 'GW-GDC';
        $existing = Dotenv\Dotenv::createArrayBacked($root.'/modules/'.$folder)->safeLoad();
        $shared = Dotenv\Dotenv::parse($updated);
        $existing['APP_NAME'] = $prefix === 'GLPS' ? 'Gateway LTO System' : 'Gateway Dealer Concern';
        $existing['APP_URL'] = rtrim($shared['APP_URL'] ?? 'http://127.0.0.1:8004', '/').'/modules/'.$folder.'/public';
        $existing['SESSION_COOKIE'] = $prefix === 'GLPS' ? 'gateway_glps_session' : 'gateway_dealer_concern_session';
        $existing['SESSION_PATH'] = parse_url($existing['APP_URL'], PHP_URL_PATH) ?: '/';
        if ($prefix === 'GLPS' && ($existing['DB_CONNECTION'] ?? '') === 'sqlite') {
            $database = $existing['DB_DATABASE'] ?? 'database/database.sqlite';
            if ($database !== ':memory:' && ! preg_match('~^(?:[a-zA-Z]:[\\\\/]|/|\\\\\\\\)~', $database)) {
                $existing['DB_DATABASE'] = $root.'/modules/'.$folder.'/'.$database;
            }
        }
        foreach ($existing as $name => $value) {
            $key = $prefix.'_'.$name;
            $quoted = '"'.str_replace(['\\', '"', '$', "\r", "\n"], ['\\\\', '\\"', '\\$', '\\r', '\\n'], $value).'"';
            if (preg_match('/^'.preg_quote($key, '/').'=/m', $updated)) {
                if (($createdEnvironment && $prefix === 'GLPS')
                    || ($name === 'APP_KEY' && empty($shared[$key]) && $value !== '')) {
                    $updated = preg_replace_callback('/^'.preg_quote($key, '/').'=.*$/m', fn () => $key.'='.$quoted, $updated);
                }
                continue;
            }
            $updated = rtrim($updated).PHP_EOL.$key.'='.$quoted.PHP_EOL;
        }
    }
    foreach (['APP_KEY', $prefix.'_APP_KEY'] as $key) {
        $pattern = '/^'.preg_quote($key, '/').'=(.*)$/m';
        if (preg_match($pattern, $updated, $match)
            && ! in_array(trim($match[1], " \t\r\n\"'"), ['', 'null', '(null)'], true)) {
            continue;
        }

        $line = $key.'=base64:'.base64_encode(random_bytes(32));
        $updated = preg_match($pattern, $updated)
            ? preg_replace_callback($pattern, fn () => $line, $updated)
            : rtrim($updated).PHP_EOL.$line.PHP_EOL;
    }

    if ($updated !== $contents) {
        rewind($file);
        if (! ftruncate($file, 0) || fwrite($file, $updated) !== strlen($updated)) {
            throw new RuntimeException('Unable to save the root .env.');
        }
        fflush($file);
    }
} catch (Throwable $exception) {
    fwrite(STDERR, $exception->getMessage()."\n");
    exit(1);
} finally {
    flock($file, LOCK_UN);
    fclose($file);
}

echo $prefix." uses the root .env. Existing keys were preserved.\n";
