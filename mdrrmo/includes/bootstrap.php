<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
define('APP_ROOT', dirname(__DIR__));
$settings = require APP_ROOT . '/config/app.php';
if (is_file(APP_ROOT . '/config/local.php')) {
    $settings = array_replace($settings, require APP_ROOT . '/config/local.php');
}
date_default_timezone_set($settings['timezone']);

require_once APP_ROOT . '/includes/core.php';
require_once APP_ROOT . '/includes/media.php';
require_once APP_ROOT . '/includes/layout.php';

if (PHP_SAPI !== 'cli') {
    header_remove('X-Powered-By');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store');
    header("Content-Security-Policy: default-src 'self'; img-src 'self' data:; style-src 'self'; script-src 'self'; base-uri 'self'; frame-ancestors 'none'; form-action 'self'");
    enforce_rate_limit();
    ini_set('session.use_strict_mode', '1');
    session_name('bayanihan_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => base_path() . '/',
        'secure' => !config('insecure_dev_cookies') && (str_starts_with((string) config('base_url'), 'https://') || (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
    enforce_csrf();
}
