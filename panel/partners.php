<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

// POST actions (add transaction)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'add_txn') {
            $partnerId = (int) ($_POST['partner_id'] ?? 0);
            $type      = $_POST['txn_type'] ?? '';
            $amount    = (float) ($_POST['amount'] ?? 0);
            $date      = trim($_POST['txn_date'] ?? '');
            $notes     = trim($_POST['notes'] ?? '');

            if ($partnerId <= 0) throw new Exception('Please select a partner.');
            if (!in_array($type, ['contribution','withdrawal','adjustment'], true)) {
                throw new Exception('Invalid type.');
            }
            if ($date === '') throw new Exception('Date is required.');

            // For contribution/withdrawal: amount must be > 0
            // For adjustment: can be negative (user types -500 to deduct)
            if ($type !== 'adjustment' && $amount <= 0) {
                throw new Exception('Amount must be greater than 0.');
            }
            if ($type === 'adjustment' && $amount == 0) {
                throw new Exception('Adjustment cannot be 0.');
            }

            // Block withdrawal exceeding current balance? Allow but warn? Let's just allow it
            // (partner can go negative if owed by company)

            db()->prepare(
                'INSERT INTO partner_transactions
                 (partner_id, txn_type, amount, txn_date, notes, created_by)
                 VALUES (?,?,?,?,?,?)'
            )->execute([$partnerId, $type, $amount, $date, $notes ?: null, (int) $me['id']]);
            flash('success', 'Transaction added.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('partners.php');
}

// Load partners
$partners = db()->query(
    'SELECT p.*, u.name AS user_name
     FROM partners p LEFT JOIN users u ON u.id = p.user_id
     WHERE p.is_active = 1
     ORDER BY p.id ASC'
)->fetchAll();

$summaries = partner_summaries();
$totalEquity = 0;
foreach ($summaries as $s) $totalEquity += $s['balance'];

// Recent transactions across all partners
$recent = db()->query(
    "SELECT pt.*, p.name AS partner_name, u.name AS creator_name
     FROM partner_transactions pt
     JOIN partners p ON p.id = pt.partner_id
     LEFT JOIN users u ON u.id = pt.created_by
     ORDER BY pt.txn_date DESC, pt.id DESC
     LIMIT 10"
)->fetchAll();

$cur = setting('currency_symbol', '₹');
$interestOn = setting('interest_enabled') == '1';
$interestRate = (float) setting('interest_monthly_rate', '0');

$active = 'partners';
$title  = 'Partners';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">Partners</h4>
    <span class="text-muted small">
      Company equity (sum of all partner balances)
    </span>
  </div>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#txnCreateModal">
    <i class="bi bi-plus-lg"></i> Add Transaction
  </button>
</div>

<!-- Total equity card -->
<div class="row g-3 mb-3">
  <div class="col-md-6 col-lg-4">
    <div class="card kpi-card border-primary">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="bg-primary-subtle text-primary rounded-circle d-flex align-items-center justify-content-center" style="width:56px;height:56px;">
          <i class="bi bi-building" style="font-size:1.6rem"></i>
        </div>
        <div>
          <div class="kpi-value <?= $totalEquity >= 0 ? '' : 'text-danger' ?>"><?= money($totalEquity) ?></div>
          <div class="kpi-label">Total Company Equity</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-md-6 col-lg-4">
    <div class="card kpi-card">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="bg-<?= $interestOn ? 'success' : 'secondary' ?>-subtle text-<?= $interestOn ? 'success' : 'secondary' ?> rounded-circle d-flex align-items-center justify-content-center" style="width:56px;height:56px;">
          <i class="bi bi-percent" style="font-size:1.6rem"></i>
        </div>
        <div>
          <div class="kpi-value <?= $interestOn ? 'text-success' : 'text-muted' ?>">
            <?= $interestOn ? $interestRate . '%' : 'OFF' ?>
          </div>
          <div class="kpi-label">Monthly Interest <?= $interestOn ? '(auto)' : '' ?></div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Partner cards -->
<div class="row g-3 mb-3">
  <?php if (!$partners): ?>
    <div class="col-12">
      <div class="card"><div class="card-body text-center py-5 text-muted">
        No partners yet. Add one from <a href="<?= url('settings.php?tab=partners') ?>">Settings → Partners</a>.
      </div></div>
    </div>
  <?php endif; ?>

  <?php foreach ($partners as $p):
    $s = $summaries[$p['id']] ?? ['contributed'=>0,'withdrawn'=>0,'interest'=>0,'adjustments'=>0,'balance'=>0];
    $share = $totalEquity > 0 ? ($s['balance'] / $totalEquity * 100) : 0;
  ?>
    <div class="col-lg-6">
      <div class="card h-100">
        <div class="card-body">

          <div class="d-flex justify-content-between align-items-start mb-3">
            <div>
              <h5 class="mb-0"><?= e($p['name']) ?></h5>
              <?php if ($p['user_name']): ?>
                <span class="text-muted small"><?= e($p['user_name']) ?></span>
              <?php endif; ?>
            </div>
            <a href="<?= url('partner-ledger.php?id=' . $p['id']) ?>" class="btn btn-sm btn-outline-secondary">
              <i class="bi bi-list-ul"></i> Ledger
            </a>
          </div>

          <div class="text-center py-3 mb-3 bg-light rounded">
            <div class="kpi-label">Current Balance</div>
            <div class="display-6 fw-semibold <?= $s['balance'] >= 0 ? 'text-primary' : 'text-danger' ?>">
              <?= money($s['balance']) ?>
            </div>
            <?php if ($totalEquity > 0): ?>
              <div class="text-muted small">
                <?= number_format($share, 1) ?>% of company equity
              </div>
            <?php endif; ?>
          </div>

          <div class="row g-2 text-center mb-3">
            <div class="col-3">
              <div class="text-success small fw-medium">+<?= money($s['contributed']) ?></div>
              <div class="text-muted small">Contributed</div>
            </div>
            <div class="col-3">
              <div class="text-warning small fw-medium">−<?= money($s['withdrawn']) ?></div>
              <div class="text-muted small">Withdrawn</div>
            </div>
            <div class="col-3">
              <div class="text-info small fw-medium">+<?= money($s['interest']) ?></div>
              <div class="text-muted small">Interest</div>
            </div>
            <div class="col-3">
              <div class="<?= $s['adjustments'] >= 0 ? 'text-secondary' : 'text-danger' ?> small fw-medium">
                <?= ($s['adjustments'] >= 0 ? '+' : '') . money($s['adjustments']) ?>
              </div>
              <div class="text-muted small">Adjust</div>
            </div>
          </div>

          <div class="d-flex gap-2">
            <button class="btn btn-sm btn-success flex-grow-1 quick-txn-btn"
                    data-partner="<?= $p['id'] ?>" data-type="contribution">
              <i class="bi bi-plus-circle"></i> Add Contribution
            </button>
            <button class="btn btn-sm btn-warning flex-grow-1 quick-txn-btn"
                    data-partner="<?= $p['id'] ?>" data-type="withdrawal">
              <i class="bi bi-dash-circle"></i> Withdraw
            </button>
          </div>

        </div>
      </div>
    </div>
  <?php endforeach; ?>
