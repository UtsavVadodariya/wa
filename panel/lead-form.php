<?php
require_once __DIR__ . '/includes/bootstrap.php';
require_auth();
$me = auth_user();

$id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$isEdit = $id > 0;

$lead = [
    'name' => '', 'phone' => '', 'email' => '', 'company' => '', 'city' => '',
    'requirement' => '', 'source_id' => '', 'status_id' => '', 'assigned_to' => '',
    'expected_value' => '',
];

if ($isEdit) {
    $stmt = db()->prepare('SELECT * FROM leads WHERE id = ?');
    $stmt->execute([$id]);
    $found = $stmt->fetch();
    if (!$found) { flash('danger', 'Lead not found.'); redirect('leads.php'); }
    $lead = array_merge($lead, $found);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();

    $name           = trim($_POST['name'] ?? '');
    $phone          = trim($_POST['phone'] ?? '');
    $email          = trim($_POST['email'] ?? '');
    $company        = trim($_POST['company'] ?? '');
    $city           = trim($_POST['city'] ?? '');
    $requirement    = trim($_POST['requirement'] ?? '');
    $sourceId       = $_POST['source_id']   !== '' ? (int) $_POST['source_id']   : null;
    $statusId       = $_POST['status_id']   !== '' ? (int) $_POST['status_id']   : null;
    $assignedTo     = $_POST['assigned_to'] !== '' ? (int) $_POST['assigned_to'] : null;
    $expectedValue  = $_POST['expected_value'] !== '' ? (float) $_POST['expected_value'] : null;

    try {
        if ($name === '') throw new Exception('Lead name is required.');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) throw new Exception('Email is invalid.');

        if ($isEdit) {
            // Capture old status for audit
            $oldStatus = (int) ($lead['status_id'] ?? 0) ?: null;

            db()->prepare(
                'UPDATE leads
                 SET name=?, phone=?, email=?, company=?, city=?, requirement=?,
                     source_id=?, status_id=?, assigned_to=?, expected_value=?
                 WHERE id=?'
            )->execute([
                $name, $phone, $email, $company, $city, $requirement,
                $sourceId, $statusId, $assignedTo, $expectedValue, $id,
            ]);

            // Audit if status changed (mimicking lead_change_status without rewriting status)
            if ($oldStatus !== $statusId) {
                db()->prepare(
                    'INSERT INTO lead_status_history (lead_id, from_status_id, to_status_id, changed_by) VALUES (?,?,?,?)'
                )->execute([$id, $oldStatus, $statusId, (int) $me['id']]);
            }

            flash('success', 'Lead updated.');
            redirect('lead-view.php?id=' . $id);

        } else {
            // Default status: first active by sort_order, if none selected
            if ($statusId === null) {
                $statusId = (int) db()->query(
                    'SELECT id FROM lead_statuses WHERE is_active=1 ORDER BY sort_order ASC, id ASC LIMIT 1'
                )->fetchColumn() ?: null;
            }

            db()->prepare(
                'INSERT INTO leads
                 (name, phone, email, company, city, requirement, source_id, status_id, assigned_to, expected_value, created_by)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?)'
            )->execute([
                $name, $phone, $email, $company, $city, $requirement,
                $sourceId, $statusId, $assignedTo, $expectedValue, (int) $me['id'],
            ]);

            $newId = (int) db()->lastInsertId();

            // Initial status audit entry
            if ($statusId !== null) {
                db()->prepare(
                    'INSERT INTO lead_status_history (lead_id, from_status_id, to_status_id, changed_by) VALUES (?,?,?,?)'
                )->execute([$newId, null, $statusId, (int) $me['id']]);
            }

            flash('success', 'New lead added.');
            redirect('lead-view.php?id=' . $newId);
        }
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
        // Repopulate from POST for redisplay
        $lead = array_merge($lead, $_POST);
    }
}

$statuses = active_statuses();
$sources  = active_sources();
$users    = active_users();

$active = 'leads';
$title  = $isEdit ? 'Edit Lead' : 'Add Lead';
include __DIR__ . '/includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
  <h4 class="mb-0"><?= $isEdit ? 'Edit Lead' : 'Add Lead' ?></h4>
  <a href="<?= url($isEdit ? 'lead-view.php?id=' . $id : 'leads.php') ?>" class="btn btn-sm btn-light">
    <i class="bi bi-arrow-left"></i> Back
  </a>
</div>

<form method="post" class="card">
  <?= csrf_field() ?>
  <div class="card-body">
    <div class="row g-3">

      <div class="col-md-6">
        <label class="form-label small">Name <span class="text-danger">*</span></label>
        <input type="text" name="name" required class="form-control" value="<?= e($lead['name']) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label small">Phone</label>
        <input type="text" name="phone" class="form-control" value="<?= e($lead['phone']) ?>">
      </div>
      <div class="col-md-3">
        <label class="form-label small">Email</label>
        <input type="email" name="email" class="form-control" value="<?= e($lead['email']) ?>">
      </div>

      <div class="col-md-4">
        <label class="form-label small">Company</label>
        <input type="text" name="company" class="form-control" value="<?= e($lead['company']) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label small">City</label>
        <input type="text" name="city" class="form-control" value="<?= e($lead['city']) ?>">
      </div>
      <div class="col-md-4">
        <label class="form-label small">Expected Value (<?= e(setting('currency_symbol', '₹')) ?>)</label>
        <input type="number" name="expected_value" step="0.01" min="0" class="form-control"
               value="<?= e($lead['expected_value']) ?>">
      </div>

      <div class="col-md-4">
        <label class="form-label small">Source</label>
        <select name="source_id" class="form-select">
          <option value="">— Select —</option>
          <?php foreach ($sources as $s): ?>
            <option value="<?= $s['id'] ?>" <?= (string) $lead['source_id'] === (string) $s['id'] ? 'selected' : '' ?>>
              <?= e($s['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label small">Status</label>
        <select name="status_id" class="form-select">
          <option value="">— Default (first active) —</option>
          <?php foreach ($statuses as $s): ?>
            <option value="<?= $s['id'] ?>" <?= (string) $lead['status_id'] === (string) $s['id'] ? 'selected' : '' ?>>
              <?= e($s['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="col-md-4">
        <label class="form-label small">Assigned To</label>
        <select name="assigned_to" class="form-select">
          <option value="">— Unassigned —</option>
          <?php foreach ($users as $u): ?>
            <option value="<?= $u['id'] ?>" <?= (string) $lead['assigned_to'] === (string) $u['id'] ? 'selected' : '' ?>>
              <?= e($u['name']) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </div>

      <div class="col-12">
        <label class="form-label small">Requirement / Notes</label>
        <textarea name="requirement" rows="4" class="form-control"
                  placeholder="What they need, budget, deadline, etc."><?= e($lead['requirement']) ?></textarea>
      </div>

    </div>
  </div>
  <div class="card-footer text-end">
    <a href="<?= url($isEdit ? 'lead-view.php?id=' . $id : 'leads.php') ?>" class="btn btn-light">Cancel</a>
    <button class="btn btn-primary">
      <i class="bi bi-check2"></i> <?= $isEdit ? 'Save Changes' : 'Create Lead' ?>
    </button>
  </div>
</form>

<?php include __DIR__ . '/includes/footer.php'; ?>
