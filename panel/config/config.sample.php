<?php
/**
 * EASYWAY Panel — Configuration
 *
 * Copy this file to `config.php` and fill in your values.
 * `config.php` is gitignored and never committed.
 */

return [

    // -------------------- Database --------------------
    'db' => [
        'host'    => 'localhost',
        'port'    => 3306,
        'name'    => 'easyway_panel',
        'user'    => 'easyway_user',
        'pass'    => 'CHANGE_ME',
        'charset' => 'utf8mb4',
    ],

    // -------------------- App --------------------
    'app' => [
        'name'      => 'EASYWAY Panel',
        'base_url'  => 'https://panel.easywayitsolutions.com',
        'timezone'  => 'Asia/Kolkata',
        'env'       => 'production', // production | development
    ],

    // -------------------- Security --------------------
    'security' => [
        // Used for CSRF & misc signing. Generate any random 32+ char string.
        'app_key'        => 'CHANGE_ME_TO_RANDOM_32_CHARS',
        // Session cookie name
        'session_name'   => 'easyway_sess',
        // Session lifetime (seconds). 8 hours default.
        'session_ttl'    => 8 * 60 * 60,
    ],

    // -------------------- Cron --------------------
    'cron' => [
        // Set a secret token; cron URL must include ?token=THIS
        // so random visitors can't trigger interest calc.
        'token' => 'CHANGE_ME_CRON_TOKEN',
    ],

    // -------------------- WhatsApp gateway (Baileys) --------------------
    'whatsapp' => [
        // Base URL of the Node WA gateway running on your VPS (no trailing slash).
        // Use https in production. Empty = WhatsApp features hidden.
        'gateway_url' => '',                       // e.g. 'https://wa.easywayitsolutions.com'
        // Shared secret — MUST equal the gateway's .env API_KEY.
        'api_key'     => 'CHANGE_ME_WA_SECRET',
    ],
];
