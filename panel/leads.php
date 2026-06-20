<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

// Handle inline actions (quick status change, delete) — POST only
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'quick_status') {
            $leadId   = (int) $_POST['lead_id'];
            $statusId = $_POST['status_id'] === '' ? null : (int) $_POST['status_id'];
            if (lead_change_status($leadId, $statusId, (int) $me['id'])) {
                flash('success', 'Status updated.');
            }
        } elseif ($action === 'delete') {
            $id = (int) $_POST['lead_id'];
            db()->prepare('DELETE FROM leads WHERE id = ?')->execute([$id]);
            flash('success', 'Lead deleted.');
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    // Preserve filters on redirect
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    redirect('leads.php' . ($qs ? "?$qs" : ''));
}

// ---------- Filters ----------
$q          = trim($_GET['q']          ?? '');
$statusId   = $_GET['status_id']   ?? '';
$sourceId   = $_GET['source_id']   ?? '';
$assignedTo = $_GET['assigned_to'] ?? '';
$dateFrom   = $_GET['date_from']   ?? '';
$dateTo     = $_GET['date_to']     ?? '';
$page       = max(1, (int) ($_GET['page'] ?? 1));
$perPage    = 25;
$offset     = ($page - 1) * $perPage;

$where  = [];
$params = [];

if ($q !== '') {
    $where[] = '(l.name LIKE ? OR l.phone LIKE ? OR l.email LIKE ? OR l.company LIKE ?)';
    $like = "%{$q}%";
    array_push($params, $like, $like, $like, $like);
}
if ($statusId !== '' && ctype_digit($statusId))   { $where[] = 'l.status_id = ?';   $params[] = (int) $statusId; }
if ($sourceId !== '' && ctype_digit($sourceId))   { $where[] = 'l.source_id = ?';   $params[] = (int) $sourceId; }
if ($assignedTo !== '' && ctype_digit($assignedTo)) { $where[] = 'l.assigned_to = ?'; $params[] = (int) $assignedTo; }
if ($dateFrom !== '') { $where[] = 'l.created_at >= ?'; $params[] = $dateFrom . ' 00:00:00'; }
if ($dateTo   !== '') { $where[] = 'l.created_at <= ?'; $params[] = $dateTo   . ' 23:59:59'; }

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

// Total count
$countSql = "SELECT COUNT(*) FROM leads l $whereSql";
$cstmt = db()->prepare($countSql);
$cstmt->execute($params);
$total = (int) $cstmt->fetchColumn();
$totalPages = max(1, (int) ceil($total / $perPage));

// Data
$sql = "
    SELECT l.*,
           s.name AS status_name, s.color AS status_color,
           src.name AS source_name,
           u.name AS assignee_name
    FROM leads l
    LEFT JOIN lead_statuses s    ON s.id    = l.status_id
    LEFT JOIN lead_sources  src  ON src.id  = l.source_id
    LEFT JOIN users u            ON u.id    = l.assigned_to
    $whereSql
    ORDER BY l.created_at DESC
    LIMIT $perPage OFFSET $offset
";
$stmt = db()->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll();

$statuses = active_statuses();
$sources  = active_sources();
$users    = active_users();

$active = 'leads';
$title  = 'Leads';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <div>
    <h4 class="mb-0">Leads</h4>
    <span class="text-muted small"><?= number_format($total) ?> total</span>
  </div>
  <div class="d-flex gap-2">
    <a href="<?= url('lead-import.php') ?>" class="btn btn-outline-secondary">
      <i class="bi bi-upload"></i> Import
    </a>
    <a href="<?= url('lead-form.php') ?>" class="btn btn-primary">
      <i class="bi bi-plus-lg"></i> Add Lead
    </a>
  </div>
</div>

