<?php
// Interest Runs — manual trigger + run log

$me = auth_user();
$runResult = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'run_now') {
            $period = trim($_POST['period'] ?? '');
            if (!preg_match('/^\d{4}-\d{2}$/', $period)) {
                throw new Exception('Period format: YYYY-MM');
            }
            $runResult = run_partner_interest($period, (int) $me['id']);

            $cred = 0; $skip = 0;
            foreach ($runResult['partners'] as $r) {
                if (!empty($r['skipped'])) $skip++; else $cred++;
            }
            if ($cred > 0) {
                flash('success', sprintf('Interest credited to %d partner(s). Total: %s',
                    $cred, money($runResult['total_interest'])));
            } elseif ($skip > 0) {
                flash('info', "All partners were skipped ($skip). See the table for reasons.");
            }
        } elseif ($action === 'delete_log') {
            // Delete a log entry AND the matching credit transaction (reverse a run)
            $logId = (int) $_POST['log_id'];
            $log = db()->prepare('SELECT * FROM partner_interest_log WHERE id = ?');
            $log->execute([$logId]);
            $row = $log->fetch();
            if (!$row) throw new Exception('Log entry not found.');

            db()->beginTransaction();
            db()->prepare(
                "DELETE FROM partner_transactions
                 WHERE partner_id = ? AND interest_period = ? AND txn_type = 'interest_credit'"
            )->execute([$row['partner_id'], $row['period']]);
            db()->prepare('DELETE FROM partner_interest_log WHERE id = ?')->execute([$logId]);
            db()->commit();

            flash('success', 'Run reversed — credit and log both deleted.');
        }
    } catch (Throwable $e) {
        if (db()->inTransaction()) db()->rollBack();
        flash('danger', $e->getMessage());
    }

    if ($action === 'delete_log') {
        redirect('settings.php?tab=interest');
    }
    // For run_now we want to display the result inline — fall through
}

$enabled = setting('interest_enabled') == '1';
$rate    = (float) setting('interest_monthly_rate', '0');
$cur     = setting('currency_symbol', '₹');

