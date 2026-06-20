<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

// POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create' || $action === 'update') {
            $type        = $_POST['txn_type']    ?? '';
            $amount      = (float) ($_POST['amount'] ?? 0);
            $date        = trim($_POST['txn_date'] ?? '');
            $catId       = $_POST['category_id']    !== '' ? (int) $_POST['category_id']    : null;
            $leadId      = $_POST['related_lead_id'] !== '' ? (int) $_POST['related_lead_id'] : null;
            $description = trim($_POST['description'] ?? '');

            if (!in_array($type, ['credit', 'debit', 'expense'], true)) throw new Exception('Invalid type.');
            if ($amount <= 0)  throw new Exception('Amount must be greater than 0.');
            if ($date === '')  throw new Exception('Date is required.');
            if ($type !== 'expense') $catId = null;   // category applies to expense only

            if ($action === 'create') {
                db()->prepare(
                    'INSERT INTO account_transactions
                     (txn_type, amount, txn_date, category_id, description, related_lead_id, created_by)
                     VALUES (?,?,?,?,?,?,?)'
                )->execute([$type, $amount, $date, $catId, $description ?: null, $leadId, (int) $me['id']]);
                flash('success', 'Transaction added.');
            } else {
                $id = (int) $_POST['id'];
                db()->prepare(
                    'UPDATE account_transactions
                     SET txn_type=?, amount=?, txn_date=?, category_id=?, description=?, related_lead_id=?
                     WHERE id=?'
                )->execute([$type, $amount, $date, $catId, $description ?: null, $leadId, $id]);
                flash('success', 'Transaction updated.');
            }

        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            db()->prepare('DELETE FROM account_transactions WHERE id = ?')->execute([$id]);
            flash('success', 'Transaction deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    redirect('accounts.php' . ($qs ? "?$qs" : ''));
}

// Filters
$type     = $_GET['type']        ?? '';
$catId    = $_GET['category_id'] ?? '';
$dateFrom = $_GET['date_from']   ?? '';   // default: all time (show everything)
$dateTo   = $_GET['date_to']     ?? '';
$q        = trim($_GET['q']      ?? '');
$page     = max(1, (int) ($_GET['page'] ?? 1));
$perPage  = 25;
$offset   = ($page - 1) * $perPage;

$where  = [];
$params = [];

if (in_array($type, ['credit', 'debit', 'expense'], true)) {
    $where[] = 't.txn_type = ?';
    $params[] = $type;
}
if ($catId !== '' && ctype_digit($catId)) {
    $where[] = 't.category_id = ?';
    $params[] = (int) $catId;
}
if ($dateFrom !== '') { $where[] = 't.txn_date >= ?'; $params[] = $dateFrom; }
if ($dateTo   !== '') { $where[] = 't.txn_date <= ?'; $params[] = $dateTo; }
if ($q !== '') {
    $where[] = '(t.description LIKE ? OR l.name LIKE ?)';
    $like = "%{$q}%";
    array_push($params, $like, $like);
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Summary
$sumSql = "
    SELECT
      COALESCE(SUM(CASE WHEN t.txn_type='credit'  THEN t.amount END), 0) AS sum_credit,
      COALESCE(SUM(CASE WHEN t.txn_type='debit'   THEN t.amount END), 0) AS sum_debit,
      COALESCE(SUM(CASE WHEN t.txn_type='expense' THEN t.amount END), 0) AS sum_expense
    FROM account_transactions t LEFT JOIN leads l ON l.id = t.related_lead_id
    $whereSql
";
$sumStmt = db()->prepare($sumSql);
$sumStmt->execute($params);
$sum = $sumStmt->fetch();
$net = (float) $sum['sum_credit'] - (float) $sum['sum_debit'] - (float) $sum['sum_expense'];

// Count
$cstmt = db()->prepare("SELECT COUNT(*) FROM account_transactions t LEFT JOIN leads l ON l.id = t.related_lead_id $whereSql");
$cstmt->execute($params);
$total = (int) $cstmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));

