<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

$partnerId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
if ($partnerId <= 0) { flash('danger', 'Invalid partner.'); redirect('partners.php'); }

// Load partner
$stmt = db()->prepare(
    'SELECT p.*, u.name AS user_name, u.email AS user_email
     FROM partners p LEFT JOIN users u ON u.id = p.user_id
     WHERE p.id = ?'
);
$stmt->execute([$partnerId]);
$partner = $stmt->fetch();
if (!$partner) { flash('danger', 'Partner not found.'); redirect('partners.php'); }

// POST actions (edit/delete txn)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'update') {
            $id     = (int) $_POST['id'];
            $type   = $_POST['txn_type'] ?? '';
            $amount = (float) ($_POST['amount'] ?? 0);
            $date   = trim($_POST['txn_date'] ?? '');
            $notes  = trim($_POST['notes'] ?? '');

            if (!in_array($type, ['contribution','withdrawal','interest_credit','adjustment'], true)) {
                throw new Exception('Invalid type.');
            }
            if ($date === '') throw new Exception('Date is required.');
            if ($type !== 'adjustment' && $amount <= 0) throw new Exception('Amount must be greater than 0.');
            if ($type === 'adjustment' && $amount == 0) throw new Exception('Adjustment cannot be 0.');

            db()->prepare(
                'UPDATE partner_transactions
                 SET txn_type=?, amount=?, txn_date=?, notes=?
                 WHERE id=? AND partner_id=?'
            )->execute([$type, $amount, $date, $notes ?: null, $id, $partnerId]);
            flash('success', 'Transaction updated.');

        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            db()->prepare('DELETE FROM partner_transactions WHERE id = ? AND partner_id = ?')
                ->execute([$id, $partnerId]);
            flash('success', 'Transaction deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    redirect('partner-ledger.php' . ($qs ? "?$qs" : "?id=$partnerId"));
}

// Filters
$type     = $_GET['type']      ?? '';
$dateFrom = $_GET['date_from'] ?? '';
$dateTo   = $_GET['date_to']   ?? '';

$where  = ['partner_id = ?'];
$params = [$partnerId];

if (in_array($type, ['contribution','withdrawal','interest_credit','adjustment'], true)) {
    $where[] = 'txn_type = ?';
    $params[] = $type;
}
if ($dateFrom !== '') { $where[] = 'txn_date >= ?'; $params[] = $dateFrom; }
if ($dateTo   !== '') { $where[] = 'txn_date <= ?'; $params[] = $dateTo;   }

$whereSql = 'WHERE ' . implode(' AND ', $where);

