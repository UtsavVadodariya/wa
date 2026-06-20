<?php
// Partner master — partners (capital/equity tracked separately from login users).
// User can link a login user to a partner (so the partner can also log in), but it's optional.

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name    = trim($_POST['name'] ?? '');
            $userId  = !empty($_POST['user_id']) ? (int) $_POST['user_id'] : null;
            if ($name === '') throw new Exception('Name is required.');
            db()->prepare('INSERT INTO partners (name, user_id) VALUES (?, ?)')
                ->execute([$name, $userId]);
            flash('success', 'Partner added.');

        } elseif ($action === 'update') {
            $id      = (int) $_POST['id'];
            $name    = trim($_POST['name'] ?? '');
            $userId  = !empty($_POST['user_id']) ? (int) $_POST['user_id'] : null;
            $active  = empty($_POST['is_active']) ? 0 : 1;
            if ($name === '') throw new Exception('Name is required.');
            db()->prepare('UPDATE partners SET name=?, user_id=?, is_active=? WHERE id=?')
                ->execute([$name, $userId, $active, $id]);
            flash('success', 'Partner updated.');

        } elseif ($action === 'delete') {
            $id = (int) $_POST['id'];
            $hasTx = (int) db()->query("SELECT COUNT(*) FROM partner_transactions WHERE partner_id = $id")->fetchColumn();
            if ($hasTx) throw new Exception('This partner has existing transactions. Deactivate instead.');
            db()->prepare('DELETE FROM partners WHERE id = ?')->execute([$id]);
            flash('success', 'Partner deleted.');
        }
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') flash('danger', 'This user is already linked to another partner.');
        else flash('danger', 'DB error: ' . $e->getMessage());
    } catch (Throwable $e) {
        flash('danger', $e->getMessage());
    }
    redirect('settings.php?tab=partners');
}

$partners = db()->query(
    'SELECT p.*, u.name AS user_name, u.email AS user_email
     FROM partners p LEFT JOIN users u ON u.id = p.user_id
     ORDER BY p.id ASC'
)->fetchAll();

$users = db()->query('SELECT id, name, email FROM users WHERE is_active = 1 ORDER BY name')->fetchAll();
?>

<div class="card mb-3">
  <div class="card-header d-flex justify-content-between align-items-center">
    <strong>Partners</strong>
    <button class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#partnerCreateModal">
      <i class="bi bi-plus-lg"></i> Add Partner
    </button>
  </div>
  <div class="table-responsive">
    <table class="table table-clean align-middle mb-0">
      <thead><tr>
        <th class="ps-3">Name</th><th>Linked Login User</th><th>Status</th><th class="text-end pe-3">Actions</th>
      </tr></thead>
      <tbody>
        <?php if (!$partners): ?>
          <tr><td colspan="4" class="text-center text-muted py-4">No partners yet. Click "Add Partner" to start.</td></tr>
        <?php endif; ?>
        <?php foreach ($partners as $p): ?>
          <tr>
            <td class="ps-3"><?= e($p['name']) ?></td>
            <td>
              <?php if ($p['user_id']): ?>
                <span class="small"><?= e($p['user_name']) ?> · <span class="text-muted"><?= e($p['user_email']) ?></span></span>
              <?php else: ?>
                <span class="text-muted small">Not linked</span>
              <?php endif; ?>
            </td>
            <td>
              <?php if ($p['is_active']): ?>
                <span class="badge bg-success-subtle text-success">Active</span>
              <?php else: ?>
                <span class="badge bg-secondary-subtle text-secondary">Inactive</span>
              <?php endif; ?>
            </td>
            <td class="text-end pe-3">
              <button class="btn btn-sm btn-outline-secondary"
                      data-bs-toggle="modal" data-bs-target="#partnerEditModal-<?= $p['id'] ?>">
                <i class="bi bi-pencil"></i>
              </button>
              <form method="post" class="d-inline">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= $p['id'] ?>">
                <button class="btn btn-sm btn-outline-danger" data-confirm="Delete partner? Won't be allowed if transactions exist.">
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
<div class="modal fade" id="partnerCreateModal" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="create">
      <div class="modal-header"><h6 class="modal-title">Add Partner</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label small">Partner Name</label>
          <input name="name" required class="form-control"></div>
        <div class="mb-3">
          <label class="form-label small">Link to Login User <span class="text-muted">(optional)</span></label>
          <select name="user_id" class="form-select">
            <option value="">— None —</option>
            <?php foreach ($users as $u): ?>
              <option value="<?= $u['id'] ?>"><?= e($u['name']) ?> (<?= e($u['email']) ?>)</option>
            <?php endforeach; ?>
          </select>
          <div class="form-text">If the partner needs to log in, link a user account here.</div>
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
<?php foreach ($partners as $p): ?>
<div class="modal fade" id="partnerEditModal-<?= $p['id'] ?>" tabindex="-1">
  <div class="modal-dialog">
    <form method="post" class="modal-content">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update">
      <input type="hidden" name="id" value="<?= $p['id'] ?>">
      <div class="modal-header"><h6 class="modal-title">Edit Partner</h6>
        <button class="btn-close" data-bs-dismiss="modal"></button></div>
      <div class="modal-body">
        <div class="mb-3"><label class="form-label small">Partner Name</label>
          <input name="name" required class="form-control" value="<?= e($p['name']) ?>"></div>
        <div class="mb-3"><label class="form-label small">Link to Login User</label>
          <select name="user_id" class="form-select">
            <option value="">— None —</option>
            <?php foreach ($users as $u): ?>
              <option value="<?= $u['id'] ?>" <?= $p['user_id'] == $u['id'] ? 'selected' : '' ?>>
                <?= e($u['name']) ?> (<?= e($u['email']) ?>)
              </option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="form-check form-switch">
          <input class="form-check-input" type="checkbox" role="switch"
                 id="partnerActive-<?= $p['id'] ?>" name="is_active" value="1"
                 <?= $p['is_active'] ? 'checked' : '' ?>>
          <label class="form-check-label" for="partnerActive-<?= $p['id'] ?>">Active</label>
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
