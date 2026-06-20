<?php
/**
 * PDO database connection (singleton).
 * Call db() from anywhere to get the PDO instance.
 */

function db(): PDO {
    static $pdo = null;
    if ($pdo !== null) return $pdo;

    $c = $GLOBALS['CONFIG']['db'];
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $c['host'], $c['port'], $c['name'], $c['charset']
    );

    // Keep MySQL's clock (NOW(), CURRENT_TIMESTAMP) aligned with the app timezone,
    // otherwise created_at / changed_at etc. are stored/shown with the wrong offset
    // (shared hosts like Hostinger default MySQL to UTC). Asia/Kolkata => '+05:30'.
    $tz       = $GLOBALS['CONFIG']['app']['timezone'] ?? 'Asia/Kolkata';
    $tzOffset = (new DateTime('now', new DateTimeZone($tz)))->format('P');

    try {
        $pdo = new PDO($dsn, $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone = '{$tzOffset}'",
        ]);
    } catch (PDOException $e) {
        if (($GLOBALS['CONFIG']['app']['env'] ?? '') === 'development') {
            die('DB connection failed: ' . htmlspecialchars($e->getMessage()));
        }
        error_log('DB connection failed: ' . $e->getMessage());
        http_response_code(500);
        die('Database connection failed. Please try again later.');
    }

    return $pdo;
}
