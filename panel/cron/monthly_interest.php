<?php
/**
 * Monthly Partner Interest Cron
 * --------------------------------------------------------------
 * Schedule this as a Hostinger cron job — 1st of every month, any time:
 *
 *   curl -s "https://panel.easywayitsolutions.com/cron/monthly_interest.php?token=YOUR_CRON_TOKEN"
 *
 * Or via CLI (if SSH is available):
 *
 *   php /home/USERNAME/public_html/panel/cron/monthly_interest.php YOUR_CRON_TOKEN
 *
 * The token is set in config/config.php under 'cron.token'.
 *
 * Behavior:
 * - settings.interest_enabled must be 1 (otherwise the script skips)
 * - Credits interest based on the previous calendar month's closing balance
 * - Idempotent: re-running for the same month won't create duplicates
 */

require_once __DIR__ . '/../includes/bootstrap.php';

header('Content-Type: text/plain; charset=utf-8');

// ---- Auth (token via GET or CLI arg) ----
$expected = $GLOBALS['CONFIG']['cron']['token'] ?? '';
$provided = $_GET['token'] ?? ($argv[1] ?? '');

if ($expected === '' || $expected === 'CHANGE_ME_CRON_TOKEN' || $expected === 'dev-cron-token-change-in-prod') {
    http_response_code(500);
    echo "ERROR: Cron token is not configured. Set cron.token in config.php.\n";
    exit(1);
}
if (!hash_equals($expected, (string) $provided)) {
    http_response_code(403);
    echo "ERROR: Invalid token.\n";
    exit(1);
}

// ---- Check settings ----
if (setting('interest_enabled') != '1') {
    echo "Interest auto-calc is OFF in settings. Skipping.\n";
    exit(0);
}

// Previous calendar month (cron runs on 1st of new month)
$period = date('Y-m', strtotime('first day of last month'));

echo "EASYWAY Partner Interest Cron\n";
echo "==============================\n";
echo "Run time:  " . date('Y-m-d H:i:s') . "\n";
echo "Period:    $period\n\n";

try {
    $result = run_partner_interest($period, null);
} catch (Throwable $e) {
    http_response_code(500);
    echo "FATAL: " . $e->getMessage() . "\n";
    error_log('[interest cron] ' . $e->getMessage());
    exit(1);
}

if (!empty($result['error'])) {
    echo "WARNING: " . $result['error'] . "\n";
    exit(0);
}

echo "Rate:      " . $result['rate'] . "%\n";
echo "Credit on: " . $result['credit_date'] . "\n\n";

$cur = setting('currency_symbol', '₹');

foreach ($result['partners'] as $r) {
    if (!empty($r['skipped'])) {
        printf("  [SKIP] %-20s  reason=%s\n", $r['name'], $r['skipped']);
    } else {
        printf("  [OK]   %-20s  opening=%s%-12s  interest=%s%s\n",
            $r['name'],
            $cur, number_format($r['opening_balance'], 2),
            $cur, number_format($r['interest'], 2)
        );
    }
}

echo "\n--------------------------------\n";
echo "Total interest credited: $cur" . number_format($result['total_interest'], 2) . "\n";
echo "Done.\n";
