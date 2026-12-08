<?php
/**
 * Bootstrap for command-line tools (bin/tpt and scripts that use the application code).
 *
 * Defines the same path constants as public/index.php, loads .env, and registers the project
 * autoloader. It does not start a session and does not send output.
 */

// thecodingmachine/safe 2.x (a dev dependency, pulled in by infection) raises deprecation notices on
// every PHP 8.4 run. They are noise for command-line users. Set before vendor code loads. Other errors
// are still reported.
error_reporting(E_ALL & ~E_DEPRECATED);
if (!defined('ROOT_PATH')) {
    define('ROOT_PATH', dirname(__DIR__, 3));
}
if (!defined('SRC_PATH')) {
    define('SRC_PATH', ROOT_PATH . '/src');
}
if (!defined('CONFIG_PATH')) {
    define('CONFIG_PATH', ROOT_PATH . '/config');
}
if (!defined('PUBLIC_PATH')) {
    define('PUBLIC_PATH', ROOT_PATH . '/public');
}
if (!defined('LOGS_PATH')) {
    define('LOGS_PATH', ROOT_PATH . '/logs');
}
if (!defined('CACHE_PATH')) {
    define('CACHE_PATH', ROOT_PATH . '/cache');
}
if (!defined('SESSIONS_PATH')) {
    define('SESSIONS_PATH', ROOT_PATH . '/sessions');
}

require_once __DIR__ . '/env.php';
tpt_load_env(ROOT_PATH . '/.env');

if (is_file(ROOT_PATH . '/vendor/autoload.php')) {
    require_once ROOT_PATH . '/vendor/autoload.php';
}

require_once SRC_PATH . '/php/core/Autoloader.php';
$tptAutoloader = new Core\Autoloader(SRC_PATH . '/php');
$tptAutoloader->register();

