<?php
/**
 * Common helpers — escaping, URLs, money, dates, flash messages.
 */

function e(?string $s): string {
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function url(string $path = ''): string {
    $base = rtrim($GLOBALS['CONFIG']['app']['base_url'] ?? '', '/');
    if ($path === '') return $base . '/';
    return $base . '/' . ltrim($path, '/');
}

function asset(string $path): string {
    return url('assets/' . ltrim($path, '/'));
}

/** Fixed company name — hard-coded, not user-editable. */
function company_name(): string {
    return 'Easyway IT Solutions';
}

/**
 * Brand logo URL. Prefers a logo you upload to assets/img/ (png/jpg/webp);
 * falls back to the bundled SVG so it always shows something.
 */
function logo_url(): string {
    foreach (['img/logo.png', 'img/logo.jpg', 'img/logo.webp', 'img/logo.svg'] as $f) {
        if (is_file(__DIR__ . '/../assets/' . $f)) return asset($f);
    }
    return asset('img/logo.svg');
}

function setting(string $key, $default = null) {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        foreach (db()->query('SELECT setting_key, setting_value FROM settings') as $r) {
            $cache[$r['setting_key']] = $r['setting_value'];
        }
    }
    return $cache[$key] ?? $default;
}

function setting_set(string $key, $value): void {
    $stmt = db()->prepare(
        'INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
         ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)'
    );
    $stmt->execute([$key, (string) $value]);
}

function money(?float $amount): string {
    $sym = setting('currency_symbol', '₹');
    return $sym . ' ' . number_format((float) $amount, 2);
}

function fmt_date(?string $dt, string $fmt = 'd M Y'): string {
    if (!$dt) return '-';
    $ts = strtotime($dt);
    return $ts ? date($fmt, $ts) : '-';
}

function fmt_datetime(?string $dt): string {
    return fmt_date($dt, 'd M Y, h:i A');
}

function time_ago(?string $dt): string {
    if (!$dt) return '-';
    $ts = strtotime($dt);
    if (!$ts) return '-';
    $diff = time() - $ts;
    if ($diff < 60) return $diff . 's ago';
    if ($diff < 3600) return floor($diff / 60) . 'm ago';
    if ($diff < 86400) return floor($diff / 3600) . 'h ago';
    if ($diff < 604800) return floor($diff / 86400) . 'd ago';
    return fmt_date($dt);
}

// ---------- Flash messages ----------
function flash(string $type, string $msg): void {
    $_SESSION['_flash'][] = ['type' => $type, 'msg' => $msg];
}

function flash_pop(): array {
    $f = $_SESSION['_flash'] ?? [];
    unset($_SESSION['_flash']);
    return $f;
}

function redirect(string $path): void {
    header('Location: ' . url($path));
    exit;
}

function old(string $key, $default = ''): string {
    return e($_SESSION['_old'][$key] ?? $default);
}

function flash_old(array $data): void {
    $_SESSION['_old'] = $data;
}

function pop_old(): void {
    unset($_SESSION['_old']);
}

// ---------- Lead helpers ----------

/**
 * Change a lead's status and write an audit row.
 * No-ops if new status equals current status.
 */
function lead_change_status(int $leadId, ?int $newStatusId, int $userId): bool {
    $cur = db()->prepare('SELECT status_id FROM leads WHERE id = ?');
    $cur->execute([$leadId]);
    $currentStatusId = $cur->fetchColumn();
    if ($currentStatusId === false) return false;

    $currentStatusId = $currentStatusId === null ? null : (int) $currentStatusId;
    if ($currentStatusId === $newStatusId) return false;

    db()->prepare('UPDATE leads SET status_id = ? WHERE id = ?')
        ->execute([$newStatusId, $leadId]);

    db()->prepare(
        'INSERT INTO lead_status_history (lead_id, from_status_id, to_status_id, changed_by)
         VALUES (?, ?, ?, ?)'
    )->execute([$leadId, $currentStatusId, $newStatusId, $userId]);

    return true;
}

