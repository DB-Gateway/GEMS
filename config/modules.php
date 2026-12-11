<?php

$modules = require __DIR__.'/../bootstrap/module-paths.php';

foreach ($modules as &$module) {
    $module['url'] = env($module['env_prefix'].'_APP_URL');
}
unset($module);

return $modules;