// Opening balance (transactions BEFORE the filter range)
$opening = 0.0;
if ($dateFrom !== '') {
    $opStmt = db()->prepare("
        SELECT COALESCE(SUM(CASE
            WHEN txn_type='contribution'    THEN amount
            WHEN txn_type='interest_credit' THEN amount
            WHEN txn_type='adjustment'      THEN amount
            WHEN txn_type='withdrawal'      THEN -amount
        END), 0)
        FROM partner_transactions
        WHERE partner_id = ? AND txn_date < ?
    ");
    $opStmt->execute([$partnerId, $dateFrom]);
    $opening = (float) $opStmt->fetchColumn();
}

// Fetch txns in date ASC for running balance, then reverse for display
$stmt = db()->prepare("
    SELECT pt.*, u.name AS creator_name
    FROM partner_transactions pt
    LEFT JOIN users u ON u.id = pt.created_by
    $whereSql
    ORDER BY pt.txn_date ASC, pt.id ASC
");
$stmt->execute($params);
$rowsAsc = $stmt->fetchAll();

$running = $opening;
foreach ($rowsAsc as &$r) {
    $r['delta']      = partner_txn_delta($r['txn_type'], (float) $r['amount']);
    $running        += $r['delta'];
    $r['running']    = $running;
}
unset($r);
$rows = array_reverse($rowsAsc);  // newest first
$closing = $running;
$periodIn  = 0; $periodOut = 0;
foreach ($rowsAsc as $r) {
    if ($r['delta'] >= 0) $periodIn  += $r['delta'];
    else                  $periodOut += -$r['delta'];
}

$summaries = partner_summaries();
$s = $summaries[$partnerId] ?? ['contributed'=>0,'withdrawn'=>0,'interest'=>0,'adjustments'=>0,'balance'=>0];

$cur = setting('currency_symbol', '₹');

$active = 'partners';
$title  = $partner['name'] . ' · Ledger';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-start mb-3 gap-2">
  <div>
    <a href="<?= url('partners.php') ?>" class="text-decoration-none small text-muted">
      <i class="bi bi-arrow-left"></i> Back to Partners
    </a>
    <h4 class="mb-0 mt-1"><?= e($partner['name']) ?></h4>
    <?php if ($partner['user_name']): ?>
      <span class="text-muted small"><?= e($partner['user_name']) ?> · <?= e($partner['user_email']) ?></span>
    <?php endif; ?>
  </div>
</div>

<!-- Overall summary cards (all-time) -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="card kpi-card"><div class="card-body">
      <div class="kpi-label">Current Balance (all-time)</div>
      <div class="kpi-value <?= $s['balance'] >= 0 ? 'text-primary' : 'text-danger' ?>"><?= money($s['balance']) ?></div>
    </div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card"><div class="card-body">
      <div class="kpi-label">Contributed</div>
      <div class="kpi-value text-success">+<?= money($s['contributed']) ?></div>
    </div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card"><div class="card-body">
      <div class="kpi-label">Withdrawn</div>
      <div class="kpi-value text-warning">−<?= money($s['withdrawn']) ?></div>
    </div></div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card"><div class="card-body">
      <div class="kpi-label">Interest Earned</div>
      <div class="kpi-value text-info">+<?= money($s['interest']) ?></div>
    </div></div>
  </div>
</div>

<!-- Filters -->
<form class="card mb-3" method="get">
  <input type="hidden" name="id" value="<?= $partnerId ?>">
  <div class="card-body">
    <div class="row g-2">
      <div class="col-md-3">
        <select name="type" class="form-select form-select-sm">
          <option value="">All types</option>
          <option value="contribution"    <?= $type==='contribution'    ?'selected':'' ?>>Contribution</option>
          <option value="withdrawal"      <?= $type==='withdrawal'      ?'selected':'' ?>>Withdrawal</option>
          <option value="interest_credit" <?= $type==='interest_credit' ?'selected':'' ?>>Interest</option>
          <option value="adjustment"      <?= $type==='adjustment'      ?'selected':'' ?>>Adjustment</option>
        </select>
      </div>
      <div class="col-md-3"><input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>" placeholder="From"></div>
      <div class="col-md-3"><input type="date" name="date_to"   class="form-control form-control-sm" value="<?= e($dateTo) ?>"   placeholder="To"></div>
      <div class="col-md-3 d-flex gap-2">
        <button class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Apply</button>
        <a href="<?= url('partner-ledger.php?id=' . $partnerId) ?>" class="btn btn-sm btn-light">Reset</a>
      </div>
    </div>
  </div>
</form>

<!-- Period summary -->
<?php if ($dateFrom !== '' || $dateTo !== '' || $type !== ''): ?>
<div class="alert alert-light border d-flex flex-wrap gap-4 mb-3">
  <div><strong>Opening:</strong> <?= money($opening) ?></div>
  <div><strong class="text-success">+ In:</strong> <?= money($periodIn) ?></div>
  <div><strong class="text-warning">− Out:</strong> <?= money($periodOut) ?></div>
  <div><strong>Closing:</strong> <span class="<?= $closing >= 0 ? 'text-primary' : 'text-danger' ?>"><?= money($closing) ?></span></div>
  <div class="text-muted small ms-auto">Period filter applied</div>
</div>
<?php endif; ?>

<!-- Ledger table -->
<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Ledger</strong>
    <span class="text-muted small"><?= count($rows) ?> transactions</span>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Date</th>
        <th>Type</th>
        <th>Notes</th>
        <th class="text-end">Amount</th>
        <th class="text-end">Balance</th>
        <th>By</th>
        <th class="text-end pe-3" style="width:110px">Actions</th>
      </tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="7" class="text-center text-muted py-5">
            No transactions yet. Add one from the <a href="<?= url('partners.php') ?>">Partners</a> page.
          </td></tr>
        <?php endif; ?>

        <?php foreach ($rows as $r):
          $typeMap = [
            'contribution'    => ['success',   'Contribution'],
            'withdrawal'      => ['warning',   'Withdrawal'],
            'interest_credit' => ['info',      'Interest'],
            'adjustment'      => ['secondary', 'Adjustment'],
          ];
          [$cls, $label] = $typeMap[$r['txn_type']];
        ?>
          <tr>
            <td class="ps-3"><?= fmt_date($r['txn_date']) ?></td>
            <td><span class="badge bg-<?= $cls ?>-subtle text-<?= $cls ?>"><?= $label ?></span></td>
            <td><?= e($r['notes'] ?: '—') ?></td>
            <td class="text-end fw-medium <?= $r['delta'] >= 0 ? 'text-success' : 'text-danger' ?>">
              <?= ($r['delta'] >= 0 ? '+' : '') . money($r['delta']) ?>
            </td>
            <td class="text-end fw-semibold <?= $r['running'] >= 0 ? '' : 'text-danger' ?>">
              <?= money($r['running']) ?>
            </td>
            <td><span class="small text-muted"><?= e($r['creator_name'] ?: '—') ?></span></td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary edit-pt-btn"
                      data-id="<?= $r['id'] ?>"
                      data-type="<?= e($r['txn_type']) ?>"
                      data-amount="<?= e($r['amount']) ?>"
                      data-date="<?= e($r['txn_date']) ?>"
                      data-notes="<?= e($r['notes']) ?>">
                <i class="bi bi-pencil"></i>
              </button>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete transaction?">
                  <i class="bi bi-trash"></i>
                </button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Edit modal (shared) -->
<div class="modal fade" id="ptEditModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" id="epId">
      <div class="modal-header"><h6 class="modal-title">Edit Transaction</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <label class="form-label small">Type</label>
        <div class="btn-group w-100 mb-3" role="group">
          <input type="radio" class="btn-check" name="txn_type" value="contribution"    id="epC">
          <label class="btn btn-outline-success" for="epC">Contribution</label>
          <input type="radio" class="btn-check" name="txn_type" value="withdrawal"      id="epW">
          <label class="btn btn-outline-warning" for="epW">Withdrawal</label>
          <input type="radio" class="btn-check" name="txn_type" value="interest_credit" id="epI">
          <label class="btn btn-outline-info" for="epI">Interest</label>
          <input type="radio" class="btn-check" name="txn_type" value="adjustment"      id="epA">
          <label class="btn btn-outline-secondary" for="epA">Adjustment</label>
        </div>
        <div class="row g-3">
          <div class="col-7">
            <label class="form-label small">Amount (<?= e($cur) ?>)</label>
            <input type="number" name="amount" id="epAmount" step="0.01" required class="form-control">
          </div>
          <div class="col-5">
            <label class="form-label small">Date</label>
            <input type="date" name="txn_date" id="epDate" required class="form-control">
          </div>
          <div class="col-12">
            <label class="form-label small">Notes</label>
            <input type="text" name="notes" id="epNotes" class="form-control">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Save</button>
      </div>
    </form>
  </div>
</div>

<?php $pageScripts = <<<'HTML'
<script>
jQuery(function ($) {
    var em = new bootstrap.Modal('#ptEditModal');
    $(document).on('click', '.edit-pt-btn', function () {
        var $b = $(this);
        $('#epId').val($b.data('id'));
        $('#epAmount').val($b.data('amount'));
        $('#epDate').val($b.data('date'));
        $('#epNotes').val($b.data('notes') || '');
        var t = $b.data('type');
        $('#ptEditModal input[name="txn_type"]').prop('checked', false);
        $('#ptEditModal input[name="txn_type"][value="' + t + '"]').prop('checked', true);
        em.show();
    });
});
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
