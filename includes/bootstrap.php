<?php

declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    $secureCookie = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['SERVER_PORT'] ?? '') === '443')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'httponly' => true,
        'secure' => $secureCookie,
        'samesite' => 'Lax',
    ]);
    session_start();
}

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/otp.php';
require_once __DIR__ . '/rbac.php';
require_once __DIR__ . '/analytics.php';
require_once __DIR__ . '/dgii.php';
require_once __DIR__ . '/products.php';
require_once __DIR__ . '/cobros.php';
require_once __DIR__ . '/estado_cuenta.php';
require_once __DIR__ . '/anticipos.php';
require_once __DIR__ . '/cuentas.php';

// Define APP_* company constants from the editable profile (DB settings → defaults).
app_define_company();

if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}

date_default_timezone_set('America/Santo_Domingo');

/* Baseline security headers (no HSTS yet: enable once the TLS cert is valid). */
if (PHP_SAPI !== 'cli' && !headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}
