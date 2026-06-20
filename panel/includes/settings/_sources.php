<?php
// Lead Source master — simple name + active flag

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name = trim($_POST['name'] ?? '');
            if ($name === '') throw new Exception('Name is required.');
            db()->prepare('INSERT INTO lead_sources (name) VALUES (?)')->execute([$name]);
            flash('success', 'Source added.');

        } elseif ($action === 'update') {
            $id   = (int) $_POST['id'];
            $name = trim($_POST['name'] ?? '');
            $act  = empty($_POST['is_active']) ? 0 : 1;
            if ($name === '') throw new Exception('Name is required.');
            db()->prepare('UPDATE lead_sources SET name=?, is_active=? WHERE id=?')
                ->execute([$name, $act, $id]);
            flash('success', 'Source updated.');

        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            $used = (int) db()->query("SELECT COUNT(*) FROM leads WHERE source_id = $id")->fetchColumn();
            if ($used) throw new Exception("This source is used by $used lead(s). Deactivate instead.");
            db()->prepare('DELETE FROM lead_sources WHERE id = ?')->execute([$id]);
            flash('success', 'Source deleted.');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') flash('danger', 'A source with this name already exists.');
        else flash('danger', 'DB error: ' . $e->getMessage());
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('settings.php?tab=sources');
}

$rows = db()->query('SELECT * FROM lead_sources ORDER BY name ASC')->fetchAll();
?>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Lead Sources</strong>
    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#srcCreateModal">
      <i class="bi bi-plus-lg"></i> Add Source
    </button>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Name</th><th>Status</th><th class="text-end pe-3">Actions</th>
      </tr></thead>
      <tbody>
        <?php if (!$rows): ?>
          <tr><td colspan="3" class="text-center text-muted py-4">No sources yet.</td></tr>
        <?php endif; ?>
        <?php foreach ($rows as $r): ?>
          <tr>
            <td class="ps-3"><?= e($r['name']) ?></td>
            <td><?= $r['is_active']
                ? '<span class="badge bg-success-subtle text-success">Active</span>'
                : '<span class="badge bg-secondary-subtle text-secondary">Inactive</span>' ?></td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary"
                      data-bs-toggle="modal" data-bs-target="#srcEditModal-<?= $r['id'] ?>">
                <i class="bi bi-pencil"></i>
              </button>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $r['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete source?">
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

<div class="modal fade" id="srcCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header"><h6 class="modal-title">Add Source</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label small">Name</label>
          <input name="name" required class="form-control"></div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
        <button class="btn btn-primary">Create</button>
      </div>
    </form>
  </div>
</div>

<?php foreach ($rows as $r): ?>
<div class="modal fade" id="srcEditModal-<?= $r['id'] ?>" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" value="<?= $r['id'] ?>">
      <div class="modal-header"><h6 class="modal-title">Edit Source</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label small">Name</label>
          <input name="name" required class="form-control" value="<?= e($r['name']) ?>"></div>
        <div class="form-check form-switch">
          <input class="form-check-input" type="checkbox" role="switch" name="is_active" value="1"
                 id="srcAct-<?= $r['id'] ?>" <?= $r['is_active'] ? 'checked' : '' ?>>
          <label class="form-check-label small" for="srcAct-<?= $r['id'] ?>">Active</label>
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
