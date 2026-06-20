<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

// POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $leadId = (int) $_POST['lead_id'];
            $due    = trim($_POST['due_at'] ?? '');
            $note   = trim($_POST['note'] ?? '');
            if ($leadId <= 0) throw new Exception('Please select a lead.');
            if ($due === '') throw new Exception('Due date/time is required.');

            $exists = db()->prepare('SELECT 1 FROM leads WHERE id = ?');
            $exists->execute([$leadId]);
            if (!$exists->fetchColumn()) throw new Exception('Invalid lead.');

            db()->prepare('INSERT INTO followups (lead_id, due_at, note, created_by) VALUES (?,?,?,?)')
                ->execute([$leadId, str_replace('T', ' ', $due) . ':00', $note ?: null, (int) $me['id']]);
            flash('success', 'Follow-up added.');

        } elseif ($action === 'toggle') {
            $fid = (int) $_POST['followup_id'];
            db()->prepare(
                "UPDATE followups
                 SET is_done = 1 - is_done,
                     done_at = CASE WHEN is_done = 0 THEN NOW() ELSE NULL END
                 WHERE id = ?"
            )->execute([$fid]);
            flash('success', 'Follow-up status updated.');

        } elseif ($action === 'delete') {
            $fid = (int) $_POST['followup_id'];
            db()->prepare('DELETE FROM followups WHERE id = ?')->execute([$fid]);
            flash('success', 'Follow-up deleted.');

        } elseif ($action === 'reschedule') {
            $fid = (int) $_POST['followup_id'];
            $due = trim($_POST['due_at'] ?? '');
            if ($due === '') throw new Exception('New due date/time is required.');
            db()->prepare('UPDATE followups SET due_at = ?, is_done = 0, done_at = NULL WHERE id = ?')
                ->execute([str_replace('T', ' ', $due) . ':00', $fid]);
            flash('success', 'Follow-up rescheduled.');

        } elseif ($action === 'change_lead_status') {
            $leadId   = (int) $_POST['lead_id'];
            $statusId = $_POST['status_id'] === '' ? null : (int) $_POST['status_id'];
            if (lead_change_status($leadId, $statusId, (int) $me['id'])) {
                flash('success', 'Lead status changed.');
            }
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    $qs = $_SERVER['QUERY_STRING'] ?? '';
    redirect('followups.php' . ($qs ? "?$qs" : ''));
}

// Tab / view
$view = $_GET['view'] ?? 'today';
$allowed = ['overdue', 'today', 'upcoming', 'done'];
if (!in_array($view, $allowed, true)) $view = 'today';