</div>

<!-- Recent activity -->
<div class="card">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Recent Activity</strong>
    <span class="text-muted small">last 10 across all partners</span>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Date</th><th>Partner</th><th>Type</th><th class="text-end">Amount</th>
        <th>Notes</th><th>By</th>
      </tr></thead>
      <tbody>
        <?php if (!$recent): ?>
          <tr><td colspan="6" class="text-center text-muted py-4">No transactions yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($recent as $t):
          $delta = partner_txn_delta($t['txn_type'], (float) $t['amount']);
          $typeMap = [
            'contribution'    => ['success', 'Contribution'],
            'withdrawal'      => ['warning', 'Withdrawal'],
            'interest_credit' => ['info',    'Interest'],
            'adjustment'      => ['secondary','Adjustment'],
          ];
          [$cls, $label] = $typeMap[$t['txn_type']] ?? ['secondary', $t['txn_type']];
        ?>
          <tr>
            <td class="ps-3"><?= fmt_date($t['txn_date']) ?></td>
            <td><a href="<?= url('partner-ledger.php?id=' . $t['partner_id']) ?>" class="text-decoration-none"><?= e($t['partner_name']) ?></a></td>
            <td><span class="badge bg-<?= $cls ?>-subtle text-<?= $cls ?>"><?= $label ?></span></td>
            <td class="text-end fw-medium <?= $delta >= 0 ? 'text-success' : 'text-danger' ?>">
              <?= ($delta >= 0 ? '+' : '') . money($delta) ?>
            </td>
            <td><span class="small text-muted"><?= e($t['notes'] ?: '—') ?></span></td>
            <td><span class="small text-muted"><?= e($t['creator_name'] ?: '—') ?></span></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Add transaction modal -->
<div class="modal fade" id="txnCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_txn">
      <div class="modal-header"><h6 class="modal-title">Partner Transaction</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">

        <div class="mb-3">
          <label class="form-label small">Partner</label>
          <select name="partner_id" id="ptPartner" required class="form-select">
            <option value="">— Select partner —</option>
            <?php foreach ($partners as $p): ?>
              <option value="<?= $p['id'] ?>"><?= e($p['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>

        <label class="form-label small">Type</label>
        <div class="btn-group w-100 mb-3" role="group">
          <input type="radio" class="btn-check" name="txn_type" value="contribution" id="ptC" checked>
          <label class="btn btn-outline-success" for="ptC">Contribution (in)</label>
          <input type="radio" class="btn-check" name="txn_type" value="withdrawal" id="ptW">
          <label class="btn btn-outline-warning" for="ptW">Withdrawal (out)</label>
          <input type="radio" class="btn-check" name="txn_type" value="adjustment" id="ptA">
          <label class="btn btn-outline-secondary" for="ptA">Adjustment</label>
        </div>

        <div class="row g-3">
          <div class="col-7">
            <label class="form-label small">Amount (<?= e($cur) ?>)</label>
            <input type="number" name="amount" id="ptAmount" step="0.01" required class="form-control">
            <div class="form-text adjust-hint d-none">You can enter a negative value here, e.g. -500</div>
          </div>
          <div class="col-5">
            <label class="form-label small">Date</label>
            <input type="date" name="txn_date" required class="form-control" value="<?= date('Y-m-d') ?>">
          </div>
          <div class="col-12">
            <label class="form-label small">Notes (optional)</label>
            <input type="text" name="notes" class="form-control" placeholder="What it's for / source / reference">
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
    var modal = new bootstrap.Modal('#txnCreateModal');

    // Quick add buttons on partner cards
    $(document).on('click', '.quick-txn-btn', function () {
        var $b = $(this);
        $('#ptPartner').val($b.data('partner'));
        $('input[name="txn_type"][value="' + $b.data('type') + '"]').prop('checked', true).trigger('change');
        modal.show();
    });

    // Adjustment hint
    $('input[name="txn_type"]').on('change', function () {
        var t = $(this).val();
        if (t === 'adjustment') {
            $('.adjust-hint').removeClass('d-none');
            $('#ptAmount').attr('min', '').attr('step', '0.01');
        } else {
            $('.adjust-hint').addClass('d-none');
            $('#ptAmount').attr('min', '0.01').attr('step', '0.01');
        }
    });
});
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