<!-- Filters -->
<form class="card mb-3" method="get">
  <div class="card-body">
    <div class="row g-2">
      <div class="col-md-3">
        <input type="text" name="q" class="form-control form-control-sm"
               placeholder="Search name / phone / email / company" value="<?= e($q) ?>">
      </div>
      <div class="col-md-2">
        <select name="status_id" class="form-select form-select-sm">
          <option value="">All statuses</option>
          <?php foreach ($statuses as $s): ?>
            <option value="<?= $s['id'] ?>" <?= (string) $statusId === (string) $s['id'] ? 'selected' : '' ?>>
              <?= e($s['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <select name="source_id" class="form-select form-select-sm">
          <option value="">All sources</option>
          <?php foreach ($sources as $s): ?>
            <option value="<?= $s['id'] ?>" <?= (string) $sourceId === (string) $s['id'] ? 'selected' : '' ?>>
              <?= e($s['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-2">
        <select name="assigned_to" class="form-select form-select-sm">
          <option value="">Anyone</option>
          <?php foreach ($users as $u): ?>
            <option value="<?= $u['id'] ?>" <?= (string) $assignedTo === (string) $u['id'] ? 'selected' : '' ?>>
              <?= e($u['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-3 d-flex gap-1">
        <input type="date" name="date_from" class="form-control form-control-sm" value="<?= e($dateFrom) ?>" title="Created from">
        <input type="date" name="date_to"   class="form-control form-control-sm" value="<?= e($dateTo) ?>"   title="Created to">
      </div>
    </div>
    <div class="d-flex gap-2 mt-2">
      <button class="btn btn-sm btn-primary"><i class="bi bi-funnel"></i> Apply</button>
      <a href="<?= url('leads.php') ?>" class="btn btn-sm btn-light">Reset</a>
    </div>
  </div>
</form>

<!-- Table -->
<div class="card">
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Lead</th>
        <th>Contact</th>
        <th>Source</th>
        <th>Status</th>
        <th>Assigned</th>
        <th>Created</th>
        <th class="text-end pe-3">Actions</th>
      </tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="7" class="text-center text-muted py-5">
            No leads found. <a href="<?= url('lead-form.php') ?>">Add your first lead</a>.
          </td></tr>
        <?php endif; ?>

        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="ps-3">
              <a href="<?= url('lead-view.php?id=' . $r['id']) ?>" class="text-decoration-none fw-medium">
                <?= e($r['name']) ?>
              </a>
              <?php if ($r['company']): ?>
                <div class="text-muted small"><?= e($r['company']) ?></div>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($r['phone']): ?><div class="small"><i class="bi bi-telephone"></i> <?= e($r['phone']) ?></div><?php endif; ?>
              <?php if ($r['email']): ?><div class="small text-muted"><?= e($r['email']) ?></div><?php endif; ?>
            </td>
            <td><span class="small"><?= e($r['source_name'] ?? '—') ?></span></td>
            <td>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="quick_status">
                <input type="hidden" name="lead_id" value="<?= $r['id'] ?>">
                <select name="status_id" class="form-select form-select-sm py-0"
                        style="min-width:130px"
                        onchange="this.form.submit()">
                  <option value="">— none —</option>
                  <?php foreach ($statuses as $s): ?>
                    <option value="<?= $s['id'] ?>" <?= $r['status_id'] == $s['id'] ? 'selected' : '' ?>>
                      <?= e($s['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </form>
            </td>
            <td><span class="small"><?= e($r['assignee_name'] ?? '—') ?></span></td>
            <td><span class="text-muted small" title="<?= e(fmt_datetime($r['created_at'])) ?>">
              <?= time_ago($r['created_at']) ?>
            </span></td>
            <td class="text-end pe-3">
              <a href="<?= url('lead-view.php?id=' . $r['id']) ?>" class="btn btn-sm btn-outline-primary">
                <i class="bi bi-eye"></i>
              </a>
              <a href="<?= url('lead-form.php?id=' . $r['id']) ?>" class="btn btn-sm btn-outline-secondary">
                <i class="bi bi-pencil"></i>
              </a>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="lead_id" value="<?= $r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete this lead? Notes and follow-ups will also be deleted.">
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
      <span class="text-muted small">
        Page <?= $page ?> of <?= $totalPages ?>
      </span>
      <nav>
        <ul class="pagination pagination-sm mb-0">
          <?php
            $qs = $_GET; unset($qs['page']);
            $base = url('leads.php') . '?' . http_build_query($qs);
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

<?php include __DIR__ . '/includes/footer.php'; ?>