// Counts for tabs
$counts = db()->query("
    SELECT
      SUM(CASE WHEN is_done = 0 AND due_at <  CURDATE() THEN 1 ELSE 0 END) AS c_overdue,
      SUM(CASE WHEN is_done = 0 AND DATE(due_at) = CURDATE() THEN 1 ELSE 0 END) AS c_today,
      SUM(CASE WHEN is_done = 0 AND due_at >  DATE_ADD(CURDATE(), INTERVAL 1 DAY) - INTERVAL 1 SECOND THEN 1 ELSE 0 END) AS c_upcoming,
      SUM(CASE WHEN is_done = 1 THEN 1 ELSE 0 END) AS c_done
    FROM followups
")->fetch();

// Build query for the active view
$where  = '';
$order  = 'ORDER BY f.due_at ASC';
switch ($view) {
    case 'overdue':
        $where = 'WHERE f.is_done = 0 AND f.due_at < CURDATE()';
        break;
    case 'today':
        $where = 'WHERE f.is_done = 0 AND DATE(f.due_at) = CURDATE()';
        break;
    case 'upcoming':
        $where = 'WHERE f.is_done = 0 AND f.due_at > DATE_ADD(CURDATE(), INTERVAL 1 DAY) - INTERVAL 1 SECOND';
        break;
    case 'done':
        $where = 'WHERE f.is_done = 1';
        $order = 'ORDER BY f.done_at DESC';
        break;
}

$rows = db()->query("
    SELECT f.*,
           l.name AS lead_name, l.phone AS lead_phone, l.company AS lead_company,
           s.name AS status_name, s.color AS status_color,
           u.name AS creator_name
    FROM followups f
    JOIN leads l ON l.id = f.lead_id
    LEFT JOIN lead_statuses s ON s.id = l.status_id
    LEFT JOIN users u ON u.id = f.created_by
    $where
    $order
    LIMIT 200
")->fetchAll();

$activeLeads = db()->query('SELECT id, name, company FROM leads ORDER BY created_at DESC LIMIT 500')->fetchAll();
$statuses    = active_statuses();

$tabs = [
    'overdue'  => ['label' => 'Overdue',  'icon' => 'bi-exclamation-triangle', 'color' => 'danger',  'count' => (int) $counts['c_overdue']],
    'today'    => ['label' => 'Today',    'icon' => 'bi-calendar-event',        'color' => 'warning', 'count' => (int) $counts['c_today']],
    'upcoming' => ['label' => 'Upcoming', 'icon' => 'bi-calendar-plus',         'color' => 'info',    'count' => (int) $counts['c_upcoming']],
    'done'     => ['label' => 'Done',     'icon' => 'bi-check2-circle',         'color' => 'success', 'count' => (int) $counts['c_done']],
];

$active = 'followups';
$title  = 'Follow-ups';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex flex-wrap justify-content-between align-items-center mb-3 gap-2">
  <h4 class="mb-0">Follow-ups</h4>
  <button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#fuCreateModal">
    <i class="bi bi-plus-lg"></i> Add Follow-up
  </button>
</div>

<ul class="nav nav-pills flex-wrap gap-2 mb-3">
  <?php foreach ($tabs as $key => $t): ?>
    <li class="nav-item">
      <a class="nav-link <?= $view === $key ? 'active' : 'bg-white text-body border' ?>"
         href="<?= url('followups.php?view=' . $key) ?>">
        <i class="bi <?= e($t['icon']) ?>"></i> <?= e($t['label']) ?>
        <?php if ($t['count'] > 0): ?>
          <span class="badge bg-<?= $view === $key ? 'light text-' . $t['color'] : $t['color'] ?>">
            <?= $t['count'] ?>
          </span>
        <?php endif; ?>
      </a>
    </li>
  <?php endforeach; ?>
</ul>

<div class="card">
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3" style="width:170px">Due</th>
        <th>Lead</th>
        <th>Note</th>
        <th>Status</th>
        <th>By</th>
        <th class="text-end pe-3" style="width:200px">Actions</th>
      </tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="6" class="text-center text-muted py-5">
            <i class="bi bi-emoji-smile fs-3 d-block mb-2"></i>
            <?php if ($view === 'today'): ?>
              No pending follow-ups for today 🎉
            <?php elseif ($view === 'overdue'): ?>
              Nothing overdue. All handled.
            <?php elseif ($view === 'upcoming'): ?>
              No upcoming follow-ups. Open a <a href="<?= url('leads.php') ?>">lead</a> to add one.
            <?php else: ?>
              No completed follow-ups yet.
            <?php endif; ?>
          </td></tr>
        <?php endif; ?>

        <?php foreach ($rows as $f):
          $overdue = !$f['is_done'] && strtotime($f['due_at']) < time();
        ?>
          <tr class="<?= $f['is_done'] ? 'text-muted' : '' ?>">
            <td class="ps-3">
              <div class="fw-medium <?= $overdue ? 'text-danger' : '' ?>">
                <?= fmt_datetime($f['due_at']) ?>
              </div>
              <?php if ($overdue): ?>
                <span class="badge bg-danger">Overdue</span>
              <?php elseif ($f['is_done']): ?>
                <span class="text-muted small">Done <?= time_ago($f['done_at']) ?></span>
              <?php else: ?>
                <span class="text-muted small"><?= time_ago($f['due_at']) ?></span>
              <?php endif; ?>
            </td>
            <td>
              <a href="<?= url('lead-view.php?id=' . $f['lead_id']) ?>" class="text-decoration-none fw-medium">
                <?= e($f['lead_name']) ?>
              </a>
              <?php if ($f['lead_company']): ?>
                <div class="text-muted small"><?= e($f['lead_company']) ?></div>
              <?php endif; ?>
              <?php if ($f['lead_phone']): ?>
                <div class="text-muted small"><i class="bi bi-telephone"></i> <?= e($f['lead_phone']) ?></div>
              <?php endif; ?>
            </td>
            <td><?= $f['note'] ? e($f['note']) : '<span class="text-muted small">—</span>' ?></td>
            <td>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="change_lead_status">
                <input type="hidden" name="lead_id" value="<?= $f['lead_id'] ?>">
                <select name="status_id" class="form-select form-select-sm py-0"
                        style="min-width:130px" onchange="this.form.submit()">
                  <option value="">— none —</option>
                  <?php foreach ($statuses as $s): ?>
                    <option value="<?= $s['id'] ?>" <?= $f['status_name'] && $s['name'] === $f['status_name'] ? 'selected' : '' ?>>
                      <?= e($s['name']) ?>
                    </option>
                  <?php endforeach; ?>
                </select>
              </form>
            </td>
            <td><span class="small"><?= e($f['creator_name'] ?: '—') ?></span></td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-info reschedule-btn"
                      data-fid="<?= $f['id'] ?>"
                      data-due="<?= e(date('Y-m-d\TH:i', strtotime($f['due_at']))) ?>"
                      data-lead="<?= e($f['lead_name']) ?>"
                      title="Reschedule">
                <i class="bi bi-calendar2-event"></i>
              </button>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="toggle">
                <input type="hidden" name="followup_id" value="<?= $f['id'] ?>">
                <button class="btn btn-sm btn-outline-<?= $f['is_done'] ? 'secondary' : 'success' ?>"
                        title="<?= $f['is_done'] ? 'Mark pending' : 'Mark done' ?>">
                  <i class="bi bi-<?= $f['is_done'] ? 'arrow-counterclockwise' : 'check2' ?>"></i>
                </button>
              </form>
              <a href="<?= url('lead-view.php?id=' . $f['lead_id']) ?>" class="btn btn-sm btn-outline-primary" title="Open lead">
                <i class="bi bi-arrow-up-right"></i>
              </a>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="followup_id" value="<?= $f['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete follow-up?">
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

<!-- Add Follow-up modal -->
<div class="modal fade" id="fuCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header"><h6 class="modal-title">Add Follow-up</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3">
          <label class="form-label small">Lead</label>
          <select name="lead_id" required class="form-select">
            <option value="">— Select lead —</option>
            <?php foreach ($activeLeads as $l): ?>
              <option value="<?= $l['id'] ?>">
                <?= e($l['name']) ?><?php if ($l['company']): ?> — <?= e($l['company']) ?><?php endif; ?>
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="mb-3">
          <label class="form-label small">Due date &amp; time</label>
          <input type="datetime-local" name="due_at" required class="form-control">
        </div>
        <div class="mb-3">
          <label class="form-label small">Note (optional)</label>
          <input type="text" name="note" class="form-control" placeholder="What to do / what to say">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Add</button>
      </div>
    </form>
  </div>
</div>

<!-- Reschedule modal (shared, populated via JS) -->
<div class="modal fade" id="rescheduleModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reschedule">
      <input type="hidden" name="followup_id" id="rsFid">
      <div class="modal-header">
        <h6 class="modal-title">Reschedule Follow-up</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button>
      </div>
      <div class="modal-body">
        <div class="text-muted small mb-2">Lead: <strong id="rsLead">—</strong></div>
        <div class="mb-3">
          <label class="form-label small">New due date &amp; time</label>
          <input type="datetime-local" name="due_at" id="rsDue" required class="form-control">
          <div class="form-text">Will be marked pending if it was done.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary"><i class="bi bi-check2"></i> Reschedule</button>
      </div>
    </form>
  </div>
</div>

<?php $pageScripts = <<<'HTML'
<script>
jQuery(function ($) {
    var rsModal = new bootstrap.Modal('#rescheduleModal');
    $(document).on('click', '.reschedule-btn', function () {
        var $b = $(this);
        $('#rsFid').val($b.data('fid'));
        $('#rsDue').val($b.data('due'));
        $('#rsLead').text($b.data('lead'));
        rsModal.show();
    });
});
</script>
HTML;
include __DIR__ . '/includes/footer.php'; ?>