/** All active statuses for dropdowns. */
function active_statuses(): array {
    return db()->query(
        'SELECT id, name, color FROM lead_statuses
         WHERE is_active = 1 ORDER BY sort_order ASC, id ASC'
    )->fetchAll();
}

/** All active sources for dropdowns. */
function active_sources(): array {
    return db()->query('SELECT id, name FROM lead_sources WHERE is_active = 1 ORDER BY name')->fetchAll();
}

/** All active users for assignee dropdowns. */
function active_users(): array {
    return db()->query('SELECT id, name FROM users WHERE is_active = 1 ORDER BY name')->fetchAll();
}

/** Render a status badge given a status row (or null). */
function status_badge(?array $s): string {
    if (!$s) return '<span class="text-muted small">—</span>';
    return '<span class="status-badge" style="background:' . e($s['color']) . '">' . e($s['name']) . '</span>';
}

// ---------- Partner helpers ----------

/**
 * Get summary stats (contributed / withdrawn / interest / adjustments / balance) for every partner.
 * Returns: [ partner_id => ['contributed'=>x, 'withdrawn'=>x, 'interest'=>x, 'adjustments'=>x, 'balance'=>x] ]
 */
function partner_summaries(): array {
    $sql = "
        SELECT partner_id,
          COALESCE(SUM(CASE WHEN txn_type='contribution'    THEN amount END), 0) AS contributed,
          COALESCE(SUM(CASE WHEN txn_type='withdrawal'      THEN amount END), 0) AS withdrawn,
          COALESCE(SUM(CASE WHEN txn_type='interest_credit' THEN amount END), 0) AS interest,
          COALESCE(SUM(CASE WHEN txn_type='adjustment'      THEN amount END), 0) AS adjustments
        FROM partner_transactions
        GROUP BY partner_id
    ";
    $out = [];
    foreach (db()->query($sql) as $r) {
        $bal = (float) $r['contributed']
             + (float) $r['interest']
             + (float) $r['adjustments']
             - (float) $r['withdrawn'];
        $out[(int) $r['partner_id']] = [
            'contributed' => (float) $r['contributed'],
            'withdrawn'   => (float) $r['withdrawn'],
            'interest'    => (float) $r['interest'],
            'adjustments' => (float) $r['adjustments'],
            'balance'     => $bal,
        ];
    }
    return $out;
}

/** Get one partner's balance as a single float. Used by interest cron. */
function partner_balance(int $partnerId, ?string $asOfDate = null): float {
    $dateClause = $asOfDate ? 'AND txn_date <= ?' : '';
    $sql = "
        SELECT COALESCE(SUM(CASE
            WHEN txn_type='contribution'    THEN amount
            WHEN txn_type='interest_credit' THEN amount
            WHEN txn_type='adjustment'      THEN amount
            WHEN txn_type='withdrawal'      THEN -amount
        END), 0) AS bal
        FROM partner_transactions
        WHERE partner_id = ? $dateClause
    ";
    $stmt = db()->prepare($sql);
    $params = [$partnerId];
    if ($asOfDate) $params[] = $asOfDate;
    $stmt->execute($params);
    return (float) $stmt->fetchColumn();
}

/** Signed amount delta for a single partner_transactions row. */
function partner_txn_delta(string $type, float $amount): float {
    switch ($type) {
        case 'contribution':
        case 'interest_credit':
        case 'adjustment':
            return $amount;
        case 'withdrawal':
            return -$amount;
    }
    return 0.0;
}

/**
 * Interest engine — credits interest to every active partner whose
 * closing balance for the given period is > 0.
 *
 * $period: 'YYYY-MM' — the month whose closing balance interest is computed on.
 *          The interest_credit txn is dated the 1st of the FOLLOWING month.
 * $userId: who triggered (null = system/cron).
 *
 * Returns a result array with per-partner outcomes. Idempotent — re-running for
 * the same period is a no-op (unique constraint + pre-check).
 */