$logs = db()->query("
    SELECT l.*, p.name AS partner_name, u.name AS computed_by_name
    FROM partner_interest_log l
    JOIN partners p ON p.id = l.partner_id
    LEFT JOIN users u ON u.id = l.computed_by
    ORDER BY l.period DESC, l.partner_id ASC
    LIMIT 200
")->fetchAll();

// Default month suggestion: previous calendar month
$defaultPeriod = date('Y-m', strtotime('first day of last month'));
?>

<div class="row g-3 mb-3">
  <div class="col-md-6">
    <div class="card">
      <div class="card-header"><strong>Manual Interest Run</strong></div>
      <div class="card-body">

        <?php if (!$enabled): ?>
          <div class="alert alert-warning small mb-3">
            <i class="bi bi-exclamation-triangle"></i>
            Interest is <strong>OFF</strong> in settings. Manual runs will still work (useful for testing/backfill).
            The cron won't auto-run until you enable it from the General tab.
          </div>
        <?php else: ?>
          <div class="alert alert-success small mb-3">
            <i class="bi bi-check-circle"></i>
            Interest ON · monthly rate <strong><?= $rate ?>%</strong>
          </div>
        <?php endif; ?>

        <form method="post">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="run_now">
          <label class="form-label small">Period (YYYY-MM)</label>
          <div class="input-group">
            <input type="month" name="period" required class="form-control" value="<?= e($defaultPeriod) ?>">
            <button class="btn btn-primary" data-confirm="Run interest for this period?">
              <i class="bi bi-play-circle"></i> Run Now
            </button>
          </div>
          <div class="form-text">
            Default: previous month. Idempotent — re-running the same period won't create duplicates.
          </div>
        </form>

      </div>
    </div>
  </div>

  <div class="col-md-6">
    <div class="card bg-light border-0">
      <div class="card-body">
        <h6 class="mb-2"><i class="bi bi-info-circle"></i> Cron setup (Hostinger)</h6>
        <p class="small mb-2">Add this in Hostinger cPanel → <strong>Cron Jobs</strong>:</p>
        <ul class="small mb-2">
          <li>Schedule: <code>0 2 1 * *</code> (every month, 1st at 2 AM)</li>
          <li>Command: <code>curl -s "https://panel.easywayitsolutions.com/cron/monthly_interest.php?token=YOUR_TOKEN"</code></li>
        </ul>
        <p class="small mb-0">Set the token in <code>config/config.php</code> under <code>cron.token</code> (a random 20+ char string).</p>
      </div>
    </div>
  </div>
</div>

<?php if ($runResult): ?>
  <div class="card mb-3 border-primary">
    <div class="card-header bg-primary-subtle">
      <strong>Run Result · Period <?= e($runResult['period']) ?></strong>
      <span class="text-muted small ms-2">
        Rate <?= e($runResult['rate']) ?>% · Total credited <strong><?= money($runResult['total_interest']) ?></strong>
      </span>
    </div>
    <div class="table-responsive">
      <table class="table table-clean align-middle mb-0">
        <thead><tr>
          <th class="ps-3">Partner</th>
          <th class="text-end">Opening Balance</th>
          <th class="text-end">Interest Credited</th>
          <th class="pe-3">Result</th>
        </tr></thead>
        <tbody>
          <?php foreach ($runResult['partners'] as $r): ?>
            <tr>
              <td class="ps-3"><?= e($r['name']) ?></td>
              <td class="text-end"><?= money($r['opening_balance']) ?></td>
              <td class="text-end fw-medium <?= empty($r['skipped']) ? 'text-info' : 'text-muted' ?>">
                <?= empty($r['skipped']) ? '+' . money($r['interest']) : '—' ?>
              </td>
              <td class="pe-3">
                <?php if (empty($r['skipped'])): ?>
                  <span class="badge bg-success-subtle text-success">Credited</span>
                <?php else: ?>
                  <span class="badge bg-secondary-subtle text-secondary">
                    <?= e(str_replace('_', ' ', $r['skipped'])) ?>
                  </span>
                <?php endif; ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  </div>
<?php endif; ?>

<!-- Run history -->
<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Interest Run History</strong>
    <span class="text-muted small"><?= count($logs) ?> entries</span>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Period</th>
        <th>Partner</th>
        <th class="text-end">Opening Balance</th>
        <th class="text-end">Rate</th>
        <th class="text-end">Interest</th>
        <th>Computed</th>
        <th class="text-end pe-3">Reverse</th>
      </tr></thead>
      <tbody>
        <?php if (!$logs): ?>
          <tr><td colspan="7" class="text-center text-muted py-4">No runs yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($logs as $l): ?>
          <tr>
            <td class="ps-3"><strong><?= e($l['period']) ?></strong></td>
            <td><?= e($l['partner_name']) ?></td>
            <td class="text-end"><?= money($l['opening_balance']) ?></td>
            <td class="text-end"><?= e($l['rate_percent']) ?>%</td>
            <td class="text-end fw-medium text-info">+<?= money($l['interest_amount']) ?></td>
            <td>
              <span class="text-muted small" title="<?= e(fmt_datetime($l['computed_at'])) ?>">
                <?= time_ago($l['computed_at']) ?>
                <?php if ($l['computed_by_name']): ?> · <?= e($l['computed_by_name']) ?>
                <?php else: ?> · system<?php endif; ?>
              </span>
            </td>
            <td class="text-end pe-3">
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_log">
                <input type="hidden" name="log_id" value="<?= $l['id'] ?>">
                <button class="btn btn-sm btn-outline-danger"
                        data-confirm="Reverse this run? Both the credit and the log entry will be deleted.">
                  <i class="bi bi-arrow-counterclockwise"></i>
                </button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>
