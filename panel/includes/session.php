<?php
/**
 * Session setup — secure cookies, custom name, configured TTL.
 */

if (session_status() === PHP_SESSION_NONE) {

    $sec = $GLOBALS['CONFIG']['security'];
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');

    session_name($sec['session_name']);

    session_set_cookie_params([
        'lifetime' => $sec['session_ttl'],
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode',  '1');
    ini_set('session.gc_maxlifetime',   (string) $sec['session_ttl']);

    session_start();
}
