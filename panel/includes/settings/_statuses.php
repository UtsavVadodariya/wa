<?php
// Lead Status master

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name  = trim($_POST['name'] ?? '');
            $color = trim($_POST['color'] ?? '#6c757d');
            $sort  = (int) ($_POST['sort_order'] ?? 0);
            $won   = empty($_POST['is_won'])  ? 0 : 1;
            $lost  = empty($_POST['is_lost']) ? 0 : 1;
            if ($name === '') throw new Exception('Name is required.');
            db()->prepare('INSERT INTO lead_statuses (name, color, sort_order, is_won, is_lost) VALUES (?,?,?,?,?)')
                ->execute([$name, $color, $sort, $won, $lost]);
            flash('success', 'Status added.');

        } elseif ($action === 'update') {
            $id    = (int) $_POST['id'];
            $name  = trim($_POST['name'] ?? '');
            $color = trim($_POST['color'] ?? '#6c757d');
            $sort  = (int) ($_POST['sort_order'] ?? 0);
            $won   = empty($_POST['is_won'])  ? 0 : 1;
            $lost  = empty($_POST['is_lost']) ? 0 : 1;
            $act   = empty($_POST['is_active']) ? 0 : 1;
            if ($name === '') throw new Exception('Name is required.');
            db()->prepare('UPDATE lead_statuses SET name=?, color=?, sort_order=?, is_won=?, is_lost=?, is_active=? WHERE id=?')
                ->execute([$name, $color, $sort, $won, $lost, $act, $id]);
            flash('success', 'Status updated.');

        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            $used = (int) db()->query("SELECT COUNT(*) FROM leads WHERE status_id = $id")->fetchColumn();
            if ($used) throw new Exception("This status is used by $used lead(s). Change those leads first or deactivate this status instead.");
            db()->prepare('DELETE FROM lead_statuses WHERE id = ?')->execute([$id]);
            flash('success', 'Status deleted.');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') flash('danger', 'A status with this name already exists.');
        else flash('danger', 'DB error: ' . $e->getMessage());
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('settings.php?tab=statuses');
}

$rows = db()->query('SELECT * FROM lead_statuses ORDER BY sort_order ASC, id ASC')->fetchAll();
?>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Lead Statuses</strong>
    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#statusCreateModal">
      <i class="bi bi-plus-lg"></i> Add Status
    </button>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3" style="width:60px">#</th>
        <th>Name</th><th>Color</th><th>Type</th><th>Status</th>
        <th class="text-end pe-3">Actions</th>
      </tr></thead>
      <tbody>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="ps-3 text-muted small"><?= e($r['sort_order']) ?></td>
            <td>
              <span class="status-badge" style="background:<?= e($r['color']) ?>"><?= e($r['name']) ?></span>
            </td>
            <td><span class="text-muted small font-monospace"><?= e($r['color']) ?></span></td>
            <td>
              <?php if ($r['is_won']): ?><span class="badge bg-success">Won</span>
              <?php elseif ($r['is_lost']): ?><span class="badge bg-danger">Lost</span>
              <?php else: ?><span class="badge bg-light text-dark">Open</span><?php endif; ?>
            </td>
            <td>
              <?= $r['is_active']
                  ? '<span class="badge bg-success-subtle text-success">Active</span>'
                  : '<span class="badge bg-secondary-subtle text-secondary">Inactive</span>' ?>
            </td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary"
                      data-bs-toggle="modal" data-bs-target="#statusEditModal-<?= $r['id'] ?>">
                <i class="bi bi-pencil"></i>
              </button>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete status?">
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

<!-- Create modal -->
<div class="modal fade" id="statusCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header"><h6 class="modal-title">Add Status</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-8"><label class="form-label small">Name</label>
            <input name="name" required class="form-control"></div>
          <div class="col-md-4"><label class="form-label small">Color</label>
            <input name="color" type="color" class="form-control form-control-color" value="#0d6efd"></div>
          <div class="col-md-4"><label class="form-label small">Sort Order</label>
            <input name="sort_order" type="number" class="form-control" value="100"></div>
          <div class="col-md-8 d-flex align-items-end gap-3">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="is_won" value="1" id="cw">
              <label class="form-check-label small" for="cw">Won-state</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="is_lost" value="1" id="cl">
              <label class="form-check-label small" for="cl">Lost-state</label>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Create</button>
      </div>
    </form>
  </div>
</div>

<!-- Edit modals -->
<?php foreach ($rows as $r): ?>
<div class="modal fade" id="statusEditModal-<?= $r['id'] ?>" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" value="<?= $r['id'] ?>">
      <div class="modal-header"><h6 class="modal-title">Edit Status</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="row g-3">
          <div class="col-md-8"><label class="form-label small">Name</label>
            <input name="name" required class="form-control" value="<?= e($r['name']) ?>"></div>
          <div class="col-md-4"><label class="form-label small">Color</label>
            <input name="color" type="color" class="form-control form-control-color" value="<?= e($r['color']) ?>"></div>
          <div class="col-md-4"><label class="form-label small">Sort Order</label>
            <input name="sort_order" type="number" class="form-control" value="<?= e($r['sort_order']) ?>"></div>
          <div class="col-md-8 d-flex align-items-end gap-3 flex-wrap">
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="is_won" value="1"
                     id="ew-<?= $r['id'] ?>" <?= $r['is_won'] ? 'checked' : '' ?>>
              <label class="form-check-label small" for="ew-<?= $r['id'] ?>">Won</label>
            </div>
            <div class="form-check">
              <input class="form-check-input" type="checkbox" name="is_lost" value="1"
                     id="el-<?= $r['id'] ?>" <?= $r['is_lost'] ? 'checked' : '' ?>>
              <label class="form-check-label small" for="el-<?= $r['id'] ?>">Lost</label>
            </div>
            <div class="form-check form-switch">
              <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1"
                     id="ea-<?= $r['id'] ?>" <?= $r['is_active'] ? 'checked' : '' ?>>
              <label class="form-check-label small" for="ea-<?= $r['id'] ?>">Active</label>
            </div>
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
<?php endforeach; ?>