function run_partner_interest(string $period, ?int $userId = null): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
        throw new InvalidArgumentException('Invalid period format. Expected YYYY-MM.');
    }

    $rate = (float) setting('interest_monthly_rate', '0');
    if ($rate <= 0) {
        return ['period' => $period, 'rate' => $rate, 'partners' => [],
                'total_interest' => 0.0, 'error' => 'Interest rate is 0.'];
    }

    $pd          = DateTime::createFromFormat('Y-m-d', $period . '-01');
    $closingDate = $pd->format('Y-m-t');
    $creditDate  = (clone $pd)->modify('first day of next month')->format('Y-m-d');

    $partners = db()->query(
        'SELECT id, name FROM partners WHERE is_active = 1 ORDER BY id'
    )->fetchAll();

    $results = [];
    $totalInterest = 0.0;

    $existsStmt = db()->prepare(
        "SELECT 1 FROM partner_transactions
         WHERE partner_id = ? AND interest_period = ? AND txn_type = 'interest_credit' LIMIT 1"
    );
    $insertTxn = db()->prepare(
        "INSERT INTO partner_transactions
         (partner_id, txn_type, amount, txn_date, notes, interest_period, created_by)
         VALUES (?, 'interest_credit', ?, ?, ?, ?, ?)"
    );
    $insertLog = db()->prepare(
        "INSERT INTO partner_interest_log
         (partner_id, period, opening_balance, rate_percent, interest_amount, computed_by)
         VALUES (?, ?, ?, ?, ?, ?)"
    );

    foreach ($partners as $p) {
        $pid = (int) $p['id'];

        // Skip if already computed for this period
        $existsStmt->execute([$pid, $period]);
        if ($existsStmt->fetchColumn()) {
            $results[] = ['partner_id' => $pid, 'name' => $p['name'],
                          'opening_balance' => 0, 'interest' => 0, 'skipped' => 'already_run'];
            continue;
        }

        $closingBal = partner_balance($pid, $closingDate);
        if ($closingBal <= 0) {
            $results[] = ['partner_id' => $pid, 'name' => $p['name'],
                          'opening_balance' => $closingBal, 'interest' => 0,
                          'skipped' => $closingBal == 0 ? 'zero_balance' : 'negative_balance'];
            continue;
        }

        $interest = round($closingBal * $rate / 100, 2);
        if ($interest <= 0) {
            $results[] = ['partner_id' => $pid, 'name' => $p['name'],
                          'opening_balance' => $closingBal, 'interest' => 0,
                          'skipped' => 'rounded_to_zero'];
            continue;
        }

        $notes = sprintf('Monthly interest @ %s%% on closing balance %s%s',
            rtrim(rtrim(number_format($rate, 4, '.', ''), '0'), '.'),
            setting('currency_symbol', '₹'),
            number_format($closingBal, 2)
        );

        db()->beginTransaction();
        try {
            $insertTxn->execute([$pid, $interest, $creditDate, $notes, $period, $userId]);
            $insertLog->execute([$pid, $period, $closingBal, $rate, $interest, $userId]);
            db()->commit();
        } catch (Throwable $e) {
            db()->rollBack();
            // Unique-constraint race — treat as already_run
            if ($e instanceof PDOException && $e->getCode() === '23000') {
                $results[] = ['partner_id' => $pid, 'name' => $p['name'],
                              'opening_balance' => $closingBal, 'interest' => 0,
                              'skipped' => 'already_run'];
                continue;
            }
            throw $e;
        }

        $totalInterest += $interest;
        $results[] = ['partner_id' => $pid, 'name' => $p['name'],
                      'opening_balance' => $closingBal, 'interest' => $interest];
    }

    return [
        'period'         => $period,
        'rate'           => $rate,
        'credit_date'    => $creditDate,
        'closing_date'   => $closingDate,
        'partners'       => $results,
        'total_interest' => $totalInterest,
    ];
}
