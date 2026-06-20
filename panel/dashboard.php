<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

$cur       = setting('currency_symbol', '₹');
$monthStart = date('Y-m-01');
$monthEnd   = date('Y-m-t');

// -------- KPI row 1: top-level counters --------
$openLeads = (int) db()->query(
    "SELECT COUNT(*) FROM leads l
     LEFT JOIN lead_statuses s ON s.id = l.status_id
     WHERE COALESCE(s.is_won,0)=0 AND COALESCE(s.is_lost,0)=0"
)->fetchColumn();

$wonThisMonth = db()->prepare(
    "SELECT COUNT(*) AS cnt, COALESCE(SUM(l.expected_value),0) AS val
     FROM leads l JOIN lead_statuses s ON s.id = l.status_id
     WHERE s.is_won = 1 AND l.updated_at BETWEEN ? AND ?"
);
$wonThisMonth->execute([$monthStart . ' 00:00:00', $monthEnd . ' 23:59:59']);
$won = $wonThisMonth->fetch();

$fuCounts = db()->query("
    SELECT
      SUM(CASE WHEN is_done = 0 AND DATE(due_at) = CURDATE() THEN 1 ELSE 0 END) AS today,
      SUM(CASE WHEN is_done = 0 AND due_at < CURDATE()       THEN 1 ELSE 0 END) AS overdue
    FROM followups
")->fetch();

$summaries = partner_summaries();
$totalEquity = 0;
foreach ($summaries as $s) $totalEquity += $s['balance'];

// -------- KPI row 2: this month financial --------
$nlStmt = db()->prepare(
    'SELECT COUNT(*) FROM leads WHERE DATE(created_at) BETWEEN ? AND ?'
);
$nlStmt->execute([$monthStart, $monthEnd]);
$newLeadsMonth = (int) $nlStmt->fetchColumn();

$fin = db()->prepare(
    "SELECT
       COALESCE(SUM(CASE WHEN txn_type='credit'  THEN amount END),0) AS credit,
       COALESCE(SUM(CASE WHEN txn_type='debit'   THEN amount END),0) AS debit,
       COALESCE(SUM(CASE WHEN txn_type='expense' THEN amount END),0) AS expense
     FROM account_transactions WHERE txn_date BETWEEN ? AND ?"
);
$fin->execute([$monthStart, $monthEnd]);
$fin = $fin->fetch();
$netMonth = (float) $fin['credit'] - (float) $fin['debit'] - (float) $fin['expense'];

// -------- Pending followups (overdue + today, top 6) --------
$pendingFu = db()->query("
    SELECT f.*, l.name AS lead_name, l.id AS lead_id
    FROM followups f JOIN leads l ON l.id = f.lead_id
    WHERE f.is_done = 0
      AND (DATE(f.due_at) = CURDATE() OR f.due_at < CURDATE())
    ORDER BY f.due_at ASC
    LIMIT 6
")->fetchAll();

// -------- Recent leads (last 6) --------
$recentLeads = db()->query("
    SELECT l.id, l.name, l.company, l.created_at,
           s.name AS status_name, s.color AS status_color
    FROM leads l LEFT JOIN lead_statuses s ON s.id = l.status_id
    ORDER BY l.created_at DESC LIMIT 6
")->fetchAll();

// -------- Status breakdown --------
$breakdown = db()->query("
    SELECT s.id, s.name, s.color, COUNT(l.id) AS cnt
    FROM lead_statuses s LEFT JOIN leads l ON l.status_id = s.id
    WHERE s.is_active = 1
    GROUP BY s.id, s.name, s.color, s.sort_order
    ORDER BY s.sort_order ASC, s.id ASC
")->fetchAll();
$breakdownMax = 0;
foreach ($breakdown as $b) if ((int) $b['cnt'] > $breakdownMax) $breakdownMax = (int) $b['cnt'];
$totalLeads = array_sum(array_column($breakdown, 'cnt'));

// -------- Recent partner activity (last 5) --------
$partnerActivity = db()->query("
    SELECT pt.*, p.name AS partner_name
    FROM partner_transactions pt JOIN partners p ON p.id = pt.partner_id
    ORDER BY pt.created_at DESC LIMIT 5
")->fetchAll();

$active = 'dashboard';
$title  = 'Dashboard';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <div>
    <h4 class="mb-0">Hi <?= e($me['name']) ?> 👋</h4>
    <span class="text-muted small"><?= fmt_date(date('Y-m-d'), 'l, d M Y') ?></span>
  </div>
  <a href="<?= url('lead-form.php') ?>" class="btn btn-sm btn-primary">
    <i class="bi bi-plus-lg"></i> New Lead
  </a>
</div>

<!-- KPI row 1: leads + followups + equity -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <a href="<?= url('leads.php') ?>" class="text-decoration-none">
      <div class="card kpi-card">
        <div class="card-body d-flex align-items-center gap-3">
          <div class="bg-primary-subtle text-primary rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
            <i class="bi bi-people-fill" style="font-size:1.3rem"></i>
          </div>
          <div>
            <div class="kpi-value text-body"><?= $openLeads ?></div>
            <div class="kpi-label">Open Leads</div>
          </div>
        </div>
      </div>
    </a>
  </div>

  <div class="col-6 col-md-3">
    <a href="<?= url('leads.php?status_id=&date_from=' . $monthStart) ?>" class="text-decoration-none">
      <div class="card kpi-card">
        <div class="card-body d-flex align-items-center gap-3">
          <div class="bg-success-subtle text-success rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
            <i class="bi bi-trophy" style="font-size:1.3rem"></i>
          </div>
          <div>
            <div class="kpi-value text-body"><?= (int) $won['cnt'] ?></div>
            <div class="kpi-label">Won this month
              <?php if ((float) $won['val'] > 0): ?>
                <span class="text-success">· <?= money($won['val']) ?></span>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </a>
  </div>

  <div class="col-6 col-md-3">
    <a href="<?= url('followups.php?view=' . ((int) $fuCounts['overdue'] > 0 ? 'overdue' : 'today')) ?>" class="text-decoration-none">
      <div class="card kpi-card">
        <div class="card-body d-flex align-items-center gap-3">
          <div class="bg-warning-subtle text-warning rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
            <i class="bi bi-bell" style="font-size:1.3rem"></i>
          </div>
          <div>
            <div class="kpi-value text-body"><?= (int) $fuCounts['today'] ?></div>
            <div class="kpi-label">Today's Followups
              <?php if ((int) $fuCounts['overdue'] > 0): ?>
                <span class="text-danger">· <?= (int) $fuCounts['overdue'] ?> overdue</span>
              <?php endif; ?>
            </div>
          </div>
        </div>
      </div>
    </a>
  </div>

  <div class="col-6 col-md-3">
    <a href="<?= url('partners.php') ?>" class="text-decoration-none">
      <div class="card kpi-card">
        <div class="card-body d-flex align-items-center gap-3">
          <div class="bg-info-subtle text-info rounded-circle d-flex align-items-center justify-content-center" style="width:48px;height:48px;">
            <i class="bi bi-building" style="font-size:1.3rem"></i>
          </div>
          <div>
            <div class="kpi-value <?= $totalEquity >= 0 ? 'text-body' : 'text-danger' ?>"><?= money($totalEquity) ?></div>
            <div class="kpi-label">Company Equity</div>
          </div>
        </div>
      </div>
    </a>
  </div>
</div>

<!-- KPI row 2: financials this month -->
<div class="row g-3 mb-3">
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body">
        <div class="kpi-label">New Leads (month)</div>
        <div class="kpi-value text-primary"><?= $newLeadsMonth ?></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body">
        <div class="kpi-label">Credit (month)</div>
        <div class="kpi-value text-success"><?= money($fin['credit']) ?></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body">
        <div class="kpi-label">Expense (month)</div>
        <div class="kpi-value text-danger"><?= money($fin['expense']) ?></div>
      </div>
    </div>
  </div>
  <div class="col-6 col-md-3">
    <div class="card kpi-card">
      <div class="card-body">
        <div class="kpi-label">Net (month)</div>
        <div class="kpi-value <?= $netMonth >= 0 ? 'text-success' : 'text-danger' ?>"><?= money($netMonth) ?></div>
      </div>
    </div>
  </div>
</div>

<!-- Main two-column layout -->
<div class="row g-3">

  <!-- LEFT: Pending followups + Recent leads -->
  <div class="col-lg-7">

    <!-- Pending followups -->
    <div class="card mb-3">
      <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="bi bi-bell"></i> Pending Follow-ups</strong>
        <a href="<?= url('followups.php?view=today') ?>" class="small text-decoration-none">View all →</a>
      </div>
      <ul class="list-group list-group-flush">
        <?php if (!$pendingFu): ?>
          <li class="list-group-item text-muted small text-center py-4">
            🎉 No pending follow-ups for today.
          </li>
        <?php endif; ?>
        <?php foreach ($pendingFu as $f):
          $overdue = strtotime($f['due_at']) < strtotime(date('Y-m-d'));
        ?>
          <li class="list-group-item d-flex justify-content-between align-items-start">
            <div class="flex-grow-1 small">
              <a href="<?= url('lead-view.php?id=' . $f['lead_id']) ?>" class="fw-medium text-decoration-none">
                <?= e($f['lead_name']) ?>
              </a>
              <?php if ($f['note']): ?>
                <div class="text-muted"><?= e($f['note']) ?></div>
              <?php endif; ?>
            </div>
            <div class="text-end">
              <div class="small <?= $overdue ? 'text-danger fw-medium' : '' ?>">
                <?= fmt_datetime($f['due_at']) ?>
              </div>
              <?php if ($overdue): ?>
                <span class="badge bg-danger">Overdue</span>
              <?php else: ?>
                <span class="badge bg-warning">Today</span>
              <?php endif; ?>
            </div>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

    <!-- Recent leads -->
    <div class="card">
      <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="bi bi-people"></i> Recent Leads</strong>
        <a href="<?= url('leads.php') ?>" class="small text-decoration-none">View all →</a>
      </div>
      <div class="table-responsive">
        <table class="table table-clean align-middle mb-0">
          <thead><tr>
            <th class="ps-3">Lead</th><th>Status</th><th class="pe-3 text-end">Created</th>
          </tr></thead>
          <tbody>
            <?php if (!$recentLeads): ?>
              <tr><td colspan="3" class="text-center text-muted py-4">
                No leads yet. <a href="<?= url('lead-form.php') ?>">Add your first one</a>.
              </td></tr>
            <?php endif; ?>
            <?php foreach ($recentLeads as $l): ?>
              <tr>
                <td class="ps-3">
                  <a href="<?= url('lead-view.php?id=' . $l['id']) ?>" class="text-decoration-none fw-medium">
                    <?= e($l['name']) ?>
                  </a>
                  <?php if ($l['company']): ?>
                    <div class="text-muted small"><?= e($l['company']) ?></div>
                  <?php endif; ?>
                </td>
                <td><?= status_badge($l['status_name'] ? ['name' => $l['status_name'], 'color' => $l['status_color']] : null) ?></td>
                <td class="pe-3 text-end text-muted small"><?= time_ago($l['created_at']) ?></td>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>
  </div>

  <!-- RIGHT: Status breakdown + Partner balances + Recent partner activity -->
  <div class="col-lg-5">

    <!-- Status breakdown -->
    <div class="card mb-3">
      <div class="card-header"><strong><i class="bi bi-bar-chart"></i> Leads by Status</strong></div>
      <div class="card-body">
        <?php if ($totalLeads === 0): ?>
          <p class="text-muted small mb-0 text-center">No leads yet.</p>
        <?php endif; ?>
        <?php foreach ($breakdown as $b):
          $pct = $breakdownMax > 0 ? ((int) $b['cnt'] / $breakdownMax * 100) : 0;
        ?>
          <div class="mb-2">
            <div class="d-flex justify-content-between small mb-1">
              <span><span class="status-badge" style="background:<?= e($b['color']) ?>"><?= e($b['name']) ?></span></span>
              <span class="fw-medium"><?= (int) $b['cnt'] ?></span>
            </div>
            <div class="progress" style="height:6px;">
              <div class="progress-bar" role="progressbar"
                   style="width: <?= $pct ?>%; background:<?= e($b['color']) ?>;"></div>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <!-- Partner balances -->
    <div class="card mb-3">
      <div class="card-header d-flex justify-content-between align-items-center">
        <strong><i class="bi bi-people"></i> Partner Balances</strong>
        <a href="<?= url('partners.php') ?>" class="small text-decoration-none">Details →</a>
      </div>
      <ul class="list-group list-group-flush">
        <?php
          $partnersList = db()->query('SELECT id, name FROM partners WHERE is_active = 1 ORDER BY id')->fetchAll();
          if (!$partnersList): ?>
            <li class="list-group-item text-muted small text-center">
              No partners yet. <a href="<?= url('settings.php?tab=partners') ?>">Add</a>.
            </li>
        <?php endif;
          foreach ($partnersList as $p):
            $bal = $summaries[$p['id']]['balance'] ?? 0;
        ?>
          <li class="list-group-item d-flex justify-content-between align-items-center">
            <span><?= e($p['name']) ?></span>
            <span class="fw-semibold <?= $bal >= 0 ? 'text-primary' : 'text-danger' ?>"><?= money($bal) ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

    <!-- Recent partner activity -->
    <div class="card">
      <div class="card-header"><strong><i class="bi bi-clock-history"></i> Recent Partner Activity</strong></div>
      <ul class="list-group list-group-flush">
        <?php if (!$partnerActivity): ?>
          <li class="list-group-item text-muted small text-center">No activity yet.</li>
        <?php endif; ?>
        <?php foreach ($partnerActivity as $t):
          $delta = partner_txn_delta($t['txn_type'], (float) $t['amount']);
          $typeMap = [
            'contribution'    => 'Contribution',
            'withdrawal'      => 'Withdrawal',
            'interest_credit' => 'Interest',
            'adjustment'      => 'Adjustment',
          ];
        ?>
          <li class="list-group-item d-flex justify-content-between align-items-center small">
            <div>
              <strong><?= e($t['partner_name']) ?></strong>
              <span class="text-muted">· <?= $typeMap[$t['txn_type']] ?? $t['txn_type'] ?></span>
              <div class="text-muted small"><?= time_ago($t['created_at']) ?></div>
            </div>
            <span class="fw-medium <?= $delta >= 0 ? 'text-success' : 'text-danger' ?>">
              <?= ($delta >= 0 ? '+' : '') . money($delta) ?>
            </span>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>

  </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
