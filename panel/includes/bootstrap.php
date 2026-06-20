<?php
/**
 * Bootstrap — included at the start of every request.
 * Loads config, sets timezone, starts session, opens DB.
 */

// Show errors only in dev
$config = require __DIR__ . '/../config/config.php';

if (($config['app']['env'] ?? 'production') === 'development') {
    error_reporting(E_ALL);
    ini_set('display_errors', '1');
} else {
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_STRICT);
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}

date_default_timezone_set($config['app']['timezone'] ?? 'Asia/Kolkata');

// Make config globally available
$GLOBALS['CONFIG'] = $config;

// Session bootstrap (must run before any output)
require_once __DIR__ . '/session.php';

// DB connection
require_once __DIR__ . '/db.php';

// Helpers
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/whatsapp.php';
require_once __DIR__ . '/quotation.php';