// Rows
$stmt = db()->prepare("
    SELECT t.*, c.name AS category_name,
           l.name AS lead_name,
           u.name AS creator_name
    FROM account_transactions t
    LEFT JOIN expense_categories c ON c.id = t.category_id
    LEFT JOIN leads l ON l.id = t.related_lead_id
    LEFT JOIN users u ON u.id = t.created_by
    $whereSql
    ORDER BY t.txn_date DESC, t.id DESC
    LIMIT $perPage OFFSET $offset
");
$stmt->execute($params);
$rows = $stmt->fetchAll();

$categories = db()->query('SELECT id, name FROM expense_categories WHERE is_active=1 ORDER BY name')->fetchAll();
$leads      = db()->query('SELECT id, name FROM leads ORDER BY created_at DESC LIMIT 500')->fetchAll();
$cur        = setting('currency_symbol', '₹');

$active = 'accounts';
$title  = 'Accounts';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">Accounts</h4>
    <span class="text-muted small">
      <?php if ($dateFrom === '' && $dateTo === ''): ?>
        All time
      <?php else: ?>
        <?= e($dateFrom !== '' ? fmt_date($dateFrom) : 'Start') ?> &mdash; <?= e($dateTo !== '' ? fmt_date($dateTo) : 'Today') ?>
      <?php endif; ?>
      · <?= number_format($total) ?> txns
    </span>
  </div>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#txnCreateModal">
    <i class="bi bi-plus-lg"></i> Add Transaction
  </button>
</div>

<!-- KPI cards -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="bg-success-subtle text-success rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
          <i class="bi bi-arrow-down-circle" style="font-size:1.3rem"></i>
        </div>
        <div>
          <div class="kpi-value text-success"><?= money($sum['sum_credit']) ?></div>
          <div class="kpi-label">Credit (in)</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="bg-warning-subtle text-warning rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
          <i class="bi bi-arrow-up-circle" style="font-size:1.3rem"></i>
        </div>
        <div>
          <div class="kpi-value text-warning"><?= money($sum['sum_debit']) ?></div>
          <div class="kpi-label">Debit (out)</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="bg-danger-subtle text-danger rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
          <i class="bi bi-cash-stack" style="font-size:1.3rem"></i>
        </div>
        <div>
          <div class="kpi-value text-danger"><?= money($sum['sum_expense']) ?></div>
          <div class="kpi-label">Expense</div>
        </div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body d-flex align-items-center gap-3">
        <div class="bg-primary-subtle text-primary rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
          <i class="bi bi-wallet2" style="font-size:1.3rem"></i>
        </div>
        <div>
          <div class="kpi-value <?= $net >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($net) ?></div>
          <div class="kpi-label">Net</div>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- Filters -->
<form class="card mb-3" method="get">
  <div class="card-body">
    <div class="row g-2">
      <div class="col-md-3">
        <input type="text" name="q" class="form-control form-control-sm" placeholder="Search description / lead" value="<?= e($q) ?>">
      </div>
      <div class="col-md-2">
        <select name="type" class="form-select form-select-sm">
          <option value="">All types</option>
          <?php foreach (['credit' => 'Credit', 'debit' => 'Debit', 'expense' => 'Expense'] as $k => $v): ?>
            <option value="<?= $k ?>" <?= $type === $k ? 'selected' : '' ?>><?= $v ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3">
        <select name="category_id" class="form-select form-select-sm">
          <option value="">All categories (expense)</option>
          <?php foreach ($categories as $c): ?>
            <option value="<?= $c['id'] ?>" <?= (string) $catId === (string) $c['id'] ? 'selected' : '' ?>>
              <?= e($c['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2"><input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>"></div>
      <div class="col-md-2"><input type="date" name="date_to"   class="form-control form-control-sm" value="<?= e($dateTo) ?>"></div>
    </div>
    <div class="d-flex gap-2 mt-2">
      <button class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Apply</button>
      <a href="<?= url('accounts.php') ?>" class="btn btn-sm btn-light">Reset</a>
    </div>
  </div>
</form>

<!-- Table -->
<div class="card">
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Date</th>
        <th>Type</th>
        <th>Category</th>
        <th>Description</th>
        <th>Lead</th>
        <th class="text-end">Amount</th>
        <th>By</th>
        <th class="text-end pe-3" style="width:120px">Actions</th>
      </tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="8" class="text-center text-muted py-5">
            No transactions found. <a href="#" data-bs-toggle="modal" data-bs-target="#txnCreateModal">Add your first one</a>.
          </td></tr>
        <?php endif; ?>

        <?php foreach ($rows as $r):
          $typeClass = $r['txn_type'] === 'credit' ? 'success'
                     : ($r['txn_type'] === 'debit' ? 'warning' : 'danger');
          $sign = $r['txn_type'] === 'credit' ? '+' : '−';
        ?>
          <tr>
            <td class="ps-3"><?= fmt_date($r['txn_date']) ?></td>
            <td>
              <span class="badge bg-<?= $typeClass ?>-subtle text-<?= $typeClass ?>">
                <?= ucfirst($r['txn_type']) ?>
              </span>
            </td>
            <td><span class="small"><?= e($r['category_name'] ?: '—') ?></span></td>
            <td><?= e($r['description'] ?: '—') ?></td>
            <td>
              <?php if ($r['related_lead_id']): ?>
                <a href="<?= url('lead-view.php?id=' . $r['related_lead_id']) ?>" class="small text-decoration-none">
                  <?= e($r['lead_name']) ?>
                </a>
              <?php else: ?>—<?php endif; ?>
            </td>
            <td class="text-end fw-medium text-<?= $typeClass ?>">
              <?= $sign ?> <?= money($r['amount']) ?>
            </td>
            <td><span class="small text-muted"><?= e($r['creator_name'] ?: '—') ?></span></td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary edit-txn-btn"
                      data-id="<?= $r['id'] ?>"
                      data-type="<?= e($r['txn_type']) ?>"
                      data-amount="<?= e($r['amount']) ?>"
                      data-date="<?= e($r['txn_date']) ?>"
                      data-category="<?= e($r['category_id']) ?>"
                      data-lead="<?= e($r['related_lead_id']) ?>"
                      data-description="<?= e($r['description']) ?>">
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

  <?php if ($totalPages > 1): ?>
    <div class="card-footer d-flex justify-content-between align-items-center">
      <span class="text-muted small">Page <?= $page ?> of <?= $totalPages ?></span>
      <nav>
        <ul class="pagination pagination-sm mb-0">
          <?php
            $qs = $_GET; unset($qs['page']);
            $base = url('accounts.php') . '?' . http_build_query($qs);
            $base .= ($qs ? '&' : '') . 'page=';
          ?>
          <li class="page-item <?= $page <= 1 ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= e($base . max(1, $page - 1)) ?>">‹</a>
          </li>
          <li class="page-item active"><span class="page-link"><?= $page ?></span></li>
          <li class="page-item <?= $page >= $totalPages ? 'disabled' : '' ?>">
            <a class="page-link" href="<?= e($base . min($totalPages, $page + 1)) ?>">›</a>
          </li>
        </ul>
      </nav>
    </div>
  <?php endif; ?>
</div>

<!-- Create modal -->
<div class="modal fade" id="txnCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header"><h6 class="modal-title">Add Transaction</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">

        <label class="form-label small">Type</label>
        <div class="btn-group w-100 mb-3" role="group">
          <input type="radio" class="btn-check" name="txn_type" value="credit"  id="tc" checked>
          <label class="btn btn-outline-success" for="tc">Credit (in)</label>
          <input type="radio" class="btn-check" name="txn_type" value="debit"   id="td">
          <label class="btn btn-outline-warning" for="td">Debit (out)</label>
          <input type="radio" class="btn-check" name="txn_type" value="expense" id="te">
          <label class="btn btn-outline-danger" for="te">Expense</label>
        </div>

        <div class="row g-3">
          <div class="col-7">
            <label class="form-label small">Amount (<?= e($cur) ?>)</label>
            <input type="number" name="amount" step="0.01" min="0.01" required class="form-control">
          </div>
          <div class="col-5">
            <label class="form-label small">Date</label>
            <input type="date" name="txn_date" required class="form-control" value="<?= date('Y-m-d') ?>">
          </div>
          <div class="col-12 txn-cat-wrap d-none">
            <label class="form-label small">Category</label>
            <select name="category_id" class="form-select">
              <option value="">— Select —</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label small">Description</label>
            <input type="text" name="description" class="form-control" placeholder="e.g. Office rent · Vendor payment">
          </div>
          <div class="col-12">
            <label class="form-label small">Link to Lead (optional)</label>
            <select name="related_lead_id" class="form-select">
              <option value="">— None —</option>
              <?php foreach ($leads as $l): ?>
                <option value="<?= $l['id'] ?>"><?= e($l['name']) ?></option>
              <?php endforeach; ?>
            </select>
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

<!-- Edit modal (shared, populated via JS) -->
<div class="modal fade" id="txnEditModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" id="etId">
      <div class="modal-header"><h6 class="modal-title">Edit Transaction</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">

        <label class="form-label small">Type</label>
        <div class="btn-group w-100 mb-3" role="group">
          <input type="radio" class="btn-check" name="txn_type" value="credit"  id="etc">
          <label class="btn btn-outline-success" for="etc">Credit</label>
          <input type="radio" class="btn-check" name="txn_type" value="debit"   id="etd">
          <label class="btn btn-outline-warning" for="etd">Debit</label>
          <input type="radio" class="btn-check" name="txn_type" value="expense" id="ete">
          <label class="btn btn-outline-danger" for="ete">Expense</label>
        </div>

        <div class="row g-3">
          <div class="col-7">
            <label class="form-label small">Amount (<?= e($cur) ?>)</label>
            <input type="number" name="amount" id="etAmount" step="0.01" min="0.01" required class="form-control">
          </div>
          <div class="col-5">
            <label class="form-label small">Date</label>
            <input type="date" name="txn_date" id="etDate" required class="form-control">
          </div>
          <div class="col-12 txn-cat-wrap d-none">
            <label class="form-label small">Category</label>
            <select name="category_id" id="etCategory" class="form-select">
              <option value="">— Select —</option>
              <?php foreach ($categories as $c): ?>
                <option value="<?= $c['id'] ?>"><?= e($c['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="col-12">
            <label class="form-label small">Description</label>
            <input type="text" name="description" id="etDescription" class="form-control">
          </div>
          <div class="col-12">
            <label class="form-label small">Linked Lead</label>
            <select name="related_lead_id" id="etLead" class="form-select">
              <option value="">— None —</option>
              <?php foreach ($leads as $l): ?>
                <option value="<?= $l['id'] ?>"><?= e($l['name']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Save Changes</button>
      </div>
    </form>
  </div>
</div>

<?php $pageScripts = <<<'HTML'
<script>
jQuery(function ($) {
    // Toggle category visibility in both modals based on type radio
    function syncCatVisibility($form) {
        var type = $form.find('input[name="txn_type"]:checked').val();
        var $wrap = $form.find('.txn-cat-wrap');
        if (type === 'expense') $wrap.removeClass('d-none');
        else $wrap.addClass('d-none');
    }

    $('#txnCreateModal, #txnEditModal').on('change', 'input[name="txn_type"]', function () {
        syncCatVisibility($(this).closest('form'));
    });

    // Initialize on modal show
    $('#txnCreateModal').on('shown.bs.modal', function () {
        syncCatVisibility($(this).find('form'));
    });

    // Populate edit modal
    var editModal = new bootstrap.Modal('#txnEditModal');
    $(document).on('click', '.edit-txn-btn', function () {
        var $b = $(this);
        $('#etId').val($b.data('id'));
        $('#etAmount').val($b.data('amount'));
        $('#etDate').val($b.data('date'));
        $('#etCategory').val($b.data('category') || '');
        $('#etLead').val($b.data('lead') || '');
        $('#etDescription').val($b.data('description') || '');

        // Set radio
        var t = $b.data('type');
        $('#txnEditModal input[name="txn_type"]').prop('checked', false);
        $('#txnEditModal input[name="txn_type"][value="' + t + '"]').prop('checked', true);

        syncCatVisibility($('#txnEditModal form'));
        editModal.show();
    });
});
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
